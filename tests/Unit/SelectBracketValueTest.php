<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * #2992: a choice with both "[" and "]" in it ("AAA[BBB]CCC", "[東京]★Web")
 * was read as a JSON list on the data list and the detail page, and shown
 * blank. Only a real JSON list is read as a list.
 *
 * The seeded select columns are used; their choices are set in memory only,
 * so nothing is saved.
 */
class SelectBracketValueTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;

    /** the values to check: both brackets, one of them, and braces */
    protected const VALUES = [
        'AAA[BBB]CCC',
        '[東京]★Web',
        '[A]',
        'AAA[BBB',
        'AAABBB]CCC',
        '{波カッコ}',
    ];

    /**
     * @return void
     */
    protected function init()
    {
        $this->initAllTest();
        System::clearRequestSession();
    }

    /**
     * A seeded column read straight from the database, with the choices set in memory.
     *
     * @param string $column_name
     * @param string $select_item the choices, one per line
     * @return CustomColumn
     */
    protected function columnWith(string $column_name, string $select_item): CustomColumn
    {
        $seeded = CustomColumn::getEloquent($column_name, static::TABLE);
        $custom_column = isset($seeded) ? CustomColumn::query()->find($seeded->id) : null;
        if (!($custom_column instanceof CustomColumn)) {
            $this->fail("Fixture column {$column_name} is missing from the seeded database.");
        }

        $key = $custom_column->column_type == 'select_valtext' ? 'select_item_valtext' : 'select_item';
        $custom_column->setOption($key, $select_item);
        $custom_column->setOption('grid_preset', null);
        $custom_column->setOption('grid_style', null);

        return $custom_column;
    }

    /**
     * The column item set to a record holding the given value.
     *
     * @param CustomColumn $custom_column
     * @param mixed $value
     * @param bool $grid_column true: the data list, false: the detail page
     * @return CustomItem
     */
    protected function itemOf(CustomColumn $custom_column, $value, bool $grid_column): CustomItem
    {
        $custom_table = CustomTable::getEloquent($custom_column->custom_table_id);
        if (!isset($custom_table)) {
            $this->fail('The fixture table is missing.');
        }
        $record = $custom_table->getValueModel();
        $record->setValue($custom_column->column_name, $value);

        $item = CustomItem::getItem($custom_column);
        if (!($item instanceof CustomItem)) {
            $this->fail('The column has no column item.');
        }
        if ($grid_column) {
            $item->options(['grid_column' => true]);
        }

        return $item->setCustomValue($record);
    }

    /**
     * The text of the cell, as the browser's textContent reads it.
     *
     * @param mixed $html
     */
    protected function textContent($html): string
    {
        return html_entity_decode(strip_tags(strval($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @param string $column_name
     * @param string $select_item
     * @param mixed $value
     * @param string $expected
     * @param string $message
     * @return void
     */
    protected function assertShown(string $column_name, string $select_item, $value, string $expected, string $message)
    {
        foreach (['list' => true, 'detail' => false] as $screen => $grid_column) {
            $item = $this->itemOf($this->columnWith($column_name, $select_item), $value, $grid_column);
            $this->assertSame($expected, strval($item->text()), "{$message} ({$screen}, text)");
            $this->assertStringContainsString($expected, $this->textContent($item->html()), "{$message} ({$screen}, html)");
        }
    }

    /**
     * @return void
     */
    public function testSingleSelectShowsBracketValues()
    {
        $this->init();
        $select_item = implode("\r\n", static::VALUES);

        foreach (static::VALUES as $value) {
            $this->assertShown('select', $select_item, $value, $value, "select: {$value}");
        }
    }

    /**
     * @return void
     */
    public function testSingleValtextShowsBracketValues()
    {
        $this->init();
        $select_item = implode("\r\n", array_map(function ($v) {
            return "{$v},label {$v}";
        }, static::VALUES));

        foreach (static::VALUES as $value) {
            $this->assertShown('select_valtext', $select_item, $value, "label {$value}", "select_valtext: {$value}");
        }
    }

    /**
     * @return void
     */
    public function testMultipleSelectShowsBracketValues()
    {
        $this->init();
        $select_item = implode("\r\n", static::VALUES);
        $word = strval(exmtrans('common.separate_word'));

        foreach (static::VALUES as $value) {
            $this->assertShown('select_multiple', $select_item, [$value], $value, "select_multiple: {$value}");
        }
        $this->assertShown('select_multiple', $select_item, ['AAA[BBB]CCC', '[東京]★Web'], 'AAA[BBB]CCC' . $word . '[東京]★Web', 'select_multiple: two values');
    }

    /**
     * @return void
     */
    public function testMultipleValtextShowsBracketValues()
    {
        $this->init();
        $select_item = implode("\r\n", array_map(function ($v) {
            return "{$v},label {$v}";
        }, static::VALUES));
        $word = strval(exmtrans('common.separate_word'));

        foreach (static::VALUES as $value) {
            $this->assertShown('select_valtext_multiple', $select_item, [$value], "label {$value}", "select_valtext_multiple: {$value}");
        }
        $this->assertShown('select_valtext_multiple', $select_item, ['AAA[BBB]CCC', '[東京]★Web'], 'label AAA[BBB]CCC' . $word . 'label [東京]★Web', 'select_valtext_multiple: two values');
    }

    /**
     * A list kept as a JSON string is still read as that list.
     *
     * @return void
     */
    public function testJsonListStillReadAsList()
    {
        $this->init();
        $word = strval(exmtrans('common.separate_word'));

        $this->assertShown('select_valtext_multiple', "foo,FOO\r\nbar,BAR\r\nbaz,BAZ", '["foo","bar"]', 'FOO' . $word . 'BAR', 'a JSON list string');
        $this->assertShown('select_valtext_multiple', "foo,FOO\r\nbar,BAR\r\nbaz,BAZ", ['foo', 'bar'], 'FOO' . $word . 'BAR', 'an array');
        $this->assertShown('select_multiple', "foo\r\nbar\r\nbaz", ['foo', 'bar'], 'foo' . $word . 'bar', 'an array, select');
        $this->assertShown('select_valtext_multiple', "a[1]b,X\r\nfoo,FOO", json_encode(['a[1]b', 'foo']), 'X' . $word . 'FOO', 'a JSON list with a bracket value');

        // the value-to-text path for one value
        $item = $this->itemOf($this->columnWith('select_valtext', "foo,FOO\r\nbar,BAR"), 'foo', false);
        $method = new \ReflectionMethod($item, 'getResultForSelect');
        $method->setAccessible(true);
        $this->assertSame('FOO' . $word . 'BAR', $method->invoke($item, '["foo","bar"]', true));
        $this->assertSame(['foo', 'bar'], $method->invoke($item, '["foo","bar"]', false));
        $this->assertSame('AAA[BBB]CCC', $method->invoke($item, 'AAA[BBB]CCC', false));
        $this->assertSame('[]', $method->invoke($item, '[]', false));
    }
}
