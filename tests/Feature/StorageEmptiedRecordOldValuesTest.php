<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * A conversion that was cancelled leaves the values of then in the typed columns. A record a person emptied since has none in
 * the JSON, which is the truth there: the old values are never shown and never saved again.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageEmptiedRecordOldValuesTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!StorageDefaults::driverSupported()) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'json']);
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    private function find(CustomTable $table, int $id): CustomValue
    {
        $model = $this->fresh($table->table_name)->getValueModel()->query()->where('id', $id)->first();
        $this->assertInstanceOf(CustomValue::class, $model);
        return $model;
    }

    private function pcol(CustomTable $table, string $name): string
    {
        return PhysicalNaming::stagingColumn(CustomColumn::getEloquent($name, $table));
    }

    /** @return array{0: CustomTable, 1: int} a table whose conversion was cancelled, and the id of a record emptied since */
    private function emptied(): array
    {
        $name = 'hyb_empt_' . substr(md5(uniqid('', true)), 0, 6);
        $this->newTable($name, [['code', ColumnType::TEXT, []], ['qty', ColumnType::INTEGER, []]]);
        $this->fresh($name)->getValueModel()->setValue(['code' => 'old', 'qty' => '1'])->save();
        $this->toPhysicalRead($this->fresh($name));
        $transitions = app(StorageTransitions::class);
        $transitions->rollback($this->fresh($name), $this->attestation(), true);
        $transitions->cancel($this->fresh($name));
        $table = $this->fresh($name);
        $this->assertSame(StorageState::PROVISIONED, TableStorage::fresh($table)->state());
        $id = intval(DB::table(getDBTableName($table))->min('id'));
        $this->find($table, $id)->setValue(['code' => null, 'qty' => null])->save();
        $this->assertNull($this->find($table, $id)->getValue('code'));
        $this->assertSame('old', DB::table(getDBTableName($table))->where('id', $id)->value($this->pcol($table, 'code')), 'left in the typed column');
        return [$this->fresh($name), $id];
    }

    /** 1. The process learns that ANOTHER table changed, between the read of the record and its first value */
    public function testAnotherTableChanged(): void
    {
        [$table, $id] = $this->emptied();
        $row = $this->find($table, $id);
        $other = CustomTable::getEloquent('user');
        $this->assertInstanceOf(CustomTable::class, $other);
        TableStorage::learn($other, TableStorage::fresh($other));
        $this->assertNull($row->getValue('code'));
        $row->setValue('qty', '2')->save();
        $this->assertSame([null, '2'], [$this->find($table, $id)->getValue('code'), strval($this->find($table, $id)->getValue('qty'))]);
    }

    /** 2. Another process starts the conversion of the table again, between the read of the record and its first value */
    public function testTheConversionWasStartedAgain(): void
    {
        [$table, $id] = $this->emptied();
        $row = $table->getValueModel()->query()->where('id', $id)->first();
        $this->assertInstanceOf(CustomValue::class, $row);
        DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::DUALWRITE, 'storage_generation' => TableStorage::fresh($table)->generation() + 1]);
        sleep(2); // the state is asked for once a second
        $this->assertNull($row->getValue('code'));
        $row->setValue('qty', '2')->save();
        $this->assertSame([null, '2'], [$this->find($table, $id)->getValue('code'), strval($this->find($table, $id)->getValue('qty'))]);
    }

    /** 3. The emptied value is entered again, the same as the old one in the typed column */
    public function testTheSameValueIsEnteredAgain(): void
    {
        [$table, $id] = $this->emptied();
        $this->find($table, $id)->setValue('code', 'old')->save();
        $this->assertSame('old', $this->find($table, $id)->getValue('code'));
    }
}
