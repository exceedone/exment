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
}
