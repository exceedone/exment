<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Controllers\FileController;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A file of a storage that signs urls (S3): sent from the storage by a redirect, except a small
 * one asked with ?stream=1 (a page that reads it with JavaScript, e.g. the preview of an
 * attachment: the storage does not let the page read it, CORS).
 */
class FileStreamPreviewTest extends UnitTestBase
{
    public function testAFileIsSentFromTheStorage(): void
    {
        $this->assertInstanceOf(RedirectResponse::class, $this->respond('', 100));
    }

    public function testASmallFileAskedWithStreamIsSentHere(): void
    {
        $response = $this->respond('?stream=1', 100);
        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame('text/markdown', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment;', strval($response->headers->get('Content-Disposition')));
    }

    public function testALargeFileAskedWithStreamIsSentFromTheStorage(): void
    {
        config(['exment.file_stream_max_bytes' => 1000]);
        $this->assertInstanceOf(RedirectResponse::class, $this->respond('?stream=1', 1001));
        $this->assertInstanceOf(StreamedResponse::class, $this->respond('?stream=1', 1000));
    }

    public function testStreamCanBeTurnedOff(): void
    {
        config(['exment.file_stream_max_bytes' => 0]);
        $this->assertInstanceOf(RedirectResponse::class, $this->respond('?stream=1', 1));
    }

    public function testOnlyStreamOneCounts(): void
    {
        $this->assertInstanceOf(RedirectResponse::class, $this->respond('?stream=yes', 1));
    }

    /**
     * @return \Symfony\Component\HttpFoundation\Response
     */
    private function respond(string $query, int $size)
    {
        $this->app->instance('request', Request::create('/admin/files/x' . $query));

        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('getAdapter')->andReturn(\Mockery::mock(\League\Flysystem\FilesystemAdapter::class));
        $disk->shouldReceive('providesTemporaryUrls')->andReturn(true);
        $disk->shouldReceive('temporaryUrl')->andReturn('https://storage.example.com/x?signed');
        $disk->shouldReceive('size')->andReturn($size);
        $disk->shouldReceive('readStream')->andReturnUsing(function () {
            $stream = fopen('php://memory', 'r+');
            if ($stream === false) {
                throw new \RuntimeException('php://memory');
            }
            fwrite($stream, '# title');
            rewind($stream);
            return $stream;
        });

        $method = new \ReflectionMethod(FileController::class, 'responseStream');
        $method->setAccessible(true);
        return $method->invoke(null, $disk, 'x.md', 'text/markdown', 'x.md', 'attachment');
    }
}
