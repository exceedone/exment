<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Exceptions\FileNotStoredException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\FileColumnProvider;
use Exceedone\Exment\Services\DocumentExcelService;
use Exceedone\Exment\Services\DocumentVersionService;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\RunsAfterCommit;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A storage that does not take a file (no room, no right, not reachable) answers false, or throws when its disk is set so:
 * nothing is saved that names the file, the file and the value of before stay, and the user is told.
 * (The fields of a form are the ones of exment-admin-core: FileNotStoredTest there.)
 */
class FileNotStoredApiTest extends FeatureTestBase
{
    use DatabaseTransactions;
    use RunsAfterCommit;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var bool whether the storage takes nothing at all */
    public static bool $takesNothing = false;

    /** @var \Throwable|null why the storage does not take a file */
    public static ?\Throwable $why = null;

    private string $root = '';

    /** @return array<string, array{0: bool}> the setting "throw" of the disk */
    public static function disks(): array
    {
        return ['a disk that answers false' => [false], 'a disk that throws' => [true]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->runAfterCommit();
        self::$takesNothing = false;
        self::$why = null;
        $this->root = sys_get_temp_dir() . '/exment-refusing-' . uniqid();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk(strval(config('admin.upload.disk')));
        \File::deleteDirectory($this->root);
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    /** The files of the records in a storage that takes every file but the ones whose content has "refused". */
    private function storage(bool $throw): void
    {
        $adapter = new class ($this->root) extends LocalFilesystemAdapter {
            public function write(string $path, string $contents, Config $config): void
            {
                if (FileNotStoredApiTest::$takesNothing || str_contains($contents, 'refused')) {
                    throw UnableToWriteFile::atLocation($path, 'no room', FileNotStoredApiTest::$why);
                }
                parent::write($path, $contents, $config);
            }

            public function writeStream(string $path, $contents, Config $config): void
            {
                $this->write($path, strval(stream_get_contents($contents)), $config);
            }
        };
        $config = ['root' => $this->root, 'throw' => $throw];
        Storage::set(strval(config('admin.upload.disk')), new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config));
    }

    private function table(): CustomTable
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    private function record(): CustomValue
    {
        return $this->read($this->table()->getValueModel()->query()->orderBy('id')->firstOrFail()->id);
    }

    private function read(int|string $id): CustomValue
    {
        System::clearRequestSession();
        $record = $this->table()->getValueModel()->query()->where('id', $id)->firstOrFail();
        $this->assertInstanceOf(CustomValue::class, $record);
        return $record;
    }

    /** @return array<string, mixed> */
    private function sent(string $content): array
    {
        return ['name' => "$content.txt", 'base64' => base64_encode($content)];
    }

    /** @return array{0: int, 1: array<int, string>} the rows of the files, and the files in the storage */
    private function files(): array
    {
        $files = Storage::disk(strval(config('admin.upload.disk')))->allFiles();
        sort($files);
        return [ExmentFile::query()->count(), $files];
    }

    /** @return array<string, CustomValue> the attachments of a record by their names */
    private function documents(int|string $id): array
    {
        $documents = $this->read($id)->getDocuments();
        $found = [];
        foreach ($documents instanceof \Illuminate\Pagination\AbstractPaginator ? $documents->items() : $documents->all() as $document) {
            if ($document instanceof CustomValue) {
                $found[strval($document->getValue('document_name'))] = $document;
            }
        }
        return $found;
    }

    private function text(string $name): string
    {
        $text = strval(exmtrans('error.file_not_stored', ['name' => $name]));
        $this->assertStringContainsString($name, $text);
        return $text;
    }

    private function assertNotStored(string $name, \Closure $work): void
    {
        $before = $this->files();
        try {
            $work();
            $this->fail("$name: no error");
        } catch (FileNotStoredException $ex) {
            $this->assertSame($this->text($name), $ex->getMessage());
        }
        $this->assertSame($before, $this->files(), "$name: no row and no file more");
    }

    #[DataProvider('disks')]
    public function testARecordSavedWithTheApi(bool $throw): void
    {
        $this->storage($throw);
        $id = $this->record()->id;
        $url = admin_url("webapi/data/{$this->table()->table_name}/$id");
        $this->putJson($url, ['value' => ['file' => $this->sent('before'), 'file_multiple' => [$this->sent('one')]]])->assertOk();
        $before = $this->read($id)->value;
        $this->assertTrue(Storage::disk(strval(config('admin.upload.disk')))->exists(strval($before['file'])));
        $files = $this->files();

        foreach ([
            ['file' => $this->sent('refused')],
            // the ones it takes, before the one it does not take, stay nowhere
            ['text' => 'changed', 'file' => $this->sent('taken'), 'file_multiple' => [$this->sent('two'), $this->sent('refused')]],
        ] as $value) {
            $answer = $this->putJson($url, ['value' => $value]);
            $answer->assertStatus(500);
            $this->assertSame($this->text('refused.txt'), $answer->json('message'));
            $this->assertEquals($before, $this->read($id)->value, 'the record is as it was');
            $this->assertSame($files, $this->files(), 'the file before is there, and nothing more');
        }

        // the next one is taken
        $this->putJson($url, ['value' => ['file' => $this->sent('after')]])->assertOk();
        $after = strval($this->read($id)->value['file']);
        $this->assertNotSame(strval($before['file']), $after);
        $this->assertSame('after', Storage::disk(strval(config('admin.upload.disk')))->get($after));
    }

    #[DataProvider('disks')]
    public function testANewRecordOfTheApi(bool $throw): void
    {
        $this->storage($throw);
        $count = fn () => $this->table()->getValueModel()->query()->count();
        [$records, $files] = [$count(), $this->files()];
        $answer = $this->postJson(admin_url("webapi/data/{$this->table()->table_name}"), ['value' => ['text' => 'new', 'file' => $this->sent('refused')]]);
        $answer->assertStatus(500);
        $this->assertSame($this->text('refused.txt'), $answer->json('message'));
        $this->assertSame([$records, $files], [$count(), $this->files()]);
    }

    #[DataProvider('disks')]
    public function testAnAttachment(bool $throw): void
    {
        $this->storage($throw);
        $record = $this->record();
        $documents = fn () => count($this->documents($record->id));
        [$before, $files] = [$documents(), $this->files()];

        $answer = $this->postJson(admin_url("webapi/document/{$this->table()->table_name}/{$record->id}"), $this->sent('refused'));
        $answer->assertStatus(500);
        $this->assertSame($this->text('refused.txt'), $answer->json('message'));

        // on the page of the record
        $url = admin_url("data/{$this->table()->table_name}/{$record->id}/fileupload");
        $answer = $this->post($url, ['file_data' => UploadedFile::fake()->createWithContent('refused.txt', 'refused')], ['X-Requested-With' => 'XMLHttpRequest']);
        $answer->assertStatus(400);
        $this->assertSame([false, $this->text('refused.txt')], [$answer->json('result'), $answer->json('message')]);
        $this->assertSame([$before, $files], [$documents(), $this->files()]);

        // a new version of one that is there
        $this->post($url, ['file_data' => UploadedFile::fake()->createWithContent('a.txt', 'the first')], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $record = $this->read($record->id);
        $document = $this->documents($record->id)['a.txt'] ?? null;
        $this->assertInstanceOf(CustomValue::class, $document);
        $uuid = $document->getValue('file_uuid', true);
        if (DocumentVersionService::available()) {
            $this->assertNotStored('refused.txt', fn () => DocumentVersionService::replace($record, $document, UploadedFile::fake()->createWithContent('refused.txt', 'refused')));
            $this->assertSame([$uuid, 0], [$document->getValue('file_uuid', true), DocumentVersionService::versions(intval($document->id))->count()]);
        }
        $this->assertSame('the first', ExmentFile::getFile(strval($uuid)));
    }

    #[DataProvider('disks')]
    public function testTheLogoOfTheSite(bool $throw): void
    {
        $this->storage($throw);
        $png = strval(base64_decode(self::PNG));
        System::site_logo(UploadedFile::fake()->createWithContent('logo.png', $png));
        $before = System::storedValue('site_logo');
        $this->assertNotEmpty($before);
        $this->assertNotStored('refused.png', fn () => System::site_logo(UploadedFile::fake()->createWithContent('refused.png', $png . 'refused')));
        $this->assertSame($before, System::storedValue('site_logo'));
    }

    #[DataProvider('disks')]
    public function testAnImportOfFiles(bool $throw): void
    {
        $this->storage($throw);
        $record = $this->record();
        $this->putJson(admin_url("webapi/data/{$this->table()->table_name}/{$record->id}"), ['value' => ['file' => $this->sent('before')]])->assertOk();
        $before = $this->read($record->id)->value;
        $path = $this->root . '-import.txt';
        \File::put($path, 'refused');
        try {
            $this->assertNotStored('refused.txt', fn () => (new FileColumnProvider(['custom_table' => $this->table(), 'fileDirFullPath' => dirname($path)]))
                ->importData(['data' => ['file_name' => 'refused.txt', 'column_name' => 'file'], 'model' => $this->read($record->id), 'fileFullPath' => $path]));
        } finally {
            \File::delete($path);
        }
        $this->assertEquals($before, $this->read($record->id)->value);
    }

    #[DataProvider('disks')]
    public function testAStringAndAnUpload(bool $throw): void
    {
        $this->storage($throw);
        foreach (['refused', UploadedFile::fake()->createWithContent('x.png', 'refused')] as $content) {
            $this->assertNotStored('a.png', fn () => ExmentFile::storeAs(FileType::AVATAR, $content, 'avatar', 'a.png'));
            $this->assertNotStored('a.png', fn () => ExmentFile::put(FileType::AVATAR, 'avatar/a.png', $content));
        }
        // what is taken has its row, and is found by it
        foreach (['content', UploadedFile::fake()->createWithContent('x.png', 'content')] as $content) {
            foreach ([ExmentFile::storeAs(FileType::AVATAR, $content, 'avatar', 'a.png'), ExmentFile::put(FileType::AVATAR, 'avatar/a.png', $content)] as $file) {
                $this->assertTrue($file->exists);
                $this->assertSame(['content', 'a.png'], [ExmentFile::getFile($file->uuid), ExmentFile::getData($file->path)?->filename]);
            }
        }
    }

    #[DataProvider('disks')]
    public function testADocumentOfAnExcelTemplate(bool $throw): void
    {
        $this->storage($throw);
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'a document');
        $template = sys_get_temp_dir() . '/exment-template-' . uniqid() . '.xlsx';
        \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx')->save($template);
        self::$takesNothing = true;
        try {
            $this->assertNotStored('document.xlsx', fn () => (new DocumentExcelService($this->record(), $template, 'document'))->makeExcel());
        } finally {
            \File::delete($template);
        }
    }

    /** A screen goes back with the message; a storage that cannot be reached has its own words. */
    public function testWhatAScreenSays(): void
    {
        $this->storage(true);
        \Route::middleware(['adminweb', 'admin'])->post(config('admin.route.prefix') . '/a-screen-that-stores', fn () => ExmentFile::storeAs(FileType::SYSTEM, 'refused', 'system', 'a.txt'));
        $page = $this->from(admin_url('system'))->post(admin_url('a-screen-that-stores'));
        $page->assertRedirect(admin_url('system'));
        $this->assertStringContainsString($this->text('a.txt'), strval(session('toastr')?->first('message')));

        $answer = $this->post(admin_url('a-screen-that-stores'), [], ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame([false, $this->text('a.txt')], [$answer->json('result'), $answer->json('toastr')]);

        self::$why = new \GuzzleHttp\Exception\ConnectException('S3', new \GuzzleHttp\Psr7\Request('PUT', 'https://a.invalid'));
        $id = $this->record()->id;
        $answer = $this->putJson(admin_url("webapi/data/{$this->table()->table_name}/$id"), ['value' => ['file' => $this->sent('refused')]]);
        $this->assertSame([500, strval(exmtrans('error.file_storage_unreachable'))], [$answer->getStatusCode(), $answer->json('message')]);
    }
}
