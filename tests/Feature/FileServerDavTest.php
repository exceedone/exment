<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Controllers\FileServerDavController;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\FileAuditLog;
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
 * The file server in WebDAV, part 1 (ISS02981): read only (PROPFIND, GET) with an app password.
 * The features, Basic authentication with a key of WebDAV only (not the API keys, not on the API),
 * the levels of Access (a workspace not given is not there), the files the user may only view are
 * not given, Depth: infinity as one level, every change refused, the audit log, too many failures.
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
        $this->turn(true);
        RateLimiter::clear('dav-fail:' . UserApiKeys::siteHash() . ':' . \Exceedone\Exment\Services\IpAddress::limiterKey('127.0.0.1'));
    }

    protected function tearDown(): void
    {
        foreach ($this->locals as $local) {
            @unlink($local);
        }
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

    public function testEveryChangeIsRefusedInThisPart(): void
    {
        $this->tree();
        $me = $this->password(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $ws = rawurlencode('Dav Team');
        $this->dav('PUT', $ws . '/new.txt', $me, [], 'new')->assertStatus(403);
        $this->dav('PUT', $ws . '/readme.txt', $me, [], 'changed')->assertStatus(403);
        $this->dav('MKCOL', $ws . '/New folder', $me)->assertStatus(403);
        $this->dav('DELETE', $ws . '/readme.txt', $me)->assertStatus(403);
        $this->dav('MOVE', $ws . '/readme.txt', $me, ['Destination' => FileServerDavController::baseUri() . $ws . '/moved.txt'])->assertStatus(403);
        $this->assertSame('read me', $this->dav('GET', $ws . '/readme.txt', $me)->streamedContent());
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
        $apiAnswer = $this->withHeaders(['Authorization' => 'Bearer ' . $me[1], 'X-Requested-With' => 'XMLHttpRequest'])->get(admin_url('api/me'));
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
}
