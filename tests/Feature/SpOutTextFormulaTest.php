<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\DataImportExport\Formats\SpOut;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Cell;
use Exceedone\Exment\Compat\OpenSpout\Reader\XLSX\Reader as XlsxReader;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Import and export with openspout (the default import library):
 * a text starting with "=" ("=abc", "=1+1", "==title==") stays a text, as in 7.3.
 * openspout makes a formula cell of it, and its computed value is empty.
 * A duration cell ([h]:mm) of xlsx gives the same value as 7.3 (spout 3).
 */
class SpOutTextFormulaTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const DIR = 'spout_text_formula';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        $dir = $this->importDir();
        if (\File::exists($dir)) {
            \File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    public function testCellValueOfTextStartingWithEqual(): void
    {
        $format = new SpOut\Csv();

        // a CSV cell or a text cell of xlsx: no computed value
        foreach (['=abc', '=1+1', '==見出し=='] as $text) {
            $cell = Cell::fromValue($text);
            $this->assertInstanceOf(Cell\FormulaCell::class, $cell);
            $this->assertSame($text, $this->cellValue($format, $cell));
        }

        // a formula saved in xlsx: the computed value
        $this->assertSame(2, $this->cellValue($format, new Cell\FormulaCell('=1+1', null, 2)));
        $this->assertSame('abc', $this->cellValue($format, new Cell\FormulaCell('=A1', null, 'abc')));
    }

    public function testCellValueOfDuration(): void
    {
        $format = new SpOut\Xlsx();

        $this->assertSame('1899-12-30 10:30:00', $this->cellValue($format, Cell::fromValue(new \DateInterval('PT10H30M'))));
        $this->assertSame('1899-12-31 01:15:00', $this->cellValue($format, Cell::fromValue(new \DateInterval('PT25H15M'))));
        $this->assertSame('1899-12-31', $this->cellValue($format, Cell::fromValue(new \DateInterval('PT24H'))));
    }

    public function testImportCsvWithBom(): void
    {
        $this->_testImportCsv(true);
    }

    public function testImportCsvWithoutBom(): void
    {
        $this->_testImportCsv(false);
    }

    protected function _testImportCsv(bool $bom): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $existing = $this->existingRecord($table);
        $maxid = $table->getValueModel()->query()->max('id');

        $rows = [
            ['id', 'value.text', 'value.index_text'],
            ['ID', 'text', 'index_text'],
            ['', '=abc', '==見出し=='],
            ['', '=1+1', 'plain'],
            [(string)$existing->id, '==x==', '=abc'],
        ];
        $csv = $bom ? "\xEF\xBB\xBF" : '';
        foreach ($rows as $row) {
            $csv .= implode(',', array_map(function ($v) {
                return '"' . str_replace('"', '""', $v) . '"';
            }, $row)) . "\r\n";
        }
        \Exment::makeDirectory($this->importDir());
        \File::put(path_join($this->importDir(), $table->table_name . '.csv'), $csv);

        $this->runImport();

        $this->assertNewRows($table, $maxid, [
            ['=abc', '==見出し=='],
            ['=1+1', 'plain'],
        ]);

        // update: the column is not emptied
        $updated = $this->recordOf($table, $existing->id);
        $this->assertSame('==x==', $updated->getValue('text'));
        $this->assertSame('=abc', $updated->getValue('index_text'));
    }

    public function testImportXlsx(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $existing = $this->existingRecord($table);
        $maxid = $table->getValueModel()->query()->max('id');

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($table->table_name);
        $sheet->fromArray([
            ['id', 'value.text', 'value.index_text'],
            ['ID', 'text', 'index_text'],
        ]);
        // texts starting with "="
        $sheet->setCellValueExplicit('B3', '=abc', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('C3', '==見出し==', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('B4', '=1+1', DataType::TYPE_STRING);
        // a formula: the value computed when saved
        $sheet->setCellValue('C4', '=1+1');
        // a duration
        $sheet->setCellValueExplicit('B5', 'duration', DataType::TYPE_STRING);
        $sheet->setCellValue('C5', 0.4375);
        $sheet->getStyle('C5')->getNumberFormat()->setFormatCode('[h]:mm');
        // update
        $sheet->setCellValue('A6', $existing->id);
        $sheet->setCellValueExplicit('B6', '==x==', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('C6', '=abc', DataType::TYPE_STRING);

        \Exment::makeDirectory($this->importDir());
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save(path_join($this->importDir(), $table->table_name . '.xlsx'));
        $spreadsheet->disconnectWorksheets();

        $this->runImport();

        $this->assertNewRows($table, $maxid, [
            ['=abc', '==見出し=='],
            ['=1+1', '2'],
            ['duration', '1899-12-30 10:30:00'],
        ]);

        $updated = $this->recordOf($table, $existing->id);
        $this->assertSame('==x==', $updated->getValue('text'));
        $this->assertSame('=abc', $updated->getValue('index_text'));
    }

    /**
     * Export with openspout (EXMENT_EXPORT_LIBRARY=SP_OUT): a text starting with "=" is written as a text.
     */
    public function testExportXlsxWritesText(): void
    {
        $format = new SpOut\Xlsx();
        $format->filebasename('spout_text_formula')->background();
        $format->datalist([[
            'name' => 'sheet1',
            'outputs' => [
                ['text', 'formula_like', 'number'],
                ['=abc', '=1+1', 3],
            ],
        ]]);
        $files = $format->createFile();
        $path = $files[0]['path'];

        try {
            // PhpSpreadsheet: a string cell, not a formula
            $spreadsheet = IOFactory::createReader('Xlsx')->load($path);
            $sheet = $spreadsheet->getActiveSheet();
            $this->assertContains($sheet->getCell('A2')->getDataType(), [DataType::TYPE_STRING, DataType::TYPE_INLINE], 'a text, not a formula');
            $this->assertSame('=abc', strval($sheet->getCell('A2')->getValue()));
            $this->assertContains($sheet->getCell('B2')->getDataType(), [DataType::TYPE_STRING, DataType::TYPE_INLINE], 'a text, not a formula');
            $this->assertSame('=1+1', strval($sheet->getCell('B2')->getValue()));
            $this->assertSame(3, $sheet->getCell('C2')->getValue());
            $spreadsheet->disconnectWorksheets();

            // and it is read back as it was
            $reader = new XlsxReader();
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $s) {
                $data = $format->getDataFromSheet($s);
                $this->assertSame(['=abc', '=1+1', '3'], $data[1]);
                break;
            }
            $reader->close();
        } finally {
            if (\File::exists($path)) {
                \File::delete($path);
            }
        }
    }

    /**
     * The value of a cell as the import reads it (the sheet is not used for a cell).
     *
     * @return mixed
     */
    protected function cellValue(SpOut\SpOut $format, Cell $cell)
    {
        // @phpstan-ignore-next-line the sheet is used only for a cell name
        return $format->getCellValue($cell, null);
    }

    /**
     * @param int|string $id
     */
    protected function recordOf(CustomTable $table, $id): CustomValue
    {
        $record = $table->getValueModel()->query()->where('id', $id)->first();
        $this->assertInstanceOf(CustomValue::class, $record);
        return $record;
    }

    protected function importDir(): string
    {
        return storage_path(path_join_os('app', 'import', static::DIR));
    }

    protected function runImport(): void
    {
        $result = \Artisan::call('exment:import', ['dir' => static::DIR]);
        $this->assertSame(0, $result, \Artisan::output());
    }

    /**
     * @return \Exceedone\Exment\Model\CustomValue
     */
    protected function existingRecord(CustomTable $table)
    {
        $record = $table->getValueModel()->query()->orderBy('id')->first();
        $this->assertNotNull($record);
        return $record;
    }

    /**
     * @param mixed $maxid
     * @param array<array<string>> $expects [text, index_text] of the new rows
     */
    protected function assertNewRows(CustomTable $table, $maxid, array $expects): void
    {
        $rows = $table->getValueModel()->query()->where('id', '>', $maxid)->orderBy('id')->get();
        $this->assertCount(count($expects), $rows);
        foreach ($expects as $index => $expect) {
            $this->assertSame($expect[0], $rows[$index]->getValue('text'));
            $this->assertSame($expect[1], (string)$rows[$index]->getValue('index_text'));
        }
    }
}
