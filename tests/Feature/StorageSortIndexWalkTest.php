<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageListIndexHint;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The index of the column a page is sorted by is not walked for the few records that meet a condition, nor the index of the
 * time of change with any other condition (StorageListIndexHint::indexesNotToWalk()); that index is on the
 * tables with typed columns and the JSON copy only (StorageAutoIndexer::ensureChangedTimeIndex()).
 * ISOLATED test database only (DDL, not transactional).
 */
class StorageSortIndexWalkTest extends ApiTestBase
{
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() === 'sqlsrv') {
            $this->markTestSkipped('MySQL and MariaDB only');
        }
        $this->setUpTablesOfEveryStorage();
        StorageListIndexHint::forget();
    }

    private function filled(string $kind): CustomTable
    {
        $table = $this->makeTable($kind, 'hyb_sw_', [
            ['day', ColumnType::DATE, ['index_enabled' => '1']],
            ['n', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        foreach ([['2026-01-03', 5], ['2026-01-01', 3], ['2026-01-05', 5], ['2026-01-02', 4], ['2026-01-04', 5]] as [$day, $n]) {
            $table->getValueModel()->setValue(['day' => $day, 'n' => $n])->save();
        }
        app(StorageAutoIndexer::class)->ensureSearchIndexes($table);
        return $this->fresh($table->table_name);
    }

    private function base(CustomTable $table): Builder
    {
        $db = getDBTableName($table);
        return DB::table($db)->select("$db.id as sid")->whereNull("$db.deleted_at")->limit(20);
    }

    /** @return array<int, string> the names of the indexes that begin with the column */
    private function indexesOn(CustomTable $table, string $column): array
    {
        return array_values(array_map(fn ($i) => $i['name'], array_filter(Schema::getIndexes(getDBTableName($table)), fn ($i) => $i['columns'][0] === $column)));
    }

    /** @return array<int, string> */
    private function ignored(Builder $query, CustomTable $table, ?int $total, int $upTo = 20): array
    {
        return array_filter(explode(',', strval(StorageListIndexHint::apply($query, $table, $total, $upTo))));
    }

    /** @return array<string, array<int, string>> */
    public static function typedKinds(): array
    {
        return ['the JSON copy' => ['copy'], 'typed columns only' => ['only']];
    }

    #[DataProvider('typedKinds')]
    public function testTheIndexOfTheSortIsNotWalkedForFewRecords(string $kind): void
    {
        $table = $this->filled($kind);
        $day = $this->column($table, 'day')->getQueryKey();
        $n = $this->column($table, 'n')->getQueryKey();
        $index = $this->indexesOn($table, $day);
        $this->assertCount(1, $index);
        $page = fn (): Builder => $this->base($table)->where($n, 5)->orderBy($day, 'desc')->orderBy('id', 'desc');
        $expected = $page()->pluck('sid')->all();
        $this->assertCount(3, $expected);

        $few = $page();
        $this->assertContains($index[0], $this->ignored($few, $table, 3));
        $this->assertSame($expected, $few->pluck('sid')->all());
        $db = getDBTableName($table);
        foreach (["`$db`.`$day` desc", "`$db`.`$day` desc, `$db`.`id` desc", "$day asc"] as $sql) {
            // the way the list of the screen sorts
            // @phpstan-ignore-next-line (the key of the sort is no literal)
            $this->assertContains($index[0], $this->ignored($this->base($table)->where($n, 5)->orderByRaw($sql), $table, 3), $sql);
        }
        foreach (["cast(`$db`.`$day` as char) desc", "`other`.`$day` desc"] as $sql) {
            // @phpstan-ignore-next-line (the key of the sort is no literal)
            $this->assertNotContains($index[0], $this->ignored($this->base($table)->where($n, 5)->orderByRaw($sql), $table, 3), $sql);
        }
        $this->assertContains($index[0], $this->ignored($page(), $table, 60), 'three times the records of the page');
        $this->assertNotContains($index[0], $this->ignored($page(), $table, 61), 'many records');
        $this->assertContains($index[0], $this->ignored($page(), $table, 61, 40), 'the second page');
        $this->assertNotContains($index[0], $this->ignored($page(), $table, null), 'not counted');
        $this->assertNotContains($index[0], $this->ignored($page()->where($day, '>', '2026-01-01'), $table, 3), 'the index finds the records');
        $this->assertNotContains($index[0], $this->ignored($this->base($table)->orderBy($day), $table, 5), 'no condition');
    }

    public function testTheIndexOfTheTimeOfChangeIsWalkedWithoutAnotherConditionOnly(): void
    {
        $table = $this->filled('copy');
        app(StorageAutoIndexer::class)->ensureChangedTimeIndex($table);
        $this->assertSame([StorageListIndexHint::CHANGED_TIME_INDEX], $this->indexesOn($table, 'updated_at'));
        $this->assertSame('present', app(StorageAutoIndexer::class)->ensureChangedTimeIndex($table));
        $n = $this->column($table, 'n')->getQueryKey();
        $db = getDBTableName($table);
        $all = fn (): Builder => $this->base($table)->orderBy("$db.updated_at", 'desc')->orderBy("$db.id", 'desc');
        $expected = $all()->pluck('sid')->all();
        $hinted = $all();
        $this->assertNotContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($hinted, $table, 5));
        $this->assertSame($expected, $hinted->pluck('sid')->all());
        foreach ([3, 60, 61, 100000, null] as $total) {
            $query = $all()->where($n, 5);
            // @phpstan-ignore-next-line (the key of the sort is no literal)
            $raw = $this->base($table)->where($n, 5)->orderByRaw("`$db`.`updated_at` desc");
            $this->assertContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($raw, $table, $total), 'the list of the screen');
            $this->assertContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($query, $table, $total), var_export($total, true));
            $this->assertCount(3, $query->pluck('sid')->all());
        }
        // on the time of change itself, that index finds the records; with another condition too it is a walk again
        $since = fn (): Builder => $all()->where("$db.updated_at", '>', '2026-01-01');
        foreach ([5, 100000, null] as $total) {
            $this->assertNotContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($since(), $table, $total), var_export($total, true));
            $this->assertNotContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($all()->where(function ($query) use ($db) {
                $query->where("$db.updated_at", '>', '2026-01-01')->where("$db.updated_at", '<', '2099-01-01');
            }), $table, $total), 'nested');
            $this->assertContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($since()->where($n, 5), $table, $total), var_export($total, true));
            $this->assertContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($all()->whereRaw('1 = 1'), $table, $total), 'raw SQL');
        }
        $joined = $all()->join("$db as other", 'other.id', '=', "$db.id");
        $this->assertContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($joined, $table, 5), 'a join');
        $this->assertSame($expected, $joined->pluck('sid')->all());
    }

    public function testATableWithoutTheCopyLosesTheIndexAndAJsonTableDoesNotWalkIt(): void
    {
        foreach (['only', 'json'] as $kind) {
            $table = $this->filled($kind);
            $db = getDBTableName($table);
            $this->assertSame([], $this->indexesOn($table, 'updated_at'), $kind);
            $this->assertSame('skipped:not_with_the_copy', app(StorageAutoIndexer::class)->ensureChangedTimeIndex($table));
            // left by a way back to JSON
            Schema::table($db, function (Blueprint $blueprint) {
                $blueprint->index(['updated_at', 'deleted_at'], StorageListIndexHint::CHANGED_TIME_INDEX);
            });
            StorageListIndexHint::forget();
            $query = $this->base($table)->where($this->column($table, 'n')->getQueryKey(), 5)->orderBy('updated_at', 'desc');
            $this->assertContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($query, $table, 3), $kind);
            $this->assertSame('dropped', app(StorageAutoIndexer::class)->ensureChangedTimeIndex($table));
            $this->assertSame([], $this->indexesOn($table, 'updated_at'), $kind);
            // one that could not be taken away then: the command the log names does it
            Schema::table($db, function (Blueprint $blueprint) {
                $blueprint->index(['updated_at', 'deleted_at'], StorageListIndexHint::CHANGED_TIME_INDEX);
            });
            \Artisan::call('exment:storage-reindex', ['table' => strval($table->table_name), '--dry-run' => true]);
            $this->assertSame([StorageListIndexHint::CHANGED_TIME_INDEX], $this->indexesOn($table, 'updated_at'), "$kind: dry run");
            \Artisan::call('exment:storage-reindex', ['table' => strval($table->table_name)]);
            $this->assertSame([], $this->indexesOn($table, 'updated_at'), "$kind: the command");
        }
    }

    /** A worker does not name an index another process dropped between two jobs (error 1176). */
    public function testAWorkerReadsTheIndexesAgainForEachJob(): void
    {
        $table = $this->filled('copy');
        app(StorageAutoIndexer::class)->ensureChangedTimeIndex($table);
        $page = fn (): Builder => $this->base($table)->where($this->column($table, 'n')->getQueryKey(), 5)->orderBy('updated_at', 'desc');
        $this->assertContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($page(), $table, 3));
        Schema::table(getDBTableName($table), function (Blueprint $blueprint) {
            $blueprint->dropIndex(StorageListIndexHint::CHANGED_TIME_INDEX);
        });
        event(new \Illuminate\Queue\Events\JobProcessing('database', $this->createMock(\Illuminate\Contracts\Queue\Job::class)));
        $query = $page();
        $this->assertNotContains(StorageListIndexHint::CHANGED_TIME_INDEX, $this->ignored($query, $table, 3));
        $this->assertCount(3, $query->pluck('sid')->all());
    }

    public function testTheListGivesTheHintTheCountOfItsRecords(): void
    {
        $table = $this->filled('copy');
        $day = $this->column($table, 'day')->getQueryKey();
        $n = $this->column($table, 'n')->getQueryKey();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $rows = $table->getValueQuery()->where($n, 5)->orderBy($day, 'desc')->paginate(2);
        $this->assertSame(3, $rows->total());
        $this->assertCount(2, $rows->items());
        $sql = array_values(array_filter($queries, fn ($q) => preg_match('/join \(select .+\) s on/is', $q) === 1));
        $this->assertStringContainsString($this->indexesOn($table, $day)[0], $sql[0] ?? '');
    }
}
