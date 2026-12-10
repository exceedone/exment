<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\SpOut;

use Exceedone\Exment\Services\DataImportExport\Formats\CsvFileWriter;
use Exceedone\Exment\Services\DataImportExport\Formats\CsvTrait;
use OpenSpout\Reader\CSV\Options as ReaderOptions;
use OpenSpout\Reader\CSV\Reader;

class Csv extends SpOut
{
    use CsvTrait;

    // @phpstan-ignore-next-line
    protected $accept_extension = 'csv,zip';


    /**
     * Get all csv's row count
     *
     * @param string|array|\Illuminate\Support\Collection $files
     * @return int
     */
    // @phpstan-ignore-next-line
    protected function getRowCount($files): int
    {
        $count = 0;
        if (is_string($files)) {
            $files = [$files];
        }

        // get data count
        foreach ($files as $file) {
            // UTF-8 and the comma: given when the reader is made (openspout)
            $reader = $this->createReader();
            $reader->open($file);

            // cannot row count directry, so loop
            foreach ($reader->getSheetIterator() as $sheet) {
                $sheetName = $sheet->getName();
                foreach ($sheet->getRowIterator() as $row) {
                    $count++;
                }
            }
        }

        return $count;
    }

    // @phpstan-ignore-next-line
    protected function getCsvArray($file, array $options = [])
    {
        // @phpstan-ignore-next-line
        $original_locale = setlocale(LC_CTYPE, 0);

        // set C locale
        if (\Exment::isWindows()) {
            setlocale(LC_CTYPE, 'C');
        }

        $reader = $this->createReader();
        $reader->open($file);

        $array = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $array = $this->getDataFromSheet($sheet, false, false, $options);
            // csv is only get first sheet.
            break;
        }

        // revert to original locale
        // @phpstan-ignore-next-line
        setlocale(LC_CTYPE, $original_locale);

        return $array;
    }


    /**
     * Not the writer of openspout (a BOM, and quotes only where needed): the CSV of Exment as
     * the PhpSpreadsheet export writes it (no BOM unless export_append_csv_bom, every field
     * quoted), whichever library exports.
     *
     * @return CsvFileWriter
     */
    // @phpstan-ignore-next-line
    protected function createWriter($spreadsheet)
    {
        return new CsvFileWriter();
    }


    /**
     * @return Reader UTF-8, comma
     */
    protected function createReader()
    {
        $options = new ReaderOptions();
        $options->ENCODING = 'UTF-8';
        $options->FIELD_DELIMITER = ',';
        return new Reader($options);
    }
}
