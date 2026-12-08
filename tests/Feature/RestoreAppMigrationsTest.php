<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\BackupRestore\SchemaCheck;

/**
 * The migrations of the application before migrate, after a restore of an older Exment (ISS03010
 * F-01): the default migrations of a Laravel 12 skeleton make tables (users...) that the backup has
 * under other records. A migration whose tables are all there is recorded as run; an empty table
 * in its way is dropped for it to make again; a table with rows in its way (failed_jobs of v6) is
 * set aside and put back after migrate, with its rows: the restore does not stop there.
 *
 * The tables and the folder of migrations of the test are made and removed here (DDL: no
 * transaction).
 */
class RestoreAppMigrationsTest extends FeatureTestBase
{
    protected string $dir = '';

    /** @var array<int, string> */
    protected array $tables = ['zz_app_all', 'zz_app_empty', 'zz_app_new', 'zz_app_rows', 'zz_app_other'];

    /** @var array<int, string> */
    protected array $migrations = ['2999_01_01_000001_zz_all', '2999_01_01_000002_zz_empty', '2999_01_01_000003_zz_rows'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->dir = sys_get_temp_dir() . '/exment-app-migrations-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $this->migration('2999_01_01_000001_zz_all', ['zz_app_all']);
        $this->migration('2999_01_01_000002_zz_empty', ['zz_app_empty', 'zz_app_new']);
        $this->migration('2999_01_01_000003_zz_rows', ['zz_app_rows', 'zz_app_other']);
        app('migrator')->path($this->dir);
        foreach (['zz_app_all', 'zz_app_empty', 'zz_app_rows'] as $table) {
            \Schema::create($table, function ($t) {
                $t->increments('id');
                $t->string('name')->nullable();
            });
        }
        \DB::table('zz_app_rows')->insert(['name' => 'kept']);
    }

    protected function tearDown(): void
    {
        foreach ($this->tables as $table) {
            \Schema::dropIfExists($table);
        }
        \DB::table('migrations')->whereIn('migration', $this->migrations)->delete();
        \File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /**
     * @param array<int, string> $tables
     */
    protected function migration(string $name, array $tables): void
    {
        $creates = implode("\n", array_map(fn ($t) => "        Schema::create('$t', function (Blueprint \$table) { \$table->increments('id'); });", $tables));
        file_put_contents($this->dir . '/' . $name . '.php', "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Migration {\n    public function up(): void\n    {\n$creates\n    }\n    public function down(): void {}\n};\n");
    }

    public function testTheMigrationsOfTheApplicationAreSettled(): void
    {
        $settled = SchemaCheck::settleAppMigrations();

        // all its tables there: recorded as run
        $this->assertContains('2999_01_01_000001_zz_all', $settled['recorded']);
        $this->assertTrue(\DB::table('migrations')->where('migration', '2999_01_01_000001_zz_all')->exists());
        // an empty table in its way: dropped, the migration is still to run (and makes both)
        $this->assertSame(['zz_app_empty'], $settled['dropped']);
        $this->assertFalse(\Schema::hasTable('zz_app_empty'));
        $this->assertFalse(\DB::table('migrations')->where('migration', '2999_01_01_000002_zz_empty')->exists());
        // a table with rows in its way: set aside (not a conflict), put back after migrate
        $this->assertSame([], $settled['conflicts']);
        $this->assertSame(['zz_app_rows'], array_keys($settled['kept']));
        $this->assertFalse(\Schema::hasTable('zz_app_rows'), 'set aside for the migration');
        $this->assertTrue(\Schema::hasTable($settled['kept']['zz_app_rows']));
        $this->assertSame(0, \Artisan::call('migrate', ['--force' => true, '--path' => $this->dir . '/2999_01_01_000003_zz_rows.php', '--realpath' => true]));
        $this->assertTrue(\Schema::hasTable('zz_app_other'), 'the migration made its other table');
        $this->assertSame([], SchemaCheck::putBackKept($settled['kept']));
        $this->assertSame(1, \DB::table('zz_app_rows')->count(), 'the table with its row is back');
        $this->assertSame('kept', \DB::table('zz_app_rows')->value('name'));
        $this->assertFalse(\Schema::hasTable($settled['kept']['zz_app_rows']));

        // migrate makes the tables of the migration whose empty table was dropped
        $this->assertSame(0, \Artisan::call('migrate', ['--force' => true, '--path' => $this->dir . '/2999_01_01_000002_zz_empty.php', '--realpath' => true]));
        $this->assertTrue(\Schema::hasTable('zz_app_empty'));
        $this->assertTrue(\Schema::hasTable('zz_app_new'));
    }

    public function testNothingToDoWithoutTheTables(): void
    {
        foreach (['zz_app_all', 'zz_app_empty', 'zz_app_rows'] as $table) {
            \Schema::dropIfExists($table);
        }
        $settled = SchemaCheck::settleAppMigrations();
        $this->assertSame([], array_intersect($this->migrations, $settled['recorded']));
        $this->assertSame([], $settled['dropped']);
        $this->assertSame([], $settled['conflicts']);
        $this->assertSame([], $settled['kept']);
    }
}
