<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormColumn;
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

    protected function formula(string $name, string $formula, bool $emptyAsZero = false): void
    {
        $column = CustomColumn::getEloquent($name, $this->table());
        $this->assertInstanceOf(CustomColumn::class, $column);
        $column->setOption('calc_formula', $formula);
        $column->setOption('force_caculate', $emptyAsZero ? '1' : '0');
        $column->save();
        System::clearCache();
    }

    protected function showAs(string $name, string $type): void
    {
        $form = CustomForm::getDefault($this->table());
        $column = CustomColumn::getEloquent($name, $this->table());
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
        $this->assertNotNull($record);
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
        $this->assertNotNull($made, 'the record was made');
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
}
