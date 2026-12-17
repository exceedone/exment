<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;

use PhpOffice\PhpSpreadsheet\IOFactory;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\DataImportExport\Formats\CsvFileWriter;
use Exceedone\Exment\Services\DataImportExport\Formats\CsvTrait;
use Exceedone\Exment\Services\DataImportExport\Providers\Export\ExportBatchReader;
use Exceedone\Exment\Services\ZipService;
use File;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class Csv extends PhpSpreadSheet
{
    use CsvTrait;

    // @phpstan-ignore-next-line
    protected $accept_extension = 'csv,zip';


    // @phpstan-ignore-next-line
    protected function _getData($request, $callbackZip, $callbackDefault)
    {
        // get file
        list($path, $extension, $originalName, $file) = $this->getFileInfo($request);

        // if zip, extract
        if ($extension == 'zip' && isset($file)) {
            $tmpdir = \Exment::getTmpFolderPath('data', false);
            $tmpfolderpath = getFullPath(path_join($tmpdir, short_uuid()), Define::DISKNAME_ADMIN_TMP, true);

            $filename = $file->store($tmpdir, Define::DISKNAME_ADMIN_TMP);
            $fullpath = getFullpath($filename, Define::DISKNAME_ADMIN_TMP);

            // open zip file
            $zipOpened = false;
            try {
                $zip = new \ZipArchive();
                //Define variable like flag to check exitsed file config (config.json) before extract zip file
                $res = $zip->open($fullpath);
                if ($res !== true) {
                    // numFiles is 0 on a zip that never opened, so every check below would
                    // silently pass. Stop here instead of extracting nothing.
                    throw new InvalidZipEntryException(strval(exmtrans('error.failure_import_file')));
                }
                $zipOpened = true;

                $zipEntryError = ZipService::validateZipEntries($zip);
                if ($zipEntryError !== null) {
                    throw new InvalidZipEntryException($zipEntryError);
                }

                $zip->extractTo($tmpfolderpath);

                // get all files
                $files = collect(\File::files($tmpfolderpath))->filter(function ($value) {
                    // @phpstan-ignore-next-line
                    return pathinfo($value)['extension'] == 'csv';
                });

                return $callbackZip($files);
            } finally {
                // delete tmp folder
                // close() on an archive that never opened throws ValueError on PHP 8,
                // which would replace the real error, so only close what we opened.
                if ($zipOpened && !is_nullorempty($zip)) {
                    $zip->close();
                }
                // delete zip
                if (isset($tmpfolderpath)) {
                    \File::deleteDirectory($tmpfolderpath);
                }
                if (isset($fullpath)) {
                    \File::delete($fullpath);
                }
            }
        } else {
            return $callbackDefault($path);
        }
    }


    // @phpstan-ignore-next-line
    protected function createWriter($spreadsheet)
    {
        /** @var \PhpOffice\PhpSpreadsheet\Writer\Csv $writer */
        $writer = IOFactory::createWriter($spreadsheet, 'Csv');
        // the format of the CSV of Exment (CsvFileWriter): set here, not left to the defaults of
        // the library, so another version of PhpSpreadsheet writes the same bytes.
        // a BOM only when the setting says so (export_append_csv_bom)
        $writer->setUseBOM(CsvFileWriter::useBom());
        $writer->setDelimiter(CsvFileWriter::DELIMITER);
        $writer->setEnclosure(CsvFileWriter::ENCLOSURE);
        $writer->setEnclosureRequired(true);
        $writer->setLineEnding(CsvFileWriter::LINE_ENDING);
        $writer->setExcelCompatibility(false);
        $writer->setIncludeSeparatorLine(false);
        return $writer;
    }

    // @phpstan-ignore-next-line
    protected function createReader()
    {
        return IOFactory::createReader('Csv');
    }

    /**
     * Rows given one at a time are written a batch after the other ("exment.export_batch_size"
     * rows; 0: the previous way, all the rows in one sheet in memory).
     */
    protected function writesRowsAsTheyCome(): bool
    {
        return ExportBatchReader::batchSize() > 0;
    }

    /**
     * Write the rows to the CSV file, a batch after the other: the memory is the one of a batch,
     * whatever the number of rows.
     *
     * The bytes are those of the export as it always was, because every batch is written by the
     * same code: the same sheet of PhpSpreadsheet filled the same way (fillSheet), the same writer
     * (createWriter). A line of a CSV depends on its own row only, but for the number of columns,
     * which the writer takes from the widest row of the sheet; so each batch after the first has
     * one more row in front, as wide as the first batch (the headers), which is not copied to
     * the file. NativeCsvWriter writes the same bytes without the sheet ("export_csv_native").
     *
     * @param mixed $sheet_name
     * @param iterable<mixed> $outputs
     * @param string $outputPath
     * @return void
     */
    protected function writeRowsAsTheyCome($sheet_name, iterable $outputs, string $outputPath)
    {
        $file = fopen($outputPath, 'wb');
        if ($file === false) {
            throw new \RuntimeException('Cannot open the file to write the CSV.');
        }
        $size = max(1, ExportBatchReader::batchSize());
        try {
            $width = null;
            $batch = [];
            foreach ($outputs as $output) {
                $batch[] = $output;
                if (count($batch) >= $size) {
                    $width = $this->writeBatch($file, $sheet_name, $batch, $width);
                    $batch = [];
                }
            }
            if (is_null($width) || count($batch) > 0) {
                $this->writeBatch($file, $sheet_name, $batch, $width);
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * Write one batch of rows at the end of the file.
     *
     * @param resource $file
     * @param mixed $sheet_name
     * @param array<int, mixed> $rows
     * @param int|null $width the columns of the file; null: these are its first rows
     * @return int the columns of the file
     */
    protected function writeBatch($file, $sheet_name, array $rows, ?int $width): int
    {
        // the same bytes, without a sheet of PhpSpreadsheet (NativeCsvWriter, "export_csv_native")
        if (NativeCsvWriter::enabled()) {
            $native = NativeCsvWriter::batch($rows, $width);
            if (!is_null($native)) {
                if (fwrite($file, $native[0]) === false) {
                    throw new \RuntimeException('Cannot write the CSV.');
                }
                return $native[1];
            }
        }

        $spreadsheet = new Spreadsheet();
        try {
            $sheet = new Worksheet($spreadsheet, $sheet_name);
            if (is_null($width)) {
                // the first rows: written as the whole file always was (the BOM of the setting first)
                $this->fillSheet($sheet, $rows);
                $spreadsheet->addSheet($sheet);
                $spreadsheet->removeSheetByIndex(0);
                $this->createWriter($spreadsheet)->save($file);
                return Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            }

            // the next rows: after one row as wide as the file, which is not copied
            $this->fillSheet($sheet, array_merge([array_fill(0, max(1, $width), 'x')], $rows));
            $spreadsheet->addSheet($sheet);
            $spreadsheet->removeSheetByIndex(0);
            $writer = $this->createWriter($spreadsheet);
            $writer->setUseBOM(false);
            $writer->setIncludeSeparatorLine(false);

            $buffer = fopen('php://temp', 'w+b');
            if ($buffer === false) {
                throw new \RuntimeException('Cannot open a temporary stream to write the CSV.');
            }
            try {
                $writer->save($buffer);
                rewind($buffer);
                $lineEnding = strval($writer->getLineEnding());
                $head = strval(fread($buffer, max(1024, 16 * $width + 1024)));
                $end = $lineEnding === '' ? false : strpos($head, $lineEnding);
                if ($end === false || !str_contains(substr($head, 0, $end), 'x')) {
                    throw new \RuntimeException('The CSV of a batch does not start with its first row.');
                }
                fseek($buffer, $end + strlen($lineEnding));
                stream_copy_to_stream($buffer, $file);
            } finally {
                fclose($buffer);
            }
            return $width;
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
            gc_collect_cycles();
        }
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
            $reader = $this->createReader();
            $reader->setInputEncoding('UTF-8');
            $reader->setDelimiter(",");
            $spreadsheet = $reader->load($file);

            $count += intval($spreadsheet->getActiveSheet()->getHighestRow());
        }

        return $count;
    }

    // @phpstan-ignore-next-line
    protected function getCsvArray($file, array $options = [])
    {
        // @phpstan-ignore-next-line
        $original_locale = setlocale(LC_CTYPE, 0);

        // set C locale
        if (0 === strpos(PHP_OS, 'WIN')) {
            setlocale(LC_CTYPE, 'C');
        }

        $reader = $this->createReader();
        $reader->setInputEncoding('UTF-8');
        $reader->setDelimiter(",");
        $spreadsheet = $reader->load($file);
        $array = $this->getDataFromSheet($spreadsheet->getActiveSheet(), false, false, $options);

        // revert to original locale
        // @phpstan-ignore-next-line
        setlocale(LC_CTYPE, $original_locale);

        return $array;
    }
}
