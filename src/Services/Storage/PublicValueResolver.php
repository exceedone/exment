<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;

/**
 * The public `value` of a custom value (02 §15.2 publicValue), used by the `value` accessor and
 * therefore by getValue / setValue, toArray / API, revisions read through the model, exports and
 * every caller of `$model->value`.
 *
 * - Table not reading physical: the stored JSON, unchanged.
 * - Table reading physical, row as loaded (not new, `value` not changed in memory):
 *     single-valued typed column c: value_original[c] if present, else render(type, pcol_c) when
 *     not NULL, else absent; multi-valued columns and every other (unknown, retained) key: the
 *     JSON value. Key order follows the JSON.
 * - Partial select (a typed column or value_original not loaded): never read as NULL and never
 *   reloaded per row. While the JSON shadow is complete (every reachable state - no cleanup
 *   exists), the JSON shadow is returned: it equals publicValue by the write protocol. Without a
 *   complete shadow it throws (unreachable now; explicit for the cleanup block).
 * - A new model or a `value` changed in memory: the JSON being written (what the next save's
 *   projection will mirror), not a reconstruction from the loaded typed columns.
 */
final class PublicValueResolver
{
    /**
     * @param array<string, mixed>|null $json the decoded `value` attribute
     * @return array<string, mixed>|null
     */
    public static function resolve(CustomValue $model, ?array $json): ?array
    {
        $table = $model->custom_table;
        if (!($table instanceof CustomTable)) {
            return $json;
        }
        return static::resolveWith($model, $json, static::plan($table));
    }

    /**
     * resolve() with the plan of the row's table (plan()) already in hand: the accessor of `value` reads the table and
     * its plan once per row and gives them here.
     *
     * @param array<string, mixed>|null $json the decoded `value` attribute
     * @param array{storage: TableStorage, readsPhysical: bool, wayBack: bool, typed: array<string, array{pcol: string, type: string}>, encrypted: array<int, string>, decimals: array<int, string>} $plan
     * @return array<string, mixed>|null
     */
    public static function resolveWith(CustomValue $model, ?array $json, array $plan): ?array
    {
        if (!$model->storageReadsPhysical()) {
            if (!$model->exists || $model->valueChangedInMemory()) {
                return $json;
            }
            $raw = $model->storedAttributes();
            if (!array_key_exists(PhysicalNaming::VALUE_ORIGINAL, $raw) || static::formRead($model->custom_table, $json, $raw) !== 'typed') {
                return $json;
            }
            // only the typed columns have values. Read while they were the values: these are the ones of the record then
            if ($model->wasReadPhysical()) {
                return static::completeStored($model->custom_table, $json, $raw);
            }
            // else: this process may not know yet that the table was converted; or a person emptied the record after a
            // conversion was cancelled, and the typed columns hold what they held then. The state and the row are asked again
            if (!$model->readRowAgain()) {
                // written late, on the way back: shown whole (LateRows)
                $late = $plan['wayBack'] ? static::ofLateTyped($model, $json, $plan['typed']) : $json;
                $model->shownWithoutTyped = $late === $json;
                $model->shownFromTyped = $late !== $json;
                return $late;
            }
            return static::resolveAgain($model);
        }
        $storage = $plan['storage'];
        if (!$model->exists || $model->valueChangedInMemory()) {
            return $json;
        }
        if ($model->readBeforeAChange()) {
            $raw = $model->storedAttributes();
            if (!$model->wasReadPhysical() && static::formRead($model->custom_table, $json, $raw) === 'typed' && $model->readRowAgain()) {
                return static::resolveAgain($model); // as above: the row itself does not say it
            }
            return static::ofFormRead($model->custom_table, $json, $raw, $model->wasReadPhysical());
        }

        $attributes = $model->storedAttributes();
        $columns = $plan['typed'];
        $loaded = array_key_exists(PhysicalNaming::VALUE_ORIGINAL, $attributes);
        foreach ($columns as $c) {
            $loaded = $loaded && array_key_exists($c['pcol'], $attributes);
        }
        if (!$loaded || static::isWrittenAsJson($columns, $json, $attributes)) {
            // a row of before the conversion (an old snapshot of a long transaction, a cursor opened before): whole in its JSON
            if ($storage->hasCompleteShadow() || ($json !== null && count(array_intersect_key($json, $columns)) > 0)) {
                return $json;
            }
            if (!array_key_exists('value', $attributes)) {
                // `value` was not asked for (select('id')): none, as on a JSON table
                return $json;
            }
            throw static::notSelected($model);
        }
        return static::assemble($columns, $json, $attributes);
    }

    /**
     * The value of a row of a table that went back to JSON: the JSON, and of a row written late, as on a table without the
     * copy (LateRows), with the values of its typed columns. A row a person emptied has none there either.
     *
     * @param array<string, mixed>|null $json
     * @param array<string, array{pcol: string, type: string}> $columns
     * @return array<string, mixed>|null
     */
    private static function ofLateTyped(CustomValue $model, ?array $json, array $columns): ?array
    {
        if (!$model->exists || $model->valueChangedInMemory()) {
            return $json;
        }
        return static::lateTyped($model, $json, $columns, $model->getAttributes());
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, array{pcol: string, type: string}> $columns
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null
     */
    private static function lateTyped(CustomValue $model, ?array $json, array $columns, array $raw): ?array
    {
        $table = $model->custom_table;
        return $table instanceof CustomTable && LateRows::wholeRow($columns, $json, $raw) === LateRows::TYPED_SIDE ? static::completeStored($table, $json, $raw) : $json;
    }

    /**
     * The public value of a stored row read without the model (the cleanup and rehydrate runs, exment:storage-clean):
     * the same as the `value` of the row loaded as a model of a table that reads physical (resolveWith). $raw must hold
     * `value`, value_original and every typed column of the table.
     *
     * @param array<string, mixed> $raw the stored columns of the row
     * @return array<string, mixed>|null
     */
    public static function publicOfStored(CustomTable $table, array $raw): ?array
    {
        return static::assemble(static::typedColumns($table), Projection::decode($raw['value'] ?? null), $raw);
    }

    /**
     * The JSON copy of the single-valued columns a stored row would have (as the JSON of a table with the copy holds
     * them: an encrypted column stays encrypted): column_name => value, a column without a value left out. From the
     * typed columns and value_original in $raw (completeStored of an empty JSON).
     *
     * @param array<string, mixed> $raw the stored columns of the row (value_original and every typed column)
     * @return array<string, mixed>
     */
    public static function copyOfStored(CustomTable $table, array $raw): array
    {
        return static::completeStored($table, [], $raw) ?? [];
    }

    /**
     * The public value from the JSON, value_original and the typed columns of one row (resolveWith).
     *
     * @param array<string, array{pcol: string, type: string}> $columns
     * @param array<string, mixed>|null $json
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>|null
     */
    private static function assemble(array $columns, ?array $json, array $attributes): ?array
    {
        // value_original holds only the values a typed column cannot give back as they were written; most rows have
        // none (NULL, or an empty object once its last key was removed): nothing to decode then
        $original = static::isEmptyJson($attributes[PhysicalNaming::VALUE_ORIGINAL])
            ? [] : (Projection::decode($attributes[PhysicalNaming::VALUE_ORIGINAL]) ?? []);
        // the driver is asked once per row (before the first value rendered, as render() did), not once per column
        $driverChecked = false;
        $public = $json ?? [];
        $any = false;
        foreach ($columns as $name => $c) {
            if (array_key_exists($name, $original)) {
                $any = true;
                $public[$name] = $original[$name];
                continue;
            }
            $typed = $attributes[$c['pcol']];
            if ($typed === null) {
                unset($public[$name]);
                continue;
            }
            if (!$driverChecked) {
                DriverSupport::require(DriverSupport::VERIFY);
                $driverChecked = true;
            }
            $any = true;
            $public[$name] = PublicValueRenderer::renderSupported($c['type'], $typed);
        }
        // no typed column has a value, and the JSON has: a row written in the form of before, after the table was converted
        // (LateRows). Its values are the ones of the JSON; the next save of it writes it in the form of now.
        if (!$any && $json !== null && LateRows::wholeRow($columns, $json, $attributes) === LateRows::JSON_SIDE) {
            return $json;
        }
        return ($json === null && empty($public)) ? null : $public;
    }

    /**
     * The JSON of a row as it was loaded (its original `value`, decoded by the caller), with every single-valued
     * column whose key it does not have taken from the typed column and value_original the row was loaded with, in
     * their stored form (as the JSON copy holds them: an encrypted column stays encrypted). For the places that read
     * the row as it was loaded rather than through the `value` accessor (the values a save keeps when a form does not
     * send them, the old value of a revision, the encrypted values a form leaves empty) on a table whose JSON keeps
     * no copy of the single-valued columns.
     *
     * Only where ShadowlessRead applies (the switch on, or a table that writes no JSON copy), on a loaded row of a table that reads physical whose value_original was loaded;
     * otherwise, and for a key the JSON has (null included), the JSON as given. A column whose typed column was not
     * loaded (a partial select) is left as it is. A row that has its JSON copy is given back unchanged.
     *
     * @param array<string, mixed>|null $json the decoded original `value`
     * @return array<string, mixed>|null
     */
    public static function withLoadedTyped(CustomValue $model, ?array $json): ?array
    {
        $table = $model->custom_table;
        if ($model->exists && !$model->storageReadsPhysical() && $table instanceof CustomTable) {
            $plan = static::plan($table);
            return $plan['wayBack'] ? static::lateTyped($model, $json, $plan['typed'], $model->getRawOriginal()) : $json;
        }
        if (!$model->exists || !$model->storageReadsPhysical() || !ShadowlessRead::appliesTo($table)) {
            return $json;
        }
        if (!($table instanceof CustomTable)) {
            return $json;
        }
        return static::completeStored($table, $json, $model->getRawOriginal());
    }

    /**
     * The JSON of a stored row with every single-valued column whose key it does not have taken from the typed column
     * and value_original of the row, in their stored form (as the JSON copy holds them: an encrypted column stays
     * encrypted). The keys the JSON has (null included) are kept as they are; a column whose typed column is not in
     * $raw is left out; without value_original in $raw, the JSON as given. For the rows read without the model (an
     * archive of a table whose JSON keeps no copy) and for withLoadedTyped().
     *
     * @param array<string, mixed>|null $json the decoded `value` of the row
     * @param array<string, mixed> $raw the stored columns of the row (its typed columns and value_original)
     * @return array<string, mixed>|null
     */
    public static function completeStored(CustomTable $table, ?array $json, array $raw): ?array
    {
        if (!array_key_exists(PhysicalNaming::VALUE_ORIGINAL, $raw)) {
            return $json;
        }
        $original = null;
        $public = $json ?? [];
        foreach (static::typedColumns($table) as $name => $c) {
            if (array_key_exists($name, $public) || !array_key_exists($c['pcol'], $raw)) {
                continue;
            }
            if ($original === null) {
                $original = static::isEmptyJson($raw[PhysicalNaming::VALUE_ORIGINAL])
                    ? [] : (Projection::decode($raw[PhysicalNaming::VALUE_ORIGINAL]) ?? []);
            }
            if (array_key_exists($name, $original)) {
                $public[$name] = $original[$name];
                continue;
            }
            if ($raw[$c['pcol']] === null) {
                continue;
            }
            $public[$name] = PublicValueRenderer::render($c['type'], $raw[$c['pcol']]);
        }
        return ($json === null && count($public) === 0) ? null : $public;
    }

    /**
     * The single-valued columns of a loaded row whose key is in its JSON `value`, on a table that writes no JSON copy
     * of them (CLEANED): Exment never writes such a key there, so one that is there was written around Exment (a
     * plugin or an SQL changing `value->`), and reads show the typed column, not it. A save would write over it and
     * drop it: the save is refused instead (ISS00064 H-07, the check of a table without the JSON copy).
     *
     * Looks at the row as it was loaded (the raw original `value`), never at what is assigned in memory. A new row,
     * a row loaded without `value`, or a table that is not CLEANED: nothing found (in CLEANING a row the cleanup run
     * has not reached yet still has its copy: divergentColumns() checks it).
     *
     * @param TableStorage|null $storage the storage of the table as the save locked it (default: as the model holds it)
     * @return string[] column names
     */
    public static function shadowCopies(CustomValue $model, ?TableStorage $storage = null): array
    {
        $table = $model->custom_table;
        if (!$model->exists || !($table instanceof CustomTable) || !($storage ?? TableStorage::fromModel($table))->isCleaned()) {
            return [];
        }
        $raw = $model->getRawOriginal();
        if (!array_key_exists('value', $raw)) {
            return [];
        }
        $json = Projection::decode($raw['value']) ?? [];
        // the whole row was written late (LateRows): its values are the ones shown, this save writes it in the form of now
        if (LateRows::wholeRow(static::typedColumns($table), $json, $raw) === LateRows::JSON_SIDE) {
            return [];
        }
        $found = [];
        foreach (array_keys(static::typedColumns($table)) as $name) {
            if (array_key_exists($name, $json)) {
                $found[] = (string)$name;
            }
        }
        return $found;
    }

    /**
     * Whether a stored JSON text decodes to nothing (Projection::decode gives null or an empty array): NULL, '', and
     * the texts an empty object or array is stored as.
     *
     * @param mixed $stored
     */
    private static function isEmptyJson($stored): bool
    {
        return $stored === null || $stored === '' || $stored === '{}' || $stored === '[]' || $stored === 'null';
    }

    /**
     * What every row of a table needs to read its public value, worked out once per table and not once per row
     * (ISS00064: a full CSV export of a converted table of 500,000 rows was 18-19% slower than the same table in JSON,
     * nearly all of it PHP): the storage metadata of the table (TableStorage::fromModel), whether it reads the typed
     * columns, the typed columns (typedColumns) and the names of the encrypted columns (EncryptedColumns::namesOf).
     *
     * Kept with the table model (WeakMap) while the storage metadata the model holds (mode, state, generation) and its
     * list of columns (the cached collection custom_columns_cache) stay the same: a table read again (the cache
     * cleared, a transition, a column added or changed and saved) gets a new plan, so it says what fromModel(),
     * typedColumns() and namesOf() would say of the same model.
     *
     * @return array{storage: TableStorage, readsPhysical: bool, wayBack: bool, typed: array<string, array{pcol: string, type: string}>, encrypted: array<int, string>, decimals: array<int, string>}
     */
    public static function plan(CustomTable $table): array
    {
        TableStorage::keepCurrent($table);
        $attributes = $table->getAttributes();
        $columns = $table->custom_columns_cache;
        $key = [
            $attributes['id'] ?? null,
            $attributes['storage_mode'] ?? null,
            $attributes['storage_state'] ?? null,
            $attributes['storage_generation'] ?? null,
        ];
        if (static::$plans === null) {
            static::$plans = new \WeakMap();
        }
        $entry = static::$plans[$table] ?? null;
        if ($entry !== null && $entry['columns'] === $columns && $entry['key'] === $key) {
            return $entry['plan'];
        }

        static::$planBuilds++;
        $storage = TableStorage::fromModel($table);
        $readsPhysical = $storage->readsPhysical();
        $plan = [
            'storage' => $storage,
            'readsPhysical' => $readsPhysical,
            // reads its JSON again, and a row may have been written late without its values in it (LateRows)
            'wayBack' => LateRows::onTheWayBack($storage),
            'typed' => static::typedColumns($table),
            'encrypted' => \Exceedone\Exment\Services\Encryption\EncryptedColumns::namesOf($table),
            // the decimal and currency columns: a value stored in the exponent form ("5.0E-5") is read as plain text
            'decimals' => static::decimalColumns($table),
        ];
        static::$plans[$table] = ['columns' => $columns, 'key' => $key, 'plan' => $plan];
        return $plan;
    }

    /**
     * The names of the decimal and currency columns of a table (DecimalText::plainIfExponent).
     *
     * @return array<int, string>
     */
    private static function decimalColumns(CustomTable $table): array
    {
        $names = [];
        foreach ($table->custom_columns_cache as $column) {
            if (in_array((string)$column->column_type, [\Exceedone\Exment\Enums\ColumnType::DECIMAL, \Exceedone\Exment\Enums\ColumnType::CURRENCY], true)) {
                $names[] = (string)$column->column_name;
            }
        }
        return $names;
    }

    /** @var \WeakMap<CustomTable, array{columns: mixed, key: array<int, mixed>, plan: array{storage: TableStorage, readsPhysical: bool, wayBack: bool, typed: array<string, array{pcol: string, type: string}>, encrypted: array<int, string>, decimals: array<int, string>}}>|null */
    private static $plans;

    /** @var int how many times plan() worked a plan out (not taken from what it kept); read by the tests */
    private static $planBuilds = 0;

    /** How many times plan() worked a plan out since the process started (the tests: once per table, not per row). */
    public static function planBuilds(): int
    {
        return static::$planBuilds;
    }

    /**
     * The typed columns of a loaded row of a table that reads physical whose JSON says something
     * else than they do: a writer that went around Exment (a plugin or an SQL changing `value->`)
     * changed the JSON and not the typed column. Reads show the typed column, so a screen that
     * saves the row would write the old value back over that change (ISS00064 H-07). The same
     * comparison as the verifier's "public value" (StorageVerifier).
     *
     * Looks at the row as it was loaded (raw originals), never at what is assigned in memory. A row
     * not loaded with its typed columns (a partial select), a new row, or a table that does not
     * read physical: nothing found.
     *
     * @param TableStorage|null $storage the storage of the table as the save locked it (default: as the model holds it)
     * @return string[] column names
     */
    public static function divergentColumns(CustomValue $model, ?TableStorage $storage = null): array
    {
        if (!$model->exists || !$model->storageReadsPhysical()) {
            return [];
        }
        $raw = $model->getRawOriginal();
        if (!array_key_exists('value', $raw) || !array_key_exists(PhysicalNaming::VALUE_ORIGINAL, $raw)) {
            return [];
        }
        $columns = static::typedColumns($model->custom_table);
        foreach ($columns as $c) {
            if (!array_key_exists($c['pcol'], $raw)) {
                return [];
            }
        }

        $json = Projection::decode($raw['value']) ?? [];
        if (LateRows::wholeRow($columns, $json, $raw) !== null) {
            return []; // written late, not changed outside Exment: shown with its values, this save writes both sides
        }
        $original = Projection::decode($raw[PhysicalNaming::VALUE_ORIGINAL]) ?? [];
        // a key missing from the JSON is no copy of the column, not a change made outside Exment (ShadowlessRead; the
        // rows of a table whose copy is being taken out or written back)
        $missingIsNoCopy = ShadowlessRead::enabled() || ($storage ?? TableStorage::fromModel($model->custom_table))->rowsMayLackCopy();
        $divergent = [];
        foreach ($columns as $name => $c) {
            if ($missingIsNoCopy && !array_key_exists($name, $json)) {
                continue;
            }
            $expected = array_key_exists($name, $json) ? $json[$name] : null;
            if (array_key_exists($name, $original)) {
                $public = $original[$name];
            } elseif ($raw[$c['pcol']] !== null) {
                $public = PublicValueRenderer::render($c['type'], $raw[$c['pcol']]);
            } else {
                $public = null;
            }
            if (json_encode($expected) === json_encode($public)) {
                continue;
            }
            if (!array_key_exists($name, $original) && static::sameValueInAnotherForm($c['type'], $expected, $raw[$c['pcol']])) {
                continue;
            }
            $divergent[] = (string)$name;
        }
        return $divergent;
    }

    /**
     * Whether a JSON value that is not the text of its typed column is still the same value, only written
     * in another form: "1900.00", "1.9E+3" or 1900 for a decimal column holding 1900.00000000, "007" or 7
     * for an integer 7, "2026-01-02 00:00:00" for a date 2026-01-02, true / 1 for yes, "2026-01-02 10:00"
     * for a datetime 2026-01-02 10:00:00. Such a row was not changed outside Exment in what it says (an
     * import tool or an SQL that wrote the same number with its zeros): saving it writes the same value
     * and is not refused. Only for a cell whose typed column holds a value and has no value_original
     * entry (value_original keeps the exact JSON of the cells the typed column cannot give back, and
     * that JSON is compared as it is). Never for a value the conversion rounds or cuts: a decimal with
     * more than 8 fractional digits, a date with a time other than midnight, a date and time with
     * fractions of a second or a time zone.
     *
     * @param mixed $json the JSON value of the cell
     * @param mixed $typed the typed column as the driver returned it
     */
    public static function sameValueInAnotherForm(string $type, $json, $typed): bool
    {
        if ($json === null || $typed === null) {
            return false;
        }
        $cell = CellConverter::convertAs($type, $json);
        if ($cell->typed() === null || !in_array($cell->reason(), [null, 'text_form', 'json_type'], true)) {
            return false;
        }
        if ($type === PhysicalColumnType::DATE
            && !(is_string($json) && preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]00:00(?::00)?)?$/', $json))) {
            return false;
        }
        if ($type === PhysicalColumnType::DATETIME
            && !(is_string($json) && preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/', $json))) {
            return false;
        }
        return PublicValueRenderer::render($type, $cell->typed()) === PublicValueRenderer::render($type, $typed);
    }

    /**
     * The typed columns, worked out once per list of columns of the table (the cached collection of the request,
     * custom_columns_cache): every row of a list asks for the same ones, and each asking read the options of every
     * column (multiple or not) and checked every suuid again (ISS00064: part of the 80-100 ms the lists of a
     * converted table took more). A new list of columns (a column added, the cache cleared) is worked out again;
     * the entry goes with the collection (WeakMap).
     *
     * @return array<string, array{pcol: string, type: string}> keyed by column_name
     */
    public static function typedColumns(CustomTable $table): array
    {
        $columns = $table->custom_columns_cache;
        if (static::$typedColumnsCache === null) {
            static::$typedColumnsCache = new \WeakMap();
        }
        if (!isset(static::$typedColumnsCache[$columns])) {
            static::$typedColumnsBuilds++;
            static::$typedColumnsCache[$columns] = static::typedColumnsOf($columns);
        }
        return static::$typedColumnsCache[$columns];
    }

    /** @var \WeakMap<object, array<string, array{pcol: string, type: string}>>|null */
    private static $typedColumnsCache;

    /** @var int how many times typedColumns() worked the typed columns out; read by the tests */
    private static $typedColumnsBuilds = 0;

    /** How many times the typed columns were worked out since the process started (the tests: once per table, not per row). */
    public static function typedColumnsBuilds(): int
    {
        return static::$typedColumnsBuilds;
    }

    /**
     * @param iterable<\Exceedone\Exment\Model\CustomColumn> $columns
     * @return array<string, array{pcol: string, type: string}> keyed by column_name
     */
    private static function typedColumnsOf($columns): array
    {
        $out = [];
        foreach ($columns as $column) {
            $type = PhysicalColumnType::of($column);
            if ($type !== null) {
                $out[(string)$column->column_name] = ['pcol' => PhysicalNaming::stagingColumn($column), 'type' => $type];
            }
        }
        return $out;
    }

    /**
     * Whether a row has its single-valued columns in the JSON and nothing in the typed ones. Most rows: answered by the first
     * typed column that has a value.
     *
     * @param array<string, array{pcol: string, type: string}> $columns
     * @param array<string, mixed>|null $json
     * @param array<string, mixed> $raw
     */
    private static function isWrittenAsJson(array $columns, ?array $json, array $raw): bool
    {
        foreach ($columns as $c) {
            if ($raw[$c['pcol']] !== null) {
                return false;
            }
        }
        return $json !== null && static::isEmptyJson($raw[PhysicalNaming::VALUE_ORIGINAL])
            && count(array_filter(array_intersect_key($json, $columns), fn ($value) => $value !== null)) > 0;
    }

    /**
     * The value of a model whose row was read again (CustomValue::readRowAgain()).
     *
     * @return array<string, mixed>|null
     */
    private static function resolveAgain(CustomValue $model): ?array
    {
        $table = $model->custom_table;
        return $table instanceof CustomTable ? static::resolveWith($model, Projection::decode($model->storedAttributes()['value'] ?? null), static::plan($table)) : null;
    }

    /**
     * The value a row had when it was read, for one that was read before its table was converted: a row read as JSON has its
     * columns there; the typed columns are its values when the table read them then. (After a conversion was cancelled they
     * hold what they held before, also of a record that a person emptied since.)
     *
     * @param array<string, mixed>|null $json
     * @param array<string, mixed> $raw the row as it was read
     * @param bool $physical whether the table read its typed columns then
     * @return array<string, mixed>|null
     */
    public static function ofFormRead(CustomTable $table, ?array $json, array $raw, bool $physical): ?array
    {
        return $physical && in_array(static::formRead($table, $json, $raw), ['typed', 'both'], true) ? static::completeStored($table, $json, $raw) : $json;
    }

    /**
     * Where a row that was read has its single-valued columns: 'json', 'typed', 'both', or null: it has none.
     *
     * @param array<string, mixed>|null $json
     * @param array<string, mixed> $raw
     */
    public static function formRead(CustomTable $table, ?array $json, array $raw): ?string
    {
        $columns = static::typedColumns($table);
        $inJson = $json !== null && count(array_intersect_key($json, $columns)) > 0;
        $typed = count(array_intersect_key(Projection::decode($raw[PhysicalNaming::VALUE_ORIGINAL] ?? null) ?? [], $columns)) > 0;
        foreach ($columns as $c) {
            $typed = $typed || ($raw[$c['pcol']] ?? null) !== null;
        }
        return $inJson ? ($typed ? 'both' : 'json') : ($typed ? 'typed' : null);
    }

    /** A row was read without the columns its values are in. */
    public static function notSelected(CustomValue $model): \Exceedone\Exment\Exceptions\StorageConversionException
    {
        $table = strval($model->custom_table?->table_name);
        return new \Exceedone\Exment\Exceptions\StorageConversionException(
            'public value refused: ' . strval(exmtrans('storage_conversion.message_value_not_selected', ['table' => $table])),
            ['table' => $table]
        );
    }
}
