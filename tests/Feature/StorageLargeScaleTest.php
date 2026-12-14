<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\CutoverConfirmation;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageL5Report;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * The whole conversion on a large table (ISS00064 H-12) and the cost of count(*) of a list (H-15).
 * OPT IN: runs only when EXMENT_TEST_LARGE_ROWS is set (the number of rows, e.g. 1000000). MySQL, MariaDB and
 * SQL Server (the rows are made by INSERT ... SELECT with JSON_SET / JSON_MODIFY). ISOLATED test database only;
 * NOT transactional.
 * The timings go to STDERR.
 */
class StorageLargeScaleTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    private function note(string $line): void
    {
        fwrite(STDERR, '[large] ' . $line . "\n");
    }

    private function timed(string $label, \Closure $f)
    {
        $t = microtime(true);
        $r = $f();
        $this->note(sprintf('%-28s %8.1f s', $label, microtime(true) - $t));
        return $r;
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!(int)getenv('EXMENT_TEST_LARGE_ROWS')) {
            $this->markTestSkipped('set EXMENT_TEST_LARGE_ROWS to run');
        }
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb', 'sqlsrv'], true)) {
            $this->markTestSkipped('MySQL, MariaDB and SQL Server only');
        }
        $this->isolatedStorageSetUp();
    }

    /** grow the table to $rows by doubling a sample row, with varying values */
    private function growTo(string $db, int $rows, string $dayId, string $qtyId): void
    {
        $columns = array_values(array_filter(
            \Illuminate\Support\Facades\Schema::getColumnListing($db),
            fn ($c) => $c !== 'id' && strpos($c, 'column_') !== 0
        ));
        $sqlsrv = DB::getDriverName() === 'sqlsrv';
        $grammar = DB::connection()->getQueryGrammar();
        $wrap = fn ($c) => $grammar->wrap($c);
        $table = $grammar->wrapTable($db);
        $list = implode(',', array_map($wrap, $columns));
        $select = implode(',', array_map(function ($c) use ($dayId, $qtyId, $sqlsrv, $wrap) {
            if ($c === 'suuid') {
                return $sqlsrv ? "LEFT(REPLACE(CONVERT(varchar(36), NEWID()), '-', ''), 20)" : "LEFT(REPLACE(UUID(),'-',''),20)";
            }
            if ($c === 'value') {
                if ($sqlsrv) {
                    // JSON_MODIFY with a number writes a JSON number, with a string a JSON string, as JSON_SET does
                    return "JSON_MODIFY(JSON_MODIFY([value], '$.$qtyId', ABS(CHECKSUM(NEWID())) % 100000), '$.$dayId', CONVERT(varchar(10), DATEADD(day, ABS(CHECKSUM(NEWID())) % 2000, '2020-01-01'), 23))";
                }
                return "JSON_SET(`value`, '$.$qtyId', FLOOR(RAND()*100000), '$.$dayId', DATE_FORMAT(DATE_ADD('2020-01-01', INTERVAL FLOOR(RAND()*2000) DAY), '%Y-%m-%d'))";
            }
            return $wrap($c);
        }, $columns));
        $count = (int)DB::table($db)->count();
        while ($count < $rows) {
            $take = min($count, $rows - $count);
            $sql = $sqlsrv
                ? "INSERT INTO $table ($list) SELECT TOP ($take) $select FROM $table"
                : "INSERT INTO $table ($list) SELECT $select FROM $table LIMIT $take";
            DB::statement($sql);
            $count = (int)DB::table($db)->count();
        }
    }

    public function testConvertAndRollBackALargeTable(): void
    {
        $rows = (int)getenv('EXMENT_TEST_LARGE_ROWS');
        $table = $this->newTable('hyb_big_' . substr(md5((string)microtime(true)), 0, 8), [
            ['label', ColumnType::TEXT, []],
            ['day', ColumnType::DATE, ['index_enabled' => '1']],
            ['qty', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        $m = $table->getValueModel();
        $m->setValue(['label' => 'seed', 'day' => '2026-01-01', 'qty' => '1'])->save();
        $db = getDBTableName($table);
        $dayId = \Exceedone\Exment\Model\CustomColumn::getEloquent('day', $table)->column_name;
        $qtyId = \Exceedone\Exment\Model\CustomColumn::getEloquent('qty', $table)->column_name;

        $this->timed("seed $rows rows", fn () => $this->growTo($db, $rows, $dayId, $qtyId));
        $this->assertSame($rows, (int)DB::table($db)->count());

        // H-15: count(*) of a list, unfiltered and filtered, on the JSON table
        $this->measureCount($table, 'json');

        $t = app(StorageTransitions::class);
        $this->timed('provision', fn () => app(PhysicalSchemaManager::class)->provision($table));
        $t->startDualWrite($table);
        sleep(1);
        $t->startBackfill($table, $this->attestation());
        $status = $this->timed('backfill', fn () => app(StorageBackfill::class)->run($table, 5000, PHP_INT_MAX));
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $status['status'], json_encode($status));
        $t->startVerification($table);
        $verify = $this->timed('verify', fn () => app(StorageVerifier::class)->run($table, 5000, PHP_INT_MAX));
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $verify['result'], json_encode($verify));
        $t->awaitConfirmation($table);
        sleep(1);
        $run = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, TableStorage::fresh($table)->generation());
        $this->timed('cutover', fn () => $t->cutover($table, new CutoverConfirmation((int)\Exment::getUserId(), (int)$run->id, (int)$run->generation,
            StorageL5Report::fromRun($run)->version(), new \DateTimeImmutable()), $this->attestation()));
        System::clearCache();
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());

        $this->measureCount(CustomTable::getEloquent($table->table_name), 'physical_read, no index yet');
        // the indexes of the index setting, as the cutover queues them (H-21)
        $indexer = app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class);
        $this->timed('indexes of the setting', function () use ($indexer, $table) {
            for ($i = 0; $i < 10; $i++) {
                if ($indexer->runOnce(CustomTable::getEloquent($table->table_name))['outcome'] !== 'created') {
                    break;
                }
            }
        });
        $this->measureCount(CustomTable::getEloquent($table->table_name), 'physical_read, indexed');

        $this->timed('rollback', fn () => $t->rollback($table, $this->attestation(), true));
        System::clearCache();
        $this->assertSame($rows, (int)DB::table($db)->count(), 'no row lost');
    }

    private function measureCount(CustomTable $table, string $label): void
    {
        System::clearRequestSession();
        $model = $table->getValueModel();
        $day = \Exceedone\Exment\Model\CustomColumn::getEloquent('day', $table);
        $this->timed("count all ($label)", fn () => $model->query()->count());
        $this->timed("count filtered ($label)", function () use ($model, $day) {
            $q = $model->query();
            $q->where($day->getQueryKeyFor(\Exceedone\Exment\Model\CustomColumn::QUERY_PURPOSE_GENERAL), '>=', '2024-01-01');
            return $q->count();
        });
        $this->timed("count 1 week ($label)", function () use ($model, $day) {
            $q = $model->query();
            $key = $day->getQueryKeyFor(\Exceedone\Exment\Model\CustomColumn::QUERY_PURPOSE_GENERAL);
            $q->where($key, '>=', '2025-03-01')->where($key, '<=', '2025-03-07');
            return $q->count();
        });
        $this->timed("page 20 ($label)", fn () => $model->query()->orderBy('id', 'desc')->limit(20)->get());
    }
}
