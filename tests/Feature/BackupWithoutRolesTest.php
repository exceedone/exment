<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\BackupController;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;

/**
 * The pages of the backup are for the system administrators, with the roles and without them; the commands are as before.
 */
class BackupWithoutRolesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];
    private const NAME = '20200101000000';

    /** @var array<int, string> the backup files before the test */
    private $before = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->before = $this->files();
        Storage::disk(Define::DISKNAME_BACKUP)->put('list/' . self::NAME . '.zip', 'a backup');
    }

    protected function tearDown(): void
    {
        // the files this test made
        Storage::disk(Define::DISKNAME_BACKUP)->delete(array_diff($this->files(), $this->before));
        System::clearCache();
        parent::tearDown();
    }

    /** @return array<int, string> */
    private function files(): array
    {
        return array_values(array_map('strval', Storage::disk(Define::DISKNAME_BACKUP)->files('list')));
    }

    private function login(string $id): void
    {
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $user = LoginUser::find($id);
        $this->assertInstanceOf(LoginUser::class, $user);
        $this->be($user, 'admin');
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> the action => method, path, input */
    private function requests(): array
    {
        $out = [
            'index' => ['get', 'backup', []],
            'importModal' => ['get', 'backup/importModal', []],
            'importModal of a file' => ['get', 'backup/importModal/' . self::NAME, []],
            'download' => ['get', 'backup/download/' . self::NAME, []],
            'postSetting' => ['post', 'backup/setting', ['backup_target' => ['database'], 'backup_history_files' => '7']],
            'save' => ['post', 'backup/save', []],
            'import' => ['post', 'backup/import', ['restore_zipfile' => self::NAME, 'restore_keyword' => Define::RESTORE_CONFIRM_KEYWORD]],
            'restore' => ['post', 'backup/restore', ['file' => self::NAME]],
            'editname' => ['post', 'backup/editname', ['file' => self::NAME, 'filename' => '20200102000000']],
            'delete' => ['delete', 'backup/delete', ['files' => self::NAME]],
        ];
        if (method_exists(BackupController::class, 'log')) {
            $out['log'] = ['get', 'backup/log/backup-' . self::NAME . '.log', []];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $input
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function send(string $method, string $path, array $input): \Illuminate\Testing\TestResponse
    {
        return $this->call(strtoupper($method), admin_url($path), $input, [], [], $this->transformHeadersToServerVars(self::AJAX));
    }

    /** @param array<int, string> $but */
    private function assertEverythingIsRefused(string $who, array $but = []): void
    {
        $history = System::backup_history_files();
        $files = $this->files();
        foreach ($this->requests() as $action => [$method, $path, $input]) {
            if (!in_array($action, $but, true)) {
                $this->assertSame(403, $this->send($method, $path, $input)->getStatusCode(), "$action, $who");
            }
        }
        System::clearRequestSession();
        $this->assertSame($files, $this->files(), 'no file was made, renamed or deleted');
        $this->assertEquals($history, System::backup_history_files(), 'no setting was changed');
    }

    /** Every route of the page is in requests(), and its action checks who asks */
    public function testEveryRouteIsLookedAt(): void
    {
        $actions = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (strpos($route->getActionName(), 'BackupController@') !== false) {
                $actions[] = explode('@', $route->getActionName())[1];
            }
        }
        $actions = array_values(array_unique($actions));
        $this->assertGreaterThanOrEqual(9, count($actions));
        foreach ($actions as $action) {
            $this->assertArrayHasKey($action, $this->requests());
            $method = new \ReflectionMethod(BackupController::class, $action);
            $lines = array_slice(file(strval($method->getFileName())) ?: [], intval($method->getStartLine()) - 1, intval($method->getEndLine()) - intval($method->getStartLine()) + 1);
            $this->assertStringContainsString('static::denyUnlessSystem();', implode('', $lines), $action);
        }
    }

    /** The addresses, as the router has them: also a page that is added later */
    public function testEveryAddressOfTheBackupIsRefused(): void
    {
        System::permission_available(false);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $files = $this->files();
        $prefix = trim(strval(config('admin.route.prefix')), '/');
        $asked = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $path = ltrim(preg_replace('#^' . preg_quote($prefix, '#') . '/?#', '', trim($route->uri(), '/')) ?? '', '/');
            if (strpos($path, 'backup') !== 0) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $address = strval(preg_replace('/\{[^}]+\}/', self::NAME, $path));
                $this->assertSame(403, $this->send($method, $address, [])->getStatusCode(), "$method $path");
                $asked[] = "$method $path";
            }
        }
        $this->assertGreaterThanOrEqual(10, count(array_unique($asked)), implode(', ', $asked));
        $this->assertSame($files, $this->files());
    }

    public function testWithoutTheRolesOnlyASystemAdministrator(): void
    {
        System::permission_available(false);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertEverythingIsRefused('a user');

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertASystemAdministratorCanWork();
    }

    /** With the roles: as before */
    public function testWithTheRolesAsBefore(): void
    {
        System::permission_available(true);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertEverythingIsRefused('a user, with the roles');

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertASystemAdministratorCanWork();
    }

    private function assertASystemAdministratorCanWork(): void
    {
        $page = $this->get(admin_url('backup'));
        $page->assertOk();
        $this->assertStringContainsString(self::NAME, strval($page->getContent()));
        $this->assertSame(200, $this->send('get', 'backup/importModal', [])->getStatusCode());
        // downloadFile() ends the output buffer: one of ours
        $level = ob_get_level();
        ob_start();
        try {
            $file = $this->send('get', 'backup/download/' . self::NAME, []);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $this->assertSame([200, 'a backup'], [$file->getStatusCode(), $file->streamedContent()]);
        // the check of the input comes, not the refusal
        $this->assertFalse($this->send('post', 'backup/restore', [])->json('result'));
        $this->assertFalse($this->send('post', 'backup/import', [])->json('result'));
        $this->assertSame(302, $this->send('post', 'backup/setting', ['backup_target' => ['config'], 'backup_history_files' => '7'])->getStatusCode());
        System::clearRequestSession();
        $this->assertEquals(7, System::backup_history_files());
        // a backup of the settings of the server (a small one)
        $files = $this->files();
        $this->assertTrue(boolval($this->send('post', 'backup/save', [])->json('result')));
        $this->assertCount(count($files) + 1, $this->files());
        $this->assertTrue(boolval($this->send('post', 'backup/editname', ['file' => self::NAME, 'filename' => '20200102000000'])->json('result')));
        $this->assertTrue(boolval($this->send('delete', 'backup/delete', ['files' => '20200102000000'])->json('result')));
        $this->assertNotContains('list/20200102000000.zip', $this->files());
        Storage::disk(Define::DISKNAME_BACKUP)->put('list/' . self::NAME . '.zip', 'a backup');
    }

    /** Nobody is chosen: the page says what to do, and shows no backup */
    public function testWithoutASystemAdministratorThePageSaysWhatToDo(): void
    {
        System::permission_available(false);
        System::system_admin_users([]);
        foreach ([TestDefine::TESTDATA_USER_LOGINID_USER1, TestDefine::TESTDATA_USER_LOGINID_ADMIN] as $id) {
            $this->login($id);
            $page = $this->get(admin_url('backup'));
            $page->assertOk();
            $this->assertStringContainsString(e(strval(exmtrans('backup.message.no_administrator'))), strval($page->getContent()));
            $this->assertStringNotContainsString(self::NAME, strval($page->getContent()));
            $this->assertEverythingIsRefused('nobody is an administrator', ['index']);
        }
    }

    public function testAGuestIsSentToTheLogin(): void
    {
        System::permission_available(false);
        app('auth')->forgetGuards();
        $files = $this->files();
        foreach ($this->requests() as $action => [$method, $path, $input]) {
            $status = $this->send($method, $path, $input)->getStatusCode();
            $this->assertContains($status, [302, 401, 403], $action);
        }
        $this->assertSame($files, $this->files());
    }

    /** The command, and the one of the schedule */
    public function testTheCommandsAreAsBefore(): void
    {
        System::permission_available(false);
        System::system_admin_users([]);
        System::clearRequestSession();
        app('auth')->forgetGuards();
        foreach ([[], ['--schedule' => true]] as $options) {
            $files = $this->files();
            $this->assertSame(0, \Artisan::call('exment:backup', ['--target' => 'config'] + $options), \Artisan::output());
            $this->assertCount(count($files) + 1, $this->files());
            sleep(1); // the name is the time
        }
    }
}
