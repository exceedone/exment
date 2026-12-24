<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\SpOut;

use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Services\DataImportExport\Formats\XlsxTrait;
use Exceedone\Exment\Compat\OpenSpout\Common\Exception\OpenSpoutException;
use Exceedone\Exment\Compat\OpenSpout\Reader\ReaderInterface;
use Exceedone\Exment\Compat\OpenSpout\Reader\XLSX\Options as ReaderOptions;
use Exceedone\Exment\Compat\OpenSpout\Reader\XLSX\Reader;
use Exceedone\Exment\Compat\OpenSpout\Writer\XLSX\Writer;

class Xlsx extends SpOut
{
    use XlsxTrait;

    // @phpstan-ignore-next-line
    protected $accept_extension = 'xlsx';

    /**
     * get data table list. contains self table, and relations (if contains)
     */
    // @phpstan-ignore-next-line
    public function getDataTable($request, array $options = [])
    {
        $options = $this->getDataOptions($options);
        return $this->_getData($request, function (ReaderInterface $reader) use ($options) {
            // if over row size, return number
            if (boolval($options['checkCount'])) {
                if (($count = $this->getRowCount($reader)) > (config('exment.import_max_row_count', 1000) + 2)) {
                    return $count;
                }
            }

            // get all data
            $datalist = [];

            foreach ($reader->getSheetIterator() as $sheet) {
                $sheetName = $sheet->getName();
                $datalist[$sheetName] = $this->getDataFromSheet($sheet, false, true, $options);
            }

            return $datalist;
        });
    }


    // @phpstan-ignore-next-line
    protected function _getData($request, $callback)
    {
        list($path, $extension, $originalName, $file) = $this->getFileInfo($request);

        $reader = $this->createReader();
        try {
            $reader->open($path);
            return $callback($reader);
        } catch (OpenSpoutException $ex) {
            // a file named .xlsx that is not a readable xlsx (broken, renamed) is a user mistake:
            // answer the format error in the import modal instead of a blank 500.
            throw new InvalidZipEntryException(strval(exmtrans('error.failure_import_file')), 0, $ex);
        } finally {
        }
    }


    /**
     * A sheet of Excel has 1,048,576 rows. A file that names a later one was not made by it, and every row up to that number
     * would be gone through.
     */
    protected function checkRowNo(int $row_no): void
    {
        if ($row_no > 1048576) {
            throw new InvalidZipEntryException(strval(exmtrans('error.failure_import_file')));
        }
    }


    /**
     * Get all sheet's row count
     *
     * @param ReaderInterface<\Exceedone\Exment\Compat\OpenSpout\Reader\SheetIteratorInterface<\Exceedone\Exment\Compat\OpenSpout\Reader\SheetInterface<\Exceedone\Exment\Compat\OpenSpout\Reader\RowIteratorInterface>>> $reader
     * @return int
     */
    protected function getRowCount(ReaderInterface $reader): int
    {
        $count = 0;

        // get data count
        // cannot row count directry, so loop
        foreach ($reader->getSheetIterator() as $sheet) {
            $count += $this->countRows($sheet);
        }

        return $count;
    }


    /**
     * @return Writer
     */
    // @phpstan-ignore-next-line
    protected function createWriter($spreadsheet)
    {
        return new Writer();
    }


    /**
     * @return Reader
     */
    protected function createReader()
    {
        $options = new ReaderOptions();
        // for the number of a row in the file; getDataFromSheet() skips them
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        return new Reader($options);
    }
}
