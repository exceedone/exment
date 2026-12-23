<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewSort;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * A list sorted by a text column (PhysicalTextSearch::sortKey): the same records in the same order on a JSON table (as in
 * 7.3), on a table with typed columns and the JSON copy, and on one with typed columns only; read from an index, not from
 * every record. And the column it is sorted by through the life of a column and of a table.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageTextSortTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!StorageDefaults::driverSupported()) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column']);
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    private function column(string $name, CustomTable $table): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        return $column;
    }

    private function table(string $state): CustomTable
    {
        config(['exment.storage_physical_only' => $state === StorageState::CLEANED]);
        $name = 'hyb_tsort_' . substr(md5(uniqid('', true)), 0, 6);
        CustomTable::create(['table_name' => $name, 'table_view_name' => $name, 'options' => ['search_enabled' => 1]]);
        $table = $this->fresh($name);
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $modelClass */
        $modelClass = ltrim(strval(getModelName($table, true)), '\\');
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$name => $modelClass]);
        $table->createTable();
        if ($state !== StorageState::JSON) {
            $this->assertNull(NewTableStorage::apply($this->fresh($name), StorageMode::PHYSICAL, 1));
        }
        foreach (['title' => ColumnType::TEXT, 'memo' => ColumnType::TEXTAREA] as $column => $type) {
            CustomColumn::create(['custom_table_id' => $this->fresh($name)->id, 'column_name' => $column, 'column_view_name' => $column,
                'column_type' => $type, 'options' => ['index_enabled' => '1']]);
        }
        $table = $this->fresh($name);
        $this->assertSame($state, TableStorage::fresh($table)->state());
        return $table;
    }

    /**
     * The texts in the order they are saved. On MariaDB none that differs only after 256 characters: the sort of a page
     * without an index compares max_sort_length (1,024) bytes there. That is 341 characters of an index column (a JSON
     * table, 7.3) and 256 of a typed column, which a table is sorted by before its index columns are made from the typed
     * ones. Whether MariaDB sorts a page so or whole (then all of the text counts) it decides by the limit: 11.4 also for
     * the 1,000 of the whole list here, 10.11 not.
     *
     * @return array<int, string|null>
     */
    private static function texts(): array
    {
        $end = PhysicalSchemaManager::driverFamily() === 'mariadb' ? 255 : 768;
        $long = str_repeat('長い文 ', 60); // 240 characters: the first 255 are the same below
        return ['b', 'B', 'a', 'A', 'ａ', 'Ａ', 'ab', 'a b', null, '', 'あ', 'ア', 'ｱ', 'が', 'か', 'ガ', '亜', '1', '10', '2', '１', 'é', 'e', 'Z', 'z', '-', '_', '%',
            $long . str_repeat('x', 15) . 'b', $long . str_repeat('x', 15) . 'a', $long . str_repeat('x', 15) . 'B', $long,
            str_repeat('y', $end) . 'b', str_repeat('y', $end) . 'a', str_repeat('y', $end - 1) . 'z', str_repeat('y', 3000),
            '会議😀', '会議😁', '会議?', '会議', '会議A', 'same', 'same', 'same', 'Same', null, 'a', ' a', 'a '];
    }

    /** @return array<int, int> id => the number of the text */
    private function fill(CustomTable $table): array
    {
        $ids = [];
        foreach (self::texts() as $i => $text) {
            $model = $table->getValueModel();
            $model->setValue('title', $text)->setValue('memo', $text)->save();
            $ids[intval($model->id)] = $i;
        }
        return $ids;
    }

    private function sortedBy(CustomTable $table, string $column, int $sort): CustomView
    {
        $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => 'sort ' . substr(md5(uniqid('', true)), 0, 8),
            'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT]);
        $order = new CustomViewSort();
        $order->custom_view_id = $view->id;
        $order->view_column_type = ConditionType::COLUMN;
        $order->view_column_table_id = $table->id;
        $order->view_column_target_id = $this->column($column, $table)->id;
        $order->sort = $sort;
        $order->priority = 1;
        $order->save();
        System::clearCache();
        System::clearRequestSession();
        $found = CustomView::find($view->id);
        $this->assertInstanceOf(CustomView::class, $found);
        return $found;
    }

    /**
     * The ids of the pages of the list of the view, as the grid asks for them (the id last, in the same direction).
     *
     * @param 'asc'|'desc' $direction
     * @return array<int, int>
     */
    private function pages(CustomTable $table, CustomView $view, string $direction, int $size): array
    {
        $ids = [];
        for ($page = 1; $page < 100; $page++) {
            $query = $this->fresh($table->table_name)->getValueQuery();
            $view->filterSortModel($query);
            $found = $query->orderBy(getDBTableName($table) . '.id', $direction)->forPage($page, $size)->pluck('id')->all();
            if (count($found) === 0) {
                break;
            }
            $ids = array_merge($ids, array_map('intval', $found));
        }
        return $ids;
    }

    public function testTheOrderIsTheOneOfAJsonTable(): void
    {
        /** @var array<string, array<string, array<int, string>>> $orders */
        $orders = [];
        foreach ([StorageState::JSON, StorageState::PHYSICAL_READ, StorageState::CLEANED] as $state) {
            $table = $this->table($state);
            $ids = $this->fill($table);
            foreach (['title', 'memo'] as $column) {
                foreach ([1 => 'asc', -1 => 'desc'] as $sort => $direction) {
                    $view = $this->sortedBy($table, $column, $sort);
                    $rows = $this->pages($table, $view, $direction, 7);
                    $this->assertCount(count($ids), array_unique($rows), "$state $column $direction: each record once");
                    $this->assertSame($rows, $this->pages($table, $view, $direction, 1000), "$state $column $direction: the pages are parts of the whole list");
                    $orders["$column $direction"][$state] = array_map(fn ($id) => $ids[$id] . ':' . mb_substr(strval(self::texts()[$ids[$id]]), 0, 12), $rows);
                }
            }
        }
        $this->assertCount(4, $orders);
        foreach ($orders as $what => $byState) {
            foreach ([StorageState::PHYSICAL_READ, StorageState::CLEANED] as $state) {
                $this->assertSame($byState[StorageState::JSON] ?? null, $byState[$state] ?? false, "$what: $state as JSON");
            }
        }
    }

    /** The records the database reads for the first page of the sorted list: a page, not the table. */
    public function testAPageIsReadFromTheIndex(): void
    {
        foreach ([StorageState::PHYSICAL_READ, StorageState::CLEANED] as $state) {
            $table = $this->table($state);
            $this->fillMany($table, 3000);
            foreach ([1 => 'asc', -1 => 'desc'] as $sort => $direction) {
                $view = $this->sortedBy($table, 'title', $sort);
                $read = $this->read(fn () => $this->firstPage($table, $view, $direction));
                $this->assertLessThan(300, $read, "$state $direction");
            }
        }
    }

    private function fillMany(CustomTable $table, int $rows): void
    {
        $db = DB::getTablePrefix() . getDBTableName($table);
        $names = [PhysicalNaming::stagingColumn($this->column('title', $table)), PhysicalNaming::stagingColumn($this->column('memo', $table))];
        for ($i = 0; $i < $rows; $i += 500) {
            $values = [];
            for ($k = $i; $k < min($rows, $i + 500); $k++) {
                $text = 'text ' . md5(strval($k));
                $json = TableStorage::fresh($table)->state() === StorageState::CLEANED ? '{}' : json_encode(['title' => $text, 'memo' => $text]);
                $values[] = "('s$k', '$json', '$text', '$text', now(), now())";
            }
            DB::statement("insert into `$db` (suuid, value, `{$names[0]}`, `{$names[1]}`, created_at, updated_at) values " . implode(',', $values));
        }
        DB::statement("analyze table `$db`");
    }

    /**
     * @param 'asc'|'desc' $direction
     * @return array<int, int>
     */
    private function firstPage(CustomTable $table, CustomView $view, string $direction): array
    {
        $query = $table->getValueQuery();
        $view->filterSortModel($query);
        return $query->orderBy(getDBTableName($table) . '.id', $direction)->limit(20)->pluck('id')->all();
    }

    private function read(\Closure $work): int
    {
        $count = fn () => array_sum(array_map(fn ($row) => intval(array_values((array)$row)[1]), DB::select("show session status like 'Handler_read%'")));
        $work(); // what is read once (the columns of the tables, ...)
        $before = $count();
        $this->assertCount(20, $work());
        return $count() - $before;
    }

    private function madeFromTyped(CustomTable $table, string $column): bool
    {
        System::clearRequestSession();
        return in_array(PhysicalNaming::virtualColumn($this->column($column, $table)), SchemaColumns::generatedFromTyped(getDBTableName($table)), true);
    }

    /** The search index turned off and on, a column retyped and deleted, the table given back to JSON and cleaned again. */
    public function testTheColumnFollowsTheLifeOfTheColumnAndOfTheTable(): void
    {
        $table = $this->table(StorageState::CLEANED);
        $db = getDBTableName($table);
        $name = $table->table_name;
        $this->assertTrue($this->madeFromTyped($table, 'title'));

        foreach (['0' => false, '1' => true] as $on => $there) {
            $column = $this->column('title', $this->fresh($name));
            $column->setOption('index_enabled', strval($on));
            $column->save();
            $this->assertSame($there, hasColumn($db, PhysicalNaming::virtualColumn($column)));
        }
        $table = $this->fresh($name);
        $this->assertTrue($this->madeFromTyped($table, 'title'));

        // another type while it holds no value, and back
        foreach ([ColumnType::INTEGER, ColumnType::TEXT] as $type) {
            $column = $this->column('memo', $this->fresh($name));
            $column->column_type = $type;
            $column->save();
        }
        $table = $this->fresh($name);
        $this->assertTrue($this->madeFromTyped($table, 'memo'));
        $this->assertTrue(SchemaColumns::leadsIndex($db, PhysicalNaming::stagingColumn($this->column('memo', $table))));
        $ids = $this->fill($table);
        $view = $this->sortedBy($table, 'title', 1);
        $memo = $this->sortedBy($table, 'memo', 1);
        $order = $this->pages($table, $view, 'asc', 1000);
        $this->assertCount(count($ids), $order);
        $this->assertSame($order, $this->pages($table, $memo, 'asc', 1000));

        // to JSON and back: made from the JSON while the copy is there, from the typed column without it
        $this->assertSame(0, Artisan::call('exment:storage-clean', ['table' => $name, '--rehydrate' => true, '--force' => true]), Artisan::output());
        $table = $this->fresh($name);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        $this->assertFalse($this->madeFromTyped($table, 'title'));
        $this->assertSame($order, $this->pages($table, $view, 'asc', 1000));

        $column = $this->column('memo', $table);
        $pcol = PhysicalNaming::stagingColumn($column);
        $column->delete();
        System::clearRequestSession();
        $this->assertFalse(hasColumn($db, $pcol));
        $this->assertFalse(hasColumn($db, PhysicalNaming::virtualColumn($column)));
    }

    /** A table of a release candidate: its index column is made from the (empty) JSON. Sorted right, and made on the update. */
    public function testATableMadeBeforeIsSortedRightAndIsBroughtUpToDate(): void
    {
        $table = $this->table(StorageState::CLEANED);
        $ids = $this->fill($table);
        $view = $this->sortedBy($table, 'title', 1);
        $order = $this->pages($table, $view, 'asc', 1000);
        app(PhysicalSchemaManager::class)->restoreIndexColumns($table);
        $this->assertFalse($this->madeFromTyped($table, 'title'));
        // by the typed column: as on a JSON table, but for an emoji ('?' there)
        $texts = self::texts();
        $plain = fn (array $rows): array => array_values(array_filter($rows, fn ($id) => mb_substr(strval($texts[$ids[$id]]), 0, 3) !== '会議😀' && mb_substr(strval($texts[$ids[$id]]), 0, 3) !== '会議😁'));
        $this->assertSame($plain($order), $plain($this->pages($table, $view, 'asc', 1000)), 'sorted by the typed column');

        $this->assertContains($table->table_name, app(StorageAutoIndexer::class)->makeSortColumnsOnUpdate(10), 'too many records: told');
        $this->assertFalse($this->madeFromTyped($table, 'title'));
        $this->assertNotContains($table->table_name, app(StorageAutoIndexer::class)->makeSortColumnsOnUpdate());
        $this->assertTrue($this->madeFromTyped($table, 'title'));
        $this->assertTrue($this->madeFromTyped($table, 'memo'));
        $this->assertSame($order, $this->pages($table, $view, 'asc', 1000));
    }

    /** Stopped between two statements (a lock wait that ended, a killed process): run again, everything is there. */
    public function testAStoppedChangeIsFinishedByTheNextRun(): void
    {
        $table = $this->table(StorageState::CLEANED);
        $this->fill($table);
        $db = getDBTableName($table);
        $wrapped = '`' . DB::getTablePrefix() . $db . '`';
        $name = PhysicalNaming::virtualColumn($this->column('title', $table));
        $schema = app(PhysicalSchemaManager::class);
        $indexer = app(StorageAutoIndexer::class);
        $stops = [
            'the column is there, its index not' => "alter table $wrapped drop index `index_$name`",
            'dropped, not made again' => "alter table $wrapped drop column `$name`",
        ];
        foreach ($stops as $what => $sql) {
            DB::statement($sql);
            $this->assertContains($table->table_name, $indexer->makeSortColumnsOnUpdate(10), "$what: told");
            $this->assertNotContains($table->table_name, $indexer->makeSortColumnsOnUpdate(), $what);
            $this->assertTrue($this->madeFromTyped($table, 'title'), $what);
            $this->assertTrue(SchemaColumns::leadsIndex($db, $name), $what);
        }
        // back to JSON: the index columns from the JSON, also one that a stopped run left dropped, or without its index
        foreach (['made from the typed column' => null] + $stops as $what => $sql) {
            if ($sql !== null) {
                DB::statement($sql);
            }
            $schema->restoreIndexColumns($this->fresh($table->table_name));
            $this->assertFalse($this->madeFromTyped($table, 'title'), $what);
            $this->assertTrue(hasColumn($db, $name), $what);
            $this->assertTrue(SchemaColumns::leadsIndex($db, $name), $what);
        }
    }

    /** exment:update tells the tables it left: one command for each, in the language of the site; nothing when there is none */
    public function testTheUpdateTellsTheCommandOfEachTable(): void
    {
        $tell = function (array $tables): string {
            $command = app(\Exceedone\Exment\Console\UpdateCommand::class);
            $buffer = new \Symfony\Component\Console\Output\BufferedOutput();
            $command->setOutput(new \Illuminate\Console\OutputStyle(new \Symfony\Component\Console\Input\ArrayInput([]), $buffer));
            (new \ReflectionMethod($command, 'tellTablesToReindex'))->invoke($command, $tables);
            return $buffer->fetch();
        };
        $this->assertSame('', $tell([]));
        foreach (['ja', 'en'] as $locale) {
            app()->setLocale($locale);
            $told = $tell(['sales', 'contact_log']);
            $this->assertStringContainsString(mb_substr(strval(exmtrans('storage_conversion.update_sort_columns')), 0, 10), $told);
            $this->assertSame(['  php artisan exment:storage-reindex sales', '  php artisan exment:storage-reindex contact_log'], array_values(array_filter(array_map('rtrim', explode("\n", $told)), fn ($line) => str_contains($line, 'artisan'))));
        }
    }
}
