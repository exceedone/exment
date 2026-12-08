<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\RecordTemplates;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The record templates (RecordTemplates): the rows of the view a table names are listed on the
 * page to make a row, each opening "copy and create"; the other rows are not; the view is chosen
 * in the options of the table; nothing while the feature is off.
 */
class RecordTemplatesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected CustomTable $table;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->turn(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertInstanceOf(CustomTable::class, $table);
        $this->table = $table;
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([RecordTemplates::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /** A view of the rows whose text is RT-TEMPLATE, named by the table. */
    protected function templateView(): CustomView
    {
        $column = CustomColumn::getEloquent('text', $this->table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $view = new CustomView();
        $view->custom_table_id = $this->table->id;
        $view->view_view_name = 'record templates';
        $view->view_type = ViewType::SYSTEM;
        $view->view_kind_type = ViewKindType::DEFAULT;
        $view->save();
        CustomViewFilter::create([
            'custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $this->table->id,
            'view_column_target_id' => $column->id, 'view_filter_condition' => FilterOption::EQ, 'view_filter_condition_value_text' => 'RT-TEMPLATE',
        ]);
        $this->table->setOption(RecordTemplates::OPTION, $view->id);
        $this->table->save();
        System::clearCache();
        System::clearRequestSession();
        return $view;
    }

    protected function row(string $text): int
    {
        $value = $this->table->getValueModel();
        $value->setValue(['text' => $text]);
        $value->save();
        return intval($value->id);
    }

    public function testTheTemplatesAreListedOnThePageToMakeARow(): void
    {
        $this->templateView();
        $template = $this->row('RT-TEMPLATE');
        $other = $this->row('RT-OTHER');

        $templates = RecordTemplates::templates(CustomTable::getEloquent($this->table->id));
        $this->assertContains($template, array_column($templates, 'id'));
        $this->assertNotContains($other, array_column($templates, 'id'), 'only the rows of the view');
        $mine = array_values(array_filter($templates, fn ($t) => $t['id'] === $template))[0];
        $this->assertStringEndsWith('/create?copy_id=' . $template, $mine['url']);

        $this->get(admin_urls('data', $this->table->table_name, 'create'))->assertOk()
            ->assertSee('id="record-templates"', false)
            ->assertSee('data-record-template="' . $template . '"', false)
            ->assertDontSee('data-record-template="' . $other . '"', false);
        // the page of a row being edited has none
        $this->get(admin_urls('data', $this->table->table_name, $template, 'edit'))->assertOk()->assertDontSee('id="record-templates"', false);
        // the template opens "copy and create"
        $this->get($mine['url'])->assertOk()->assertSee('RT-TEMPLATE');
    }

    public function testTheViewIsChosenInTheOptionsOfTheTable(): void
    {
        $this->get(admin_urls('table', $this->table->id, 'edit'))->assertOk()->assertSee('options[' . RecordTemplates::OPTION . ']', false);
        $this->assertSame([], RecordTemplates::templates($this->table), 'no view named: no template');
    }

    public function testNothingWhileTheFeatureIsOff(): void
    {
        $this->templateView();
        $this->row('RT-TEMPLATE');
        $this->turn(false);
        $this->assertSame([], RecordTemplates::templates(CustomTable::getEloquent($this->table->id)));
        $this->get(admin_urls('data', $this->table->table_name, 'create'))->assertOk()->assertDontSee('id="record-templates"', false);
    }
}
