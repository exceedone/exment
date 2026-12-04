<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\BackupRestore\Backup;
use Exceedone\Exment\Services\BackupRestore\BackupLog;
use Exceedone\Exment\Services\BackupRestore\Restore;

/**
 * The views and the backup (ISS03024): a backup has the tables only (a view whose definer is gone
 * stopped mysqldump); a view that cannot be read is told and the backup goes on; a restore makes
 * Exment's views again.
 *
 * No transactions: CREATE VIEW and DROP TABLE end a transaction on MySQL. What a test makes is
 * removed in tearDown().
 */
class BackupViewsTest extends FeatureTestBase
{
    protected const TABLE = 'zz_exment_views_test';
    protected const VIEW = 'zz_exment_views_test_view';

    /** @var array<int, string> */
    protected $zipsBefore = [];

    /** @var array<int, string> */
    protected $logsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL and MariaDB only');
        }
        if (trim(strval(shell_exec('command -v mysqldump 2>/dev/null'))) === '') {
            $this->markTestSkipped('no mysqldump here');
        }
        $this->zipsBefore = $this->zips();
        $this->logsBefore = array_column(BackupLog::list(), 'name');
    }

    protected function tearDown(): void
    {
        \DB::statement('DROP VIEW IF EXISTS ' . static::VIEW);
        \DB::statement('DROP TABLE IF EXISTS ' . static::TABLE);
        $this->rebuild();
        $backup = new Backup();
        $backup->initBackupRestore();
        foreach (array_diff($this->zips(), $this->zipsBefore) as $zip) {
            $backup->disk()->delete($zip);
        }
        foreach (array_diff(array_column(BackupLog::list(), 'name'), $this->logsBefore) as $name) {
            @unlink(strval(BackupLog::path($name)));
        }
        parent::tearDown();
    }

    protected function rebuild(): void
    {
        $restore = new Restore();
        $method = new \ReflectionMethod($restore, 'rebuildViews');
        $method->setAccessible(true);
        $method->invoke($restore);
    }

    /**
     * @return array<int, string>
     */
    protected function zips(): array
    {
        $backup = new Backup();
        $backup->initBackupRestore();
        return array_values(array_filter($backup->disk()->files('list'), function ($file) {
            return str_ends_with($file, '.zip');
        }));
    }

    public function testAViewThatCannotBeReadIsToldAndTheBackupHasTheTablesOnly(): void
    {
        // a view whose table is gone: it cannot be read, as one whose definer is gone
        \DB::statement('CREATE TABLE ' . static::TABLE . ' (id int)');
        \DB::statement('CREATE OR REPLACE VIEW ' . static::VIEW . ' AS SELECT id FROM ' . static::TABLE);
        \DB::statement('DROP TABLE ' . static::TABLE);

        $connection = \DB::connection();
        $this->assertInstanceOf(\Exceedone\Exment\Database\MySqlConnection::class, $connection);
        $this->assertSame([static::VIEW], array_column($connection->unreadableViews(), 'view'));

        $backup = new Backup();
        $backup->initBackupRestore();
        $this->assertSame(0, $backup->setTrigger('command')->execute([BackupTarget::DATABASE]), 'the backup goes on');
        $this->assertCount(1, $backup->warnings());
        $this->assertStringContainsString(static::VIEW, $backup->warnings()[0]);
        $log = strval(file_get_contents(strval(BackupLog::path(BackupLog::list()[0]['name']))));
        $this->assertStringContainsString('[WARNING] a view cannot be read', $log);
        $this->assertStringContainsString('"result":"succeeded"', $log);

        // the definition: the tables, no view
        $new = array_values(array_diff($this->zips(), $this->zipsBefore));
        $this->assertCount(1, $new);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($backup->disk()->path($new[0])));
        $def = strval($zip->getFromName('table_definition.sql'));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = strval($zip->getNameIndex($i));
        }
        $zip->close();
        $this->assertStringContainsString('CREATE TABLE `custom_tables`', $def);
        $this->assertStringNotContainsString('VIEW `' . SystemTableName::VIEW_WORKFLOW_START . '`', $def);
        $this->assertStringNotContainsString(static::VIEW, $def);
        $this->assertNotContains(SystemTableName::VIEW_WORKFLOW_START . '.sql', $names, 'no data file of a view');
    }

    public function testTheCommandTellsTheView(): void
    {
        \DB::statement('CREATE TABLE ' . static::TABLE . ' (id int)');
        \DB::statement('CREATE OR REPLACE VIEW ' . static::VIEW . ' AS SELECT id FROM ' . static::TABLE);
        \DB::statement('DROP TABLE ' . static::TABLE);

        $pending = $this->artisan('exment:backup', ['--target' => BackupTarget::DATABASE]);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $pending);
        $pending->expectsOutputToContain(static::VIEW)
            ->assertExitCode(0);
    }

    public function testARestoreMakesTheViewsOfExmentAgain(): void
    {
        \DB::statement('DROP VIEW IF EXISTS ' . SystemTableName::VIEW_WORKFLOW_START);
        $this->rebuild();
        $views = array_column(array_map(function ($row) {
            return (array) $row;
        }, \DB::select("select TABLE_NAME as v from information_schema.TABLES where TABLE_SCHEMA = ? and TABLE_TYPE = 'VIEW'", [\DB::connection()->getDatabaseName()])), 'v');
        $this->assertContains(SystemTableName::VIEW_WORKFLOW_START, $views);
        $this->assertContains(SystemTableName::VIEW_WORKFLOW_VALUE_UNION, $views);
        \DB::select('select 1 from ' . SystemTableName::VIEW_WORKFLOW_START . ' limit 0');
    }
}
