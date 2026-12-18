<?php

namespace Exceedone\Exment\Tests\Feature;

use PhpOffice\PhpSpreadsheet\IOFactory;

trait ImportTrait
{
    /**
     * The rows of a CSV file as their texts (an empty field: null, as toArray() gives it).
     *
     * Read with fgetcsv, not with the reader of PhpSpreadsheet: its value binder takes a text such as
     * "74257027182785906e52" (a suuid) for a number, and the test compared "7.4257027182786E+68" with the text the
     * file has. The export writes such a text as it is (ExportValueBinder).
     *
     * @param mixed $file
     * @return mixed
     */
    protected function _getCsvArray($file)
    {
        $handle = fopen(strval($file), 'rb');
        if ($handle === false) {
            $this->fail('The CSV is not readable: ' . strval($file));
        }
        $rows = [];
        try {
            $first = true;
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($first && isset($row[0]) && is_string($row[0])) {
                    // the BOM ("export_append_csv_bom")
                    $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
                }
                $first = false;
                $rows[] = array_map(function ($value) {
                    return ($value === null || $value === '') ? null : $value;
                }, $row);
            }
        } finally {
            fclose($handle);
        }
        return $rows;
    }

    /**
     * @param string $file_path
     * @return array<mixed>
     */
    protected function _getXlsxArray($file_path)
    {
        $reader = IOFactory::createReader('Xlsx');
        $spreadsheet = $reader->load($file_path);
        try {
            // get all data
            $datalist = [];
            foreach ($spreadsheet->getSheetNames() as $sheetName) {
                $sheet = $spreadsheet->getSheetByName($sheetName);
                $datalist[$sheetName] = getDataFromSheet($sheet, false, true);
            }

            return $datalist;
        } finally {
            // close workbook and release memory
            $spreadsheet->disconnectWorksheets();
            $spreadsheet->garbageCollect();
            unset($spreadsheet, $reader);
        }
    }
}
