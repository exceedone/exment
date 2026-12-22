<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Font;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\AutoFit;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The sheet of an export. The widths of its auto-sized columns (setAutoSize, fillSheet) are the
 * widths Worksheet::calculateColumnWidths() gives, worked out once for each text of a style, not
 * once for each cell ("exment.export_xlsx_fast_autosize", on at first).
 *
 * The XLSX writer of PhpSpreadsheet 5 works out the width of every cell of an auto-sized column
 * (its style, its formatted value, the width of the text), about 40% of the time of an XLSX export
 * of all data. An export has few different texts in a column and one style for most cells, so the
 * width of a text of a style is kept and used again. The steps are the ones of the library, in
 * the same order, with its functions: the value calculated as a string, formatted with the number
 * format of the style of the cell, measured with the font, the rotation and the indent of that
 * style; the largest width of a column, rounded to 3 decimals; the default width for a column
 * without text.
 *
 * One difference, on purpose: a decimal number (a float) is measured as it is shown, "12345.678", as
 * 7.3 (PhpSpreadsheet 1) measured it. PhpSpreadsheet 5 measures the text of its float without the
 * exponent form, with the fraction it subtracts in PHP ("12345.677999999999997",
 * StringHelper::convertToString), so the columns of the decimal numbers were about twice as wide as
 * in 7.3. The values, their types and their formats are
 * not changed: only the width of such a column.
 *
 * A sheet this class does not handle goes to the library: merged cells, an auto filter or a table,
 * a formula.
 */
class ExportWorksheet extends Worksheet
{
    /** the longest text whose width is kept for the next cells */
    protected const KEEP_TEXT_LENGTH = 200;

    /** the most widths of texts kept */
    protected const KEEP_TEXTS = 20000;

    /**
     * The empty cell the cells of the sheet are copies of (ExportCell).
     *
     * @var ExportCell|null
     */
    protected $emptyCell;

    /**
     * A new cell as the library makes it, but as an ExportCell: about half the memory of a cell of an export.
     */
    public function createNewCell(string $coordinate): Cell
    {
        $made = parent::createNewCell($coordinate);
        $this->emptyCell = $this->emptyCell ?? new ExportCell(null, DataType::TYPE_NULL, $this);
        $cell = clone $this->emptyCell;
        if ($made->getXfIndex() !== 0) {
            $cell->setXfIndexNoUpdate($made->getXfIndex());
        }

        return $this->getCellCollection()->add($coordinate, $cell);
    }

    /**
     * Whether the widths are worked out once for each text of a style
     * ("exment.export_xlsx_fast_autosize", EXMENT_EXPORT_XLSX_FAST_AUTOSIZE; false: the library, cell by cell).
     */
    public static function fastAutoSizeEnabled(): bool
    {
        return boolval(config('exment.export_xlsx_fast_autosize', true));
    }

    public function calculateColumnWidths(): static
    {
        if (!static::fastAutoSizeEnabled() || count($this->getMergeCells()) > 0
            || (new AutoFit($this))->getAutoFilterIndentRanges() !== []) {
            return parent::calculateColumnWidths();
        }
        $widths = $this->fastColumnWidths();
        if ($widths === null) {
            return parent::calculateColumnWidths();
        }
        foreach ($widths as $columnIndex => $width) {
            if ($width == -1) {
                $width = $this->getDefaultColumnDimension()->getWidth();
            }
            $this->getColumnDimension($columnIndex)->setWidth($width);
        }
        return $this;
    }

    /**
     * The widths of the auto-sized columns, as Worksheet::calculateColumnWidths() works them out
     * (-1: no text in the column), or null for a sheet left to the library (a formula).
     *
     * @return array<string, float|int>|null
     */
    protected function fastColumnWidths(): ?array
    {
        $autoSizes = [];
        foreach ($this->getColumnDimensions() as $colDimension) {
            if ($colDimension->getAutoSize()) {
                $autoSizes[$colDimension->getColumnIndex()] = -1;
            }
        }
        if ($autoSizes === []) {
            return [];
        }

        $spreadsheet = $this->getParentOrThrow();
        $defaultFont = $spreadsheet->getDefaultStyle()->getFont();
        $cells = $this->getCellCollection();
        // what a style gives the width: the format, the font, the rotation, the indent
        $styles = [];
        // the width of a text of a style (null: an empty formatted text, which does not count)
        $known = [];
        foreach ($this->getCoordinates(false) as $coordinate) {
            // as getCellOrNull() of the library (private): the cell, made the current one of the collection
            $cell = $cells->get($coordinate);
            if ($cell === null) {
                continue;
            }
            $column = $cells->getCurrentColumn();
            if (!isset($autoSizes[$column])) {
                continue;
            }
            if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                return null;
            }
            $xf = $cell->getXfIndex();
            if (!isset($styles[$xf])) {
                $style = $spreadsheet->getCellXfByIndex($xf);
                $alignment = $style->getAlignment();
                $styles[$xf] = [
                    (string)$style->getNumberFormat()->getFormatCode(true),
                    $style->getFont(),
                    (int)$alignment->getTextRotation(),
                    $alignment->getIndent() + (int)($alignment->getHorizontal() === Alignment::HORIZONTAL_CENTER),
                ];
            }
            // a float: measured as it is shown ("12345.678", as 7.3 did), not as the long text of the library
            $raw = $cell->getValue();
            $isFloat = is_float($raw);
            $value = $isFloat ? (string)$raw : $cell->getCalculatedValueString();
            $key = $xf . ($isFloat ? "\1" : "\0") . $value;
            if (array_key_exists($key, $known)) {
                $width = $known[$key];
            } else {
                [$format, $font, $rotation, $indent] = $styles[$xf];
                $text = $isFloat
                    ? NumberFormat::toFormattedString($raw, $format, null, true)
                    : NumberFormat::toFormattedString($value, $format);
                $width = $text === '' ? null : round(Font::calculateColumnWidth($font, $text, $rotation, $defaultFont, false, $indent), 3);
                // a long text is seldom there twice, and the texts met first are the ones met again (a choice, a
                // date, a user): not more are kept, for the memory of the export
                if (strlen($value) <= static::KEEP_TEXT_LENGTH && count($known) < static::KEEP_TEXTS) {
                    $known[$key] = $width;
                }
            }
            if ($width !== null) {
                $autoSizes[$column] = max($autoSizes[$column], $width);
            }
        }
        return $autoSizes;
    }
}
