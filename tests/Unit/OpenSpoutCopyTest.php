<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Compat\OpenSpout\Common\Entity\Row;
use Exceedone\Exment\Compat\OpenSpout\Reader\XLSX\Reader;
use Exceedone\Exment\Compat\OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\TestCase;

/**
 * The classes of openspout in src/Compat/OpenSpout (NOTICE.txt there): complete, apart from the openspout a site may have,
 * and a row of an xlsx has no more columns than a sheet.
 */
class OpenSpoutCopyTest extends TestCase
{
    /** @var string */
    private $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = strval(tempnam(sys_get_temp_dir(), 'exment_spout'));
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    public function testEveryClassIsUnderTheNamespaceOfExment(): void
    {
        $folder = dirname(__DIR__, 2) . '/src/Compat/OpenSpout';
        $count = 0;
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $count++;
            $code = strval(file_get_contents($file->getPathname()));
            $this->assertSame(0, preg_match('/(?<!Compat\\\\)\bOpenSpout\\\\/u', $code), $file->getFilename() . ' names the openspout of the site');
            $name = str_replace(['/', '\\\\'], '\\', substr($file->getPathname(), strlen($folder) + 1, -4));
            $class = 'Exceedone\\Exment\\Compat\\OpenSpout\\' . $name;
            $this->assertTrue(class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class), $class);
        }
        $this->assertSame(127, $count);
        $this->assertFileExists($folder . '/LICENSE');
        $this->assertFileExists($folder . '/LICENSE-for-cc42c1d');
    }

    public function testWhatIsWrittenIsRead(): void
    {
        $writer = new Writer();
        $writer->openToFile($this->path);
        $writer->addRow(Row::fromValues(['a', 1, 2.5, true, new \DateTimeImmutable('2026-12-23 10:20:30')]));
        $writer->addNewSheetAndMakeItCurrent()->setName('二つめ');
        $writer->addRow(Row::fromValues(['b']));
        $writer->close();

        $read = $this->read();
        $this->assertSame(['Sheet1', '二つめ'], array_keys($read));
        $this->assertSame(['a', 1, 2.5, true], array_slice($read['Sheet1'][0], 0, 4));
        $this->assertSame([['b']], $read['二つめ']);
    }

    /** The first row says 16,390 columns, the second one three. */
    public function testARowHasNoMoreColumnsThanASheet(): void
    {
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $relations = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
        $zip = new \ZipArchive();
        $zip->open($this->path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Override PartName="/xl/workbook.xml" ContentType="' . $type . '.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="' . $type . '.worksheet+xml"/></Types>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="' . $relations . '/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="' . $main . '" xmlns:r="' . $relations . '">'
            . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="' . $main . '"><sheetData>'
            . '<row r="1" spans="1:16390"><c r="A1"><v>1</v></c></row><row r="2" spans="1:3"><c r="A2"><v>2</v></c></row></sheetData></worksheet>');
        $zip->close();

        $rows = $this->read()['Sheet1'];
        $this->assertSame([16384, 3], array_map(fn (array $row) => count($row), $rows));
        $this->assertSame([1, 2], [$rows[0][0], $rows[1][0]]);
    }

    /** @return array<string, array<int, array<int, mixed>>> */
    private function read(): array
    {
        $reader = new Reader();
        $reader->open($this->path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[$sheet->getName()] = [];
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();
        return $sheets;
    }
}
