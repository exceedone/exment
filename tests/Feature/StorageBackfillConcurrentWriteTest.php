<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\CutoverConfirmation;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageL5Report;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * "What if a row is updated while it is being copied?" (ISS00064).
 *
 * Another database session (a second connection, its own transaction) updates, deletes and inserts rows
 * between the backfill's read of a batch and its write - the place where a copy could put old values over
 * new ones. Every batch does it, so the result does not depend on timing. Afterwards every row is compared:
 * the JSON `value` (old form) against the value read from the typed columns (new form), by count and by a
 * hash of all the values of each row; and against the list of what the other session wrote last.
 *
 * ISOLATED test database only; NOT transactional (creates a table, runs DDL). MySQL / MariaDB for the
 * lock test (innodb_lock_wait_timeout).
 */
class StorageBackfillConcurrentWriteTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    private const WRITER = 'hyb_writer_session';
    private const ROWS = 60;
    private const BATCH = 10;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        // the other session: same database, another connection
        config(['database.connections.' . self::WRITER => config('database.connections.' . config('database.default'))]);
        DB::purge(self::WRITER);
    }

    protected function tearDown(): void
    {
        DB::disconnect(self::WRITER);
        parent::tearDown();
    }

    public function testRowsWrittenByAnotherSessionDuringTheCopyAreNeverOverwritten(): void
    {
        $table = $this->fixture();
        $db = getDBTableName($table);
        $expected = $this->seedRows($table);
        $before = $this->jsonHashes($db);

        $transitions = app(StorageTransitions::class);
        app(PhysicalSchemaManager::class)->provision($table);
        $transitions->startDualWrite($table);
        sleep(1);
        $transitions->startBackfill($table, $this->attestation());

        $touched = [];
        $removed = [];
        $allIds = array_keys($expected);
        $test = $this;
        $racing = new class (app(ConversionAvailability::class)) extends StorageBackfill {
            /** @var \Closure */
            public $between;
            /** @var int */
            public $batch = 0;

            protected function processRows(CustomTable $table, $rows, array &$counts, bool $retry): array
            {
                // the batch is read; nothing of it is written yet
                if (!$retry && $rows->isNotEmpty()) {
                    ($this->between)($rows->pluck('id')->map(function ($id) {
                        return (int)$id;
                    })->all(), ++$this->batch);
                }
                return parent::processRows($table, $rows, $counts, $retry);
            }
        };
        $racing->between = function (array $batchIds, int $n) use ($test, $table, &$expected, &$touched, &$removed, $allIds) {
            $test->asOtherSession(function () use ($table, $batchIds, $n, &$expected, &$touched, &$removed, $allIds) {
                // 1. a row of this batch (read, not written yet): the copy must not put the old value back
                $expected[$batchIds[0]] = $this->write($table, $batchIds[0], "in-batch-$n", 1000 + $n);
                $touched[] = $batchIds[0];
                // 2. a row of this batch goes to the trash (its value is not changed)
                $this->row($table, $batchIds[1])->delete();
                // 3. a row of this batch is deleted for good: the copy must not bring it back
                $this->row($table, $batchIds[2])->forceDelete();
                unset($expected[$batchIds[2]]);
                $removed[] = $batchIds[2];
                // 4. a row the copy passed already
                $done = $batchIds[0] - 5;
                if (isset($expected[$done])) {
                    $expected[$done] = $this->write($table, $done, "after-copy-$n", 2000 + $n);
                    $touched[] = $done;
                }
                // 5. a row the copy has not reached yet
                $later = $allIds[count($allIds) - $n] ?? null;
                if ($later !== null && isset($expected[$later]) && !in_array($later, $batchIds, true)) {
                    $expected[$later] = $this->write($table, $later, "before-copy-$n", 3000 + $n);
                    $touched[] = $later;
                }
                // 6. a new row (above the boundary of the run)
                $m = $table->getValueModel();
                $m->setValue(['label' => "new-$n", 'num' => 4000 + $n, 'day' => '2026-12-10', 'amount' => '1.50'])->save();
                $expected[(int)$m->id] = ['label' => "new-$n", 'num' => 4000 + $n];
                $touched[] = (int)$m->id;
            });
        };

        $status = $racing->run($table, self::BATCH, 1000);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $status['status'], (string)json_encode($status));
        $this->assertSame(0, $status['pending'], (string)json_encode($status));
        $this->assertGreaterThanOrEqual(intdiv(self::ROWS, self::BATCH), $racing->batch, 'the other session wrote in every batch');

        // the complete check of the product: every row, every typed cell
        $transitions->startVerification($table);
        $verify = app(StorageVerifier::class)->run($table, self::BATCH, 1000);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $verify['result'], (string)json_encode($verify));
        $this->assertSame(count($expected), DB::table($db)->count(), 'count: seeded + inserted - deleted for good (trash included)');
        $this->assertSame(count($expected), (int)$verify['counts']['matched'], 'every row was verified, the trash included');

        // switch over, with one more write right before it
        $transitions->awaitConfirmation($table);
        $last = $allIds[4]; // a row no step above touches
        $this->asOtherSession(function () use ($table, $last, &$expected) {
            $expected[$last] = $this->write($table, $last, 'right-before-switch', 5000);
        });
        $touched[] = $last;
        sleep(1);
        $this->cutover($table);
        $this->asOtherSession(function () use ($table, $allIds, &$expected) {
            $expected[$allIds[3]] = $this->write($table, $allIds[3], 'right-after-switch', 6000);
        });
        $touched[] = $allIds[3];
        System::clearRequestSession();
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);

        // old form (JSON) against new form (typed columns), row by row
        $json = $this->jsonHashes($db);
        $this->assertSame(count($expected), count($json), 'count after the switch');
        foreach ($removed as $id) {
            $this->assertArrayNotHasKey($id, $json, "row $id was deleted for good and did not come back");
        }
        foreach ($json as $id => $hash) {
            $model = $table->getValueModel()->withTrashed()->find($id);
            $this->assertNotNull($model, "row $id");
            $this->assertSame($hash, self::hash($model->value), "row $id: the value read from the typed columns differs from its JSON");
            if (!in_array($id, $touched, true)) {
                $this->assertSame($before[$id], $hash, "row $id was not written by anyone: its JSON must be the one from before the copy");
            }
            foreach (($expected[$id] ?? []) as $key => $value) {
                $this->assertSame((string)$value, (string)$model->getValue($key), "row $id $key: the last write of the other session");
            }
        }
        $this->assertSame(intdiv(self::ROWS, self::BATCH), DB::table($db)->whereNotNull('deleted_at')->count(), 'the rows in the trash are still there');
    }

    /**
     * A write outside the storage write protocol (an SQL on the JSON only, from another connection) between
     * the read of a batch and its write: the copy counts the row as changed (it re-reads it with a lock, not
     * from the snapshot of the batch) and writes it again from the new JSON, so the check passes.
     */
    public function testRawJsonWriteOfAnotherSessionDuringTheCopyIsCopiedAgain(): void
    {
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('value-> update: MySQL / MariaDB');
        }
        $table = $this->fixture();
        $db = getDBTableName($table);
        $this->seedRows($table);

        $transitions = app(StorageTransitions::class);
        app(PhysicalSchemaManager::class)->provision($table);
        $transitions->startDualWrite($table);
        sleep(1);
        $transitions->startBackfill($table, $this->attestation());

        $raw = [];
        $racing = new class (app(ConversionAvailability::class)) extends StorageBackfill {
            /** @var \Closure */
            public $between;

            protected function processRows(CustomTable $table, $rows, array &$counts, bool $retry): array
            {
                if (!$retry && $rows->isNotEmpty()) {
                    ($this->between)((int)$rows->first()->id);
                }
                return parent::processRows($table, $rows, $counts, $retry);
            }
        };
        $racing->between = function (int $id) use ($db, &$raw) {
            DB::connection(self::WRITER)->table($db)->where('id', $id)->update(['value->label' => "raw-$id"]);
            $raw[] = $id;
        };

        $status = $racing->run($table, self::BATCH, 1000);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $status['status'], (string)json_encode($status));
        $this->assertSame(0, $status['pending'], (string)json_encode($status));
        $this->assertNotEmpty($raw);

        $transitions->startVerification($table);
        $verify = app(StorageVerifier::class)->run($table, self::BATCH, 1000);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $verify['result'], (string)json_encode($verify));

        $pcol = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent('label', $table));
        foreach ($raw as $id) {
            $this->assertSame("raw-$id", (string)DB::table($db)->where('id', $id)->value($pcol), "row $id: the typed column follows the JSON written outside Exment");
        }
    }

    /**
     * The switch-over waits for a save that has not finished, and that save is complete in both forms.
     */
    public function testSwitchOverWaitsForAnUnfinishedSave(): void
    {
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('innodb_lock_wait_timeout: MySQL / MariaDB');
        }
        $table = $this->fixture();
        $expected = $this->seedRows($table);
        $id = array_keys($expected)[0];

        $transitions = app(StorageTransitions::class);
        app(PhysicalSchemaManager::class)->provision($table);
        $transitions->startDualWrite($table);
        sleep(1);
        $transitions->startBackfill($table, $this->attestation());
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, app(StorageBackfill::class)->run($table, 500, 100)['status']);
        $transitions->startVerification($table);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, app(StorageVerifier::class)->run($table, 500, 100)['result']);
        $transitions->awaitConfirmation($table);
        sleep(1);

        // the other session saves a row and does not commit yet
        DB::connection(self::WRITER)->beginTransaction();
        $this->asOtherSession(function () use ($table, $id) {
            $this->write($table, $id, 'unfinished-save', 7000);
        });

        DB::statement('set session innodb_lock_wait_timeout = 1');
        try {
            $this->cutover($table);
            $this->fail('the switch-over did not wait for the unfinished save');
        } catch (\Illuminate\Database\QueryException $ex) {
            $this->assertStringContainsString('Lock wait timeout', $ex->getMessage());
        }
        $this->assertSame(StorageState::AWAITING_CONFIRMATION, TableStorage::fresh($table)->state(), 'nothing was switched');

        DB::connection(self::WRITER)->commit();
        DB::statement('set session innodb_lock_wait_timeout = 50');
        $this->cutover($table);

        System::clearRequestSession();
        System::clearCache();
        $model = CustomTable::getEloquent($table->table_name)->getValueModel()->find($id);
        $this->assertSame('unfinished-save', $model->getValue('label'));
        $this->assertSame('7000', (string)$model->getValue('num'));
        $raw = DB::table(getDBTableName($table))->where('id', $id)->value('value');
        $this->assertSame(self::hash(Projection::decode($raw)), self::hash($model->value));
    }

    // ------------------------------------------------------------------ helpers

    /** Run $write on the other session: its own connection and its own transaction. */
    public function asOtherSession(\Closure $write): void
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::WRITER);
        try {
            $write->call($this);
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    /** One row, the trash included. */
    private function row(CustomTable $table, int $id): \Exceedone\Exment\Model\CustomValue
    {
        $m = $table->getValueModel()->withTrashed()->find($id);
        $this->assertInstanceOf(\Exceedone\Exment\Model\CustomValue::class, $m, "row $id");
        return $m;
    }

    /**
     * @return array{label: string, num: int}
     */
    private function write(CustomTable $table, int $id, string $label, int $num): array
    {
        $m = $this->row($table, $id);
        $m->setValue(['label' => $label, 'num' => $num])->save();
        return ['label' => $label, 'num' => $num];
    }

    private function fixture(): CustomTable
    {
        return $this->newTable('hyb_race_' . substr(md5((string)microtime(true)), 0, 8), [
            ['label', ColumnType::TEXT, []],
            ['num', ColumnType::INTEGER, []],
            ['day', ColumnType::DATE, []],
            ['amount', ColumnType::DECIMAL, ['decimal_digit' => '2']],
        ]);
    }

    /**
     * @return array<int, array<string, mixed>> id => the values last written
     */
    private function seedRows(CustomTable $table): array
    {
        $expected = [];
        for ($i = 1; $i <= self::ROWS; $i++) {
            $m = $table->getValueModel();
            $m->setValue(['label' => "seed-$i", 'num' => $i, 'day' => '2026-01-' . sprintf('%02d', ($i % 28) + 1), 'amount' => $i . '.25'])->save();
            $expected[(int)$m->id] = ['label' => "seed-$i", 'num' => $i];
        }
        ksort($expected);
        return $expected;
    }

    /**
     * @return array<int, string> id => hash of the JSON value, the trash included
     */
    private function jsonHashes(string $db): array
    {
        $out = [];
        foreach (DB::table($db)->orderBy('id')->get(['id', 'value']) as $row) {
            $out[(int)$row->id] = self::hash(Projection::decode($row->value));
        }
        return $out;
    }

    /**
     * Hash of all the values of a row: keys sorted, empty keys left out.
     *
     * @param mixed $value
     */
    private static function hash($value): string
    {
        $value = is_array($value) ? array_filter($value, function ($v) {
            return $v !== null;
        }) : [];
        ksort($value);
        return md5((string)json_encode($value));
    }

    private function cutover(CustomTable $table): void
    {
        $run = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, TableStorage::fresh($table)->generation());
        app(StorageTransitions::class)->cutover($table, new CutoverConfirmation((int)\Exment::getUserId(), (int)$run->id, (int)$run->generation,
            StorageL5Report::fromRun($run)->version(), new \DateTimeImmutable()), $this->attestation());
    }
}
