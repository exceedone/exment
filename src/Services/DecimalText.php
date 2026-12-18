<?php

namespace Exceedone\Exment\Services;

/**
 * A number of a decimal or currency column as plain decimal text: digits, at most one point, no exponent, no
 * thousands separator, no trailing zeros after the point ("0.00005", "-12.5", "100").
 *
 * PHP writes a float in the exponent form when it is small or large (strval(0.00005) is "5.0E-5"), and a decimal
 * column used to be saved through strval(): such a value was stored, shown, exported and given by the API as
 * "5.0E-5". The text of a value (a form, an import, the API) is read as it is written, so no digit is lost; a float
 * (a calculation, a plugin) is read as PHP writes it (14 significant digits, as before), without the exponent.
 */
final class DecimalText
{
    /** @var \WeakMap<\Exceedone\Exment\Model\CustomTable, array{0: mixed, 1: array<int, string>}>|null */
    private static $names;

    /**
     * @param mixed $value
     * @param int|null $digit the digits kept after the point (cut, as floorDigit() does), null: all
     * @return mixed the plain text of a number; anything that is not a number as it was
     */
    public static function plain($value, ?int $digit = null)
    {
        if (is_int($value)) {
            $text = (string)$value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                return $value;
            }
            $text = strval($value);
        } elseif (is_string($value)) {
            $text = trim(str_replace(',', '', $value));
        } else {
            return $value;
        }
        $expanded = static::expandExponent($text);
        if ($expanded !== null) {
            $text = $expanded;
        }
        if (!preg_match('/^([-+]?)(\d*)(?:\.(\d*))?$/', $text, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            return $value;
        }
        $int = ltrim($m[2], '0');
        $frac = $m[3] ?? '';
        if ($digit !== null) {
            $frac = substr($frac, 0, max(0, $digit));
        }
        $frac = rtrim($frac, '0');
        $out = ($int === '' ? '0' : $int) . ($frac === '' ? '' : '.' . $frac);
        return ($m[1] === '-' && $out !== '0') ? '-' . $out : $out;
    }

    /**
     * The value of a decimal column as stored by an earlier version in the exponent form ("5.0E-5") as plain text;
     * any other value as it is (cheap for the values without an exponent: the public value of every row passes here).
     *
     * @param mixed $value
     * @return mixed
     */
    public static function plainIfExponent($value)
    {
        if (is_string($value) && strpbrk($value, 'eE') !== false) {
            return static::plain($value);
        }
        if (is_array($value)) {
            return array_map([static::class, 'plainIfExponent'], $value);
        }
        return $value;
    }

    /**
     * The names of the decimal and currency columns of a table: worked out once per table (kept with the table model
     * while its list of columns, the cached collection, stays the same), not once per row.
     *
     * @return array<int, string>
     */
    public static function columnNames(\Exceedone\Exment\Model\CustomTable $table): array
    {
        if (static::$names === null) {
            static::$names = new \WeakMap();
        }
        $columns = $table->custom_columns_cache;
        $entry = static::$names[$table] ?? null;
        if ($entry !== null && $entry[0] === $columns) {
            return $entry[1];
        }
        $names = [];
        foreach ($columns as $column) {
            if (in_array((string)$column->column_type, [\Exceedone\Exment\Enums\ColumnType::DECIMAL, \Exceedone\Exment\Enums\ColumnType::CURRENCY], true)) {
                $names[] = (string)$column->column_name;
            }
        }
        static::$names[$table] = [$columns, $names];
        return $names;
    }

    /**
     * The value of a record with its decimals stored by an earlier version in the exponent form ("5.0E-5") as plain
     * text: per decimal or currency column a cheap check (strpbrk 'eE') before any parsing.
     *
     * @param mixed $value the value of a record (column name => value)
     * @return mixed
     */
    public static function plainValues($value, \Exceedone\Exment\Model\CustomTable $table)
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach (static::columnNames($table) as $name) {
            if (isset($value[$name])) {
                $value[$name] = static::plainIfExponent($value[$name]);
            }
        }
        return $value;
    }

    /**
     * A number in the exponent form ("1.0E-8", "1E+5", "-2.5e-3", ".5e1") in plain digits ("0.000000010",
     * "100000", "-0.0025", "5"), or null when the text is not in that form. The digits are moved, never
     * computed, so nothing is lost; the caller rounds the fraction to the scale of the column and refuses
     * an integer part that is too long. An exponent of more than 4 digits is not a number a column holds:
     * null (invalid), as before.
     */
    public static function expandExponent(string $text): ?string
    {
        // most values have no exponent: no regex for them (this runs for every decimal cell of a list or an export)
        if (strpbrk($text, 'eE') === false) {
            return null;
        }
        if (!preg_match('/^([-+]?)(\d*)(?:\.(\d*))?[eE]([-+]?\d{1,4})$/', $text, $m)) {
            return null;
        }
        $int = $m[2];
        // the group of the fraction is always there (empty when not written): the exponent group follows it
        $frac = $m[3];
        if ($int === '' && $frac === '') {
            return null;
        }
        $digits = $int . $frac;
        // where the point is in $digits once the exponent is applied
        $point = strlen($int) + (int)$m[4];
        if ($point <= 0) {
            $digits = str_repeat('0', 1 - $point) . $digits;
            $point = 1;
        } elseif ($point > strlen($digits)) {
            $digits .= str_repeat('0', $point - strlen($digits));
        }
        $whole = substr($digits, 0, $point);
        $fraction = substr($digits, $point);
        return ($m[1] === '-' ? '-' : '') . $whole . ($fraction === '' ? '' : '.' . $fraction);
    }
}
