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

    /**
     * getQueryKey() in the place of getIndexColumnName(), as the notice says it (plugin.value_notice.index_column): the same
     * records in every form of a query, on the three kinds of tables. getIndexQueryKey() (from 8.0) too.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testTheKeyInThePlaceOfTheIndexColumn(string $kind): void
    {
        $index = ['index_enabled' => '1'];
        $name = $this->makeTable($kind, 'hyb_ppk_', [['title', ColumnType::TEXT, $index], ['stock', ColumnType::INTEGER, $index], ['day', ColumnType::DATE, $index]])->table_name;
        foreach ([['Exment a', 10, '2026-02-01'], ['Exment b', 9, '2026-01-01'], ['Other', 100, '2026-03-01'], ['Exment a', 5, null]] as [$title, $stock, $day]) {
            $this->fresh($name)->getValueModel()->setValue(['title' => $title, 'stock' => $stock, 'day' => $day])->save();
        }
        $db = getDBTableName($this->fresh($name));
        $query = fn () => $this->fresh($name)->getValueModel()->newQuery();
        $answers = function (string $method) use ($name, $db, $query): array {
            $key = fn (string $column): string => $this->column($this->fresh($name), $column)->{$method}();
            [$title, $stock, $day] = [$key('title'), $key('stock'), $key('day')];
            return [
                'like' => $query()->where($title, 'LIKE', 'Exment%')->orderBy('id')->pluck('id')->all(),
                'equal' => $query()->where($title, 'Exment a')->orderBy('id')->pluck('id')->all(),
                'number' => $query()->where($stock, 10)->pluck('id')->all(),
                'in' => $query()->whereIn($day, ['2026-01-01', '2026-03-01'])->orderBy('id')->pluck('id')->all(),
                'between' => $query()->whereBetween($day, ['2026-01-15', '2026-12-31'])->orderBy('id')->pluck('id')->all(),
                'null' => $query()->whereNull($day)->pluck('id')->all(),
                'order' => $query()->orderBy($day, 'desc')->orderBy('id')->pluck('id')->all(),
                'order of a text' => $query()->orderBy($title)->orderBy('id')->pluck('id')->all(),
                'select' => $query()->orderBy('id')->get(['id', $title])->map(fn ($row) => $row->getAttribute($title))->all(),
                'select of a date' => $query()->orderBy('id')->pluck($day)->map(fn ($value) => $value === null ? null : substr(strval($value), 0, 10))->all(),
                'group' => $query()->select($title)->selectRaw('count(*) as c')->groupBy($title)->orderBy($title)->pluck('c')->map(fn ($count) => intval($count))->all(),
                'join' => DB::table("$db as a")->join("$db as b", "a.$title", '=', "b.$title")->whereColumn('a.id', '<', 'b.id')->get(['a.id as x', 'b.id as y'])->map(fn ($row) => [$row->x, $row->y])->all(),
                /** @phpstan-ignore argument.type (the name of the column) */
                'raw' => $query()->whereRaw("$title like ?", ['Other%'])->pluck('id')->all(),
            ];
        };
        $expected = [
            'like' => [1, 2, 4], 'equal' => [1, 4], 'number' => [1], 'in' => [2, 3], 'between' => [1, 3], 'null' => [4], 'order' => [3, 1, 2, 4], 'order of a text' => [1, 4, 2, 3],
            'select' => ['Exment a', 'Exment b', 'Other', 'Exment a'], 'select of a date' => ['2026-02-01', '2026-01-01', '2026-03-01', null],
            'group' => [2, 1, 1], 'join' => [[1, 4]], 'raw' => [3],
        ];
        $this->assertEquals($expected, $answers('getQueryKey'), "$kind, getQueryKey");
        $this->assertEquals($expected, $answers('getIndexQueryKey'), "$kind, getIndexQueryKey");
        if ($kind === 'only') {
            // what the notice is about: nothing is found, or there is no such column (a text may be found)
            foreach (['stock' => 10, 'day' => '2026-02-01'] as $column => $value) {
                try {
                    $this->assertSame([], $query()->where($this->column($this->fresh($name), $column)->getIndexColumnName(), $value)->pluck('id')->all(), $column);
                } catch (\Illuminate\Database\QueryException $ex) {
                    $this->assertStringContainsString('column_', $ex->getMessage());
                }
            }
        } else {
            $this->assertEquals($expected, $answers('getIndexColumnName'), "$kind, getIndexColumnName");
        }
    }
}
