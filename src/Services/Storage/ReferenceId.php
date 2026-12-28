<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;

/**
 * The id a value of a reference column (a row of another table, a user, an organization) means, in one place: the save
 * of the column, its typed column, the check of a value given and the lookup of a record by it read it the same way.
 *
 * An id given as a number in another form is that id: "1.0", "1.00", "01", " 1 ", "+1", "1e0" and "1," are 1 (the
 * database, comparing them with the id, has always found that record). A fraction ("1.5"), a list ("1,2", "1,000"), a
 * negative number or a text is no id: it is never rounded.
 */
final class ReferenceId
{
    /** the digits of the largest id */
    private const MAX_DIGITS = 10;

    /**
     * The id as the text a save stores ("1"), or null when the value is no id. Plain digits come back as they are, however
     * many: whether the column holds them is asked by CellConverter.
     *
     * @param mixed $value
     */
    public static function of($value): ?string
    {
        if (is_int($value)) {
            return $value < 0 ? null : strval($value);
        }
        if (is_float($value)) {
            return $value >= 0 && $value < 1e10 && floor($value) === $value ? strval((int)$value) : null;
        }
        if (!is_string($value)) {
            return null;
        }
        // most ids are written as they are stored
        if (ctype_digit($value) && ($value === '0' || $value[0] !== '0')) {
            return $value;
        }
        $text = trim($value, " \t\r\n,");
        $text = CellConverter::expandExponent($text) ?? $text;
        if (preg_match('/^\+?(\d+)(?:\.0*)?$/D', $text, $m) !== 1) {
            return null;
        }
        $digits = ltrim($m[1], '0');
        // an id has at most 10 digits; a longer number in another form ("1e9999", "12345678901.0") is not written out
        return $digits === '' ? '0' : (strlen($digits) > self::MAX_DIGITS ? null : $digits);
    }

    /** Whether the column refers to records and takes one. */
    public static function takesOne(?CustomColumn $column): bool
    {
        return $column !== null && in_array((string)$column->column_type, [ColumnType::SELECT_TABLE, ColumnType::USER, ColumnType::ORGANIZATION], true)
            && !$column->isMultipleEnabled();
    }
}
