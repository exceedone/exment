<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Update\PendingUpdate;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The files were replaced (a zip, composer update) and `php artisan exment:update` is not run:
 * the dashboard tells the system administrators, with a button that runs the update, so that
 * nobody has to run the command on the server. The others see nothing, and cannot run it.
 */
class PendingUpdateButtonTest extends FeatureTestBase
{
    protected string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        \Exceedone\Exment\Services\SystemRequire\Security\SupportedVersionSecurity::$database = null;
        if ($this->dir !== '') {
            array_map('unlink', glob($this->dir . '/*.php') ?: []);
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    /**
     * A migration not run yet, in a path migrate reads (as the files of a new version).
     */
    protected function pendingMigration(): string
    {
        $this->dir = sys_get_temp_dir() . '/exment_pending_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $name = '2999_12_31_000000_exment_pending_update_test';
        file_put_contents($this->dir . "/{$name}.php", "<?php\nreturn new class extends \\Illuminate\\Database\\Migrations\\Migration {\n    public function up(): void {}\n    public function down(): void {}\n};\n");
        app('migrator')->path($this->dir);
        return $name;
    }

    public function testNothingIsWaitingOnAnUpdatedSite(): void
    {
        $this->assertSame([], PendingUpdate::migrations());
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = (string) $this->get(admin_url(''))->getContent();
        $this->assertStringNotContainsString('system/run_update', $html);
    }

    public function testTheAdministratorSeesTheButton(): void
    {
        $name = $this->pendingMigration();
        $this->assertSame([$name], PendingUpdate::migrations());

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = (string) $this->get(admin_url(''))->getContent();
        $this->assertStringContainsString(e(admin_url('system/run_update')), $html);
        $this->assertStringContainsString(e(exmtrans('system.pending_update_button')), $html);
    }

    public function testAUserSeesNoButtonAndCannotRunIt(): void
    {
        $this->pendingMigration();

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $html = (string) $this->get(admin_url(''))->getContent();
        $this->assertStringNotContainsString('system/run_update', $html);

        // as ajax: the page of "no permission" ends the process (exit) for a page request
        $status = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post(admin_url('system/run_update'))->getStatusCode();
        $this->assertNotSame(302, $status, 'not run (it redirects to the dashboard when run)');
        $this->assertGreaterThanOrEqual(400, $status, 'refused for a user');
        $this->assertNotSame([], PendingUpdate::migrations(), 'still waiting: nothing was run');
    }

    /**
     * A site that does not use the roles: everybody who logs in counts as a system administrator, so no button and
     * the address refuses (403 with the reason); nothing is run. The notice that an update is waiting stays.
     */
    public function testNotFromTheScreenOnASiteWithoutRoles(): void
    {
        $this->pendingMigration();
        System::permission_available(false);
        System::clearRequestSession();
        try {
            foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER2] as $id) {
                $this->be(LoginUser::findOrFail($id));
                $html = (string) $this->get(admin_url(''))->getContent();
                $this->assertStringNotContainsString('system/run_update', $html, "no button ($id)");
                $this->assertStringContainsString(e(exmtrans('system.pending_update_no_roles')), $html, "the reason instead ($id)");

                $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post(admin_url('system/run_update'));
                $this->assertSame(403, $response->getStatusCode(), "refused ($id)");
                $reason = strval(exmtrans('system.pending_update_no_roles'));
                $content = (string) $response->getContent();
                $this->assertTrue(str_contains($content, $reason) || str_contains($content, substr(strval(json_encode($reason)), 1, -1)), "with the reason ($id): $content");
                $this->assertNotSame([], PendingUpdate::migrations(), 'still waiting: nothing was run');
            }
        } finally {
            System::permission_available(true);
            System::clearRequestSession();
        }
    }

    public function testOffWhereSomeoneElseRunsTheUpdates(): void
    {
        // a hosting service runs the updates of its sites: no button, and the address answers 404
        config(['exment.pending_update_button' => false]);
        $this->pendingMigration();

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = (string) $this->get(admin_url(''))->getContent();
        $this->assertStringNotContainsString('system/run_update', $html);

        $status = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post(admin_url('system/run_update'))->getStatusCode();
        $this->assertSame(404, $status);
        $this->assertNotSame([], PendingUpdate::migrations(), 'still waiting: nothing was run');
    }

    /**
     * After the update, one message tells that it is done and names the backup taken first. A
     * success (or an error), not an info or a warning: the dashboard writes its own notices as
     * those (new features, a new version), and a page shows one message of each kind.
     */
    public function testTheBackupTakenIsNamedInTheMessageOfTheUpdate(): void
    {
        [$kind, $title, $message] = PendingUpdate::report(['ok' => true, 'backup' => 'taken', 'backup_name' => 'before-update-20991231235959', 'backup_note' => null]);
        $this->assertSame('success', $kind);
        $this->assertSame(strval(exmtrans('system.pending_update_done')), $title);
        $this->assertStringContainsString('before-update-20991231235959', $message);

        // on the dashboard, with the notices the dashboard writes itself
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        admin_success($title, $message);
        admin_info('a notice of the dashboard', 'as the one of the new features');
        $html = (string) $this->get(admin_url(''))->getContent();
        $this->assertStringContainsString('before-update-20991231235959', $html);
        $this->assertStringContainsString(e($title), $html);
    }

    public function testTheMessageOfTheUpdateInTheOtherCases(): void
    {
        // no backup could be made on this server: done, and why there is no backup
        [$kind, , $message] = PendingUpdate::report(['ok' => true, 'backup' => 'skipped', 'backup_name' => null, 'backup_note' => 'mysqldump is not there']);
        $this->assertSame('success', $kind);
        $this->assertStringContainsString('mysqldump is not there', $message);

        // the update failed after the backup: the error names the backup to go back with
        [$kind, , $message] = PendingUpdate::report(['ok' => false, 'backup' => 'taken', 'backup_name' => 'before-update-20991231235959', 'backup_note' => null]);
        $this->assertSame('error', $kind);
        $this->assertStringContainsString(strval(exmtrans('system.pending_update_failed')), $message);
        $this->assertStringContainsString('before-update-20991231235959', $message);

        // the backup failed: nothing was updated
        [$kind, , $message] = PendingUpdate::report(['ok' => false, 'backup' => 'failed', 'backup_name' => null, 'backup_note' => 'no space']);
        $this->assertSame('error', $kind);
        $this->assertSame(strval(exmtrans('system.pending_update_backup_failed')), $message);
    }

    /**
     * A database older than this version needs (MariaDB 10.4, MySQL 5.7): exment:update stops on
     * it. The dashboard gives the reason instead of the button, and the update, when asked anyway,
     * stops before the maintenance and the backup, with the reason (not only "failed, see the log").
     */
    public function testATooOldDatabaseGivesTheReasonAndTakesNoBackup(): void
    {
        $this->pendingMigration();
        \Exceedone\Exment\Services\SystemRequire\Security\SupportedVersionSecurity::$database = ['type' => 'mariadb', 'version' => '10.4.32-MariaDB'];
        $reason = strval(\Exceedone\Exment\Services\Installer\DatabaseRequirement::tooOld());
        $this->assertStringContainsString('10.4.32', $reason);
        $this->assertSame($reason, PendingUpdate::blocked());

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = (string) $this->get(admin_url(''))->getContent();
        $this->assertStringNotContainsString('system/run_update', $html, 'no button');
        $this->assertStringContainsString(e($reason), $html, 'the reason instead');

        $backups = fn () => count(array_filter(\Storage::disk(\Exceedone\Exment\Model\Define::DISKNAME_BACKUP)->allFiles(), fn ($f) => str_contains($f, 'before-update-')));
        $before = $backups();
        $result = PendingUpdate::run();
        $this->assertFalse($result['ok']);
        $this->assertTrue($result['blocked'] ?? false);
        $this->assertSame('off', $result['backup'], 'no backup for an update that cannot run');
        $this->assertSame($before, $backups());
        [$kind, , $message] = PendingUpdate::report($result);
        $this->assertSame('error', $kind);
        $this->assertStringContainsString($reason, $message);
        $this->assertStringContainsString(strval(exmtrans('system.pending_update_database_too_old')), $message);

        // the same through the service (exment:total-update): stopped before the maintenance and the backup
        try {
            \Exceedone\Exment\Services\Update\UpdateService::update(['maintenance' => false, 'backup' => true, 'publish' => true]);
            $this->fail('not stopped');
        } catch (\Exceedone\Exment\Exceptions\DatabaseTooOldException $e) {
            $this->assertSame($reason, $e->getMessage());
        }
        $this->assertSame($before, $backups());
        $this->assertSame(1, \Artisan::call('exment:total-update'));
        $this->assertStringContainsString('10.4.32', \Artisan::output());
        $this->assertSame($before, $backups());
    }

    /**
     * exment:update failed: what it wrote is the reason (its last lines), in the message too.
     */
    public function testTheReasonOfAFailedUpdateIsGiven(): void
    {
        $this->assertNull(PendingUpdate::reasonOf("\n  \n"));
        $this->assertSame('step 2 step 3 SQLSTATE[42000]: Syntax error', PendingUpdate::reasonOf("step 1\nstep 2\n\nstep 3\r\nSQLSTATE[42000]: Syntax error\n"));

        [$kind, , $message] = PendingUpdate::report(['ok' => false, 'backup' => 'taken', 'backup_name' => 'before-update-20991231235959', 'backup_note' => null, 'reason' => 'SQLSTATE[42000]: Syntax error']);
        $this->assertSame('error', $kind);
        $this->assertStringContainsString(strval(exmtrans('system.pending_update_failed')), $message);
        $this->assertStringContainsString('SQLSTATE[42000]: Syntax error', $message);
        $this->assertStringContainsString('before-update-20991231235959', $message);
    }
}
