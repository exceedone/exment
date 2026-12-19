<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\ColumnQueryKey;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;

/**
 * One place for the SQL key of a column's single value in WHERE / ORDER BY / SELECT.
 *
 * Code that reads one value of a column in a query asks here, with the table, the column and what
 * the key is for, instead of writing `value-><column>` itself:
 *
 *     getModelName(SystemTableName::MAIL_TEMPLATE)::where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), $key)
 *
 * Today every purpose returns exactly the key the callers wrote before (JSON storage, or the JSON
 * shadow of a table reading physical; the routing of PhysicalQueryRouting where the caller used
 * getQueryKeyFor()):
 *  - VALUE (the default): the JSON path `value-><column>`, whatever the index setting
 *    (CustomColumn::jsonValuePath, ColumnQueryKey::json). No metadata lookup, no DDL.
 *  - INDEX_OR_VALUE: CustomColumn::getQueryKey() - the index column when index_enabled (created
 *    if missing, as before), else the JSON path. A column name that is not a column of the table
 *    gives the JSON path.
 *  - CustomColumn::QUERY_PURPOSE_*: CustomColumn::getQueryKeyFor($purpose) (ColumnQueryKey::
 *    indexPreferring). A column name that is not a column of the table gives the JSON path.
 *
 * The table is passed so that a later change can return the typed column (pcol_*) of a table that
 * keeps no JSON copy of single values; it is not looked up for VALUE today, unless
 * exment.storage_text_on_pcol is on: then a text column of a table reading physical gives its typed
 * column (VALUE: compared as binary, as the JSON path; INDEX_OR_VALUE: as the search index compares
 * when it is on) - PhysicalTextSearch. A table name
 * (SystemTableName::X) is accepted as well as the model.
 *
 * Not for writes (`update(['value->x' => ...])`): writes go through the storage writers.
 *
 * A table whose JSON keeps no copy of the single-valued columns (CLEANED): every purpose gives the typed column of a
 * single-valued column (ShadowlessQuery), the JSON path having no value there.
 */
final class ValueKey
{
    /** The stored value as lookups read it: the JSON path `value-><column>`. */
    public const VALUE = 'value';
    /** CustomColumn::getQueryKey(): the index column when index_enabled (DDL if missing), else the JSON path. */
    public const INDEX_OR_VALUE = 'index_or_value';

    private const QUERY_PURPOSES = [
        CustomColumn::QUERY_PURPOSE_GENERAL,
        CustomColumn::QUERY_PURPOSE_SORT,
        CustomColumn::QUERY_PURPOSE_CAST,
        CustomColumn::QUERY_PURPOSE_NULL_CHECK,
        CustomColumn::QUERY_PURPOSE_LOOKUP,
        CustomColumn::QUERY_PURPOSE_CONTAINS,
        CustomColumn::QUERY_PURPOSE_UNIQUE,
    ];

    /**
     * The SQL key of $column's value in $table, for $purpose.
     *
     * @param CustomTable|string|null $table the table, its name, or null when the caller has no table
     *     (only for VALUE; the key is then built from the name alone, as before)
     * @param CustomColumn|string|int $column the column, or its name (or a key given by a setting)
     * @param string $purpose VALUE, INDEX_OR_VALUE or CustomColumn::QUERY_PURPOSE_*
     * @param string|null $qualifier table name or alias written in front (`<qualifier>.<key>`)
     */
    public static function of(CustomTable|string|null $table, CustomColumn|string|int $column, string $purpose = self::VALUE, ?string $qualifier = null): string
    {
        if ($purpose === self::VALUE) {
            // a text column of a table reading physical, with exment.storage_text_on_pcol on: its typed column,
            // compared as the JSON path compares (binary; on MySQL an equality of a column with its generated index
            // column as that column: PhysicalTextSearch::jsonPathComparesAsIndex)
            $text = static::textKey($table, $column, null);
            if ($text !== null) {
                return isset($qualifier) ? $qualifier . '.' . $text : $text;
            }
            return static::json($table, $column, $qualifier);
        }
        if ($purpose !== self::INDEX_OR_VALUE && !in_array($purpose, self::QUERY_PURPOSES, true)) {
            throw new \InvalidArgumentException("Unknown value key purpose: $purpose");
        }

        // a name is looked up in the table as CustomColumn::getEloquent($name, $table) does
        $custom_column = $column instanceof CustomColumn ? $column : CustomColumn::getEloquent($column, $table);
        if (!($custom_column instanceof CustomColumn)) {
            return static::json($table, $column, $qualifier);
        }
        if ($purpose === self::INDEX_OR_VALUE) {
            $key = PhysicalQueryRouting::textKey($custom_column, boolval($custom_column->index_enabled)) ?? $custom_column->getQueryKey();
            return isset($qualifier) ? $qualifier . '.' . $key : $key;
        }
        return ColumnQueryKey::indexPreferring($custom_column, $purpose, $qualifier)->expression();
    }

    /**
     * The typed column of a text column (PhysicalQueryRouting::textKey), looked up only with
     * exment.storage_text_on_pcol on; null otherwise, or for a key that is not a column of the table.
     * $indexed null: as the JSON path compares (PhysicalTextSearch::jsonPathComparesAsIndex).
     *
     * @param CustomTable|string|null $table
     * @param CustomColumn|string|int $column
     */
    private static function textKey(CustomTable|string|null $table, CustomColumn|string|int $column, ?bool $indexed): ?string
    {
        if (!PhysicalTextSearch::enabled()) {
            return null;
        }
        // only a table reading physical looks the column up (a JSON table: no lookup, as before)
        $custom_table = $column instanceof CustomColumn ? $column->custom_table_cache : ($table instanceof CustomTable ? $table : (is_string($table) ? CustomTable::getEloquent($table) : null));
        if (!($custom_table instanceof CustomTable) || !TableStorage::fromModel($custom_table)->readsPhysical()) {
            return null;
        }
        if ($column instanceof CustomColumn) {
            $custom_column = $column;
        } elseif (is_string($column) && $table !== null) {
            $custom_column = CustomColumn::getEloquent($column, $table);
        } else {
            return null; // a key given by a setting without a table, or an id
        }
        if (!($custom_column instanceof CustomColumn)) {
            return null;
        }
        return PhysicalQueryRouting::textKey($custom_column, $indexed ?? PhysicalTextSearch::jsonPathComparesAsIndex($custom_column));
    }

    /**
     * The JSON path of the column, as ColumnQueryKey::json builds it.
     *
     * @param CustomTable|string|null $table
     * @param CustomColumn|string|int $column
     */
    private static function json(CustomTable|string|null $table, CustomColumn|string|int $column, ?string $qualifier): string
    {
        // a table without the JSON copy of the single-valued columns (also given by its name): the typed column
        // (ShadowlessQuery); every other table the JSON path, as before
        if (is_string($table) && !($column instanceof CustomColumn)) {
            $shadowless = ShadowlessQuery::keyOf($table, $column);
            if ($shadowless !== null) {
                return isset($qualifier) ? $qualifier . '.' . $shadowless : $shadowless;
            }
        }
        return ColumnQueryKey::json($column, $table instanceof CustomTable ? $table : null, $qualifier)->expression();
    }
}
