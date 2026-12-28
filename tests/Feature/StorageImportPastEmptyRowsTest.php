<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ExportImportLibrary;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * A row without a value between the rows of data (only commas, only spaces, formulas whose result is empty) ended the
 * reading of the sheet: the rows after it were not imported, and the screen said that the import was complete. It is
 * skipped now, as a row without any cell always was.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL): "Storage..." in the name has the CI run it
 * (tests/Support/run-storage-tests.sh).
 */
class StorageImportPastEmptyRowsTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    private const DIR = 'unittest_empty_rows';

    private CustomTable $main;

    private CustomTable $child;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        $key = ['index_enabled' => '1', 'unique' => '1'];
        $main = $this->makeTable('json', 'ierm', [['code', ColumnType::TEXT, $key], ['name', ColumnType::TEXT, []]]);
        $child = $this->makeTable('json', 'ierc', [['label', ColumnType::TEXT, []]]);
        CustomRelation::create(['parent_custom_table_id' => $main->id, 'child_custom_table_id' => $child->id, 'relation_type' => RelationType::ONE_TO_MANY]);
        $this->main = $this->fresh($main->table_name);
        $this->child = $this->fresh($child->table_name);
        \File::deleteDirectory($this->importPath());
    }

    protected function tearDown(): void
    {
        \File::deleteDirectory($this->importPath());
        parent::tearDown();
    }

    private function importPath(): string
    {
        return storage_path(path_join_os('app', 'import', self::DIR));
    }

    /** A path the readers take: they go by the extension. */
    private function tmp(string $format): string
    {
        return path_join_os(sys_get_temp_dir(), 'exm' . make_uuid() . ".$format");
    }

    /** @return array<string, array{0: string|null}> what the cells of the row have; null: an empty formula */
    public static function emptyRows(): array
    {
        return [
            'nothing' => [''],
            'spaces' => ['  '],
            'wide, non-breaking and zero-width spaces' => ["\u{3000}\u{00A0} \u{200B}"],
            'a formula whose result is empty' => [null],
        ];
    }

    /**
     * @param array<int, array<int, string|null>> $rows number of the row => cells; null: a formula whose result is empty
     */
    private function sheetXml(array $rows): string
    {
        $xml = '';
        foreach ($rows as $no => $cells) {
            $xml .= "<row r=\"$no\">";
            foreach ($cells as $i => $cell) {
                $at = chr(65 + $i) . $no;
                $xml .= is_null($cell) ? "<c r=\"$at\" t=\"str\"><f>\"\"</f><v></v></c>"
                    : ($cell === '' ? "<c r=\"$at\" s=\"0\"/>" : "<c r=\"$at\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . htmlspecialchars($cell) . '</t></is></c>');
            }
            $xml .= '</row>';
        }
        return '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $xml . '</sheetData></worksheet>';
    }

    /**
     * @param array<string, array<int, array<int, string|null>>> $sheets
     */
    private function xlsx(array $sheets): string
    {
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
        $head = '<?xml version="1.0" encoding="UTF-8"?>';
        $path = $this->tmp('xlsx');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $list = $links = $types = '';
        foreach (array_keys($sheets) as $i => $name) {
            $no = $i + 1;
            $list .= "<sheet name=\"$name\" sheetId=\"$no\" r:id=\"rId$no\"/>";
            $links .= "<Relationship Id=\"rId$no\" Type=\"$rel/worksheet\" Target=\"worksheets/sheet$no.xml\"/>";
            $types .= "<Override PartName=\"/xl/worksheets/sheet$no.xml\" ContentType=\"$type.worksheet+xml\"/>";
            $zip->addFromString("xl/worksheets/sheet$no.xml", $this->sheetXml($sheets[$name]));
        }
        $package = 'http://schemas.openxmlformats.org/package/2006';
        $zip->addFromString('[Content_Types].xml', "$head<Types xmlns=\"$package/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/><Override PartName=\"/xl/workbook.xml\" ContentType=\"$type.sheet.main+xml\"/><Override PartName=\"/xl/styles.xml\" ContentType=\"$type.styles+xml\"/>$types</Types>");
        $zip->addFromString('_rels/.rels', "$head<Relationships xmlns=\"$package/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>");
        $zip->addFromString('xl/workbook.xml', "$head<workbook xmlns=\"$main\" xmlns:r=\"$rel\"><sheets>$list</sheets></workbook>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', "$head<Relationships xmlns=\"$package/relationships\">$links<Relationship Id=\"rIdS\" Type=\"$rel/styles\" Target=\"styles.xml\"/></Relationships>");
        $zip->addFromString('xl/styles.xml', "$head<styleSheet xmlns=\"$main\"><fonts count=\"1\"><font/></fonts><fills count=\"1\"><fill/></fills><borders count=\"1\"><border/></borders><cellStyleXfs count=\"1\"><xf/></cellStyleXfs><cellXfs count=\"1\"><xf xfId=\"0\"/></cellXfs></styleSheet>");
        $zip->close();
        return $path;
    }

    /**
     * @param array<int, array<int, string|null>> $rows
     */
    private function csv(array $rows): string
    {
        $lines = [];
        foreach ($rows as $no => $cells) {
            // a row that is not given is an empty line
            while (count($lines) < $no - 1) {
                $lines[] = '';
            }
            $lines[] = implode(',', array_map(strval(...), $cells));
        }
        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    /**
     * @param array<string, array<int, array<int, string|null>>> $sheets
     */
    private function file(string $format, array $sheets): string
    {
        if ($format === 'xlsx') {
            return $this->xlsx($sheets);
        }
        $path = $this->tmp($format);
        if ($format === 'csv') {
            file_put_contents($path, $this->csv($sheets[$this->main->table_name]));
            return $path;
        }
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($sheets as $name => $rows) {
            $zip->addFromString("$name.csv", $this->csv($rows));
        }
        $zip->close();
        return $path;
    }

    /**
     * Rows without a value after the titles, between the rows, two together, and at the end.
     *
     * @return array<string, array<int, array<int, string|null>>>
     */
    private function sheets(?string $empty): array
    {
        $gap = fn (int $width) => array_fill(0, $width, $empty);
        $type = $this->main->table_name;
        return [
            $type => [
                1 => ['id', 'value.code', 'value.name'], 2 => ['ID', 'code', 'name'], 3 => $gap(3),
                4 => ['901', 'A', 'first'], 5 => $gap(3), 6 => ['902', 'B', 'second'], 7 => $gap(3), 8 => $gap(3), 9 => ['903', 'C', 'third'], 10 => $gap(3), 11 => $gap(3),
            ],
            $this->child->table_name => [
                1 => ['parent_id', 'parent_type', 'value.label'], 2 => ['parent', 'type', 'label'],
                3 => ['901', $type, 'of A'], 4 => $gap(3), 5 => ['903', $type, 'of C'], 6 => $gap(3),
            ],
        ];
    }

    /** @return array<int, string> */
    private function codes(): array
    {
        System::clearRequestSession();
        return $this->main->getValueModel()->query()->orderBy('id')->get()->map(fn ($row) => strval($row->getValue('code')))->values()->all();
    }

    /** @return array<string, int> */
    private function labels(): array
    {
        System::clearRequestSession();
        return $this->child->getValueModel()->query()->orderBy('id')->get()
            ->mapWithKeys(fn ($row) => [strval($row->getValue('label')) => intval($row->getAttribute('parent_id'))])->all();
    }

    private function clear(): void
    {
        foreach ([$this->main, $this->child] as $table) {
            \DB::table(getDBTableName($table))->delete();
        }
    }

    /** The import of the screen and of the command, with each of the libraries. */
    #[\PHPUnit\Framework\Attributes\DataProvider('emptyRows')]
    public function testTheRowsAfterAnEmptyRowAreImported(?string $empty): void
    {
        $sheets = $this->sheets($empty);
        $table = $this->main->table_name;
        foreach (['SP_OUT', 'PHP_SPREAD_SHEET'] as $library) {
            config(['exment.import_library' => $library]);
            // a csv file has no formula
            foreach (is_null($empty) ? ['xlsx'] : ['xlsx', 'zip', 'csv'] as $format) {
                $path = $this->file($format, $sheets);
                $this->clear();
                System::clearRequestSession();
                $answer = $this->post(admin_urls('data', $table, 'import'), ['select_primary_key' => 'value.code',
                    'custom_table_file' => UploadedFile::fake()->createWithContent("$table.$format", strval(file_get_contents($path)))]);
                $answer->assertOk();
                $this->assertSame(['A', 'B', 'C'], $this->codes(), "$library, $format");
                $this->assertEquals($format === 'csv' ? [] : ['of A' => 901, 'of C' => 903], $this->labels(), "$library, $format");

                if ($format !== 'zip') {
                    $this->clear();
                    \File::deleteDirectory($this->importPath());
                    \Exment::makeDirectory($this->importPath());
                    \File::copy($path, path_join_os($this->importPath(), "$table.$format"));
                    $this->assertSame(0, \Artisan::call('exment:import', ['dir' => self::DIR]), \Artisan::output());
                    $this->assertSame(['A', 'B', 'C'], $this->codes(), "$library, $format, command");
                    $this->assertEquals($format === 'csv' ? [] : ['of A' => 901, 'of C' => 903], $this->labels(), "$library, $format, command");
                }
                @unlink($path);
            }
        }
    }

    /** The key of a row of data is its number in the file less 1; the rows skipped count. A "0" is a value. */
    public function testTheNumberOfARow(): void
    {
        $table = $this->main->table_name;
        $rows = [1 => ['value.code', 'value.name'], 2 => ['code', 'name'], 3 => ['', ''], 4 => ['A', ''], 5 => ['', '0'], 6 => [' ', ' '],
            // 7 has no cell, or is an empty line
            8 => ['0', ''], 9 => ['', ''], 10 => ['', 'without a key']];
        foreach ([ExportImportLibrary::SP_OUT, ExportImportLibrary::PHP_SPREAD_SHEET] as $library) {
            foreach (['xlsx', 'csv'] as $format) {
                $path = $this->file($format, [$table => $rows]);
                $data = $this->read($library, $format, $path)[$table];
                $this->assertSame([0, 1, 3, 4, 7, 9], array_keys($data), "$library, $format");
                $this->assertSame(['value.code', 'A', null, '0', null], [$data[0][0], $data[3][0], $data[4][0], $data[7][0], $data[9][0]], "$library, $format");
                $this->assertSame(['0', 'without a key'], [$data[4][1], $data[9][1]], "$library, $format");
                @unlink($path);
            }
        }
        // nothing is above the titles: a file that begins with an empty row is read as before
        $path = $this->file('xlsx', [$table => [2 => ['value.code'], 3 => ['code'], 4 => ['A']]]);
        $this->assertSame([0 => ['value.code'], 1 => ['code'], 3 => ['A']], $this->read(ExportImportLibrary::SP_OUT, 'xlsx', $path)[$table]);
        @unlink($path);
    }

    /**
     * The checks before an import name a record by one number, after rows that were skipped too, and in the second part of a
     * file that is imported in parts.
     */
    public function testTheChecksCountTheSame(): void
    {
        $other = $this->makeTable('json', 'iero', [['label', ColumnType::TEXT, []]]);
        $table = $this->makeTable('json', 'iern', [
            ['number', ColumnType::INTEGER, []], ['ref', ColumnType::SELECT_TABLE, ['select_target_table_name' => $other->table_name]],
        ]);
        $rows = fn (string $number, string $ref) => [['value.number', 'value.ref'], ['number', 'ref'], [' ', ' '], ['1', ''], ['', ''], ['2', ''], [' ', ' '], [$number, $ref]];
        foreach (['a number that is none' => ['x', ''], 'no record of the other table' => ['3', '99999999']] as $case => [$number, $ref]) {
            foreach (['xlsx', 'csv'] as $format) {
                $cells = $rows($number, $ref);
                $path = $this->file($format, [$this->main->table_name => array_combine(range(1, count($cells)), $cells)]);
                $data = $this->read(ExportImportLibrary::SP_OUT, $format, $path)[$this->main->table_name];
                @unlink($path);
                foreach ([100, 2] as $take) {
                    System::clearRequestSession();
                    $lines = [];
                    $command = $this->createStub(Command::class);
                    $command->method('error')->willReturnCallback(function ($message) use (&$lines) {
                        $lines[] = $message;
                    });
                    $result = (new CustomTableAction(['custom_table' => $table]))->importChunk([$table->table_name => $data], ['take' => $take, 'command' => $command]);
                    $this->assertFalse($result['result'], "$case, $format, $take");
                    $this->assertStringContainsString("\n" . sprintf(strval(exmtrans('custom_value.import.import_error_format')), 3, ''), implode("\n", $lines), "$case, $format, $take");
                }
            }
        }
    }

    /**
     * @return array<string, array<int, array<int, mixed>>>
     */
    private function read(string $library, string $format, string $path): array
    {
        config(['exment.import_library' => null]);
        $reader = FormatBase::getFormatClass($format, $library, false);
        $reader->background()->filebasename($this->main->table_name);
        // @phpstan-ignore-next-line the four formats have getDataTable()
        return $reader->getDataTable($path, ['checkCount' => false]);
    }

    /** Rows without a value are not among the rows the limit counts. */
    public function testTheLimitCountsRowsWithAValue(): void
    {
        $table = $this->main->table_name;
        config(['exment.import_max_row_count' => 3]);
        foreach (['', ' '] as $empty) {
            $rows = $this->sheets($empty)[$table];
            foreach (range(12, 40) as $no) {
                $rows[$no] = [$empty, $empty, $empty];
            }
            foreach (['xlsx', 'csv'] as $format) {
                foreach ([3 => 200, 4 => 400] as $count => $status) {
                    if ($count === 4) {
                        $rows[41] = ['904', 'D', 'one too many'];
                    }
                    $this->clear();
                    System::clearRequestSession();
                    $path = $this->file($format, [$table => $rows]);
                    $answer = $this->post(admin_urls('data', $table, 'import'), ['select_primary_key' => 'value.code',
                        'custom_table_file' => UploadedFile::fake()->createWithContent("$table.$format", strval(file_get_contents($path)))]);
                    @unlink($path);
                    $this->assertSame($count === 3 ? ['A', 'B', 'C'] : [], $this->codes(), "$format, $count: " . $answer->getContent());
                    unset($rows[41]);
                }
            }
        }
    }

    /** The last row of a sheet of Excel is read in time; a file with a row after it is refused, not gone through. */
    public function testARowFarBelow(): void
    {
        $table = $this->main->table_name;
        $rows = [1 => ['value.code'], 2 => ['code'], 3 => ['A']];
        $path = $this->file('xlsx', [$table => $rows + [1048576 => ['Z']]]);
        $data = $this->read(ExportImportLibrary::SP_OUT, 'xlsx', $path)[$table];
        $this->assertSame([0, 1, 2, 1048575], array_keys($data));
        @unlink($path);

        $path = $this->file('xlsx', [$table => $rows + [PHP_INT_MAX => ['Z']]]);
        try {
            $this->read(ExportImportLibrary::SP_OUT, 'xlsx', $path);
            $this->fail('the file is refused');
        } catch (InvalidZipEntryException $ex) {
            $this->assertSame(exmtrans('error.failure_import_file'), $ex->getMessage());
        } finally {
            @unlink($path);
        }
    }

    /**
     * The row after the names of the columns is the row of the titles. When it is empty and rows follow, nothing is
     * imported and the message says so: the first record, or the titles further down, would be taken for something else.
     */
    public function testTheRowOfTheTitlesIsEmpty(): void
    {
        $table = $this->main->table_name;
        $child = $this->child->table_name;
        $names = ['value.code', 'value.name'];
        $titles = ['code', 'name'];
        $records = [3 => ['A', 'first'], 4 => ['B', 'second']];
        $labels = [1 => ['value.label'], 2 => ['label'], 3 => ['a label']];
        $empty = fn (string $name) => "$name: " . exmtrans('error.import_titles_empty');
        $files = [
            'empty cells' => [[1 => $names, 2 => ['', '']] + $records, $labels, $empty($table)],
            'spaces' => [[1 => $names, 2 => [' ', "\u{3000}"]] + $records, $labels, $empty($table)],
            'no cell, an empty line' => [[1 => $names] + $records, $labels, $empty($table)],
            'the titles come later' => [[1 => $names, 2 => ['', ''], 3 => $titles, 4 => ['A', 'first']], $labels, $empty($table)],
            'the other sheet' => [[1 => $names, 2 => $titles] + $records, [1 => ['value.label'], 2 => [' '], 3 => ['a label']], $empty($child)],
            'both sheets' => [[1 => $names, 2 => ['', '']] + $records, [1 => ['value.label'], 2 => [' '], 3 => ['a label']], $empty($table) . "\r\n" . $empty($child)],
            'fewer titles' => [[1 => $names, 2 => ['code']] + $records, $labels, null],
            // the names are in the first row that has a value
            'the first row is empty' => [[1 => [' ', ' '], 2 => $names, 3 => $titles, 4 => ['A', 'first'], 5 => ['B', 'second']], $labels, null],
        ];
        foreach (['SP_OUT', 'PHP_SPREAD_SHEET'] as $library) {
            config(['exment.import_library' => $library]);
            foreach ($files as $case => [$rows, $others, $error]) {
                foreach (['xlsx', 'zip', 'csv'] as $format) {
                    if ($format === 'csv' && str_contains($case, 'sheet')) {
                        continue; // one table only
                    }
                    $path = $this->file($format, [$table => $rows, $child => $others]);
                    $this->clear();
                    System::clearRequestSession();
                    $answer = $this->post(admin_urls('data', $table, 'import'), ['select_primary_key' => 'value.code',
                        'custom_table_file' => UploadedFile::fake()->createWithContent("$table.$format", strval(file_get_contents($path)))]);
                    // the files of a zip are read in the order of their names
                    $this->assertEqualsCanonicalizing(explode("\r\n", strval($error)), explode("\r\n", strval($answer->json('errors.import_error_message.message'))), "$library, $case, $format");
                    $this->assertSame(is_null($error), $answer->json('result'), "$library, $case, $format");
                    $this->assertSame(is_null($error) ? ['A', 'B'] : [], $this->codes(), "$library, $case, $format");
                    $this->assertCount(is_null($error) && $format !== 'csv' ? 1 : 0, $this->labels(), "$library, $case, $format");

                    if ($format !== 'zip') {
                        $this->clear();
                        \File::deleteDirectory($this->importPath());
                        \Exment::makeDirectory($this->importPath());
                        \File::copy($path, path_join_os($this->importPath(), "$table.$format"));
                        $this->assertSame(is_null($error) ? 0 : 1, \Artisan::call('exment:import', ['dir' => self::DIR]), "$library, $case, $format, command");
                        $this->assertSame(is_null($error) ? ['A', 'B'] : [], $this->codes(), "$library, $case, $format, command");
                        if (!is_null($error)) {
                            $this->assertStringContainsString(strval(exmtrans('error.import_titles_empty')), \Artisan::output(), "$library, $case, $format, command");
                        }
                    }
                    @unlink($path);
                }
            }
        }
    }

    /** The names of the columns and no record: nothing to import, as before, with or without empty rows. */
    public function testAFileWithoutRecords(): void
    {
        $table = $this->main->table_name;
        $names = ['value.code', 'value.name'];
        foreach ([[1 => $names], [1 => $names, 2 => ['', ''], 3 => ['', '']], [1 => $names, 2 => ['code', 'name'], 3 => [' ', ' ']]] as $case => $rows) {
            foreach (['SP_OUT', 'PHP_SPREAD_SHEET'] as $library) {
                config(['exment.import_library' => $library]);
                foreach (['xlsx', 'csv'] as $format) {
                    $path = $this->file($format, [$table => $rows]);
                    $answer = $this->post(admin_urls('data', $table, 'import'), ['select_primary_key' => 'value.code',
                        'custom_table_file' => UploadedFile::fake()->createWithContent("$table.$format", strval(file_get_contents($path)))]);
                    @unlink($path);
                    $answer->assertOk()->assertJson(['result' => true]);
                    $this->assertSame([], $this->codes(), "$library, $case, $format");
                }
            }
        }
    }

    /** The function for plugins and the templates end at the first empty row, as before. */
    public function testASheetReadByAPluginEndsAtTheFirstEmptyRow(): void
    {
        $path = $this->file('xlsx', $this->sheets(' '));
        $book = IOFactory::createReader('Xlsx')->load($path);
        $sheet = $book->getSheetByName($this->child->table_name);
        $this->assertNotNull($sheet);
        $data = \Exment::getDataFromSheet($sheet);
        $this->assertSame([0, 1, 2], array_keys($data));
        $book->disconnectWorksheets();
        @unlink($path);
    }
}
