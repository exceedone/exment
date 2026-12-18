<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\Support\DecimalGoldenTable;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The golden table of the decimal and currency columns (DecimalGoldenTable) on 7.3: a table made for the test.
 * The schema is changed for real (DDL ends a transaction on MySQL): NOT transactional; the table is removed at the end.
 */
class DecimalGoldenTableTest extends ApiTestBase
{
    use DecimalGoldenTable;

    /** @var string|null */
    private $tableName;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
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

    private function goldenTable(): CustomTable
    {
        $this->tableName = 'decgold_' . substr(md5(uniqid('', true)), 0, 8);
        $table = CustomTable::create([
            'table_name' => $this->tableName,
            'table_view_name' => $this->tableName,
        ]);
        System::clearRequestSession();
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $class */
        $class = ltrim(getModelName($table, true), '\\');
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$this->tableName => $class]);
        foreach ($this->goldenColumnDefinitions() as [$name, $type, $options]) {
            CustomColumn::create([
                'custom_table_id' => $table->id,
                'column_name' => $name,
                'column_view_name' => $name,
                'column_type' => $type,
                'options' => $options,
            ]);
        }
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($this->tableName);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    public function testTheGoldenTableHasOnlyTheAllowedDifferencesFrom7316(): void
    {
        $lines = $this->assertGoldenTableIsConsistent();
        $this->assertCount(count(static::$goldenValues) * count(static::$goldenColumns), $lines);
    }

    public function testEveryExitGivesTheGoldenValue(): void
    {
        $table = $this->goldenTable();
        $ids = $this->saveGoldenRows($table);
        $this->assertGoldenExits($table, $ids, 'json');
        $this->assertDecimalPlacesFormDefault($table);
    }
}
