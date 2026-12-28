<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\SpOut;

use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Row;
use Exceedone\Exment\Compat\OpenSpout\Reader\SheetInterface;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

abstract class SpOut extends FormatBase
{
    /**
     * create file
     * 1 sheet - 1 table data
     */
    // @phpstan-ignore-next-line
    public function createFile()
    {
        // define writers. if zip, set as array.
        $files = [];
        $sheet_name = null;
        $outputPath = null;

        // create excel
        $writer = $this->createWriter(null);
        foreach ($this->datalist as $index => $data) {
            $sheet_name = array_get($data, 'name');
            $outputs = array_get($data, 'outputs');

            // if output as zip, change file name.
            if ($this->isOutputAsZip()) {
                $outputPath = $this->getTmpFilePath($this->getRealFileName($sheet_name));
            }
            // if not output as zip, output file name is download file name.
            else {
                $outputPath = $this->getTmpFilePath($this->getFileName());
            }

            // If spout, have to set tmp file path.
            $writer->openToFile($outputPath);

            // each row is made when it is written (not all of them first): the rows may be given
            // one at a time (ProviderBase::rows()), and are then never all in memory
            $toCells = function ($output) {
                return array_map(function ($o) {
                    if ($o instanceof \Carbon\Carbon) {
                        $o = $o->__toString();
                    }
                    // a text starting with "=" stays a text (openspout would write it as a formula).
                    // The same as the PhpSpreadsheet export.
                    if (is_string($o) && str_starts_with($o, '=')) {
                        return new Cell\StringCell($o, null);
                    }
                    return Cell::fromValue($o);
                }, $output);
            };

            // set sheet name and create
            if ($writer instanceof \Exceedone\Exment\Compat\OpenSpout\Writer\XLSX\Writer) {
                if ($index == 0) {
                    $sheet = $writer->getCurrentSheet();
                } else {
                    $sheet = $writer->addNewSheetAndMakeItCurrent();
                }
                $sheet->setName($sheet_name);
            }

            foreach ($outputs as $output) {
                $writer->addRow(new Row($toCells($output)));
            }

            // if output as zip, save file, and new writer
            if ($this->isOutputAsZip()) {
                $writer->close();
                $files[] = [
                    'name' => $this->getRealFileName($sheet_name),
                    'path' => $outputPath,
                ];
                $writer = $this->createWriter(null);
            } else {
            }
        }

        if (!$this->isOutputAsZip()) {
            $writer->close();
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
     * Get Data from excel sheet
     * @param SheetInterface $sheet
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
            $this->checkRowNo(intval($row_no));
            if (!$this->isReadSheetRow($row_no, $options)) {
                continue;
            }

            // the rows after it are read
            if (static::skipsRow($data, static::rowHasValue($row))) {
                continue;
            }

            $cellItems = $row->getCells();
            $cells = [];
            foreach ($cellItems as $column_no => $cell) {
                if ($cell instanceof Cell\ErrorCell) {
                    $this->addNotDate($sheet->getName(), $data, $column_no, $cell->getRawValue());
                }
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
            static::addRow($data, $cells, intval($row_no));
        }

        return $data;
    }


    /**
     * Refuse a file whose row number cannot be (Xlsx).
     */
    protected function checkRowNo(int $row_no): void
    {
    }

    /**
     * The number of rows with a value, to compare with the limit of an import.
     *
     * @param SheetInterface<covariant \Exceedone\Exment\Compat\OpenSpout\Reader\RowIteratorInterface> $sheet
     */
    protected function countRows($sheet): int
    {
        $count = 0;
        foreach ($sheet->getRowIterator() as $row_no => $row) {
            $this->checkRowNo(intval($row_no));
            if (static::rowHasValue($row)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * hasValue() of a row as it is read: a file can have very many rows of empty cells, which are not converted.
     */
    protected static function rowHasValue(Row $row): bool
    {
        foreach ($row->getCells() as $cell) {
            $value = static::getRawCellValue($cell);
            if (!is_null($value) && $value !== '' && static::hasValue([is_string($value) ? mbTrim($value) : $value])) {
                return true;
            }
        }
        return false;
    }

    /**
     * get cell value
     *
     * @param Cell|string $cell
     * @param Worksheet|SheetInterface<\Exceedone\Exment\Compat\OpenSpout\Reader\RowIteratorInterface> $sheet
     * @param bool $isGetMerge
     * @return null
     */
    public function getCellValue($cell, $sheet, $isGetMerge = false)
    {
        if (is_string($cell)) {
            // @phpstan-ignore-next-line
            $cell = $sheet->getCell($cell);
        }

        // Cannot get merge cell
        // if merge cell, get from master cell
        // if ($isGetMerge && $cell->isInMergeRange()) {
        //     $mergeRange = $cell->getMergeRange();
        //     $cell = $sheet->getCell(explode(":", $mergeRange)[0]);
        // }

        // If SpOut, already Calculated.
        // $value = $cell->getCalculatedValue();
        $value = static::getRawCellValue($cell);

        // a duration ([h]:mm etc.): openspout gives a DateInterval.
        // spout 3 (7.3) gave the date from the Excel base date, so do the same.
        if ($value instanceof \DateInterval) {
            $value = static::dateIntervalToDateTime($value);
        }

        // is datetime, convert to date string
        if ($value instanceof \DateTimeInterface) {
            // check hmi
            if ($value->format('H') > 0 || $value->format('i') > 0 || $value->format('s') > 0) {
                $value = $value->format('Y-m-d H:i:s');
            } else {
                $value = $value->format('Y-m-d');
            }
        }
        // // if rich text, set plain value
        // elseif ($value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
        //     $value = $value->getPlainText();
        // }

        if (is_nullorempty($value)) {
            $value = null;
        }
        return \Exceedone\Exment\Services\DataImportExport\Formats\FormatBase::plainNumberCell($value);
    }

    /**
     * Get the value of the cell as it is in the file.
     *
     * openspout makes a FormulaCell from every text starting with "=" (a CSV cell, a text cell in xlsx).
     * Such a cell has no computed value, so its text is the value ("=abc" stays "=abc", as in 7.3).
     * A formula saved in xlsx has the value computed by the program that saved the file.
     * An ErrorCell is a value that is no date in a cell with the format of a date: what is in the file.
     *
     * @param Cell|\PhpOffice\PhpSpreadsheet\Cell\Cell $cell
     * @return mixed
     */
    public static function getRawCellValue($cell)
    {
        if ($cell instanceof Cell\FormulaCell) {
            return $cell->getComputedValue() ?? $cell->getValue();
        }
        if ($cell instanceof Cell\ErrorCell) {
            return $cell->getRawValue();
        }
        return $cell->getValue();
    }

    /**
     * Convert a duration to the date and time from the Excel base date (1899-12-30), as spout 3 did.
     *
     * @param \DateInterval $interval
     * @return \DateTimeImmutable
     */
    public static function dateIntervalToDateTime(\DateInterval $interval): \DateTimeImmutable
    {
        // hours can be over 24, and a negative duration has invert = 1. add() handles both.
        return (new \DateTimeImmutable('1899-12-30 00:00:00'))->add($interval);
    }
}
