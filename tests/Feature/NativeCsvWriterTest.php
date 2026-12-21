<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet\NativeCsvWriter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;

/**
 * The CSV export written without a sheet of PhpSpreadsheet (NativeCsvWriter,
 * "exment.export_csv_native") is the same file, byte for byte, as the one PhpSpreadsheet writes.
 */
class NativeCsvWriterTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $this->resetConfig();
    }

    protected function tearDown(): void
    {
        $this->resetConfig();
        System::clearCache();
        parent::tearDown();
    }

    protected function resetConfig(): void
    {
        config([
            'exment.export_append_csv_bom' => false,
            'exment.export_library' => null,
            'exment.export_batch_size' => 1000,
            'exment.export_csv_native' => true,
        ]);
    }

    /**
     * Values of every kind the export may give the writer.
     *
     * @return array<int, mixed>
     */
    protected function values(): array
    {
        return [
            // texts, and what the CSV quotes
            'plain', 'a,b', 'say "hi"', '"', '""', "line1\nline2", "cr\r\nlf", "cr\ronly", "tab\there",
            ' lead', 'trail ', ' both ', ' 1', '1 ', '日本語のテキスト', '絵文字😀👍🏽', '',
            // texts the binder or fillSheet looks at
            '=1+1', '=SUM(A1:A2)', '=', '=(', '50%', '%', '#N/A', '#DIV/0!', '#NAME?', '#NOT', 'TRUE', 'FALSE',
            // texts like numbers
            '00123', '0012.5', '0', '0.0', '-0', '+1', '+1.5', '.5', '5.', '1.50', '3.0', '-12.25', '42',
            '1e5', '12e3', '1E5', '1e-7', '44012300863247719e83', '4734561028447802e240', '281971672860030875e2',
            '12345678901234567.125', '1.12345678901234567', '123.4567890123456789', '123456789012345678',
            '999999999999999', '1000000000000000', '0x1A', '1_000',
            // integers
            1, 0, -1, -7, 123456789, 999999999999999, 1000000000000000, -1000000000000000, PHP_INT_MAX, PHP_INT_MIN,
            // floats
            1.5, -1.5, 0.1 + 0.2, 1.1 + 2.2, 1e-7, 1.0E-20, 1e15, 1e20, 1.0E+25, 123456789.123456789,
            1 / 3, 2 / 3, 100.0, -0.0, 0.0, 12345678901234.567, 9007199254740993.0, 0.30000000000000004, INF, -INF,
            // booleans, null
            true, false, null,
            // objects
            new \DateTime('2026-12-17 09:30:15'), \Carbon\Carbon::create(2026, 1, 2, 3, 4, 5), new \Illuminate\Support\HtmlString('<b>x</b>'),
            // texts that are not valid UTF-8, a non-character, too long, a line break after the limit
            "\xFF\xFE broken", "ok\xEF\xBF\xBE", str_repeat('あ', 33000), str_repeat('a', 32766) . "\r\nb",
        ];
    }

    /**
     * Rows as a provider gives them: two header rows, then one value a row next to a text and a
     * number; the last column is empty in every row of data (as "deleted_at").
     *
     * @return array<int, array<int|string, mixed>>
     */
    protected function rows(): array
    {
        $rows = [['id', 'value', 'note', 'number', 'deleted_at'], ['ID', '値', 'メモ', '数', '削除日時']];
        foreach ($this->values() as $index => $value) {
            $rows[] = [$index + 1, $value, 'note ' . $index, $index * 1.25, null];
        }
        return $rows;
    }

    /**
     * Rows of odd shapes: shorter and longer than the header, empty in the middle and at the end.
     *
     * @return array<int, array<int|string, mixed>>
     */
    protected function oddRows(): array
    {
        return [
            ['a', 'b', 'c', 'd'],
            [1],
            [2, 'x', 'y', 'z', 'longer', 'still'],
            [null, '', 0, '0', false],
            [],
            [null, null, null, 'only the last'],
            ['k' => 'keys', 'v' => 'are not used'],
            [3, 0.0, -0.0, '0.0'],
            [null, null],
            [0, false],
        ];
    }

    /**
     * Rows of many values in a random order, as a large export.
     *
     * @return array<int, array<int|string, mixed>>
     */
    protected function generatedRows(int $count): array
    {
        mt_srand(3228);
        $values = $this->values();
        $rows = [['id', 'suuid', 'text', 'int', 'float', 'value', 'created_at']];
        for ($i = 1; $i <= $count; ++$i) {
            $suuid = '';
            for ($j = 0; $j < 20; ++$j) {
                $suuid .= dechex(mt_rand(0, 15));
            }
            $rows[] = [
                $i,
                mt_rand(0, 9) === 0 ? sprintf('%d%se%d', mt_rand(1, 99999999), str_repeat('0', mt_rand(0, 9)), mt_rand(0, 300)) : $suuid,
                'テキスト ' . $i . (mt_rand(0, 4) === 0 ? ', "quoted"' . "\n" . 'next' : ''),
                mt_rand(-1000000, 1000000),
                mt_rand(-100000000, 100000000) / (10 ** mt_rand(0, 12)),
                $values[mt_rand(0, count($values) - 1)],
                sprintf('2026-%02d-%02d %02d:%02d:%02d', mt_rand(1, 12), mt_rand(1, 28), mt_rand(0, 23), mt_rand(0, 59), mt_rand(0, 59)),
            ];
        }
        return $rows;
    }

    /**
     * @param array<int, array<int|string, mixed>> $rows
     * @return \Generator<int, array<int|string, mixed>, mixed, void>
     */
    protected function oneAtATime(array $rows): \Generator
    {
        foreach ($rows as $row) {
            yield $row;
        }
    }

    /**
     * The bytes the CSV export writes for the rows given one at a time (a batch after the other).
     *
     * @param array<int, array<int|string, mixed>> $rows
     * @param array<int, int> $textColumns the text columns of the rows (a provider's textColumnIndexes())
     */
    protected function write(bool $native, array $rows, array $textColumns = []): string
    {
        config(['exment.export_csv_native' => $native]);
        $format = new PhpSpreadSheet\Csv();
        $format->filebasename('native_csv_test')->background();
        $format->datalist([['name' => 'sheet1', 'outputs' => $this->oneAtATime($rows), 'textColumns' => $textColumns]]);
        $files = $format->createFile();
        $path = $files[0]['path'];
        try {
            return strval(file_get_contents($path));
        } finally {
            if (\File::exists($path)) {
                \File::delete($path);
            }
            config(['exment.export_csv_native' => true]);
        }
    }

    /**
     * The same bytes with and without NativeCsvWriter, the BOM off and on, in batches of 1000,
     * 3 and 1 rows.
     *
     * @param array<int, array<int|string, mixed>> $rows
     * @param array<int, int> $textColumns
     */
    protected function assertSameBytes(array $rows, string $name, array $textColumns = []): void
    {
        foreach ([false, true] as $bom) {
            config(['exment.export_append_csv_bom' => $bom]);
            foreach ([1000, 3, 1] as $size) {
                config(['exment.export_batch_size' => $size]);
                $message = $name . ', BOM ' . ($bom ? 'on' : 'off') . ', batches of ' . $size;
                $library = $this->write(false, $rows, $textColumns);
                $native = $this->write(true, $rows, $textColumns);
                $this->assertSame($bom, str_starts_with($library, "\xEF\xBB\xBF"), $message);
                $this->assertSame(bin2hex($library), bin2hex($native), $message);
            }
        }
    }

    public function testEveryKindOfValueIsWrittenAsPhpSpreadsheetWritesIt(): void
    {
        $this->assertSameBytes($this->rows(), 'values');
    }

    public function testRowsOfOddShapesAreWrittenAsPhpSpreadsheetWritesThem(): void
    {
        $this->assertSameBytes($this->oddRows(), 'odd rows');
    }

    /**
     * The text columns of a sheet (#3306, putRows): a text or an integer there is a text cell as it is ("-0", "0012",
     * "1.12345678901234567": no binder, no rounding), an empty text or the integer 0 the text cell "" or "0". The
     * same bytes with and without NativeCsvWriter, the value in a text column and next to it.
     */
    public function testTheTextColumnsAreWrittenAsPhpSpreadsheetWritesThem(): void
    {
        $this->assertSameBytes($this->rows(), 'values in a text column', [1, 2]);
        $this->assertSameBytes($this->rows(), 'values in the text column of the number', [3]);
        $this->assertSameBytes($this->oddRows(), 'odd rows, text columns', [0, 1, 2, 3, 4]);
        $this->assertSameBytes($this->oddRows(), 'odd rows, the last column a text column', [5]);
        $rows = [
            ['id', 'text', 'number', 'text2'],
            [1, '', 0, 0],
            [2, 0, '', ''],
            [3, '0', 0.0, false],
            [4, null, null, 0],
            [5, '-0', '-0', '+5'],
            [6, 0, null, null],
        ];
        $this->assertSameBytes($rows, 'empty texts and zeros in text columns', [1, 3]);
        $this->assertSameBytes($rows, 'empty texts and zeros, every column a text column', [0, 1, 2, 3]);
        $this->assertSameBytes($this->generatedRows(500), 'generated rows, text columns', [1, 2, 5]);
    }

    /**
     * The writer writes the values itself: none of them goes back to PhpSpreadsheet.
     */
    public function testTheWriterWritesTheValuesItself(): void
    {
        $rows = $this->rows();
        $first = NativeCsvWriter::batch($rows, null);
        if (is_null($first)) {
            $this->fail('The first batch was left to PhpSpreadsheet.');
        }
        $this->assertSame(5, $first[1]);
        $next = NativeCsvWriter::batch(array_slice($rows, 2), 5);
        if (is_null($next)) {
            $this->fail('A later batch was left to PhpSpreadsheet.');
        }
        $this->assertSame(5, $next[1]);
        $this->assertNotNull(NativeCsvWriter::batch($this->oddRows(), null));

        // a text like a number with an exponent stays a text (#3228)
        $csv = $first[0];
        foreach (['1e5', '12e3', '1E5', '44012300863247719e83', '4734561028447802e240', '00123', '=1+1'] as $text) {
            $this->assertStringContainsString(',"' . $text . '",', $csv, $text);
        }
    }

    /**
     * What the writer does not write itself is written by PhpSpreadsheet, the same file.
     */
    public function testWhatTheWriterDoesNotKnowIsLeftToPhpSpreadsheet(): void
    {
        $rich = new \PhpOffice\PhpSpreadsheet\RichText\RichText();
        $rich->createText('rich text');
        $rows = [['id', 'value'], [1, 'a'], [2, $rich], [3, 'b']];
        $this->assertNull(NativeCsvWriter::batch($rows, null));
        $this->assertNull(NativeCsvWriter::batch([[null, ''], [0]], null), 'a first batch without a value');
        $this->assertSame(['', 2], NativeCsvWriter::batch([[null, ''], [0]], 2), 'a later batch without a value');
        $this->assertSameBytes($rows, 'a rich text');
    }

    public function testTheSettingOffWritesWithPhpSpreadsheet(): void
    {
        config(['exment.export_csv_native' => false]);
        $this->assertFalse(NativeCsvWriter::enabled());
        config(['exment.export_csv_native' => true]);
        $this->assertTrue(NativeCsvWriter::enabled());
    }

    /**
     * A large generated export: the same md5 with and without NativeCsvWriter.
     */
    public function testAGeneratedExportHasTheSameMd5(): void
    {
        $rows = $this->generatedRows(5000);
        foreach ([false, true] as $bom) {
            config(['exment.export_append_csv_bom' => $bom]);
            foreach ([1000, 7] as $size) {
                config(['exment.export_batch_size' => $size]);
                $library = $this->write(false, $rows);
                $native = $this->write(true, $rows);
                $this->assertGreaterThan(5000, substr_count($library, "\n"));
                $this->assertSame(md5($library), md5($native), 'BOM ' . ($bom ? 'on' : 'off') . ', batches of ' . $size);
            }
        }
    }

    /**
     * The files of the export of all the rows of a table, as the command exment:export makes it.
     *
     * @param array<string, mixed> $options
     * @return array<string, string> the md5 of each file by its name
     */
    protected function tableFiles(CustomTable $table, bool $native, int $batchSize, array $options = []): array
    {
        config(['exment.export_batch_size' => $batchSize, 'exment.export_csv_native' => $native]);
        System::clearRequestSession();

        $classname = getModelName($table);
        $grid = new Grid(new $classname());
        /** @var \ExmentAdminCore\Admin\Grid\Model $model */
        $model = $grid->model();
        $model->usePaginate(false);

        $action = new CustomTableAction(array_merge([
            'custom_table' => $table,
            'grid' => $grid,
            'add_setting' => false,
            'add_relation' => false,
        ], $options));

        $format = new PhpSpreadSheet\Csv();
        $format->filebasename('native_csv_table_test')->background();
        $format->datalist($action->datalistLazy());
        $result = [];
        foreach ($format->createFile() as $file) {
            $result[strval($file['name'])] = md5(strval(file_get_contents($file['path'])));
        }
        config(['exment.export_csv_native' => true]);
        return $result;
    }

    /**
     * The export of the rows of a table: the same md5 with and without NativeCsvWriter.
     */
    public function testTheExportOfATableHasTheSameMd5(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        if (!$table instanceof CustomTable) {
            $this->fail('The test table is missing.');
        }
        $texts = [
            '日本語のテキスト', 'a,b', 'say "hi"', "line1\nline2", "line1\r\nline2", '=1+1', '50%', '0012', '1.50',
            '12345678901234567.125', '1e5', '44012300863247719e83', '-0', ' 12 ', 'TRUE', '0', '100', '-7', '3.0',
        ];
        foreach ($texts as $text) {
            $row = $table->getValueModel();
            $row->setValue('text', $text);
            $row->save();
        }
        System::clearRequestSession();

        foreach ([1000, 7] as $size) {
            $library = $this->tableFiles($table, false, $size);
            $native = $this->tableFiles($table, true, $size);
            $this->assertCount(1, $library);
            $this->assertSame($library, $native, 'batches of ' . $size);
        }

        // the table of every column type (texts, numbers, dates, select, select_table, user, organization,
        // the multiple ones, files, empty values), with its settings; physical only in the jobs that make every
        // table so (EXMENT_TEST_FORCE_PHYSICAL_ONLY)
        $all = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        if (!$all instanceof CustomTable) {
            $this->fail('The test table of all the columns is missing.');
        }
        foreach ([1000, 7] as $size) {
            $options = ['add_setting' => true, 'add_relation' => true];
            $library = $this->tableFiles($all, false, $size, $options);
            $native = $this->tableFiles($all, true, $size, $options);
            $this->assertGreaterThan(1, count($library));
            $this->assertSame($library, $native, 'all the columns, batches of ' . $size);
        }

        // a table with its child tables and its settings (a zip of CSVs)
        foreach ([TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE_MANY_TO_MANY] as $name) {
            $parent = CustomTable::getEloquent($name);
            if (!$parent instanceof CustomTable) {
                $this->fail('The test table ' . $name . ' is missing.');
            }
            $options = ['add_setting' => true, 'add_relation' => true];
            $library = $this->tableFiles($parent, false, 3, $options);
            $native = $this->tableFiles($parent, true, 3, $options);
            $this->assertGreaterThan(1, count($library), $name);
            $this->assertSame($library, $native, $name);
        }
    }
}
