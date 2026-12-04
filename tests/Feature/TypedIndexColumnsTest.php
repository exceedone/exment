<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;

/**
 * ISS00064 (C, a trial for 7.4): with exment.typed_index_columns, the index column of a number or
 * a date is made with its type (MySQL / MariaDB), and no CAST is put on it in a sort or a filter.
 *
 * No transactions: ALTER TABLE ends a transaction on MySQL. The indexes made are removed in
 * tearDown().
 */
class TypedIndexColumnsTest extends FeatureTestBase
{
    protected const TABLE = 'all_columns_table_fortest';

    /** @var array<int, array{0: CustomColumn, 1: bool}> the columns changed, with their index before */
    protected array $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL and MariaDB only');
        }
        config(['exment.typed_index_columns' => true]);
    }

    protected function tearDown(): void
    {
        // back as they were (an index of before made again as text)
        config(['exment.typed_index_columns' => false]);
        foreach ($this->made as [$column, $before]) {
            $column->setOption('index_enabled', false);
            $column->save();
            if ($before) {
                $column->setOption('index_enabled', true);
                $column->save();
            }
        }
        parent::tearDown();
    }

    protected function dataType(CustomColumn $column): string
    {
        $row = \DB::selectOne('select DATA_TYPE as t from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?', [getDBTableName($column->custom_table_cache), $column->getIndexColumnName(false)]);
        return strtolower(strval($row->t ?? ''));
    }

    protected function indexOn(string $name): CustomColumn
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertNotNull($table);
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertNotNull($column);
        $before = boolval($column->index_enabled);
        if ($before) {
            // made again with the setting of the test
            $column->setOption('index_enabled', false);
            $column->save();
        }
        $column->setOption('index_enabled', true);
        $column->save();
        $this->made[] = [$column, $before];
        return $column;
    }

    public function testANumberAndADecimalAreIndexedWithTheirTypes(): void
    {
        $integer = $this->indexOn('integer');
        $decimal = $this->indexOn('decimal');
        $this->assertSame('bigint', $this->dataType($integer));
        $this->assertSame('decimal', $this->dataType($decimal));

        // the values read through the typed column are the values of the JSON
        $db = getDBTableName($integer->custom_table_cache);
        $col = $integer->getIndexColumnName(false);
        $rows = \DB::table($db)->whereNotNull("value->integer")->limit(20)->get(['value', $col]);
        foreach ($rows as $row) {
            $json = json_decode(strval($row->value), true);
            $raw = $json['integer'] ?? null;
            if ($raw === null || $raw === '') {
                $this->assertNull($row->{$col});
                continue;
            }
            $this->assertSame(intval($raw), intval($row->{$col}));
        }

        // a sort or a filter reads the column as it is, without CAST (an index can be read)
        $item = $integer->column_item;
        $method = new \ReflectionMethod($item, 'getCastColumn');
        $method->setAccessible(true);
        $this->assertStringNotContainsString('CAST(', strval($method->invoke($item)));
    }

    public function testTurnedOffTheIndexStaysText(): void
    {
        config(['exment.typed_index_columns' => false]);
        $integer = $this->indexOn('integer');
        $this->assertSame('varchar', $this->dataType($integer));
        $item = $integer->column_item;
        $method = new \ReflectionMethod($item, 'getCastColumn');
        $method->setAccessible(true);
        $this->assertStringContainsString('CAST(', strval($method->invoke($item)));
    }
}
