<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A read-only column with a calc formula on the data form: the page works it out and shows the
 * result, and the server saves the result worked out from the values sent (not the value sent
 * for the column, and not the value the record had).
 *
 * custom_value_edit_all has the columns integer, decimal and currency; the test gives currency
 * the formula "integer * decimal" and shows it read-only. Everything is rolled back.
 */
class FormReadOnlyCalcColumnsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->formula('currency', '${value:integer} * ${value:decimal}');
        $this->showAs('currency', 'read_only');
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        return $table;
    }

    protected function formula(string $name, string $formula, bool $emptyAsZero = false, ?CustomTable $table = null): void
    {
        $column = CustomColumn::getEloquent($name, $table ?? $this->table());
        $this->assertInstanceOf(CustomColumn::class, $column);
        $column->setOption('calc_formula', $formula);
        $column->setOption('force_caculate', $emptyAsZero ? '1' : '0');
        $column->save();
        System::clearCache();
    }

    protected function showAs(string $name, string $type, ?CustomTable $table = null): void
    {
        $table = $table ?? $this->table();
        $form = CustomForm::getDefault($table);
        $column = CustomColumn::getEloquent($name, $table);
        foreach ($form->custom_form_blocks as $block) {
            foreach ($block->custom_form_columns as $formColumn) {
                /** @var CustomFormColumn $formColumn */
                if ($formColumn->form_column_target_id == $column->id && $formColumn->form_column_type == 0) {
                    $options = $formColumn->options ?? [];
                    $options['field_showing_type'] = $type;
                    $options['read_only'] = $type === 'read_only' ? '1' : '0';
                    $formColumn->options = $options;
                    $formColumn->save();
                    System::clearCache();
                    return;
                }
            }
        }
        $this->fail('the form has no column ' . $name);
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function record(array $values): CustomValue
    {
        $record = $this->table()->getValueModel();
        $record->setValue(array_merge(['text' => 'calc read-only'], $values));
        $record->save();
        return $record;
    }

    protected function currencyOf(int $id): ?float
    {
        System::clearRequestSession();
        $record = $this->table()->getValueModel()->query()->withoutGlobalScopes()->find($id);
        $this->assertInstanceOf(CustomValue::class, $record);
        $value = $record->getValue('currency');
        return is_null($value) || $value === '' ? null : floatval(str_replace(',', '', strval($value)));
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function edit(int $id, array $values): void
    {
        $this->put(admin_url('data/' . $this->table()->table_name . '/' . $id), [
            'value' => array_merge(['text' => 'calc read-only'], $values),
        ]);
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function create(array $values): int
    {
        $model = $this->table()->getValueModel();
        $max = intval($model->query()->withoutGlobalScopes()->max('id'));
        // the form first: a request that starts with "value" is read as a has-one relation and
        // saves no value (a browser sends other inputs first)
        $this->post(admin_url('data/' . $this->table()->table_name), [
            'formid' => CustomForm::getDefault($this->table())->suuid,
            'value' => array_merge(['text' => 'calc read-only'], $values),
        ]);
        System::clearRequestSession();
        $made = $model->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
        $this->assertInstanceOf(CustomValue::class, $made, 'the record was made');
        return intval($made->id);
    }

    public function testAnEditSavesTheResultOfTheValuesSent(): void
    {
        $record = $this->record(['integer' => 1, 'decimal' => 1, 'currency' => 1]);

        $this->edit($record->id, ['integer' => '100', 'decimal' => '20', 'currency' => '2000']);

        $this->assertEquals(2000, $this->currencyOf($record->id));
    }

    public function testTheValueSentForTheColumnIsNotUsed(): void
    {
        $record = $this->record(['integer' => 1, 'decimal' => 1, 'currency' => 1]);

        $this->edit($record->id, ['integer' => '5', 'decimal' => '5', 'currency' => '999999']);

        $this->assertEquals(25, $this->currencyOf($record->id));
    }

    public function testAFormulaNotWorkedOutKeepsTheValueOfTheRecord(): void
    {
        $record = $this->record(['integer' => 1, 'decimal' => 1, 'currency' => 7]);

        // a value the formula reads is empty: the page does not calculate either
        $this->edit($record->id, ['integer' => '', 'decimal' => '5', 'currency' => '999999']);

        $this->assertEquals(7, $this->currencyOf($record->id));
    }

    public function testAColumnNotReadOnlyIsSavedAsSent(): void
    {
        $this->showAs('currency', 'default');
        $record = $this->record(['integer' => 1, 'decimal' => 1, 'currency' => 1]);

        $this->edit($record->id, ['integer' => '100', 'decimal' => '20', 'currency' => '2000']);

        $this->assertEquals(2000, $this->currencyOf($record->id));
    }

    public function testAnEmptyValueCountsAsZeroWithForceCalculate(): void
    {
        $this->formula('currency', '${value:integer} + ${value:decimal}', true);
        $record = $this->record(['integer' => 1, 'decimal' => 1, 'currency' => 7]);

        $this->edit($record->id, ['integer' => '', 'decimal' => '5', 'currency' => '5']);

        $this->assertEquals(5, $this->currencyOf($record->id));
    }

    public function testANewRecordCountsAnEmptyValueAsZeroWithForceCalculate(): void
    {
        $this->formula('currency', '${value:integer} + ${value:decimal}', true);

        $id = $this->create(['integer' => '', 'decimal' => '5', 'currency' => '999']);

        $this->assertEquals(5, $this->currencyOf($id));
    }

    public function testANewRecordWithAnEmptyValueIsEmptyWithoutForceCalculate(): void
    {
        $id = $this->create(['integer' => '', 'decimal' => '5', 'currency' => '']);

        $this->assertNull($this->currencyOf($id));
    }

    public function testAnEditLeftEmptyByThePageIsEmptyWithoutForceCalculate(): void
    {
        $record = $this->record(['integer' => 1, 'decimal' => 1, 'currency' => 7]);

        // the page worked the formula out with an empty value: it shows (and sends) nothing
        $this->edit($record->id, ['integer' => '', 'decimal' => '5', 'currency' => '']);

        $this->assertNull($this->currencyOf($record->id));
    }

    public function testAPowerIsWorkedOutOnTheServer(): void
    {
        $this->formula('currency', '${value:integer} ^ 2 + ${value:decimal}');
        $record = $this->record(['integer' => 1, 'decimal' => 1, 'currency' => 1]);

        $this->edit($record->id, ['integer' => '3', 'decimal' => '1', 'currency' => '999999']);

        $this->assertEquals(10, $this->currencyOf($record->id));
    }

    public function testANewRecordWorksOutAPower(): void
    {
        $this->formula('currency', '${value:integer} ^ 2 + ${value:decimal}');

        $id = $this->create(['integer' => '3', 'decimal' => '1', 'currency' => '999999']);

        $this->assertEquals(10, $this->currencyOf($id));
    }

    public function testAFunctionTakesTheResultOfThePage(): void
    {
        // round() is read by math.js on the page, not by the server: the page's result is kept
        $this->formula('currency', 'round(${value:integer} / ${value:decimal})');
        $record = $this->record(['integer' => 1, 'decimal' => 1, 'currency' => 1]);

        $this->edit($record->id, ['integer' => '10', 'decimal' => '4', 'currency' => '3']);

        $this->assertEquals(3, $this->currencyOf($record->id));
    }

    public function testANewRecordWithAFunctionTakesTheResultOfThePage(): void
    {
        $this->formula('currency', 'round(${value:integer} / ${value:decimal})');

        $id = $this->create(['integer' => '10', 'decimal' => '4', 'currency' => '3']);

        $this->assertEquals(3, $this->currencyOf($id));
    }

    public function testAModuloTakesTheResultOfThePage(): void
    {
        $this->formula('currency', '${value:integer} % ${value:decimal}');
        $record = $this->record(['integer' => 1, 'decimal' => 1, 'currency' => 9]);

        $this->edit($record->id, ['integer' => '7', 'decimal' => '3', 'currency' => '1']);

        $this->assertEquals(1, $this->currencyOf($record->id));
    }

    public function testAFormulaTheServerDoesNotReadKeepsTheRecordForAValueNotANumber(): void
    {
        $this->formula('currency', 'round(${value:integer} / ${value:decimal})');
        $record = $this->record(['integer' => 1, 'decimal' => 1, 'currency' => 9]);

        $this->edit($record->id, ['integer' => '10', 'decimal' => '4', 'currency' => 'abc']);

        $this->assertEquals(9, $this->currencyOf($record->id));
    }

    public function testAFormulaReadsAReadOnlyColumnOfTheRecord(): void
    {
        $this->showAs('decimal', 'read_only');
        $record = $this->record(['integer' => 1, 'decimal' => 4, 'currency' => 4]);

        // the value sent for the read-only column the formula reads is not used either
        $this->edit($record->id, ['integer' => '3', 'decimal' => '1000', 'currency' => '3000']);

        $this->assertEquals(12, $this->currencyOf($record->id));
    }

    public function testAFormulaOfAFormulaIsWorkedOut(): void
    {
        $this->formula('decimal', '${value:integer} * 2');
        $this->showAs('decimal', 'read_only');
        $record = $this->record(['integer' => 1, 'decimal' => 2, 'currency' => 2]);

        $this->edit($record->id, ['integer' => '3', 'decimal' => '6', 'currency' => '18']);

        $this->assertEquals(18, $this->currencyOf($record->id));
    }

    public function testAValueSetWithoutTheFormStays(): void
    {
        // the setting is the one of a form: a value set without the form stays as it is set
        $record = $this->record(['integer' => 3, 'decimal' => 2, 'currency' => 77]);

        $this->assertEquals(77, $this->currencyOf($record->id));
    }

    /**
     * A record of the child table with "price * number", the price read from the record chosen in
     * another table: 100 * 2 = 200, and the price is 150 since then.
     *
     * @return array{0: CustomTable, 1: CustomValue, 2: CustomValue} the table, the record, another price (30)
     */
    protected function recordWithThePriceOfAnotherTable(): array
    {
        $prices = CustomTable::getEloquent('parent_table_select');
        $table = CustomTable::getEloquent('child_table_select');
        $this->assertInstanceOf(CustomTable::class, $prices);
        $this->assertInstanceOf(CustomTable::class, $table);
        $this->formula('currency', '${select_table:parent_select_table.integer} * ${value:decimal}', false, $table);
        $this->showAs('currency', 'read_only', $table);

        $price = $this->makeRecord($prices, ['text' => 'price', 'integer' => 100]);
        $other = $this->makeRecord($prices, ['text' => 'another price', 'integer' => 30]);
        $record = $this->makeRecord($table, ['text' => 'before', 'parent_select_table' => $price->id, 'decimal' => 2, 'currency' => 200]);
        $price->setValue('integer', 150);
        $price->save();
        return [$table, $record, $other];
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function makeRecord(CustomTable $table, array $values): CustomValue
    {
        $record = $table->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $record);
        $record->setValue($values);
        $record->save();
        return $record;
    }

    /**
     * @param array<string, mixed> $values the values changed on the page
     * @return array<string, mixed> the values of the record saved
     */
    protected function editPage(CustomTable $table, CustomValue $record, array $values): array
    {
        System::clearRequestSession();
        $sent = array_merge(['text' => 'before', 'parent_select_table' => strval($record->value['parent_select_table']), 'decimal' => '2', 'currency' => '200'], $values);
        $this->put(admin_url('data/' . $table->table_name . '/' . $record->id), ['value' => $sent])->assertStatus(302);
        System::clearRequestSession();
        $saved = $table->getValueModel()->query()->withoutGlobalScopes()->find($record->id);
        $this->assertInstanceOf(CustomValue::class, $saved);
        return $saved->value;
    }

    public function testTheResultStaysWhenNothingTheFormulaReadsIsChanged(): void
    {
        [$table, $record] = $this->recordWithThePriceOfAnotherTable();

        // the page does not work it out when it is opened: it shows and sends 200
        $saved = $this->editPage($table, $record, ['text' => 'after']);

        $this->assertSame('after', $saved['text']);
        $this->assertEquals(200, $saved['currency']);
    }

    public function testTheNumbersOfTheRecordInAnotherFormAreNotAChange(): void
    {
        [$table, $record] = $this->recordWithThePriceOfAnotherTable();

        $saved = $this->editPage($table, $record, ['text' => 'after', 'decimal' => '2.00', 'currency' => '200.0']);

        $this->assertEquals(200, $saved['currency']);
    }

    public function testAChangedNumberIsWorkedOutWithThePriceOfNow(): void
    {
        [$table, $record] = $this->recordWithThePriceOfAnotherTable();

        $saved = $this->editPage($table, $record, ['decimal' => '3', 'currency' => '999999']);

        $this->assertEquals(450, $saved['currency']);
    }

    public function testAnotherChoiceOfTheRecordReadIsWorkedOut(): void
    {
        [$table, $record, $other] = $this->recordWithThePriceOfAnotherTable();

        $saved = $this->editPage($table, $record, ['parent_select_table' => strval($other->id), 'currency' => '60']);

        $this->assertEquals(60, $saved['currency']);
    }

    public function testAnEmptyResultIsWorkedOut(): void
    {
        $record = $this->record(['integer' => 3, 'decimal' => 4]);
        $this->assertNull($this->currencyOf($record->id));

        $this->edit($record->id, ['text' => 'after', 'integer' => '3', 'decimal' => '4', 'currency' => '']);

        $this->assertEquals(12, $this->currencyOf($record->id));
    }

    public function testAWrongResultIsWorkedOutWhenThePageWorksItOut(): void
    {
        // the number was changed and changed back on the page: it sends the result
        $record = $this->record(['integer' => 3, 'decimal' => 4, 'currency' => 7]);

        $this->edit($record->id, ['integer' => '3', 'decimal' => '4', 'currency' => '12']);

        $this->assertEquals(12, $this->currencyOf($record->id));
    }

    public function testAValueSentWithoutAChangeIsNotUsed(): void
    {
        $record = $this->record(['integer' => 3, 'decimal' => 4, 'currency' => 12]);

        $this->edit($record->id, ['integer' => '3', 'decimal' => '4', 'currency' => '999999']);

        $this->assertEquals(12, $this->currencyOf($record->id));
    }

    public function testAFormulaOfAFormulaStaysOrIsWorkedOutWithIt(): void
    {
        $this->formula('decimal', '${value:integer} * 2');
        $this->showAs('decimal', 'read_only');
        // 50 is not 3 * 6: it stays while nothing is changed
        $record = $this->record(['integer' => 3, 'decimal' => 6, 'currency' => 50]);

        $this->edit($record->id, ['integer' => '3', 'decimal' => '6', 'currency' => '50']);
        $this->assertEquals(50, $this->currencyOf($record->id));

        // the first formula reads the number changed, the second one its result
        $this->formula('currency', '${value:decimal} + 1');
        $this->edit($record->id, ['integer' => '4', 'decimal' => '6', 'currency' => '50']);
        $this->assertEquals(9, $this->currencyOf($record->id));
    }

    public function testARowOfAChildTableIsSavedWithTheResultOfThePage(): void
    {
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $column = CustomColumn::getEloquent('currency', $child);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $column->setOption('calc_formula', '${value:integer} * ${value:decimal}');
        $column->save();
        $form = CustomForm::getDefault($parent);
        $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_target_table_id', $child->id)->first()
            ?? CustomFormBlock::create([
                'custom_form_id' => $form->id,
                'form_block_type' => FormBlockType::ONE_TO_MANY,
                'form_block_target_table_id' => $child->id,
                'available' => 1,
            ]);
        \DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        CustomFormColumn::where('custom_form_block_id', $block->id)->delete();
        foreach (['text' => 'default', 'integer' => 'default', 'decimal' => 'default', 'currency' => 'read_only'] as $name => $type) {
            CustomFormColumn::create([
                'custom_form_block_id' => $block->id,
                'form_column_type' => FormColumnType::COLUMN,
                'form_column_target_id' => CustomColumn::getEloquent($name, $child)->id,
                'row_no' => 1,
                'column_no' => 1,
                'width' => 4,
                'options' => ['field_showing_type' => $type, 'read_only' => $type === 'read_only' ? '1' : '0'],
                'order' => 1,
            ]);
        }
        System::clearCache();
        $record = $parent->getValueModel();
        $record->setValue(['text' => 'parent'])->save();
        $row = $child->getValueModel();
        $row->parent_id = $record->id;
        $row->parent_type = $parent->table_name;
        $row->setValue(['text' => 'row', 'integer' => 1, 'decimal' => 1, 'currency' => 1])->save();

        System::clearRequestSession();
        $this->put(admin_url('data/' . $parent->table_name . '/' . $record->id), [
            'value' => ['text' => 'parent after'],
            CustomRelation::getRelationNameByTables($parent, $child) => [
                $row->id => ['id' => $row->id, '_remove_' => 0, 'value' => ['text' => 'row', 'integer' => '5', 'decimal' => '4', 'currency' => '20']],
            ],
        ])->assertStatus(302);

        System::clearRequestSession();
        $saved = $child->getValueModel()->query()->withoutGlobalScopes()->find($row->id);
        $this->assertInstanceOf(CustomValue::class, $saved);
        $this->assertEquals(5, $saved->value['integer']);
        $this->assertEquals(20, $saved->value['currency']);
    }
}
