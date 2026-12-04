<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\BackupRestore\BackupRuns;
use Exceedone\Exment\Services\BackupRestore\SchemaCheck;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A database whose migrations table records a migration without its table (a restore of such a
 * backup, rc2 test of 7.3.2): the check finds it, the migration runs again, and the backup page
 * opens even while the table of the runs is missing.
 *
 * The table is renamed away and back (DDL: no transaction), always put back at the end.
 */
class RestoreMissingTablesTest extends FeatureTestBase
{
    protected const AWAY = 'backup_runs_away_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail());
    }

    protected function tearDown(): void
    {
        $this->putBack();
        parent::tearDown();
    }

    protected function putBack(): void
    {
        if (\Schema::hasTable(static::AWAY)) {
            \Schema::dropIfExists(BackupRun::TABLE);
            \Schema::rename(static::AWAY, BackupRun::TABLE);
        }
    }

    protected function migrationOfRuns(): string
    {
        foreach (SchemaCheck::migrationTables() as $name => $tables) {
            if (in_array(BackupRun::TABLE, $tables, true)) {
                return $name;
            }
        }
        $this->fail('no migration makes ' . BackupRun::TABLE);
    }

    public function testAHealthyDatabaseHasNoMissingTable(): void
    {
        $this->assertSame([], SchemaCheck::missing());
        $this->assertTrue(BackupRuns::tableReady());
    }

    public function testAMissingTableIsFoundAndMadeAgain(): void
    {
        $name = $this->migrationOfRuns();
        \Schema::rename(BackupRun::TABLE, static::AWAY);
        $this->assertFalse(BackupRuns::tableReady());
        $this->assertSame([$name => [BackupRun::TABLE]], SchemaCheck::missing());

        // the backup page opens and says what to do (no 500)
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(admin_url('backup'))->assertOk()
            ->assertSee(strval(exmtrans('backup.run.screen.no_table_title')), false);

        // the record is taken away; migrate makes the table again
        // with the later migrations that change only that table (its columns are made again too)
        $forgotten = SchemaCheck::forget(SchemaCheck::missing());
        $this->assertSame($name, $forgotten[0]);
        foreach (array_slice($forgotten, 1) as $later) {
            $this->assertSame([BackupRun::TABLE], SchemaCheck::migrationChanges()[$later]);
        }
        $this->assertSame(0, \Artisan::call('migrate', ['--force' => true]));
        $this->assertTrue(BackupRuns::tableReady());
        $this->assertTrue(\Schema::hasColumn(BackupRun::TABLE, 'sha256'));
        $this->assertSame([], SchemaCheck::missing());
    }

    public function testARunMakesTheTableAgainBeforeItStarts(): void
    {
        \Schema::rename(BackupRun::TABLE, static::AWAY);
        $this->assertFalse(BackupRuns::tableReady());
        // the way back (a restore, a backup) still starts: the table is made again first
        $run = BackupRuns::start(BackupRun::KIND_BACKUP, BackupRun::TRIGGER_COMMAND);
        $this->assertTrue(BackupRuns::tableReady());
        $this->assertTrue(\Schema::hasColumn(BackupRun::TABLE, 'sha256'));
        $this->assertTrue(BackupRun::query()->where('uuid', $run->uuid)->exists());
        // not left running for the tests after
        BackupRun::query()->where('uuid', $run->uuid)->delete();
        @unlink(BackupRuns::statusPath($run->uuid));
        @unlink(BackupRuns::logFullPath($run));
    }

    public function testARunIsReadFromItsStatusFileWithoutTheTable(): void
    {
        $run = new BackupRun();
        $run->forceFill(['uuid' => '00000000-0000-4000-8000-000000000001', 'kind' => BackupRun::KIND_RESTORE, 'triggered_by' => BackupRun::TRIGGER_SCREEN, 'status' => BackupRun::STATUS_WARNING, 'progress' => 100, 'stage_done' => 0, 'stage_total' => 0, 'warnings' => 1, 'errors' => 0]);
        BackupRuns::writeStatusFile($run);
        try {
            \Schema::rename(BackupRun::TABLE, static::AWAY);
            $read = BackupRuns::fromStatusFile($run->uuid);
            $this->assertNotNull($read);
            $this->assertSame(BackupRun::STATUS_WARNING, $read->status);
            $this->assertContains($run->uuid, array_map(fn ($r) => $r->uuid, BackupRuns::runsOfStatusFiles()));
            $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(admin_urls('backup', 'runs', $run->uuid))->assertOk();
        } finally {
            @unlink(BackupRuns::statusPath($run->uuid));
        }
    }
    /**
     * The table made empty (exment:update after the restore of a backup of v6, which has no table
     * of the runs): the history is read from the status files, not "No runs yet" (ISS03010 rc5).
     */
    public function testAnEmptyTableShowsTheRunsOfTheStatusFiles(): void
    {
        $run = new BackupRun();
        $run->forceFill(['uuid' => '00000000-0000-4000-8000-000000000002', 'kind' => BackupRun::KIND_RESTORE, 'triggered_by' => BackupRun::TRIGGER_COMMAND, 'status' => BackupRun::STATUS_SUCCEEDED, 'progress' => 100, 'stage_done' => 0, 'stage_total' => 0, 'warnings' => 0, 'errors' => 0]);
        BackupRuns::writeStatusFile($run);
        \Schema::rename(BackupRun::TABLE, static::AWAY);
        try {
            // the table made again, empty, as exment:update makes it
            $made = BackupRuns::start(BackupRun::KIND_BACKUP, BackupRun::TRIGGER_COMMAND);
            BackupRun::query()->where('uuid', $made->uuid)->delete();
            @unlink(BackupRuns::statusPath($made->uuid));
            @unlink(BackupRuns::logFullPath($made));
            $this->assertTrue(BackupRuns::tableReady());
            $this->assertSame(0, BackupRun::query()->count());

            $html = strval($this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(admin_url('backup'))->assertOk()->getContent());
            $this->assertStringNotContainsString(strval(exmtrans('backup.run.screen.no_runs')), $html);
            $this->assertStringContainsString($run->uuid, $html);
            // and its page opens
            $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(admin_urls('backup', 'runs', $run->uuid))->assertOk();
        } finally {
            @unlink(BackupRuns::statusPath($run->uuid));
        }
    }

    /**
     * The banner without the table points to exment:update, not migrate (ISS03010 rc5).
     */
    public function testTheBannerPointsToExmentUpdate(): void
    {
        $text = strval(exmtrans('backup.run.screen.no_table'));
        $this->assertStringContainsString('php artisan exment:update', $text);
        $this->assertStringNotContainsString('php artisan migrate', $text);
    }

    /**
     * The migrations a restore ran are found from the table of the migrations (the output of
     * migrate is not read alone: it differs between the versions of Laravel).
     */
    public function testTheMigrationsRunAreFoundFromTheTable(): void
    {
        $method = new \ReflectionMethod(\Exceedone\Exment\Services\BackupRestore\Restore::class, 'ranMigrations');
        $method->setAccessible(true);
        $ran = $method->invoke(null);
        $this->assertIsArray($ran);
        $this->assertNotEmpty($ran);
        $this->assertContains(strval(\DB::table('migrations')->orderBy('id')->value('migration')), $ran);
    }
}
