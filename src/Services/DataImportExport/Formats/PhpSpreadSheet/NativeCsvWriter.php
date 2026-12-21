<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;

use Exceedone\Exment\Services\DataImportExport\Formats\CsvFileWriter;
use PhpOffice\PhpSpreadsheet\Calculation\Calculation;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;

/**
 * The bytes of one batch of the CSV export (Csv::writeBatch), written without a sheet of
 * PhpSpreadsheet: the same bytes as fillSheet() and the Csv writer of PhpSpreadsheet 5 write,
 * without making a cell object for every value ("exment.export_csv_native", on at first).
 *
 * Every step of the library is done here in the same order, with the same functions of the
 * library where it has them:
 *
 * - Worksheet::fromArray(): a value that is == null (null, '', 0, '0', 0.0, false) makes no cell.
 *   The sheet is the rectangle up to the last row and the last column that have a cell; fillSheet()
 *   makes the empty cells inside it, and they are written as "".
 * - DefaultValueBinder::bindValue(): a text is made valid UTF-8 (sanitizeUTF8), a date and time
 *   is "Y-m-d H:i:s", a Stringable is its text. The type is the one of ExportValueBinder (a text
 *   like "12e3" stays a text, #3228).
 * - Cell::setValueExplicit(): a number is 0 + the value; a text is cut at 32,767 characters and
 *   its "\r\n" and "\r" become "\n" (DataType::checkString); a formula ("=1+1") is made a text by
 *   fillSheet(), which does the same to it.
 * - Writer\Csv: the value as the format "General" writes it (NumberFormat::toFormattedString:
 *   TRUE / FALSE, a float by StringHelper::convertToString, the separators of the locale), a
 *   number with more than 15 digits rounded as the writer does, every field in double quotes,
 *   the delimiter, the line ending and the BOM of CsvFileWriter.
 * - The text columns of the sheet (PhpSpreadSheet::putRows(), the textColumns of the provider):
 *   a text or an integer is a text cell as it is ("-0", "0012", "0.00005": no binder, no rounding),
 *   and an empty text or the integer 0 there is the text cell "" or "0" (fillSheet(), emptyTextCell()).
 *
 * Rows it does not know how to write (a row that is not an array, a RichText, an array or an
 * object in a cell, a first batch without any value, a date setting of the calculation that is
 * not the default) are left to PhpSpreadsheet: batch() returns null.
 */
class NativeCsvWriter
{
    /** the first characters of a text the binder may not take for a text (a number, a formula, an error) */
    protected const NOT_ALWAYS_TEXT = '+-.0123456789=#';

    /**
     * Whether the CSV export writes its batches with this class (the setting
     * "exment.export_csv_native", EXMENT_EXPORT_CSV_NATIVE; false: PhpSpreadsheet as before).
     */
    public static function enabled(): bool
    {
        return boolval(config('exment.export_csv_native', true));
    }

    /**
     * The bytes PhpSpreadsheet writes for one batch of rows (Csv::writeBatch).
     *
     * @param array<int|string, mixed> $rows
     * @param int|null $width the columns of the file; null: these are its first rows
     * @param array<int, bool> $textColumns the text columns (0: the first), as PhpSpreadSheet::$textColumns
     * @return array{0: string, 1: int}|null the bytes and the columns of the file; null: rows this
     *     class does not write, for PhpSpreadsheet
     */
    public static function batch(array $rows, ?int $width, array $textColumns = []): ?array
    {
        if (Cell::getCalculateDateTimeType() !== Cell::CALCULATE_DATE_TIME_ASIS) {
            return null;
        }

        // the cells of the sheet (fromArray: a value == null makes none). After the first batch,
        // writeBatch puts a row as wide as the file in front, which is not written.
        $rows = array_values($rows);
        $lastRow = 0;
        $lastColumn = is_null($width) ? 0 : max(1, $width);
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                return null;
            }
            $column = 0;
            foreach ($row as $value) {
                ++$column;
                // the comparison of fromArray(): loose, as the library does it
                if ($value != null) {
                    $lastRow = $index + 1;
                    if ($column > $lastColumn) {
                        $lastColumn = $column;
                    }
                }
            }
        }
        if (is_null($width) && $lastRow === 0) {
            return null;
        }

        $context = [
            'true' => Calculation::getTRUE(),
            'false' => Calculation::getFALSE(),
            'thousands' => StringHelper::getThousandsSeparator(),
            'decimal' => StringHelper::getDecimalSeparator(),
        ];
        $context['adjust'] = $context['thousands'] !== ',' || $context['decimal'] !== '.';

        $empty = CsvFileWriter::ENCLOSURE . CsvFileWriter::ENCLOSURE;
        $bytes = is_null($width) && CsvFileWriter::useBom() ? CsvFileWriter::BOM : '';
        for ($index = 0; $index < $lastRow; ++$index) {
            /** @var array<int|string, mixed> $row */
            $row = $rows[$index];
            $fields = [];
            foreach ($row as $value) {
                if (count($fields) >= $lastColumn) {
                    break;
                }
                // a text column: a text or an integer is the text cell it is (putRows, emptyTextCell)
                if (isset($textColumns[count($fields)]) && (is_string($value) || is_int($value))) {
                    $fields[] = static::textField((string)$value, $context);
                    continue;
                }
                if ($value != null) {
                    $field = static::field($value, $context);
                    if (is_null($field)) {
                        return null;
                    }
                    $fields[] = $field;
                } else {
                    $fields[] = $empty;
                }
            }
            for ($column = count($fields); $column < $lastColumn; ++$column) {
                $fields[] = $empty;
            }
            $bytes .= implode(CsvFileWriter::DELIMITER, $fields) . CsvFileWriter::LINE_ENDING;
        }

        return [$bytes, is_null($width) ? $lastColumn : $width];
    }

    /**
     * One field of the CSV, enclosed, for a value that makes a cell (!= null).
     *
     * @param mixed $value
     * @param array{true: string, false: string, thousands: string, decimal: string, adjust: bool} $context
     * @return string|null null: a value this class does not write
     */
    protected static function field($value, array $context): ?string
    {
        // DefaultValueBinder::bindValue()
        if (is_string($value)) {
            if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\xEF\xBF\xBE") || str_contains($value, "\xEF\xBF\xBF")) {
                $value = StringHelper::sanitizeUTF8($value);
            }
        } elseif (is_scalar($value)) {
            // as it is
        } elseif ($value instanceof RichText) {
            return null;
        } elseif ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        } elseif ($value instanceof \Stringable) {
            $value = (string)$value;
        } else {
            return null;
        }

        if (is_string($value) && ($value === '' || strspn($value, static::NOT_ALWAYS_TEXT, 0, 1) === 0)) {
            $type = DataType::TYPE_STRING;
        } else {
            $type = ExportValueBinder::dataTypeForValue($value);
        }

        $isText = false;
        switch ($type) {
            case DataType::TYPE_STRING:
            case DataType::TYPE_FORMULA:
                // Cell::setValueExplicit(); a formula is made a text by fillSheet()
                $text = static::checkString(StringHelper::convertToString($value));
                // NumberFormat::toFormattedString() with "General"
                if (is_numeric($text)) {
                    $text = static::adjustSeparators($text, $context);
                }
                $isText = true;
                break;
            case DataType::TYPE_NUMERIC:
                if (!is_int($value) && !is_float($value)) {
                    if (!is_numeric($value)) {
                        return null;
                    }
                    $value = 0 + $value;
                }
                $text = static::adjustSeparators(StringHelper::convertToString($value), $context);
                break;
            case DataType::TYPE_BOOL:
                $text = $value ? $context['true'] : $context['false'];
                break;
            case DataType::TYPE_ERROR:
                $text = DataType::checkErrorCode($value);
                break;
            default:
                return null;
        }

        // Writer\Csv::writeLine(): a number with more than 15 digits, as the writer rounds it
        if (!$isText && str_contains($text, '.') && preg_match('/^([+-])?(\d+)[.](\d+)$/D', $text, $matches) === 1) {
            $whole = $matches[2];
            if ($whole !== '0') {
                $maxFracLen = 15 - strlen($whole);
                if ($maxFracLen >= 0 && strlen($matches[3]) > $maxFracLen) {
                    $result = sprintf("%.{$maxFracLen}F", $text);
                    if (str_contains($result, '.')) {
                        $text = strval(preg_replace('/[.]?0+$/', '', $result));
                    }
                }
            }
        }

        return CsvFileWriter::ENCLOSURE
            . str_replace(CsvFileWriter::ENCLOSURE, CsvFileWriter::ENCLOSURE . CsvFileWriter::ENCLOSURE, $text)
            . CsvFileWriter::ENCLOSURE;
    }

    /**
     * One field of a text column for a text or an integer: Cell::setValueExplicit() as a text (the
     * text as it is, no binder, cut at 32,767 characters, "\r\n" and "\r" made "\n"), written by
     * Writer\Csv as a text cell (no rounding of the digits).
     *
     * @param array{true: string, false: string, thousands: string, decimal: string, adjust: bool} $context
     */
    protected static function textField(string $value, array $context): string
    {
        // a text that is not valid UTF-8 is not made valid here (no binder), but cut by characters as the library does
        $text = mb_check_encoding($value, 'UTF-8') ? static::checkString($value) : strval(DataType::checkString($value));
        // NumberFormat::toFormattedString() with "General"
        if (is_numeric($text)) {
            $text = static::adjustSeparators($text, $context);
        }
        return CsvFileWriter::ENCLOSURE
            . str_replace(CsvFileWriter::ENCLOSURE, CsvFileWriter::ENCLOSURE . CsvFileWriter::ENCLOSURE, $text)
            . CsvFileWriter::ENCLOSURE;
    }

    /**
     * DataType::checkString(), called only when it changes the text.
     */
    protected static function checkString(string $text): string
    {
        if (strlen($text) > DataType::MAX_STRING_LENGTH || str_contains($text, "\r")) {
            return strval(DataType::checkString($text));
        }
        return $text;
    }

    /**
     * The separators of the locale, as NumberFormat\BaseFormatter::adjustSeparators().
     *
     * @param array{true: string, false: string, thousands: string, decimal: string, adjust: bool} $context
     */
    protected static function adjustSeparators(string $text, array $context): string
    {
        if (!$context['adjust']) {
            return $text;
        }
        return str_replace(['.', ',', "\u{fffd}"], ["\u{fffd}", $context['thousands'], $context['decimal']], $text);
    }
}
