<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet\ExportValueBinder;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet\PhpSpreadSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * The export writes a small decimal as its digits ("0.00005"), never as PHP writes the float ("5.0E-5"): the csv
 * has the text, the xlsx the number with a format of its digits.
 */
class DecimalExportTextTest extends UnitTestBase
{
    public function testTheBinderKeepsTheDigitsOfASmallDecimal(): void
    {
        foreach (['0.00005', '0.00000001', '-0.00005'] as $text) {
            $this->assertSame(DataType::TYPE_STRING, ExportValueBinder::dataTypeForValue($text), $text);
        }
        // -0.00012 is written by PHP without the exponent ("-0.00012"): a number as before
        foreach (['1.5', '123', '999999999999.99', '-12.5', '-0.00012'] as $text) {
            $this->assertSame(DataType::TYPE_NUMERIC, ExportValueBinder::dataTypeForValue($text), $text);
        }
    }

    public function testTheCsvAndTheXlsxShowTheDigits(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $binder = Cell::getValueBinder();
        Cell::setValueBinder(new ExportValueBinder());
        try {
            $sheet->fromArray([['0.00005', '0.00000001', '1.5', '12345678901234567']], null, 'A1', false);
        } finally {
            Cell::setValueBinder($binder);
        }
        $path = tempnam(sys_get_temp_dir(), 'exm');
        $this->assertIsString($path);
        try {
            IOFactory::createWriter($spreadsheet, 'Csv')->save($path);
            $csv = (string)file_get_contents($path);
        } finally {
            @unlink($path);
        }
        $this->assertStringContainsString('0.00005', $csv);
        $this->assertStringContainsString('0.00000001', $csv);
        $this->assertStringNotContainsStringIgnoringCase('e-', $csv);

        // xlsx: the number, with a format of its digits (Excel's General would show 5E-05)
        $method = new \ReflectionMethod(PhpSpreadSheet::class, 'smallDecimalAsNumber');
        foreach (['A1', 'B1', 'C1', 'D1'] as $address) {
            $method->invoke(null, $sheet->getCell($address));
        }
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A1')->getDataType());
        $this->assertSame('0.00000', $sheet->getCell('A1')->getStyle()->getNumberFormat()->getFormatCode());
        $this->assertSame('0.00000000', $sheet->getCell('B1')->getStyle()->getNumberFormat()->getFormatCode());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('C1')->getDataType());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('D1')->getDataType());
    }
}
