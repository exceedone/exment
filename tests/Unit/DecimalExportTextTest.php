<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\DataImportExport\Formats\CsvFileWriter;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet\ExportValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * The export writes a small decimal as its digits ("0.00005"), never as PHP writes the float ("5.0E-5"): the
 * value binder of the export (PhpSpreadsheet, csv and xlsx) and the csv writer of openspout.
 */
class DecimalExportTextTest extends UnitTestBase
{
    public function testTheBinderKeepsTheDigitsOfASmallDecimal(): void
    {
        foreach (['0.00005', '0.00000001', '-0.00012'] as $text) {
            $this->assertSame(DataType::TYPE_STRING, ExportValueBinder::dataTypeForValue($text), $text);
        }
        foreach (['1.5', '123', '999999999999.99', '-12.5'] as $text) {
            $this->assertSame(DataType::TYPE_NUMERIC, ExportValueBinder::dataTypeForValue($text), $text);
        }
    }

    public function testTheCsvHasTheDigits(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->setValueBinder(new ExportValueBinder());
        $spreadsheet->getActiveSheet()->fromArray([['0.00005', '0.00000001', '1.5', '999999999999.99']], null, 'A1', false);
        $path = tempnam(sys_get_temp_dir(), 'exm');
        $this->assertIsString($path);
        try {
            $writer = IOFactory::createWriter($spreadsheet, 'Csv');
            $writer->save($path);
            $csv = (string)file_get_contents($path);
        } finally {
            @unlink($path);
        }
        $this->assertStringContainsString('0.00005', $csv);
        $this->assertStringContainsString('0.00000001', $csv);
        $this->assertStringContainsString('999999999999.99', $csv);
        $this->assertStringNotContainsStringIgnoringCase('e-', $csv);

        $this->assertSame('"0.00005","1.5"' . PHP_EOL, CsvFileWriter::line(['0.00005', '1.5']));
    }
}
