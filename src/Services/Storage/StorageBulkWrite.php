<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Support\Facades\DB;

/**
 * Set-based writes (ValueBulkWriter, C1) under the storage write protocol (Stage B block 3).
 *
 * Each statement keeps its existing SQL, row selection and bypass semantics (no model, no event,
 * no revision, no prepare()). It runs in a transaction that first takes the shared lock of its
 * table's storage row (participation, StorageWriteGate). In a dual-write state, the JSON
 * statement is followed - in the same transaction, while its rows are still locked by it - by
 * the projection of exactly what it persisted:
 *  - setKey (one key of one row): the row's `value` and `value_original` are re-read FOR UPDATE
 *    after the JSON_SET, the key's cell is converted from the persisted JSON and its typed column
 *    and value_original entry are written in one UPDATE; other value_original keys stay as the
 *    locked row has them.
 *  - removeKey (one key of every selected row, no scopes): the same base query sets the key's
 *    typed column to NULL and removes its value_original entry (JSON_REMOVE; MySQL/MariaDB only).
 * Readers never see the JSON statement without its projection (one transaction). Refused states
 * refuse the write before the JSON statement.
 *
 * CLEANING / CLEANED (no JSON copy of the single-valued columns, TableStorage::writesWithoutShadow): a caller that
 * knows the values it writes gives a shadow-free statement, which writes the typed columns and
 * value_original from those values directly and leaves the single-valued columns out of the JSON
 * (writeKey, insertRows, projectFromValues). A caller that gives none has its JSON statement run, and
 * the projection that follows it takes the single-valued columns out of the JSON again: projectRow
 * writes every typed column from the JSON the statement wrote (projectFromValues), projectKey the one
 * column the statement set. removeKey needs nothing else (the key is not in the JSON).
 */
final class StorageBulkWrite
{
    /**
     * @param \Closure $jsonStatement runs the existing statement, returns its result
     * @param \Closure|null $dualPreflight checks run before the JSON statement in dual-write
     * @param \Closure $dualProjection (CustomTable $table) runs after it in dual-write
     * @param \Closure|null $shadowFreeStatement (CustomTable $table) runs instead of the JSON statement and its
     *  projection on a table without the JSON copy (CLEANED); null: the JSON statement and the projection, which take
     *  the single-valued columns out of the JSON there
     * @return mixed the JSON statement's result (or the shadow-free statement's)
     */
    public static function run(string $db_table_name, \Closure $jsonStatement, ?\Closure $dualPreflight, \Closure $dualProjection, ?\Closure $shadowFreeStatement = null)
    {
        $table = static::tableOf($db_table_name);
        if ($table === null || !TableStorage::installed()) {
            return $jsonStatement();
        }
        return DB::transaction(function () use ($table, $jsonStatement, $dualPreflight, $dualProjection, $shadowFreeStatement) {
            $storage = StorageWriteGate::lockOnce($table);
            $kind = StorageWriteGate::classify($storage, $table);
            if ($kind === StorageWriteGate::JSON_ONLY) {
                $locked = static::$locked;
                static::$locked[(int)$table->id] = true;
                try {
                    return $jsonStatement();
                } finally {
                    static::$locked = $locked;
                }
            }
            $id = (int)$table->id;
            $before = static::$shadowFree[$id] ?? null;
            static::$shadowFree[$id] = $kind === StorageWriteGate::SHADOW_FREE;
            try {
                if ($dualPreflight) {
                    $dualPreflight($table);
                }
                if ($kind === StorageWriteGate::SHADOW_FREE && $shadowFreeStatement !== null) {
                    return $shadowFreeStatement($table);
                }
                $result = $jsonStatement();
                $dualProjection($table);
                return $result;
            } finally {
                if ($before === null) {
                    unset(static::$shadowFree[$id]);
                } else {
                    static::$shadowFree[$id] = $before;
                }
            }
        });
    }

    /** @var array<int, bool> table id => whether the write run() is running for it keeps no JSON copy (CLEANING, CLEANED) */
    private static $shadowFree = [];

    /**
     * Whether the writes of a table keep no JSON copy of the single-valued columns (CLEANED): as run() locked it while
     * it runs, else read now (TableStorage::fresh).
     */
    public static function writesWithoutShadow(CustomTable $table): bool
    {
        $id = (int)$table->id;
        if (isset(static::$shadowFree[$id])) {
            return static::$shadowFree[$id];
        }
        return TableStorage::installed() && TableStorage::fresh($table)->writesWithoutShadow();
    }

    /** Whether run() is running a write of the table as a JSON table: its state is locked. */
    public static function isLocked(CustomTable $table): bool
    {
        return isset(static::$locked[(int)$table->id]);
    }

    /** @var array<int, bool> table id => true (isLocked()) */
    private static $locked = [];

    /** Whether run() is running a write of the table: its statements are the ones of Exment (ValuePath leaves them). */
    public static function isRunning(CustomTable $table): bool
    {
        return isset(static::$shadowFree[(int)$table->id]);
    }

    /**
     * Whether a row of the table may have no JSON copy of its single-valued columns (CLEANING, CLEANED, REHYDRATING;
     * read now, TableStorage::rowsMayLackCopy): a writer that reads `value` and writes it back completes it from the
     * typed columns first.
     */
    public static function rowsMayLackCopy(CustomTable $table): bool
    {
        return TableStorage::installed() && TableStorage::fresh($table)->rowsMayLackCopy();
    }

    /**
     * Dual-write projection of setKey: one key of one row, from the persisted JSON.
     *
     * @param mixed $id
     */
    public static function projectKey(CustomTable $table, string $db_table_name, $id, string $column_name): void
    {
        $column = static::typedColumn($table, $column_name);
        if ($column === null) {
            return; // multi-valued or not a column of the table: JSON only
        }
        DualWriter::assertColumnsExist($db_table_name, [PhysicalNaming::stagingColumn($column)]);

        $row = DB::table($db_table_name)->where('id', $id)->lockForUpdate()->first(['value', PhysicalNaming::VALUE_ORIGINAL]);
        if (!$row) {
            return;
        }
        $json = Projection::decode($row->value) ?? [];
        $name = (string)$column->column_name;
        $shadowFree = static::writesWithoutShadow($table);
        // no JSON copy: the statement set the key in the JSON, or it did not write this row (the typed column stays)
        if ($shadowFree && !array_key_exists($name, $json)) {
            return;
        }
        $projection = Projection::ofColumn($column, $json);
        $update = static::cellUpdate($projection, $name, $row->{PhysicalNaming::VALUE_ORIGINAL});
        if ($shadowFree) {
            // the key the statement set goes out of the JSON again: the typed column holds it
            unset($json[$name]);
            $update['value'] = static::encodeJson($json);
        }
        DB::table($db_table_name)->where('id', $id)->update($update);
        UnfitCells::logWrite($table, $id, $projection->reasons());
    }

    /**
     * Shadow-free setKey (CLEANED): the typed column and value_original entry of a single-valued column written from
     * $value directly, without the JSON (a key of it left in the JSON around Exment is removed: the value written now
     * is the value). A multi-valued column, or a key that is not a column: $jsonStatement, the JSON as before.
     *
     * @param mixed $id
     * @param mixed $value
     * @param \Closure $jsonStatement the JSON statement of the key, for a key that stays in the JSON
     * @return int affected rows
     */
    public static function writeKey(CustomTable $table, string $db_table_name, $id, string $column_name, $value, \Closure $jsonStatement): int
    {
        $column = static::typedColumn($table, $column_name);
        if ($column === null) {
            return (int)$jsonStatement();
        }
        DualWriter::assertColumnsExist($db_table_name, [PhysicalNaming::stagingColumn($column)]);
        $row = DB::table($db_table_name)->where('id', $id)->lockForUpdate()->first(['value', PhysicalNaming::VALUE_ORIGINAL]);
        if (!$row) {
            return 0;
        }
        $json = Projection::decode($row->value);
        // a row written late, in the form of before (LateRows): whole first, so that its other values are not left in the JSON
        if (is_array($json) && count(array_diff_key(array_intersect_key($json, PublicValueResolver::typedColumns($table)), [$column_name => true])) > 0) {
            LateRows::repairRow($table, intval($id));
            $row = DB::table($db_table_name)->where('id', $id)->lockForUpdate()->first(['value', PhysicalNaming::VALUE_ORIGINAL]);
            $json = $row ? Projection::decode($row->value) : null;
        }
        $projection = Projection::ofColumn($column, [$column_name => $value]);
        $update = static::cellUpdate($projection, $column_name, $row->{PhysicalNaming::VALUE_ORIGINAL} ?? null);
        if (is_array($json) && array_key_exists($column_name, $json)) {
            unset($json[$column_name]);
            $update['value'] = static::encodeJson($json);
        }
        DB::table($db_table_name)->where('id', $id)->update($update);
        UnfitCells::logWrite($table, $id, $projection->reasons());
        return 1;
    }

    /**
     * The typed column of one cell and the value_original of the row with that cell's entry set or removed (the other
     * entries as the row has them).
     *
     * @param mixed $storedOriginal the value_original of the row as stored
     * @return array<string, mixed>
     */
    private static function cellUpdate(Projection $projection, string $name, $storedOriginal): array
    {
        $original = Projection::decode($storedOriginal) ?? [];
        if (array_key_exists($name, $projection->original())) {
            $original[$name] = $projection->original()[$name];
        } else {
            unset($original[$name]);
        }
        $update = $projection->typed();
        $update[PhysicalNaming::VALUE_ORIGINAL] = empty($original) ? null : Json::encode($original);
        return $update;
    }

    /**
     * A JSON `value` as the set-based writes store it.
     *
     * @param array<string, mixed>|null $json
     */
    private static function encodeJson(?array $json): ?string
    {
        return Projection::encodeObject($json);
    }

    /**
     * Dual-write projection of a statement that wrote the whole `value` of one row: every typed
     * column and value_original from the persisted JSON (as the backfill writes them).
     *
     * @param mixed $id
     */
    public static function projectRow(CustomTable $table, string $db_table_name, $id): void
    {
        $empty = Projection::of($table, null)->typed();
        DualWriter::assertColumnsExist($db_table_name, array_keys($empty));

        $row = DB::table($db_table_name)->where('id', $id)->lockForUpdate()->first(['value']);
        if (!$row) {
            return;
        }
        $json = Projection::decode($row->value === null ? null : (string)$row->value);
        // no JSON copy: the whole value the statement wrote is split into the typed columns and the JSON that stays
        if (static::writesWithoutShadow($table)) {
            static::projectFromValues($table, $db_table_name, $id, $json);
            return;
        }
        $projection = Projection::of($table, $json);
        $original = $projection->original();
        $update = $projection->typed();
        $update[PhysicalNaming::VALUE_ORIGINAL] = empty($original) ? null : Json::encode($original);
        DB::table($db_table_name)->where('id', $id)->update($update);
        UnfitCells::logWrite($table, $id, $projection->reasons());
    }

    /**
     * Shadow-free write of the whole value of one row (CLEANED): every typed column and value_original from $values
     * (the public value, as a model save would write it), and `value` = $values without the single-valued columns
     * (the multi-valued columns and the keys that are not columns), in one UPDATE.
     *
     * @param mixed $id
     * @param array<string, mixed>|null $values
     */
    public static function projectFromValues(CustomTable $table, string $db_table_name, $id, ?array $values): void
    {
        [$update, $reasons] = static::rowColumns($table, $db_table_name, $values);
        DB::table($db_table_name)->where('id', $id)->update($update);
        UnfitCells::logWrite($table, $id, $reasons);
    }

    /**
     * Shadow-free INSERT of whole rows (CLEANED): each row's `value` (the public value) split into its typed columns,
     * value_original and the JSON that stays, then the rows inserted as given otherwise (their other columns).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return bool the INSERT's result
     */
    public static function insertRows(CustomTable $table, string $db_table_name, array $rows): bool
    {
        $put = [];
        $logs = [];
        foreach ($rows as $row) {
            $values = Projection::decode($row['value'] ?? null);
            [$columns, $reasons] = static::rowColumns($table, $db_table_name, $values);
            $put[] = array_merge($row, $columns);
            if (count($reasons) > 0 && isset($row['id'])) {
                $logs[] = [$row['id'], $reasons];
            }
        }
        $result = count($put) === 0 ? true : DB::table($db_table_name)->insert($put);
        foreach ($logs as [$id, $reasons]) {
            UnfitCells::logWrite($table, $id, $reasons);
        }
        return $result;
    }

    /**
     * The columns to store for a row whose value is $values: the typed columns, value_original and the JSON that stays.
     *
     * @param array<string, mixed>|null $values
     * @return array<string, mixed>
     */
    public static function storedColumns(CustomTable $table, string $db_table_name, ?array $values): array
    {
        return static::rowColumns($table, $db_table_name, $values)[0];
    }

    /**
     * The typed columns, value_original and the JSON without the single-valued columns of a row whose value is $values.
     *
     * And the reasons of the cells the projection could not type.
     *
     * @param array<string, mixed>|null $values
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private static function rowColumns(CustomTable $table, string $db_table_name, ?array $values): array
    {
        $projection = Projection::of($table, $values);
        DualWriter::assertColumnsExist($db_table_name, array_keys($projection->typed()));
        $original = $projection->original();
        $update = $projection->typed();
        $update[PhysicalNaming::VALUE_ORIGINAL] = empty($original) ? null : Json::encode($original);
        $update['value'] = static::encodeJson(Projection::withoutTyped($table, $values));
        return [$update, $projection->reasons()];
    }

    /**
     * Dual-write preflight of removeKey: driver and key name.
     */
    public static function assertRemoveKeySupported(CustomTable $table, string $column_name): void
    {
        DriverSupport::require(DriverSupport::BULK_REMOVE_KEY);
        // the names the screens take (Define::RULES_REGEX_SYSTEM_NAME: a hyphen too), and letters of any language of an old
        // version: the path is quoted, a quote or a backslash would end it
        if (preg_match('/\A[\w-]+\z/u', $column_name) !== 1) {
            throw new StorageConversionException('set-based remove refused: column name is not a safe JSON path key', ['column' => $column_name]);
        }
    }

    /**
     * Dual-write projection of removeKey: on the same rows (base query, no scopes), the key's
     * typed column becomes NULL and its value_original entry is removed.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>|\Illuminate\Database\Query\Builder $query
     */
    public static function projectRemovedKey(CustomTable $table, string $db_table_name, $query, string $column_name): void
    {
        $base = $query instanceof \Illuminate\Database\Eloquent\Builder ? $query->getQuery() : $query;
        DualWriter::assertColumnsExist($db_table_name, []);
        // @phpstan-ignore-next-line ExtendedBuilderTrait
        (clone $base)->updateRemovingJsonKey(PhysicalNaming::VALUE_ORIGINAL . '->' . $column_name);

        $column = static::typedColumn($table, $column_name);
        if ($column === null) {
            return;
        }
        $pcol = PhysicalNaming::stagingColumn($column);
        if (hasColumn($db_table_name, $pcol)) {
            (clone $base)->update([$pcol => null]);
        }
    }

    /** The single-valued column with a physical type named $column_name, or null. */
    public static function typedColumn(CustomTable $table, string $column_name): ?CustomColumn
    {
        foreach ($table->custom_columns_cache as $column) {
            if ((string)$column->column_name === $column_name) {
                return PhysicalColumnType::of($column) === null ? null : $column;
            }
        }
        return null;
    }

    /** The custom table of a value table name (`exm__<suuid>`), or null. */
    public static function tableOf(string $db_table_name): ?CustomTable
    {
        if (strncmp($db_table_name, 'exm__', 5) !== 0) {
            return null;
        }
        $suuid = substr($db_table_name, 5);
        $table = CustomTable::allRecords(function ($t) use ($suuid) {
            return (string)$t->suuid === $suuid;
        })->first();
        return $table instanceof CustomTable ? $table : null;
    }
}
