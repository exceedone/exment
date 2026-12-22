<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\SignedUrlStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;

/**
 * EXMENT_FILE_DOWNLOAD_INLINE_EXTENSIONS: a file is shown in the page only when its content is of the
 * kind of its name, and with the type of its name.
 */
class FileInlineTypesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const SETTING = 'png,jpg,jpeg,pdf,txt,svg,html,htm,xhtml,xml';
    protected const NAMES = ['png', 'jpg', 'jpeg', 'pdf', 'txt', 'svg', 'html', 'htm', 'xhtml', 'xml', 'PNG', 'zip'];

    /** @var string|null */
    protected $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(strval(config('admin.upload.disk')));
        config(['exment.file_download_inline_extensions' => static::SETTING]);
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk(strval(config('admin.upload.disk')));
        if (isset($this->root)) {
            \File::deleteDirectory($this->root);
        }
        System::clearCache();
        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    protected function contents(): array
    {
        $script = '<script>alert(document.domain)</script>';
        return [
            'html' => "<!DOCTYPE html>\n<html><head><title>x</title></head><body>{$script}</body></html>",
            'html without a head' => $script . '<p>x</p>',
            'svg' => '<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1">' . $script . '</svg>',
            'svg without a head' => '<svg xmlns="http://www.w3.org/2000/svg">' . $script . '</svg>',
            'xhtml' => '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd"><html xmlns="http://www.w3.org/1999/xhtml"><body>' . $script . '</body></html>',
            'xml' => '<?xml version="1.0"?><a><x:script xmlns:x="http://www.w3.org/1999/xhtml">alert(1)</x:script></a>',
            'png' => strval(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')),
            'jpg' => strval(base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=')),
            'pdf' => "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n",
            'text' => "a text\nsecond line, 日本語\n",
        ];
    }

    /**
     * The type a file is shown with, null when it is downloaded. A plain text has no type of its own for
     * the storage, which takes the one of the name: "a.png" is a broken picture (image/png), no page.
     */
    protected function shownAs(string $extension, string $content): ?string
    {
        $extension = strtolower($extension);
        $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'pdf' => 'application/pdf', 'txt' => 'text/plain'];
        $kinds = ['png' => ['png', 'jpg', 'text'], 'jpg' => ['png', 'jpg', 'text'], 'jpeg' => ['png', 'jpg', 'text'], 'pdf' => ['pdf', 'text'], 'txt' => ['text']];
        return in_array($content, $kinds[$extension] ?? [], true) ? $types[$extension] : null;
    }

    /**
     * @param mixed $type
     * @param mixed $disposition
     */
    protected function check(string $extension, string $content, $type, $disposition, string $message): void
    {
        $type = strtolower(trim(explode(';', strval($type))[0]));
        $shown = $this->shownAs($extension, $content);
        $this->assertStringStartsWith(isset($shown) ? 'inline;' : 'attachment;', strval($disposition), $message);
        if (isset($shown)) {
            $this->assertSame($shown, $type, $message);
        }
    }

    protected function publicForm(): PublicForm
    {
        $custom_form = CustomForm::getDefault(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST));
        $form = PublicForm::where('custom_form_id', $custom_form->id)->first();
        if (!$form instanceof PublicForm) {
            $this->fail('no public form in the test data');
        }
        return $form;
    }

    public function testEveryEntryEveryNameEveryContent(): void
    {
        $row = ['parent_type' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'parent_id' => 1];
        $entries = [
            'attachment' => [FileType::CUSTOM_VALUE_DOCUMENT, $row],
            'file or image column' => [FileType::CUSTOM_VALUE_COLUMN, $row],
            'avatar' => [FileType::AVATAR, []],
            'system' => [FileType::SYSTEM, []],
            'public form' => [FileType::PUBLIC_FORM, []],
        ];
        $form = $this->publicForm();
        $shown = 0;
        foreach ($entries as $entry => [$file_type, $attributes]) {
            $this->flushSession();
            $entry === 'public form' ? auth()->guard('admin')->logout() : $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
            foreach (static::NAMES as $extension) {
                foreach ($this->contents() as $kind => $content) {
                    $file = ExmentFile::storeAs($file_type, $content, 'inline_test', 'a.' . $extension);
                    foreach ($attributes as $key => $value) {
                        $file->setAttribute($key, $value);
                    }
                    $file->save();
                    if ($entry === 'public form') {
                        $form->setOption('header_logo', $file->path)->save();
                    }
                    System::clearRequestSession();
                    $url = $entry === 'public form' ? $form->getUrl('files', $file->uuid) : admin_url('files/' . $file->uuid);
                    $response = $this->get($url);
                    $message = "{$entry}, a.{$extension}, {$kind}";
                    $this->assertSame(200, $response->getStatusCode(), $message);
                    $this->check($extension, $kind, $response->headers->get('Content-Type'), $response->headers->get('Content-Disposition'), $message);
                    $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $message);
                    $shown += !is_null($this->shownAs($extension, $kind)) ? 1 : 0;
                }
            }
        }
        // real pictures (png and jpg, in png, PNG, jpg and jpeg), a pdf, a text, and the text in the others
        $this->assertSame(count($entries) * 15, $shown);
    }

    public function testNothingIsShownWithoutTheSetting(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        foreach (['', 'pdf'] as $setting) {
            config(['exment.file_download_inline_extensions' => $setting]);
            foreach (static::NAMES as $extension) {
                foreach ($this->contents() as $kind => $content) {
                    $file = ExmentFile::storeAs(FileType::SYSTEM, $content, 'inline_test', 'a.' . $extension);
                    $inline = strpos(strval($this->get(admin_url('files/' . $file->uuid))->headers->get('Content-Disposition')), 'inline') === 0;
                    $this->assertSame($setting === 'pdf' && $extension === 'pdf' && in_array($kind, ['pdf', 'text'], true), $inline, "'{$setting}', a.{$extension}, {$kind}");
                }
            }
        }
    }

    /** a copy a browser has from before the rule is not used again */
    public function testTheTagOfAFileThatMayBeShownIsNew(): void
    {
        if (!(new \ReflectionClass(\Exceedone\Exment\Controllers\FileController::class))->hasMethod('browserCacheHeaders')) {
            $this->markTestSkipped('no cache of the browser in this version');
        }
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        foreach (['png', 'zip'] as $extension) {
            $file = ExmentFile::storeAs(FileType::SYSTEM, $this->contents()['html'], 'inline_test', 'a.' . $extension)->refresh();
            $before = '"' . md5(strval($file->uuid) . '|' . strval($file->path) . '|' . strval($file->updated_at)) . '"';
            $answer = $this->get(admin_url('files/' . $file->uuid), ['If-None-Match' => $before]);
            $this->assertSame(200, $answer->getStatusCode(), $extension);
            $tag = strval($this->get(admin_url('files/' . $file->uuid))->headers->get('ETag'));
            $this->assertSame(304, $this->get(admin_url('files/' . $file->uuid), ['If-None-Match' => $tag])->getStatusCode(), $extension);
        }
    }

    /** svg was in the setting, and is taken out of it: the copy shown in the page is not used again */
    public function testACopyOfAnExtensionTakenOutOfTheSetting(): void
    {
        if (!(new \ReflectionClass(\Exceedone\Exment\Controllers\FileController::class))->hasMethod('browserCacheHeaders')) {
            $this->markTestSkipped('no cache of the browser in this version');
        }
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $file = ExmentFile::storeAs(FileType::SYSTEM, $this->contents()['svg'], 'inline_test', 'a.svg')->refresh();
        $url = admin_url('files/' . $file->uuid);
        $row = strval($file->uuid) . '|' . strval($file->path) . '|' . strval($file->updated_at);
        // the tags of before: without a rule, and of an answer made while svg was in the setting
        config(['exment.file_download_inline_extensions' => 'png,svg']);
        $tags = ['"' . md5($row) . '"', '"' . md5($row . '|inline-2') . '"', strval($this->get($url)->headers->get('ETag'))];
        config(['exment.file_download_inline_extensions' => 'png']);
        foreach ($tags as $tag) {
            $answer = $this->get($url, ['If-None-Match' => $tag]);
            $this->assertSame(200, $answer->getStatusCode());
            $this->assertStringStartsWith('attachment;', strval($answer->headers->get('Content-Disposition')));
        }
    }

    /** the file is behind the rights of the user: no proxy keeps it for others */
    public function testNoAnswerIsPublic(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $file = ExmentFile::storeAs(FileType::SYSTEM, $this->contents()['png'], 'inline_test', 'a.png');
        foreach ([$this->get(admin_url('files/' . $file->uuid))->baseResponse, \Exceedone\Exment\Controllers\FileController::downloadFile($file->uuid, ['asApi' => true])] as $answer) {
            $this->assertSame(200, $answer->getStatusCode());
            $cache = strval($answer->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', $cache);
            $this->assertStringNotContainsString('public', $cache);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function signedOnce(SignedUrlStorage $storage): array
    {
        $this->assertCount(1, $storage->signed);
        return array_values($storage->signed)[0];
    }

    /** a storage that signs urls (S3): the url has the disposition and the type */
    public function testTheSignedUrl(): void
    {
        if (!class_exists(SignedUrlStorage::class)) {
            $this->markTestSkipped('no signed urls in this version');
        }
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exment_inline_' . bin2hex(random_bytes(6));
        $storage = new SignedUrlStorage($this->root);
        Storage::set(strval(config('admin.upload.disk')), $storage->disk());
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        foreach (static::NAMES as $extension) {
            foreach ($this->contents() as $kind => $content) {
                $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_DOCUMENT, $content, 'inline_test', 'a.' . $extension);
                if ($kind !== 'text') {
                    $storage->types[$file->path] = strval($finfo->buffer($content));
                }
                foreach (['document', 'image'] as $place) {
                    $storage->signed = [];
                    $this->get(admin_url('files/' . $file->uuid), ['Sec-Fetch-Dest' => $place])->assertRedirect();
                    $options = $this->signedOnce($storage);
                    $message = "{$place}, a.{$extension}, {$kind}";
                    $type = strval($options['ResponseContentType']);
                    if ($place === 'document') {
                        $this->check($extension, $kind, $type, $options['ResponseContentDisposition'], $message);
                    } elseif (strpos(strval($options['ResponseContentDisposition']), 'inline') === 0) {
                        // a picture of a page: the content may not be asked, the type is the one of the name
                        $this->assertContains($type, ['image/png', 'image/jpeg', 'application/pdf', 'text/plain'], $message);
                    }
                }
            }
        }
    }
}
