<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * The data import keeps a text that looks like a number ("12E3", "1e5", "0012", a suuid "74257027182785906e52") as
 * it is in a text column, from a CSV and from an XLSX; the number and date columns still get their values.
 *
 * The reader of PhpSpreadsheet (the CSV import before) takes such a text for a number: "12E3" was saved as 12000 and
 * "74257027182785906e52" as "7.4257027182786E+68". testTheReaderOfPhpSpreadsheetChangesTheText() shows it.
 */
class ImportTextLikeNumberTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;

    /** @var array<int, string> */
    protected const TEXTS = ['12E3', '1e5', '0012', '74257027182785906e52', '1.50'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Notification::fake();
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * @return array<int, array<int, string>> the rows of the file: two header rows, one row per text
     */
    protected function rows(string $key): array
    {
        $rows = [
            ['id', 'value.text', 'value.index_text', 'value.integer', 'value.decimal', 'value.date'],
            ['ID', 'text', 'index_text', 'integer', 'decimal', 'date'],
        ];
        foreach (static::TEXTS as $text) {
            $rows[] = ['', $text, $key, '12', '1.50', '2024-01-02'];
        }
        return $rows;
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    protected function csvFile(array $rows): UploadedFile
    {
        $content = '';
        foreach ($rows as $row) {
            $content .= implode(',', array_map(function ($value) {
                return '"' . str_replace('"', '""', $value) . '"';
            }, $row)) . "\n";
        }
        return UploadedFile::fake()->createWithContent(static::TABLE . '.csv', $content);
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    protected function xlsxFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(static::TABLE);
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                $address = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1) . ($r + 1);
                // the text column as a text cell, as a user who types a text in a text column keeps it
                if ($c === 1 || $r < 2) {
                    $sheet->setCellValueExplicit($address, $value, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue($address, $value);
                }
            }
        }
        $path = path_join_os(sys_get_temp_dir(), 'exm_' . short_uuid() . '.xlsx');
        (new XlsxWriter($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
        $content = (string)file_get_contents($path);
        @unlink($path);
        return UploadedFile::fake()->createWithContent(static::TABLE . '.xlsx', $content);
    }

    protected function import(UploadedFile $file): void
    {
        System::clearRequestSession();
        $this->post(admin_urls('data', static::TABLE, 'import'), [
            'custom_table_file' => $file,
            'select_primary_key' => 'id',
        ])->assertOk()->assertJson(['result' => true]);
    }

    /**
     * @return array<int, array<string, mixed>> the stored values of the rows imported with the key
     */
    protected function imported(string $key): array
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $rows = \DB::table(getDBTableName($table))->where(ValueKey::of($table, 'index_text'), $key)->orderBy('id')->get()->all();
        // a table without the JSON copy of the single-valued columns (physical only): its typed columns and
        // value_original (publicOfStored)
        $shadowless = ShadowlessQuery::appliesTo($table);
        return array_map(function ($row) use ($table, $shadowless) {
            $decoded = $shadowless ? PublicValueResolver::publicOfStored($table, (array) $row) : json_decode(strval($row->value), true);
            return is_array($decoded) ? $decoded : [];
        }, $rows);
    }

    protected function assertImported(string $key, string $from): void
    {
        $rows = $this->imported($key);
        $this->assertCount(count(static::TEXTS), $rows, $from);
        foreach (static::TEXTS as $index => $text) {
            $this->assertSame($text, $rows[$index]['text'] ?? null, "$from: the text $text");
            $this->assertEquals(12, $rows[$index]['integer'] ?? null, "$from: the integer");
            $this->assertEquals(1.5, floatval($rows[$index]['decimal'] ?? null), "$from: the decimal");
            $this->assertSame('2024-01-02', substr(strval($rows[$index]['date'] ?? ''), 0, 10), "$from: the date");
        }
    }

    public function testACsvImportKeepsTheText(): void
    {
        $key = 'csv_' . short_uuid();
        $this->import($this->csvFile($this->rows($key)));
        $this->assertImported($key, 'csv');
    }

    public function testAnXlsxImportKeepsTheText(): void
    {
        $key = 'xlsx_' . short_uuid();
        $this->import($this->xlsxFile($this->rows($key)));
        $this->assertImported($key, 'xlsx');
    }

    /** What the CSV import read before: the reader of PhpSpreadsheet with its value binder changes the text. */
    public function testTheReaderOfPhpSpreadsheetChangesTheText(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'exm');
        $this->assertIsString($path);
        file_put_contents($path, "\"12E3\",\"74257027182785906e52\"\n");
        try {
            $reader = IOFactory::createReader('Csv');
            $values = $reader->load($path)->getActiveSheet()->toArray();
        } finally {
            @unlink($path);
        }
        $this->assertNotSame('12E3', strval($values[0][0] ?? ''));
        $this->assertNotSame('74257027182785906e52', strval($values[0][1] ?? ''));
    }
}
