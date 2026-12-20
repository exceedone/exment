<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The typed columns of the search index (index_enabled) of a table reading them have an index (the free word search of
 * all data read every row of a new table physical only - the default of 8.0 - once for each column of the search
 * index: `pcol_x LIKE 'word%'` had no index to read).
 *  - a table made physical only gets the indexes when it is published; a column added later, or whose search index is
 *    turned on, when it is saved (StorageAutoIndexer::ensureSearchIndex);
 *  - exment:storage-reindex makes a missing one (a table made before this change);
 *  - the free word search finds what the same search on a JSON table finds, with the index (EXPLAIN), and with as many
 *    queries for 40 rows as for 400.
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh. MySQL and MariaDB.
 */
class StorageSearchIndexTest extends FeatureTestBase
{
    /** @var array<string, string> side => table name (made once per process) */
    private static array $names = [];

    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL and MariaDB only');
        }
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column', 'exment.storage_text_on_pcol' => true]);
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table, $name);
        return $table;
    }

    private function column(CustomTable $table, string $name): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertInstanceOf(CustomColumn::class, $column, $name);
        return $column;
    }

    private function indexed(CustomTable $table, string $name): bool
    {
        return SchemaColumns::leadsIndex(getDBTableName($table), PhysicalNaming::stagingColumn($this->column($table, $name)));
    }

    /**
     * A JSON table and a table physical only with the same rows: ti (text, search index), si (select, search index),
     * tn (text, no search index).
     *
     * @return array<string, CustomTable> side => table
     */
    private function tables(): array
    {
        if (!empty(self::$names)) {
            return array_map(function ($name) {
                return $this->fresh($name);
            }, self::$names);
        }
        $suffix = substr(md5(uniqid('', true)), 0, 6);
        $tables = [];
        foreach (['json' => StorageMode::JSON, 'physical' => StorageMode::PHYSICAL] as $side => $mode) {
            $name = "hyb_sidx_{$side[0]}_$suffix";
            (new TemplateImporter())->setStorageMode($mode)->import(['custom_tables' => [[
                'table_name' => $name,
                'table_view_name' => $name,
                'description' => '',
                'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
                'custom_columns' => [
                    ['column_name' => 'ti', 'column_view_name' => 'ti', 'column_type' => ColumnType::TEXT, 'options' => ['index_enabled' => '1', 'freeword_search' => '1']],
                    ['column_name' => 'si', 'column_view_name' => 'si', 'column_type' => ColumnType::SELECT, 'options' => ['index_enabled' => '1', 'freeword_search' => '1', 'select_item' => "テスト\nabc"]],
                    ['column_name' => 'tn', 'column_view_name' => 'tn', 'column_type' => ColumnType::TEXT, 'options' => []],
                ],
            ]]]);
            $table = $this->fresh($name);
            $this->assertSame($mode === StorageMode::PHYSICAL, TableStorage::fromModel($table)->readsPhysical(), "$name reads its typed columns");
            self::$names[$side] = $name;
            $tables[$side] = $table;
        }
        return $tables;
    }

    /** Rows until the table has $count: every 7th one begins with テスト, every 5th one is テスト in si. */
    private function fill(CustomTable $table, int $count): void
    {
        $n = $table->getValueQuery()->count();
        for ($i = $n; $i < $count; $i++) {
            $model = $table->getValueModel();
            $model->setValue('ti', ($i % 7 === 0 ? 'テスト ' : 'abc ') . $i);
            $model->setValue('si', $i % 5 === 0 ? 'テスト' : 'abc');
            $model->setValue('tn', 'テスト ' . $i);
            $model->save();
        }
    }

    /**
     * The free word search of all data (the list of one table), as SearchController::getListItem asks it: the values
     * of ti of what it finds, and the queries it ran.
     *
     * @return array{0: array<int, string>, 1: array<int, array{sql: string, bindings: array<mixed>}>}
     */
    private function search(CustomTable $table, string $q): array
    {
        System::clearRequestSession();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        });
        $paginate = $table->searchValue($q, ['paginate' => true, 'maxCount' => 1000, 'searchDocument' => true]);
        $ran = $queries;
        $found = collect($paginate->items())->map(function ($model) {
            return strval($model->getValue('ti')) . '/' . strval($model->getValue('si'));
        })->sort()->values()->all();
        return [$found, $ran];
    }

    public function testATablePhysicalOnlyHasTheIndexesOfItsSearchColumns(): void
    {
        $tables = $this->tables();
        $physical = $tables['physical'];
        $this->assertTrue($this->indexed($physical, 'ti'), 'ti (text, search index): indexed when the table was published');
        $this->assertTrue($this->indexed($physical, 'si'), 'si (select, search index): indexed');
        $this->assertFalse($this->indexed($physical, 'tn'), 'tn (no search index): no index');
    }

    public function testTheFreeWordSearchFindsWhatTheJsonTableFindsWithTheIndex(): void
    {
        $tables = $this->tables();
        foreach ($tables as $table) {
            $this->fill($table, 400);
        }
        $physical = $this->fresh($tables['physical']->table_name);
        $db = getDBTableName($physical);
        DB::statement('ANALYZE TABLE ' . DB::connection()->getQueryGrammar()->wrapTable($db));
        foreach (['テスト', 'abc', 'テスト 14', 'x'] as $q) {
            [$json] = $this->search($this->fresh($tables['json']->table_name), $q);
            [$typed, $queries] = $this->search($this->fresh($physical->table_name), $q);
            $this->assertSame($json, $typed, "'$q': the same records as on the JSON table");
        }

        // the search of the typed column of ti reads its index
        [, $queries] = $this->search($physical, 'テスト');
        $pcol = PhysicalNaming::stagingColumn($this->column($physical, 'ti'));
        $index = PhysicalNaming::stagingIndex($this->column($physical, 'ti'));
        $search = collect($queries)->first(function ($query) use ($pcol) {
            return stripos($query['sql'], 'select count(') !== 0 && strpos($query['sql'], $pcol) !== false && stripos($query['sql'], 'like') !== false;
        });
        $this->assertNotNull($search, 'the free word search reads the typed column of ti');
        $usable = [];
        foreach (DB::select('EXPLAIN ' . $search['sql'], $search['bindings']) as $row) {
            $row = array_change_key_case((array)$row);
            $usable = array_merge($usable, explode(',', strval($row['possible_keys'] ?? '')), [strval($row['key'] ?? '')]);
        }
        $this->assertContains($index, $usable, 'EXPLAIN: the index of the typed column can be read: ' . $search['sql']);
    }

    public function testTheQueriesOfTheSearchDoNotGrowWithTheRows(): void
    {
        $tables = $this->tables();
        $physical = $tables['physical'];
        $this->fill($physical, 40);
        $this->search($this->fresh($physical->table_name), 'テスト'); // the caches of the request
        [, $few] = $this->search($this->fresh($physical->table_name), 'テスト');
        $this->fill($physical, 400);
        $this->search($this->fresh($physical->table_name), 'テスト');
        [, $many] = $this->search($this->fresh($physical->table_name), 'テスト');
        $this->assertSame(count($few), count($many), "the queries of one search with 40 rows and with 400\n"
            . implode("\n", array_column($many, 'sql')));
    }

    public function testAColumnOfTheSearchIndexAddedOrTurnedOnLaterGetsItsIndex(): void
    {
        $physical = $this->tables()['physical'];
        $column = new CustomColumn();
        $column->forceFill([
            'custom_table_id' => $physical->id,
            'column_name' => 'tl',
            'column_view_name' => 'tl',
            'column_type' => ColumnType::TEXT,
            'options' => ['index_enabled' => '1', 'freeword_search' => '1'],
        ]);
        $column->save();
        $physical = $this->fresh($physical->table_name);
        $this->assertTrue($this->indexed($physical, 'tl'), 'a column of the search index added to the table: indexed');

        $tn = $this->column($physical, 'tn');
        $tn->setOption('index_enabled', '1');
        $tn->save();
        $physical = $this->fresh($physical->table_name);
        $this->assertTrue($this->indexed($physical, 'tn'), 'the search index turned on: indexed');
    }

    public function testTheReindexCommandMakesAMissingIndex(): void
    {
        $physical = $this->tables()['physical'];
        $db = getDBTableName($physical);
        $index = PhysicalNaming::stagingIndex($this->column($physical, 'ti'));
        DB::statement('DROP INDEX ' . DB::connection()->getQueryGrammar()->wrap($index) . ' ON ' . DB::connection()->getQueryGrammar()->wrapTable($db));
        $physical = $this->fresh($physical->table_name);
        $this->assertFalse($this->indexed($physical, 'ti'), 'the index dropped (a table made before the change)');

        $this->assertSame(0, \Artisan::call('exment:storage-reindex', ['--all' => true, '--dry-run' => true]), \Artisan::output());
        $this->assertFalse($this->indexed($this->fresh($physical->table_name), 'ti'), 'a dry run changes nothing');

        $this->assertSame(0, \Artisan::call('exment:storage-reindex', ['table' => $physical->table_name]), \Artisan::output());
        $this->assertTrue($this->indexed($this->fresh($physical->table_name), 'ti'), 'exment:storage-reindex made it again');
    }
}
