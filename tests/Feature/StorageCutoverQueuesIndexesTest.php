<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageL5Report;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The cutover posted on the management screen queues the indexes of the index setting (ISS00064 H-11 / H-21):
 * through the HTTP kernel, as the administrator submits it. ISOLATED test database only; NOT transactional
 * (creates tables, runs DDL).
 */
class StorageCutoverQueuesIndexesTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    private function asAdmin(): void
    {
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    /**
     * the table, brought to awaiting_confirmation (everything the screen does before the cutover)
     * @param array<mixed> $columns
     */
    private function awaitingConfirmation(array $columns): CustomTable
    {
        $table = $this->newTable('hyb_cut_' . substr(md5((string)microtime(true)), 0, 8), $columns);
        $m = $table->getValueModel();
        $m->setValue(['searched' => '5', 'plain' => '6'])->save();
        $t = app(StorageTransitions::class);
        app(PhysicalSchemaManager::class)->provision($table);
        $t->startDualWrite($table);
        sleep(1);
        $t->startBackfill($table, $this->attestation());
        $status = app(StorageBackfill::class)->run($table, 500, 100);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $status['status'], json_encode($status));
        $t->startVerification($table);
        $verify = app(StorageVerifier::class)->run($table, 500, 100);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $verify['result'], json_encode($verify));
        $t->awaitConfirmation($table);
        sleep(1);
        return CustomTable::getEloquent($table->table_name);
    }

    /** post the cutover as the form of the screen does */
    private function postCutover(CustomTable $table): void
    {
        $run = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, TableStorage::fresh($table)->generation());
        $form = ['confirm_l5' => '1', 'run_id' => $run->id, 'generation' => $run->generation, 'report_version' => StorageL5Report::fromRun($run)->version(), 'attest_measures' => 'isolated test database'];
        foreach (DrainAttestation::REQUIRED as $code) {
            $form['attest_' . $code] = '1';
        }
        $this->asAdmin();
        $this->post(admin_url("storage_conversion/{$table->id}/cutover"), $form)->assertRedirect();
        System::clearCache();
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state(), 'the cutover was done');
    }

    /**
     * @return array<mixed>
     */
    private function indexJobs(): array
    {
        return Bus::dispatched(StorageConversionJob::class, fn (StorageConversionJob $job) => $job->operation === StorageConversionJob::OP_INDEX)->all();
    }

    public function testTheCutoverQueuesTheIndexJobWhenTheSettingHasColumns(): void
    {
        $table = $this->awaitingConfirmation([
            ['searched', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['plain', ColumnType::INTEGER, []],
        ]);
        Bus::fake([StorageConversionJob::class]);
        $this->postCutover($table);
        $jobs = $this->indexJobs();
        $this->assertCount(1, $jobs, 'one index job is queued by the cutover');
        $this->assertSame((int)$table->id, $jobs[0]->tableId);
    }

    public function testTheCutoverQueuesNothingWhenNoColumnHasTheSetting(): void
    {
        $table = $this->awaitingConfirmation([
            ['searched', ColumnType::INTEGER, []],
            ['plain', ColumnType::INTEGER, []],
        ]);
        $this->assertNull(config('exment.storage_auto_index_budget'));
        Bus::fake([StorageConversionJob::class]);
        $this->postCutover($table);
        $this->assertCount(0, $this->indexJobs(), 'nothing to index without a budget: no job');
    }

    /** the queue is sync in the tests: the job runs inside the request, and the index exists afterwards */
    public function testTheQueuedJobCreatesTheIndexOfTheSetting(): void
    {
        if (DB::getDriverName() === 'sqlsrv') {
            $this->markTestSkipped('SQL Server builds the index only online or with the explicit offline permission (H-21)');
        }
        $table = $this->awaitingConfirmation([
            ['searched', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['plain', ColumnType::INTEGER, []],
        ]);
        $db = getDBTableName($table);
        $searched = CustomColumn::getEloquent('searched', $table);
        $plain = CustomColumn::getEloquent('plain', $table);
        $this->postCutover($table);
        $names = array_map(fn ($i) => (string)$i['name'], Schema::getIndexes($db));
        $this->assertContains(PhysicalNaming::stagingIndex($searched), $names, 'the column of the index setting has its index after the cutover');
        $this->assertNotContains(PhysicalNaming::stagingIndex($plain), $names, 'a column without the setting has none');
    }
}
