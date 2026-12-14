<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The storage conversion screen of a table carries the warning about the indexes of the typed columns on a
 * SQL Server that cannot build an index online (the page includes the view that the unit test of the warning
 * checks for every mode). Only a SQL Server that is not Enterprise can show it, so the other drivers skip.
 */
class StorageSqlServerIndexWarningPageTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        if (!TableStorage::installed()) {
            $this->markTestSkipped('storage columns are not installed');
        }
        $mode = StorageAutoIndexer::sqlServerIndexMode();
        if ($mode === null || $mode === 'online') {
            $this->markTestSkipped('the warning is for a SQL Server that cannot build an index online');
        }
        $this->app->instance(ConversionAvailability::class, new class () implements ConversionAvailability {
            public function isAvailable(): bool
            {
                return true;
            }

            public function missing(): array
            {
                return [];
            }
        });
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    private function page(): string
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        System::clearRequestSession();
        return $this->get(admin_url('storage_conversion/' . $table->id))->assertOk()->getContent();
    }

    public function testThePageWarnsThatNoIndexIsCreatedByDefault(): void
    {
        config(['exment.storage_auto_index_sqlsrv_allow_offline' => false]);
        $html = $this->page();
        $this->assertStringContainsString(e(exmtrans('storage_conversion.cutover_sqlsrv_index_refused')), $html);
        $this->assertStringNotContainsString(e(exmtrans('storage_conversion.cutover_sqlsrv_index_offline')), $html);
    }

    public function testThePageWarnsThatTheTableIsLockedWhenOfflineBuildsAreAllowed(): void
    {
        config(['exment.storage_auto_index_sqlsrv_allow_offline' => true]);
        $html = $this->page();
        $this->assertStringContainsString(e(exmtrans('storage_conversion.cutover_sqlsrv_index_offline')), $html);
        $this->assertStringNotContainsString(e(exmtrans('storage_conversion.cutover_sqlsrv_index_refused')), $html);
    }
}
