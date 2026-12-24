<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StagingCleanup;
use Exceedone\Exment\Services\Storage\StorageJobProgress;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ISS00064 H-11 item 8: a conversion that stops midway (the process is killed, a batch fails, DDL stops after
 * some columns) and goes on later. The real stops: a run left after some batches and continued by a new object
 * (as a new queue worker does), a batch that fails halfway, a provision that stopped after some columns.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageInterruptedConversionTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    private const ROWS = 23;
    private const BATCH = 5;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    private function tableWithRows(): CustomTable
    {
        $table = $this->newTable('hyb_int_' . substr(md5((string)microtime(true)), 0, 8), [
            ['label', ColumnType::TEXT, []],
            ['qty', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        for ($i = 1; $i <= self::ROWS; $i++) {
            $table->getValueModel()->setValue(['label' => "r{$i}", 'qty' => (string)$i])->save();
        }
        return $table;
    }

    private function toBackfilling(CustomTable $table): void
    {
        $transitions = app(StorageTransitions::class);
        app(PhysicalSchemaManager::class)->provision($table);
        $transitions->startDualWrite($table);
        sleep(1);
        $transitions->startBackfill($table, $this->attestation());
    }

    private function pcol(CustomTable $table): string
    {
        return PhysicalNaming::stagingColumn(CustomColumn::getEloquent('qty', $table));
    }

    /** the rows whose typed column is filled: a question about what is stored, whatever the state of the table is */
    private function filled(CustomTable $table): int
    {
        return PhysicalSchemaManager::storedRows(getDBTableName($table))->whereNotNull($this->pcol($table))->count();
    }

    private function latestRun(CustomTable $table, string $kind): object
    {
        return StorageRunRepository::latest((int)$table->id, $kind, TableStorage::fresh($table)->generation());
    }

    /** a backfill left after two batches is continued by a new object from its checkpoint: the same run, every row once */
    public function testABackfillLeftAfterSomeBatchesIsContinuedByANewWorker(): void
    {
        $table = $this->tableWithRows();
        $this->toBackfilling($table);

        $first = app(StorageBackfill::class)->run($table, self::BATCH, 2);
        $this->assertSame(StorageRunRepository::STATUS_RUNNING, $first['status'], 'two batches do not finish 23 rows');
        $runId = (int)$this->latestRun($table, StorageRunRepository::KIND_BACKFILL)->id;
        $checkpoint = (int)$this->latestRun($table, StorageRunRepository::KIND_BACKFILL)->checkpoint_id;
        $this->assertGreaterThan(0, $checkpoint);
        $this->assertSame(2 * self::BATCH, $this->filled($table), 'the rows of two batches are done, the rest are not');

        // the process is gone; a row is written meanwhile (dual-write fills its typed column)
        $table->getValueModel()->setValue(['label' => 'late', 'qty' => '99'])->save();

        // a new worker: a new object from the container
        $worker = $this->app->make(StorageBackfill::class);
        $done = $worker->run($table, self::BATCH);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $done['status'], json_encode($done));
        $this->assertSame($runId, (int)$this->latestRun($table, StorageRunRepository::KIND_BACKFILL)->id, 'the same run, not a new one');
        $this->assertSame(self::ROWS + 1, $this->filled($table), 'every row has its typed column, the late one too');
        $this->assertSame(0, StorageRunRepository::pendingCount($runId));

        // and the next delivery of the same job does nothing
        $again = app(StorageBackfill::class)->run($table, self::BATCH);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $again['status']);
        $this->assertSame($runId, (int)$this->latestRun($table, StorageRunRepository::KIND_BACKFILL)->id);
    }

    /** a batch that fails after some of its rows is rolled back completely and redone from the unchanged checkpoint */
    public function testABatchThatFailsHalfwayChangesNothingAndIsRedone(): void
    {
        $table = $this->tableWithRows();
        $this->toBackfilling($table);
        $backfill = app(StorageBackfill::class);
        $backfill->run($table, self::BATCH, 1);
        $before = $this->latestRun($table, StorageRunRepository::KIND_BACKFILL);
        $filledBefore = $this->filled($table);
        $this->assertSame(self::BATCH, $filledBefore);

        // the third write to the value table of the next batch fails
        $db = getDBTableName($table);
        $seen = 0;
        $listener = function ($query) use ($db, &$seen) {
            if (stripos($query->sql, 'update') === 0 && stripos($query->sql, $db) !== false && ++$seen === 3) {
                throw new \RuntimeException('the process died here');
            }
        };
        DB::listen($listener);
        try {
            $backfill->run($table, self::BATCH, 1);
            $this->fail('the batch should have failed');
        } catch (\RuntimeException $e) {
            $this->assertSame('the process died here', $e->getMessage());
        }
        // stop failing (the listener stays registered for this test: it only fires on the third update)
        $seen = PHP_INT_MIN;

        $after = $this->latestRun($table, StorageRunRepository::KIND_BACKFILL);
        $this->assertSame((int)$before->checkpoint_id, (int)$after->checkpoint_id, 'the checkpoint did not move');
        $this->assertSame(StorageRunRepository::STATUS_RUNNING, $after->status);
        $this->assertSame($filledBefore, $this->filled($table), 'the rows of the failed batch were rolled back, none half written');

        $done = app(StorageBackfill::class)->run($table, self::BATCH);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $done['status'], json_encode($done));
        $this->assertSame(self::ROWS, $this->filled($table));
    }

    /** a verification left after some batches is continued by a new object and passes */
    public function testAVerificationLeftAfterSomeBatchesIsContinuedAndPasses(): void
    {
        $table = $this->tableWithRows();
        $this->toBackfilling($table);
        $transitions = app(StorageTransitions::class);
        $done = app(StorageBackfill::class)->run($table, 500);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $done['status']);
        $transitions->startVerification($table);

        $first = app(StorageVerifier::class)->run($table, self::BATCH, 2);
        $this->assertSame(StorageRunRepository::STATUS_RUNNING, $first['status']);
        $runId = (int)$this->latestRun($table, StorageRunRepository::KIND_VERIFY)->id;

        $second = $this->app->make(StorageVerifier::class)->run($table, self::BATCH);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $second['status'], json_encode($second));
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $second['result'], json_encode($second));
        $this->assertSame($runId, (int)$this->latestRun($table, StorageRunRepository::KIND_VERIFY)->id, 'the same run');
    }

    /**
     * An index job that stopped: its claim stays in the table of the runs. The next job settles it from the schema (the index is
     * there: done) or leaves it while it may still run (a claim of the last hour), or gives it up (an older one) and goes on.
     */
    public function testAnIndexJobThatStoppedIsSettledByTheNextOne(): void
    {
        $table = $this->tableWithRows();
        $this->toBackfilling($table);
        app(StorageBackfill::class)->run($table, 500);
        $transitions = app(StorageTransitions::class);
        $transitions->startVerification($table);
        app(StorageVerifier::class)->run($table, 500);
        $transitions->awaitConfirmation($table);
        sleep(1);
        $verify = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, TableStorage::fresh($table)->generation());
        $transitions->cutover($table, new \Exceedone\Exment\Services\Storage\CutoverConfirmation((int)\Exment::getUserId(), (int)$verify->id, (int)$verify->generation,
            \Exceedone\Exment\Services\Storage\StorageL5Report::fromRun($verify)->version(), new \DateTimeImmutable()), $this->attestation());
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);

        $indexer = app(StorageAutoIndexer::class);
        $db = getDBTableName($table);
        $candidate = collect($indexer->plan($table)['candidates'])->first(function ($c) {
            return $c['status'] === 'candidate';
        });
        $this->assertNotNull($candidate, 'the column of the index setting is a candidate');

        // a job claimed the index and stopped before it built it
        $claim = function (string $startedAt) use ($table, $candidate): int {
            $id = StorageRunRepository::create((int)$table->id, StorageAutoIndexer::KIND, TableStorage::fresh($table)->generation(), null);
            StorageRunRepository::update($id, ['counts' => ['index_name' => $candidate['index_name'], 'column' => $candidate['column'], 'staging_column' => $candidate['staging_column']]]);
            DB::table(StorageRunRepository::RUNS)->where('id', $id)->update(['started_at' => $startedAt]);
            return $id;
        };
        $hasIndex = function () use ($db, $candidate): bool {
            foreach (\Illuminate\Support\Facades\Schema::getIndexes($db) as $i) {
                if ((string)$i['name'] === $candidate['index_name']) {
                    return true;
                }
            }
            return false;
        };

        // 1. a recent claim, nothing built: the next job leaves it alone (it may still be running)
        $recent = $claim(now()->subMinutes(5)->toDateTimeString());
        $r = $indexer->runOnce($table);
        $this->assertSame(['skipped', 'claim_in_progress'], [$r['outcome'], $r['reason']]);
        $this->assertFalse($hasIndex());

        // 2. an old claim: given up, and the next job builds the index
        DB::table(StorageRunRepository::RUNS)->where('id', $recent)->update(['started_at' => now()->subHours(3)->toDateTimeString()]);
        $r = $indexer->runOnce($table);
        $this->assertSame('created', $r['outcome'], json_encode($r));
        $this->assertTrue($hasIndex());
        $this->assertSame('abandoned', json_decode((string)DB::table(StorageRunRepository::RUNS)->where('id', $recent)->value('counts'), true)['reason']);
        $this->assertSame(0, DB::table(StorageRunRepository::RUNS)->where('custom_table_id', $table->id)->where('kind', StorageAutoIndexer::KIND)->where('status', StorageRunRepository::STATUS_RUNNING)->count(), 'no claim is left open');

        // 3. a claim whose index was built before the process died: settled from the schema, the job goes on
        $built = $claim(now()->subMinutes(1)->toDateTimeString());
        $r = $indexer->runOnce($table);
        $this->assertNotSame('claim_in_progress', $r['reason'], 'the index is there: the claim is settled, not waited for');
        $this->assertSame('reconciled', json_decode((string)DB::table(StorageRunRepository::RUNS)->where('id', $built)->value('counts'), true)['reason']);
        $this->assertSame('created', DB::table(StorageRunRepository::RUNS)->where('id', $built)->value('result'));
    }

    /** a table whose conversion was cancelled: the typed columns of every row are filled, JSON is the source again */
    private function cancelledWithTypedData(): CustomTable
    {
        $table = $this->tableWithRows();
        $this->toBackfilling($table);
        $done = app(StorageBackfill::class)->run($table, 500);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $done['status']);
        app(StorageTransitions::class)->cancel($table);
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);
        $this->assertSame(self::ROWS, $this->filled($table));
        return $table;
    }

    /** a cleanup left after some batches is continued by a new worker: the same run, every typed column empty, the JSON untouched */
    public function testACleanupLeftAfterSomeBatchesIsContinuedByANewWorker(): void
    {
        $table = $this->cancelledWithTypedData();
        $jsonBefore = DB::table(getDBTableName($table))->orderBy('id')->pluck('value')->all();

        $runId = app(StagingCleanup::class)->startConfirmed($table, (string)$table->table_name);
        $first = app(StagingCleanup::class)->run($table, self::BATCH, 2);
        $this->assertSame(StorageRunRepository::STATUS_RUNNING, $first['status'], 'two batches do not empty 23 rows');
        $this->assertSame(self::ROWS - 2 * self::BATCH, $this->filled($table), 'the rows of two batches are empty, the rest are not');

        // the process is gone: a new worker takes the same run from its checkpoint
        $done = $this->app->make(StagingCleanup::class)->run($table, self::BATCH);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $done['status'], json_encode($done));
        $this->assertSame($runId, (int)$this->latestRun($table, StagingCleanup::KIND)->id, 'the same run');
        $this->assertSame(0, $this->filled($table));
        $this->assertSame($jsonBefore, DB::table(getDBTableName($table))->orderBy('id')->pluck('value')->all(), 'the JSON is never touched');
    }

    /** a deprovision that dropped some columns and stopped is finished by calling it again: the rest is dropped and the table is JSON */
    public function testADeprovisionThatStoppedAfterSomeColumnsIsFinishedByCallingItAgain(): void
    {
        $table = $this->cancelledWithTypedData();
        app(StagingCleanup::class)->startConfirmed($table, (string)$table->table_name);
        $done = app(StagingCleanup::class)->run($table, 500);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $done['status']);

        $db = getDBTableName($table);
        $pcol = $this->pcol($table);
        $this->assertTrue(Schema::hasColumn($db, $pcol));
        $this->assertTrue(Schema::hasColumn($db, PhysicalNaming::VALUE_ORIGINAL));
        // the first drop was made, the state did not move (the process stopped)
        Schema::table($db, function ($t) use ($pcol) {
            $t->dropColumn($pcol);
        });
        $this->assertSame('provisioned', TableStorage::fresh($table)->state());

        $result = app(PhysicalSchemaManager::class)->deprovision(CustomTable::getEloquent($table->table_name));
        $this->assertTrue(TableStorage::fresh($table)->isJson());
        $this->assertContains(PhysicalNaming::VALUE_ORIGINAL, $result['dropped']);
        $this->assertFalse(Schema::hasColumn($db, PhysicalNaming::VALUE_ORIGINAL));
        // and calling it once more is refused: the table is JSON
        try {
            app(PhysicalSchemaManager::class)->deprovision(CustomTable::getEloquent($table->table_name));
            $this->fail('a table that is JSON has nothing to deprovision');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $e) {
            $this->assertStringContainsString('deprovision needs state provisioned', $e->getMessage());
        }
    }

    /** a provision that stopped after some columns is finished by the next provision: no error, every column there */
    public function testAProvisionThatStoppedAfterSomeColumnsIsFinished(): void
    {
        $table = $this->newTable('hyb_prv_' . substr(md5((string)microtime(true)), 0, 8), [
            ['qty', ColumnType::INTEGER, []],
            ['day', ColumnType::DATE, []],
            ['amount', ColumnType::DECIMAL, []],
        ]);
        $table->getValueModel()->setValue(['qty' => '1', 'day' => '2026-01-02', 'amount' => '3.5'])->save();
        $manager = app(PhysicalSchemaManager::class);
        $manager->provision($table);

        $db = getDBTableName($table);
        $cols = array_map(function ($name) use ($table) {
            return PhysicalNaming::stagingColumn(CustomColumn::getEloquent($name, $table));
        }, ['qty', 'day', 'amount']);
        foreach ($cols as $c) {
            $this->assertTrue(Schema::hasColumn($db, $c), $c);
        }

        // as if the DDL had stopped after the first column
        Schema::table($db, function ($t) use ($cols) {
            $t->dropColumn([$cols[1], $cols[2]]);
        });
        $this->assertFalse(Schema::hasColumn($db, $cols[1]));
        System::clearCache();

        $table = CustomTable::getEloquent($table->table_name);
        $result = $manager->provision($table);
        foreach ($cols as $c) {
            $this->assertTrue(Schema::hasColumn($db, $c), "the next provision adds {$c}");
        }
        $this->assertContains($cols[1], $result['added']);
        $this->assertNotContains($cols[0], $result['added'], 'the column that was there is left alone');

        // and a provision of a complete table adds nothing
        $this->assertSame([], $manager->provision(CustomTable::getEloquent($table->table_name))['added']);
    }

    /**
     * ISS00064 (tester): the page said "physical columns prepared" while the columns were still being added. The table
     * is 'provisioning' during every ADD COLUMN and 'provisioned' only after the last one.
     */
    public function testTheTableIsProvisioningWhileTheColumnsAreAdded(): void
    {
        $table = $this->tableWithRows();
        $db = getDBTableName($table);
        $seen = [];
        // an object, not a bool by reference: the listener itself runs a query (TableStorage::fresh)
        $guard = new class () {
            /** @var bool */
            public $inside = false;
        };
        DB::listen(function ($query) use ($table, $db, &$seen, $guard) {
            if ($guard->inside || stripos((string)$query->sql, 'alter table') === false || stripos((string)$query->sql, $db) === false) {
                return;
            }
            $guard->inside = true;
            $seen[] = TableStorage::fresh((int)$table->id)->state();
            $guard->inside = false;
        });
        app(PhysicalSchemaManager::class)->provision($table);

        $this->assertNotEmpty($seen, 'the provision ran ALTER statements');
        $this->assertSame([StorageState::PROVISIONING], array_values(array_unique($seen)), 'provisioning during every ALTER');
        $this->assertSame(StorageState::PROVISIONED, TableStorage::fresh($table)->state(), 'provisioned after the last column');
        $states = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->orderBy('id')->pluck('to_state')->all();
        $this->assertSame([StorageState::PROVISIONING, StorageState::PROVISIONED], $states);
    }

    /**
     * A provision stopped after some columns (the worker was killed) stays 'provisioning': dual-write is not offered
     * (refused), the same job delivered again - twice, as after a restart and a "queue the job again" - finishes it
     * once, and a stopped provision can be undone.
     */
    public function testAStoppedProvisionStaysProvisioningAndTheJobDeliveredAgainFinishesItOnce(): void
    {
        $table = $this->tableWithRows();
        app(PhysicalSchemaManager::class)->provision($table);
        $db = getDBTableName($table);
        $pcol = $this->pcol($table);
        Schema::table($db, function ($t) use ($pcol) {
            $t->dropColumn($pcol);
        });
        DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::PROVISIONING]);
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);

        try {
            app(StorageTransitions::class)->startDualWrite($table);
            $this->fail('dual-write needs every column');
        } catch (StorageConversionException $e) {
            $this->assertSame(StorageState::PROVISIONING, TableStorage::fresh($table)->state());
        }

        $before = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count();
        $generation = TableStorage::fresh($table)->generation();
        (new StorageConversionJob((int)$table->id, StorageConversionJob::OP_PROVISION, $generation, true))->handle();
        $this->assertTrue(Schema::hasColumn($db, $pcol), 'the column the stop left out is added');
        $this->assertSame(StorageState::PROVISIONED, TableStorage::fresh($table)->state());
        $after = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count();
        $this->assertSame($before + 1, $after, 'provisioning -> provisioned once');

        // the old delivery comes back after retry_after: nothing more
        (new StorageConversionJob((int)$table->id, StorageConversionJob::OP_PROVISION, $generation, true))->handle();
        $this->assertSame(StorageState::PROVISIONED, TableStorage::fresh($table)->state());
        $this->assertSame($after, DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count(), 'no second transition, no DDL');
        $this->assertNull(StorageJobProgress::status((int)$table->id), 'the page shows no job in progress');

        // a provision stopped again can be undone from 'provisioning'
        DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::PROVISIONING]);
        app(PhysicalSchemaManager::class)->deprovision(CustomTable::getEloquent($table->table_name));
        $this->assertSame(StorageState::JSON, TableStorage::fresh($table)->state());
        $this->assertFalse(Schema::hasColumn($db, $pcol));
    }

    /** QUEUE_CONNECTION=sync still works: the step runs inside the call, on whatever queue name, and nothing is left "waiting". */
    public function testTheSyncDriverRunsTheStepInside(): void
    {
        config(['queue.default' => 'sync']);
        $table = $this->tableWithRows();
        StorageConversionJob::enqueue((int)$table->id, StorageConversionJob::OP_PROVISION, TableStorage::fresh($table)->generation(), true);
        $this->assertSame(StorageState::PROVISIONED, TableStorage::fresh($table)->state());
        $this->assertNull(StorageJobProgress::status((int)$table->id));
    }
}
