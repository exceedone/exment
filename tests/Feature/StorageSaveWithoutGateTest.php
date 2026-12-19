<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\StorageWriteGate;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\UnavailableConversion;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;

/**
 * A model save of a JSON table on a site where the conversion cannot run takes no gate: no
 * transaction of its own and no shared lock on the custom_tables row (ISS00064 H-02). Where the
 * conversion is available, or the table is not JSON, the gate stays.
 */
class StorageSaveWithoutGateTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // EXMENT_TEST_FORCE_PHYSICAL_ONLY makes every table physical only and the conversion available: this file tests
        // a JSON table while the conversion is off
        if (\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('every table is physical only (EXMENT_TEST_FORCE_PHYSICAL_ONLY)');
        }
        $this->initAllTest();
        if (!TableStorage::installed()) {
            $this->markTestSkipped('storage columns are not installed');
        }
    }

    private function table(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
    }

    private function bind(bool $available): void
    {
        $this->app->instance(ConversionAvailability::class, $available ? new class () implements ConversionAvailability {
            public function isAvailable(): bool
            {
                return true;
            }

            public function missing(): array
            {
                return [];
            }
        } : new UnavailableConversion());
    }

    /**
     * Saves one value and returns [transactions begun, queries that lock the storage row].
     *
     * @return array{0:int, 1:int}
     */
    private function saveOne(): array
    {
        $began = 0;
        $locks = 0;
        $this->app['events']->listen(TransactionBeginning::class, function () use (&$began) {
            $began++;
        });
        DB::listen(function ($query) use (&$locks) {
            $sql = strtolower($query->sql);
            if (strpos($sql, 'custom_tables') !== false && strpos($sql, 'storage_state') !== false && preg_match('/lock in share mode|for share|holdlock/', $sql)) {
                $locks++;
            }
        });

        $model = $this->table()->getValueModel();
        $model->setValue('text', 'h02-' . uniqid());
        $model->save();
        $this->assertNotNull($model->id);

        return [$began, $locks];
    }

    public function testUnavailableAndJsonSavesWithoutTheGate(): void
    {
        $this->bind(false);
        $this->assertTrue(StorageWriteGate::skipsGate($this->table()));

        [$began, $locks] = $this->saveOne();
        $this->assertSame(0, $locks, 'no shared lock on the custom_tables row');
        $this->assertSame(0, $began, 'no transaction of the save itself');
    }

    public function testAvailableKeepsTheGate(): void
    {
        $this->bind(true);
        $this->assertFalse(StorageWriteGate::skipsGate($this->table()));

        [$began, $locks] = $this->saveOne();
        $this->assertGreaterThanOrEqual(1, $locks);
        $this->assertGreaterThanOrEqual(1, $began);
    }

    public function testATableThatIsNotJsonKeepsTheGateEvenWhenUnavailable(): void
    {
        $this->bind(false);
        foreach ([['physical', 'physical_read'], ['json', 'provisioned'], ['json', 'dualwrite'], ['json', 'cleaned'], ['json', 'failed']] as [$mode, $state]) {
            $table = $this->table();
            $table->setAttribute('storage_mode', $mode);
            $table->setAttribute('storage_state', $state);
            $this->assertFalse(StorageWriteGate::skipsGate($table), "$mode/$state");
        }
    }
}
