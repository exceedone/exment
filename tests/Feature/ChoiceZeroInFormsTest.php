<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A choice column with the choice "0" in the forms: a record without a value has nothing chosen, so that a save without
 * any change does not store "0". The edit page (the window of the board shows the same page), the page of a new record
 * and the rows of a child table.
 */
class ChoiceZeroInFormsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    /** @param array<string, mixed> $options */
    private function choices(string $table, string $column, string $items, array $options = []): CustomTable
    {
        $custom_column = CustomColumn::getEloquent($column, $table);
        $this->assertInstanceOf(CustomColumn::class, $custom_column);
        // past the model: a change of the type is for a test only
        DB::table('custom_columns')->where('id', $custom_column->id)->update([
            'column_type' => ColumnType::SELECT,
            'options' => json_encode(array_merge($custom_column->options, ['select_item' => $items, 'freeword_search' => '0'], $options)),
        ]);
        System::clearCache();
        System::clearRequestSession();
        $custom_table = CustomTable::getEloquent($table);
        $this->assertInstanceOf(CustomTable::class, $custom_table);

        return $custom_table;
    }

    /**
     * The values chosen for a column on a page, one entry for every field of that column (a row of a child table each).
     *
     * @return array<int, array<int, string>>
     */
    private function chosen(string $address, string $column): array
    {
        $response = $this->get(admin_url($address));
        $response->assertStatus(200);
        $page = new \DOMDocument();
        $this->assertTrue(@$page->loadHTML('<?xml encoding="UTF-8"?>' . $response->getContent()));
        $chosen = [];
        foreach ($page->getElementsByTagName('select') as $select) {
            if (preg_match('/\[' . preg_quote($column, '/') . '\](\[\])?$/', $select->getAttribute('name')) !== 1) {
                continue;
            }
            $values = [];
            $empty = 0;
            foreach ($select->getElementsByTagName('option') as $option) {
                if ($option->getAttribute('value') === '') {
                    $empty++;
                }
                if ($option->hasAttribute('selected')) {
                    $values[] = $option->getAttribute('value');
                }
            }
            if (!str_ends_with($select->getAttribute('name'), '[]')) {
                // without it a browser sends the first choice when none is chosen
                $this->assertSame(1, $empty, 'one empty option');
            }
            $chosen[] = $values;
        }

        return $chosen;
    }

    private function store(CustomTable $table, CustomValue $record, string $column, mixed $value): void
    {
        $record->setValue($column, $value)->save();
        System::clearRequestSession();
        $this->assertEquals($value, $table->getValueModel($record->id)->value[$column] ?? null);
    }

    public function testTheEditPageAndTheNewPage(): void
    {
        $name = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;
        $this->choices($name, 'select', "0\r\n1\r\n01");
        $table = $this->choices($name, 'select_multiple', "0\r\n1\r\n01");
        $record = $table->getValueModel()->newQuery()->firstOrFail();

        $this->assertSame([[]], $this->chosen("data/{$name}/create", 'select'), 'a new record');
        foreach ([[null, []], ['0', ['0']], ['1', ['1']], ['01', ['01']]] as [$value, $expected]) {
            $this->store($table, $record, 'select', $value);
            $this->assertSame([$expected], $this->chosen("data/{$name}/{$record->id}/edit", 'select'), var_export($value, true));
        }
        foreach ([[null, []], [['0'], ['0']], [['0', '01'], ['0', '01']], [['1'], ['1']]] as [$value, $expected]) {
            $this->store($table, $record, 'select_multiple', $value);
            $this->assertSame([$expected], $this->chosen("data/{$name}/{$record->id}/edit", 'select_multiple'), var_export($value, true));
        }
    }

    public function testTheDefaultZeroIsChosenForANewRecord(): void
    {
        $name = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;
        $this->choices($name, 'select', "0\r\n1", ['default' => '0']);

        $this->assertSame([['0']], $this->chosen("data/{$name}/create", 'select'));
    }

    /**
     * A column that takes a text of its own too: a value that is the same number as a choice, but another text, is one of
     * the options and chosen, and a save without any change keeps it.
     */
    public function testAFreeTextStaysWhatItIs(): void
    {
        $name = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;
        $table = $this->choices($name, 'select', "0\r\n01\r\n1000", ['free_input' => '1']);
        $record = $table->getValueModel()->newQuery()->firstOrFail();

        foreach (['1', '00', '1e3', '0', '01', '1000', 'text'] as $value) {
            $this->store($table, $record, 'select', $value);
            $chosen = $this->chosen("data/{$name}/{$record->id}/edit", 'select');
            $this->assertSame([[$value]], $chosen, $value);

            $this->put(admin_url("data/{$name}/{$record->id}"), ['formid' => $table->getPriorityForm()->suuid, 'value' => ['select' => $chosen[0][0]]])->assertSessionHasNoErrors();
            System::clearRequestSession();
            $this->assertSame($value, strval($table->getValueModel($record->id)->value['select']), "$value after a save");
        }
        $this->store($table, $record, 'select', null);
        $this->assertSame([[]], $this->chosen("data/{$name}/{$record->id}/edit", 'select'), 'no value');
    }

    public function testTheRowsOfAChildTable(): void
    {
        $child = $this->choices(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE, 'odd_even', "0\r\n1");
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $this->assertInstanceOf(CustomTable::class, $parent);
        $form = $parent->getPriorityForm();
        $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', FormBlockType::ONE_TO_MANY)->where('form_block_target_table_id', $child->id)->first()
            ?? CustomFormBlock::create(['custom_form_id' => $form->id, 'form_block_view_name' => 'rows', 'form_block_type' => FormBlockType::ONE_TO_MANY, 'form_block_target_table_id' => $child->id, 'available' => 1]);
        DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        $column = CustomColumn::getEloquent('odd_even', $child);
        CustomFormColumn::where('custom_form_block_id', $block->id)->where('form_column_target_id', $column->id)->first()
            ?? (new CustomFormColumn())->forceFill(['custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN, 'form_column_target_id' => $column->id, 'row_no' => 1, 'column_no' => 1, 'order' => 1])->save();
        System::clearCache();
        System::clearRequestSession();

        $record = $parent->getValueModel();
        $record->setValue(['text' => 'parent'])->save();
        foreach ([null, '0', '1'] as $value) {
            $line = $child->getValueModel();
            $line->setValue(['text' => 'row', 'odd_even' => $value]);
            $line->parent_id = $record->id;
            $line->parent_type = $parent->table_name;
            $line->save();
        }
        System::clearRequestSession();

        // the three rows, and the empty one that is kept for a new line
        $chosen = $this->chosen("data/{$parent->table_name}/{$record->id}/edit", 'odd_even');
        sort($chosen);
        $this->assertCount(4, $chosen);
        $this->assertSame([[], [], ['0'], ['1']], $chosen);
    }

    public function testTheTypeOfANewWorkflowIsCommon(): void
    {
        $response = $this->get(admin_url('workflow/create'));
        $response->assertStatus(200);
        $this->assertMatchesRegularExpression('/<select[^>]*name="workflow_type"[^>]*>(?:(?!<\/select>).)*<option value="0" selected/s', strval($response->getContent()));
    }
}
