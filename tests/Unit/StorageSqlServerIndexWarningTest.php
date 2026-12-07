<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Storage\StorageAutoIndexer;

/**
 * The storage conversion screen warns, before the cutover, that a SQL Server which cannot build an index
 * online creates no index for the typed columns (or builds it offline and locks the table). The warning is
 * a view of its own, so it is checked for each mode of StorageAutoIndexer::sqlServerIndexMode(), and the
 * modes themselves are checked where the driver is SQL Server.
 */
class StorageSqlServerIndexWarningTest extends UnitTestBase
{
    private function render(?string $mode): string
    {
        return trim(view('exment::storage-conversion.sqlsrv-index-warning', ['mode' => $mode])->render());
    }

    public function testTheRefusedModeWarnsThatNoIndexIsCreated(): void
    {
        $html = $this->render('refused');
        $this->assertStringContainsString(e(exmtrans('storage_conversion.cutover_sqlsrv_index_refused')), $html);
        $this->assertStringNotContainsString(e(exmtrans('storage_conversion.cutover_sqlsrv_index_offline')), $html);
    }

    public function testTheOfflineModeWarnsThatTheTableIsLocked(): void
    {
        $html = $this->render('offline');
        $this->assertStringContainsString(e(exmtrans('storage_conversion.cutover_sqlsrv_index_offline')), $html);
        $this->assertStringNotContainsString(e(exmtrans('storage_conversion.cutover_sqlsrv_index_refused')), $html);
    }

    public function testNothingIsShownWhereIndexesCanBeBuiltOnlineOrOnAnotherDriver(): void
    {
        $this->assertSame('', $this->render('online'));
        $this->assertSame('', $this->render(null));
    }

    public function testBothTextsExistInEveryLanguageAndAreNotTheKey(): void
    {
        foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
            foreach (['refused', 'offline'] as $mode) {
                $key = 'storage_conversion.cutover_sqlsrv_index_' . $mode;
                $text = trans('exment::exment.' . $key, [], $locale);
                $this->assertNotSame('exment::exment.' . $key, $text, "$locale lacks $key");
                $this->assertStringContainsString('EXMENT_STORAGE_AUTO_INDEX_SQLSRV_ALLOW_OFFLINE', $text, "$locale $key names the setting");
            }
        }
    }

    public function testTheModeFollowsTheSettingOnSqlServerAndIsNullElsewhere(): void
    {
        $mode = StorageAutoIndexer::sqlServerIndexMode();
        if (\Exceedone\Exment\Services\Storage\PhysicalSchemaManager::driverFamily() !== 'sqlsrv') {
            $this->assertNull($mode);
            return;
        }
        if ($mode === 'online') {
            $this->markTestSkipped('this SQL Server builds indexes online: the refused and offline modes cannot be reached');
        }
        config(['exment.storage_auto_index_sqlsrv_allow_offline' => false]);
        $this->assertSame('refused', StorageAutoIndexer::sqlServerIndexMode());
        config(['exment.storage_auto_index_sqlsrv_allow_offline' => true]);
        $this->assertSame('offline', StorageAutoIndexer::sqlServerIndexMode());
    }
}
