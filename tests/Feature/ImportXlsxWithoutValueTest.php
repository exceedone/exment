<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;

/**
 * The cells of an xlsx that have no value to import, on the page and with exment:import: an error (#N/A of a VLOOKUP) and
 * a formula without a result are empty, as in 7.3 (8.0 took the text of the formula, and 0 or 1899-12-30); a number that is
 * no date in a cell with the format of a date is refused with its row, its column and the number.
 *
 * The sheets are written as Excel writes them (PhpSpreadsheet computes the formulas when it saves).
 */
class ImportXlsxWithoutValueTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;

    protected const DIR = 'xlsx_without_value';

    protected const COLUMNS = ['id', 'value.text', 'value.odd_even', 'value.integer', 'value.decimal', 'value.date', 'value.user'];

    protected const TITLES = ['ID', 'text', 'odd_even', 'integer', 'decimal', 'date', 'user'];

    /** the values of a row of data after its name (B, a required column); 46380 is 2026-12-24 */
    protected const GOOD = ['C' => 't="str"><v>abc</v>', 'D' => '><v>5</v>', 'E' => '><v>1.25</v>', 'F' => 's="1"><v>46380</v>', 'G' => '><v>1</v>'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Notification::fake();
    }

    protected function tearDown(): void
    {
        \File::deleteDirectory(storage_path(path_join_os('app', 'import', static::DIR)));
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function ways(): array
    {
        return ['page' => [false], 'command' => [true]];
    }

    /**
     * @return array<string, array{0: bool, 1: string}>
     */
    public static function cellsWithoutValue(): array
    {
        $cells = [
            'an error of a formula' => 't="e"><f>VLOOKUP(A3,Sheet2!A:B,2,FALSE)</f><v>#N/A</v>',
            'an error of a formula filled down' => 't="e"><f t="shared" si="0"/><v>#DIV/0!</v>',
            'an error pasted as a value' => 't="e"><v>#N/A</v>',
            'a formula without a result' => '><f>D3*2</f>',
            'a formula with an empty result' => '><f>D3*2</f><v></v>',
            'a formula whose result is an empty text' => 't="str"><f>IFERROR(1/0,"")</f><v/>',
        ];
        $cases = [];
        foreach (static::ways() as $way => [$command]) {
            foreach ($cells as $name => $cell) {
                $cases["$name, $way"] = [$command, $cell];
            }
        }
        return $cases;
    }

    /**
     * Only that cell is empty; a row with nothing else is no record, and the rows after it are read.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cellsWithoutValue')]
    public function testACellWithoutAValueIsEmpty(bool $command, string $cell): void
    {
        // the format of a date for the column of the date, as Excel keeps it
        $cells = array_map(fn (string $good) => str_starts_with($good, 's="1"') ? 's="1" ' . $cell : $cell, static::GOOD);
        $rows = [['B' => $this->text('before')] + static::GOOD, ['B' => $this->text('without')] + $cells, ['B' => $cell] + $cells, ['B' => $this->text('after')] + static::GOOD, ['B' => $cell] + $cells, ['B' => $cell] + $cells];

        [$ok, $message, $records] = $this->import($command, $rows);

        $this->assertTrue($ok, $message);
        $this->assertSame([
            ['before', 'abc', '5', '1.25', '2026-12-24', '1'],
            ['without', '', '', '', '', ''],
            ['after', 'abc', '5', '1.25', '2026-12-24', '1'],
        ], $records);
    }

    /**
     * The result of a formula is the value, as before.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function testTheResultOfAFormulaIsImported(bool $command): void
    {
        [$ok, $message, $records] = $this->import($command, [[
            'B' => $this->text('formula'),
            'C' => 't="str"><f>"x"&amp;"y"</f><v>xy</v>',
            'D' => '><f>0*2</f><v>0</v>',
            'E' => '><f>5/4</f><v>1.25</v>',
            'F' => 's="1"><f>F3+1</f><v>46381</v>',
            'G' => '><f>1*1</f><v>1</v>',
        ]]);

        $this->assertTrue($ok, $message);
        $this->assertSame([['formula', 'xy', '0', '1.25', '2026-12-25', '1']], $records);
    }

    /**
     * 20261224 with the format of a date (Excel shows "####"), in a column of any type: every one of them is named with its
     * row, its column and the number, and nothing is imported.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function testANumberThatIsNoDateIsRefusedWithItsRowAndColumn(bool $command): void
    {
        $number = 's="1"><v>20261224</v>';
        [$ok, $message, $records] = $this->import($command, [
            ['B' => $this->text('first')] + static::GOOD,
            ['B' => $this->text('second'), 'F' => $number] + static::GOOD,
            ['B' => $this->text('third'), 'C' => $number, 'D' => 's="1"><f>D3*2</f><v>30000000</v>'] + static::GOOD,
            ['C' => $number],
        ]);

        $this->assertFalse($ok);
        $this->assertSame([], $records);
        foreach ([[2, 'date', '20261224'], [3, 'odd_even', '20261224'], [3, 'integer', '30000000'], [4, 'odd_even', '20261224']] as [$row, $column, $value]) {
            $this->assertStringContainsString(sprintf(exmtrans('custom_value.import.import_error_format'), $row, exmtrans('custom_value.import.message.not_date', [
                'column_name' => "$column($column)",
                'value' => $value,
            ])), $message);
        }
        $this->assertStringNotContainsString(exmtrans('error.failure_import_file'), $message);
    }

    /**
     * A sheet that is not imported may have such numbers, and a column without a name.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function testANumberThatIsNotImportedIsNotRefused(bool $command): void
    {
        $number = 's="1"><v>20261224</v>';
        [$ok, $message, $records] = $this->import($command, [['B' => $this->text('one'), 'H' => $number] + static::GOOD], [
            ['B' => $number], ['B' => $number], ['B' => $number],
        ]);

        $this->assertTrue($ok, $message);
        $this->assertSame([['one', 'abc', '5', '1.25', '2026-12-24', '1']], $records);
    }

    /**
     * A required column that is empty because of an error is refused as an empty one always is, with its row and column.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function testARequiredColumnWithAnErrorIsRefused(bool $command): void
    {
        foreach (['t="e"><f>1/0</f><v>#DIV/0!</v>', '><f>D3*2</f>'] as $cell) {
            [$ok, $message, $records] = $this->import($command, [
                ['B' => $this->text('first')] + static::GOOD,
                ['B' => $cell] + static::GOOD,
            ]);

            $this->assertFalse($ok);
            $this->assertSame([], $records);
            $this->assertStringContainsString(sprintf(exmtrans('custom_value.import.import_error_format'), 2, trans('validation.required', ['attribute' => 'text(text)'])), $message);
        }
    }

    /**
     * A text that is no number is still refused with its row and column.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function testATextInAColumnOfNumbersIsRefused(bool $command): void
    {
        [$ok, $message, $records] = $this->import($command, [['B' => $this->text('one'), 'D' => $this->text('#N/A')] + static::GOOD]);

        $this->assertFalse($ok);
        $this->assertSame([], $records);
        $this->assertStringContainsString(sprintf(exmtrans('custom_value.import.import_error_format'), 1, 'integer(integer)'), $message);
    }

    protected function text(string $text): string
    {
        return 't="inlineStr"><is><t>' . $text . '</t></is>';
    }

    /**
     * @param array<int, array<string, string>> $rows column => the rest of the cell, after its address
     * @param array<int, array<string, string>>|null $other the rows of a second sheet
     * @return array{0: bool, 1: string, 2: array<int, array<int, string>>} imported, the message, the new records
     */
    protected function import(bool $command, array $rows, ?array $other = null): array
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $maxid = $table->getValueModel()->query()->withTrashed()->max('id');
        $content = $this->xlsx($rows, $other);
        System::clearRequestSession();

        if ($command) {
            $dir = storage_path(path_join_os('app', 'import', static::DIR));
            \Exment::makeDirectory($dir);
            \File::put(path_join_os($dir, static::TABLE . '.xlsx'), $content);
            $ok = \Artisan::call('exment:import', ['dir' => static::DIR]) === 0;
            $message = \Artisan::output();
        } else {
            $response = $this->post(admin_urls('data', static::TABLE, 'import'), [
                'custom_table_file' => UploadedFile::fake()->createWithContent(static::TABLE . '.xlsx', $content),
                'select_primary_key' => 'id',
            ]);
            $ok = $response->json('result') === true;
            $message = strval($response->json('errors.import_error_message.message'));
        }

        System::clearRequestSession();
        $records = $table->getValueModel()->query()->where('id', '>', $maxid)->orderBy('id')->get()->map(function (CustomValue $record) {
            return array_map(function (string $column) use ($record) {
                $value = array_get($record->value, $column);
                return $column === 'decimal' && !is_nullorempty($value) ? strval(floatval($value)) : strval($value);
            }, ['text', 'odd_even', 'integer', 'decimal', 'date', 'user']);
        })->all();
        return [$ok, $message, $records];
    }

    /**
     * @param array<int, array<string, string>> $rows
     * @param array<int, array<string, string>>|null $other
     */
    protected function xlsx(array $rows, ?array $other): string
    {
        $headers = array_map(fn (array $names) => array_combine(range('A', 'G'), array_map(fn (string $name) => $this->text($name), $names)), [static::COLUMNS, static::TITLES]);
        $sheets = array_filter([static::TABLE => array_merge($headers, $rows), 'memo' => $other]);

        $main = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
        $relations = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
        $types = $names = $targets = '';
        $path = strval(tempnam(sys_get_temp_dir(), 'exm_xlsx'));
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach (array_keys($sheets) as $index => $name) {
            $no = $index + 1;
            $types .= '<Override PartName="/xl/worksheets/sheet' . $no . '.xml" ContentType="' . $type . '.worksheet+xml"/>';
            $names .= '<sheet name="' . $name . '" sheetId="' . $no . '" r:id="rId' . $no . '"/>';
            $targets .= '<Relationship Id="rId' . $no . '" Type="' . $relations . '/worksheet" Target="worksheets/sheet' . $no . '.xml"/>';
            $xml = '';
            foreach ($sheets[$name] as $r => $row) {
                ksort($row);
                $xml .= '<row r="' . ($r + 1) . '">';
                foreach ($row as $column => $cell) {
                    $xml .= '<c r="' . $column . ($r + 1) . '" ' . $cell . '</c>';
                }
                $xml .= '</row>';
            }
            $zip->addFromString("xl/worksheets/sheet$no.xml", "<worksheet $main><dimension ref=\"A1:H20\"/><sheetData>$xml</sheetData></worksheet>");
        }
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="' . $type . '.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="' . $type . '.styles+xml"/>' . $types . '</Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $relations . '/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $targets
            . '<Relationship Id="rId9" Type="' . $relations . '/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<workbook ' . $main . ' xmlns:r="' . $relations . '"><sheets>' . $names . '</sheets></workbook>');
        $zip->addFromString('xl/styles.xml', '<styleSheet ' . $main . '><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="14" applyNumberFormat="1"/></cellXfs></styleSheet>');
        $zip->close();
        $content = strval(file_get_contents($path));
        @unlink($path);
        return $content;
    }
}
