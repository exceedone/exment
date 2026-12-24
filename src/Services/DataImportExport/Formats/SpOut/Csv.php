<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\SpOut;

use Exceedone\Exment\Services\DataImportExport\Formats\CsvFileWriter;
use Exceedone\Exment\Services\DataImportExport\Formats\CsvTrait;
use Exceedone\Exment\Compat\OpenSpout\Reader\CSV\Options as ReaderOptions;
use Exceedone\Exment\Compat\OpenSpout\Reader\CSV\Reader;

class Csv extends SpOut
{
    use CsvTrait;

    // @phpstan-ignore-next-line
    protected $accept_extension = 'csv,zip';

    /**
     * Whether the export writes the BOM; null: the setting "export_append_csv_bom".
     *
     * @var bool|null
     */
    protected $bom;

    /**
     * Write the BOM (true) or not (false) whatever the setting says (the operation log: true).
     *
     * @return $this
     */
    public function bom(?bool $bom)
    {
        $this->bom = $bom;
        return $this;
    }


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
                $count += $this->countRows($sheet);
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
        return new CsvFileWriter($this->bom);
    }


    /**
     * @return Reader UTF-8, comma
     */
    protected function createReader()
    {
        $options = new ReaderOptions();
        $options->ENCODING = 'UTF-8';
        $options->FIELD_DELIMITER = ',';
        // for the number of a row in the file; getDataFromSheet() skips them
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        return new Reader($options);
    }
}
