<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\ColumnItems\CustomColumns\Text;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\CustomColumnTypes;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Column types registered from outside the core (ISS02874, GitHub #606): the rules of a
 * registration, the type offered on the column form, a column of it saved, shown escaped and
 * searched, and what happens once it is no longer registered.
 */
class CustomColumnTypesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        CustomColumnTypes::reset();
    }

    protected function tearDown(): void
    {
        CustomColumnTypes::reset();
        parent::tearDown();
    }

    public function testTheRulesOfARegistration(): void
    {
        $this->assertTrue(CustomColumnTypes::register('test_code', ['class' => TestCodeItem::class, 'label' => ['ja' => 'テストのコード', 'en' => 'Test code'], 'icon' => 'fa-barcode']));
        $this->assertTrue(CustomColumnTypes::has('test_code'));
        $this->assertSame('fa-barcode', ColumnType::getFontAwesomeClass('test_code'));
        $this->assertArrayHasKey('test_code', ColumnType::labels());
        // the first one stays; the keys of the core are refused, and so are bad keys and classes
        $this->assertFalse(CustomColumnTypes::register('test_code', ['class' => TestCodeItem::class, 'label' => 'other']));
        $this->assertFalse(CustomColumnTypes::register('text', ['class' => TestCodeItem::class]));
        $this->assertFalse(CustomColumnTypes::register('Bad-Key', ['class' => TestCodeItem::class]));
        $this->assertFalse(CustomColumnTypes::register('ab', ['class' => TestCodeItem::class]));
        $this->assertFalse(CustomColumnTypes::register('not_an_item', ['class' => \stdClass::class]));
        $this->assertFalse(CustomColumnTypes::register('no_class', ['class' => 'Nothing\\Here']));
        // an icon that is not "fa-…" is dropped; a label is text
        $this->assertTrue(CustomColumnTypes::register('test_code2', ['class' => TestCodeItem::class, 'label' => '<script>alert(1)</script>', 'icon' => 'fa-x" onclick="alert(1)']));
        $this->assertNull(ColumnType::getFontAwesomeClass('test_code2'));
        $html = ColumnType::getHtml('test_code2');
        $this->assertStringNotContainsString('<script>', $html);
        // its HTML is never shown as it is
        $this->assertFalse(ColumnType::isNotEscape('test_code'));
    }

    public function testAColumnOfTheTypeIsOfferedSavedShownEscapedAndSearched(): void
    {
        CustomColumnTypes::register('test_code', ['class' => TestCodeItem::class, 'label' => 'Test code', 'icon' => 'fa-barcode']);
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();

        // the column form offers it
        $this->get(admin_urls('column', $table->table_name, 'create'))->assertOk()->assertSee('Test code');

        $column = new CustomColumn();
        $column->forceFill([
            'suuid' => short_uuid(), 'custom_table_id' => $table->id, 'column_name' => 'test_code', 'column_view_name' => 'Test code column',
            'column_type' => 'test_code', 'options' => [],
        ])->save();
        System::clearCache();
        $column = CustomColumn::getEloquent($column->id);
        $this->assertInstanceOf(TestCodeItem::class, $column->column_item);

        // a record with a value of it: saved, shown escaped, found
        $value = $table->getValueModel();
        $value->setValue('text', 'kept text');
        $value->setValue('test_code', '<script>alert(1)</script>ABC-123');
        $value->save();
        $item = $column->column_item->setCustomValue($value);
        $html = strval($item->html());
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('ABC-123', $html);
        $found = $table->getValueModel()->query()->where($column->getQueryKey(), '<script>alert(1)</script>ABC-123')->pluck('id')->all();
        $this->assertContains($value->id, $found);

        // the list of the columns shows its label
        $this->get(admin_urls('column', $table->table_name))->assertOk()->assertSee('Test code');

        // no longer registered (the plugin removed): the data stays
        CustomColumnTypes::reset();
        \Exceedone\Exment\ColumnItems\CustomItem::$availableFields = array_diff_key(\Exceedone\Exment\ColumnItems\CustomItem::$availableFields, ['test_code' => true]);
        $this->assertFalse(CustomColumnTypes::has('test_code'));
        // the value is in the record as it was (read from the stored JSON: the column has no item now)
        $row = $table->getValueModel()->query()->where('id', $value->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('<script>alert(1)</script>ABC-123', array_get((array)$row->value, 'test_code'));
    }
}

/**
 * The type of the test: a text, upper-cased when shown (an item of a plugin would be like this).
 */
class TestCodeItem extends Text
{
    /**
     * @param mixed $v
     * @return string|null
     */
    protected function _text($v)
    {
        return is_null($v) ? null : strtoupper(strval($v));
    }
}
