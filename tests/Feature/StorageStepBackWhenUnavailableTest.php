<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StagingCleanup;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\UnavailableConversion;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;

/**
 * A restore is refused while any table is not JSON (StorageStateBulkLoadPreflight). On a site where the
 * conversion is not available (a flag turned off, a restore to another site) the way back to JSON must
 * stay open: rollback, cancel, cleanup and deprovision run, the forward steps stay refused (ISS00064
 * H-08). ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageStepBackWhenUnavailableTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    public function testTheWayBackToJsonIsOpenWhileTheConversionIsUnavailable(): void
    {
        $table = $this->newTable('hyb_back_' . substr(md5((string)microtime(true)), 0, 8), [
            ['label', ColumnType::TEXT, []],
            ['num', ColumnType::INTEGER, []],
        ]);
        $m = $table->getValueModel();
        $m->setValue(['label' => 'a', 'num' => '1'])->save();
        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        $this->assertContains((int)$table->id, TableStorage::nonJsonTableIds());

        // the site cannot convert any more
        $this->app->instance(ConversionAvailability::class, new UnavailableConversion());
        $transitions = app(StorageTransitions::class);
        $manager = app(PhysicalSchemaManager::class);

        // forward: refused
        try {
            $transitions->startDualWrite($table);
            $this->fail('a forward step must stay refused');
        } catch (StorageConversionException $e) {
            $this->assertStringContainsString('not available', $e->getMessage());
        }

        // back: rollback, cancel, cleanup (the job), deprovision
        $transitions->rollback($table, $this->attestation(), true);
        $this->assertSame(StorageState::DUALWRITE, TableStorage::fresh($table)->state());
        $transitions->cancel($table);
        $this->assertSame(StorageState::PROVISIONED, TableStorage::fresh($table)->state());
        app(StagingCleanup::class)->startConfirmed($table, (string)$table->table_name);
        (new StorageConversionJob((int)$table->id, StorageConversionJob::OP_CLEANUP, TableStorage::fresh($table)->generation()))->handle();
        $manager->deprovision($table);
        System::clearCache();

        $this->assertTrue(TableStorage::fresh($table)->isJson());
        $this->assertNotContains((int)$table->id, TableStorage::nonJsonTableIds(), 'a restore no longer waits for this table');
        // the value is still there
        $this->assertSame('a', CustomTable::getEloquent($table->table_name)->getValueModel((int)$m->id)->getValue('label'));
    }

    public function testTheScreenOffersTheStepsBackWhileUnavailable(): void
    {
        $view = file_get_contents(dirname(__DIR__, 2) . '/resources/views/storage-conversion/show.blade.php');
        $this->assertStringContainsString("\$backDisabled = '';", $view);
        foreach (['action_cleanup', 'action_deprovision', 'action_cancel', 'action_rollback'] as $key) {
            $this->assertMatchesRegularExpression('/\{\{ \$backDisabled \}\}[^\n]*storage_conversion\.' . $key . "'/", $view, $key);
        }
        foreach (['action_provision', 'action_dualwrite', 'action_cutover', 'action_backfill'] as $key) {
            $this->assertDoesNotMatchRegularExpression('/\{\{ \$backDisabled \}\}[^\n]*storage_conversion\.' . $key . "'/", $view, $key);
        }
    }
}
