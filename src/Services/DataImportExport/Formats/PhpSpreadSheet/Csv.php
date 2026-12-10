<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;

use PhpOffice\PhpSpreadsheet\IOFactory;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\DataImportExport\Formats\CsvFileWriter;
use Exceedone\Exment\Services\DataImportExport\Formats\CsvTrait;
use Exceedone\Exment\Services\ZipService;
use File;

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
