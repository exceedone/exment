<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\ConversionEligibility;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalOnlyDefault;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The jobs physonly-* (EXMENT_TEST_FORCE_PHYSICAL_ONLY=1) prove something only when the tables of the test data really
 * have no JSON copy. A table that cannot be made so stays JSON, with nothing but a line in the log: the table with every
 * column type did (too wide), and the tests on it were green on a JSON table until 2026-12-22.
 */
class PhysicalOnlyTestDataTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('EXMENT_TEST_FORCE_PHYSICAL_ONLY is not set');
        }
        $this->initAllTest();
    }

    public function testNoTableOfTheTestDataKeepsTheJsonCopy(): void
    {
        $tables = (new \ReflectionClass(TestDefine::class))->getConstants();
        $json = [];
        $seen = 0;
        foreach ($tables as $constant => $name) {
            if (!str_starts_with($constant, 'TESTDATA_TABLE_NAME_') || !is_string($name)) {
                continue;
            }
            $table = CustomTable::getEloquent($name);
            if (!($table instanceof CustomTable) || ConversionEligibility::isSystemTable($table)) {
                continue;
            }
            $seen++;
            $asAsked = PhysicalOnlyDefault::keepsCopyForTests()
                ? TableStorage::fresh($table)->state() === StorageState::PHYSICAL_READ
                : ShadowlessQuery::appliesTo($table);
            if (!$asAsked) {
                $json[] = $name;
            }
        }
        $this->assertGreaterThan(10, $seen, 'the tables of the test data are looked at');
        $this->assertSame([], $json, 'these tables are not in the form this run asks for: the tests on them prove nothing in this mode');
    }

    /** Every column type has rows in typed columns: a new type, or a type left out of the table, is noticed. */
    public function testEveryColumnTypeIsInTypedColumns(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $this->assertInstanceOf(CustomTable::class, $table);
        $typed = [];
        foreach ($table->custom_columns as $column) {
            if (hasColumn(getDBTableName($table), PhysicalNaming::stagingColumn($column))) {
                $typed[] = strval($column->column_type);
            }
        }
        $all = array_values((new \ReflectionClass(ColumnType::class))->getConstants());
        $missing = array_values(array_filter($all, fn ($type) => is_string($type) && !in_array($type, $typed, true)));
        $this->assertSame([], $missing);
        $this->assertGreaterThan(0, $table->getValueModel()->withoutGlobalScopes()->count(), 'with rows');
    }
}
