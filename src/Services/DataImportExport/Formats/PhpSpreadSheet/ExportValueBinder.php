<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/**
 * The type of a value put in a cell of the export (csv, xlsx).
 *
 * A text in the form of a number with an exponent ("12e3", or "44012300863247719e83", a suuid
 * made of digits and one "e") stays a text. PhpSpreadsheet takes it for a number, and the file
 * would have "12000" or "4.4012300863248E+99" in its place. PhpSpreadsheet 1 (Exment 7.3) kept
 * such a text when it was over PHP_INT_MAX; PhpSpreadsheet 5 (Exment 8.0) no longer does.
 *
 * A decimal text PHP writes in the exponent form once it is a float ("0.00005", "0.00000001": 5.0E-5, 1.0E-8)
 * stays a text too, so the file has the digits of the record (a decimal column is stored as plain text).
 *
 * Every other value has the type PhpSpreadsheet gives it, as before: the numbers of the number
 * columns (123, 1.5, "123", "1.5") are written as they always were.
 */
class ExportValueBinder extends DefaultValueBinder
{
    public static function dataTypeForValue(mixed $value): string
    {
        $type = parent::dataTypeForValue($value);
        if ($type === DataType::TYPE_NUMERIC && is_string($value) && strpbrk($value, 'eE') !== false) {
            return DataType::TYPE_STRING;
        }
        // a decimal text PHP writes in the exponent form once it is a float ("0.00005" is 5.0E-5): kept as the text
        // it is, or the csv has "5.0E-5" in its place
        if ($type === DataType::TYPE_NUMERIC && is_string($value) && static::isSmallDecimal($value)) {
            return DataType::TYPE_STRING;
        }
        return $type;
    }

    /**
     * Whether a text is a number without an exponent that PHP writes in the exponent form once it is a float
     * ("0.00005" is 5.0E-5; a number of 16 digits or more, too, which a float would also round).
     */
    public static function isSmallDecimal(string $value): bool
    {
        return is_numeric($value) && strpbrk($value, 'eE') === false && strpbrk(strval((float)$value), 'eE') !== false;
    }
}
