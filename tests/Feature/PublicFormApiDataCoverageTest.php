<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * publicformapi/{form_key}/data/{tableKey}/... (PublicFormApiDataController), called as a guest
 * the way ApiAuthTest::testPublicFormApiAuthTrue does: the request runs as the public form's
 * proxy user. The API only serves the tables the form uses (its select_table targets and
 * parents), never the form's own table - so the calls read custom_value_edit through the
 * public form of all_columns_table_fortest. Every action delegates to ApiDataTrait and answers
 * json, never an export/download handler.
 */
class PublicFormApiDataCoverageTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    /**
     * @return array{0: string, 1: string} [form_key, tableKey]
     */
    protected function publicFormAndTable(): array
    {
        $custom_table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $custom_form = CustomForm::getDefault($custom_table);
        $public_form = PublicForm::where('custom_form_id', $custom_form->id)->first();
        $this->assertNotNull($public_form, 'seed data must have a public form for ' . TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);

        return [$public_form->uuid, TestDefine::TESTDATA_TABLE_NAME_EDIT];
    }

    public function testDataFind(): void
    {
        [$formKey, $tableKey] = $this->publicFormAndTable();

        $this->get("publicformapi/{$formKey}/data/{$tableKey}/5")
            ->assertStatus(200)
            ->assertJsonFragment(['id' => 5]);
    }

    public function testDataSelect(): void
    {
        [$formKey, $tableKey] = $this->publicFormAndTable();

        $this->get("publicformapi/{$formKey}/data/{$tableKey}/select?q=index_001_002")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function testDataSelectWithoutQIsAValidationError(): void
    {
        [$formKey, $tableKey] = $this->publicFormAndTable();

        $this->get("publicformapi/{$formKey}/data/{$tableKey}/select")
            ->assertStatus(400);
    }

    public function testColumnDataIsOnlyForColumnsOnTheForm(): void
    {
        [$formKey, $tableKey] = $this->publicFormAndTable();

        // index_text of custom_value_edit is not on the form; its values are not for a visitor
        $this->get("publicformapi/{$formKey}/data/{$tableKey}/column/index_text?query=index_001_002")
            ->assertStatus(403);
    }

    public function testRelatedLinkageWithoutRequiredParamsReturnsEmptyArray(): void
    {
        [$formKey, $tableKey] = $this->publicFormAndTable();

        // No parent/child select-table params at all: _relatedLinkage() checks isset() before
        // anything else and answers [], it does not 400.
        $this->get("publicformapi/{$formKey}/data/{$tableKey}/relatedLinkage")
            ->assertStatus(200)
            ->assertExactJson([]);
    }

    /**
     * Give the form's select column for custom_value_edit (select_table_2) a view that
     * lists only the record $in_id (and not the next one).
     */
    protected function narrowTheFormColumnToOneRecord(int $in_id): void
    {
        $form_table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $target_table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $select_column = CustomColumn::getEloquent('select_table_2', $form_table);
        $this->assertNotNull($select_column);
        $this->assertEquals($target_table->id, $select_column->getOption('select_target_table'));

        $view = new CustomView();
        $view->custom_table_id = $target_table->id;
        $view->view_view_name = 'offered by the public form';
        $view->view_type = ViewType::SYSTEM;
        $view->view_kind_type = ViewKindType::DEFAULT;
        $view->save();
        // the view lists the rows whose index_text is that of $in_id
        $index_column = CustomColumn::getEloquent('index_text', $target_table);
        $value = $target_table->getValueModel($in_id)->getValue('index_text');
        $this->assertNotEmpty($value);
        $this->assertNotEquals($value, $target_table->getValueModel($in_id + 1)->getValue('index_text'));
        CustomViewFilter::create([
            'custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $target_table->id,
            'view_column_target_id' => $index_column->id, 'view_filter_condition' => FilterOption::EQ, 'view_filter_condition_value_text' => $value,
        ]);

        $select_column->setOption('select_target_view', $view->id);
        $select_column->save();
        System::clearCache();
        System::clearRequestSession();
    }

    public function testDataFindAnswersForARecordInTheViewOfTheFormColumn(): void
    {
        [$formKey, $tableKey] = $this->publicFormAndTable();
        $this->narrowTheFormColumnToOneRecord(5);

        $this->get("publicformapi/{$formKey}/data/{$tableKey}/5")
            ->assertStatus(200)
            ->assertJsonFragment(['id' => 5]);
    }

    public function testDataFindAnswersOnlyForRecordsTheFormOffers(): void
    {
        [$formKey, $tableKey] = $this->publicFormAndTable();
        $this->narrowTheFormColumnToOneRecord(5);

        $this->get("publicformapi/{$formKey}/data/{$tableKey}/6")
            ->assertStatus(403);
    }

    public function testDataSelectListsOnlyRecordsTheFormOffers(): void
    {
        [$formKey, $tableKey] = $this->publicFormAndTable();
        $this->narrowTheFormColumnToOneRecord(5);

        $response = $this->get("publicformapi/{$formKey}/data/{$tableKey}/select?q=index")
            ->assertStatus(200);
        $data = $response->json('data');
        $ids = array_column(is_array($data) ? $data : [], 'id');
        $this->assertEquals([5], array_values(array_unique($ids)));
    }

    public function testRelatedLinkageListsOnlyForAColumnOfTheForm(): void
    {
        [$formKey, $tableKey] = $this->publicFormAndTable();
        $target_table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        // index_text of custom_value_edit is not a select column of the form
        $column = CustomColumn::getEloquent('index_text', $target_table);
        $this->assertNotNull($column);

        $this->get("publicformapi/{$formKey}/data/{$tableKey}/relatedLinkage?" . http_build_query([
            'parent_select_table_id' => $target_table->id,
            'child_select_table_id' => $target_table->id,
            'child_column_id' => $column->id,
            'search_type' => 'select_table',
            'q' => 5,
        ]))->assertStatus(403);
    }
}
