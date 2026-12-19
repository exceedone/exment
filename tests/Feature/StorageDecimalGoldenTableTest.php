<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Tests\Support\DecimalGoldenTable;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;

/**
 * The golden table of the decimal and currency columns (DecimalGoldenTable) on a JSON table and, after the
 * conversion, on the same table reading its typed columns (old rows and new rows).
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageDecimalGoldenTableTest extends ApiTestBase
{
    use IsolatedStorageFixture;
    use DecimalGoldenTable;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    public function testTheGoldenTableHasOnlyTheAllowedDifferencesFrom7316(): void
    {
        $lines = $this->assertGoldenTableIsConsistent();
        $this->assertCount(count(static::$goldenValues) * count(static::$goldenColumns), $lines);
    }

    public function testEveryExitGivesTheGoldenValueOnJsonAndPhysicalTables(): void
    {
        $table = $this->newTable('hyb_gold_' . substr(md5((string)microtime(true)), 0, 8), $this->goldenColumnDefinitions());
        $json = $this->saveGoldenRows($table);
        $this->assertGoldenExits($table, $json, 'json');
        $this->assertDecimalPlacesFormDefault($table);

        $this->toPhysicalRead($table);
        $this->assertGoldenExits($table, $json, 'physical, rows of before');
        $this->be(\Exceedone\Exment\Model\LoginUser::find(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $physical = $this->saveGoldenRows(\Exceedone\Exment\Model\CustomTable::getEloquent($table->table_name));
        $this->assertGoldenExits($table, $physical, 'physical, new rows');
    }

    /**
     * Export (CSV, XLSX), then import the same file by id, on a JSON table and on the same table converted: every value
     * of the decimal and the text columns as it was ("-0" and "+5" of a text column stay texts; 0.00005 of a decimal
     * column, a number cell in the XLSX, is imported again).
     */
    public function testExportThenImportKeepsEveryValueOnJsonAndPhysicalTables(): void
    {
        $table = $this->newTable('hyb_grt_' . substr(md5((string)microtime(true)), 0, 8), $this->roundTripColumnDefinitions());
        $ids = $this->saveRoundTripRows($table);
        $this->assertExportImportRoundTrip($table, $ids, 'json');

        $this->toPhysicalRead($table);
        $this->goldenAsAdmin();
        $this->assertExportImportRoundTrip($table, $ids, 'physical');
        // and rows saved after the conversion
        $newIds = $this->saveRoundTripRows(\Exceedone\Exment\Model\CustomTable::getEloquent($table->table_name));
        $this->assertExportImportRoundTrip($table, $newIds, 'physical, new rows');
    }
}
