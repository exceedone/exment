<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\DataImportExport\Actions\Export\PluginAction;

/**
 * The file an export plugin made goes out with its content type. Without one, PHP's default
 * (text/html) was sent with the file.
 */
class PluginExportResponseTest extends UnitTestBase
{
    /** @var array<string> */
    private $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->files = [];
        parent::tearDown();
    }

    public function testZipIsSentAsZip(): void
    {
        $response = $this->action()->downloadResponse($this->zipFile(), 'export.zip');

        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $disposition = strval($response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringContainsString('filename=export.zip', $disposition);
    }

    public function testCsvIsSentAsCsv(): void
    {
        $file = $this->file("id,name\n1,a\n2,b\n");
        $response = $this->action()->downloadResponse($file, 'export.csv');

        $this->assertStringStartsWith('text/csv', strval($response->headers->get('Content-Type')));
        $this->assertStringContainsString('filename=export.csv', strval($response->headers->get('Content-Disposition')));
        $this->assertSame(strval(filesize($file)), strval($response->headers->get('Content-Length')));
    }

    public function testTheExtensionOfTheDownloadNameDecidesNotTheTemporaryFile(): void
    {
        // plugins write to a temporary file whose name says nothing
        $response = $this->action()->downloadResponse($this->file("a,b\n"), 'EXPORT.XLSX');

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('Content-Type')
        );
    }

    public function testJapaneseNameKeepsItsDisposition(): void
    {
        $name = '見積書.zip';
        $response = $this->action()->downloadResponse($this->zipFile(), $name);

        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $disposition = strval($response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringContainsString("filename*=utf-8''" . rawurlencode($name), $disposition);
    }

    public function testNameWithoutKnownExtensionIsTypedFromTheContent(): void
    {
        $response = $this->action()->downloadResponse($this->zipFile(), 'export');
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));

        $response = $this->action()->downloadResponse($this->zipFile(), 'export.exmentunknown');
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
    }

    public function testTypeIsNeverEmpty(): void
    {
        $response = $this->action()->downloadResponse($this->file("\x00\x01\x02\x03\xfe\xff"), 'export.exmentunknown');

        $type = strval($response->headers->get('Content-Type'));
        $this->assertNotSame('', $type);
        $this->assertStringStartsNotWith('text/html', $type);
    }

    public function testFileIsStillThereUntilItIsSent(): void
    {
        $file = $this->zipFile();
        $response = $this->action()->downloadResponse($file, 'export.zip');

        $this->assertFileExists($file);
        $this->assertSame(realpath($file), $response->getFile()->getRealPath());
    }

    private function action(): PluginAction
    {
        return new PluginAction([]);
    }

    private function file(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'exment_plugin_export_');
        $this->assertNotFalse($file);
        file_put_contents($file, $content);
        $this->files[] = $file;
        return $file;
    }

    private function zipFile(): string
    {
        $file = $this->file('');
        unlink($file);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('data.csv', "id,name\n1,a\n");
        $zip->close();
        return $file;
    }
}
