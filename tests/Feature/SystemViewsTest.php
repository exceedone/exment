<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Database\View\SystemViews;
use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;

/**
 * Exment's views on MySQL / MariaDB (ISS03001): made with SQL SECURITY INVOKER (they do not
 * break when the database user who made them is gone), made again by exment:update and by a
 * restore, and a view that cannot be read is told before a backup (which goes on).
 *
 * No transactions: CREATE VIEW and DROP TABLE end a transaction on MySQL. What a test makes is
 * removed in tearDown().
 */
class SystemViewsTest extends FeatureTestBase
{
    protected const TABLE = 'zz_exment_views_test';
    protected const VIEW = 'zz_exment_views_test_view';

    /** @var array<int, string> */
    protected array $backupsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL / MariaDB only (SQL Server has no DEFINER on a view)');
        }
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->backupsBefore = Storage::disk(\Exceedone\Exment\Model\Define::DISKNAME_BACKUP_SYNC)->files('list');
    }

    protected function tearDown(): void
    {
        \DB::statement('DROP VIEW IF EXISTS ' . static::VIEW);
        \DB::statement('DROP TABLE IF EXISTS ' . static::TABLE);
        SystemViews::rebuild();
        $disk = Storage::disk(\Exceedone\Exment\Model\Define::DISKNAME_BACKUP_SYNC);
        foreach (array_diff($disk->files('list'), $this->backupsBefore) as $file) {
            $disk->delete($file);
        }
        parent::tearDown();
    }

    /**
     * @return array<string, string> view => SECURITY_TYPE
     */
    protected function securityTypes(): array
    {
        $rows = \DB::select('select TABLE_NAME as v, SECURITY_TYPE as s from information_schema.VIEWS where TABLE_SCHEMA = ?', [\DB::connection()->getDatabaseName()]);
        $types = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $types[strval($row['v'])] = strval($row['s']);
        }
        return $types;
    }

    public function testTheViewsOfExmentAreMadeWithSqlSecurityInvoker(): void
    {
        // as a view of before (SQL SECURITY DEFINER, the default of MySQL)
        $sql = \Exceedone\Exment\Database\View\WorkflowStartView::createWorkflowStartView();
        \DB::statement('CREATE OR REPLACE SQL SECURITY DEFINER VIEW view_workflow_start AS ' . $sql->toSql(), $sql->getBindings());
        $this->assertSame('DEFINER', $this->securityTypes()['view_workflow_start']);

        SystemViews::rebuild();
        $types = $this->securityTypes();
        foreach (SystemViews::NAMES as $view) {
            $this->assertSame('INVOKER', $types[$view] ?? null, $view . ' is read with the rights of the reader');
        }
        // and they can be read
        foreach (SystemViews::NAMES as $view) {
            \DB::select('select 1 from ' . $view . ' limit 0');
        }
        $this->assertSame([], SystemViews::unreadable());
    }

    public function testExmentUpdateMakesTheViewsAgain(): void
    {
        $sql = \Exceedone\Exment\Database\View\WorkflowValueView::createWorkflowValueUnionView();
        \DB::statement('CREATE OR REPLACE SQL SECURITY DEFINER VIEW view_workflow_value_unions AS ' . $sql->toSql(), $sql->getBindings());

        $pending = $this->artisan('exment:update', ['--force' => true]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsOutputToContain('the views of Exment were made again')->run();

        $this->assertSame('INVOKER', $this->securityTypes()['view_workflow_value_unions'] ?? null);
    }

    public function testAViewThatCannotBeReadIsToldAndTheBackupGoesOn(): void
    {
        // a view whose table is gone: it cannot be read, as one whose definer is gone
        \DB::statement('CREATE TABLE ' . static::TABLE . ' (id int)');
        \DB::statement('CREATE OR REPLACE VIEW ' . static::VIEW . ' AS SELECT id FROM ' . static::TABLE);
        \DB::statement('DROP TABLE ' . static::TABLE);

        $bad = SystemViews::unreadable();
        $this->assertSame([static::VIEW], array_column($bad, 'view'));
        $this->assertFalse($bad[0]['exment'], 'not a view of Exment');

        $pending = $this->artisan('exment:backup', ['--target' => BackupTarget::DATABASE]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsOutputToContain(static::VIEW)
            ->assertExitCode(0)
            ->run();
    }
}
