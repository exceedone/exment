<?php

namespace Exceedone\Exment\Services\Encryption;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DeletedArchive;
use Exceedone\Exment\Model\System;

/**
 * The values of the encrypted columns that are not in the encrypted form yet (e.g. written by an SQL). For
 * php artisan exment:encrypt-column (--check: counted only). They are read as any other value; ColumnConverter
 * converts them.
 */
class PlainValues
{
    /**
     * The tables with an encrypted column.
     *
     * @return array<int, CustomTable>
     */
    public static function tables(?CustomTable $only = null): array
    {
        $tables = [];
        foreach (CustomColumn::query()->whereIn('column_type', EncryptedColumns::TYPES)->orderBy('custom_table_id')->get() as $column) {
            /** @var CustomColumn $column */
            if (!EncryptedColumns::isEncrypted($column) || (isset($only) && $only->id != $column->custom_table_id)) {
                continue;
            }
            $table = CustomTable::getEloquent($column->custom_table_id);
            if (isset($table)) {
                $tables[$table->id] = $table;
            }
        }
        return array_values($tables);
    }

    /**
     * Count the values not converted yet of the rows and of their history, or convert them: only one that is so when it is
     * written. A part of the rows is looked at, then repaired (ColumnConverter), then the next part: no table is locked
     * long, no save is lost, and it may be stopped anywhere and go on there. Nothing else of the row is touched (the date
     * of the update, the history, a notification).
     *
     * @param string|null $column only this one
     * @param float|null $until stop after the part that ends later (microtime(true)); null: to the end
     * @param string|null $position in: where to go on (null: from the beginning); out: where it stopped, null: at the end
     * @param array<string, array<int, int>> $tooLong out: "table.column" => the entries of the history (revisions.id) that
     *     stay plain, as the encrypted text does not fit the column; counted in the result only when nothing is written
     * @return array<string, array{rows: int, revisions: int}> "table.column" => how many
     * @throws \RuntimeException when $write and there is no key, or it does not fit the values: nothing is changed then
     */
    public static function run(?CustomTable $only, ?string $column, bool $write, ?float $until = null, ?string &$position = null, array &$tooLong = []): array
    {
        $start = explode(':', strval($position)) + ['', '', ''];
        $position = null;
        $found = [];
        $tooLong = [];
        $keyFits = false;
        $canTell = !$write && DataKeys::hasKey() && DataKeys::unavailable() === null;
        foreach (static::tables($only) as $table) {
            if ($start[0] !== '' && intval($table->id) < intval($start[0])) {
                continue;
            }
            $here = $start[0] !== '' && intval($table->id) === intval($start[0]);
            $names = array_values(array_filter(EncryptedColumns::namesOf($table), fn ($name) => $column === null || $column === $name));
            foreach ([ColumnConverter::PHASE_ROWS, ColumnConverter::PHASE_REVISIONS] as $phase) {
                if ($here && $start[1] === ColumnConverter::PHASE_REVISIONS && $phase === ColumnConverter::PHASE_ROWS) {
                    continue;
                }
                $after = $here && $start[1] === $phase ? intval($start[2]) : 0;
                do {
                    $part = static::look($table, $names, $phase, $after);
                    foreach (array_filter($part['plain']) as $name => $count) {
                        $key = $table->table_name . '.' . $name;
                        if ($write && !$keyFits) {
                            static::assertKey();
                            $keyFits = true;
                        }
                        if ($write || ($canTell && $phase === ColumnConverter::PHASE_REVISIONS)) {
                            $left = ColumnConverter::step($table, $name, true, $phase, $after, ColumnConverter::CHUNK, true, $write)['tooLong'];
                            if (count($left) > 0) {
                                $tooLong[$key] = array_merge($tooLong[$key] ?? [], $left);
                                $count -= $write ? count($left) : 0;
                            }
                        }
                        if ($count > 0) {
                            $found[$key] = $found[$key] ?? ['rows' => 0, 'revisions' => 0];
                            $found[$key][$phase] += $count;
                        }
                    }
                    $after = $part['after'];
                    if ($until !== null && microtime(true) >= $until && !($part['last'] && $phase === ColumnConverter::PHASE_REVISIONS)) {
                        // the rows are done: the history next
                        $position = $table->id . ':' . ($part['last'] ? ColumnConverter::PHASE_REVISIONS . ':0' : $phase . ':' . $after);
                        return $found;
                    }
                } while (!$part['last']);
            }
        }
        return $found;
    }

    /**
     * Where the last update stopped, for the next one; kept with the encrypted columns there were (others now: from the
     * beginning again).
     */
    public static function position(): ?string
    {
        $kept = explode('@', strval(System::encrypted_values_position()));
        return count($kept) === 2 && $kept[1] === static::columnsHash() ? $kept[0] : null;
    }

    public static function keepPosition(?string $position): void
    {
        $kept = $position === null ? null : $position . '@' . static::columnsHash();
        if (strval(System::encrypted_values_position()) !== strval($kept)) {
            System::encrypted_values_position($kept);
        }
    }

    protected static function columnsHash(): string
    {
        return md5(implode(',', array_map(fn ($table) => $table->id . '=' . implode('+', EncryptedColumns::namesOf($table)), static::tables())));
    }

    /**
     * After rows were put into a table around the model (the restore of an archive): convert what is not in the encrypted
     * form yet. Never the end of the restore: a failure is logged (the next update looks again).
     */
    public static function afterRestore(CustomTable $table): void
    {
        try {
            if (count(static::tables($table)) > 0) {
                $position = null;
                $tooLong = [];
                static::run($table, null, true, null, $position, $tooLong);
                foreach ($tooLong as $column => $ids) {
                    \Log::warning('[Exment] ' . ColumnConverter::tooLongLine($column, $ids));
                }
            }
        } catch (\Throwable $e) {
            \Log::warning("[Exment] the encrypted columns of {$table->table_name} were not checked after the restore: " . $e->getMessage());
        }
    }

    /**
     * There is a key, and it is the one of the values that are encrypted already (the first and the last rows of the
     * tables are tried): with another one, some values would be readable with the one and some with the other.
     */
    protected static function assertKey(): void
    {
        if (!DataKeys::hasKey()) {
            throw new \RuntimeException('No key: set DATA_ENCRYPTION_KEYS first (php artisan exment:data-key generate).');
        }
        $samples = [];
        foreach (static::tables() as $table) {
            foreach (['asc', 'desc'] as $direction) {
                foreach (static::rows($table, fn ($query) => $query->orderBy('id', $direction)) as $values) {
                    foreach (is_array($values) ? EncryptedColumns::namesOf($table) : [] as $name) {
                        $id = EncryptedValue::keyId($values[$name] ?? null);
                        if (isset($id)) {
                            $samples[$id] = $samples[$id] ?? strval($values[$name]);
                        }
                    }
                }
            }
        }
        $current = DataKeys::currentId();
        $try = isset($samples[$current]) ? [$samples[$current]] : array_values($samples);
        foreach ($try as $value) {
            if (EncryptedValue::decrypt($value) !== null) {
                return;
            }
        }
        if (count($try) > 0) {
            throw new \RuntimeException('The key (DATA_ENCRYPTION_KEYS) is not the one of the values that are encrypted: nothing was changed.');
        }
    }

    /**
     * How many rows (deleted ones too) and entries of the history have a plain value, for each encrypted column.
     *
     * @return array<string, array{rows: int, revisions: int}>
     */
    public static function count(CustomTable $table): array
    {
        $counts = array_fill_keys(EncryptedColumns::namesOf($table), ['rows' => 0, 'revisions' => 0]);
        foreach (static::run($table, null, false) as $key => $found) {
            $counts[substr($key, strlen($table->table_name) + 1)] = $found;
        }
        return $counts;
    }

    /**
     * One part of the rows, or of the history: in how many each column is plain.
     *
     * @param array<int, string> $names
     * @return array{plain: array<string, int>, after: int, last: bool}
     */
    protected static function look(CustomTable $table, array $names, string $phase, int $after): array
    {
        $plain = array_fill_keys($names, 0);
        $read = 0;
        if ($phase === ColumnConverter::PHASE_ROWS) {
            foreach (static::rows($table, fn ($query) => $query->where('id', '>', $after)->orderBy('id')) as $id => $values) {
                $after = $id;
                $read++;
                foreach (static::plainNames($values, $names) as $name) {
                    $plain[$name]++;
                }
            }
            return ['plain' => $plain, 'after' => $after, 'last' => $read < ColumnConverter::CHUNK];
        }
        $revisions = \DB::table('revisions')->whereIn('revisionable_type', ColumnConverter::revisionTypes($table))->where('key', 'value')
            ->where('id', '>', $after)->orderBy('id')->limit(ColumnConverter::CHUNK)->get(['id', 'old_value', 'new_value']);
        foreach ($revisions as $revision) {
            $after = intval($revision->id);
            $found = array_merge(
                static::plainNames(json_decode(strval($revision->old_value), true), $names),
                static::plainNames(json_decode(strval($revision->new_value), true), $names)
            );
            foreach (array_unique($found) as $name) {
                $plain[$name]++;
            }
        }
        return ['plain' => $plain, 'after' => $after, 'last' => count($revisions) < ColumnConverter::CHUNK];
    }

    /**
     * The values of a part of the rows, as they are in the database.
     *
     * @param \Closure $order the order, and where it begins
     * @return array<int, mixed> id => the values
     */
    protected static function rows(CustomTable $table, \Closure $order): array
    {
        $values = [];
        // a table without the JSON copy of the single-valued columns: the value is in the typed column (ShadowFreeRows)
        $lackCopy = \Exceedone\Exment\Services\Storage\ShadowFreeRows::lackCopy($table);
        $select = $lackCopy
            ? array_merge(['id'], \Exceedone\Exment\Services\Storage\ShadowFreeRows::valueColumns($table, getDBTableName($table)))
            : ['id', 'value'];
        foreach ($order(\DB::table(getDBTableName($table)))->limit(ColumnConverter::CHUNK)->get($select) as $row) {
            /** @var \stdClass $row */
            $values[intval($row->id)] = $lackCopy
                ? \Exceedone\Exment\Services\Storage\ShadowFreeRows::storedValue($table, $row)
                : json_decode(strval($row->value), true);
        }
        return $values;
    }

    /**
     * The archives of the rows deleted for good (exment:trash-purge) with a plain value of an encrypted column, in the row
     * or in a row under it.
     *
     * @param CustomTable|null $only the archives of the rows of a table
     * @param bool $write encrypt them
     * @return int how many
     */
    public static function archives(?CustomTable $only = null, bool $write = false): int
    {
        if (count(static::tables()) === 0 || !hasTable(DeletedArchive::TABLE)) {
            return 0;
        }
        if ($write) {
            static::assertKey();
        }
        $count = 0;
        $query = DeletedArchive::query();
        if (isset($only)) {
            $query->where('custom_table_name', $only->table_name);
        }
        $query->chunkById(50, function ($archives) use (&$count, $write) {
            $changed = [];
            foreach ($archives as $archive) {
                /** @var DeletedArchive $archive */
                $name = strval($archive->custom_table_name);
                $row = static::archivedRow([
                    'table_name' => $name,
                    'value' => $archive->value['value'] ?? null,
                    'revisions' => $archive->revisions,
                    'children' => $archive->children,
                ], $write);
                if (!$row['plain']) {
                    continue;
                }
                $count++;
                if ($write) {
                    $archive->value = array_merge((array)$archive->value, ['value' => $row['row']['value']]);
                    $archive->revisions = $row['row']['revisions'];
                    $archive->children = $row['row']['children'];
                    $changed[] = $archive;
                }
            }
            if (count($changed) > 0) {
                \DB::transaction(function () use ($changed) {
                    foreach ($changed as $archive) {
                        $archive->save();
                    }
                });
            }
        });
        return $count;
    }

    /**
     * @param array<string, mixed> $row the row of an archive, or a row under it
     * @return array{plain: bool, row: array<string, mixed>} encrypted when $write
     */
    protected static function archivedRow(array $row, bool $write): array
    {
        $plain = false;
        $names = EncryptedColumns::namesOf(CustomTable::getEloquent(strval($row['table_name'] ?? '')));
        $convert = function ($values) use (&$plain, $names, $write) {
            foreach (static::plainNames($values, $names) as $name) {
                $plain = true;
                if ($write) {
                    $values[$name] = EncryptedValue::encrypt(strval($values[$name]));
                }
            }
            return $values;
        };
        $row['value'] = $convert($row['value'] ?? null);
        foreach (is_array($row['revisions'] ?? null) ? $row['revisions'] : [] as $i => $revision) {
            foreach (($revision['key'] ?? null) === 'value' ? ['old_value', 'new_value'] : [] as $field) {
                $values = json_decode(strval($revision[$field] ?? ''), true);
                if (count(static::plainNames($values, $names)) > 0) {
                    $row['revisions'][$i][$field] = json_encode($convert($values));
                }
            }
        }
        foreach (is_array($row['children'] ?? null) ? $row['children'] : [] as $i => $child) {
            $done = static::archivedRow((array)$child, $write);
            $plain = $plain || $done['plain'];
            $row['children'][$i] = $done['row'];
        }
        return ['plain' => $plain, 'row' => $row];
    }

    /**
     * The encrypted columns with a plain value.
     *
     * @param mixed $values
     * @param array<int, string> $names
     * @return array<int, string>
     */
    protected static function plainNames($values, array $names): array
    {
        $plain = [];
        foreach (is_array($values) ? $names : [] as $name) {
            $value = $values[$name] ?? null;
            if (is_int($value) || is_float($value) || (is_string($value) && $value !== '' && !EncryptedValue::isEncrypted($value))) {
                $plain[] = $name;
            }
        }
        return $plain;
    }
}
