<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\ColumnItems\CustomColumns\SelectTable;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use ExmentAdminCore\Admin\Form\Field;

/**
 * A column that points at records (a record, a user, an organization) holds one the person who saves may not see: the box
 * does not have it, so what the screen sends does not either, and the save took it away. It stays as it was; what the
 * person sees is added and removed as chosen.
 *
 * - The ids kept come from the value the record has on the server, never from the browser.
 * - "May not see" is a record that exists. The id of a deleted one goes as before.
 * - The screens only (the form, its child rows, the quick change on the board): the API and an import write what they are given.
 */
final class HiddenReferences
{
    /** @var \WeakMap<Field, SelectTable>|null the boxes of a form, with their columns */
    private static ?\WeakMap $fields = null;

    /**
     * The box of a form: known to keepInForm(), and for the record itself a line below it with the number of the hidden ones.
     * (A child row is kept too, without the line: its box is drawn once for all rows.)
     *
     * @param mixed $id of the record, empty for a new one
     * @param mixed $value the ids it has
     */
    public static function showIn(Field $field, SelectTable $item, $id, $value): void
    {
        static::$fields ??= new \WeakMap();
        static::$fields[$field] = $item;

        // a public form never says it: it has no stored record
        if (is_nullorempty($id)) {
            return;
        }
        $count = count(static::of($item, $value));
        if ($count === 0) {
            return;
        }
        $field->appendHelp(esc_html($item->isMultipleEnabled()
            ? exmtrans('custom_value.help.hidden_references', ['count' => $count]) : exmtrans('custom_value.help.hidden_reference')));
        // one is there: the person need not choose another to save
        $field->removeRule('required');
        $field->removeAttribute('required');
    }

    /**
     * The box of the dialog of an operation: the same line, with the number in all the records it updates (keepOnScreen()
     * keeps them). The records are read as this person may see them.
     *
     * @param mixed $field
     * @param mixed $column
     * @param mixed $ids of the records, one or several (separated by commas)
     */
    public static function showInDialog($field, CustomTable $table, $column, $ids): void
    {
        $item = $column instanceof CustomColumn ? $column->column_item : null;
        if (!($field instanceof Field) || !($item instanceof SelectTable) || !$item->isMultipleEnabled()) {
            return;
        }
        $count = 0;
        foreach ($table->getValueModel()->newQuery()->whereIn('id', static::ids($ids))->get() as $record) {
            $count += count(static::of($item, array_get($record->getAttribute('value'), strval($column->column_name))));
        }
        if ($count > 0) {
            $field->appendHelp(esc_html(exmtrans('custom_value.help.hidden_references', ['count' => $count])));
        }
    }

    /**
     * What a form sent for a column, with the hidden ones of the record.
     *
     * @param \Illuminate\Support\Collection<int|string, mixed> $fields
     * @param string $key the column
     * @param mixed $value what the form sent
     * @param mixed $original the values the record has
     * @return mixed
     */
    public static function keepInForm(\Illuminate\Support\Collection $fields, $key, $value, $original)
    {
        if (static::$fields === null || !is_array($original) || is_nullorempty($original[$key] ?? null)) {
            return $value;
        }
        $field = $fields->first(fn ($field) => $field instanceof Field && $field->column() === $key);
        $item = $field instanceof Field ? (static::$fields[$field] ?? null) : null;
        return $item === null ? $value : static::keep($item, $value, $original[$key]);
    }

    /**
     * The same for a quick change on a screen (the board), which writes by the web API: the columns that take several. The one
     * of a column that takes one was changed by name.
     *
     * @param array<string, mixed> $values column => what was sent
     * @param mixed $original the values the record has
     * @return array<string, mixed>
     */
    public static function keepOnScreen(CustomTable $table, array $values, $original): array
    {
        foreach ($table->custom_columns_cache as $column) {
            $name = strval($column->column_name);
            if (!array_key_exists($name, $values) || !is_array($original) || is_nullorempty($original[$name] ?? null)) {
                continue;
            }
            $item = $column->column_item;
            if ($item instanceof SelectTable && $item->isMultipleEnabled()) {
                $values[$name] = static::keep($item, $values[$name], $original[$name]);
            }
        }
        return $values;
    }

    /**
     * @param mixed $value
     * @param mixed $original
     * @return mixed
     */
    private static function keep(SelectTable $item, $value, $original)
    {
        // a text of ids in it (["1,2"], given so to the API): it is a list from here on, as when a form that hides none is saved
        $original = $item->idsOfTexts($original) ?? $original;
        $hidden = static::of($item, $original);
        if (count($hidden) === 0) {
            return $value;
        }
        $sent = static::ids($value);
        if (!$item->isMultipleEnabled()) {
            // nothing chosen: the box was shown empty. Another one chosen takes its place
            return count($sent) === 0 ? $original : $value;
        }
        $stored = static::ids($original);
        $kept = array_values(array_filter($stored, fn ($id) => in_array($id, $sent, true) || in_array($id, $hidden, true)));
        $new = array_values(array_diff($sent, $stored));
        // nothing changed: the value as it is, so no history and no notification
        return $kept === $stored && count($new) === 0 ? $original : array_merge($kept, $new);
    }

    /**
     * The ids the person who is logged in may not see, of records that exist.
     *
     * @param mixed $value
     * @return array<int, string>
     */
    private static function of(SelectTable $item, $value): array
    {
        $table = $item->getSelectTable();
        $ids = static::ids($item->idsOfTexts($value) ?? $value);
        if (!($table instanceof CustomTable) || count($ids) === 0) {
            return [];
        }
        $table->setCustomValueModels($ids);
        return array_values(array_filter($ids, fn ($id) => is_numeric($id) && is_null($table->getValueModel($id)) && $table->hasCustomValueInDBForDisplay($id)));
    }

    /**
     * @param mixed $value an id, a list, or a list as JSON
     * @return array<int, string>
     */
    private static function ids($value): array
    {
        $ids = [];
        foreach (toArray(is_string($value) ? stringToArray($value) : $value) ?? [] as $id) {
            if (is_scalar($id) && strval($id) !== '') {
                $ids[] = strval($id);
            }
        }
        return array_values(array_unique($ids));
    }
}
