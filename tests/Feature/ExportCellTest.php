<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet\ExportCell;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet\ExportWorksheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The cells of the sheet of an export (ExportCell) are the ones of the library in all but their memory.
 */
class ExportCellTest extends FeatureTestBase
{
    /** @var array<int, string> */
    protected $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            \File::delete($path);
        }
        parent::tearDown();
    }

    /**
     * @param class-string<Worksheet> $class
     */
    protected function sheet(string $class): Worksheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = new $class($spreadsheet, 'data');
        $spreadsheet->addSheet($sheet);
        $spreadsheet->removeSheetByIndex(0);
        return $sheet;
    }

    public function testEachCellHasItsOwnValueTypeAndStyle(): void
    {
        $sheet = $this->sheet(ExportWorksheet::class);
        $sheet->setCellValue('A1', 'text');
        $sheet->setCellValue('B1', 12);
        $sheet->setCellValueExplicit('C1', '0012', DataType::TYPE_STRING);
        $sheet->getCell('D2');
        $sheet->getStyle('B1')->getNumberFormat()->setFormatCode('0.000');
        $this->assertInstanceOf(ExportCell::class, $sheet->getCell('A1'));
        $this->assertSame(['text', 12, '0012', null], [$sheet->getCell('A1')->getValue(), $sheet->getCell('B1')->getValue(), $sheet->getCell('C1')->getValue(), $sheet->getCell('D2')->getValue()]);
        $this->assertSame(['s', 'n', 's', 'null'], [$sheet->getCell('A1')->getDataType(), $sheet->getCell('B1')->getDataType(), $sheet->getCell('C1')->getDataType(), $sheet->getCell('D2')->getDataType()]);
        $this->assertNotSame($sheet->getCell('A1')->getXfIndex(), $sheet->getCell('B1')->getXfIndex());
        $this->assertSame(['B1', 'B', 1], [$sheet->getCell('B1')->getCoordinate(), $sheet->getCell('B1')->getColumn(), $sheet->getCell('B1')->getRow()]);
        $this->assertSame(['D', 2], [$sheet->getHighestColumn(), $sheet->getHighestRow()]);
        // the style of a column is the one of its new cells
        $sheet->getStyle('F')->getNumberFormat()->setFormatCode('0.0');
        $this->assertSame('0.0', $sheet->getCell('F9')->getStyle()->getNumberFormat()->getFormatCode());
    }

    public function testTheFileIsTheOneOfTheLibrary(): void
    {
        $files = [];
        foreach ([Worksheet::class, ExportWorksheet::class] as $class) {
            $sheet = $this->sheet($class);
            for ($row = 1; $row <= 30; $row++) {
                $sheet->fromArray([['id' . $row, $row, $row / 8, '', null, "a\nb & <c>", '日本語', true, '2026-12-23']], null, 'A' . $row);
            }
            $sheet->getStyle('C3')->getNumberFormat()->setFormatCode('0.00000');
            $path = strval(tempnam(sys_get_temp_dir(), 'xls'));
            $this->paths[] = $path;
            (new Xlsx($sheet->getParentOrThrow()))->save($path);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path));
            $files[$class] = [$zip->getFromName('xl/worksheets/sheet1.xml'), $zip->getFromName('xl/sharedStrings.xml'), $zip->getFromName('xl/styles.xml')];
            $zip->close();
        }
        $this->assertIsString($files[Worksheet::class][0]);
        $this->assertSame($files[Worksheet::class], $files[ExportWorksheet::class]);
    }

    public function testACellNeedsLessMemory(): void
    {
        $bytes = [];
        foreach ([Worksheet::class, ExportWorksheet::class] as $class) {
            $sheet = $this->sheet($class);
            gc_collect_cycles();
            $before = memory_get_usage();
            for ($row = 1; $row <= 200; $row++) {
                for ($column = 1; $column <= 50; $column++) {
                    $sheet->setCellValue(Coordinate::stringFromColumnIndex($column) . $row, $row * $column);
                }
            }
            $bytes[$class] = (memory_get_usage() - $before) / 10000;
            $this->assertInstanceOf(Cell::class, $sheet->getCell('A1'));
            $sheet->getParentOrThrow()->disconnectWorksheets();
            unset($sheet);
        }
        // the object of the ignored errors: about 190 bytes for each cell
        $this->assertLessThan($bytes[Worksheet::class] - 120, $bytes[ExportWorksheet::class], strval(json_encode($bytes)));
    }
}
