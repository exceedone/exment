<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Plugin\PluginColumnTypes;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The column types of the plugins (ISS02874): the test plugin TestPluginColumn (a color) is
 * registered; the column page offers it and makes a column of it only while the feature is on;
 * the form takes its rules and the list shows its html.
 */
class PluginColumnTypesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const TYPE = 'plugin_test_plugin_column';

    /** @var mixed the features of the site before the test */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->features = System::features();
        $this->turn(false);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        System::features($this->features);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([PluginColumnTypes::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /** @return array<string, mixed> */
    protected function column(string $name): array
    {
        return ['column_name' => $name, 'column_view_name' => 'Color', 'column_type' => static::TYPE, 'options' => ['index_enabled' => '0'], 'add_custom_form_flg' => '1', 'add_custom_view_flg' => '1'];
    }

    public function testThePluginIsRegistered(): void
    {
        $this->get(admin_url('column/' . TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL . '/create'))->assertOk();
        $this->assertTrue(PluginColumnTypes::exists(static::TYPE));
        $this->assertSame('Color (test)', PluginColumnTypes::label(static::TYPE));
        $this->assertSame('fa-paint-brush', PluginColumnTypes::icon(static::TYPE));
        $this->assertStringContainsString('Color (test)', \Exceedone\Exment\Enums\ColumnType::getHtml(static::TYPE));
    }

    public function testOnlyWhileTheFeatureIsOn(): void
    {
        $table = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;
        // off: not offered, and not made when sent
        $this->get(admin_url("column/$table/create"))->assertOk()->assertDontSee('Color (test)');
        $this->post(admin_url("column/$table"), $this->column('color_off'));
        System::clearCache();
        $this->assertNull(CustomColumn::getEloquent('color_off', CustomTable::getEloquent($table)));
        // a type no one registered: not made either
        $this->turn(true);
        $this->post(admin_url("column/$table"), ['column_type' => 'plugin_nobody'] + $this->column('color_nobody'));
        System::clearCache();
        $this->assertNull(CustomColumn::getEloquent('color_nobody', CustomTable::getEloquent($table)));

        // on: offered and made
        $this->get(admin_url("column/$table/create"))->assertOk()->assertSee('Color (test)');
        $this->post(admin_url("column/$table"), $this->column('color'));
        System::clearCache();
        $column = CustomColumn::getEloquent('color', CustomTable::getEloquent($table));
        $this->assertInstanceOf(CustomColumn::class, $column);
        $this->assertSame(static::TYPE, $column->column_type);

        // the form takes the rules of the plugin, the list shows its html
        $this->get(admin_url("data/$table/create"))->assertOk()->assertSee('value[color]', false);
        $row = CustomTable::getEloquent($table)->getValueModel();
        $row->setValue(['text' => 'plugin color', 'color' => '#12ab34']);
        $row->save();
        $item = $column->column_item->setCustomValue($row);
        $this->assertStringContainsString('background:#12ab34', $item->html());
        $rules = [];
        $setValidates = new \ReflectionMethod($item, 'setValidates');
        $setValidates->setAccessible(true);
        $setValidates->invokeArgs($item, [&$rules]);
        $this->assertTrue(\Validator::make(['color' => 'red'], ['color' => $rules])->fails(), 'not a color');
        $this->assertFalse(\Validator::make(['color' => '#12ab34'], ['color' => $rules])->fails());
        $this->get(admin_url("data/$table"))->assertOk()->assertSee('test-plugin-color', false);

        // off again: the column made still works
        $this->turn(false);
        $this->get(admin_url("data/$table/" . $row->id))->assertOk()->assertSee('background:#12ab34', false);
    }
}
