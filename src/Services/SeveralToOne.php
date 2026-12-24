<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Exceptions\StorageTypeChangeRefusedException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use ExmentAdminCore\Admin\Form\Field;
use Illuminate\Support\Facades\DB;

/**
 * A column that took several values (a choice, a record, a user, an organization, a file) and is set to take one
 * ("allow multiple select" turned off).
 *
 * - The change is refused while a record has a list (assertAllowed, assertTemplate): a column that takes one does not read
 *   it. A record not saved since the column took one still has its plain value and is no reason to refuse. (On typed
 *   columns any value refuses, both ways: PhysicalColumnLifecycle; the values would have to move.)
 * - A column changed before this check has such lists (["1"], ["1","2"]). One value: shown as chosen in the form and saved
 *   as that value. Several: the list stays until somebody decides (showIn, keepUnchosen, keepList): one is chosen, or the API
 *   or an import empties it. A form with nothing chosen decides nothing.
 */
final class SeveralToOne
{
    /** @var \WeakMap<Field, true>|null the boxes of the columns that may have lists */
    private static ?\WeakMap $fields = null;

    /**
     * @throws StorageTypeChangeRefusedException before anything is changed
     */
    public static function assertAllowed(CustomColumn $column): void
    {
        if (!$column->exists || !ColumnType::isMultipleEnabled($column->column_type) || static::willTakeSeveral($column)
            || !(new CustomColumn())->forceFill($column->getOriginal())->isMultipleEnabled()) {
            return;
        }
        $table = CustomTable::getEloquent($column->custom_table_id);
        if ($table instanceof CustomTable) {
            static::refuseWithLists($table, $column);
        }
    }

    /**
     * Whether the column takes several values once it is saved: options that do not name the setting (a template) leave it
     * as it is (prepareJson takes it back from the row).
     */
    public static function willTakeSeveral(CustomColumn $column): bool
    {
        $options = $column->options;
        if ($column->exists && is_list($options) && !array_key_exists('multiple_enabled', toArray($options) ?? [])) {
            $before = (new CustomColumn())->forceFill($column->getOriginal());
            return ColumnType::isMultipleEnabled($column->column_type) && boolval($before->getOption('multiple_enabled'));
        }
        return $column->isMultipleEnabled();
    }

    /**
     * A template imported over an existing table: every column is checked before the import writes anything.
     *
     * @param mixed $json
     * @throws StorageTypeChangeRefusedException
     */
    public static function assertTemplate($json): void
    {
        foreach ((array)array_get((array)$json, 'custom_tables', []) as $tableJson) {
            $name = strval(array_get((array)$tableJson, 'table_name'));
            $table = $name === '' ? null : CustomTable::getEloquent($name);
            if (!($table instanceof CustomTable)) {
                continue;
            }
            foreach ((array)array_get((array)$tableJson, 'custom_columns', []) as $columnJson) {
                // a template that does not name the setting leaves it as it is
                if (!array_has((array)$columnJson, 'options.multiple_enabled') || boolval(array_get($columnJson, 'options.multiple_enabled'))) {
                    continue;
                }
                $column = CustomColumn::getEloquent(strval(array_get($columnJson, 'column_name')), $table);
                if ($column instanceof CustomColumn && $column->isMultipleEnabled()) {
                    static::refuseWithLists($table, $column);
                }
            }
        }
    }

    private static function refuseWithLists(CustomTable $table, CustomColumn $column): void
    {
        $count = static::recordsWithList($table, strval($column->column_name));
        if ($count === 0) {
            return;
        }
        throw new StorageTypeChangeRefusedException(strval(exmtrans('custom_column.multiple_to_single_refused', [
            'column' => strval($column->column_view_name ?: $column->column_name),
            'count' => $count,
        ])), ['table' => $table->table_name, 'column' => $column->column_name, 'records' => $count]);
    }

    /** The records with a list that is not empty in the column, those in the trash too. */
    private static function recordsWithList(CustomTable $table, string $column_name): int
    {
        $db = getDBTableName($table);
        if (!hasTable($db)) {
            return 0;
        }
        $path = '$."' . $column_name . '"';
        $query = DB::table($db);
        if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
            $query->whereRaw("JSON_QUERY([value], ?) <> '[]'", [$path]);
        } else {
            $query->whereRaw("JSON_TYPE(JSON_EXTRACT(`value`, ?)) = 'ARRAY' AND JSON_LENGTH(JSON_EXTRACT(`value`, ?)) > 0", [$path, $path]);
        }
        return $query->count();
    }

    /** Whether the column takes one value and may have lists of the time it took several (a file is replaced or deleted on its own). */
    private static function mayHaveLists(CustomColumn $column): bool
    {
        return ColumnType::isMultipleEnabled($column->column_type) && !ColumnType::isAttachment($column->column_type) && !$column->isMultipleEnabled();
    }

    /**
     * The form of a record with such a list: its only value is the one chosen; with several none is, and the values are
     * written under the box.
     */
    public static function showIn(Field $field, CustomItem $item, CustomColumn $column): void
    {
        if (!static::mayHaveLists($column)) {
            return;
        }
        static::$fields ??= new \WeakMap();
        static::$fields[$field] = true;
        // called when the field is drawn (each row of a child table with its own value)
        $field->callbackValue(function ($value) use ($field, $item) {
            if (!is_list($value)) {
                return $value;
            }
            $values = array_values(toArray($value));
            if (count($values) < 2) {
                return $values[0] ?? null;
            }
            $field->appendHelp(exmtrans('custom_value.help.several_values_kept', [
                'count' => count($values),
                'values' => strip_tags(strval($item->htmlFromValue($values))),
            ]));
            return '';
        });
    }

    /**
     * A form is sent with nothing chosen for a column whose record has a list of several: the list, as it is.
     *
     * @param \Illuminate\Support\Collection<int|string, mixed> $fields
     * @param string $key the column
     * @param mixed $value what the form sent
     * @param mixed $original the value the record has
     * @return mixed
     */
    public static function keepUnchosen($fields, $key, $value, $original)
    {
        $old = is_array($original) ? ($original[$key] ?? null) : null;
        if (!is_nullorempty($value) || !is_array($old) || count($old) < 2 || static::$fields === null) {
            return $value;
        }
        $field = $fields->first(fn ($field) => $field instanceof Field && $field->column() === $key);
        return $field !== null && isset(static::$fields[$field]) ? $old : $value;
    }

    /**
     * A record is saved: a list of one becomes its value. A list of several that the save does not change stays (else a
     * reference would keep only its first).
     *
     * @param array<string, mixed> $value the value to be saved
     * @param mixed $original the value the record had
     * @return bool whether the list of the record was kept
     */
    public static function keepList(CustomColumn $column, array &$value, $original): bool
    {
        if (!static::mayHaveLists($column)) {
            return false;
        }
        $name = strval($column->column_name);
        $new = $value[$name] ?? null;
        $old = is_array($original) ? ($original[$name] ?? null) : null;
        if (is_array($old) && count($old) > 1 && is_list($new) && static::texts($new) === static::texts($old)) {
            $value[$name] = $old;
            return true;
        }
        if (is_list($new) && count($new) === 1) {
            $value[$name] = static::first($new);
        }
        return false;
    }

    /**
     * @param mixed $list
     * @return array<int, string>
     */
    private static function texts($list): array
    {
        return array_map(fn ($v) => is_scalar($v) ? strval($v) : strval(json_encode($v)), array_values(toArray($list)));
    }

    /**
     * @param mixed $list
     * @return mixed
     */
    private static function first($list)
    {
        return array_values(toArray($list))[0] ?? null;
    }
}
