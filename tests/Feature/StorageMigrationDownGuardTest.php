<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rolling the storage migrations back while a table is not plain JSON would leave its typed columns
 * (pcol_*, value_original) behind and lose the metadata that says where its values are: down() stops
 * before it drops anything (ISS00064 H-10). Only the refusal is run: the accepted path drops columns
 * (DDL), which this test database cannot take back.
 */
class StorageMigrationDownGuardTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        if (!TableStorage::installed()) {
            $this->markTestSkipped('storage columns are not installed');
        }
    }

    /** @return array<string, string> */
    private function migrations(): array
    {
        return [
            'columns' => '2026_11_25_000000_add_storage_columns_to_custom_tables.php',
            'runs' => '2026_11_25_000001_create_storage_conversion_tables.php',
        ];
    }

    public function testDownIsRefusedWhileATableIsNotJson(): void
    {
        $id = DB::table('custom_tables')->where('table_name', TestDefine::TESTDATA_TABLE_NAME_EDIT)->value('id');
        DB::table('custom_tables')->where('id', $id)->update(['storage_state' => 'provisioned']);

        foreach ($this->migrations() as $name => $file) {
            $migration = require dirname(__DIR__, 2) . '/database/migrations/' . $file;
            try {
                $migration->down();
                $this->fail("$name: down() must be refused");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('rollback refused', $e->getMessage(), $name);
                $this->assertStringContainsString((string)$id, $e->getMessage(), $name);
            }
        }
        // nothing was dropped
        foreach (['storage_mode', 'storage_state', 'storage_generation'] as $column) {
            $this->assertTrue(Schema::hasColumn('custom_tables', $column), $column);
        }
        foreach (['custom_table_storage_transitions', 'custom_table_storage_pending_rows', 'custom_table_storage_runs'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }

    public function testAPhysicalModeIsRefusedToo(): void
    {
        $id = DB::table('custom_tables')->where('table_name', TestDefine::TESTDATA_TABLE_NAME_EDIT)->value('id');
        DB::table('custom_tables')->where('id', $id)->update(['storage_mode' => 'physical']);

        $migration = require dirname(__DIR__, 2) . '/database/migrations/' . $this->migrations()['columns'];
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }
}
