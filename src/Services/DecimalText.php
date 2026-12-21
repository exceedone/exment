<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Services\Storage\CellConverter;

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
        $expanded = CellConverter::expandExponent($text);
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
}
