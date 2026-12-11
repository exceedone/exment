<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Controllers\FileServerDavController;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\FileAuditLog;
use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FilePermission;
use Exceedone\Exment\Model\FileWorkspace;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\FileServer\Access;
use Exceedone\Exment\Services\FileServer\Level;
use Exceedone\Exment\Services\FileServer\Library;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

/**
 * The file server in WebDAV (ISS02981) with an app password. Part 1 reads (PROPFIND, GET): the
 * features, Basic authentication with a key of WebDAV only (not the API keys, not on the API), the
 * levels of Access (a workspace not given is not there), the files the user may only view are not
 * given, Depth: infinity as one level, the audit log, too many failures. Part 2 writes (PUT, MKCOL,
 * MOVE, COPY, DELETE) through Library: the levels, the trash, the space, the audit log. Part 3 locks
 * (LOCK, UNLOCK) on the check out: the others cannot write a file locked, here or on the screens; the
 * saves of one lock are one version; a new name locked, then written, is one version.
 */
class FileServerDavTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<int, string> */
    protected array $locals = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(Define::DISKNAME_ADMIN);
        config(['exment.throttle' => false]);
        // the test requests are plain http (https only is tested by itself)
        config(['exment.file_server_dav_allow_http' => true]);
        $this->turn(true);
        RateLimiter::clear('dav-fail:' . UserApiKeys::siteHash() . ':' . \Exceedone\Exment\Services\IpAddress::limiterKey('127.0.0.1'));
    }

    protected function tearDown(): void
    {
        foreach ($this->locals as $local) {
            @unlink($local);
        }
        \Exceedone\Exment\Services\FileServer\Dav\DavAddress::$installed = null;
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function turn(bool $dav, bool $fileServer = true): void
    {
        System::features([Features::FILE_SERVER => ['enabled' => $fileServer], Features::FILE_SERVER_DAV => ['enabled' => $dav]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function login(string $id): LoginUser
    {
        return LoginUser::findOrFail($id);
    }

    protected function library(string $id, bool $admin): Library
    {
        return new Library(new Access(intval($this->login($id)->base_user_id), $admin));
    }

    protected function local(string $content): string
    {
        $path = Library::tempPath('dav_');
        file_put_contents($path, $content);
        $this->locals[] = $path;
        return $path;
    }

    /**
     * A workspace of the admin: a folder "Docs" with "報告書.txt", and "readme.txt" at the top.
     *
     * @return array{0: FileWorkspace, 1: \Exceedone\Exment\Model\FileNode}
     */
    protected function tree(string $name = 'Dav Team'): array
    {
        $admin = $this->library(TestDefine::TESTDATA_USER_LOGINID_ADMIN, true);
        $ws = $admin->createWorkspace(['name' => $name, 'trash_days' => 30, 'version_limit' => 3]);
        $folder = $admin->createFolder($ws, null, 'Docs');
        $file = $admin->storeNewFile($ws, $folder, '報告書.txt', $this->local('the report'), null, false);
        $admin->storeNewFile($ws, null, 'readme.txt', $this->local('read me'), null, false);
        return [$ws, $file];
    }

    /**
     * An app password of WebDAV of a user, and the name to sign in with.
     *
     * @param array<int, string>|null $scopes
     * @return array{0: string, 1: string}
     */
    protected function password(string $id, ?array $scopes = null): array
    {
        $login = $this->login($id);
        $userId = intval($login->base_user_id);
        [, $plain] = UserApiKeys::create($userId, 'PC of the test', $scopes ?? [UserApiKeys::DAV_SCOPE], null, null, Carbon::now()->addDays(30), null, $userId, intval($login->id));
        return [strval($login->base_user->getValue('email')), $plain];
    }

    /**
     * @param array{0: string, 1: string}|null $credentials
     * @param array<string, string> $headers
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function dav(string $method, string $path, ?array $credentials, array $headers = [], string $body = '')
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        if (isset($credentials)) {
            $server['PHP_AUTH_USER'] = $credentials[0];
            $server['PHP_AUTH_PW'] = $credentials[1];
            $server['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode($credentials[0] . ':' . $credentials[1]);
        }
        return $this->call($method, FileServerDavController::baseUri() . ltrim($path, '/'), [], [], [], $server, $body);
    }

    /**
     * @param array{0: string, 1: string}|null $credentials
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function propfind(string $path, ?array $credentials, string $depth = '1')
    {
        return $this->dav('PROPFIND', $path, $credentials, ['Depth' => $depth, 'Content-Type' => 'application/xml'],
            '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:displayname/><d:getcontentlength/><d:resourcetype/></d:prop></d:propfind>');
    }

    /**
     * The bytes of a file now (read again each time).
     *
     * @phpstan-impure
     * @param array{0: string, 1: string} $credentials
     */
    protected function fetched(string $path, array $credentials): string
    {
        return strval($this->dav('GET', $path, $credentials)->streamedContent());
    }

    public function testListAndOpenWithAnAppPassword(): void
    {
        [$ws, $file] = $this->tree();
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);

        // the top: the workspaces
        $top = $this->propfind('', $me);
        $top->assertStatus(207);
        $this->assertStringContainsString(rawurlencode('Dav Team'), (string) $top->getContent());

        // a workspace: its folder and file
        $list = (string) $this->propfind(rawurlencode('Dav Team') . '/', $me)->assertStatus(207)->getContent();
        $this->assertStringContainsString('Docs', $list);
        $this->assertStringContainsString('readme.txt', $list);

        // a folder: the Japanese name
        $docs = (string) $this->propfind(rawurlencode('Dav Team') . '/Docs/', $me)->assertStatus(207)->getContent();
        $this->assertStringContainsStringIgnoringCase(rawurlencode('報告書.txt'), $docs);

        // open a file: its bytes, written in the audit log with the way and the name of the password
        $get = $this->dav('GET', rawurlencode('Dav Team') . '/Docs/' . rawurlencode('報告書.txt'), $me);
        $get->assertStatus(200);
        $this->assertSame('the report', $get->streamedContent());
        /** @var FileAuditLog|null $audit */
        $audit = FileAuditLog::query()->where('node_id', $file->id)->where('action', 'download')->orderByDesc('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame(['version' => 1, 'via' => 'dav', 'device' => 'PC of the test'], json_decode(strval($audit->detail), true));

        // not there
        $this->dav('GET', rawurlencode('Dav Team') . '/nothing.txt', $me)->assertStatus(404);
        // the whole tree in one request: only one level (Sabre takes "infinity" as 1)
        $deep = (string) $this->propfind(rawurlencode('Dav Team') . '/', $me, 'infinity')->assertStatus(207)->getContent();
        $this->assertStringContainsString('Docs', $deep);
        $this->assertStringNotContainsStringIgnoringCase(rawurlencode('報告書.txt'), $deep);
    }

    public function testWriteThroughTheLibrary(): void
    {
        [$ws, $report] = $this->tree();
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $top = rawurlencode('Dav Team');
        $find = fn (string $name) => FileNode::query()->where('workspace_id', $ws->id)->where('name', $name)->whereNull('trashed_at')->first();

        // a new file: kept as on the screens, written in the audit log with the WebDAV way
        $this->dav('PUT', $top . '/Docs/' . rawurlencode('見積.txt'), $me, [], 'an estimate')->assertStatus(201);
        $new = $find('見積.txt');
        $this->assertNotNull($new);
        $this->assertSame('an estimate', $this->dav('GET', $top . '/Docs/' . rawurlencode('見積.txt'), $me)->streamedContent());
        /** @var FileAuditLog|null $audit */
        $audit = FileAuditLog::query()->where('node_id', $new->id)->where('action', 'upload')->first();
        $this->assertNotNull($audit);
        $this->assertSame(['size' => 11, 'via' => 'dav', 'device' => 'PC of the test'], json_decode(strval($audit->detail), true));

        // over a file: a new version
        $this->dav('PUT', $top . '/Docs/' . rawurlencode('報告書.txt'), $me, [], 'the report, 2')->assertStatus(204);
        $report->refresh();
        $this->assertSame(2, intval(optional($report->current_version)->version_no));
        $this->assertSame('the report, 2', $this->dav('GET', $top . '/Docs/' . rawurlencode('報告書.txt'), $me)->streamedContent());

        // a folder; the same name again is refused
        $this->dav('MKCOL', $top . '/' . rawurlencode('New folder'), $me)->assertStatus(201);
        $folder = $find('New folder');
        $this->assertNotNull($folder);
        $this->assertTrue($folder->isFolder());
        $this->dav('MKCOL', $top . '/' . rawurlencode('New folder'), $me)->assertStatus(405);

        // rename in its folder, and move with a new name into another folder
        $readme = $find('readme.txt');
        $this->dav('MOVE', $top . '/readme.txt', $me, ['Destination' => FileServerDavController::baseUri() . $top . '/README.md'])->assertStatus(201);
        $this->assertSame('README.md', $readme->refresh()->name);
        $this->dav('MOVE', $top . '/README.md', $me, ['Destination' => FileServerDavController::baseUri() . $top . '/' . rawurlencode('New folder') . '/notes.md'])->assertStatus(201);
        $readme->refresh();
        $this->assertSame('notes.md', $readme->name);
        $this->assertSame($folder->id, $readme->parent_id);
        $this->assertSame(1, FileAuditLog::query()->where('node_id', $readme->id)->where('action', 'move')->count());

        // a copy: a new file with its own name
        $this->dav('COPY', $top . '/' . rawurlencode('New folder') . '/notes.md', $me, ['Destination' => FileServerDavController::baseUri() . $top . '/copy.md'])->assertStatus(201);
        $copy = $find('copy.md');
        $this->assertNotNull($copy);
        $this->assertNull($copy->parent_id);
        $this->assertSame('read me', $this->dav('GET', $top . '/copy.md', $me)->streamedContent());

        // remove: into the trash (not removed for good)
        $this->dav('DELETE', $top . '/copy.md', $me)->assertStatus(204);
        $this->assertNotNull(FileNode::query()->whereKey($copy->id)->value('trashed_at'));
        $this->dav('DELETE', $top . '/' . rawurlencode('New folder'), $me)->assertStatus(204);
        $this->assertNotNull(FileNode::query()->whereKey($readme->id)->value('trashed_at'));

        // the files a computer writes for itself: taken and not kept
        $this->dav('PUT', $top . '/._report.txt', $me, [], 'mac')->assertStatus(201);
        $this->dav('PUT', $top . '/.DS_Store', $me, [], 'mac')->assertStatus(201);
        $this->assertNull($find('._report.txt'));
        $this->assertNull($find('.DS_Store'));

        // a workspace is neither removed nor renamed
        $this->dav('DELETE', $top, $me)->assertStatus(403);
        $this->dav('MOVE', $top, $me, ['Destination' => FileServerDavController::baseUri() . 'Renamed'])->assertStatus(403);
        $this->assertNotNull(FileWorkspace::query()->find($ws->id));
    }

    public function testWritesFollowTheLevels(): void
    {
        [$ws] = $this->tree();
        $this->tree('Other');
        $user1Id = intval($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id);
        $permission = FilePermission::create(['workspace_id' => $ws->id, 'node_id' => null, 'target_type' => FilePermission::TARGET_USER,
            'target_id' => $user1Id, 'level' => Level::VIEW]);
        $user1 = $this->password(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $top = rawurlencode('Dav Team');

        // to view: nothing changes
        $this->dav('PUT', $top . '/new.txt', $user1, [], 'new')->assertStatus(403);
        $this->dav('PUT', $top . '/readme.txt', $user1, [], 'changed')->assertStatus(403);
        $this->dav('MKCOL', $top . '/Mine', $user1)->assertStatus(403);
        $this->dav('DELETE', $top . '/readme.txt', $user1)->assertStatus(403);
        $this->dav('MOVE', $top . '/readme.txt', $user1, ['Destination' => FileServerDavController::baseUri() . $top . '/moved.txt'])->assertStatus(403);
        $this->assertSame('read me', $this->fetched($top . '/readme.txt', $me));

        // to add: new files and folders, not a change of the files of others
        $permission->level = Level::UPLOAD;
        $permission->save();
        $this->dav('PUT', $top . '/new.txt', $user1, [], 'new')->assertStatus(201);
        $this->dav('MKCOL', $top . '/Mine', $user1)->assertStatus(201);
        $this->dav('PUT', $top . '/readme.txt', $user1, [], 'changed')->assertStatus(403);
        $this->dav('DELETE', $top . '/readme.txt', $user1)->assertStatus(403);
        $this->assertSame('read me', $this->fetched($top . '/readme.txt', $me));

        // between two workspaces: refused (as on the screens)
        $this->dav('MOVE', $top . '/readme.txt', $me, ['Destination' => FileServerDavController::baseUri() . 'Other/readme2.txt'])->assertStatus(403);
        $this->dav('COPY', $top . '/readme.txt', $me, ['Destination' => FileServerDavController::baseUri() . 'Other/readme2.txt'])->assertStatus(403);

        // the space of the workspace (507) and the size of one file (413)
        $ws->quota_bytes = intval($ws->usedBytes()) + 5;
        $ws->save();
        $this->dav('PUT', $top . '/big.txt', $me, [], 'more than five')->assertStatus(507);
        $ws->quota_bytes = null;
        $ws->save();
        config(['exment.file_server_max_file_size' => 4]);
        $this->dav('PUT', $top . '/big.txt', $me, [], 'more than four')->assertStatus(413);
        $this->assertNull(FileNode::query()->where('workspace_id', $ws->id)->where('name', 'big.txt')->first());
    }

    /**
     * @param array{0: string, 1: string} $credentials
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function lock(string $path, array $credentials)
    {
        return $this->dav('LOCK', $path, $credentials, ['Content-Type' => 'application/xml', 'Timeout' => 'Second-600', 'Depth' => '0'],
            '<?xml version="1.0" encoding="utf-8"?><d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope><d:locktype><d:write/></d:locktype><d:owner>the test</d:owner></d:lockinfo>');
    }

    public function testLocksForTheClientsThatEdit(): void
    {
        [$ws] = $this->tree();
        FilePermission::create(['workspace_id' => $ws->id, 'node_id' => null, 'target_type' => FilePermission::TARGET_USER,
            'target_id' => intval($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id), 'level' => Level::EDIT]);
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user1 = $this->password(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $top = rawurlencode('Dav Team');

        // the server says it locks (class 2)
        $options = $this->dav('OPTIONS', $top . '/', $me)->assertStatus(200);
        $this->assertStringContainsString('2', strval($options->headers->get('DAV')));

        /** @var FileNode $readme */
        $readme = FileNode::query()->where('workspace_id', $ws->id)->where('name', 'readme.txt')->firstOrFail();
        $adminId = intval($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id);

        // locked by one: checked out (the screens see who edits it), the others cannot write it
        $locked = $this->lock($top . '/readme.txt', $me)->assertStatus(200);
        $token = strval($locked->headers->get('Lock-Token'));
        $this->assertStringStartsWith('<opaquelocktoken:', $token);
        $this->assertSame($adminId, intval($readme->refresh()->checked_out_user_id));
        $this->dav('PUT', $top . '/readme.txt', $user1, [], 'by user1')->assertStatus(423);
        $this->dav('DELETE', $top . '/readme.txt', $user1)->assertStatus(423);
        // nor on the screens
        try {
            $this->library(TestDefine::TESTDATA_USER_LOGINID_USER1, false)->checkout($ws, $readme->refresh());
            $this->fail('a file locked in WebDAV was checked out by another user');
        } catch (\Exceedone\Exment\Services\FileServer\FileServerException $e) {
            $this->assertSame(423, $e->status());
        }

        // its owner saves with the token: the saves of one lock are one version
        $this->dav('PUT', $top . '/readme.txt', $me, ['If' => '(' . $token . ')'], 'by the owner')->assertStatus(204);
        $this->dav('PUT', $top . '/readme.txt', $me, ['If' => '(' . $token . ')'], 'by the owner, saved again')->assertStatus(204);
        $this->dav('PUT', $top . '/readme.txt', $me, ['If' => '(' . $token . ')'], 'by the owner, the last')->assertStatus(204);
        $this->assertSame(2, $readme->versions()->count());
        $this->assertSame(2, intval(optional($readme->refresh()->current_version)->version_no));
        $this->assertSame('by the owner, the last', $this->fetched($top . '/readme.txt', $me));

        // UNLOCK: the check out released; the others write again
        $this->dav('UNLOCK', $top . '/readme.txt', $me, ['Lock-Token' => $token])->assertStatus(204);
        $this->assertNull($readme->refresh()->checked_out_user_id);
        $this->assertSame(0, \DB::table('file_dav_locks')->count());
        $this->dav('PUT', $top . '/readme.txt', $user1, [], 'by user1')->assertStatus(204);
        $this->assertSame(3, $readme->versions()->count());

        // a file checked out on the screens by another user: not locked
        $this->library(TestDefine::TESTDATA_USER_LOGINID_USER1, false)->checkout($ws, $readme->refresh());
        $this->lock($top . '/readme.txt', $me)->assertStatus(423);
        $this->library(TestDefine::TESTDATA_USER_LOGINID_USER1, false)->checkin($ws, $readme->refresh());

        // a lock that ended (its timeout): removed, with the check out it made
        $this->lock($top . '/readme.txt', $me)->assertStatus(200);
        $this->assertSame($adminId, intval($readme->refresh()->checked_out_user_id));
        \DB::table('file_dav_locks')->update(['created' => time() - 7200]);
        $this->assertSame(1, \Exceedone\Exment\Services\FileServer\Dav\DavLocks::removeExpired());
        $this->assertNull($readme->refresh()->checked_out_user_id);

        // a lock of a new name (the Windows Explorer, Office): an empty file, and its bytes are its first version
        $new = $this->lock($top . '/' . rawurlencode('新規.docx'), $me)->assertStatus(201);
        $newToken = strval($new->headers->get('Lock-Token'));
        $this->dav('PUT', $top . '/' . rawurlencode('新規.docx'), $me, ['If' => '(' . $newToken . ')'], 'the document')->assertStatus(204);
        /** @var FileNode $made */
        $made = FileNode::query()->where('workspace_id', $ws->id)->where('name', '新規.docx')->firstOrFail();
        $this->assertSame(1, $made->versions()->count());
        $this->assertSame(1, intval(optional($made->current_version)->version_no));
        $this->assertSame('the document', $this->fetched($top . '/' . rawurlencode('新規.docx'), $me));
        // saved again in the same lock: still one version; after the lock, a new one
        $this->dav('PUT', $top . '/' . rawurlencode('新規.docx'), $me, ['If' => '(' . $newToken . ')'], 'the document, saved again')->assertStatus(204);
        $this->assertSame(1, $made->versions()->count());
        $this->dav('UNLOCK', $top . '/' . rawurlencode('新規.docx'), $me, ['Lock-Token' => $newToken])->assertStatus(204);
        $this->dav('PUT', $top . '/' . rawurlencode('新規.docx'), $me, [], 'the document, 2')->assertStatus(204);
        $this->assertSame(2, $made->versions()->count());

        // the properties the Windows Explorer sets after a copy: taken
        $patch = $this->dav('PROPPATCH', $top . '/readme.txt', $me, ['Content-Type' => 'application/xml'],
            '<?xml version="1.0" encoding="utf-8"?><d:propertyupdate xmlns:d="DAV:" xmlns:z="urn:schemas-microsoft-com:"><d:set><d:prop>'
            . '<z:Win32LastModifiedTime>Mon, 30 Nov 2026 10:00:00 GMT</z:Win32LastModifiedTime><z:Win32FileAttributes>00000020</z:Win32FileAttributes>'
            . '</d:prop></d:set></d:propertyupdate>');
        $patch->assertStatus(207);
        $this->assertStringContainsString('200 OK', (string) $patch->getContent());
        $this->assertStringNotContainsString('403', (string) $patch->getContent());
    }

    public function testAPartOfAFile(): void
    {
        $this->tree();
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $file = rawurlencode('Dav Team') . '/Docs/' . rawurlencode('報告書.txt');

        // Range: only those bytes (a video, a large file resumed), not the rest of the file
        $part = $this->dav('GET', $file, $me, ['Range' => 'bytes=4-9']);
        $part->assertStatus(206);
        $this->assertSame('report', $part->streamedContent());
        $this->assertSame('bytes 4-9/10', strval($part->headers->get('Content-Range')));
        $this->assertSame('6', strval($part->headers->get('Content-Length')));
        // from an offset to the end, and the end only
        $this->assertSame('report', $this->dav('GET', $file, $me, ['Range' => 'bytes=4-'])->streamedContent());
        $this->assertSame('ort', $this->dav('GET', $file, $me, ['Range' => 'bytes=-3'])->streamedContent());
        // past the end: 416
        $this->dav('GET', $file, $me, ['Range' => 'bytes=20-30'])->assertStatus(416);
        // the whole file
        $whole = $this->dav('GET', $file, $me);
        $whole->assertStatus(200);
        $this->assertSame('the report', $whole->streamedContent());
        // OPTIONS says the server takes parts
        $this->assertSame('bytes', strval($this->dav('OPTIONS', $file, $me)->assertStatus(200)->headers->get('Accept-Ranges')));
    }

    public function testTheLevelsOfTheFileServer(): void
    {
        [$ws] = $this->tree();
        [$other] = $this->tree('Not yours');
        // user1 views "Dav Team" and may not download its files (download_level: edit)
        FilePermission::create(['workspace_id' => $ws->id, 'node_id' => null, 'target_type' => FilePermission::TARGET_USER,
            'target_id' => intval($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id), 'level' => Level::VIEW]);
        $ws->download_level = Level::EDIT;
        $ws->save();
        $user1 = $this->password(TestDefine::TESTDATA_USER_LOGINID_USER1);

        $top = (string) $this->propfind('', $user1)->assertStatus(207)->getContent();
        $this->assertStringContainsString(rawurlencode('Dav Team'), $top);
        // a workspace not given: not there (not 403: it does not say it exists)
        $this->assertStringNotContainsString(rawurlencode('Not yours'), $top);
        $this->propfind(rawurlencode('Not yours') . '/', $user1)->assertStatus(404);
        // the files the user may only view (ViewOnly): not given
        $list = (string) $this->propfind(rawurlencode('Dav Team') . '/', $user1)->assertStatus(207)->getContent();
        $this->assertStringContainsString('Docs', $list);
        $this->assertStringNotContainsString('readme.txt', $list);
        $this->dav('GET', rawurlencode('Dav Team') . '/readme.txt', $user1)->assertStatus(404);
    }

    public function testSignInOnlyWithAnAppPasswordOfWebDav(): void
    {
        $this->tree();
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);

        // no password: asked for one
        $none = $this->propfind('', null);
        $none->assertStatus(401);
        $this->assertStringContainsString('Basic realm="Exment"', strval($none->headers->get('WWW-Authenticate')));
        // a wrong one, another name, the password of the screens, a key of the API
        $this->propfind('', [$me[0], $me[1] . 'x'])->assertStatus(401);
        $this->propfind('', [strval($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user->getValue('email')), $me[1]])->assertStatus(401);
        $this->propfind('', [$me[0], 'adminadmin'])->assertStatus(401);
        $api = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN, UserApiKeys::readOnlyScopes());
        $this->propfind('', $api)->assertStatus(401);
        // the code of the user works as the name too
        $code = strval($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user->getValue('user_code'));
        $this->propfind('', [$code, $me[1]])->assertStatus(207);

        // an app password of WebDAV is not a key of the API
        System::features([Features::API_KEYS => ['enabled' => true, 'role_groups' => null], Features::FILE_SERVER => ['enabled' => true], Features::FILE_SERVER_DAV => ['enabled' => true]]);
        System::clearCache();
        Features::reset();
        $apiAnswer = $this->withHeaders(['Authorization' => 'Bearer ' . $me[1], 'X-Requested-With' => 'XMLHttpRequest'])->get(exment_api_url('api/me'));
        $this->assertContains($apiAnswer->getStatusCode(), [401, 403]);
        $this->flushHeaders();

        // a key of WebDAV is only that scope
        $this->expectException(\InvalidArgumentException::class);
        $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN, [UserApiKeys::DAV_SCOPE, 'me']);
    }

    public function testOnlyWhileTheFeaturesAreOnAndTooManyFailures(): void
    {
        $this->tree();
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->turn(false);
        $this->propfind('', $me)->assertStatus(404);
        $this->turn(true, false);
        $this->propfind('', $me)->assertStatus(404);
        $this->turn(true);
        $this->propfind('', $me)->assertStatus(207);

        for ($i = 0; $i < FileServerDavController::FAILURES; $i++) {
            $this->propfind('', [$me[0], 'exk_wrong' . $i])->assertStatus(401);
        }
        $this->propfind('', $me)->assertStatus(429);
    }

    public function testHttpsOnly(): void
    {
        $this->tree();
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        config(['exment.file_server_dav_allow_http' => false]);
        // plain http: refused before the sign-in is read
        $this->propfind('', $me)->assertStatus(403);
        // https: as before
        $server = ['HTTPS' => 'on', 'HTTP_DEPTH' => '1', 'PHP_AUTH_USER' => $me[0], 'PHP_AUTH_PW' => $me[1],
            'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($me[0] . ':' . $me[1])];
        $this->call('PROPFIND', 'https://localhost' . FileServerDavController::baseUri(), [], [], [], $server)->assertStatus(207);
    }

    public function testTheAddressOfAFolder(): void
    {
        [$ws, $file] = $this->tree('Dav Team');
        $admin = $this->library(TestDefine::TESTDATA_USER_LOGINID_ADMIN, true);
        $folder = FileNode::findOrFail($file->parent_id);
        $sub = $admin->createFolder($ws, $folder, '見積 案 #1');

        $base = rtrim(url(FileServerDavController::baseUri()), "/") . "/";
        $this->assertSame($base . 'Dav%20Team/', \Exceedone\Exment\Services\FileServer\Dav\DavAddress::of($admin, $ws));
        // spaces, Japanese and "#" encoded in the address
        $address = \Exceedone\Exment\Services\FileServer\Dav\DavAddress::of($admin, $ws, $sub);
        $this->assertSame($base . 'Dav%20Team/Docs/' . rawurlencode('見積 案 #1') . '/', $address);

        // the address is one the tree answers
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->propfind(substr(strval($address), strlen($base)), $me)->assertStatus(207);

        // the folder page shows it while WebDAV is on
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_urls('file_server', 'Dav Team'))->getContent());
        $this->assertStringContainsString('data-fs-copy-link="' . $base . 'Dav%20Team/"', $html);
        // its own words when copied, and the address only (not a link with a name)
        $this->assertStringContainsString('data-fs-copy-plain data-fs-copy-message="' . e(exmtrans('file_server.dav_address_copied')) . '"', $html);
        // and not while it is off, nor over http when http is not allowed
        config(['exment.file_server_dav_allow_http' => false]);
        $this->assertNull(\Exceedone\Exment\Services\FileServer\Dav\DavAddress::of($admin, $ws));
        config(['exment.file_server_dav_allow_http' => true]);
        $this->turn(false);
        $this->assertNull(\Exceedone\Exment\Services\FileServer\Dav\DavAddress::of($admin, $ws));
        $html = strval($this->get(admin_urls('file_server', 'Dav Team'))->getContent());
        $this->assertStringNotContainsString(FileServerDavController::baseUri(), $html);

        $this->turn(true);
        // two workspaces of the same name: as the tree names them (one with its id), each its own, each answers
        $twin = $admin->createWorkspace(['name' => 'Dav Team', 'trash_days' => 30, 'version_limit' => 3]);
        $first = strval(\Exceedone\Exment\Services\FileServer\Dav\DavAddress::of($admin, $ws));
        $second = strval(\Exceedone\Exment\Services\FileServer\Dav\DavAddress::of($admin, $twin));
        $this->assertNotSame($first, $second);
        $this->assertContains($base . rawurlencode('Dav Team (' . $twin->id . ')') . '/', [$first, $second]);
        foreach ([$first, $second] as $address) {
            $this->assertStringStartsWith($base, $address);
            $this->propfind(substr($address, strlen($base)), $me)->assertStatus(207);
        }
    }

    public function testWithoutTheLibraryOfWebDav(): void
    {
        $this->tree('Dav Team');
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        // Exment updated without "composer update": sabre/dav is not there
        \Exceedone\Exment\Services\FileServer\Dav\DavAddress::$installed = false;

        // a client is told, not given a 500
        $response = $this->propfind('', $me);
        $response->assertStatus(503);
        $this->assertSame(exmtrans('file_server.dav_needs_update'), $response->getContent());

        // the folder page: no address, and the system administrators are told
        $this->be($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_urls('file_server', 'Dav Team'))->assertOk()->getContent());
        $this->assertStringNotContainsString(FileServerDavController::baseUri(), $html);
        $this->assertStringContainsString(e(exmtrans('file_server.dav_needs_update')), $html);
        // and with WebDAV off, nothing is said
        $this->turn(false);
        $html = strval($this->get(admin_urls('file_server', 'Dav Team'))->assertOk()->getContent());
        $this->assertStringNotContainsString(e(exmtrans('file_server.dav_needs_update')), $html);
    }

    public function testAFileIsNeverAPageOfTheSite(): void
    {
        [$ws] = $this->tree();
        $admin = $this->library(TestDefine::TESTDATA_USER_LOGINID_ADMIN, true);
        $admin->storeNewFile($ws, null, 'page.html', $this->local('<html><script>alert(1)</script></html>'), null, false);
        $admin->storeNewFile($ws, null, 'logo.svg', $this->local('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), null, false);
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $top = rawurlencode('Dav Team');

        foreach (['page.html', 'logo.svg'] as $name) {
            $get = $this->dav('GET', $top . '/' . $name, $me);
            $get->assertStatus(200);
            $this->assertSame('attachment', $get->headers->get('Content-Disposition'), $name);
            $this->assertSame('nosniff', $get->headers->get('X-Content-Type-Options'), $name);
            $this->assertStringContainsString('sandbox', strval($get->headers->get('Content-Security-Policy')), $name);
        }
        // a text file: as it is (inline), still without script
        $text = $this->dav('GET', $top . '/readme.txt', $me);
        $this->assertNull($text->headers->get('Content-Disposition'));
        $this->assertStringContainsString('sandbox', strval($text->headers->get('Content-Security-Policy')));
        // POST is not a method of WebDAV here
        $this->assertContains($this->dav('POST', $top . '/readme.txt', $me)->getStatusCode(), [404, 405]);
    }

    public function testTheUsersOfTheApiLimitTheAppPasswords(): void
    {
        $this->tree();
        $user1 = $this->password(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->propfind('', $user1)->assertStatus(207);
        // the site lets only the administrator use the API
        $before = System::api_allowed_users();
        System::api_allowed_users([intval($this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id)]);
        System::clearCache();
        try {
            $this->propfind('', $user1)->assertStatus(403);
        } finally {
            System::api_allowed_users($before);
            System::clearCache();
        }
    }

    public function testOnlyWhoHoldsALockReleasesIt(): void
    {
        [$ws] = $this->tree();
        FilePermission::create(['workspace_id' => $ws->id, 'node_id' => null, 'target_type' => FilePermission::TARGET_USER,
            'target_id' => intval($this->login(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id), 'level' => Level::EDIT]);
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user1 = $this->password(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $top = rawurlencode('Dav Team');
        $token = strval($this->lock($top . '/readme.txt', $user1)->assertStatus(200)->headers->get('Lock-Token'));
        $raw = trim($token, '<>');

        // another user does not see its key
        $admin2 = $this->password(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $props = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:lockdiscovery/></d:prop></d:propfind>';
        FilePermission::create(['workspace_id' => $ws->id, 'node_id' => null, 'target_type' => FilePermission::TARGET_USER,
            'target_id' => intval($this->login(TestDefine::TESTDATA_USER_LOGINID_USER2)->base_user_id), 'level' => Level::EDIT]);
        $seen = (string) $this->dav('PROPFIND', $top . '/readme.txt', $admin2, ['Depth' => '0', 'Content-Type' => 'application/xml'], $props)->assertStatus(207)->getContent();
        $this->assertStringNotContainsString($raw, $seen);
        $this->assertStringContainsString('opaquelocktoken:', $seen);
        // its owner sees it
        $own = (string) $this->dav('PROPFIND', $top . '/readme.txt', $user1, ['Depth' => '0', 'Content-Type' => 'application/xml'], $props)->getContent();
        $this->assertStringContainsString($raw, $own);

        // another user who has the key: neither releases it nor makes it longer
        $this->assertContains($this->dav('UNLOCK', $top . '/readme.txt', $admin2, ['Lock-Token' => $token])->getStatusCode(), [403, 409]);
        $this->assertSame(1, \DB::table('file_dav_locks')->count());
        $this->assertContains($this->dav('LOCK', $top . '/readme.txt', $admin2, ['If' => '(' . $token . ')', 'Timeout' => 'Second-600'])->getStatusCode(), [403, 412, 423]);
        // its owner does; a system administrator may too
        $this->dav('LOCK', $top . '/readme.txt', $user1, ['If' => '(' . $token . ')', 'Timeout' => 'Second-600'])->assertStatus(200);
        $this->dav('UNLOCK', $top . '/readme.txt', $me, ['Lock-Token' => $token])->assertStatus(204);
        $this->assertSame(0, \DB::table('file_dav_locks')->count());
    }
}
