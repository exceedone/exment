<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\DocumentExcelService;
use Exceedone\Exment\Tests\TestDefine;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * A document (Excel) writes the value of a text column that looks like a number with an
 * exponent ("12e3") as it is, not as the number PhpSpreadsheet takes it for (12000).
 */
class DocumentTextCellTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    /**
     * A template: the text column, the integer column, the text column in a sentence.
     */
    protected function template(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValueExplicit('A1', '${value:text}', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A2', '${value:integer}', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A3', 'No. ${value:text}', DataType::TYPE_STRING);
        $path = sys_get_temp_dir() . '/exment_document_text_cell_' . uniqid() . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
        return $path;
    }

    public function testATextThatLooksLikeANumberStaysAText(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertNotNull($table);
        $template = $this->template();
        try {
            foreach (['12e3', '1e5', '44012300863247719e83', '123456789012345678e0', '381483911216002385e1', '562215687881449434e1', '00123'] as $text) {
                $model = $table->getValueModel();
                $model->setValue(['text' => $text, 'integer' => 12000]);

                $service = new DocumentExcelService($model, $template, 'document_text_cell_test');
                $this->assertTrue($service->makeExcel());
                $path = $service->getFullPath();
                try {
                    $sheet = IOFactory::load($path)->getActiveSheet();
                    $this->assertSame($text, $sheet->getCell('A1')->getValue(), $text);
                    $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('A1')->getDataType(), $text);
                    $this->assertSame('No. ' . $text, $sheet->getCell('A3')->getValue(), $text);
                    // the integer column: a number, as before
                    $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A2')->getDataType(), $text);
                    $this->assertEquals(12000, $sheet->getCell('A2')->getValue(), $text);
                } finally {
                    if (\File::exists($path)) {
                        \File::delete($path);
                    }
                }
            }
        } finally {
            \File::delete($template);
        }
    }
}
