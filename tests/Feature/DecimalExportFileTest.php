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
     * @param array<int, array{name: string, outputs: array<int, array<int, mixed>>}> $datalist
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
}
