<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\OperationLogAction;
use Exceedone\Exment\Services\DataImportExport\Formats\CsvFileWriter;
use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Services\DataImportExport\Formats\SpOut;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The bytes of the CSV export, as Exment 7.3 wrote them (PhpSpreadsheet): UTF-8 without a BOM
 * (unless export_append_csv_bom), every field in double quotes, a double quote doubled, the line
 * ending of the server. The export with openspout (EXMENT_EXPORT_LIBRARY=SP_OUT, the operation
 * log) writes the same; the import reads it, and the file of openspout (a BOM, quotes only
 * where needed), with either library.
 */
class CsvExportFormatTest extends FeatureTestBase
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
     * @return array<int, array<int, mixed>>
     */
    protected function sample(): array
    {
        return [
            ['id', 'name', 'note'],
            [1, 'a,b', 'say "hi"'],
            [2, '日本語', 'line1' . "\n" . 'line2'],
        ];
    }

    /**
     * The file of 7.3.8 for the sample.
     */
    protected function expected(): string
    {
        return '"id","name","note"' . PHP_EOL
            . '"1","a,b","say ""hi"""' . PHP_EOL
            . '"2","日本語","line1' . "\n" . 'line2"' . PHP_EOL;
    }

    /**
     * The bytes a format exports for the sample.
     */
    protected function export(FormatBase $format): string
    {
        $format->filebasename('csv_format_test')->background();
        $format->datalist([['name' => 'sheet1', 'outputs' => $this->sample()]]);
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

    public function testTheExportWritesTheFormatOf73(): void
    {
        $this->assertSame($this->expected(), $this->export(new PhpSpreadSheet\Csv()), 'PhpSpreadsheet (the default)');
        $this->assertSame($this->expected(), $this->export(new SpOut\Csv()), 'openspout (SP_OUT, the operation log)');
        $this->assertSame('"a","b"' . PHP_EOL, CsvFileWriter::line(['a', 'b']));
        $this->assertSame('"","TRUE","1.5"' . PHP_EOL, CsvFileWriter::line([null, true, 1.5]));
    }

    public function testTheSettingAddsTheBom(): void
    {
        config(['exment.export_append_csv_bom' => true]);
        $this->assertSame("\xEF\xBB\xBF" . $this->expected(), $this->export(new PhpSpreadSheet\Csv()));
        $this->assertSame("\xEF\xBB\xBF" . $this->expected(), $this->export(new SpOut\Csv()));
    }

    /**
     * The operation log export: the BOM, as 7.3 wrote it (spout), whatever the setting says;
     * every field quoted.
     */
    public function testTheOperationLogKeepsTheBom(): void
    {
        $action = new OperationLogAction();
        $withBom = "\xEF\xBB\xBF" . $this->expected();
        $settingOff = $this->export($action->getFormatClass('csv', ''));
        config(['exment.export_append_csv_bom' => true]);
        $settingOn = $this->export($action->getFormatClass('csv', ''));
        $this->assertSame($withBom, $settingOff, 'the setting off');
        $this->assertSame($withBom, $settingOn, 'the setting on');
        // the data export, the same setting off: no BOM
        config(['exment.export_append_csv_bom' => false]);
        $this->assertSame($this->expected(), $this->export(new SpOut\Csv()));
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
            ['4734561028447802e240', 7],
            ['-0', -3],
            [' 1', '42'],
        ];
    }

    /**
     * The texts are written as they are; the numbers as before. 7.3.15 (PhpSpreadsheet 1.30.9)
     * wrote the same, but for "1e5" and "12e3", which it changed to "100000" and "12000".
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
            . '"4734561028447802e240","7"' . PHP_EOL
            . '"0","-3"' . PHP_EOL
            . '" 1","42"' . PHP_EOL;
    }

    /**
     * @param iterable<mixed> $outputs
     */
    protected function exportRows(FormatBase $format, iterable $outputs): string
    {
        $format->filebasename('csv_format_test')->background();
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
        $format->filebasename('csv_format_test')->background();
        $format->datalist([['name' => 'sheet1', 'outputs' => $this->numberLikeRows()]]);
        $files = $format->createFile();
        $path = $files[0]['path'];
        try {
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
            $texts = ['1e5', '12e3', '00123', '=1+1', '44012300863247719e83', '4734561028447802e240'];
            foreach ($texts as $i => $text) {
                $cell = $sheet->getCell('A' . ($i + 2));
                $this->assertSame($text, $cell->getValue(), 'A' . ($i + 2));
                $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $cell->getDataType(), 'A' . ($i + 2));
            }
            $this->assertSame(' 1', $sheet->getCell('A9')->getValue());
            // the number column: numbers
            foreach (['B2' => 123, 'B3' => 1.5, 'B4' => 123, 'B5' => 1.5, 'B6' => -12.25, 'B7' => 7, 'B8' => -3, 'B9' => 42] as $address => $number) {
                $cell = $sheet->getCell($address);
                $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC, $cell->getDataType(), $address);
                $this->assertEquals($number, $cell->getValue(), $address);
            }
        } finally {
            if (\File::exists($path)) {
                \File::delete($path);
            }
        }
    }

    /**
     * The rows a format imports from a file.
     *
     * @return array<int, array<int, string>>
     */
    protected function import(FormatBase $format, string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'exmcsv');
        $this->assertIsString($path);
        file_put_contents($path, $bytes);
        try {
            $method = new \ReflectionMethod($format, 'getCsvArray');
            $rows = (array)$method->invoke($format, $path);
            return array_map(fn ($row) => array_map(fn ($value) => strval($value), (array)$row), $rows);
        } finally {
            @unlink($path);
        }
    }

    public function testTheImportReadsBothFormats(): void
    {
        $expected = [
            ['id', 'name', 'note'],
            ['1', 'a,b', 'say "hi"'],
            ['2', '日本語', 'line1' . "\n" . 'line2'],
        ];
        // the file of openspout in 7.4.0 rc5: a BOM, quotes only where needed
        $rc5 = "\xEF\xBB\xBF" . 'id,name,note' . "\n" . '1,"a,b","say ""hi"""' . "\n" . '2,日本語,"line1' . "\n" . 'line2"' . "\n";
        foreach ([new SpOut\Csv(), new PhpSpreadSheet\Csv()] as $format) {
            $this->assertSame($expected, $this->import($format, $this->expected()), get_class($format) . ': the format of 7.3');
            $this->assertSame($expected, $this->import($format, $rc5), get_class($format) . ': a BOM, quotes where needed');
        }
    }
}
