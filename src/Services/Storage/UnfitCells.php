<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The rows whose values do not fit their typed columns, for the administrator (ISS00064): which rows, per column
 * and reason. Read from the table itself, not from a run: every cell the typed column cannot hold as it is (out of
 * range, too long, of another kind, rounded ...) has its original JSON value in value_original (Projection), and its
 * reason is that of the conversion of that value (CellConverter). So the list is the same for a table on its way to
 * the typed columns (verification, L5) and for a table that already reads them (a plugin or an SQL that wrote around
 * the validation).
 *
 * Row ids, column names and reason codes only: a value is never shown, logged or written to the CSV, but the one of a
 * reference that is no id ("1.5", "abc"; such a column is never encrypted): it is needed to find what was meant.
 */
final class UnfitCells
{
    public const OUT_OF_RANGE = 'out_of_range';
    /**
     * The reasons for which the typed column holds nothing of the value (it is NULL there): out of range, not of the
     * type of the column (a date that is none), too long, an object or an array. The rows with such a value are the
     * ones counted on the pages. The other reasons (another text form, rounded, empty ...) have a typed value.
     */
    public const NOT_HELD = [self::OUT_OF_RANGE, 'invalid', 'too_long', 'not_scalar'];
    /** ids shown per column and reason on the page */
    public const SAMPLE = 20;
    /** rows with value_original read for the page (the CSV reads them all) */
    public const PAGE_SCAN_LIMIT = 50000;
    /** the count of rows with out-of-range values on the list of tables is kept this long (seconds) */
    public const LIST_CACHE_SECONDS = 600;
    /** the list of tables reads tables for the count this long at most per request (seconds); the rest is not known */
    public const LIST_SCAN_SECONDS = 2.0;

    /** Whether the value table has value_original (provisioned or created physical). */
    public static function available(CustomTable $table): bool
    {
        return TableStorage::installed() && hasColumn(getDBTableName($table), PhysicalNaming::VALUE_ORIGINAL);
    }

    /**
     * Every cell of value_original that does not fit its typed column, in the order of the row id:
     * $each(int $id, string $column, string $reason, bool $deleted, ?string $value) - the value of a reference that is no
     * id only, else null. Stops after $maxRows rows with value_original
     * (null: all). Returns whether every row was read.
     *
     * @param \Closure(int, string, string, bool, ?string): void $each
     */
    public static function each(CustomTable $table, \Closure $each, ?int $maxRows = null): bool
    {
        if (!static::available($table)) {
            return true;
        }
        $types = static::types($table);
        $db = getDBTableName($table);
        $select = ['id', PhysicalNaming::VALUE_ORIGINAL];
        $softDeletes = hasColumn($db, 'deleted_at');
        if ($softDeletes) {
            $select[] = 'deleted_at';
        }
        $read = 0;
        $complete = true;
        DB::table($db)->whereNotNull(PhysicalNaming::VALUE_ORIGINAL)->select($select)
            ->chunkById(1000, function ($rows) use ($each, $types, $softDeletes, $maxRows, &$read, &$complete) {
                foreach ($rows as $row) {
                    if ($maxRows !== null && $read >= $maxRows) {
                        $complete = false;
                        return false;
                    }
                    $read++;
                    $original = Projection::decode($row->{PhysicalNaming::VALUE_ORIGINAL}) ?? [];
                    foreach ($original as $column => $value) {
                        $column = (string)$column;
                        if (!isset($types[$column]) || $value === null) {
                            continue;
                        }
                        $cell = CellConverter::convertAs($types[$column], $value);
                        if ($cell->isLossless()) {
                            continue;
                        }
                        $each((int)$row->id, $column, (string)$cell->reason(), $softDeletes && $row->deleted_at !== null,
                            $types[$column] === PhysicalColumnType::UINT && $cell->typed() === null ? static::shown($value) : null);
                    }
                }
                return true;
            });
        return $complete;
    }

    /**
     * Per column and reason: the count and the first ids (with whether the row is deleted), and the count of rows
     * with a value its typed column does not hold (NOT_HELD; the key keeps its name).
     *
     * @return array{complete: bool, out_of_range_rows: int, types: array<string, string>, groups: array<string, array<string, array{count: int, ids: array<int, bool>, values: array<int, string>}>>}
     */
    public static function summary(CustomTable $table, int $sample = self::SAMPLE, ?int $maxRows = self::PAGE_SCAN_LIMIT): array
    {
        $groups = [];
        $outOfRange = [];
        $complete = static::each($table, function (int $id, string $column, string $reason, bool $deleted, ?string $value) use (&$groups, &$outOfRange, $sample) {
            if (!isset($groups[$column][$reason])) {
                $groups[$column][$reason] = ['count' => 0, 'ids' => [], 'values' => []];
            }
            $groups[$column][$reason]['count']++;
            if (count($groups[$column][$reason]['ids']) < $sample) {
                $groups[$column][$reason]['ids'][$id] = $deleted;
                if ($value !== null) {
                    $groups[$column][$reason]['values'][$id] = $value;
                }
            }
            if (in_array($reason, self::NOT_HELD, true)) {
                $outOfRange[$id] = true;
            }
        }, $maxRows);
        ksort($groups);
        foreach ($groups as &$reasons) {
            ksort($reasons);
        }
        unset($reasons);
        $types = array_intersect_key(static::types($table), $groups);
        if ($complete) {
            Cache::put(static::cacheKey($table), ['rows' => count($outOfRange), 'complete' => true], self::LIST_CACHE_SECONDS);
        }
        return ['complete' => $complete, 'out_of_range_rows' => count($outOfRange), 'types' => $types, 'groups' => $groups];
    }

    /**
     * What is left of the values the typed columns do not hold (NOT_HELD), a line for each column and reason, for a command:
     * the count and the first ids.
     *
     * @return array<int, string>
     */
    public static function leftLines(CustomTable $table): array
    {
        $left = [];
        static::each($table, function (int $id, string $column, string $reason) use (&$left) {
            if (in_array($reason, self::NOT_HELD, true)) {
                $left["$column ($reason)"][] = $id;
            }
        });
        $lines = [];
        foreach ($left as $where => $ids) {
            $lines[] = "{$table->table_name}.{$where}: " . count($ids) . ' rows have a value the typed column does not hold (ids ' . implode(', ', array_slice($ids, 0, self::SAMPLE))
                . (count($ids) > self::SAMPLE ? ', ...' : '') . '); the values are kept and shown, but no filter, sort or summary finds them';
        }
        return $lines;
    }

    /**
     * The count of rows with a value its typed column does not hold (NOT_HELD), for the list of tables: kept a while (the list reads every
     * table), forgotten when a write puts such a value in (logWrite) and renewed by the page of the table.
     *
     * Not known (null) when it is not kept and $mayScan is false: the list stops reading tables after a while
     * (LIST_SCAN_SECONDS), the page of the table counts it.
     *
     * @return array{rows: int, complete: bool}|null
     */
    public static function outOfRangeRowsCached(CustomTable $table, bool $mayScan = true): ?array
    {
        $kept = Cache::get(static::cacheKey($table));
        if (is_array($kept)) {
            return ['rows' => intval($kept['rows'] ?? 0), 'complete' => boolval($kept['complete'] ?? false)];
        }
        if (!$mayScan) {
            return null;
        }
        return Cache::remember(static::cacheKey($table), self::LIST_CACHE_SECONDS, function () use ($table) {
            $rows = [];
            $complete = static::each($table, function (int $id, string $column, string $reason) use (&$rows) {
                if (in_array($reason, self::NOT_HELD, true)) {
                    $rows[$id] = true;
                }
            }, self::PAGE_SCAN_LIMIT);
            return ['rows' => count($rows), 'complete' => $complete];
        });
    }

    /**
     * A write projected a value its typed column cannot hold (out of range; a reference that is no id, which only a write
     * around the validation gives): a warning per cell, with the table, the
     * column, the row id and the reason - never the value. The value is kept (value_original) and the record shows
     * it; the typed column is NULL, so the comparisons and the sort on that column leave the row out.
     *
     * @param mixed $id the row id (null when not known)
     * @param array<string, string> $reasons column_name => reason (Projection::reasons)
     */
    public static function logWrite(CustomTable $table, $id, array $reasons): void
    {
        $logged = false;
        $types = in_array('invalid', $reasons, true) ? static::types($table) : [];
        foreach ($reasons as $column => $reason) {
            if (in_array($reason, self::NOT_HELD, true)) {
                // the count kept for the list of tables is counted again
                $logged = true;
            }
            if ($reason !== self::OUT_OF_RANGE && !($reason === 'invalid' && ($types[$column] ?? null) === PhysicalColumnType::UINT)) {
                continue;
            }
            Log::warning('storage: a value does not fit its typed column; it is kept and shown, but the typed column is NULL (comparisons and sort leave the row out)', [
                'table' => (string)$table->table_name,
                'column' => (string)$column,
                'id' => $id === null ? null : (int)$id,
                'reason' => $reason,
            ]);
            $logged = true;
        }
        if ($logged) {
            Cache::forget(static::cacheKey($table));
        }
    }

    /** the longest text of a value shown */
    private const SHOWN_LENGTH = 60;

    /** @param mixed $value */
    private static function shown($value): string
    {
        $text = is_string($value) ? $value : (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return mb_strlen($text) > self::SHOWN_LENGTH ? mb_substr($text, 0, self::SHOWN_LENGTH) . '...' : $text;
    }

    /** @return array<string, string> column_name => physical type (single-valued typed columns) */
    public static function types(CustomTable $table): array
    {
        $types = [];
        foreach ($table->custom_columns_cache as $column) {
            $type = PhysicalColumnType::of($column);
            if ($type !== null) {
                $types[(string)$column->column_name] = $type;
            }
        }
        return $types;
    }

    /**
     * What "out of range" is for a physical type: the key of the sentence and its parameters (the range the code
     * takes, CellConverter), or null when the type has no range.
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    public static function rangeText(string $type): ?array
    {
        switch ($type) {
            case PhysicalColumnType::DECIMAL:
                return ['unfit_range_decimal', ['integer' => (string)CellConverter::DECIMAL_INTEGER_DIGITS, 'fraction' => (string)CellConverter::DECIMAL_FRACTION_DIGITS]];
            case PhysicalColumnType::BIGINT:
                return ['unfit_range_integer', ['digits' => (string)CellConverter::BIGINT_MAX_DIGITS]];
            case PhysicalColumnType::UINT:
                return ['unfit_range_id', ['max' => (string)CellConverter::UINT_MAX]];
            case PhysicalColumnType::DATETIME:
                return ['unfit_range_datetime', ['year' => PhysicalSchemaManager::driverFamily() === 'sqlsrv' ? '1753' : '1000']];
        }
        return null;
    }

    private static function cacheKey(CustomTable $table): string
    {
        return 'exment_storage_unfit_rows_' . (int)$table->id;
    }
}
