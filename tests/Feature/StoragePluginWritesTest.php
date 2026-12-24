<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;

/**
 * What the writes of a plugin with the query builder and with SQL of its own do, by value, as the notice of its files says it
 * (PluginValueNotices, plugin.value_notice.todo) and the manual lists it. On the three kinds of tables.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StoragePluginWritesTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    /** The value in the JSON of the row 1, null: none. */
    private function inJson(string $db, string $column): ?string
    {
        $value = json_decode(strval(DB::select("select value as j from `$db` where id = 1")[0]->j), true)[$column] ?? null;
        return is_null($value) ? null : strval($value);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testTheWritesOfAPlugin(string $kind): void
    {
        $name = $this->makeTable($kind, 'hyb_ppw_', [['stock', ColumnType::INTEGER, []], ['name', ColumnType::TEXT, []]])->table_name;
        $db = getDBTableName(CustomTable::getEloquent($name));
        $row = fn () => DB::table($db)->where('id', 1);
        $sql = "json_set(value, '$.\"stock\"', 8)";
        $json = $kind === 'json';
        // the column, the value before, the write, the rows it answers (null: refused), the value after
        $writes = [
            'increment' => ['stock', 10, fn () => $row()->increment('value->stock', 5), 1, '15'],
            'decrement' => ['stock', 10, fn () => $row()->decrement('value->stock', 5), 1, '5'],
            'incrementEach' => ['stock', 10, fn () => $row()->incrementEach(['value->stock' => 5]), 1, '15'],
            'the query of a model' => ['stock', 10, fn () => $this->fresh($name)->getValueModel()->newQuery()->where('id', 1)->increment('value->stock', 5), 1, '15'],
            'a part of a number to whole numbers' => ['stock', 10, fn () => $row()->increment('value->stock', 1.5), $json ? 1 : null, $json ? '11.5' : '10'],
            // the JSON has the key with null, which stays: no record is changed (without the key it is one: the key is written)
            'no value' => ['stock', null, fn () => $row()->increment('value->stock', 5), 0, ''],
            'a text' => ['name', 'abc', fn () => $row()->increment('value->name', 5), $json ? 1 : null, $json ? '5' : 'abc'],
            'a text that begins with a number' => ['name', '15 個', fn () => $row()->increment('value->name', 5), $json ? 1 : null, $json ? '20' : '15 個'],
            'an expression' => ['stock', 10, fn () => $row()->update(['value->stock' => DB::raw('8')]), $json ? 1 : null, $json ? '8' : '10'],
            'an expression for the whole value' => ['stock', 10, fn () => $row()->update(['value' => DB::raw($sql)]), $json ? 1 : null, $json ? '8' : '10'],
            // answered as written, and Exment shows the value of before
            'SQL of its own' => ['stock', 10, fn () => DB::update("update `$db` set value = $sql where id = 1"), 1, $json ? '8' : '10'],
        ];
        foreach ($writes as $case => [$column, $before, $write, $answer, $after]) {
            DB::table($db)->delete();
            $model = $this->fresh($name)->getValueModel();
            $model->setAttribute('id', 1);
            $model->setValue([$column => $before])->save();
            try {
                $this->assertSame($answer, $write(), "$kind, $case");
            } catch (StorageConversionException $ex) {
                $this->assertNull($answer, "$kind, $case: " . $ex->getMessage());
            }
            $value = $this->fresh($name)->getValueModel()->newQuery()->findOrFail(1)->getValue($column);
            $this->assertSame($after, is_float($value) ? strval($value + 0) : strval($value), "$kind, $case");
            $own = $case === 'SQL of its own';
            // the copy goes along; without one nothing is written there but by SQL
            $expected = $kind === 'only' ? ($own ? '8' : null) : ($own ? '8' : ($after === '' ? null : $after));
            $this->assertSame($expected, $this->inJson($db, $column), "$kind, $case: the JSON");

            // the record can be saved after it, but not when SQL has changed its JSON beside the typed column
            System::clearRequestSession();
            try {
                $this->fresh($name)->getValueModel()->newQuery()->findOrFail(1)->setValue($column === 'name' ? ['stock' => 3] : ['name' => 'later'])->save();
                $this->assertFalse($own && !$json, "$kind, $case: saved");
            } catch (StorageConversionException $ex) {
                $this->assertTrue($own && !$json, "$kind, $case: " . $ex->getMessage());
            }
        }
    }
}
