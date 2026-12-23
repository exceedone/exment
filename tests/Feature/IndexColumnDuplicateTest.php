<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalQueryRouting;

/**
 * The index column of a search-enabled column, made when it is read (getIndexColumnName) on a JSON table: another
 * request had made it a moment before (the test machine: the answer of the API after a save, while an administrator
 * had just added the column), and "alter table ... add column" failed with "Duplicate column name" (1060): a 500
 * after the row was committed, and a second record for whoever sent again. A column that is there already means "it
 * is there": the read goes on. The race is made here as the second request meets it: the listing of the columns it
 * knows says the column is missing, the table has it.
 *
 * The schema is changed for real (DDL): NOT transactional.
 */
class IndexColumnDuplicateTest extends FeatureTestBase
{
    /** @var string|null */
    private $tableName;

    protected function setUp(): void
    {
        parent::setUp();
        System::clearRequestSession();
        $this->tableName = 'idxdup_' . substr(md5(uniqid('', true)), 0, 8);
        $table = CustomTable::create(['table_name' => $this->tableName, 'table_view_name' => $this->tableName]);
        System::clearRequestSession();
        CustomColumn::create([
            'custom_table_id' => $table->id,
            'column_name' => 'code',
            'column_view_name' => 'code',
            'column_type' => ColumnType::TEXT,
            'options' => ['index_enabled' => '1'],
        ]);
        System::clearCache();
        System::clearRequestSession();
        if (!PhysicalQueryRouting::allowsReadTimeDdl($this->table())) {
            $this->markTestSkipped('the table reads its typed columns (physical): no index column is made when it is read');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->tableName)) {
            $table = CustomTable::where('table_name', $this->tableName)->first();
            if (isset($table)) {
                $table->delete();
            }
        }
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    private function table(): CustomTable
    {
        System::clearRequestSession();
        $table = CustomTable::getEloquent($this->tableName);
        $this->assertNotNull($table);
        return $table;
    }

    public function testAnIndexColumnMadeByAnotherRequestIsUsed(): void
    {
        $column = CustomColumn::getEloquent('code', $this->table());
        $this->assertInstanceOf(CustomColumn::class, $column);
        $db = getDBTableName($this->table());
        $name = 'column_' . $column->suuid;
        $this->assertTrue(hasColumn($db, $name), 'the index column is there (made when the column was added)');

        // what the second request knows: the listing read before the other one added the column
        $key = sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, $db);
        $listing = array_values(array_filter(\Exceedone\Exment\Services\SchemaColumns::listing($db), function ($c) use ($name) {
            return $c !== $name;
        }));
        System::setRequestSession($key, $listing);
        $this->assertFalse(hasColumn($db, $name), 'this request does not know the column yet');

        // the read makes it: "Duplicate column name" from the database, and the read goes on
        $this->assertSame($name, $column->getIndexColumnName());
        $this->assertTrue(hasColumn($db, $name), 'the listing is read again');
    }

    public function testADuplicateIsKnownByItsCode(): void
    {
        foreach ([1060 => true, 1061 => true, 2705 => true, 1913 => true, 1054 => false, 1146 => false] as $code => $duplicate) {
            $pdo = new \PDOException('test', 0);
            $pdo->errorInfo = ['42S21', $code, 'test'];
            $ex = new \Illuminate\Database\QueryException('mysql', 'alter table x add column y int', [], $pdo);
            $this->assertSame($duplicate, CustomColumn::isDuplicateSchemaObject($ex), "code $code");
        }
    }
}
