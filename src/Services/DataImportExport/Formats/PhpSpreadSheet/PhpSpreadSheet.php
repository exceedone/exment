<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;

use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell;

abstract class PhpSpreadSheet extends FormatBase
{
    /**
     * The columns of the sheet being written whose values are texts (0: the first; ProviderBase::textColumnIndexes),
     * keyed by their index.
     *
     * @var array<int, true>
     */
    protected $textColumns = [];

    /**
     * create file
     * 1 sheet - 1 table data
     */
    // @phpstan-ignore-next-line
    public function createFile()
    {
        // define writers. if zip, set as array.
        $files = [];
        // create excel
        $spreadsheet = new Spreadsheet();
        $sheet_name = null;
        $outputPath = null;
        // a file that is not a zip was written from rows given one at a time (writeRowsAsTheyCome)
        $written = false;
        $first = true;
        foreach ($this->datalist as $index => $data) {
            $sheet_name = array_get($data, 'name');
            $outputs = array_get($data, 'outputs');
            $this->textColumns = [];
            foreach ((array)array_get($data, 'textColumns', []) as $textColumn) {
                $this->textColumns[(int)$textColumn] = true;
            }
            $isFirst = $first;
            $first = false;

            // if output as zip, change file name.
            if ($this->isOutputAsZip()) {
                $outputPath = $this->getTmpFilePath($this->getRealFileName($sheet_name));
            }
            // if not output as zip, output file name is download file name.
            else {
                $outputPath = $this->getTmpFilePath($this->getFileName());
            }

            // rows given one at a time (ProviderBase::rows()), and a format written a row after
            // the other (csv): written a batch at a time, never all in memory
            if ($outputs instanceof \Traversable && $this->writesRowsAsTheyCome()) {
                if ($this->isOutputAsZip()) {
                    $this->writeRowsAsTheyCome($sheet_name, $outputs, $outputPath);
                    $files[] = [
                        'name' => $this->getRealFileName($sheet_name),
                        'path' => $outputPath,
                    ];
                } elseif ($isFirst) {
                    // one file that is not a zip is its first sheet (what the writer saves)
                    $this->writeRowsAsTheyCome($sheet_name, $outputs, $outputPath);
                    $written = true;
                } else {
                    // the other sheets are not in the file; read as before (their count)
                    foreach ($outputs as $unused) {
                        continue;
                    }
                }
                continue;
            }
            if ($outputs instanceof \Traversable) {
                // xlsx: the library writes the file from all its cells
                $outputs = iterator_to_array($outputs, false);
            }

            // in the workbook before it is filled: the style of a cell (the number format of a small decimal,
            // smallDecimalAsNumber) needs the workbook of its sheet
            // the widths of its auto-sized columns worked out once for each text (ExportWorksheet)
            $sheet = new ExportWorksheet($spreadsheet, $sheet_name);
            $spreadsheet->addSheet($sheet);
            $this->fillSheet($sheet, $outputs);
            // the cells have the values now: the rows are not kept while the file is written
            unset($outputs, $data);

            if ($this->isOutputAsZip()) {
                $spreadsheet->removeSheetByIndex(0);

                // save file
                $writer = $this->createWriter($spreadsheet);
                $writer->save($outputPath);

                $files[] = [
                    'name' => $this->getRealFileName($sheet_name),
                    'path' => $outputPath,
                ];

                // recreate Spreadsheet
                $spreadsheet = new Spreadsheet();
            }
        }

        if (!$this->isOutputAsZip()) {
            if (!$written) {
                $spreadsheet->removeSheetByIndex(0);

                $writer = $this->createWriter($spreadsheet);
                $writer->save($outputPath);
            }
            $files[] = [
                'name' => $this->getFileName(),
                'path' => $outputPath,
            ];
        }

        // create download file
        $this->createDownloadFile($files);

        return $files;
    }

    /**
     * Put the rows into the sheet, as the export writes them: a text starting with "=" or ending
     * with "%" stays a text, and so does a text like "12e3" (ExportValueBinder), the columns sized
     * to their content. The values of a text column (textColumns) are text cells, whatever they look like
     * ("-0", "+5", "0012", "0.00005"): the file has the text of the record, and gives it back when imported.
     *
     * @param Worksheet $sheet
     * @param array<mixed> $outputs
     * @return void
     */
    protected function fillSheet(Worksheet $sheet, array $outputs)
    {
        $sheet->getParent()?->setValueBinder(new ExportValueBinder());
        $smallDecimalsAsNumbers = $this instanceof Xlsx;
        $outputs = array_values($outputs);
        $this->putRows($sheet, $outputs);

        // set autosize
        if (count($outputs) > 0) {
            // convert folmula cell to string
            $highestRow = $sheet->getHighestRow();
            $highestColumn = $sheet->getHighestColumn();
            $highestColumnIndex = Cell\Coordinate::columnIndexFromString($highestColumn);
            $hasTextColumns = count($this->textColumns) > 0;
            for ($row = 1; $row <= $highestRow; ++$row) {
                // the values of the row in the order of its cells, once per row (not once per cell)
                $rowValues = $hasTextColumns ? static::rowValues($outputs[$row - 1] ?? null) : null;
                for ($col = 1; $col <= $highestColumnIndex; ++$col) {
                    // by its address ("B3"): getCellByColumnAndRow() is gone in PhpSpreadsheet 2 (ISS00170)
                    $cell = $sheet->getCell(Cell\Coordinate::stringFromColumnIndex($col) . $row);
                    // a text column: its text as it is (put by putRows; here only an empty text or the number 0,
                    // which the rows leave out, as fromArray() does)
                    if (isset($this->textColumns[$col - 1])) {
                        if ($rowValues !== null) {
                            static::emptyTextCell($cell, $rowValues[$col - 1] ?? null);
                        }
                        continue;
                    }
                    if (strpos_ex($cell->getValue(), '=') === 0) {
                        $cell->setDataType(Cell\DataType::TYPE_STRING);
                    }
                    // set percent last, set as string
                    elseif (rstrpos($cell->getValue(), '%') === 0) {
                        $cell->setDataType(Cell\DataType::TYPE_STRING);
                    }
                    // xlsx: a small decimal ("0.00005", kept a text by ExportValueBinder for the csv) is a number with
                    // a format of its digits ("0.00000"): Excel's General would show 5E-05, and the column sorts as numbers
                    elseif ($smallDecimalsAsNumbers) {
                        static::smallDecimalAsNumber($cell);
                    }
                }
            }
            $counts = count($outputs[0]);
            for ($i = 0; $i < $counts; $i++) {
                $sheet->getColumnDimension(getCellAlphabet($i + 1))->setAutoSize(true);
            }
        }
    }

    /**
     * Put the rows into the sheet as fromArray() does (a value that equals null, such as "" or 0, is left out; a value
     * has the type the binder gives it), but for the values of a text column (textColumns): a text or an integer is
     * put once as the text cell it is, not first as the binder types it ("-0": the number 0) and then again as a
     * text. Which column is a text column is known once per sheet, not worked out per cell.
     *
     * @param array<int, mixed> $outputs
     */
    protected function putRows(Worksheet $sheet, array $outputs): void
    {
        // a list of values, not of rows: fromArray() takes it for one row
        if (count($this->textColumns) === 0 || !is_array(end($outputs))) {
            $sheet->fromArray($outputs, null, 'A1', false);
            return;
        }
        $textColumns = $this->textColumns;
        $rowNo = 1;
        foreach ($outputs as $rowData) {
            $isArray = is_array($rowData);
            $index = 0;
            foreach ($rowData as $cellValue) {
                // the same test as fromArray() (loose: "" and 0 equal null)
                if ($cellValue != null) {
                    $address = Cell\Coordinate::stringFromColumnIndex($index + 1) . $rowNo;
                    if ($isArray && isset($textColumns[$index]) && (is_string($cellValue) || is_int($cellValue))) {
                        $sheet->getCell($address)->setValueExplicit((string)$cellValue, Cell\DataType::TYPE_STRING);
                    } else {
                        $sheet->getCell($address)->setValue($cellValue);
                    }
                }
                $index++;
            }
            $rowNo++;
        }
    }

    /**
     * The values of a row of the outputs in the order of its cells (fromArray() puts them in that order, whatever
     * the keys), or null for a row that is not an array.
     *
     * @param mixed $row
     * @return array<int, mixed>|null
     */
    protected static function rowValues($row): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        return array_is_list($row) ? $row : array_values($row);
    }

    /**
     * The cell of a text column whose value putRows() left out, as fromArray() does: an empty text, or the integer 0
     * (written "0"), is a text cell too.
     *
     * @param mixed $value the value of the cell in its row
     */
    protected static function emptyTextCell(Cell\Cell $cell, $value): void
    {
        if ((is_string($value) || is_int($value)) && $value == null) {
            $cell->setValueExplicit((string)$value, Cell\DataType::TYPE_STRING);
        }
    }

    /**
     * A cell with the text of a small decimal (ExportValueBinder::isSmallDecimal): the number, with a number format
     * of exactly its digits ("0.00005": "0.00000"), so Excel shows the digits and not 5E-05.
     */
    protected static function smallDecimalAsNumber(Cell\Cell $cell): void
    {
        $value = $cell->getValue();
        if (!is_string($value) || !ExportValueBinder::isSmallDecimal($value)) {
            return;
        }
        $plain = \Exceedone\Exment\Services\DecimalText::plain($value);
        // a large one (more digits than a float holds) stays the text of its digits
        if (!is_string($plain) || abs((float)$plain) >= 1) {
            return;
        }
        $point = strpos($plain, '.');
        $decimals = $point === false ? 0 : strlen($plain) - $point - 1;
        $cell->setValueExplicit((float)$plain, Cell\DataType::TYPE_NUMERIC);
        $cell->getStyle()->getNumberFormat()->setFormatCode($decimals > 0 ? '0.' . str_repeat('0', $decimals) : '0');
    }

    /**
     * Whether this format writes rows given one at a time a batch after the other (csv), so the
     * rows of a large export are never all in memory. xlsx: no, the library needs all the cells.
     */
    protected function writesRowsAsTheyCome(): bool
    {
        return false;
    }

    /**
     * Write the rows to the file, a batch after the other (see writesRowsAsTheyCome).
     *
     * @param mixed $sheet_name
     * @param iterable<mixed> $outputs
     * @param string $outputPath
     * @return void
     */
    protected function writeRowsAsTheyCome($sheet_name, iterable $outputs, string $outputPath)
    {
        throw new \LogicException('This format does not write rows as they come.');
    }

    /**
     * Get Data from Excel sheet
     * @param Worksheet $sheet
     * @param bool $keyvalue
     * @param bool $isGetMerge
     * @param array $options
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getDataFromSheet($sheet, bool $keyvalue = false, bool $isGetMerge = false, array $options = []): array
    {
        $data = [];
        foreach ($sheet->getRowIterator() as $row_no => $row) {
            if (!$this->isReadSheetRow($row_no, $options)) {
                continue;
            }

            $cellIterator = $row->getCellIterator();
            $cellIterator->setIterateOnlyExistingCells(false); // This loops through all cells,
            $cells = [];
            foreach ($cellIterator as $column_no => $cell) {
                $value = $this->getCellValue($cell, $sheet, $isGetMerge);

                // if keyvalue, set array as key value
                if ($keyvalue) {
                    $key = $this->getCellValue($column_no."1", $sheet, $isGetMerge);
                    $cells[$key] = mbTrim($value);
                }
                // if false, set as array
                else {
                    $cells[] = mbTrim($value);
                }
            }
            // an import reads on after a row without a value
            if ($options['skip_empty_rows'] ?? false) {
                if (!static::skipsRow($data, static::hasValue($cells))) {
                    static::addRow($data, $cells, intval($row_no));
                }
                continue;
            }
            // a template, and a plugin that reads a sheet, end there
            if (!static::hasValue($cells)) {
                break;
            }
            $data[] = $cells;
        }

        return $data;
    }


    /**
     * get cell value
     *
     * @param string|Cell\Cell $cell
     * @param Worksheet $sheet
     * @param boolean $isGetMerge
     * @return mixed
     */
    public function getCellValue($cell, $sheet, $isGetMerge = false)
    {
        if (is_string($cell)) {
            $cell = $sheet->getCell($cell);
        }

        // if merge cell, get from master cell
        if ($isGetMerge && $cell->isInMergeRange()) {
            $mergeRange = $cell->getMergeRange();
            // @phpstan-ignore-next-line
            $cell = $sheet->getCell(explode(":", $mergeRange)[0]);
        }

        $value = $cell->getCalculatedValue();
        // is datetime, convert to date string
        if (\PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($cell) && is_numeric($value)) {
            // @phpstan-ignore-next-line
            $date = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($value);
            if (floatval($value) < 1) {
                $value = $date->format('H:i:s');
            } else {
                $value = ctype_digit(strval($value)) ? $date->format('Y-m-d') : $date->format('Y-m-d H:i:s');
            }
        }
        // if rich text, set plain value
        elseif ($value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
            $value = $value->getPlainText();
        }
        return \Exceedone\Exment\Services\DataImportExport\Formats\FormatBase::plainNumberCell($value);
    }
}
