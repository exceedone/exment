<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;

/**
 * Column definition changes on a table that reads physical (02 §16): create, update, delete.
 *
 * Contract. The typed column `pcol_<suuid>` is the only physical object of a column; the JSON shadow,
 * value_original and the generated index columns need no DDL (writes keep the shadow complete; index
 * columns are still handled by CustomColumn::alterColumn from the JSON). Ordering makes every failure
 * window harmless:
 *   - create: the typed column is added BEFORE the metadata row exists (no writer knows the column yet);
 *     a failed insert leaves an unreferenced empty column (reported as an orphan, removed by reconcile());
 *   - delete: the metadata row is deleted first (writers stop projecting the column), the typed column is
 *     dropped afterwards by StorageColumnDropJob (a queued job: the DROP waits for the table's metadata lock and
 *     nobody waits for it; QUEUE_CONNECTION=sync runs it inside the request); a failed or not yet run drop leaves
 *     an orphan, never a metadata row without its column.
 *   - the ADD of a typed column stays in the request: the column must exist before its metadata row does (a writer
 *     that knows the column projects it); the ALTER waits at most DdlLockTimeout seconds per try and a refusal says
 *     the table is in use (storage_conversion.message_table_busy, in the user's language; nothing is saved).
 *   - the generated index column of the "search index" (column_<suuid>, CustomColumn::alterColumn) is added or dropped
 *     here too, before the metadata row changes and with the same short wait (PhysicalSchemaManager::addIndexColumnDdl,
 *     dropIndexColumnDdl); alterColumn after the save then finds nothing to do. A switch between single and multi-valued
 *     keeps alterColumn's own DDL too (it rebuilds the index column, which has its room by then).
 * A writer that loaded the old column list in another process may fail once with a database error after
 * the column was dropped; it cannot write a wrong value (DualWriter::assertColumnsExist).
 *
 * What the application permits and what is refused here (before anything is mutated):
 *   - column_type and column_name cannot be edited by the screen (display only after creation); a changed
 *     column_name reaching the model anyway is refused; a changed column_type (a plugin's setup, the API) is refused
 *     with what to do (typeChangeRefusal) while any row holds a value for the column, and allowed while none does
 *     (a table a plugin's setup has just created): the typed column is made again for the new type, and the cells
 *     a write put in it meanwhile are made again from the JSON after the metadata is saved. TemplateImporter refuses
 *     a type change of a typed table before it writes anything, holding values or not;
 *   - a single-valued column whose type has no physical type is refused at creation, but a column type of a plugin,
 *     which keeps its value in the JSON as a multi-valued column does (PhysicalColumnType::keptInJson);
 *   - switching multiple_enabled is allowed only while NO row holds a value for the column (a value would
 *     have to move between the typed column and a JSON list; that data migration is not implemented), so
 *     existing data is never reinterpreted silently;
 *   - everything else (labels, select items, required, index_enabled, validation options) needs no DDL.
 * Serialization: a short exclusive lock on the table's storage row checks that the table still reads
 * physical (conversion transitions take the same lock, writers hold it shared); after the DDL the
 * generation is checked again. DDL itself cannot hold the lock (implicit commit), so the protection of
 * the DDL window is the ordering above plus the idempotent reconcile().
 */
final class PhysicalColumnLifecycle
{
    /** @var PhysicalSchemaManager */
    private $schema;

    /** @var array<int, array<string, mixed>> pending after-save/after-delete work, by spl_object_id of the column */
    private static $pending = [];

    public function __construct(PhysicalSchemaManager $schema)
    {
        $this->schema = $schema;
    }

    /** Whether a lifecycle step queued work for this column object (so the common JSON path never builds the service). */
    public static function hasPending(CustomColumn $column): bool
    {
        return isset(self::$pending[spl_object_id($column)]);
    }

    /**
     * @param string $operation 'create' | 'update' | 'delete'
     * @throws StorageConversionException refused before anything is mutated
     */
    public function beforeChange(CustomColumn $column, string $operation): void
    {
        $table = CustomTable::getEloquent((int)$column->custom_table_id);
        if (!($table instanceof CustomTable)) {
            return;
        }
        $generation = $this->claim($table);
        $key = spl_object_id($column);

        if ($operation === 'delete') {
            // the values are taken out after the column is gone: refused now or not at all
            StorageBulkWrite::assertRemoveKeySupported($table, (string)$column->column_name);
            if (!empty($column->suuid)) {
                // the search index column first, with the short lock wait: a refusal leaves the column as it was
                $this->schema->dropIndexColumnDdl($table, $column);
                self::$pending[$key] = ['drop' => (string)$column->suuid, 'table' => (int)$table->id, 'generation' => $generation];
            }
            return;
        }

        if ($operation === 'create') {
            if (is_nullorempty($column->suuid)) {
                $column->suuid = short_uuid(); // the typed column is named from it, before the row exists
            }
            $this->schema->refuseOverTheIndexes($table, $column);
            $this->addTyped($table, $column, $generation);
            // the search index column before the row says it exists: a column that has no room in the row is refused here,
            // and nothing of it is kept. A column of several values has one without the search index too (a filter reads it)
            if (boolval($column->index_enabled) || $column->isMultipleEnabled()) {
                $this->addIndexColumnOrTakeBack($table, $column);
                if (!$column->isMultipleEnabled()) {
                    // the index of the typed column, after the row is saved (afterChange)
                    self::$pending[$key] = ['ensure_index' => true, 'table' => (int)$table->id];
                }
            }
            $this->removeValuesOfHalfDeleted($table, $column, $generation);
            return;
        }

        // update
        if ($column->isDirty('column_name')) {
            throw new StorageConversionException('column change refused: column_name cannot change on a table that reads physical', ['column' => $column->column_name]);
        }
        if ($column->isDirty('column_type')) {
            // the screen never offers it; a plugin or the API: refused with what to do while a row holds a value (the
            // value would have to be converted to the new type: not implemented), allowed while none does
            if ($this->holdsValues($table, (string)$column->column_name)) {
                throw new \Exceedone\Exment\Exceptions\StorageTypeChangeRefusedException(
                    static::typeChangeRefusal($column, strval($column->getOriginal('column_type')), strval($column->column_type)),
                    ['column' => $column->column_name, 'reason' => 'column_type cannot change on a table that reads physical while the column holds values']
                );
            }
            $this->retype($table, $column, $generation);
            return;
        }
        $old = (new CustomColumn())->forceFill($column->getOriginal());
        $wasMulti = $old->isMultipleEnabled();
        $isMulti = \Exceedone\Exment\Services\SeveralToOne::willTakeSeveral($column);
        if ($wasMulti === $isMulti) {
            // the search index turned on or off: its column first, with the short lock wait (CustomColumn::alterColumn
            // after the save then finds nothing to do); a refusal leaves the column as it was
            $wasIndexed = boolval($old->index_enabled);
            $isIndexed = boolval($column->index_enabled);
            if ($isIndexed && !$wasIndexed) {
                $this->schema->refuseOverTheIndexes($table, $column);
                $this->schema->addIndexColumnDdl($table, $column);
                if (!$isMulti) {
                    self::$pending[$key] = ['ensure_index' => true, 'table' => (int)$table->id];
                }
            } elseif (!$isIndexed && $wasIndexed) {
                $this->schema->dropIndexColumnDdl($table, $column);
            }
            return;
        }
        if ($this->holdsValues($table, (string)$column->column_name)) {
            // the data would have to move between the typed column and a JSON list. No details: the screen shows the message
            throw new StorageConversionException(strval(exmtrans('custom_column.storage_multiple_change_refused', [
                'column' => strval($column->column_view_name ?: $column->column_name),
            ])));
        }
        if ($isMulti) {
            $this->schema->refuseOverTheIndexes($table, $column);
            // single -> multi: the index column is needed now (the values are in the JSON); without room for it, refused here
            if (boolval($column->index_enabled)) {
                $this->schema->addIndexColumnDdl($table, $column);
            }
            // the typed column is no longer written; dropped after the metadata is saved
            self::$pending[$key] = ['drop' => (string)$column->suuid, 'table' => (int)$table->id, 'generation' => $generation];
        } else {
            // multi -> single: the typed column must exist before the metadata says single-valued
            $this->schema->refuseOverTheIndexes($table, $column);
            $this->addTyped($table, $column, $generation);
            if (boolval($column->index_enabled)) {
                // the index of the typed column, after the row is saved (afterChange)
                self::$pending[$key] = ['ensure_index' => true, 'table' => (int)$table->id];
            }
        }
    }

    /**
     * The message of a refused change of the type of a column of a typed table: one plain sentence with the column and
     * the two types (the screen shows it; the internal reason goes to the log).
     */
    public static function typeChangeRefusal(CustomColumn $column, string $oldType, string $newType): string
    {
        $label = function (string $type): string {
            $text = exmtrans('custom_column.column_type_options.' . $type);
            return is_string($text) && $text !== '' ? $text : $type;
        };
        return strval(exmtrans('custom_column.storage_type_change_refused', [
            'column' => strval($column->column_view_name ?: $column->column_name),
            'old' => $label($oldType),
            'new' => $label($newType),
        ]));
    }

    /** After the column row was saved: work that must follow the metadata (dropping a typed column). */
    public function afterChange(CustomColumn $column): void
    {
        $this->runPending($column);
    }

    /** After the column row was deleted. */
    public function afterDeleted(CustomColumn $column): void
    {
        $this->runPending($column);
    }

    /**
     * Bring the live schema to the definition: add what is missing, drop typed columns no column owns.
     * Idempotent; the recovery of an interrupted lifecycle step (an orphan after a failed drop or insert).
     *
     * @return array{added: array<int, string>, dropped: array<int, string>}
     * @throws StorageConversionException
     */
    public function reconcile(CustomTable $table, ?int $actorUserId = null): array
    {
        $generation = $this->claim($table);
        $added = [];
        $dropped = [];
        $this->schema->ensureValueOriginal($table);
        $byName = [];
        foreach ($table->custom_columns_cache as $column) {
            if (!$column->isMultipleEnabled() && !empty($column->suuid) && PhysicalColumnType::of($column) !== null) {
                $byName[PhysicalNaming::stagingColumn($column)] = $column;
            }
        }
        foreach ($this->schema->plan($table)->toAdd() as $entry) {
            if (isset($byName[$entry['staging_column']])) {
                $this->schema->addColumnDdl($table, $byName[$entry['staging_column']]);
                $added[] = (string)$entry['staging_column'];
            }
        }
        foreach ($this->schema->orphanStagingColumns($table) as $orphan) {
            if ($this->schema->dropColumnDdl($table, substr($orphan, strlen(PhysicalNaming::STAGING_PREFIX)))) {
                $dropped[] = $orphan;
            }
        }
        $plan = $this->schema->plan($table);
        if (!$plan->isProvisionable() || !empty($plan->toAdd()) || ($plan->valueOriginal()['action'] ?? null) !== 'exists') {
            throw new StorageConversionException('the live schema still does not match the table definition', ['blockers' => $plan->blockers()]);
        }
        $this->assertFence($table, $generation);
        $state = TableStorage::fresh($table)->state();
        StorageAudit::record((int)$table->id, $state, $state, $generation, $generation,
            ['operation' => 'reconcile_schema', 'added' => $added, 'dropped' => $dropped], $actorUserId);
        return ['added' => $added, 'dropped' => $dropped];
    }

    // ------------------------------------------------------------------ internals

    /**
     * The type of a column that holds no value changes: its typed column is dropped and added again for the new type
     * (the same name, pcol_<suuid>), before the metadata row says the new type. A new type without a typed column is
     * refused first, as at creation, with nothing changed. A write of the old metadata in another process between the
     * check and the save may have put a cell in the new column: the cells are made again from the JSON after the save
     * (runPending: reproject).
     */
    private function retype(CustomTable $table, CustomColumn $column, int $generation): void
    {
        $old = (new CustomColumn())->forceFill($column->getOriginal());
        $newTyped = !$column->isMultipleEnabled() && !PhysicalColumnType::keptInJson($column);
        if ($newTyped && PhysicalColumnType::of($column) === null) {
            throw new StorageConversionException("column change refused: column type {$column->column_type} has no physical type", ['column' => $column->column_name]);
        }
        if (!$old->isMultipleEnabled() && PhysicalColumnType::of($old) !== null && !empty($column->suuid)) {
            $this->schema->dropColumnDdl($table, (string)$column->suuid);
            $this->assertFence($table, $generation);
        }
        if ($newTyped) {
            try {
                $this->addTyped($table, $column, $generation);
            } catch (StorageConversionException $ex) {
                // no room for the new type: the typed column of the old one again (it held no value)
                if (!$old->isMultipleEnabled() && PhysicalColumnType::of($old) !== null) {
                    try {
                        $this->schema->addColumnDdl($table, $old);
                        app(StorageAutoIndexer::class)->ensureSearchIndex($table, $old);
                    } catch (\Throwable $e) {
                        // the table is in use: said is why the change was refused; reconcile() makes the column
                        \Illuminate\Support\Facades\Log::warning('storage: the typed column of the old type was not made again (table ' . $table->id . ', column ' . $column->column_name . ', ' . get_class($e) . ')');
                    }
                }
                throw $ex;
            }
            self::$pending[spl_object_id($column)] = ['reproject' => (string)$column->column_name, 'table' => (int)$table->id, 'generation' => $generation];
        }
    }

    /**
     * The cells of one column made again from the JSON of every row that holds a value for it (a retyped column: rows
     * written between the check and the save of the metadata).
     */
    private function reproject(CustomTable $table, string $columnName): void
    {
        // no JSON copy to make the cells from (cleaned): a write between the check and the save wrote the typed column
        // itself
        if (TableStorage::fresh($table)->writesWithoutShadow()) {
            return;
        }
        if (!$this->holdsValues($table, $columnName)) {
            return;
        }
        $db = getDBTableName($table);
        $path = '$."' . $columnName . '"';
        $ids = PhysicalSchemaManager::driverFamily() === 'sqlsrv'
            ? PhysicalSchemaManager::storedRows($db)->whereRaw('(JSON_VALUE([value], ?) IS NOT NULL OR JSON_QUERY([value], ?) IS NOT NULL)', [$path, $path])->pluck('id')
            : PhysicalSchemaManager::storedRows($db)->whereRaw('JSON_EXTRACT(`value`, ?) IS NOT NULL', [$path])->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($table, $db, $id, $columnName) {
                StorageBulkWrite::projectKey($table, $db, $id, $columnName);
            });
        }
    }

    private function addTyped(CustomTable $table, CustomColumn $column, int $generation): void
    {
        $this->schema->addColumnDdl($table, $column);
        $this->assertFence($table, $generation);
    }

    /**
     * The index column of a new column. Refused: what was made of the column goes again, the typed column too - nobody
     * knows it, and it takes room in the row.
     *
     * @throws StorageConversionException
     */
    private function addIndexColumnOrTakeBack(CustomTable $table, CustomColumn $column): void
    {
        try {
            $this->schema->addIndexColumnDdl($table, $column);
        } catch (StorageConversionException $ex) {
            $this->takeBack($table, $column);
            throw $ex;
        }
    }

    /** What was made of a new column that is refused goes again. */
    private function takeBack(CustomTable $table, CustomColumn $column): void
    {
        try {
            $this->schema->dropIndexColumnDdl($table, $column);
            $this->schema->dropColumnDdl($table, (string)$column->suuid);
        } catch (\Throwable $e) {
            // stays an orphan that is never read; reconcile() takes it away
            \Illuminate\Support\Facades\Log::warning('storage: what was made of a refused column was not taken back (table ' . $table->id . ', ' . get_class($e) . ')');
        }
    }

    /**
     * Release candidates before 8.0.0-rc.27 stopped half way when a column with a hyphen in its name was deleted: the column was
     * gone, its values stayed in the JSON and its typed column stayed. Made again with that name, the new typed column is empty
     * and a record whose JSON says otherwise cannot be saved. Those values go now, as when a column is deleted
     * (CustomColumn::deleted). Only then: a name with a hyphen, on a table with a typed column that no column owns; values under
     * the name of a new column that came another way (a plugin) are not touched. The last step: when it fails, the new column is
     * refused, and nothing of it is kept.
     */
    private function removeValuesOfHalfDeleted(CustomTable $table, CustomColumn $column, int $generation): void
    {
        $name = (string)$column->column_name;
        if (!str_contains($name, '-') || !DriverSupport::supports(DriverSupport::BULK_REMOVE_KEY)
            || empty(array_diff($this->schema->orphanStagingColumns($table), [PhysicalNaming::stagingColumn($column)]))) {
            return;
        }
        try {
            $rows = $this->rowsWithKey($table, $name);
            if ($rows === 0) {
                return;
            }
            \Exceedone\Exment\Model\ValueBulkWriter::removeKey($table->getValueQuery(), $name);
        } catch (\Throwable $ex) {
            unset(self::$pending[spl_object_id($column)]);
            $this->takeBack($table, $column);
            throw $ex;
        }
        // no value
        \Illuminate\Support\Facades\Log::info("storage: the values of a column deleted half way before were taken away when the column was made again (table {$table->table_name}, column $name, $rows records)");
        try {
            $state = TableStorage::fresh($table)->state();
            StorageAudit::record((int)$table->id, $state, $state, $generation, $generation,
                ['operation' => 'half_deleted_values_removed', 'column' => $name, 'rows' => $rows]);
        } catch (\Throwable $ex) {
            // the values are gone: the column is made all the same
            \Illuminate\Support\Facades\Log::warning('storage: the record of the values taken away was not written (table ' . $table->id . ', ' . get_class($ex) . ')');
        }
    }

    /** The number of rows, the deleted ones too, whose JSON or value_original holds the key (a table without the JSON copy has it in the latter). */
    private function rowsWithKey(CustomTable $table, string $name): int
    {
        $db = getDBTableName($table);
        $path = '$."' . $name . '"';
        $columns = array_filter(['value', PhysicalNaming::VALUE_ORIGINAL], fn (string $c): bool => DB::connection()->getSchemaBuilder()->hasColumn($db, $c));
        return PhysicalSchemaManager::storedRows($db)->where(function ($query) use ($columns, $path) {
            foreach ($columns as $c) {
                $c = DB::connection()->getQueryGrammar()->wrap($c);
                if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
                    $query->orWhereRaw("(JSON_VALUE($c, ?) IS NOT NULL OR JSON_QUERY($c, ?) IS NOT NULL)", [$path, $path]);
                } else {
                    $query->orWhereRaw("JSON_EXTRACT($c, ?) IS NOT NULL", [$path]);
                }
            }
        })->count();
    }

    private function runPending(CustomColumn $column): void
    {
        $key = spl_object_id($column);
        if (!isset(self::$pending[$key])) {
            return;
        }
        $work = self::$pending[$key];
        unset(self::$pending[$key]);
        $table = CustomTable::getEloquent((int)$work['table']);
        if (!($table instanceof CustomTable)) {
            return;
        }
        if (isset($work['ensure_index'])) {
            // a column of the search index on a table reading physical: the index of its typed column now (the search
            // reads the typed column; without the index it read every row). A failure is logged, the change stays.
            app(StorageAutoIndexer::class)->ensureSearchIndex($table, $column);
            return;
        }
        if (isset($work['reproject'])) {
            // the metadata says the new type now: the columns of the table are read again for the projection
            System::clearCache();
            $table = CustomTable::getEloquent((int)$work['table']);
            if ($table instanceof CustomTable) {
                $this->reproject($table, (string)$work['reproject']);
                // the index of the typed column went with it, and a long text is sorted by a column made from it
                app(StorageAutoIndexer::class)->ensureSearchIndex($table, $column);
            }
            return;
        }
        // The DROP waits for the metadata lock of the table; in a job nobody waits for it and a wait that ends is tried
        // again later (StorageColumnDropJob). The metadata is already saved: until the job ran, the typed column is an
        // unreferenced orphan (never read), and a job that never ran (no queue worker) is made up by reconcile().
        // With QUEUE_CONNECTION=sync the job runs here, as the DROP did before (a failure is recorded in the audit by the job).
        // Its failure is not the user's: the metadata change is saved (MySQL / MariaDB committed it with the DDL before),
        // the typed column stays an orphan that is never read, and "reconcile" removes it. Telling "refused" would say
        // the change was not made when it was.
        try {
            \Exceedone\Exment\Jobs\StorageColumnDropJob::dispatch((int)$table->id, (string)$work['drop'], (int)$work['generation']);
        } catch (StorageConversionException $ex) {
            \Illuminate\Support\Facades\Log::warning('hybrid storage: the typed column of a deleted column was not dropped; it stays an orphan until reconcile: ' . $ex->getMessage());
        }
    }

    /**
     * The table must still read physical; takes the exclusive storage lock briefly (waits for writes in
     * flight, excludes a concurrent transition) and returns the generation to fence against.
     *
     * @throws StorageConversionException
     */
    private function claim(CustomTable $table): int
    {
        return DB::transaction(function () use ($table) {
            $locked = TableStorage::lockedForTransition((int)$table->id);
            // physical_read, or cleaned (no JSON copy: a new table physical only, PhysicalOnlyDefault)
            if (!PhysicalOnlyDefault::isSettled($locked)) {
                throw new StorageConversionException("column change refused: table storage is {$locked->mode()}/{$locked->state()}", ['storage' => $locked->toArray()]);
            }
            return $locked->generation();
        });
    }

    /** @throws StorageConversionException */
    private function assertFence(CustomTable $table, int $generation): void
    {
        $now = TableStorage::fresh($table);
        if (!PhysicalOnlyDefault::isSettled($now) || $now->generation() !== $generation) {
            throw new StorageConversionException('column change refused: the table storage changed while the schema was being changed', ['storage' => $now->toArray()]);
        }
    }

    /**
     * Whether any row - soft-deleted ones included - holds a value for the column in the JSON shadow
     * (complete on a table that reads physical). A JSON null counts as a value: conservative.
     * A table without the JSON copy (cleaned): also its typed column and value_original.
     */
    public function holdsValues(CustomTable $table, string $columnName): bool
    {
        if (!preg_match('/\A[a-zA-Z0-9_-]+\z/', $columnName)) {
            throw new \InvalidArgumentException('Invalid column name');
        }
        $db = getDBTableName($table);
        $path = '$."' . $columnName . '"';
        if (TableStorage::fresh($table)->writesWithoutShadow() && PhysicalSchemaManager::driverFamily() !== 'sqlsrv') {
            $query = PhysicalSchemaManager::storedRows($db)->where(function ($query) use ($db, $path, $columnName, $table) {
                $query->whereRaw('JSON_EXTRACT(`value`, ?) IS NOT NULL', [$path]);
                $schema = DB::connection()->getSchemaBuilder();
                if ($schema->hasColumn($db, PhysicalNaming::VALUE_ORIGINAL)) {
                    $query->orWhereRaw('JSON_EXTRACT(' . DB::connection()->getQueryGrammar()->wrap(PhysicalNaming::VALUE_ORIGINAL) . ', ?) IS NOT NULL', [$path]);
                }
                $column = CustomColumn::getEloquent($columnName, $table);
                if ($column instanceof CustomColumn && !empty($column->suuid)) {
                    $typed = PhysicalNaming::stagingColumn($column);
                    if ($schema->hasColumn($db, $typed)) {
                        $query->orWhereNotNull($typed);
                    }
                }
            });
            return $query->exists();
        }
        if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            return PhysicalSchemaManager::storedRows($db)->whereRaw('(JSON_VALUE([value], ?) IS NOT NULL OR JSON_QUERY([value], ?) IS NOT NULL)', [$path, $path])->exists();
        }
        return PhysicalSchemaManager::storedRows($db)->whereRaw('JSON_EXTRACT(`value`, ?) IS NOT NULL', [$path])->exists();
    }
}
