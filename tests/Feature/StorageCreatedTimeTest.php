<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A date column that registers the time at creation keeps it when the record is changed, whatever a save gives for it, on
 * every kind of table.
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh.
 */
class StorageCreatedTimeTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    #[DataProvider('kinds')]
    public function testTheTimeRegisteredAtCreationStays(string $kind): void
    {
        $table = $this->makeTable($kind, 'hyb_tco_', [
            ['title', ColumnType::TEXT, []],
            ['made', ColumnType::DATETIME, ['datetime_now_creating' => '1']],
            ['made_day', ColumnType::DATE, ['datetime_now_creating' => '1']],
        ]);
        $model = $table->getValueModel();
        $model->setValue('title', 'a')->save();
        $id = $model->id;
        $made = strval(array_get($table->getValueModel($id)->value, 'made'));
        $this->assertNotEmpty($made);

        $model = $this->fresh($table->table_name)->getValueModel($id);
        $model->setValue(['title' => 'b', 'made' => '2001-02-03 04:05:06', 'made_day' => '2001-02-03'])->save();
        $value = $this->fresh($table->table_name)->getValueModel($id)->value;
        $this->assertSame('b', $value['title']);
        $this->assertSame($made, strval($value['made']));
        $this->assertNotSame('2001-02-03', strval($value['made_day']));
    }
}
