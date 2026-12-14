<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StagingCleanup;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * ISS00064 H-11 item 6: a real backup and a real restore (mysqldump and mysql of the XAMPP client) on a site with
 * a converted table. A table that reads physical is restored like any other. A restore is refused, and changes
 * nothing, while a table is in the middle of a conversion, or when the backup holds as JSON only a table that reads
 * physical now; once the table is back on JSON (rollback, cancel, cleanup, deprovision) the restore runs and the site
 * has the rows of the backup.
 * MySQL and MariaDB only (the backup needs the mysql client). ISOLATED test database only; NOT transactional.
 * A restore replaces the whole database: run it only on a database that is wiped and re-initialised afterwards.
 */
class StorageRestoreRoundTripTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    /** @var array<int, string> */
    private array $zips = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!in_array(config('database.default'), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('backup and restore need the mysql client');
        }
        config(['exment.backup_info.mysql_dir' => env('W4_MYSQL_DIR', 'C:\\xampp\\mysql\\bin')]);
        // a restore is refused while a table is converted (by design): another test of the run may have left some
        if (!empty(\Exceedone\Exment\Services\Storage\TableStorage::nonJsonTableIds())) {
            $this->markTestSkipped('tables are converted in this database (left by other tests): run this test on a freshly initialised database');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->zips as $zip) {
            Storage::disk(Define::DISKNAME_BACKUP_SYNC)->delete($zip);
        }
        if (app()->isDownForMaintenance()) {
            \Artisan::call('up');
        }
        System::clearCache();
        parent::tearDown();
    }

    /** @return array<int, string> the backups of the list */
    private function backupFiles(): array
    {
        return Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list');
    }

    /** back up the database now; return the name of the new backup (without .zip) */
    private function backupNow(): string
    {
        $before = $this->backupFiles();
        $code = \Artisan::call('exment:backup', ['--target' => BackupTarget::DATABASE]);
        $this->assertSame(0, $code, 'the backup runs: ' . \Artisan::output());
        $created = array_values(array_diff($this->backupFiles(), $before));
        $this->assertCount(1, $created);
        $this->zips[] = $created[0];
        return pathinfo($created[0], PATHINFO_FILENAME);
    }

    /**
     * @return array<mixed>
     */
    private function labels(string $table): array
    {
        $labels = DB::table(getDBTableName($table))->orderBy('id')->pluck('value')->map(function ($json) {
            return json_decode((string)$json, true)['label'] ?? null;
        })->all();
        return array_values($labels);
    }

    private function stepBackToJson(CustomTable $table): void
    {
        $transitions = app(StorageTransitions::class);
        $transitions->rollback($table, $this->attestation(), true);
        $transitions->cancel($table);
        app(StagingCleanup::class)->startConfirmed($table, (string)$table->table_name);
        (new StorageConversionJob((int)$table->id, StorageConversionJob::OP_CLEANUP, TableStorage::fresh($table)->generation()))->handle();
        app(PhysicalSchemaManager::class)->deprovision($table);
        System::clearCache();
        $this->assertTrue(TableStorage::fresh($table)->isJson());
    }

    /** a backup made on JSON; the table is converted and written; the restore is refused, then runs after the step back */
    public function testARestoreIsRefusedWhileConvertedAndRunsAfterTheStepBack(): void
    {
        $name = 'hyb_rst_' . substr(md5((string)microtime(true)), 0, 8);
        $table = $this->newTable($name, [
            ['label', ColumnType::TEXT, []],
            ['qty', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        foreach ([['a', '1'], ['b', '2']] as [$label, $qty]) {
            $table->getValueModel()->setValue(['label' => $label, 'qty' => $qty])->save();
        }
        $file = $this->backupNow();

        // after the backup: one more row, then the conversion
        $table->getValueModel()->setValue(['label' => 'c', 'qty' => '3'])->save();
        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($name);
        $this->assertSame(['a', 'b', 'c'], $this->labels($name));

        // refused: nothing is replaced, the site is up, the conversion is untouched
        $code = \Artisan::call('exment:restore', ['file' => $file, '--yes' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('restore refused', \Artisan::output() . $this->lastRestoreMessage());
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is up again');
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        $this->assertSame(['a', 'b', 'c'], $this->labels($name));

        // back on JSON: the restore runs, and the site has the rows of the backup
        $this->stepBackToJson($table);
        $code = \Artisan::call('exment:restore', ['file' => $file, '--yes' => true]);
        $this->assertSame(0, $code, \Artisan::output());
        System::clearCache();
        System::clearRequestSession();
        $this->assertSame(['a', 'b'], $this->labels($name), 'the row written after the backup is gone');
        $restored = CustomTable::getEloquent($name);
        $this->assertTrue(TableStorage::fresh($restored)->isJson());
        $this->assertSame('b', $restored->getValueModel()->query()->where('id', DB::table(getDBTableName($restored))->max('id'))->first()->getValue('label'));
    }

    /**
     * A backup made while a table is converted holds its typed columns and value_original. Restored on a site where
     * the table is on JSON (a rebuilt server, or after the step back), every row comes back, with the typed columns
     * (a NULL stays NULL, not 0) and the storage state of the backup. Before the fix of importTsv, MariaDB dropped
     * every row whose value_original was NULL, with exit 0.
     */
    public function testABackupMadeWhileConvertedRestoresEveryRowWithItsTypedColumns(): void
    {
        $name = 'hyb_rsc_' . substr(md5((string)microtime(true)), 0, 8);
        $table = $this->newTable($name, [
            ['label', ColumnType::TEXT, []],
            ['qty', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        foreach ([['a', '1'], ['b', '2'], ['none', null]] as [$label, $qty]) {
            $table->getValueModel()->setValue(['label' => $label, 'qty' => $qty])->save();
        }
        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($name);
        $file = $this->backupNow();

        $table->getValueModel()->setValue(['label' => 'c', 'qty' => '3'])->save();
        $this->stepBackToJson(CustomTable::getEloquent($name));
        $this->assertSame(['a', 'b', 'none', 'c'], $this->labels($name));

        $code = \Artisan::call('exment:restore', ['file' => $file, '--yes' => true]);
        $output = \Artisan::output();
        System::clearCache();
        System::clearRequestSession();
        $this->assertSame(0, $code, $output . ' | ' . $this->lastRestoreMessage());
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is up again');

        $restored = CustomTable::getEloquent($name);
        $db = getDBTableName($restored);
        $this->assertSame(['a', 'b', 'none'], $this->labels($name), 'every row of the backup is back, the row after it is gone');
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($restored)->state(), 'the state of the backup');

        // the typed column: 1, 2 and NULL (not 0)
        $pcol = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('qty', $restored));
        $typed = DB::table($db)->orderBy('id')->pluck($pcol)->map(function ($v) {
            return is_null($v) ? null : (int)$v;
        })->all();
        $this->assertSame([1, 2, null], $typed);
        $this->assertNull(DB::table($db)->orderBy('id')->value(PhysicalNaming::VALUE_ORIGINAL), 'an empty field is a NULL, not an empty string');

        // reads and writes work on what came back
        $restored->getValueModel()->setValue(['label' => 'd', 'qty' => '4'])->save();
        $this->assertSame(['a', 'b', 'none', 'd'], $this->labels($name));

        // leave no converted table behind: a restore of another test of this file would be skipped by setUp()
        $this->stepBackToJson(CustomTable::getEloquent($name));
    }

    /**
     * A table that reads physical is restored like any other: the backup was made while it was converted, a row is
     * written after it, and the restore (the table still converted) brings the rows of the backup back with their typed
     * columns - no step back to JSON first. The restore refused every site with a converted table before.
     */
    public function testARestoreRunsWhileATableReadsPhysical(): void
    {
        $name = 'hyb_rsp_' . substr(md5((string)microtime(true)), 0, 8);
        $table = $this->newTable($name, [
            ['label', ColumnType::TEXT, []],
            ['qty', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        foreach ([['a', '1'], ['b', '2'], ['none', null]] as [$label, $qty]) {
            $table->getValueModel()->setValue(['label' => $label, 'qty' => $qty])->save();
        }
        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($name);
        $file = $this->backupNow();

        $table->getValueModel()->setValue(['label' => 'c', 'qty' => '3'])->save();
        $this->assertSame(['a', 'b', 'none', 'c'], $this->labels($name));
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());

        $code = \Artisan::call('exment:restore', ['file' => $file, '--yes' => true]);
        $output = \Artisan::output();
        System::clearCache();
        System::clearRequestSession();
        $this->assertSame(0, $code, $output . ' | ' . $this->lastRestoreMessage());
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is up again');

        $restored = CustomTable::getEloquent($name);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($restored)->state(), 'still reading physical');
        $this->assertSame(['a', 'b', 'none'], $this->labels($name), 'the rows of the backup, not the one written after it');
        $pcol = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('qty', $restored));
        $typed = DB::table(getDBTableName($restored))->orderBy('id')->pluck($pcol)->map(function ($v) {
            return is_null($v) ? null : (int)$v;
        })->all();
        $this->assertSame([1, 2, null], $typed, 'the typed column came back (a NULL stays NULL)');

        // the table is usable: a write, a typed read
        $restored->getValueModel()->setValue(['label' => 'd', 'qty' => '4'])->save();
        $this->assertSame(['a', 'b', 'none', 'd'], $this->labels($name));

        // leave no converted table behind: a restore of another test of this file would be skipped by setUp()
        $this->stepBackToJson(CustomTable::getEloquent($name));
    }

    private function lastRestoreMessage(): string
    {
        $run = \Exceedone\Exment\Model\BackupRun::where('kind', \Exceedone\Exment\Model\BackupRun::KIND_RESTORE)->orderByDesc('id')->first();
        return $run ? strval($run->message) : '';
    }
}
