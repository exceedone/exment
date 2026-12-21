<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Services\DataImportExport\Formats\SpOut;
use Exceedone\Exment\Tests\TestDefine;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * A small decimal ("0.00005") in a real export file, written by createFile() as the export writes it: the csv has
 * its digits, the xlsx a number shown with its digits (one sheet, and with the sheet of a child table), never
 * "5.0E-5" or 5E-05.
 */
class DecimalExportFileTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['exment.export_append_csv_bom' => false]);
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function rows(): array
    {
        return [
            ['id', 'value.dec', 'value.price', 'value.amount'],
            [1, '0.00005', '0.00000001', '12.5'],
            [2, '-0.00012', '1', '999999999999.99'],
        ];
    }

    /**
     * @param array<int, array{name: string, outputs: array<int, array<int, mixed>>, textColumns?: array<int, int>}> $datalist
     * @return array<int, array{name: string, path: string}>
     */
    private function create(FormatBase $format, array $datalist): array
    {
        $format->filebasename('decimal_export_test')->background();
        $format->datalist($datalist);
        return $format->createFile();
    }

    public function testTheCsvHasTheDigits(): void
    {
        foreach (['PhpSpreadsheet' => new PhpSpreadSheet\Csv(), 'openspout' => new SpOut\Csv()] as $library => $format) {
            $files = $this->create($format, [['name' => 'sheet1', 'outputs' => $this->rows()]]);
            $csv = (string)file_get_contents($files[0]['path']);
            \File::delete($files[0]['path']);
            // spout (7.3) encloses only the fields that need it
            $this->assertMatchesRegularExpression('/"?0\.00005"?,"?0\.00000001"?,"?12\.5"?/', $csv, $library);
            $this->assertStringContainsString('-0.00012', $csv, $library);
            $this->assertStringNotContainsStringIgnoringCase('e-', $csv, $library);
        }
    }

    public function testTheXlsxShowsTheDigits(): void
    {
        foreach (['one sheet' => ['sheet1'], 'with a child table' => ['sheet1', 'child']] as $case => $sheets) {
            $datalist = [];
            foreach ($sheets as $name) {
                $datalist[] = ['name' => $name, 'outputs' => $this->rows()];
            }
            // the format is kept while its file is read: its temporary folder goes with it
            $format = new PhpSpreadSheet\Xlsx();
            $files = $this->create($format, $datalist);
            $book = IOFactory::load($files[0]['path']);
            \File::delete($files[0]['path']);
            $this->assertSame($sheets, $book->getSheetNames(), $case);
            foreach ($sheets as $name) {
                $sheet = $book->getSheetByName($name);
                $this->assertNotNull($sheet, "$case: $name");
                $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('B2')->getDataType(), "$case: $name");
                // the format code in the file (Excel shows the number with it), not the text PhpSpreadsheet makes of it
                $this->assertEqualsWithDelta(0.00005, $sheet->getCell('B2')->getValue(), 1e-12, "$case: $name");
                $this->assertSame('0.00000', $sheet->getCell('B2')->getStyle()->getNumberFormat()->getFormatCode(), "$case: $name");
                $this->assertSame('0.00000000', $sheet->getCell('C2')->getStyle()->getNumberFormat()->getFormatCode(), "$case: $name");
                // -0.00012 is written by PHP without the exponent: a number as before
                $this->assertEqualsWithDelta(-0.00012, $sheet->getCell('B3')->getValue(), 1e-12, "$case: $name");
                $this->assertEquals(12.5, $sheet->getCell('D2')->getValue(), "$case: $name");
            }
        }
    }

    /**
     * A text that looks like a number with an exponent ("74257027182785906e52", a suuid; "12e3", "1e5") or with a
     * leading zero ("0012") is written as the text it is, in the csv and in the xlsx; a small decimal is still a number
     * with the format of its digits. Read with fgetcsv (the reader of PhpSpreadsheet would take the text for a number).
     */
    public function testATextThatLooksLikeANumberStaysTheText(): void
    {
        $texts = ['74257027182785906e52', '12e3', '1e5', '0012'];
        $rows = [['id', 'value.text', 'value.dec']];
        foreach ($texts as $index => $text) {
            $rows[] = [$index + 1, $text, '0.00005'];
        }

        foreach (['PhpSpreadsheet' => new PhpSpreadSheet\Csv(), 'openspout' => new SpOut\Csv()] as $library => $format) {
            $files = $this->create($format, [['name' => 'sheet1', 'outputs' => $rows]]);
            $handle = fopen($files[0]['path'], 'rb');
            if ($handle === false) {
                $this->fail('the CSV is not readable');
            }
            $read = [];
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $read[] = $row;
            }
            fclose($handle);
            \File::delete($files[0]['path']);
            foreach ($texts as $index => $text) {
                $this->assertSame($text, $read[$index + 1][1] ?? null, "$library: $text");
                $this->assertSame('0.00005', $read[$index + 1][2] ?? null, "$library: the decimal");
            }
        }

        $format = new PhpSpreadSheet\Xlsx();
        $files = $this->create($format, [['name' => 'sheet1', 'outputs' => $rows]]);
        $sheet = IOFactory::load($files[0]['path'])->getSheet(0);
        \File::delete($files[0]['path']);
        foreach ($texts as $index => $text) {
            $cell = $sheet->getCell('B' . ($index + 2));
            $this->assertSame(DataType::TYPE_STRING, $cell->getDataType(), "xlsx: $text");
            $this->assertSame($text, $cell->getValue(), "xlsx: $text");
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('C' . ($index + 2))->getDataType(), 'xlsx: the decimal');
            $this->assertSame('0.00000', $sheet->getStyle('C' . ($index + 2))->getNumberFormat()->getFormatCode(), 'xlsx: the decimal');
        }
    }

    /**
     * The values of a text column (textColumns of the datalist, ProviderBase::textColumnIndexes) are written as their
     * texts: "-0" and "+5" were written as the numbers 0 and 5, and an import of the file changed the text. The
     * values of the other columns as before (a number column: "-0" is the number 0, a small decimal a number).
     */
    public function testTheValuesOfATextColumnStayTheirTexts(): void
    {
        $values = ['-0', '+5', '0.00005', '12', '1.50'];
        $rows = [['id', 'value.text', 'value.num'], ['ID', 'text', 'num']];
        foreach ($values as $index => $value) {
            $rows[] = [$index + 1, $value, $value];
        }
        $datalist = [['name' => 'sheet1', 'outputs' => $rows, 'textColumns' => [1]]];

        // the format is kept while its file is read: its temporary folder goes with it
        $csvFormat = new PhpSpreadSheet\Csv();
        $files = $this->create($csvFormat, $datalist);
        $handle = fopen($files[0]['path'], 'rb');
        if ($handle === false) {
            $this->fail('the CSV is not readable');
        }
        $read = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $read[] = $row;
        }
        fclose($handle);
        \File::delete($files[0]['path']);
        $this->assertSame(['id', 'value.text', 'value.num'], $read[0]);
        foreach ($values as $index => $value) {
            $this->assertSame($value, $read[$index + 2][1] ?? null, "csv: the text $value");
        }
        // the number column as before (7.3.16)
        $this->assertSame(['0', '5', '0.00005', '12'], array_map(function ($row) {
            return $row[2] ?? null;
        }, array_slice($read, 2, 4)));

        $format = new PhpSpreadSheet\Xlsx();
        $files = $this->create($format, $datalist);
        $sheet = IOFactory::load($files[0]['path'])->getSheet(0);
        \File::delete($files[0]['path']);
        foreach ($values as $index => $value) {
            $cell = $sheet->getCell('B' . ($index + 3));
            $this->assertSame(DataType::TYPE_STRING, $cell->getDataType(), "xlsx: the text $value");
            $this->assertSame($value, $cell->getValue(), "xlsx: the text $value");
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('C' . ($index + 3))->getDataType(), "xlsx: the number $value");
        }
        $this->assertSame('0.00000', $sheet->getStyle('C5')->getNumberFormat()->getFormatCode(), 'xlsx: the small decimal of the number column');
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B1')->getDataType(), 'the header');
    }

    /**
     * A sheet of an import: a number cell PHP reads as a float in the exponent form (0.00005 is 5.0E-5) is its
     * plain digits, so a decimal column takes it; other values as they are.
     */
    public function testANumberCellOfAnImportIsItsPlainDigits(): void
    {
        $this->assertSame('0.00005', FormatBase::plainNumberCell(0.00005));
        $this->assertSame('0.00000001', FormatBase::plainNumberCell(0.00000001));
        $this->assertSame('-0.00005', FormatBase::plainNumberCell(-0.00005));
        $this->assertSame('100000000000000000000', FormatBase::plainNumberCell(1.0E+20));
        $this->assertSame(1.5, FormatBase::plainNumberCell(1.5));
        $this->assertSame(-0.00012, FormatBase::plainNumberCell(-0.00012));
        $this->assertSame(999999999999.99, FormatBase::plainNumberCell(999999999999.99));
        $this->assertSame(12, FormatBase::plainNumberCell(12));
        $this->assertSame('5.0E-5', FormatBase::plainNumberCell('5.0E-5'), 'a text is the text');
        $this->assertNull(FormatBase::plainNumberCell(null));
    }
}
