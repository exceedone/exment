<?php

namespace Exceedone\Exment\Services\ReplaceFormat\Items;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Model\CustomColumn;

/**
 * replace value
 */
abstract class ItemBase
{
    /** what replace() gives: text, HTML made by Exment, or the text of an editor column (HTML of a user) */
    public const VALUE_TEXT = 'text';
    public const VALUE_HTML = 'html';
    public const VALUE_EDITOR = 'editor';

    // @phpstan-ignore-next-line
    protected $custom_value;
    // @phpstan-ignore-next-line
    protected $length_array;
    // @phpstan-ignore-next-line
    protected $matchOptions;
    // @phpstan-ignore-next-line
    protected $key;

    // @phpstan-ignore-next-line
    public function __construct($custom_value, $length_array, $matchOptions)
    {
        $this->custom_value = $custom_value;
        $this->length_array = $length_array;
        $this->matchOptions = $matchOptions;
        $this->key = $length_array[0];
    }

    // @phpstan-ignore-next-line
    public static function getItem($custom_value, $length_array, $matchOptions)
    {
        $key = $length_array[0];

        $systemValues = collect(SystemColumn::getOptions())->pluck('name')->toArray();

        if (in_array($key, $systemValues)) {
            $classname = SystemValue::class;
        } elseif ($key == "value_url") {
            $classname = ValueUrl::class;
        } elseif (in_array($key, ["table_name", 'table_view_name'])) {
            $classname = CustomTable::class;
        } elseif (in_array($key, ["value", SystemTableName::BASEINFO])) {
            $classname = Value::class;
        } elseif ($key == "select_table") {
            $classname = SelectTableValue::class;
        // } elseif ($key == "sum") {
        //     $classname = Sum::class;
        } elseif ($key == "child") {
            $classname = Child::class;
        } elseif ($key == "parent") {
            $classname = ParentValue::class;
        } elseif ($key == "workflow") {
            $classname = Workflow::class;
        } elseif ($key == "uuid") {
            $classname = UuidValue::class;
        } elseif ($key == "system") {
            $classname = System::class;
        } elseif ($key == "login_user") {
            $classname = LoginUser::class;
        } elseif ($key == "now") {
            $classname = Now::class;
        } elseif (in_array($key, ["file", 'documents'])) {
            $classname = File::class;
        }

        // if has $datestrings, conbert using date string
        elseif (array_key_exists(strtolower($key), DateString::dateStrings)) {
            $classname = DateString::class;
        }

        // if has $dateValues, conbert using date value
        elseif (array_key_exists(strtolower($key), DateValue::dateValues)) {
            $classname = DateValue::class;
        }

        if (isset($classname)) {
            return new $classname($custom_value, $length_array, $matchOptions);
        }
    }

    // @phpstan-ignore-next-line
    public function getLink($str)
    {
        return "<a href='$str'>$str</a>";
    }

    /**
     * What replace() gave (asked after it): VALUE_TEXT, VALUE_HTML or VALUE_EDITOR.
     */
    public function valueHtmlType(): string
    {
        return static::VALUE_TEXT;
    }

    /**
     * VALUE_EDITOR when the column names lead to an editor column (through select_table columns).
     *
     * @param mixed $custom_table
     * @param mixed $keys column names, separated by "," or "."
     */
    protected static function columnHtmlType($custom_table, $keys): string
    {
        $keys = explode(',', str_replace('.', ',', strval($keys)));
        foreach ($keys as $index => $key) {
            $column = isset($custom_table) ? CustomColumn::getEloquent($key, $custom_table) : null;
            if (!isset($column)) {
                return static::VALUE_TEXT;
            }
            if ($index === count($keys) - 1) {
                return isMatchString($column->column_type, ColumnType::EDITOR) ? static::VALUE_EDITOR : static::VALUE_TEXT;
            }
            $custom_table = $column->select_target_table;
        }

        return static::VALUE_TEXT;
    }
}
