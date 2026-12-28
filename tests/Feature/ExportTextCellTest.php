<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Tests\TestDefine;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * The export (PhpSpreadsheet: csv, xlsx) writes a text that looks like a number with an exponent
 * ("12e3", "123456789012345678e0") as it is, not as the number PhpSpreadsheet takes it for.
 */
class ExportTextCellTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['exment.export_append_csv_bom' => false]);
    }

    protected function tearDown(): void
    {
        config(['exment.export_append_csv_bom' => false]);
        parent::tearDown();
    }

    /**
     * A text column with texts that look like numbers, and a number column.
     *
     * @return array<int, array<int, mixed>>
     */
    protected function numberLikeRows(): array
    {
        return [
            ['text', 'number'],
            ['1e5', 123],
            ['12e3', 1.5],
            ['00123', '123'],
            ['=1+1', '1.5'],
            ['44012300863247719e83', '-12.25'],
            ['123456789012345678e0', 7],
            ['-0', -3],
            [' 1', '42'],
            // suuids of a real export that 7.3.15 wrote as floats ("3.81483911216E+18")
            ['381483911216002385e1', 8],
            ['562215687881449434e1', '9'],
        ];
    }

    /**
     * The texts are written as they are; the numbers as before. 7.3.15 wrote the same, but for
     * "1e5", "12e3", "123456789012345678e0", "381483911216002385e1" and "562215687881449434e1",
     * which it changed to numbers.
     * "-0" is written "0", as 7.3.15 did (the number column keeps the way of PhpSpreadsheet).
     */
    protected function numberLikeExpected(): string
    {
        return '"text","number"' . PHP_EOL
            . '"1e5","123"' . PHP_EOL
            . '"12e3","1.5"' . PHP_EOL
            . '"00123","123"' . PHP_EOL
            . '"=1+1","1.5"' . PHP_EOL
            . '"44012300863247719e83","-12.25"' . PHP_EOL
            . '"123456789012345678e0","7"' . PHP_EOL
            . '"0","-3"' . PHP_EOL
            . '" 1","42"' . PHP_EOL
            . '"381483911216002385e1","8"' . PHP_EOL
            . '"562215687881449434e1","9"' . PHP_EOL;
    }

    /**
     * @param iterable<mixed> $outputs
     */
    protected function exportRows(FormatBase $format, iterable $outputs): string
    {
        $format->filebasename('export_text_cell_test')->background();
        $format->datalist([['name' => 'sheet1', 'outputs' => $outputs]]);
        $files = $format->createFile();
        $path = $files[0]['path'];
        try {
            return strval(file_get_contents($path));
        } finally {
            if (\File::exists($path)) {
                \File::delete($path);
            }
        }
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     * @return \Generator<int, array<int, mixed>>
     */
    protected function oneAtATime(array $rows): \Generator
    {
        foreach ($rows as $row) {
            yield $row;
        }
    }

    public function testATextThatLooksLikeANumberStaysAText(): void
    {
        $rows = $this->numberLikeRows();
        $expected = $this->numberLikeExpected();
        try {
            // all the rows in one sheet (the previous way)
            config(['exment.export_batch_size' => 0]);
            $this->assertSame($expected, $this->exportRows(new PhpSpreadSheet\Csv(), $rows), 'one sheet');
            $this->assertSame($expected, $this->exportRows(new PhpSpreadSheet\Csv(), $this->oneAtATime($rows)), 'one sheet, rows one at a time');
            // a batch after the other (ExportBatchReader), the rows after the first batch too
            foreach ([1000, 3, 1] as $size) {
                config(['exment.export_batch_size' => $size]);
                $this->assertSame($expected, $this->exportRows(new PhpSpreadSheet\Csv(), $this->oneAtATime($rows)), 'batches of ' . $size);
            }
        } finally {
            config(['exment.export_batch_size' => null]);
        }
    }

    public function testATextThatLooksLikeANumberIsATextCellOfTheXlsx(): void
    {
        $format = new PhpSpreadSheet\Xlsx();
        $format->filebasename('export_text_cell_test')->background();
        $format->datalist([['name' => 'sheet1', 'outputs' => $this->numberLikeRows()]]);
        $files = $format->createFile();
        $path = $files[0]['path'];
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
            $texts = ['1e5', '12e3', '00123', '=1+1', '44012300863247719e83', '123456789012345678e0'];
            foreach ($texts as $i => $text) {
                $cell = $sheet->getCell('A' . ($i + 2));
                $this->assertSame($text, $cell->getValue(), 'A' . ($i + 2));
                $this->assertSame(DataType::TYPE_STRING, $cell->getDataType(), 'A' . ($i + 2));
            }
            $this->assertSame(' 1', $sheet->getCell('A9')->getValue());
            foreach (['A10' => '381483911216002385e1', 'A11' => '562215687881449434e1'] as $address => $text) {
                $this->assertSame($text, $sheet->getCell($address)->getValue(), $address);
                $this->assertSame(DataType::TYPE_STRING, $sheet->getCell($address)->getDataType(), $address);
            }
            // the number column: numbers
            foreach (['B2' => 123, 'B3' => 1.5, 'B4' => 123, 'B5' => 1.5, 'B6' => -12.25, 'B7' => 7, 'B8' => -3, 'B9' => 42, 'B10' => 8, 'B11' => 9] as $address => $number) {
                $cell = $sheet->getCell($address);
                $this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType(), $address);
                $this->assertEquals($number, $cell->getValue(), $address);
            }
        } finally {
            if (\File::exists($path)) {
                \File::delete($path);
            }
        }
    }

    /**
     * PhpSpreadsheet 1 has one value binder for all the cells: the export puts back the one it found.
     */
    public function testTheExportPutsBackTheValueBinder(): void
    {
        $before = Cell::getValueBinder();
        $this->exportRows(new PhpSpreadSheet\Csv(), $this->numberLikeRows());
        $this->assertSame($before, Cell::getValueBinder());
        $this->assertNotInstanceOf(PhpSpreadSheet\ExportValueBinder::class, Cell::getValueBinder());
    }
}
