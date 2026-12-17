<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/**
 * The type of a value put in a cell of the export (csv, xlsx).
 *
 * A text in the form of a number with an exponent ("12e3", or a suuid made of digits and one "e"
 * that fits in a number, such as "123456789012345678e0") stays a text. PhpSpreadsheet takes it
 * for a number, and the file would have "12000" or "1.2345678901235E+17" in its place.
 *
 * Every other value has the type PhpSpreadsheet gives it, as before: the numbers of the number
 * columns (123, 1.5, "123", "1.5") are written as they always were.
 */
class ExportValueBinder extends DefaultValueBinder
{
    /**
     * DataType for value.
     *
     * @param mixed $value
     *
     * @return string
     */
    public static function dataTypeForValue($value)
    {
        $type = parent::dataTypeForValue($value);
        if ($type === DataType::TYPE_NUMERIC && is_string($value) && strpbrk($value, 'eE') !== false) {
            return DataType::TYPE_STRING;
        }
        return $type;
    }
}
