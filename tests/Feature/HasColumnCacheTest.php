<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DataAccessLog;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The columns kept by hasColumn() from one request to the next (SchemaColumns) follow every change
 * of the schema at once: a column added or dropped, a table made, a migration, a column of Exment
 * made searchable or deleted. A "next request" is a new request of this server, and stands for
 * another server too: what it knows of the version of the schema is read again from the database.
 *
 * The schema is changed for real (DDL ends a transaction on MySQL): NOT transactional; the tables
 * and the column made here are removed at the end.
 */
class HasColumnCacheTest extends FeatureTestBase
{
    protected const TABLE = 'exm_test_hascolumn_cache';

    protected const MIGRATED_TABLE = 'exm_test_hascolumn_migrated';

    protected const MOVED_LOG_TABLE = 'exm_test_data_access_logs_moved';

    /** @var mixed */
    private $useCacheBefore;

    /** @var object|null */
    private $generationRow;

    /** @var string|null */
    private $migrationDir;

    /** @var string|null */
    private $customTableName;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useCacheBefore = config('exment.use_cache');
        config(['cache.default' => 'array', 'exment.features_locked' => '']);
        $this->generationRow = DB::table('systems')->where('system_name', Define::SYSTEM_KEY_CACHE_GENERATION)->first();
        Schema::dropIfExists(static::TABLE);
        Schema::dropIfExists(static::MIGRATED_TABLE);
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists(static::TABLE);
        Schema::dropIfExists(static::MIGRATED_TABLE);
        if (Schema::hasTable(static::MOVED_LOG_TABLE) && !Schema::hasTable('data_access_logs')) {
            Schema::rename(static::MOVED_LOG_TABLE, 'data_access_logs');
        }
        DataAccessLog::resetTableExists();
        if (isset($this->customTableName)) {
            $table = CustomTable::where('table_name', $this->customTableName)->first();
            if (isset($table)) {
                $table->delete();
            }
        }
        if (isset($this->migrationDir)) {
            \File::deleteDirectory($this->migrationDir);
        }
        $row = DB::table('systems')->where('system_name', Define::SYSTEM_KEY_CACHE_GENERATION);
        if ($this->generationRow) {
            $row->update(['system_value' => data_get($this->generationRow, 'system_value')]);
        } else {
            $row->delete();
        }
        config(['exment.use_cache' => $this->useCacheBefore]);
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * A new request: nothing of the request before (the version of the schema read again).
     */
    protected function nextRequest(): void
    {
        System::clearRequestSession();
        $read = new \ReflectionProperty(System::class, 'cacheGenerationReadAt');
        $read->setValue(null, 0.0);
    }

    /**
     * @return array<int, string> the queries of the schema run by $run
     */
    protected function schemaQueriesOf(\Closure $run): array
    {
        $queries = new \ArrayObject();
        DB::listen(function ($query) use ($queries) {
            if (preg_match('/information_schema|sys\.columns|pragma_table_info/i', $query->sql) === 1) {
                $queries->append($query->sql);
            }
        });
        $run();
        /** @var array<int, string> $list */
        $list = $queries->getArrayCopy();
        // the listener stays: what it appends from now on is not read
        $queries->exchangeArray([]);
        return $list;
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function useCache(): array
    {
        return ['without the cache of Exment' => [false], 'with the cache of Exment' => [true]];
    }

    /**
     * @dataProvider useCache
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('useCache')]
    public function testAColumnAddedOrDroppedAndATableMade(bool $useCache): void
    {
        config(['exment.use_cache' => $useCache]);
        System::clearCache();
        $this->nextRequest();

        // not there yet: kept as such
        $this->assertFalse(hasColumn(static::TABLE, 'first_column'));
        $this->assertFalse(hasTable(static::TABLE));
        $this->assertFalse(SchemaColumns::hasTable(static::TABLE));
        $this->nextRequest();
        $this->assertSame([], $this->schemaQueriesOf(function () {
            $this->assertFalse(hasColumn(static::TABLE, 'first_column'));
            $this->assertFalse(hasTable(static::TABLE));
            $this->assertFalse(SchemaColumns::hasTable(static::TABLE));
            $this->assertTrue(hasTable('systems'));
        }), 'kept from the request before');

        // the table made: seen at once, in this request and the next
        $versionBefore = SchemaColumns::version();
        Schema::create(static::TABLE, function (Blueprint $table) {
            $table->increments('id');
            $table->string('first_column')->nullable();
        });
        $this->assertTrue(hasColumn(static::TABLE, 'first_column'), 'the table made, in the same request');
        $this->assertTrue(hasTable(static::TABLE), 'the table made, in the same request');
        $this->assertTrue(SchemaColumns::hasTable(static::TABLE));
        $this->nextRequest();
        $this->assertTrue(hasTable(static::TABLE), 'the table made, in the next request');
        $this->assertTrue(SchemaColumns::hasTable(static::TABLE));
        $this->assertNotSame($versionBefore, SchemaColumns::version(), 'a new version of the schema');
        $this->assertTrue(hasColumn(static::TABLE, 'first_column'), 'the table made, in the next request');
        $this->nextRequest();
        $this->assertSame([], $this->schemaQueriesOf(fn () => $this->assertTrue(hasColumn(static::TABLE, 'first_column'))));

        // a column added
        $this->assertFalse(hasColumn(static::TABLE, 'second_column'));
        Schema::table(static::TABLE, function (Blueprint $table) {
            $table->string('second_column')->nullable();
        });
        $this->assertTrue(hasColumn(static::TABLE, 'second_column'), 'the column added, in the same request');
        $this->nextRequest();
        $this->assertTrue(hasColumn(static::TABLE, 'second_column'), 'the column added, in the next request');

        // a column dropped
        Schema::table(static::TABLE, function (Blueprint $table) {
            $table->dropColumn('first_column');
        });
        $this->assertFalse(hasColumn(static::TABLE, 'first_column'), 'the column dropped, in the same request');
        $this->nextRequest();
        $this->assertFalse(hasColumn(static::TABLE, 'first_column'), 'the column dropped, in the next request');
        $this->assertTrue(hasColumn(static::TABLE, 'second_column'));

        // a column renamed
        Schema::table(static::TABLE, function (Blueprint $table) {
            $table->renameColumn('second_column', 'third_column');
        });
        $this->nextRequest();
        $this->assertFalse(hasColumn(static::TABLE, 'second_column'));
        $this->assertTrue(hasColumn(static::TABLE, 'third_column'));

        // the table dropped
        Schema::drop(static::TABLE);
        $this->assertFalse(hasColumn(static::TABLE, 'third_column'), 'the table dropped, in the same request');
        $this->assertFalse(hasTable(static::TABLE), 'the table dropped, in the same request');
        $this->nextRequest();
        $this->assertFalse(hasColumn(static::TABLE, 'third_column'), 'the table dropped, in the next request');
        $this->assertFalse(hasTable(static::TABLE), 'the table dropped, in the next request');
        $this->assertFalse(SchemaColumns::hasTable(static::TABLE));
        $this->nextRequest();
        $this->assertSame([], $this->schemaQueriesOf(fn () => $this->assertFalse(hasTable(static::TABLE))), 'kept from the request before');
    }

    /**
     * A log table asked by every request (DataAccessLog::tableExists() and the like): renamed away
     * and back (as dropped and made), seen at once.
     *
     * @dataProvider useCache
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('useCache')]
    public function testALogTable(bool $useCache): void
    {
        config(['exment.use_cache' => $useCache]);
        System::clearCache();
        $this->nextRequest();
        DataAccessLog::resetTableExists();
        $this->assertTrue(DataAccessLog::tableExists());

        $this->nextRequest();
        DataAccessLog::resetTableExists();
        $this->assertSame([], $this->schemaQueriesOf(fn () => $this->assertTrue(DataAccessLog::tableExists())), 'kept from the request before');

        Schema::rename('data_access_logs', static::MOVED_LOG_TABLE);
        try {
            DataAccessLog::resetTableExists();
            $this->assertFalse(DataAccessLog::tableExists(), 'the table gone, in the same request');
            $this->nextRequest();
            DataAccessLog::resetTableExists();
            $this->assertFalse(DataAccessLog::tableExists(), 'the table gone, in the next request');
        } finally {
            Schema::rename(static::MOVED_LOG_TABLE, 'data_access_logs');
        }
        DataAccessLog::resetTableExists();
        $this->assertTrue(DataAccessLog::tableExists(), 'the table back, in the same request');
        $this->nextRequest();
        DataAccessLog::resetTableExists();
        $this->assertTrue(DataAccessLog::tableExists(), 'the table back, in the next request');
    }

    /**
     * @dataProvider useCache
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('useCache')]
    public function testAMigration(bool $useCache): void
    {
        config(['exment.use_cache' => $useCache]);
        System::clearCache();
        $this->nextRequest();
        $this->assertFalse(hasColumn(static::MIGRATED_TABLE, 'migrated_column'));
        $this->nextRequest();
        $this->assertFalse(hasColumn(static::MIGRATED_TABLE, 'migrated_column'));

        $this->migrationDir = storage_path('framework/testing/hascolumn-migrations-' . uniqid());
        \File::ensureDirectoryExists($this->migrationDir);
        \File::put(path_join($this->migrationDir, '2099_01_01_000000_hascolumn_cache_test.php'), <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('exm_test_hascolumn_migrated', function (Blueprint $table) {
            $table->increments('id');
            $table->string('migrated_column')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('exm_test_hascolumn_migrated');
    }
};
PHP);
        $this->assertSame(0, \Artisan::call('migrate', ['--path' => $this->migrationDir, '--realpath' => true, '--force' => true]), \Artisan::output());
        $this->assertTrue(hasColumn(static::MIGRATED_TABLE, 'migrated_column'), 'after the migration, in the same process');
        $this->nextRequest();
        $this->assertTrue(hasColumn(static::MIGRATED_TABLE, 'migrated_column'), 'after the migration, in the next request');

        $this->assertSame(0, \Artisan::call('migrate:rollback', ['--path' => $this->migrationDir, '--realpath' => true, '--force' => true]), \Artisan::output());
        $this->assertFalse(hasColumn(static::MIGRATED_TABLE, 'migrated_column'), 'after the rollback');
        $this->nextRequest();
        $this->assertFalse(hasColumn(static::MIGRATED_TABLE, 'migrated_column'), 'after the rollback, in the next request');
    }

    /**
     * A table of Exment made, a column of it made searchable (its index column added) and deleted
     * (dropped).
     *
     * @dataProvider useCache
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('useCache')]
    public function testAColumnOfExment(bool $useCache): void
    {
        config(['exment.use_cache' => $useCache]);
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearCache();
        $this->nextRequest();

        $this->customTableName = 'hcc_' . substr(md5(uniqid('', true)), 0, 8);
        $table = new CustomTable();
        $table->table_name = $this->customTableName;
        $table->table_view_name = $this->customTableName;
        $table->save();
        $dbTable = getDBTableName($table);

        $column = new CustomColumn();
        $column->custom_table_id = $table->id;
        $column->column_name = 'memo';
        $column->column_view_name = 'memo';
        $column->column_type = ColumnType::TEXT;
        $column->options = ['index_enabled' => '0'];
        $column->save();
        $indexColumn = 'column_' . $column->suuid;

        $this->nextRequest();
        $this->assertTrue(hasColumn($dbTable, 'id'), 'the table of the values made');
        $this->assertFalse(hasColumn($dbTable, $indexColumn));
        $this->nextRequest();
        $this->assertFalse(hasColumn($dbTable, $indexColumn), 'kept as not there');

        // made searchable: the index column is added
        /** @var CustomColumn $column */
        $column = CustomColumn::query()->findOrFail($column->id);
        $column->setOption('index_enabled', '1');
        $column->save();
        $this->assertTrue(hasColumn($dbTable, $indexColumn), 'the index column added, in the same request');
        $this->nextRequest();
        $this->assertTrue(hasColumn($dbTable, $indexColumn), 'the index column added, in the next request');

        // deleted: the index column is dropped
        $column->delete();
        $this->assertFalse(hasColumn($dbTable, $indexColumn), 'the index column dropped, in the same request');
        $this->nextRequest();
        $this->assertFalse(hasColumn($dbTable, $indexColumn), 'the index column dropped, in the next request');
    }
}
