<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet\ExportWorksheet;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * The XLSX export with the widths of its auto-sized columns worked out once for each text of a style
 * (ExportWorksheet, "exment.export_xlsx_fast_autosize") is the same file as the one PhpSpreadsheet
 * writes when it works them out cell by cell: every part of the zip but the time of the document, and
 * the widths of the columns (<cols>), which are the library's but for a column of decimal numbers
 * (measured as shown, "12.3", as 7.3 did).
 */
class XlsxExportAutoSizeTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        config(['exment.export_xlsx_fast_autosize' => true]);
    }

    protected function tearDown(): void
    {
        config(['exment.export_xlsx_fast_autosize' => true]);
        parent::tearDown();
    }

    /**
     * The parts of an xlsx file, but the time it was made (docProps/core.xml).
     *
     * @return array<string, string>
     */
    protected function parts(string $path): array
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'the file is a zip');
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = strval($zip->getNameIndex($i));
            if ($name === 'docProps/core.xml') {
                continue;
            }
            $parts[$name] = strval($zip->getFromIndex($i));
        }
        $zip->close();
        ksort($parts);
        return $parts;
    }

    /**
     * The parts with the widths of the columns of the sheets left out.
     *
     * @param array<string, string> $parts
     * @return array<string, string>
     */
    protected function withoutWidths(array $parts): array
    {
        foreach ($parts as $name => $xml) {
            if (str_starts_with($name, 'xl/worksheets/')) {
                $parts[$name] = strval(preg_replace('#<cols>.*?</cols>#s', '<cols/>', $xml));
            }
        }
        return $parts;
    }

    /**
     * The parts of the xlsx the export writes for the rows, with the setting off or on.
     *
     * @param array<int, array<int|string, mixed>> $rows
     * @param array<int, int> $textColumns
     * @return array<string, string>
     */
    protected function write(bool $fast, array $rows, array $textColumns = []): array
    {
        config(['exment.export_xlsx_fast_autosize' => $fast]);
        $format = new PhpSpreadSheet\Xlsx();
        $format->filebasename('xlsx_autosize_test')->background();
        $format->datalist([['name' => 'sheet1', 'outputs' => $rows, 'textColumns' => $textColumns]]);
        $files = $format->createFile();
        try {
            return $this->parts($files[0]['path']);
        } finally {
            \File::delete($files[0]['path']);
            config(['exment.export_xlsx_fast_autosize' => true]);
        }
    }

    /**
     * @return array<int, mixed>
     */
    protected function values(): array
    {
        return [
            'plain', 'a,b', 'say "hi"', "line1\nline2", "a much longer first line\nshort", "cr\r\nlf", ' lead', 'trail ',
            '日本語のテキスト', '絵文字😀👍🏽', '', 'ｶﾀｶﾅ', 'WWWWWWWWWW', 'iiiiiiiiii',
            '=1+1', '50%', '#N/A', 'TRUE', '00123', '0012.5', '-0', '+1', '.5', '1.50', '1e5', '12e3', '44012300863247719e83',
            '0.00005', '0.00000001', '123.456', '12345678901234567.125', '999999999999999', '1000000000000000',
            1, 0, -1, 123456789, PHP_INT_MAX, 1.5, -1.5, 0.1 + 0.2, 1e-7, 1e15, 1e20, 1 / 3, 100.0,
            true, false, null,
            new \DateTime('2026-12-17 09:30:15'), \Carbon\Carbon::create(2026, 1, 2, 3, 4, 5),
            str_repeat('長い', 150), str_repeat('long text ', 30),
        ];
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    protected function rows(): array
    {
        $rows = [['id', 'value', 'text', 'number', 'empty'], ['ID', '値', 'テキスト', '数', '空']];
        foreach ($this->values() as $index => $value) {
            $rows[] = [$index + 1, $value, $value, $index * 1.25, null];
            // the same values again: the widths kept for a text are used for the next cells
            $rows[] = [$index + 1000, $value, 'x', -$index, null];
        }
        return $rows;
    }

    public function testTheSameFileForEveryKindOfValue(): void
    {
        $this->assertSame($this->withoutWidths($this->write(false, $this->rows())), $this->withoutWidths($this->write(true, $this->rows())), 'values');
        $this->assertSame($this->withoutWidths($this->write(false, $this->rows(), [1, 2])), $this->withoutWidths($this->write(true, $this->rows(), [1, 2])), 'values in text columns');
        // no decimal number: the widths too
        $odd = [['a', 'b', 'c'], [1], [2, 'x', 'y', 'z', 'longer'], [null, '', 0, '0', false], [], [null, null, 'only']];
        $this->assertSame($this->write(false, $odd), $this->write(true, $odd), 'odd rows');
        $texts = [['id', 'text', 'int'], ['ID', 'テキスト', '数']];
        foreach ($this->values() as $index => $value) {
            if (!is_float($value) && !(is_string($value) && is_numeric($value) && str_contains($value, '.'))) {
                $texts[] = [$index, $value, $index * 7];
            }
        }
        $this->assertSame($this->write(false, $texts), $this->write(true, $texts), 'values without a decimal number');
    }

    /**
     * The widths of the auto-sized columns of a sheet made by $fill, the setting off or on.
     *
     * @param array<int, string> $columns
     * @return array<string, float>
     */
    protected function widths(bool $fast, callable $fill, array $columns): array
    {
        config(['exment.export_xlsx_fast_autosize' => $fast]);
        try {
            $spreadsheet = new Spreadsheet();
            $sheet = new ExportWorksheet($spreadsheet, 'widths');
            $spreadsheet->addSheet($sheet);
            $fill($sheet);
            foreach ($columns as $column) {
                $sheet->getColumnDimension($column)->setAutoSize(true);
            }
            $sheet->calculateColumnWidths();
            $widths = [];
            foreach ($columns as $column) {
                $widths[$column] = $sheet->getColumnDimension($column)->getWidth();
            }
            $spreadsheet->disconnectWorksheets();
            return $widths;
        } finally {
            config(['exment.export_xlsx_fast_autosize' => true]);
        }
    }

    /**
     * The widths are those of the library: one column is wider than another, an empty one has the default width.
     */
    public function testTheWidthsAreTheOnesOfTheLibrary(): void
    {
        $fill = function ($sheet) {
            // no decimal number (measured as shown, testADecimalNumberIsMeasuredAsItIsShown)
            $sheet->fromArray([['short', str_repeat('wide text ', 10), 12345678], ['x', 'y', true]]);
        };
        $columns = ['A', 'B', 'C', 'D'];
        $widths = $this->widths(true, $fill, $columns);
        $this->assertSame($this->widths(false, $fill, $columns), $widths);
        $this->assertGreaterThan($widths['A'], $widths['B']);
    }

    /**
     * A decimal number is measured as it is shown ("12345.678", as 7.3 did): the width of its text. The library
     * measures the fraction it subtracts in PHP ("12345.677999999999997", StringHelper::convertToString), a wider
     * column (207: rate 12.9 -> 23.4).
     */
    public function testADecimalNumberIsMeasuredAsItIsShown(): void
    {
        $fill = function ($sheet) {
            $sheet->fromArray([[12345.678, 1234.5678, 0.1 + 0.2]]);
            $sheet->getCell('A2')->setValueExplicit('12345.678', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->getCell('B2')->setValueExplicit('1234.5678', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->getCell('C2')->setValueExplicit('0.3', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        };
        $texts = function ($sheet) {
            $sheet->getCell('A1')->setValueExplicit('12345.678', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->getCell('B1')->setValueExplicit('1234.5678', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->getCell('C1')->setValueExplicit('0.3', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        };
        $fast = $this->widths(true, $fill, ['A', 'B', 'C']);
        $this->assertSame($this->widths(false, $texts, ['A', 'B', 'C']), $fast);
        $this->assertGreaterThan($fast['A'], $this->widths(false, $fill, ['A'])['A'], 'the library measures a longer text');
    }

    /**
     * A formula or merged cells: the library works the widths out, the same widths.
     */
    public function testWhatItDoesNotHandleIsLeftToTheLibrary(): void
    {
        $formula = function ($sheet) {
            $sheet->fromArray([[1, 2, '=A1+B1'], ['text', 'more text', 'x']]);
        };
        $merged = function ($sheet) {
            $sheet->fromArray([[1, 2, 3], ['text', 'more text', 'x']]);
            $sheet->mergeCells('A2:B2');
        };
        foreach (['formula' => $formula, 'merged' => $merged] as $name => $fill) {
            $this->assertSame($this->widths(false, $fill, ['A', 'B', 'C']), $this->widths(true, $fill, ['A', 'B', 'C']), $name);
        }
    }

    /**
     * The export of the table of every column type, with its settings (a zip of xlsx files is not made: one
     * workbook with a sheet for each), the setting off and on.
     */
    public function testTheExportOfATableIsTheSameFile(): void
    {
        foreach ([TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST, TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE] as $name) {
            $table = CustomTable::getEloquent($name);
            if (!$table instanceof CustomTable) {
                $this->fail('The test table ' . $name . ' is missing.');
            }
            $files = [];
            foreach ([false, true] as $fast) {
                config(['exment.export_xlsx_fast_autosize' => $fast]);
                System::clearRequestSession();
                $classname = getModelName($table);
                $grid = new Grid(new $classname());
                /** @var \ExmentAdminCore\Admin\Grid\Model $model */
                $model = $grid->model();
                $model->usePaginate(false);
                $action = new CustomTableAction(['custom_table' => $table, 'grid' => $grid, 'add_setting' => true, 'add_relation' => true]);
                $format = new PhpSpreadSheet\Xlsx();
                $format->filebasename('xlsx_autosize_table_test')->background();
                $format->datalist($action->datalistLazy());
                $parts = [];
                foreach ($format->createFile() as $file) {
                    $parts[strval($file['name'])] = $this->parts($file['path']);
                    \File::delete($file['path']);
                }
                $files[] = $parts;
            }
            config(['exment.export_xlsx_fast_autosize' => true]);
            $this->assertNotEmpty($files[0], $name);
            $this->assertSame(array_map(fn ($parts) => $this->withoutWidths($parts), $files[0]), array_map(fn ($parts) => $this->withoutWidths($parts), $files[1]), $name);
        }
    }
}
