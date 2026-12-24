<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\IndexesOfColumns;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StagingCleanup;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageJobFailure;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * MySQL does not drop an index with its column when the index has other columns too: it takes the column out, and
 * `index_pcol_x (pcol_x, deleted_at, id)` stays as (deleted_at, id). A table converted, brought back to JSON and converted
 * again gets its indexes again, with an end; a deleted column leaves nothing.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageLeftIndexTest extends FeatureTestBase
{
    use IsolatedStorageFixture;
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        $this->isolatedStorageSetUp();
        if (DB::connection()->getDriverName() === 'sqlsrv') {
            $this->markTestSkipped('SQL Server refuses to drop a column of an index');
        }
    }

    /**
     * The indexes of the table by name; a "left" one is named after a column it does not begin with.
     *
     * @return array{0: array<string, string>, 1: array<int, string>} name => its columns, the names of the left ones
     */
    private function indexes(CustomTable $table): array
    {
        $all = [];
        $left = [];
        foreach (DB::connection()->getSchemaBuilder()->getIndexes(getDBTableName($table)) as $index) {
            $name = strval($index['name']);
            $all[$name] = implode(',', $index['columns']);
            if (preg_match('/^index_((?:pcol|column)_\w+)$/', $name, $m) === 1 && $index['columns'][0] !== $m[1]) {
                $left[] = $name . ' (' . $all[$name] . ')';
            }
        }
        return [$all, $left];
    }

    /**
     * The index job of the conversion page, and each it queues, until the end.
     *
     * @return int how many there were (100: no end)
     */
    private function runIndexJobs(CustomTable $table): int
    {
        Bus::fake([StorageConversionJob::class]);
        StorageConversionJob::enqueue((int)$table->id, StorageConversionJob::OP_INDEX, TableStorage::fresh($table)->generation());
        for ($done = 0; $done < 100; $done++) {
            $jobs = Bus::dispatched(StorageConversionJob::class)->values();
            if ($jobs->count() <= $done) {
                break;
            }
            // as a worker does when it takes the job: the next one may be queued from now
            (new \Illuminate\Bus\UniqueLock(app(\Illuminate\Contracts\Cache\Repository::class)))->release($jobs[$done]);
            $jobs[$done]->handle();
        }
        return $done;
    }

    private function backToJson(CustomTable $table): void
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

    public function testATableConvertedAgainGetsItsIndexesAndTheJobsEnd(): void
    {
        $table = $this->newTable('hyb_left_' . substr(md5(uniqid('', true)), 0, 6), [
            ['label', ColumnType::TEXT, ['index_enabled' => '1']],
            ['num', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        for ($i = 0; $i < 20; $i++) {
            $table->getValueModel()->setValue(['label' => "a$i", 'num' => $i])->save();
        }
        [$before] = $this->indexes($table);
        $first = null;
        for ($time = 1; $time <= 3; $time++) {
            $this->toPhysicalRead($this->fresh($table->table_name));
            $table = $this->fresh($table->table_name);
            $this->assertLessThanOrEqual(3, $this->runIndexJobs($table), "conversion $time: the index jobs");
            [$all, $left] = $this->indexes($table);
            $this->assertSame([], $left, "conversion $time");
            foreach (['label', 'num'] as $name) {
                $pcol = PhysicalNaming::stagingColumn($this->column($table, $name));
                $this->assertSame($pcol, explode(',', $all["index_$pcol"] ?? '')[0], "conversion $time: $name");
            }
            $first = $first ?? $all;
            $this->assertSame($first, $all, "conversion $time: the same indexes as the first time");
            $this->backToJson($table);
            $table = $this->fresh($table->table_name);
            [$json, $left] = $this->indexes($table);
            $this->assertSame([], $left, "back to JSON $time");
            $this->assertSame(array_keys($before), array_keys($json), "back to JSON $time: the indexes of a JSON table");
        }
    }

    /** A table of 8.0 (typed columns only) made a JSON table. */
    public function testATableWithoutTheCopyLeavesNoIndexOnItsWayToJson(): void
    {
        $table = $this->makeTable('only', 'hyb_li_', self::columns());
        $table->getValueModel()->setValue(['searched' => 'a', 'long' => 'b', 'num' => 1])->save();
        $this->assertSame(0, \Artisan::call('exment:storage-clean', ['table' => $table->table_name, '--rehydrate' => true, '--force' => true]));
        $table = $this->fresh($table->table_name);
        $this->runIndexJobs($table);
        $this->backToJson($table);
        [$all, $left] = $this->indexes($table);
        $this->assertSame([], $left);
        $this->assertSame([], array_filter(array_keys($all), fn ($index) => str_contains($index, PhysicalNaming::STAGING_PREFIX)));
    }

    /** @return array<int, array{0: string, 1: string, 2: array<string, mixed>}> */
    private static function columns(): array
    {
        return [
            ['keep', ColumnType::TEXT, []],
            ['searched', ColumnType::TEXT, ['index_enabled' => '1']],
            ['long', ColumnType::TEXTAREA, ['index_enabled' => '1']],
            ['num', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['dec', ColumnType::DECIMAL, ['index_enabled' => '1', 'decimal_digit' => 2]],
            ['day', ColumnType::DATE, ['index_enabled' => '1']],
            ['choice', ColumnType::SELECT, ['index_enabled' => '1', 'select_item' => "a\nb"]],
            ['plain', ColumnType::INTEGER, []],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testADeletedColumnLeavesNoIndex(string $kind): void
    {
        $table = $this->makeTable($kind, 'hyb_li_', self::columns());
        $table->getValueModel()->setValue(['searched' => 'a', 'long' => 'b', 'num' => 1])->save();
        if ($kind === 'copy') {
            $this->runIndexJobs($table);
        }
        foreach (['searched', 'long', 'num', 'dec', 'day', 'choice', 'plain'] as $name) {
            $column = $this->column($this->fresh($table->table_name), $name);
            $suuid = strval($column->suuid);
            $column->delete();
            [$all, $left] = $this->indexes($table);
            $this->assertSame([], $left, "$name deleted");
            $this->assertSame([], array_filter(array_keys($all), fn ($index) => str_contains($index, $suuid)), "$name deleted");
        }
    }

    public function testManyColumnsAddedAndDeletedOneAfterAnother(): void
    {
        $table = $this->makeTable('only', 'hyb_li_', [['keep', ColumnType::TEXT, []]]);
        [$before] = $this->indexes($table);
        for ($i = 0; $i < 70; $i++) {
            CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => "c$i", 'column_view_name' => "c$i",
                'column_type' => $i % 2 === 0 ? ColumnType::TEXTAREA : ColumnType::INTEGER, 'options' => ['index_enabled' => '1']]);
            $this->column($this->fresh($table->table_name), "c$i")->delete();
        }
        $this->assertSame($before, $this->indexes($table)[0]);
    }

    /**
     * The index of the name is there with other columns (left by a version before): it is made anew, by the job and at once.
     */
    public function testALeftIndexIsNotTakenForTheIndexOfTheColumn(): void
    {
        foreach (['copy', 'only'] as $kind) {
            $table = $this->makeTable($kind, 'hyb_li_', [['num', ColumnType::INTEGER, ['index_enabled' => '1']], ['long', ColumnType::TEXTAREA, ['index_enabled' => '1']]]);
            $db = getDBTableName($table);
            $names = [];
            foreach (['num', 'long'] as $name) {
                $column = $this->column($table, $name);
                $names[] = $index = PhysicalNaming::stagingIndex($column);
                if (isset($this->indexes($table)[0][$index])) {
                    DB::statement("alter table `$db` drop index `$index`");
                }
                DB::statement("alter table `$db` add index `$index` (deleted_at, id)");
            }
            if ($kind === 'copy') {
                $this->assertLessThanOrEqual(3, $this->runIndexJobs($table));
            } else {
                app(StorageAutoIndexer::class)->ensureSearchIndexes($table);
            }
            [$all, $left] = $this->indexes($table);
            $this->assertSame([], $left, $kind);
            foreach ($names as $index) {
                $this->assertSame(substr($index, strlen('index_')), explode(',', $all[$index] ?? '')[0], $kind);
            }
        }
    }

    /**
     * What an older version left: listed by exment:storage-reindex --dry-run, removed by it and by exment:update. An index of
     * the administrator stays, whatever its columns are.
     */
    public function testTheLeftIndexesOfAnOlderVersionAreRemoved(): void
    {
        $make = function (string $kind): array {
            $table = $this->makeTable($kind, 'hyb_li_', [['num', ColumnType::INTEGER, ['index_enabled' => '1']]]);
            $db = getDBTableName($table);
            $gone = 'index_pcol_' . substr(md5(uniqid('', true)), 0, 20);
            DB::statement("alter table `$db` add index `$gone` (deleted_at, id), add index `index_column_0123456789abcdef0123_n` (deleted_at, id),"
                . ' add index `index_mine` (deleted_at, id), add index `mine_pcol_x` (deleted_at), add index `index_pcol` (id)');
            return [$table, $gone, 'index_column_0123456789abcdef0123_n'];
        };
        $has = fn (CustomTable $table) => array_keys($this->indexes($table)[0]);
        $mine = ['index_mine', 'mine_pcol_x', 'index_pcol'];

        [$table, $gone, $numeric] = $make('only');
        $this->assertSame(0, \Artisan::call('exment:storage-reindex', ['table' => $table->table_name, '--dry-run' => true]));
        $this->assertStringContainsString($gone, \Artisan::output());
        $this->assertContains($gone, $has($table), 'the dry run changes nothing');
        $this->assertSame(0, \Artisan::call('exment:storage-reindex', ['table' => $table->table_name]));
        $this->assertSame([], array_intersect([$gone, $numeric], $has($table)));
        $this->assertCount(3, array_intersect($mine, $has($table)));

        $made = array_map($make, ['json', 'copy', 'only']);
        // the index of a column that could not be made because of the left one
        [$table] = $made[2];
        $index = PhysicalNaming::stagingIndex($this->column($table, 'num'));
        $db = getDBTableName($table);
        DB::statement("alter table `$db` drop index `$index`");
        DB::statement("alter table `$db` add index `$index` (deleted_at, id)");
        $done = IndexesOfColumns::dropLeftOnUpdate();
        $this->assertGreaterThanOrEqual(7, $done['dropped']);
        $this->assertCount($done['dropped'], $done['names']);
        $this->assertMatchesRegularExpression('/^hyb_\w+\.index_(pcol|column)_\w+$/m', implode("\n", $done['names']));
        foreach ($made as [$table, $gone, $numeric]) {
            $this->assertSame([], $this->indexes($table)[1]);
            $this->assertCount(3, array_intersect($mine, $has($table)));
        }
        $this->assertTrue(IndexesOfColumns::leads($db, $index, substr($index, strlen('index_'))));
        $this->assertSame(0, IndexesOfColumns::dropLeftOnUpdate()['dropped']);
    }

    /**
     * An index with the name Exment gives that somebody arranged in another way stays: its column at another place, or an
     * expression. So does every index of another name.
     */
    public function testAnIndexSomebodyArrangedStays(): void
    {
        $table = $this->makeTable('json', 'hyb_li_', [['num', ColumnType::INTEGER, ['index_enabled' => '1']], ['label', ColumnType::TEXT, ['index_enabled' => '1']]]);
        $db = getDBTableName($table);
        $column = PhysicalNaming::virtualColumn($this->column($table, 'num'));
        $other = PhysicalNaming::virtualColumn($this->column($table, 'label'));
        DB::statement("alter table `$db` drop index `index_$column`");
        DB::statement("alter table `$db` add index `index_$column` (deleted_at, `$column`), add unique index `mine` (suuid, id), add index `mine_2` (deleted_at, `$other`, id),"
            . ' add index `index_pcol_0123456789abcdef0123` (deleted_at, id)');
        $stay = ["index_$column", 'mine', 'mine_2', "index_$other"];
        $expression = PhysicalSchemaManager::driverFamily() === 'mysql';
        if ($expression) {
            DB::statement("alter table `$db` add index `index_pcol_aaaaaaaaaaaaaaaaaaaa` ((lower(suuid)), id), add index `index_column_bbbbbbbbbbbbbbbbbbbb` (deleted_at, (upper(suuid)))");
            array_push($stay, 'index_pcol_aaaaaaaaaaaaaaaaaaaa', 'index_column_bbbbbbbbbbbbbbbbbbbb');
        }
        $names = fn () => array_unique(array_map(fn ($row) => strval($row->i), DB::select('select index_name as i from information_schema.statistics where table_schema = database() and table_name = ?', [$db])));
        $this->assertSame(['index_pcol_0123456789abcdef0123'], array_keys(IndexesOfColumns::left($db)));
        $this->assertGreaterThanOrEqual(1, IndexesOfColumns::dropLeftOnUpdate()['dropped']);
        $this->assertSame([], array_diff($stay, $names()));
        $this->assertNotContains('index_pcol_0123456789abcdef0123', $names());
        // nothing left: the next update looks and does nothing
        $statements = 0;
        DB::listen(function ($query) use (&$statements) {
            $statements += stripos($query->sql, 'alter table') !== false || stripos($query->sql, 'create index') !== false ? 1 : 0;
        });
        $this->assertSame(['dropped' => 0, 'names' => [], 'tables' => []], IndexesOfColumns::dropLeftOnUpdate());
        $this->assertSame(0, $statements);
    }

    /**
     * An index the database refuses: no job after it, and the page says so.
     */
    public function testAnIndexThatIsRefusedEndsTheJobs(): void
    {
        $table = $this->makeTable('copy', 'hyb_li_', [['num', ColumnType::INTEGER, ['index_enabled' => '1']]]);
        $db = getDBTableName($table);
        $index = PhysicalNaming::stagingIndex($this->column($table, 'num'));
        if (isset($this->indexes($table)[0][$index])) {
            DB::statement("alter table `$db` drop index `$index`");
        }
        // the table is full (64 indexes) although the plan has room: made between the two
        DB::listen(function ($query) use ($db, &$filled) {
            if ($filled === null && stripos($query->sql, 'custom_table_storage_runs') !== false && stripos($query->sql, 'insert') === 0) {
                $filled = 0;
                $have = count($this->indexes(CustomTable::where('suuid', substr($db, 5))->firstOrFail())[0]);
                for ($i = $have; $i < 66; $i++) {
                    try {
                        DB::statement("alter table `$db` add index `mine_$i` (deleted_at, id)");
                        $filled++;
                    } catch (\Illuminate\Database\QueryException $ex) {
                        break;
                    }
                }
            }
        });
        $filled = null;
        $this->assertSame(1, $this->runIndexJobs($table));
        $this->assertGreaterThan(0, $filled);
        $this->assertSame('index', StorageJobFailure::latest((int)$table->id)['step'] ?? null);
        $this->assertSame('failed', StorageRunRepository::latest((int)$table->id, StorageAutoIndexer::KIND, TableStorage::fresh($table)->generation())->result ?? null);
    }
}
