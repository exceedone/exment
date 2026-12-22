<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\FileController;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FileSending;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\SignedUrlStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The files that are sent from here only (Services\FileSending): no way gives out an address of the
 * storage, and nobody keeps the content.
 */
class FileSendingTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var string */
    protected $root = '';

    /** @var SignedUrlStorage */
    protected $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exment_signed_' . bin2hex(random_bytes(6));
        $this->storage = new SignedUrlStorage($this->root);
        Storage::set(strval(config('admin.upload.disk')), $this->storage->disk());
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
    }

    protected function tearDown(): void
    {
        // only the rules of this test: an application's own stay
        FileSending::forget('test');
        FileSending::forget('failing');
        Storage::forgetDisk(strval(config('admin.upload.disk')));
        \File::deleteDirectory($this->root);
        System::clearCache();
        parent::tearDown();
    }

    protected function putFile(string $fileType, string $dir, string $name, ?string $content = null): ExmentFile
    {
        $file = ExmentFile::storeAs($fileType, $content ?? strval(base64_decode(static::PNG)), $dir, $name);
        $this->storage->asked = [];
        return $file;
    }

    /**
     * Every way that gives out a file, on a storage that signs urls and on a local disk.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function ways(): array
    {
        $ways = [];
        foreach (['uuid', 'table', 'api', 'api table', 'base64', 'stream', 'image'] as $way) {
            $ways["$way, signing"] = [$way, true];
            $ways["$way, local"] = [$way, false];
        }
        return $ways;
    }

    /**
     * @param array<string, string> $headers
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function ask(string $way, ExmentFile $file, array $headers = []): TestResponse
    {
        return $this->get($this->addressOf($way, $file), $headers + ($way === 'image' ? ['Sec-Fetch-Dest' => 'image'] : []));
    }

    protected function addressOf(string $way, ExmentFile $file): string
    {
        $byTable = 'files/' . $file->local_dirname . '/' . $file->local_filename;
        $url = [
            'uuid' => "files/{$file->uuid}",
            'table' => $byTable,
            'api' => "webapi/files/{$file->uuid}",
            'api table' => "webapi/$byTable",
            'base64' => "webapi/files/{$file->uuid}?base64=1",
            'stream' => "files/{$file->uuid}?stream=1",
            'image' => "files/{$file->uuid}",
        ][$way];
        return admin_url($url);
    }

    protected function useDisk(bool $signing): void
    {
        if (!$signing) {
            Storage::set(strval(config('admin.upload.disk')), Storage::build(['driver' => 'local', 'root' => $this->root]));
        }
    }

    /** the stream sends past every output buffer, so it is read here and not sent */
    protected function contentOfStream(\Symfony\Component\HttpFoundation\StreamedResponse $response): string
    {
        $stream = (new \ReflectionFunction(\Closure::fromCallable($response->getCallback() ?? fn () => null)))->getStaticVariables()['stream'] ?? null;
        $this->assertIsResource($stream);
        return strval(stream_get_contents($stream));
    }

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $answer
     */
    protected function assertSentFromHere(TestResponse $answer, string $way, string $content): void
    {
        $answer->assertOk();
        $this->assertNull($answer->headers->get('Location'));
        $this->assertStringNotContainsString('storage.example.com', strval($answer->headers));
        $response = $answer->baseResponse;
        $sent = $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            ? file_get_contents($response->getFile()->getPathname())
            : ($response instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $this->contentOfStream($response) : $answer->getContent());
        $this->assertSame($content, $way === 'base64' ? base64_decode(strval($answer->json('base64'))) : $sent);
        foreach (['private', 'no-store'] as $directive) {
            $this->assertTrue($response->headers->hasCacheControlDirective($directive), $directive);
        }
        foreach (['max-age', 'public'] as $directive) {
            $this->assertFalse($response->headers->hasCacheControlDirective($directive), $directive);
        }
        $this->assertNull($answer->headers->get('ETag'));
        $this->assertNull($answer->headers->get('Last-Modified'));
        $this->assertSame([], $this->storage->signed);
    }

    #[DataProvider('ways')]
    public function testAFileOfARuleIsSentFromHere(string $way, bool $signing): void
    {
        config(['exment.file_stream_max_bytes' => 10]);
        $this->useDisk($signing);
        $content = strval(base64_decode(static::PNG));
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        $etag = FileController::browserCacheHeaders($file)['ETag'];
        FileSending::fromHereWhen('test', fn (ExmentFile $f): bool => $f->uuid === $file->uuid);

        $this->assertSentFromHere($this->ask($way, $file, ['If-None-Match' => $etag]), $way, $content);

        // an avatar too: not kept a day
        $avatar = $this->putFile(FileType::AVATAR, 'avatar', 'b.png');
        FileSending::fromHereWhen('test', fn (ExmentFile $f): bool => $f->uuid === $avatar->uuid);
        $this->assertSentFromHere($this->ask($way, $avatar), $way, $content);
    }

    #[DataProvider('ways')]
    public function testAnotherFileIsSentAsBefore(string $way, bool $signing): void
    {
        $this->useDisk($signing);
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        $before = $this->ask($way, $file);
        FileSending::fromHereWhen('test', fn (ExmentFile $f): bool => false);
        $after = $this->ask($way, $file);
        $this->assertSame($before->getStatusCode(), $after->getStatusCode());
        $this->assertSame($before->headers->get('Cache-Control'), $after->headers->get('Cache-Control'));
        $this->assertFalse($after->baseResponse->headers->hasCacheControlDirective('no-store'));
        $this->assertSame($signing && !in_array($way, ['base64', 'stream'], true), $after->baseResponse->isRedirection());
    }

    #[DataProvider('ways')]
    public function testARuleThatFailsSendsFromHere(string $way, bool $signing): void
    {
        $this->useDisk($signing);
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'secret-name.png');
        $logged = [];
        \Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message;
        });
        FileSending::fromHereWhen('failing', function () {
            throw new \RuntimeException('secret-name.png');
        });
        $this->assertSentFromHere($this->ask($way, $file), $way, strval(base64_decode(static::PNG)));
        $lines = implode("\n", $logged);
        $this->assertStringContainsString("'failing'", $lines);
        $this->assertStringNotContainsString('secret-name', $lines);
        $this->assertStringNotContainsString(strval($file->uuid), $lines);
    }

    #[DataProvider('ways')]
    public function testAMissingFileIs404(string $way, bool $signing): void
    {
        $this->useDisk($signing);
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        unlink($this->root . '/' . $file->path);
        FileSending::fromHereWhen('test', fn (ExmentFile $f): bool => true);
        $this->ask($way, $file)->assertNotFound();
        $this->assertSame([], $this->storage->signed);
        if ($signing) {
            $this->assertSame(['exists'], $this->storage->asked);
        }
    }

    /** a HEAD and a Range request of every way: never a redirect to the storage */
    #[DataProvider('ways')]
    public function testHeadAndRangeAreNoRedirect(string $way, bool $signing): void
    {
        $this->useDisk($signing);
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        FileSending::fromHereWhen('test', fn (ExmentFile $f): bool => true);
        $headers = $way === 'image' ? ['HTTP_SEC_FETCH_DEST' => 'image'] : [];
        foreach ([['HEAD', []], ['GET', ['HTTP_RANGE' => 'bytes=0-3']]] as [$method, $more]) {
            $answer = $this->call($method, $this->addressOf($way, $file), [], [], [], $headers + $more);
            $this->assertContains($answer->getStatusCode(), [200, 206], $method);
            $this->assertNull($answer->headers->get('Location'));
            $this->assertTrue($answer->baseResponse->headers->hasCacheControlDirective('no-store'));
        }
        $this->assertSame([], $this->storage->signed);
    }

    /** the images of the settings (the logo, the favicon, the login page) */
    public function testAnImageOfTheSettingsIsNoRedirect(): void
    {
        $file = $this->putFile(FileType::SYSTEM, 'system', 'logo.png');
        System::clearCache();
        \DB::table('systems')->updateOrInsert(['system_name' => 'site_logo'], ['system_value' => $file->path]);
        $this->assertTrue(FileController::downloadFileByKey('site_logo')->isRedirection());
        $this->storage->signed = [];

        FileSending::fromHereWhen('test', fn (ExmentFile $f): bool => true);
        $answer = FileController::downloadFileByKey('site_logo');
        $this->assertSame(200, $answer->getStatusCode());
        $this->assertTrue($answer->headers->hasCacheControlDirective('no-store'));
        $this->assertSame([], $this->storage->signed);
    }

    public function testTheSignedUrl(): void
    {
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        $this->assertNotNull(FileController::signedUrl($file));
        FileSending::fromHereWhen('test', fn (ExmentFile $f): bool => true);
        $this->storage->asked = [];
        $this->assertNull(FileController::signedUrl($file));
        $this->assertNull(FileController::signedUrl($file, true));
        $this->assertSame([], $this->storage->asked);

        // the same name replaces the rule; one that fails: no url
        FileSending::fromHereWhen('test', fn (ExmentFile $f): bool => false);
        $this->assertNotNull(FileController::signedUrl($file));
        FileSending::fromHereWhen('failing', function () {
            throw new \Error('x');
        });
        $this->assertNull(FileController::signedUrl($file, true));
        FileSending::forget('failing');
        $this->assertNotNull(FileController::signedUrl($file, true));
        FileSending::forget('test');
        $this->assertFalse(FileSending::fromHere($file));
    }

    /** the rules go away with forget() only, not with the resets of the other registries or of the caches */
    public function testARuleStaysThroughTheOtherResets(): void
    {
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        FileSending::fromHereWhen('test', fn (ExmentFile $f): bool => true);
        System::clearCache();
        System::clearRequestSession();
        \Exceedone\Exment\Services\TablePolicy::reset();
        $this->assertTrue(FileSending::fromHere($file));
        FileSending::forget('another');
        $this->assertTrue(FileSending::fromHere($file));
    }

    /** the rights come first, also for such a file */
    public function testTheRightsAreCheckedBefore(): void
    {
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        FileSending::fromHereWhen('test', fn (ExmentFile $f): bool => true);
        auth()->guard('admin')->logout();
        $this->assertNotSame(200, $this->ask('uuid', $file)->getStatusCode());
        $this->assertSame([], $this->storage->asked);
    }

    /** a controller that extends this one and says no-store: not changed to a day or ten minutes */
    public function testANoStoreOfAChildClassIsLeft(): void
    {
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        $child = new class () extends FileController {
            protected static function responseStream($disk, string $path, $type, string $name, string $disposition)
            {
                return response('content', 200, ['Cache-Control' => 'private, no-store']);
            }
        };
        $answer = $child::downloadFile($file->uuid);
        $this->assertTrue($answer->headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($answer->headers->hasCacheControlDirective('max-age'));
        $this->assertNull($answer->headers->get('ETag'));
    }
}
