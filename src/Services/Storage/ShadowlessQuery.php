<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;

/**
 * The SQL key of a single-valued column of a table whose JSON `value` keeps no copy of the single-valued columns
 * (CLEANED; and the states whose rows may lack the copy): its typed column `pcol_<suuid>`. On such a table the JSON
 * path `value-><column>` and the search index column `column_<suuid>` (generated from the JSON) are NULL for every
 * row, so every key of such a column - the JSON path (ColumnQueryKey::json, ValueKey::VALUE, getJsonQueryKey), the
 * index column of a read (getIndexQueryKey, ColumnQueryKey::index*) and getQueryKey - is its typed column.
 *
 * Every other table (JSON, physical_read with the copy, a conversion in progress), a multi-valued column (always in
 * the JSON), a column without a typed column, or a key that is not a column: null, and the caller keeps the key it
 * built before - nothing changes for them.
 *
 * Text columns compare as on the JSON side where PhysicalTextSearch can tell (MySQL / MariaDB): a key compared as
 * the JSON path compares (not indexed) is `pcol COLLATE utf8mb4_bin` (PhysicalTextSearch::binary; the grammar keeps
 * the suffix outside the quoted name); a key compared as the search index (indexed) is the typed column with its own
 * collation (the same as the index column once exment:storage-text-collation has given it R1 of D-6; before that it
 * is the collation the table was converted with). SQL Server never enters CLEANED (the typed column as it is).
 *
 * A cell its typed column cannot hold (kept in value_original only) is not found by a key on the typed column, as on
 * a table reading physical whose numbers and dates are routed to the typed column today (PhysicalQueryRouting).
 */
final class ShadowlessQuery
{
    /**
     * Whether the rows of the table may have no JSON copy of the single-valued columns (as the model holds it): the
     * table reads its typed columns and its JSON copy is not complete. Before the storage columns exist: false.
     */
    public static function appliesTo(?CustomTable $table): bool
    {
        if ($table !== null) {
            TableStorage::keepCurrent($table);
        }
        if (!($table instanceof CustomTable) || $table->getAttribute('storage_mode') !== \Exceedone\Exment\Enums\StorageMode::PHYSICAL) {
            return false;
        }
        $storage = TableStorage::fromModel($table);
        return $storage->readsPhysical() && !$storage->hasCompleteShadow();
    }

    /**
     * The typed column of $column on a table without the JSON copy, or null (keep the key of the caller).
     *
     * @param bool|null $indexed true: compared as the search index compares; false: as the JSON path compares
     *     (binary for a text); null: as `value-><column>` compares on this database (PhysicalTextSearch::jsonPathComparesAsIndex)
     */
    public static function key(CustomColumn $column, ?bool $indexed = null): ?string
    {
        $table = $column->custom_table_cache;
        if (!static::appliesTo($table)) {
            return null;
        }
        $type = PhysicalColumnType::of($column);
        if ($type === null) {
            return null;
        }
        $pcol = PhysicalNaming::stagingColumn($column);
        if (!PhysicalTextSearch::isTextType($type) || !in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            return $pcol;
        }
        $indexed = $indexed ?? PhysicalTextSearch::jsonPathComparesAsIndex($column);
        return $indexed ? $pcol : PhysicalTextSearch::binary($pcol);
    }

    /**
     * key() for a column given by its name (or a key given by a setting) in $table; null when the table keeps the
     * copy or the name is not a single-valued column of it. The table is looked at first: no lookup of the column for
     * a table with the copy.
     *
     * @param CustomTable|string|null $table
     * @param CustomColumn|string|int $column
     */
    public static function keyOf($table, $column, ?bool $indexed = null): ?string
    {
        if ($column instanceof CustomColumn) {
            return static::key($column, $indexed);
        }
        if ($table === null || !is_string($column)) {
            return null;
        }
        $table = $table instanceof CustomTable ? $table : CustomTable::getEloquent($table);
        if (!static::appliesTo($table)) {
            return null;
        }
        $custom_column = CustomColumn::getEloquent($column, $table);
        return $custom_column instanceof CustomColumn ? static::key($custom_column, $indexed) : null;
    }

    /**
     * The columns to select with `value` so that the `value` accessor reads every single-valued column (its typed
     * column and value_original) on a table without the JSON copy: the select of a caller that reads `value` of a
     * partial select (['id', 'value']) gets them added. Every other table: none (the JSON copy is whole).
     *
     * @param string|null $qualifier the table name or alias written in front
     * @return array<int, string>
     */
    public static function valueSelectColumns(?CustomTable $table, ?string $qualifier = null): array
    {
        if (!static::appliesTo($table)) {
            return [];
        }
        /** @var CustomTable $table */
        $columns = [PhysicalNaming::VALUE_ORIGINAL];
        foreach ($table->custom_columns_cache as $column) {
            if (PhysicalColumnType::of($column) !== null) {
                $columns[] = PhysicalNaming::stagingColumn($column);
            }
        }
        if ($qualifier === null) {
            return $columns;
        }
        return array_map(function ($c) use ($qualifier) {
            return $qualifier . '.' . $c;
        }, $columns);
    }

    /**
     * The columns of the single-valued columns that hold nothing in the state of now: the typed columns of a table that is
     * JSON, the index columns made of the JSON of a table without the copy.
     *
     * @return array<int, string>
     */
    public static function emptyNow(CustomTable $table): array
    {
        $state = TableStorage::fromModel($table)->state();
        $typed = array_column(PublicValueResolver::typedColumns($table), 'pcol');
        if (in_array($state, [\Exceedone\Exment\Enums\StorageState::JSON, \Exceedone\Exment\Enums\StorageState::PROVISIONED], true)) {
            return $typed;
        }
        if (!static::appliesTo($table)) {
            return [];
        }
        $virtual = array_map(fn (string $name) => PhysicalNaming::VIRTUAL_PREFIX . substr($name, strlen(PhysicalNaming::STAGING_PREFIX)), $typed);
        // and the index columns of the numbers (column_<suuid>_n)
        $virtual = array_merge($virtual, array_map(fn (string $name) => $name . \Exceedone\Exment\Services\Search\NumericIndexColumn::SUFFIX, $virtual));
        return array_values(array_diff($virtual, \Exceedone\Exment\Services\SchemaColumns::generatedFromTyped(getDBTableName($table))));
    }
}
