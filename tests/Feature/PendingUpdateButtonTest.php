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
}
