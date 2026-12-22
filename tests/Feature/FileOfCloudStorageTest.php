<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\FileController;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\SignedUrlStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;

/**
 * A file on a storage that signs urls (S3): a picture inside a page is redirected without asking the
 * storage first; everything else is asked once, and a file that is not there is 404 from here.
 */
class FileOfCloudStorageTest extends FeatureTestBase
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

    public function testAPictureOfAPageIsNotAskedOfTheStorage(): void
    {
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        $answer = $this->get(admin_url("files/{$file->uuid}"), ['Sec-Fetch-Dest' => 'image'])->assertRedirect();
        $this->assertSame([], $this->storage->asked);
        $this->assertStringContainsString('max-age=', strval($answer->headers->get('Cache-Control')));
        $this->assertContains('Sec-Fetch-Dest', $answer->baseResponse->getVary(), 'a link to the same file is not answered from it');
        $this->assertSame(['ResponseContentType' => 'image/png', 'ResponseContentDisposition' => "attachment; filename*=UTF-8''a.png"], $this->lastSigned());
    }

    /**
     * @return array<string, mixed>
     */
    protected function lastSigned(): array
    {
        return (array) last($this->storage->signed);
    }

    /** a link, a browser that does not say, a script: asked once, with the type */
    public function testTheOthersAreAskedOnce(): void
    {
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        foreach ([[], ['Sec-Fetch-Dest' => 'document'], ['Sec-Fetch-Dest' => 'empty']] as $headers) {
            $this->storage->asked = $this->storage->signed = [];
            $this->get(admin_url("files/{$file->uuid}"), $headers)->assertRedirect();
            $this->assertSame(['type'], $this->storage->asked);
            $this->assertSame('image/png', $this->lastSigned()['ResponseContentType']);
        }
        // sent from here (?stream=1): the type is needed
        $this->assertSame('image/png', $this->get(admin_url("files/{$file->uuid}?stream=1"), ['Sec-Fetch-Dest' => 'image'])->assertOk()->headers->get('Content-Type'));
    }

    public function testAFileThatIsNotThereIs404NotAPageOfTheStorage(): void
    {
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        unlink($this->root . '/' . $file->path);
        foreach ([[], ['Sec-Fetch-Dest' => 'document'], ['Sec-Fetch-Dest' => 'iframe']] as $headers) {
            $this->get(admin_url("files/{$file->uuid}"), $headers)->assertNotFound();
        }
        $this->assertSame([], $this->storage->signed);
    }

    /** html and svg: a download, whoever asks, unless the site allows the extension inline - as before */
    public function testNothingNewIsShownInline(): void
    {
        foreach (['x.svg' => 'image/svg+xml', 'x.html' => 'text/html'] as $name => $type) {
            $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', $name, '<svg/>');
            $this->storage->types[$file->path] = $type;
            foreach (['image', 'document'] as $dest) {
                $this->get(admin_url("files/{$file->uuid}"), ['Sec-Fetch-Dest' => $dest])->assertRedirect();
                $this->assertSame("attachment; filename*=UTF-8''{$name}", $this->lastSigned()['ResponseContentDisposition']);
            }
        }
    }

    /** the url for a list of files: the same as the redirect of a download */
    public function testTheSignedUrlOfAFile(): void
    {
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a b.png');
        $this->get(admin_url("files/{$file->uuid}"))->assertRedirect();
        $this->storage->asked = [];
        $this->assertStringStartsWith('https://storage.example.com/', strval(FileController::signedUrl($file)));
        $this->assertSame(['type'], $this->storage->asked);
        $this->assertSame($this->storage->signed[0], $this->storage->signed[1]);
        $this->assertNotNull(FileController::signedUrl($file, true));
        $this->assertSame(['type'], $this->storage->asked, 'a picture of a page: not asked');
        $this->assertSame($this->storage->signed[0], $this->storage->signed[2]);

        // a text named .txt is asked, also in a page
        $text = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.txt', 'text');
        $this->assertNotNull(FileController::signedUrl($text, true));
        $this->assertSame(['type'], $this->storage->asked);

        // not there
        unlink($this->root . '/' . $text->path);
        $this->assertNull(FileController::signedUrl($text));

        // a local disk does not sign
        Storage::forgetDisk(strval(config('admin.upload.disk')));
        $this->assertNull(FileController::signedUrl($file, true));
    }

    /** the rights are checked before, also for a picture of a page */
    public function testAFileWithoutTheRightIsRefused(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $table = \Exceedone\Exment\Model\CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NO_PERMISSION);
        $file = $this->putFile(FileType::CUSTOM_VALUE_DOCUMENT, 'documents', 'a.png');
        $file->parent_type = $table->table_name;
        $file->parent_id = \DB::table(getDBTableName($table))->min('id') ?? 1;
        $file->save();
        $this->assertFalse(boolval($table->hasPermissionData($file->parent_id)));
        $this->get(admin_url("files/{$file->uuid}"), ['Sec-Fetch-Dest' => 'image'])->assertForbidden();
        auth()->guard('admin')->logout();
        $this->assertStringNotContainsString('storage.example.com', strval($this->get(admin_url("files/{$file->uuid}"), ['Sec-Fetch-Dest' => 'image'])->headers->get('Location')));
        $this->assertSame([], $this->storage->signed);
    }
}
