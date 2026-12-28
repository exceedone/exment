<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\ErrorController;
use Exceedone\Exment\Controllers\FileController;
use Exceedone\Exment\Controllers\FileServerController;
use Exceedone\Exment\Controllers\FileShareController;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FileShareLink;
use Exceedone\Exment\Model\FileWorkspace;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FileServer\Access;
use Exceedone\Exment\Services\FileServer\Library;
use Exceedone\Exment\Services\FileServer\ShareLinks;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToRetrieveMetadata;

/**
 * An error while a file is sent (it is there but cannot be read) is an error for the browser too: 500 and nothing else,
 * not the page of an error with 200, which a picture does not show and "save as" stores under the name of the file.
 */
class FileErrorStatusTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private string $dir;

    /** @var array<int, string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $this->dir = sys_get_temp_dir() . '/file-error-' . bin2hex(random_bytes(4));
        $this->storage(false);
        Log::listen(function ($message) {
            $this->logged[] = $message->message;
        });
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk(strval(config('admin.upload.disk')));
        (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($this->dir);
        System::clearCache();
        parent::tearDown();
    }

    /** The storage of the files; a broken one says that a file is there, and does not read it. */
    private function storage(bool $broken, bool $throw = true): void
    {
        $adapter = !$broken ? new LocalFilesystemAdapter($this->dir) : new class ($this->dir) extends LocalFilesystemAdapter {
            public function mimeType(string $path): \League\Flysystem\FileAttributes
            {
                throw UnableToRetrieveMetadata::mimeType($path, 'cannot be read');
            }

            public function readStream(string $path)
            {
                throw \League\Flysystem\UnableToReadFile::fromLocation($path, 'cannot be read');
            }
        };
        $config = ['root' => $this->dir, 'throw' => $throw];
        Storage::set(strval(config('admin.upload.disk')), new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config));
    }

    /** @return array{0: FileWorkspace, 1: FileNode} a file of the file server */
    private function node(): array
    {
        $library = new Library(new Access(intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id), true));
        $workspace = $library->createWorkspace(['name' => 'errors']);
        $local = $this->dir . '/a.txt';
        file_put_contents($local, 'the file');
        return [$workspace, $library->storeFile($workspace, null, 'a.txt', $local)];
    }

    /** Its size and its place are known, it is only not read: nothing is sent, not the beginning of a file. */
    public function testAFileOfTheFileServerThatCannotBeRead(): void
    {
        [$workspace, $node] = $this->node();
        $url = admin_urls('file_server', $workspace->id, 'nodes', $node->id, 'download');
        $this->assertSame('the file', $this->get($url)->assertOk()->streamedContent());
        foreach ([true, false] as $throw) {
            $this->storage(true, $throw);
            $this->assertOnlyTheNumber($url, 'cannot be read');
        }
    }

    public function testAFileOfASharedLinkThatCannotBeRead(): void
    {
        [$workspace, $node] = $this->node();
        $links = new ShareLinks(new Library(new Access(intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id), true)));
        $url = '/' . ShareLinks::basePath() . '/' . $links->create($workspace, $node, FileShareLink::KIND_SHARE)->plainToken() . '/download';
        $this->assertSame('the file', $this->get($url)->assertOk()->streamedContent());
        $this->storage(true);
        $this->assertOnlyTheNumber($url, 'cannot be read');

        // a person who is not logged in: the page of the framework, with the number, as before
        auth()->guard('admin')->logout();
        $this->assertSame(500, $this->get($url)->getStatusCode());
    }

    /** The selected files as a zip are a form: the page says what happened, and has the number too. */
    public function testAZipThatCannotBeMade(): void
    {
        [$workspace, $node] = $this->node();
        $this->storage(true);
        $answer = $this->post(admin_urls('file_server', $workspace->id, 'download'), ['ids' => [$node->id]]);
        $this->assertSame(500, $answer->getStatusCode());
        $answer->assertSee('cannot be read');
    }

    private function file(string $content = '0123456789'): ExmentFile
    {
        return ExmentFile::storeAs(FileType::CUSTOM_VALUE_DOCUMENT, $content, 'documents', 'a.txt');
    }

    private function assertOnlyTheNumber(string $url, string $said): void
    {
        $this->logged = [];
        $answer = $this->get($url);
        $this->assertSame([500, ''], [$answer->getStatusCode(), $answer->getContent()]);
        $this->assertStringContainsString($said, implode("\n", $this->logged), 'the reason is in the log');
    }

    public function testAFileThatCannotBeRead(): void
    {
        $file = $this->file();
        $this->storage(true);
        $this->assertOnlyTheNumber(admin_url("files/{$file->uuid}"), 'cannot be read');
        $this->assertOnlyTheNumber(admin_url('files/documents/' . $file->local_filename), 'cannot be read');
        System::query()->updateOrCreate(['system_name' => 'site_favicon'], ['system_value' => $file->path]);
        $this->assertOnlyTheNumber(admin_url('favicon'), 'cannot be read');

        // a script gets its JSON, as before
        $answer = $this->get(admin_url("files/{$file->uuid}"), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $this->assertSame(500, $answer->getStatusCode());
        $this->assertNotNull($answer->json('message'));
        // and so does the API
        $this->assertSame(500, $this->getJson(admin_url("webapi/files/{$file->uuid}"))->getStatusCode());
    }

    /** An error before the storage is asked: what a cache holds is not what the class expects. */
    public function testAnErrorOnTheWayToTheFile(): void
    {
        $file = $this->file();
        ExmentFile::retrieved(function () {
            throw new \TypeError('a model that is not whole');
        });
        try {
            $this->assertOnlyTheNumber(admin_url("files/{$file->uuid}"), 'a model that is not whole');
        } finally {
            ExmentFile::flushEventListeners();
            ExmentFile::clearBootedModels();
        }
    }

    public function testTheOtherAnswersStay(): void
    {
        $file = $this->file();
        $whole = $this->get(admin_url("files/{$file->uuid}"))->assertOk();
        $this->assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $whole->baseResponse);

        // a part of it
        $part = $this->get(admin_url("files/{$file->uuid}"), ['Range' => 'bytes=2-4'])->assertStatus(206);
        $this->assertSame('bytes 2-4/10', $part->headers->get('Content-Range'));

        // not there: no row, or no file
        $this->get(admin_url('files/' . make_uuid()))->assertNotFound();
        Storage::disk(strval(config('admin.upload.disk')))->delete($file->path);
        $this->assertSame('', $this->get(admin_url("files/{$file->uuid}"))->assertNotFound()->getContent());
    }

    public function testAFileOfARecordThePersonMayNotSeeIsRefused(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2), 'admin');
        $table = \Exceedone\Exment\Model\CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NO_PERMISSION);
        $this->assertNotNull($table);
        $file = $this->file();
        $file->parent_type = $table->table_name;
        $file->parent_id = \DB::table(getDBTableName($table))->min('id') ?? 1;
        $file->save();
        $this->assertSame('', $this->get(admin_url("files/{$file->uuid}"))->assertForbidden()->getContent());
    }

    /**
     * Every address of the controllers of files is an entrance that sends a file (ErrorController::FILE_ACTIONS), a page,
     * or an answer for a script. A new one is not in either list: it is added to the one it belongs to.
     */
    public function testNoEntranceIsForgotten(): void
    {
        $others = [
            // the API answers in JSON, an error too
            FileController::class => ['downloadApi', 'downloadTableApi'],
            FileServerController::class => ['index', 'create', 'picker', 'folder', 'settings', 'trash', 'uploadStatus', 'folderTree', 'showNode', 'info', 'editText', 'path', 'audit', 'approvals', 'search', 'dataLookup'],
            FileShareController::class => ['show'],
        ];
        $seen = [];
        foreach (\Illuminate\Support\Facades\Route::getRoutes()->getRoutes() as $route) {
            [$controller, $method] = array_pad(explode('@', ltrim($route->getActionName(), '\\')), 2, '');
            foreach ($others as $class => $methods) {
                if (!in_array('GET', $route->methods(), true) || !is_a($controller, $class, true)) {
                    continue;
                }
                $file = in_array($method, ErrorController::FILE_ACTIONS[$class], true);
                $this->assertTrue($file xor in_array($method, $methods, true), "{$route->uri()} ($controller@$method): a file (ErrorController::FILE_ACTIONS) or not (this test)?");
                $seen[$class][$method] = $file;
            }
        }
        foreach (['download', 'downloadTable', 'downloadTempFile', 'downloadFavicon'] as $method) {
            $this->assertTrue($seen[FileController::class][$method] ?? false, $method);
        }
        $this->assertTrue($seen[FileServerController::class]['thumbnail'] ?? false);
        $this->assertTrue($seen[FileShareController::class]['content'] ?? false);
    }

    /** Which requests and which errors: by the route, so every entrance that sends a file is here. */
    public function testWhichErrors(): void
    {
        $error = new \RuntimeException('x');
        $errors = [
            'a file' => [FileController::class, 'download', $error, true],
            'a thumbnail' => [FileServerController::class, 'thumbnail', $error, true],
            'a zip' => [FileServerController::class, 'downloadZip', $error, true],
            'a shared file' => [FileShareController::class, 'download', $error, true],
            'a page of the file server' => [FileServerController::class, 'folder', $error, false],
            'the delete of a file' => [FileController::class, 'delete', $error, false],
            'a refusal (403)' => [FileController::class, 'download', new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(), false],
            'not found (404)' => [FileController::class, 'download', new \Illuminate\Database\Eloquent\ModelNotFoundException(), false],
            'a login' => [FileController::class, 'download', new \Illuminate\Auth\AuthenticationException(), false],
            'a redirect' => [FileController::class, 'download', new \Illuminate\Http\Exceptions\HttpResponseException(redirect('/')), false],
        ];
        foreach ($errors as $what => [$class, $method, $error, $expected]) {
            $this->assertTrue(method_exists($class, $method), $what);
            $request = \Illuminate\Http\Request::create('/');
            $request->setRouteResolver(fn () => (new \Illuminate\Routing\Route('GET', '/', ['uses' => "$class@$method", 'controller' => "$class@$method"])));
            $this->assertSame($expected, ErrorController::isOfAFile($request, $error), $what);
        }
    }
}
