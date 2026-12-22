<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\ValuePath;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * A plugin or an SQL that changes the JSON `value` of a row around Exment (ISS00064 H-07): a table that
 * reads physical shows the typed columns, so a screen that saved the row would write the old typed value
 * over that change. The save is refused and logged; every other save is as before. ISOLATED test database
 * only; NOT transactional (creates tables, runs DDL).
 */
class StorageRawJsonWriteTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    private function table(bool $physical): CustomTable
    {
        $table = $this->newTable('hyb_raw_' . substr(md5((string)microtime(true)), 0, 8), [
            ['label', ColumnType::TEXT, []],
            ['num', ColumnType::INTEGER, []],
            ['memo', ColumnType::TEXT, []],
        ]);
        foreach (['a' => '1', 'b' => '2'] as $label => $num) {
            $m = $table->getValueModel();
            $m->setValue(['label' => $label, 'num' => $num, 'memo' => 'm'])->save();
        }
        if ($physical) {
            $this->toPhysicalRead($table);
        } else {
            app(PhysicalSchemaManager::class)->provision($table);
            app(StorageTransitions::class)->startDualWrite($table);
            System::clearCache();
        }
        return CustomTable::getEloquent($table->table_name);
    }

    /** SQL written by hand (the values of the query builder reach the typed columns: ValuePath): the JSON only */
    private function rawJson(CustomTable $table, int $id, string $key, $value): void
    {
        $row = DB::table(getDBTableName($table))->where('id', $id)->first();
        $json = json_decode((string)$row->value, true);
        $json[$key] = $value;
        ValuePath::asItIs(fn () => DB::table(getDBTableName($table))->where('id', $id)->update(['value' => json_encode($json)]));
        System::clearRequestSession();
    }

    private function firstId(CustomTable $table): int
    {
        return (int)DB::table(getDBTableName($table))->orderBy('id')->value('id');
    }

    public function testASaveOverAChangeMadeAroundExmentIsRefused(): void
    {
        $table = $this->table(true);
        $id = $this->firstId($table);
        $this->rawJson($table, $id, 'num', '999');

        $model = CustomTable::getEloquent($table->table_name)->getValueModel($id);
        $model->setValue('memo', 'edited on the screen');
        try {
            $model->save();
            $this->fail('the save must be refused');
        } catch (StorageConversionException $e) {
            $this->assertStringContainsString('num', $e->getMessage());
        }
        // nothing was written: the change of the plugin is still in the JSON, the memo is not
        $json = json_decode((string)DB::table(getDBTableName($table))->where('id', $id)->value('value'), true);
        $this->assertSame('999', (string)$json['num']);
        $this->assertSame('m', $json['memo']);
    }

    public function testASavedRowCanBeSavedAgainAndOtherRowsAreNotAffected(): void
    {
        $table = $this->table(true);
        $ids = DB::table(getDBTableName($table))->orderBy('id')->pluck('id')->all();
        $this->rawJson($table, $ids[0], 'num', '999');

        // the other row, saved twice through the same instance: as before
        $model = CustomTable::getEloquent($table->table_name)->getValueModel($ids[1]);
        $model->setValue('memo', 'one')->save();
        $model->setValue('num', '77')->save();
        $model->setValue('memo', 'two')->save();
        System::clearRequestSession();
        $fresh = CustomTable::getEloquent($table->table_name)->getValueModel($ids[1]);
        $this->assertSame('two', $fresh->getValue('memo'));
        $this->assertSame('77', (string)$fresh->getValue('num'));

        // a new row
        $new = CustomTable::getEloquent($table->table_name)->getValueModel();
        $new->setValue(['label' => 'c', 'num' => '3', 'memo' => 'n'])->save();
        $this->assertNotNull($new->id);
    }

    public function testATableThatReadsJsonIsNotAffected(): void
    {
        $table = $this->table(false);
        $id = $this->firstId($table);
        $this->rawJson($table, $id, 'num', '999');

        $model = CustomTable::getEloquent($table->table_name)->getValueModel($id);
        $model->setValue('memo', 'edited')->save();
        System::clearRequestSession();
        $fresh = CustomTable::getEloquent($table->table_name)->getValueModel($id);
        $this->assertSame('999', (string)$fresh->getValue('num'), 'the JSON is the truth while the table reads it');
        $this->assertSame('edited', $fresh->getValue('memo'));
    }
}
