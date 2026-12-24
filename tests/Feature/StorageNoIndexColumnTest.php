<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\PhysicalTextSearch;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Services\ViewFilter\ViewFilterBase;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;

/**
 * A table with typed columns only gets no index column (column_<suuid>) that would be NULL in every row: 2,306 of the
 * 65,535 bytes a row may have on MySQL / MariaDB. Its lists, filters and sorts answer as a JSON table's; a table that has
 * them works on, and gets them back on the way to JSON.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageNoIndexColumnTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!StorageDefaults::driverSupported()) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column', 'exment.storage_physical_only' => true]);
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

    /**
     * @param array<int, array{0: string, 1: string, 2?: array<string, mixed>}> $columns
     * @param string|null $made the mode it is made in, when not the one asked for
     */
    private function import(string $mode, array $columns, ?string $made = null): CustomTable
    {
        $name = 'hyb_noidx_' . substr(md5(uniqid('', true)), 0, 6);
        (new TemplateImporter())->setStorageMode($mode)->import(['custom_tables' => [[
            'table_name' => $name, 'table_view_name' => $name, 'description' => '', 'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
            'custom_columns' => array_map(fn ($c) => ['column_name' => $c[0], 'column_view_name' => $c[0], 'column_type' => $c[1], 'options' => $c[2] ?? []], $columns),
        ]]]);
        $table = $this->fresh($name);
        $this->assertSame($made ?? $mode, TableStorage::fresh($table)->mode());
        return $table;
    }

    private const CHOICES = ['select_item' => "未着手\n作業中\n完了\nDone\ndone"];

    /** @return array<string, mixed> what the column answers: filters, the order, the groups, the unique check, the keys of an import */
    private function answers(CustomTable $table, string $column): array
    {
        $out = [];
        $index = array_flip(array_map('intval', $table->getValueModel()->query()->orderBy('id')->pluck('id')->all()));
        $rows = fn ($query): array => array_map(fn ($id) => $index[intval($id)], $query->orderBy(getDBTableName($table) . '.id')->pluck(getDBTableName($table) . '.id')->all());
        foreach ([[FilterOption::EQ, '完了'], [FilterOption::EQ, 'Done'], [FilterOption::NE, 'done'], [FilterOption::SELECT_EXISTS, ['完了', '未着手']], [FilterOption::SELECT_NOT_EXISTS, ['完了']],
            [FilterOption::NULL, null], [FilterOption::NOT_NULL, null], [FilterOption::LIKE, '作業']] as [$option, $value]) {
            $item = $this->column($column, $table)->column_item;
            $query = $table->getValueQuery();
            // @phpstan-ignore-next-line (as a view gives it: a query of records)
            ViewFilterBase::make($option, $item)->setFilter($query, $value);
            $out['filter ' . $option . json_encode($value, JSON_UNESCAPED_UNICODE)] = $rows($query);
        }
        $item = $this->column($column, $table)->column_item;
        foreach (['asc', 'desc'] as $direction) {
            // @phpstan-ignore-next-line (the key of the sort is no literal)
            $out["sort $direction"] = $rows($table->getValueQuery()->orderByRaw($item->getSortWrapTableColumn() . ' ' . $direction));
        }
        $key = $this->column($column, $table)->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL);
        $out['group'] = $table->getValueQuery()->toBase()->select("$key as g")->selectRaw('count(*) as c')->groupBy($key)->get()->map(fn ($r) => strval($r->g) . ':' . $r->c)->sort()->values()->all();
        $out['import'] = array_keys($table->getMatchedCustomValues(['完了', 'Done', 'なし'], "value.$column"));
        sort($out['import']); // which are found: the order is the one the database reads them in
        return $out;
    }

    /** @return array<string, array<int, int>> a number or a date: filtered and sorted */
    private function ordered(CustomTable $table, string $column, string $value): array
    {
        $first = intval($table->getValueModel()->query()->min('id'));
        $rows = fn ($query): array => array_map(fn ($id) => intval($id) - $first, $query->orderBy('id')->pluck('id')->all());
        $item = $this->column($column, $table)->column_item;
        // @phpstan-ignore-next-line (the key of the sort is no literal)
        $out = array_map(fn ($direction) => $rows($table->getValueQuery()->orderByRaw($item->getSortWrapTableColumn() . $direction)), ['asc' => ' asc', 'desc' => ' desc']);
        return $out + ['equal' => $rows($table->getValueQuery()->where($this->column($column, $table)->getQueryKey(), $value))];
    }

    /** The table as the database has it */
    private function created(CustomTable $table): string
    {
        $db = getDBTableName($table);
        return strval(preg_replace('/ AUTO_INCREMENT=\d+/', '', strval(array_values((array)\DB::selectOne("show create table `$db`"))[1] ?? '')));
    }

    /** @return array<string, string> the generated columns of the table => stored or virtual */
    private function generated(CustomTable $table): array
    {
        $out = [];
        foreach (\Illuminate\Support\Facades\DB::connection()->getSchemaBuilder()->getColumns(getDBTableName($table)) as $c) {
            if (!empty($c['generation'])) {
                $out[$c['name']] = strval($c['generation']['type']);
            }
        }
        return $out;
    }

    /** A template with 20 searched choices (the most of the screen) or 20 searched files: typed columns, not JSON; and the way of a column */
    public function testATableWithTwentySearchedColumnsHasTypedColumns(): void
    {
        foreach ([[ColumnType::SELECT, self::CHOICES], [ColumnType::FILE, []]] as [$type, $options]) {
            $table = $this->import(StorageMode::PHYSICAL, array_map(fn ($i) => ["c$i", $type, $options + ['index_enabled' => '1']], range(1, 20)));
            $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
            $this->assertSame([], $this->generated($table));
            foreach ($table->custom_columns as $column) {
                $this->assertTrue(SchemaColumns::leadsIndex(getDBTableName($table), PhysicalNaming::stagingColumn($column)), $column->column_name);
            }
        }
    }

    /** The search index of a choice turned on, off and on again, and a choice, a number, a date, a text: the answers of a JSON table, and an index each */
    public function testAColumnWithoutItsIndexColumnAnswersAsOnAJsonTable(): void
    {
        $rows = [['完了', '10', '2026-01-02', 'b'], ['未着手', '9', '2025-12-31', 'a'], [null, null, null, null], ['Done', '-1', '2026-01-02', 'A'], ['done', '100', '2026-02-01', 'ア'], ['作業中', '9', null, 'あ'], ['完了', '0', '2026-01-02', 'b']];
        /** @var array<string, array<string, mixed>> $answers */
        $answers = [];
        foreach ([StorageMode::JSON, StorageMode::PHYSICAL] as $mode) {
            $search = ['index_enabled' => '1'];
            $table = $this->import($mode, [['choice', ColumnType::SELECT, self::CHOICES + $search], ['n', ColumnType::INTEGER, $search], ['day', ColumnType::DATE, $search], ['title', ColumnType::TEXT, $search], ['later', ColumnType::SELECT, self::CHOICES]]);
            foreach ($rows as [$choice, $n, $day, $title]) {
                $table->getValueModel()->setValue(['choice' => $choice, 'n' => $n, 'day' => $day, 'title' => $title, 'later' => $choice])->save();
            }
            foreach (['1', '0', '1'] as $step => $on) {
                $this->column('later', $this->fresh($table->table_name))->setOption('index_enabled', $on)->save();
                $table = $this->fresh($table->table_name);
                foreach (['choice', 'title', 'later'] as $name) {
                    $answers["$name $step"][$mode] = $this->answers($table, $name);
                }
                foreach (['n' => '9', 'day' => '2026-01-02'] as $name => $value) {
                    $answers["$name $step"][$mode] = $this->ordered($table, $name, $value);
                }
                $answers["free words $step"][$mode] = $table->searchValue('完了')->pluck('id')->sort()->map(fn ($id) => intval($id) - intval($table->getValueModel()->query()->min('id')))->values()->all();
                if ($mode === StorageMode::PHYSICAL) {
                    $this->assertSame([PhysicalNaming::virtualColumn($this->column('title', $table))], array_keys($this->generated($table)), 'only the one a long text is sorted by');
                    // (turned off: the index stays while the table has room for it)
                    $this->assertTrue(SchemaColumns::leadsIndex(getDBTableName($table), PhysicalNaming::stagingColumn($this->column('later', $table))));
                }
            }
        }
        foreach ($answers as $what => $byMode) {
            $this->assertCount(2, $byMode, $what);
            [$json, $typed] = array_values($byMode);
            $this->assertSame($json, $typed, $what);
        }
    }

    /** 64 indexes: the search index of another column turned off makes room, as the refusal says */
    public function testTheSearchIndexTurnedOffMakesRoomForAnother(): void
    {
        $search = ['index_enabled' => '1'];
        $table = $this->import(StorageMode::PHYSICAL, [['unique', ColumnType::SELECT, self::CHOICES + $search + ['unique' => '1']], ['first', ColumnType::SELECT, self::CHOICES + $search], ['title', ColumnType::TEXT, $search]]);
        $db = getDBTableName($table);
        for ($i = count(\DB::connection()->getSchemaBuilder()->getIndexes($db)); $i < 64; $i++) {
            \DB::statement("create index hand_$i on `$db` (id, created_at)");
        }
        $add = function (string $name, string $type = ColumnType::SELECT) use ($table, $search): ?string {
            try {
                CustomColumn::create(['custom_table_id' => $this->fresh($table->table_name)->id, 'column_name' => $name, 'column_view_name' => $name, 'column_type' => $type, 'options' => ($type === ColumnType::SELECT ? self::CHOICES : []) + $search]);
                return null;
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                return $ex->reason();
            }
        };
        $this->assertSame(strval(exmtrans('storage_conversion.message_too_many_indexes')), $add('second'));
        // a column with "no duplicates" keeps its index
        $this->column('unique', $this->fresh($table->table_name))->setOption('index_enabled', '0')->save();
        $this->assertSame(strval(exmtrans('storage_conversion.message_too_many_indexes')), $add('beside_unique'));
        $this->column('first', $this->fresh($table->table_name))->setOption('index_enabled', '0')->save();
        // a long text needs two and only one can go: refused, and nothing went
        $before = $this->created($table);
        $this->assertSame(strval(exmtrans('storage_conversion.message_too_many_indexes')), $add('memo', ColumnType::TEXT));
        $this->assertSame($before, $this->created($table));
        $this->assertNull($add('second'));
        $this->assertSame(strval(exmtrans('storage_conversion.message_too_many_indexes')), $add('third'));
        $table = $this->fresh($table->table_name);
        foreach (['unique' => true, 'first' => false, 'second' => true] as $name => $has) {
            $this->assertSame($has, SchemaColumns::leadsIndex($db, PhysicalNaming::stagingColumn($this->column($name, $table))), $name);
        }
    }

    /** A table of a release candidate, with its empty index columns: it works on with a new column, nothing is told missing; exment:update takes them away */
    public function testATableMadeBeforeWorksOn(): void
    {
        $search = ['index_enabled' => '1'];
        config(['exment.storage_no_index_column' => false]);
        $table = $this->import(StorageMode::PHYSICAL, [['choice', ColumnType::SELECT, self::CHOICES + $search], ['n', ColumnType::INTEGER, $search], ['title', ColumnType::TEXT, $search]]);
        config(['exment.storage_no_index_column' => true]);
        $this->assertCount(3, $this->generated($table));
        CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => 'later', 'column_view_name' => 'later', 'column_type' => ColumnType::SELECT, 'options' => self::CHOICES + $search]);
        $table = $this->fresh($table->table_name);
        $db = getDBTableName($table);
        $this->assertCount(3, $this->generated($table));
        foreach (['完了', 'Done', null, '作業中', '完了'] as $i => $text) {
            $table->getValueModel()->setValue(['choice' => $text, 'later' => $text, 'n' => strval($i), 'title' => $text])->save();
        }
        $all = fn (CustomTable $table): array => ['n' => $this->ordered($table, 'n', '3')] + array_combine(['choice', 'title', 'later'], array_map(fn ($name) => $this->answers($table, $name), ['choice', 'title', 'later']));
        $before = $all($table);
        $this->assertSame($before['choice'], $before['later']);
        $indexer = app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class);
        $quiet = function (CustomTable $table) use ($indexer): void {
            $this->assertSame([], array_filter((new \Exceedone\Exment\Services\SystemRequire\Tuning\IndexMissingTuning())->missing(), fn ($name) => str_contains($name, $table->table_view_name)));
            $this->assertSame([], PhysicalTextSearch::collationChanges($table));
            $this->assertSame([], \Exceedone\Exment\Services\Storage\TextCollationCheck::mismatches($table));
            $this->assertNotContains($table->table_name, $indexer->makeSortColumnsOnUpdate());
        };
        $quiet($table);
        // what each index column holds: nothing for the ones made from the JSON; the text's is made from the typed column and is read
        $held = function (CustomTable $table) use ($db): array {
            $there = SchemaColumns::listing($db);
            $names = array_filter(['choice', 'n', 'title', 'later'], fn ($name) => in_array(PhysicalNaming::virtualColumn($this->column($name, $table)), $there, true));
            return array_combine($names, array_map(fn ($name) => intval(((array)\DB::selectOne('select count(`' . PhysicalNaming::virtualColumn($this->column($name, $table)) . "`) as c from `$db`"))['c']), $names));
        };
        $this->assertSame(['choice' => 0, 'n' => 0, 'title' => 4], $held($table));
        $this->assertContains($table->table_name, $indexer->dropNeedlessIndexColumnsOnUpdate());
        $this->assertNotContains($table->table_name, $indexer->dropNeedlessIndexColumnsOnUpdate());
        $table = $this->fresh($table->table_name);
        $this->assertSame([PhysicalNaming::virtualColumn($this->column('title', $table))], array_keys($this->generated($table)));
        $this->assertSame(['title' => 4], $held($table));
        $this->assertSame($before, $all($table));
        $quiet($table);
        $table->getValueModel()->setValue(['choice' => 'done', 'later' => 'done', 'n' => '7', 'title' => 'x'])->save();
        $after = $all($this->fresh($table->table_name));
        $this->assertSame($after['choice'], $after['later']);
    }

    /** A typed column with another collation than its index column (made before exment:storage-text-collation): the index column stays, it says which one is right */
    public function testAnIndexColumnThatSaysTheCollationStays(): void
    {
        config(['exment.storage_no_index_column' => false]);
        $table = $this->import(StorageMode::PHYSICAL, [['choice', ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']]]);
        config(['exment.storage_no_index_column' => true]);
        $db = getDBTableName($table);
        $pcol = PhysicalNaming::stagingColumn($this->column('choice', $table));
        \DB::statement("alter table `$db` modify `$pcol` varchar(255) character set utf8mb4 collate utf8mb4_unicode_ci null");
        $schema = app(PhysicalSchemaManager::class);
        $this->assertFalse($schema->dropNeedlessIndexColumns($this->fresh($table->table_name)));
        $changes = PhysicalTextSearch::collationChanges($this->fresh($table->table_name));
        $this->assertSame(['choice'], array_column($changes, 'column'));
        \DB::statement(strval(PhysicalTextSearch::alterCollationSql($table, $changes)));
        SchemaColumns::changed();
        $this->assertTrue($schema->dropNeedlessIndexColumns($this->fresh($table->table_name)));
        // the default of the server is another one now: the typed column says how it compares
        \DB::statement("alter table `$db` modify `$pcol` varchar(255) character set utf8mb4 collate utf8mb4_bin null");
        $table = $this->fresh($table->table_name);
        SchemaColumns::changed();
        $this->assertSame([], PhysicalTextSearch::collationChanges($table));
        $this->assertTrue(PhysicalTextSearch::ready($this->column('choice', $table), true));
    }

    /** MariaDB takes more columns than a full record has room for: the page of such a table with typed columns does not say that it stays JSON */
    public function testATypedTableIsNotSaidToStayJson(): void
    {
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $tables = array_map(fn ($mode) => $this->import($mode, [['choice', ColumnType::SELECT, self::CHOICES]]), [StorageMode::JSON => StorageMode::JSON, StorageMode::PHYSICAL => StorageMode::PHYSICAL]);
        // the plan of a table over the limits
        $this->app->bind(PhysicalSchemaManager::class, fn ($app) => new class ($app->make(\Exceedone\Exment\Services\Storage\ConversionAvailability::class)) extends PhysicalSchemaManager {
            public function plan(CustomTable $table): \Exceedone\Exment\Services\Storage\PhysicalSchemaPlan
            {
                $plan = parent::plan($table);
                $over = array_map(fn ($code) => ['code' => $code, 'message' => $code], ['too_many_columns', 'row_size_exceeded', 'inrow_size_exceeded']);
                return new \Exceedone\Exment\Services\Storage\PhysicalSchemaPlan($plan->dbTableName(), $plan->columns(), array_merge($plan->blockers(), $over), $plan->warnings(), $plan->limits(), $plan->valueOriginal());
            }
        });
        foreach ([StorageMode::JSON => true, StorageMode::PHYSICAL => false] as $mode => $says) {
            $table = $this->fresh($tables[$mode]->table_name);
            $page = strval($this->get(admin_url("storage_conversion/{$table->id}"))->assertOk()->getContent());
            foreach (['too_many_columns', 'row_size_exceeded', 'inrow_size_exceeded'] as $code) {
                $this->assertSame($says, str_contains($page, e(strval(exmtrans("storage_conversion.blocker_text.$code")))), "$mode $code");
            }
        }
    }

    /** The page of the conversion of a 7.3 table with 20 searched choices says that it stays JSON, and that it can be used as before */
    public function testTheRefusedConversionSaysThatTheTableCanBeUsed(): void
    {
        $table = $this->import(StorageMode::JSON, array_map(fn ($i) => ["c$i", ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']], range(1, 20)));
        $table->getValueModel()->setValue(['c1' => '完了'])->save();
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $words = strval(exmtrans('storage_conversion.blocker_text.row_size_exceeded'));
        $this->assertStringContainsString('テーブルは JSON のまま、これまでどおり使えます', strval(trans('exment::exment.storage_conversion.blocker_text.row_size_exceeded', [], 'ja')));
        $this->assertStringContainsString(e($words), strval($this->get(admin_url("storage_conversion/{$table->id}"))->assertOk()->getContent()));
        $table = $this->fresh($table->table_name);
        $this->assertTrue(TableStorage::fresh($table)->isJson());
        $table->getValueModel()->setValue(['c1' => 'Done'])->save();
        $this->assertSame(['完了', 'Done'], $table->getValueModel()->query()->orderBy('id')->get()->map(fn ($record) => $record->getValue('c1'))->all());
    }

    /** 24 searched choices made here go back to JSON: the typed columns make room for the index columns */
    public function testATableMadeHereGoesBackToJson(): void
    {
        $columns = [];
        for ($i = 1; $i <= 24; $i++) {
            $columns[] = ["c$i", ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']];
        }
        $table = $this->import(StorageMode::PHYSICAL, $columns);
        foreach (['完了', 'Done', null, '作業中', '完了'] as $text) {
            $table->getValueModel()->setValue(['c1' => $text, 'c24' => $text])->save();
        }
        $expected = [$this->answers($table, 'c1'), $this->answers($table, 'c24')];
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:storage-clean', ['table' => $table->table_name, '--force' => true, '--rehydrate' => true]), \Illuminate\Support\Facades\Artisan::output());
        $table = $this->fresh($table->table_name);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        $this->assertTrue(hasColumn(getDBTableName($table), PhysicalNaming::virtualColumn($this->column('c24', $table))));
        $this->assertSame($expected, [$this->answers($table, 'c1'), $this->answers($table, 'c24')]);
    }

    /** More searched columns than the row, or the 64 indexes, of a JSON table have room for: refused in words, the table is as it was, and works on */
    public function testAWayBackWithoutRoomChangesNothing(): void
    {
        $columns = array_map(fn ($i) => ["c$i", ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']], range(1, 24));
        foreach (['the row' => 27, 'the indexes' => 40] as $limit => $searched) {
            $table = $this->import(StorageMode::PHYSICAL, array_merge([['title', ColumnType::TEXT, ['index_enabled' => '1']]], $columns));
            for ($i = 25; $i <= $searched; $i++) {
                CustomColumn::create(['custom_table_id' => $this->fresh($table->table_name)->id, 'column_name' => "c$i", 'column_view_name' => "c$i", 'column_type' => ColumnType::SELECT, 'options' => self::CHOICES + ['index_enabled' => '1']]);
            }
            $table = $this->fresh($table->table_name);
            $table->getValueModel()->setValue(['title' => 'a', 'c1' => '完了'])->save();
            $before = $this->created($table);
            try {
                app(\Exceedone\Exment\Services\Storage\StorageTransitions::class)->startRehydrate($table);
                $this->fail('the way back was not refused');
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                $this->assertSame(strval(exmtrans('storage_conversion.message_back_without_room')), $ex->reason(), $limit);
                $this->assertSame($limit === 'the indexes', isset($ex->details()['indexes']));
            }
            $this->assertSame($before, $this->created($table), $limit);
            $table = $this->fresh($table->table_name);
            $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
            $table->getValueModel()->query()->first()->setValue(['c1' => 'Done'])->save();
            $this->assertSame('Done', $this->fresh($table->table_name)->getValueModel()->query()->first()->getValue('c1'));
        }
    }

    /**
     * On the way back to JSON (rehydrating) the index columns of the JSON are needed again: neither exment:storage-reindex nor
     * exment:update takes them away. Without the copy the numeric index columns go too.
     */
    public function testTheIndexColumnsOfTheJsonStayOnTheWayBack(): void
    {
        $table = $this->import(StorageMode::PHYSICAL, [['title', ColumnType::TEXT, ['index_enabled' => '1']], ['choice', ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']]]);
        $table->getValueModel()->setValue(['title' => 'a', 'choice' => '完了'])->save();
        $transitions = app(\Exceedone\Exment\Services\Storage\StorageTransitions::class);
        $transitions->startRehydrate($this->fresh($table->table_name));
        $table = $this->fresh($table->table_name);
        $this->assertSame(StorageState::REHYDRATING, TableStorage::fresh($table)->state());
        $before = $this->generated($table);
        $this->assertCount(2, $before);
        $schema = app(PhysicalSchemaManager::class);
        $this->assertFalse($schema->dropNeedlessIndexColumns($table));
        \Artisan::call('exment:storage-reindex', ['table' => $table->table_name]);
        app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->dropNeedlessIndexColumnsOnUpdate();
        $this->assertSame($before, $this->generated($this->fresh($table->table_name)));
    }

    /** A JSON table with a searched number (and its numeric index column) converted, its copy taken out: no empty index column is left */
    public function testNoIndexColumnOfTheJsonIsLeftWithoutTheCopy(): void
    {
        $table = $this->import(StorageMode::JSON, [['n', ColumnType::INTEGER, ['index_enabled' => '1']], ['title', ColumnType::TEXT, ['index_enabled' => '1']], ['choice', ColumnType::SELECT, self::CHOICES + ['index_enabled' => '1']]]);
        $name = $table->table_name;
        \Artisan::call('exment:index-numeric', ['table' => $name]);
        $numeric = \Exceedone\Exment\Services\Search\NumericIndexColumn::name($this->column('n', $table));
        $this->assertArrayHasKey($numeric, $this->generated($this->fresh($name)));
        $table->getValueModel()->setValue(['n' => '5', 'title' => 'a', 'choice' => '完了'])->save();
        $this->toPhysicalRead($this->fresh($name));
        $this->assertFalse(app(PhysicalSchemaManager::class)->dropNeedlessIndexColumns($this->fresh($name)), 'with the copy they are made from it');
        $this->assertSame(0, \Artisan::call('exment:storage-clean', ['table' => $name, '--force' => true]), \Artisan::output());
        $table = $this->fresh($name);
        $this->assertSame([PhysicalNaming::virtualColumn($this->column('title', $table)) => 'virtual'], $this->generated($table));
        // their indexes were (column, deleted_at, id): nothing of them is left
        $this->assertSame([], \Exceedone\Exment\Services\Storage\IndexesOfColumns::left(getDBTableName($table)));
    }
}
