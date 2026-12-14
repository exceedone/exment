<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomColumnMulti;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BackupRestore\Restore;
use Exceedone\Exment\Services\BackupRestore\SchemaCheck;
use Exceedone\Exment\Services\Line\LineInstaller;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckDefine;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckInstaller;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database of Exment 6.2 brought to this version by the migrations, as a restore of a backup of
 * 6.2 (or an update from 6.2) does it.
 *
 * The schema of 6.2.22 is made out of the database of the test: the rows of "migrations" of 6.2.22
 * (tests/fixtures/restore-old/v6.2.22/migrations.sql), the tables of the later migrations dropped,
 * the columns of the hybrid storage of custom_tables dropped, and the tables of LINE and of the
 * safety check (made by the migrations of 7.0) taken away. The columns the other later migrations
 * add stay (those migrations check that a column is not there before they add it).
 *
 * The process knows the schema it started with (TableStorage::installed() is kept for the
 * process): as in a restore, where it is asked before the database is replaced. The migrations
 * of 7.0 make the tables of LINE before the columns of the hybrid storage are added: they must not
 * read those columns (a restore of a backup of 6.2.21 stopped there, "Unknown column
 * custom_tables.storage_mode", 149 migrations not run).
 *
 * The database is changed for good: ISOLATED test database only (tests/Support/run-storage-tests.sh
 * runs it on a database of its own, initialised again for each file). NOT transactional.
 */
class MigrateFromOldSchemaTest extends FeatureTestBase
{
    protected const STORAGE_COLUMNS = ['storage_generation', 'storage_state', 'storage_mode'];

    protected function setUp(): void
    {
        parent::setUp();
        if (!IsolatedConversionExecutionProvider::guardsPass($this->app) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only: the schema is made older for good');
        }
        $this->initAllTest();
        $this->be(LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail());
    }

    protected function tearDown(): void
    {
        SchemaCheck::forgetProcessCaches();
        parent::tearDown();
    }

    public function testASchemaOf62IsMigratedToTheEnd(): void
    {
        // the process has read the schema of now (a restore asks it before the database is replaced)
        $this->assertTrue(TableStorage::installed());

        $this->makeSchemaOf('v6.2.22');
        $this->assertFalse(Schema::hasColumn('custom_tables', 'storage_mode'));
        $this->assertNull(CustomTable::getEloquent('line_flex_template'));

        // what a restore runs after the database is loaded
        $migrate = new \ReflectionMethod(Restore::class, 'migrateToCurrentSchema');
        $this->assertTrue($migrate->invoke(new Restore()), 'migrate stopped on the schema of 6.2');

        System::clearCache();
        $ran = DB::table('migrations')->pluck('migration')->map(fn ($m) => strval($m))->all();
        foreach (\File::glob(path_join(exment_package_path(), 'database', 'migrations', '*.php')) ?: [] as $file) {
            $this->assertContains(basename($file, '.php'), $ran);
        }
        $this->assertSame([], SchemaCheck::missing());
        $this->assertTrue(Schema::hasColumns('custom_tables', static::STORAGE_COLUMNS));

        // the tables of the features made again, as their own
        foreach (LineInstaller::OWNED_MARKERS + SafetyCheckInstaller::OWNED_MARKERS as $name => $columns) {
            $table = CustomTable::getEloquent($name);
            $this->assertNotNull($table, $name);
            $this->assertTrue(boolval($table->system_flg), $name);
            foreach ($columns as $column) {
                $this->assertTrue(CustomColumn::query()->where('custom_table_id', $table->id)->where('column_name', $column)->exists(), "$name.$column");
            }
            $this->assertTrue(Schema::hasTable(getDBTableName($table)), $name);
        }

        // and the rest of the update
        $this->assertSame(0, \Artisan::call('exment:update', ['--force' => true]), \Artisan::output());
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(admin_url('data/user'))->assertOk();
    }

    /**
     * A table of the feature left half made by an install that stopped (the table, some of its
     * columns, not a system table yet, no rows): the next install finishes it instead of refusing
     * it as a table of the user.
     */
    public function testAHalfMadeTableOfTheFeatureIsFinished(): void
    {
        LineInstaller::ensureAll();
        SafetyCheckInstaller::ensureAll();
        foreach ([
            'line_flex_template' => fn () => LineInstaller::ensureFlexTemplateTable(),
            'line_send_log' => fn () => LineInstaller::ensureSendLogTable(),
            SafetyCheckDefine::TABLE_EVENT => fn () => SafetyCheckInstaller::ensureEventTable(),
            SafetyCheckDefine::TABLE_ANSWER => fn () => SafetyCheckInstaller::ensureAnswerTable(),
        ] as $name => $ensure) {
            $markers = (LineInstaller::OWNED_MARKERS + SafetyCheckInstaller::OWNED_MARKERS)[$name];
            $table = $this->halfMade($name, $markers);
            $this->assertTrue(LineInstaller::isUnfinishedTable($table, $markers), $name);

            $ensure();

            System::clearCache();
            $table = CustomTable::getEloquent($name);
            $this->assertNotNull($table, $name);
            $this->assertTrue(boolval($table->system_flg), $name);
            foreach ($markers as $column) {
                $this->assertSame(1, CustomColumn::query()->where('custom_table_id', $table->id)->where('column_name', $column)->count(), "$name.$column");
            }
            $this->assertFalse(LineInstaller::isUnfinishedTable($table, $markers), $name);
        }
        $flex = CustomTable::getEloquent('line_flex_template');
        $this->assertNotNull($flex);
        $this->assertSame(1, CustomColumnMulti::query()->where('custom_table_id', $flex->id)->where('multisetting_type', \Exceedone\Exment\Enums\MultisettingType::TABLE_LABELS)->count());
    }

    /**
     * A table of the same name that is not the feature's (a column of its own, or rows): refused
     * as before, nothing of it changed.
     */
    public function testATableOfTheUserWithTheSameNameIsStillRefused(): void
    {
        LineInstaller::ensureAll();
        $markers = LineInstaller::OWNED_MARKERS['line_flex_template'];
        $table = $this->halfMade('line_flex_template', $markers);
        CustomColumn::create([
            'custom_table_id' => $table->id,
            'column_name' => 'my_own',
            'column_view_name' => 'my_own',
            'column_type' => \Exceedone\Exment\Enums\ColumnType::TEXT,
            'options' => [],
        ]);
        System::clearCache();
        $table = CustomTable::getEloquent('line_flex_template');
        $this->assertNotNull($table);
        $this->assertFalse(LineInstaller::isUnfinishedTable($table, $markers));

        try {
            LineInstaller::ensureFlexTemplateTable();
            $this->fail('a table of the user was taken as the table of LINE');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already exists but is not the LINE', $e->getMessage());
        }
        $this->assertFalse(boolval(DB::table('custom_tables')->where('id', $table->id)->value('system_flg')));
    }

    /**
     * The table of a feature as an install that stopped leaves it: not a system table, the first
     * column only, no rows.
     *
     * @param array<int, string> $markers
     */
    protected function halfMade(string $name, array $markers): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table, $name);
        DB::table('custom_tables')->where('id', $table->id)->update(['system_flg' => 0]);
        DB::table('custom_column_multisettings')->where('custom_table_id', $table->id)->delete();
        DB::table('custom_columns')->where('custom_table_id', $table->id)->where('column_name', '<>', $markers[0])->delete();
        DB::table('custom_columns')->where('custom_table_id', $table->id)->update(['system_flg' => 0]);
        DB::table(getDBTableName($table))->delete();
        System::clearCache();
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table, $name);
        return $table;
    }

    /**
     * The schema of an older version out of the database of the test (see the class).
     */
    protected function makeSchemaOf(string $version): void
    {
        $sql = strval(file_get_contents(path_join(__DIR__, '..', 'fixtures', 'restore-old', $version, 'migrations.sql')));
        preg_match_all("/'(\\d{4}_\\d{2}_\\d{2}_\\d{6}_[A-Za-z0-9_]+)'/", $sql, $m);
        $kept = array_values(array_unique($m[1]));
        $this->assertNotEmpty($kept);

        // the tables of LINE and of the safety check (7.0): taken away as the features' own down() do
        foreach ([SafetyCheckDefine::TABLE_ANSWER, SafetyCheckDefine::TABLE_EVENT, 'line_send_log', 'line_flex_template'] as $name) {
            $table = CustomTable::getEloquent($name);
            if (!$table) {
                continue;
            }
            $table->system_flg = false;
            $table->save();
            $table->dropTable();
            $table->delete();
            System::clearCache();
        }

        // the tables only the later migrations make
        $madeLater = [];
        $madeKept = [];
        foreach (SchemaCheck::migrationTables() as $migration => $tables) {
            if (in_array($migration, $kept, true)) {
                $madeKept = array_merge($madeKept, $tables);
            } else {
                $madeLater = array_merge($madeLater, $tables);
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (array_unique(array_diff($madeLater, $madeKept)) as $table) {
                Schema::dropIfExists($table);
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // the columns of the hybrid storage (8.0)
        foreach (static::STORAGE_COLUMNS as $column) {
            if (Schema::hasColumn('custom_tables', $column)) {
                Schema::table('custom_tables', function ($table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }

        // the migrations of Exment after that version: not run
        $exment = array_map(fn ($file) => basename($file, '.php'), \File::glob(path_join(exment_package_path(), 'database', 'migrations', '*.php')) ?: []);
        DB::table('migrations')->whereIn('migration', array_values(array_diff($exment, $kept)))->delete();

        // as a restore does after the database is loaded (the cache of the settings, not what the
        // process knows of the schema)
        System::clearCache();
    }
}
