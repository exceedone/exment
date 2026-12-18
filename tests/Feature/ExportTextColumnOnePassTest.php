<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Tests\TestDefine;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The values of a text column are put once, as the text cells they are (PhpSpreadSheet::putRows), instead of first as
 * the binder types them and then again as texts, cell by cell (the way of 8.0.0-rc, slower on a large export).
 * The files are the same: the csv byte for byte, the xlsx cell for cell, compared with the previous way.
 */
class ExportTextColumnOnePassTest extends FeatureTestBase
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
        config(['exment.export_append_csv_bom' => false, 'exment.export_batch_size' => null]);
        parent::tearDown();
    }

    /**
     * Rows with the values a text column may hold (a text that looks like a number, an empty text, the integer 0, a
     * float, true, a formula, a percent, null) in the text columns 1 and 3 and in the other columns.
     *
     * @return array<int, array<mixed>>
     */
    protected function rows(): array
    {
        $values = ['-0', '+5', '0012', '', 0, '0', 12, 1.5, null, true, false, '=1+1', '50%', '12e3', '0.00005',
            '74257027182785906e52', 'abc', "a\"b,c\nd", ' 1', '-12.25', '999999999999.99'];
        $rows = [
            ['id', 'value.text', 'value.num', 'value.text2', 'value.dec'],
            ['ID', 'text', 'num', 'text2', 'dec'],
        ];
        $id = 1;
        foreach ($values as $value) {
            $rows[] = [$id++, $value, $value, $value, $value];
        }
        // the keys of a row are not its order: its cells are put in the order of its values
        $rows[] = [4 => 'k4', 0 => $id++, 2 => '-0', 1 => '+5', 3 => ''];
        $rows[] = ['a' => $id++, 'b' => '0012', 'c' => 0, 'd' => 0, 'e' => '0.00000001'];
        // the last rows: an empty text and the integer 0 only
        $rows[] = [$id++, '', null, 0, null];
        $rows[] = [null, '', null, 0, null];
        return $rows;
    }

    /**
     * The way of 8.0.0-rc: every value as the binder types it, then the cells of a text column again as texts.
     */
    protected function previousCsv(): PhpSpreadSheet\Csv
    {
        return new class () extends PhpSpreadSheet\Csv {
            protected function putRows(Worksheet $sheet, array $outputs): void
            {
                $sheet->fromArray($outputs, null, 'A1', false);
            }

            protected static function emptyTextCell(Cell $cell, $value): void
            {
                if (is_string($value) || is_int($value)) {
                    $cell->setValueExplicit((string)$value, DataType::TYPE_STRING);
                }
            }
        };
    }

    protected function previousXlsx(): PhpSpreadSheet\Xlsx
    {
        return new class () extends PhpSpreadSheet\Xlsx {
            protected function putRows(Worksheet $sheet, array $outputs): void
            {
                $sheet->fromArray($outputs, null, 'A1', false);
            }

            protected static function emptyTextCell(Cell $cell, $value): void
            {
                if (is_string($value) || is_int($value)) {
                    $cell->setValueExplicit((string)$value, DataType::TYPE_STRING);
                }
            }
        };
    }

    /**
     * @param iterable<mixed> $outputs
     * @return array{0: string, 1: FormatBase} the path of the file, and its format (its temporary folder goes with it)
     */
    protected function export(FormatBase $format, iterable $outputs): array
    {
        $format->filebasename('export_text_column_one_pass_test')->background();
        $format->datalist([['name' => 'sheet1', 'outputs' => $outputs, 'textColumns' => [1, 3]]]);
        $files = $format->createFile();
        return [$files[0]['path'], $format];
    }

    /**
     * @param iterable<mixed> $outputs
     */
    protected function csv(FormatBase $format, iterable $outputs): string
    {
        [$path] = $this->export($format, $outputs);
        try {
            return strval(file_get_contents($path));
        } finally {
            if (\File::exists($path)) {
                \File::delete($path);
            }
        }
    }

    /**
     * @param array<int, array<mixed>> $rows
     * @return \Generator<int, array<mixed>>
     */
    protected function oneAtATime(array $rows): \Generator
    {
        foreach ($rows as $row) {
            yield $row;
        }
    }

    public function testTheCsvIsTheSameByteForByte(): void
    {
        $rows = $this->rows();
        config(['exment.export_batch_size' => 0]);
        $expected = $this->csv($this->previousCsv(), $rows);
        $this->assertNotSame('', $expected);
        $this->assertStringContainsString('"-0"', $expected);
        $this->assertSame($expected, $this->csv(new PhpSpreadSheet\Csv(), $rows), 'one sheet');

        // a batch after the other (ExportBatchReader), the rows after the first batch too
        foreach ([0, 1000, 3, 1] as $size) {
            config(['exment.export_batch_size' => $size]);
            $previous = $this->csv($this->previousCsv(), $this->oneAtATime($rows));
            $this->assertSame($previous, $this->csv(new PhpSpreadSheet\Csv(), $this->oneAtATime($rows)), 'batches of ' . $size);
        }
    }

    public function testTheXlsxHasTheSameCells(): void
    {
        $rows = $this->rows();
        [$previousPath, $previousFormat] = $this->export($this->previousXlsx(), $rows);
        [$path, $format] = $this->export(new PhpSpreadSheet\Xlsx(), $rows);
        try {
            $previousSheet = IOFactory::load($previousPath)->getSheet(0);
            $sheet = IOFactory::load($path)->getSheet(0);
            $previousCells = $previousSheet->getCellCollection()->getCoordinates();
            $cells = $sheet->getCellCollection()->getCoordinates();
            sort($previousCells);
            sort($cells);
            $this->assertSame($previousCells, $cells, 'the cells of the sheet');
            foreach ($previousCells as $address) {
                $previousCell = $previousSheet->getCell($address);
                $cell = $sheet->getCell($address);
                $this->assertSame($previousCell->getValue(), $cell->getValue(), $address);
                $this->assertSame($previousCell->getDataType(), $cell->getDataType(), $address);
                $this->assertSame(
                    $previousCell->getStyle()->getNumberFormat()->getFormatCode(),
                    $cell->getStyle()->getNumberFormat()->getFormatCode(),
                    $address
                );
            }
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B3')->getDataType());
            $this->assertSame('-0', $sheet->getCell('B3')->getValue());
        } finally {
            foreach ([$previousPath, $path] as $file) {
                if (\File::exists($file)) {
                    \File::delete($file);
                }
            }
        }
        unset($previousFormat, $format);
    }
}
