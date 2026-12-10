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
        if (!$model->storageReadsPhysical()) {
            return $json;
        }
        $table = $model->custom_table;
        $storage = TableStorage::fromModel($table);
        if (!$model->exists || $model->valueChangedInMemory()) {
            return $json;
        }

        $attributes = $model->getAttributes();
        $columns = static::typedColumns($table);
        $loaded = array_key_exists(PhysicalNaming::VALUE_ORIGINAL, $attributes);
        foreach ($columns as $c) {
            $loaded = $loaded && array_key_exists($c['pcol'], $attributes);
        }
        if (!$loaded) {
            if ($storage->hasCompleteShadow()) {
                return $json;
            }
            throw new \Exceedone\Exment\Exceptions\StorageConversionException('public value refused: typed columns not selected and no complete JSON shadow', []);
        }

        $original = Projection::decode($attributes[PhysicalNaming::VALUE_ORIGINAL]) ?? [];
        $public = $json ?? [];
        foreach ($columns as $name => $c) {
            if (array_key_exists($name, $original)) {
                $public[$name] = $original[$name];
                continue;
            }
            $typed = $attributes[$c['pcol']];
            if ($typed === null) {
                unset($public[$name]);
                continue;
            }
            $public[$name] = PublicValueRenderer::render($c['type'], $typed);
        }
        return ($json === null && empty($public)) ? null : $public;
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
     * @return string[] column names
     */
    public static function divergentColumns(CustomValue $model): array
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
        $original = Projection::decode($raw[PhysicalNaming::VALUE_ORIGINAL]) ?? [];
        $divergent = [];
        foreach ($columns as $name => $c) {
            $expected = array_key_exists($name, $json) ? $json[$name] : null;
            if (array_key_exists($name, $original)) {
                $public = $original[$name];
            } elseif ($raw[$c['pcol']] !== null) {
                $public = PublicValueRenderer::render($c['type'], $raw[$c['pcol']]);
            } else {
                $public = null;
            }
            if (json_encode($expected) !== json_encode($public)) {
                $divergent[] = (string)$name;
            }
        }
        return $divergent;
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
    private static function typedColumns(CustomTable $table): array
    {
        $columns = $table->custom_columns_cache;
        if (!is_object($columns)) {
            return static::typedColumnsOf($columns);
        }
        if (static::$typedColumnsCache === null) {
            static::$typedColumnsCache = new \WeakMap();
        }
        if (!isset(static::$typedColumnsCache[$columns])) {
            static::$typedColumnsCache[$columns] = static::typedColumnsOf($columns);
        }
        return static::$typedColumnsCache[$columns];
    }

    /** @var \WeakMap<object, array<string, array{pcol: string, type: string}>>|null */
    private static $typedColumnsCache;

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
}
