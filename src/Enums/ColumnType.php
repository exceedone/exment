<?php

namespace Exceedone\Exment\Enums;

use Exceedone\Exment\Model\CustomColumn;

class ColumnType extends EnumBase
{
    public const TEXT = 'text';
    public const TEXTAREA = 'textarea';
    public const EDITOR = 'editor';
    public const URL = 'url';
    public const EMAIL = 'email';
    public const INTEGER = 'integer';
    public const DECIMAL = 'decimal';
    public const CURRENCY = 'currency';
    public const DATE = 'date';
    public const TIME = 'time';
    public const DATETIME = 'datetime';
    public const SELECT = 'select';
    public const SELECT_VALTEXT = 'select_valtext';
    public const SELECT_TABLE = 'select_table';
    public const YESNO = 'yesno';
    public const BOOLEAN = 'boolean';
    public const AUTO_NUMBER = 'auto_number';
    public const IMAGE = 'image';
    public const FILE = 'file';
    public const USER = 'user';
    public const ORGANIZATION = 'organization';

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_CALC()
    {
        return [
            ColumnType::INTEGER,
            ColumnType::DECIMAL,
            ColumnType::CURRENCY,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_DATETIME()
    {
        return [
            ColumnType::DATE,
            ColumnType::TIME,
            ColumnType::DATETIME,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_DATE()
    {
        return [
            ColumnType::DATE,
            ColumnType::DATETIME,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_ATTACHMENT()
    {
        return [
            ColumnType::IMAGE,
            ColumnType::FILE,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_URL()
    {
        return [
            ColumnType::SELECT_TABLE,
            ColumnType::USER,
            ColumnType::ORGANIZATION,
            ColumnType::URL,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_USER_ORGANIZATION()
    {
        return [
            ColumnType::USER,
            ColumnType::ORGANIZATION,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_SELECT_TABLE()
    {
        return [
            ColumnType::SELECT_TABLE,
            ColumnType::USER,
            ColumnType::ORGANIZATION,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_SELECT_FORM()
    {
        return [
            ColumnType::SELECT,
            ColumnType::SELECT_VALTEXT,
            ColumnType::SELECT_TABLE,
            ColumnType::YESNO,
            ColumnType::BOOLEAN,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_2VALUE_SELECT()
    {
        return [
            ColumnType::YESNO,
            ColumnType::BOOLEAN,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_MULTIPLE_ENABLED()
    {
        return [
            ColumnType::SELECT,
            ColumnType::SELECT_VALTEXT,
            ColumnType::SELECT_TABLE,
            ColumnType::USER,
            ColumnType::ORGANIZATION,
            ColumnType::FILE,
            ColumnType::IMAGE,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_SHOW_NOT_ESCAPE()
    {
        return [
            ColumnType::URL,
            ColumnType::TEXTAREA,
            ColumnType::SELECT_TABLE,
            ColumnType::EDITOR,
            ColumnType::USER,
            ColumnType::ORGANIZATION,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_IMPORT_REPLACE()
    {
        return [
            ColumnType::SELECT_TABLE,
            ColumnType::USER,
            ColumnType::ORGANIZATION,
        ];
    }

    // @phpstan-ignore-next-line
    public static function COLUMN_TYPE_OPERATION_ENABLE_SYSTEM()
    {
        return [
            ColumnType::DATE,
            ColumnType::TIME,
            ColumnType::DATETIME,
            ColumnType::USER,
            ColumnType::ORGANIZATION,
        ];
    }

    /**
     * The column types whose new column is offered "freeword search target" on (the column page):
     * the search by words compares the word with the stored text, from its start (or anywhere in
     * it, by the system setting), and for these types the stored text is what the user reads and
     * types. Not here: numbers and dates (a word is not compared as a number or a date), choices
     * and rows of other tables (the stored value is a key), long text (no search index is advised).
     *
     * @return array<int, string>
     */
    public static function COLUMN_TYPE_FREEWORD_DEFAULT()
    {
        return [
            ColumnType::TEXT,
            ColumnType::AUTO_NUMBER,
            ColumnType::EMAIL,
            ColumnType::URL,
        ];
    }

    // @phpstan-ignore-next-line
    public static function isCalc($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_CALC());
    }

    // @phpstan-ignore-next-line
    public static function isDate($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_DATE());
    }

    // @phpstan-ignore-next-line
    public static function isDateTime($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_DATETIME());
    }

    // @phpstan-ignore-next-line
    public static function isUrl($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_URL());
    }

    // @phpstan-ignore-next-line
    public static function isAttachment($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_ATTACHMENT());
    }

    // @phpstan-ignore-next-line
    public static function isUserOrganization($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_USER_ORGANIZATION());
    }
    // @phpstan-ignore-next-line
    public static function isSelectTable($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_SELECT_TABLE());
    }
    // @phpstan-ignore-next-line
    public static function is2ValueSelect($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_2VALUE_SELECT());
    }
    // @phpstan-ignore-next-line
    public static function isMultipleEnabled($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_MULTIPLE_ENABLED());
    }
    // @phpstan-ignore-next-line
    public static function isNotEscape($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_SHOW_NOT_ESCAPE());
    }
    // @phpstan-ignore-next-line
    public static function isSelectForm($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_SELECT_FORM());
    }
    // @phpstan-ignore-next-line
    public static function isOperationEnableSystem($column_type)
    {
        return static::_isMatchColumnType($column_type, static::COLUMN_TYPE_OPERATION_ENABLE_SYSTEM());
    }

    // @phpstan-ignore-next-line
    protected static function _isMatchColumnType($column_type, array $types): bool
    {
        if ($column_type instanceof CustomColumn) {
            $column_type = $column_type->column_type;
        }

        return in_array($column_type, $types);
    }

    /**
     * get text is date, or datetime
     * @return string|null
     */
    // @phpstan-ignore-next-line
    public static function getDateType($text)
    {
        if (is_null($text)) {
            return null;
        }

        if (preg_match('/\d{4}-\d{2}-\d{2}$/', $text)) {
            return static::DATE;
        } elseif (preg_match('/\d{4}-\d{2}-\d{2}\h\d{2}:\d{2}:\d{2}$/', $text)) {
            return static::DATETIME;
        }
        return null;
    }


    /**
     * Get font awesome class
     *
     * @param mixed $column_type
     * @return ?string
     */
    public static function getFontAwesomeClass($column_type)
    {
        if ($column_type instanceof CustomColumn) {
            $column_type = $column_type->column_type;
        }

        // a column type of a plugin (ISS02874)
        if (\Exceedone\Exment\Services\Plugin\PluginColumnTypes::exists(is_string($column_type) ? $column_type : null)) {
            return \Exceedone\Exment\Services\Plugin\PluginColumnTypes::icon($column_type);
        }

        switch ($column_type) {
            case static::TEXT:
                return 'fa-font';
            case static::TEXTAREA:
            case static::EDITOR:
                return 'fa-align-justify';
            case static::URL:
                return 'fa-link';
            case static::EMAIL:
                return 'fa-envelope-o';
            case static::INTEGER:
            case static::DECIMAL:
            case static::AUTO_NUMBER:
                return 'fa-calculator';
            case static::CURRENCY:
                return 'fa-jpy';
            case static::DATE:
                return 'fa-calendar';
            case static::TIME:
                return 'fa-clock-o';
            case static::DATETIME:
                return 'fa-calendar-o';
            case static::SELECT:
            case static::SELECT_VALTEXT:
            case static::DATETIME:
                return 'fa-list';
            case static::SELECT_TABLE:
            case static::SELECT_VALTEXT:
            case static::DATETIME:
                return 'fa-table';
            case static::YESNO:
            case static::BOOLEAN:
                return 'fa-toggle-on';
            case static::IMAGE:
                return 'fa-picture-o';
            case static::FILE:
                return 'fa-file';
            case static::USER:
                return 'fa-user';
            case static::ORGANIZATION:
                return 'fa-users';
        }

        return null;
    }


    // @phpstan-ignore-next-line
    public static function getHtml($column_type)
    {
        if ($column_type instanceof CustomColumn) {
            $column_type = $column_type->column_type;
        }

        $icon = static::getFontAwesomeClass($column_type);
        // a column type of a plugin: named as the plugin (ISS02874)
        $label = \Exceedone\Exment\Services\Plugin\PluginColumnTypes::label(is_string($column_type) ? $column_type : null);
        return \Exment::getSelectOptionHtml($icon, $label ?? exmtrans("custom_column.column_type_options.{$column_type}"));
    }
}
