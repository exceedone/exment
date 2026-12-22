<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Calc\CalcService;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The rows of a child table (1:n) in a form keep the values of the columns the block shows as
 * read-only, as the parent does: the row's value, the default in a new row (also on a new
 * record and on a public form), a calc column worked out from the row, and a file column as the
 * row has it. A row sent with an id that is not of a row of the record is saved as a new row.
 * Everything a test writes is rolled back.
 */
class FormReadOnlyChildRowsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected CustomTable $parent;
    protected CustomTable $child;
    protected CustomRelation $relation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $this->child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $relation = CustomRelation::getRelationByParentChild($this->parent, $this->child, RelationType::ONE_TO_MANY, true);
        $this->assertNotNull($relation, 'the test data has the 1:n relation parent_table -> child_table');
        $this->relation = $relation;
        // the form of the data page is chosen for the user (getPriorityForm)
        $this->login();
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    protected function login(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    /** The 1:n block of a form of the parent, available. */
    protected function childBlock(CustomForm $form): CustomFormBlock
    {
        $block = CustomFormBlock::where('custom_form_id', $form->id)
            ->where('form_block_type', FormBlockType::ONE_TO_MANY)
            ->where('form_block_target_table_id', $this->child->id)
            ->first();
        if (!isset($block)) {
            $block = CustomFormBlock::create([
                'custom_form_id' => $form->id,
                'form_block_view_name' => 'child-rows-block',
                'form_block_type' => FormBlockType::ONE_TO_MANY,
                'form_block_target_table_id' => $this->child->id,
                'available' => 1,
            ]);
        }
        \DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        return $block;
    }

    /**
     * Show the columns of the child in the block of the form: those of $readOnly read-only, the
     * others as inputs.
     *
     * @param array<int, string> $readOnly
     */
    protected function showChildColumns(CustomForm $form, array $readOnly): void
    {
        $block = $this->childBlock($form);
        foreach (['text', 'index_text', 'integer', 'decimal', 'currency', 'file'] as $name) {
            $column = CustomColumn::getEloquent($name, $this->child);
            $formColumn = CustomFormColumn::where('custom_form_block_id', $block->id)
                ->where('form_column_type', FormColumnType::COLUMN)
                ->where('form_column_target_id', $column->id)
                ->first();
            if (!isset($formColumn)) {
                $formColumn = new CustomFormColumn();
                $formColumn->custom_form_block_id = $block->id;
                $formColumn->form_column_type = FormColumnType::COLUMN;
                $formColumn->form_column_target_id = $column->id;
                $formColumn->row_no = 1;
                $formColumn->column_no = 1;
                $formColumn->order = 100 + intval($column->id);
            }
            $isReadOnly = in_array($name, $readOnly, true);
            $options = is_array($formColumn->options) ? $formColumn->options : [];
            $options['field_showing_type'] = $isReadOnly ? 'read_only' : 'default';
            $options['read_only'] = $isReadOnly ? '1' : '0';
            $options['view_only'] = '0';
            $formColumn->options = $options;
            $formColumn->save();
        }
        System::clearRequestSession();
        System::clearCache();
    }

    protected function adminForm(): CustomForm
    {
        return $this->parent->getPriorityForm();
    }

    protected function currencyIsIntegerTimesDecimal(): void
    {
        $column = CustomColumn::getEloquent('currency', $this->child);
        $column->setOption('calc_formula', '${value:integer} * ${value:decimal}');
        $column->setOption('force_caculate', '0');
        $column->save();
        System::clearRequestSession();
        System::clearCache();
    }

    protected function newParent(string $text = 'parent'): CustomValue
    {
        $parent = $this->parent->getValueModel();
        $parent->setValue(['text' => $text]);
        $parent->saveOrFail();
        return $parent;
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function newChild(CustomValue $parent, array $values = []): CustomValue
    {
        $child = $this->child->getValueModel();
        $child->parent_id = $parent->id;
        $child->parent_type = $this->parent->table_name;
        $child->setValue(array_merge(['text' => 'child', 'index_text' => 'before'], $values));
        $child->saveOrFail();
        return $child;
    }

    protected function reload(CustomTable $table, int $id): ?CustomValue
    {
        System::clearRequestSession();
        /** @var CustomValue|null $value */
        $value = $table->getValueModel()->query()->withoutGlobalScopes()->find($id);
        return $value;
    }

    /**
     * The rows of the child of a parent, oldest first.
     *
     * @return array<int, CustomValue>
     */
    protected function rowsOf(int $parent_id): array
    {
        System::clearRequestSession();
        return $this->child->getValueModel()->query()->withoutGlobalScopes()
            ->where('parent_id', $parent_id)->where('parent_type', $this->parent->table_name)
            ->orderBy('id')->get()->all();
    }

    protected function maxId(CustomTable $table): int
    {
        return intval($table->getValueModel()->query()->withoutGlobalScopes()->max('id'));
    }

    /**
     * @param array<int|string, array<string, mixed>> $rows
     */
    protected function editParent(CustomValue $parent, array $rows): void
    {
        $this->login();
        $this->put(admin_url('data/' . $this->parent->table_name . '/' . $parent->id), [
            'value' => ['text' => 'parent edited'],
            $this->relation->getRelationName() => $rows,
        ]);
    }

    /**
     * @param array<int|string, array<string, mixed>> $rows
     */
    protected function createParent(array $rows): ?CustomValue
    {
        $this->login();
        $max = $this->maxId($this->parent);
        $this->post(admin_url('data/' . $this->parent->table_name), [
            'value' => ['text' => 'parent created'],
            $this->relation->getRelationName() => $rows,
        ]);
        System::clearRequestSession();
        /** @var CustomValue|null $made */
        $made = $this->parent->getValueModel()->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
        return $made;
    }

    public function testANewRowOfANewRecordHasTheDefaultOfAReadOnlyColumn(): void
    {
        $this->showChildColumns($this->adminForm(), ['index_text']);

        $made = $this->createParent([
            'new_1' => ['value' => ['text' => 'row', 'index_text' => 'sent'], '_remove_' => 0],
        ]);

        $this->assertNotNull($made, 'the record was saved');
        $rows = $this->rowsOf($made->id);
        $this->assertCount(1, $rows);
        $this->assertSame('row', $rows[0]->getValue('text'), 'the row was saved');
        $this->assertNotSame('sent', $rows[0]->getValue('index_text'));
    }

    public function testANewRowOfANewRecordSavesAColumnNotReadOnlyAsSent(): void
    {
        $this->showChildColumns($this->adminForm(), []);

        $made = $this->createParent([
            'new_1' => ['value' => ['text' => 'row', 'index_text' => 'sent'], '_remove_' => 0],
        ]);

        $this->assertNotNull($made);
        $rows = $this->rowsOf($made->id);
        $this->assertCount(1, $rows);
        $this->assertSame('sent', $rows[0]->getValue('index_text'));
    }

    public function testARowAddedToARecordHasTheDefaultOfAReadOnlyColumn(): void
    {
        $this->showChildColumns($this->adminForm(), ['index_text']);
        $parent = $this->newParent();
        $child = $this->newChild($parent);

        $this->editParent($parent, [
            $child->id => ['id' => $child->id, 'value' => ['text' => 'child', 'index_text' => 'after'], '_remove_' => 0],
            'new_1' => ['value' => ['text' => 'added', 'index_text' => 'sent'], '_remove_' => 0],
        ]);

        $rows = $this->rowsOf($parent->id);
        $this->assertCount(2, $rows);
        $this->assertSame('before', $rows[0]->getValue('index_text'), 'the row the record had keeps its value');
        $this->assertSame('added', $rows[1]->getValue('text'), 'the row added was saved');
        $this->assertNotSame('sent', $rows[1]->getValue('index_text'));
    }

    public function testARowSentWithTheIdOfARowOfAnotherRecordIsSavedAsANewRow(): void
    {
        $this->showChildColumns($this->adminForm(), ['index_text']);
        $parent = $this->newParent();
        $other = $this->newParent('other');
        $others_row = $this->newChild($other, ['text' => 'other row', 'index_text' => 'other']);

        $this->editParent($parent, [
            $others_row->id => ['id' => $others_row->id, 'value' => ['text' => 'sent text', 'index_text' => 'sent'], '_remove_' => 0],
        ]);

        $kept = $this->reload($this->child, $others_row->id);
        $this->assertNotNull($kept);
        $this->assertSame('other row', $kept->getValue('text'));
        $this->assertSame('other', $kept->getValue('index_text'));
        $this->assertEquals($other->id, $kept->parent_id);

        $rows = $this->rowsOf($parent->id);
        $this->assertCount(1, $rows, 'saved as a row of the record');
        $this->assertSame('sent text', $rows[0]->getValue('text'));
        $this->assertNotSame('sent', $rows[0]->getValue('index_text'));
    }

    public function testARowToRemoveWithTheIdOfARowOfAnotherRecordRemovesNothing(): void
    {
        $this->showChildColumns($this->adminForm(), []);
        $parent = $this->newParent();
        $other = $this->newParent('other');
        $others_row = $this->newChild($other, ['text' => 'other row']);

        $this->editParent($parent, [
            $others_row->id => ['id' => $others_row->id, 'value' => ['text' => 'other row'], '_remove_' => 1],
        ]);

        $this->assertNotNull($this->reload($this->child, $others_row->id));
        $this->assertCount(0, $this->rowsOf($parent->id));
    }

    public function testAReadOnlyCalcColumnOfARowIsWorkedOutFromTheRow(): void
    {
        $this->currencyIsIntegerTimesDecimal();
        $this->showChildColumns($this->adminForm(), ['currency']);
        $parent = $this->newParent();
        $child = $this->newChild($parent, ['integer' => 1, 'decimal' => 1, 'currency' => 1]);

        $this->editParent($parent, [
            $child->id => ['id' => $child->id, 'value' => ['text' => 'child', 'integer' => '2', 'decimal' => '3', 'currency' => '999'], '_remove_' => 0],
            'new_1' => ['value' => ['text' => 'added', 'integer' => '4', 'decimal' => '5', 'currency' => '999'], '_remove_' => 0],
        ]);

        $rows = $this->rowsOf($parent->id);
        $this->assertCount(2, $rows);
        $this->assertEquals(2, $rows[0]->getValue('integer'), 'the row was saved');
        $this->assertEquals(6, floatval($rows[0]->getValue('currency')));
        $this->assertEquals(20, floatval($rows[1]->getValue('currency')));
    }

    public function testAReadOnlyFileColumnOfARowKeepsTheFileTheRowHas(): void
    {
        $this->showChildColumns($this->adminForm(), ['file']);
        $parent = $this->newParent();
        $child = $this->newChild($parent, ['file' => 'child_table/kept.txt']);
        $before = array_get($this->reload($this->child, $child->id)->value, 'file');

        $this->editParent($parent, [
            $child->id => ['id' => $child->id, 'value' => ['text' => 'child', 'index_text' => 'after', 'file' => 'child_table/sent.txt'], '_remove_' => 0],
            'new_1' => ['value' => ['text' => 'added', 'file' => 'child_table/sent.txt'], '_remove_' => 0],
        ]);

        $rows = $this->rowsOf($parent->id);
        $this->assertCount(2, $rows);
        $this->assertSame('after', $rows[0]->getValue('index_text'), 'the row was saved');
        $this->assertSame($before, array_get($rows[0]->value, 'file'));
        $this->assertNotSame('child_table/sent.txt', array_get($rows[1]->value, 'file'));
    }

    public function testAPublicFormKeepsTheDefaultOfAReadOnlyColumnInARow(): void
    {
        $form = CustomForm::getDefault($this->parent);
        $public = PublicForm::query()->where('custom_form_id', $form->id)->where('active_flg', 1)->orderBy('id')->first();
        if (!isset($public)) {
            $this->markTestSkipped('no public form of ' . $this->parent->table_name . ' in the test data');
        }
        $this->showChildColumns($form, ['index_text']);

        \Auth::guard('admin')->logout();
        System::clearRequestSession();
        $page = strval($this->get($public->getUrl())->getContent());
        $data = [];
        preg_match_all('/<input[^>]*type="hidden"[^>]*>/', $page, $inputs);
        foreach ($inputs[0] as $input) {
            if (preg_match('/name="([^"]+)"/', $input, $name) && !str_starts_with($name[1], 'value[') && !str_contains($name[1], '[')) {
                preg_match('/value="([^"]*)"/', $input, $value);
                $data[html_entity_decode($name[1])] = html_entity_decode($value[1] ?? '');
            }
        }
        $data['value'] = ['text' => 'public parent'];
        $data[$this->relation->getRelationName()] = [
            'new_1' => ['value' => ['text' => 'public row', 'index_text' => 'sent'], '_remove_' => 0],
        ];

        $max = $this->maxId($this->parent);
        $this->post($public->getUrl('create'), $data);

        System::clearRequestSession();
        $made = $this->parent->getValueModel()->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
        $this->assertNotNull($made, 'the public form saved a record');
        $rows = $this->rowsOf($made->id);
        $this->assertCount(1, $rows, 'the public form saved the row');
        $this->assertSame('public row', $rows[0]->getValue('text'));
        $this->assertNotSame('sent', $rows[0]->getValue('index_text'));
    }

    /**
     * A row with "a number of the parent * its own number": saved with 10 * 2 = 20, and the
     * parent has 15 since then.
     *
     * @return array{0: CustomValue, 1: CustomValue} the parent, the row
     */
    protected function rowWithANumberOfTheParent(): array
    {
        $column = CustomColumn::getEloquent('currency', $this->child);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $column->setOption('calc_formula', '${parent:integer} * ${value:decimal}');
        $column->setOption('force_caculate', '0');
        $column->save();
        $this->showChildColumns($this->adminForm(), ['currency']);
        $parent = $this->newParent();
        $parent->setValue('integer', 15)->save();
        $row = $this->newChild($parent, ['decimal' => 2, 'currency' => 20]);
        System::clearRequestSession();
        return [$parent, $row];
    }

    /**
     * @param array<string, mixed> $parentValues
     * @param array<string, mixed> $rowValues
     */
    protected function rowResultAfter(CustomValue $parent, CustomValue $row, array $parentValues, array $rowValues): float
    {
        $this->login();
        $this->put(admin_url('data/' . $this->parent->table_name . '/' . $parent->id), [
            'value' => array_merge(['text' => 'parent edited', 'integer' => '15'], $parentValues),
            $this->relation->getRelationName() => [
                $row->id => ['id' => $row->id, 'value' => array_merge(['text' => 'child', 'index_text' => 'after', 'decimal' => '2', 'currency' => '20'], $rowValues), '_remove_' => 0],
            ],
        ])->assertStatus(302);
        $rows = $this->rowsOf($parent->id);
        $this->assertCount(1, $rows);
        $this->assertSame('after', $rows[0]->value['index_text'], 'the row was saved');
        return floatval($rows[0]->value['currency']);
    }

    public function testTheResultOfARowStaysWhenNothingItReadsIsChanged(): void
    {
        [$parent, $row] = $this->rowWithANumberOfTheParent();
        $this->assertEquals(20, $this->rowResultAfter($parent, $row, [], []));
        $this->assertEquals(20, $this->rowResultAfter($parent, $row, ['integer' => '15.0'], ['decimal' => '2.00']));
    }

    public function testTheResultOfARowIsWorkedOutWhenItsNumberIsChanged(): void
    {
        [$parent, $row] = $this->rowWithANumberOfTheParent();
        $this->assertEquals(45, $this->rowResultAfter($parent, $row, [], ['decimal' => '3', 'currency' => '999']));
    }

    public function testTheResultOfARowIsWorkedOutWhenTheNumberOfTheParentIsChanged(): void
    {
        [$parent, $row] = $this->rowWithANumberOfTheParent();
        $this->assertEquals(24, $this->rowResultAfter($parent, $row, ['integer' => '12'], []));
    }

    /**
     * A record with the total of its rows (sum), and one row "the price of the record chosen *
     * its number": saved with 100 * 2 = 200, and the price is 150 since then.
     *
     * @return array{0: CustomValue, 1: CustomValue, 2: int, 3: int} the parent, the row, the price it chose, another price (30)
     */
    protected function rowWithAPrice(): array
    {
        $prices = CustomTable::getEloquent('parent_table_select');
        $this->assertInstanceOf(CustomTable::class, $prices);
        // the child table of the test data chooses no record: its column index_text does here
        $chosen = CustomColumn::getEloquent('index_text', $this->child);
        $this->assertInstanceOf(CustomColumn::class, $chosen);
        \DB::table('custom_columns')->where('id', $chosen->id)->update(['column_type' => 'select_table', 'options' => json_encode(['select_target_table' => strval($prices->id)])]);
        System::clearCache();
        foreach ([[$this->child, '${select_table:index_text.integer} * ${value:decimal}'], [$this->parent, '${sum:child_table.currency}']] as [$table, $formula]) {
            $column = CustomColumn::getEloquent('currency', $table);
            $this->assertInstanceOf(CustomColumn::class, $column);
            $column->setOption('calc_formula', $formula);
            $column->setOption('force_caculate', '0');
            $column->save();
        }
        $form = $this->adminForm();
        $this->showChildColumns($form, ['currency']);
        $total = CustomColumn::getEloquent('currency', $this->parent);
        foreach (CustomFormColumn::where('form_column_type', FormColumnType::COLUMN)->where('form_column_target_id', $total->id ?? 0)->get() as $formColumn) {
            $formColumn->options = array_merge(is_array($formColumn->options) ? $formColumn->options : [], ['field_showing_type' => 'read_only', 'read_only' => '1']);
            $formColumn->save();
        }
        System::clearCache();

        $ids = [];
        foreach ([100, 30] as $price) {
            $record = $prices->getValueModel();
            $record->setValue(['text' => 'price', 'integer' => $price])->save();
            $ids[] = intval($record->id);
        }
        $parent = $this->newParent();
        $parent->setValue('currency', 200)->save();
        $row = $this->newChild($parent, ['index_text' => $ids[0], 'decimal' => 2, 'currency' => 200]);
        $record = $prices->getValueModel()->query()->find($ids[0]);
        $this->assertInstanceOf(CustomValue::class, $record);
        $record->setValue('integer', 150)->save();
        System::clearRequestSession();
        return [$parent, $row, $ids[0], $ids[1]];
    }

    /**
     * Save the page of the parent: the rows, and the total it shows.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @return array{0: float, 1: array<int, float>} the total and the results of the rows, as saved
     */
    protected function savePrices(CustomValue $parent, string $total, array $rows): array
    {
        $this->login();
        $this->put(admin_url('data/' . $this->parent->table_name . '/' . $parent->id), [
            'value' => ['text' => 'memo', 'currency' => $total],
            $this->relation->getRelationName() => $rows,
        ])->assertStatus(302);
        $saved = $this->reload($this->parent, $parent->id);
        $this->assertNotNull($saved);
        $this->assertSame('memo', $saved->value['text'], 'the record was saved');
        $results = [];
        foreach ($this->rowsOf($parent->id) as $row) {
            // not a row removed (in the trash)
            if (is_null($row->getAttribute('deleted_at'))) {
                $results[] = floatval($row->value['currency']);
            }
        }
        return [floatval($saved->value['currency']), $results];
    }

    /**
     * @param array<string, mixed> $values the values changed on the page
     * @return array<string, mixed>
     */
    protected function sentPriceRow(CustomValue $row, int $price_id, array $values = [], int $remove = 0): array
    {
        return ['id' => $row->id, 'value' => array_merge(['text' => 'child', 'index_text' => strval($price_id), 'decimal' => '2', 'currency' => '200'], $values), '_remove_' => $remove];
    }

    public function testAPriceChangedLaterDoesNotChangeARowSavedBefore(): void
    {
        [$parent, $row, $price] = $this->rowWithAPrice();

        // only the memo of the record, then only the memo of the row
        $this->assertEquals([200, [200]], $this->savePrices($parent, '200', [$row->id => $this->sentPriceRow($row, $price)]));
        $this->assertEquals([200, [200]], $this->savePrices($parent, '200', [$row->id => $this->sentPriceRow($row, $price, ['text' => 'row memo'])]));
        $this->assertSame('row memo', $this->rowsOf($parent->id)[0]->value['text']);
    }

    public function testARowWithAnotherNumberOrAnotherChoiceIsWorkedOut(): void
    {
        [$parent, $row, $price, $other] = $this->rowWithAPrice();

        $this->assertEquals([450, [450]], $this->savePrices($parent, '450', [$row->id => $this->sentPriceRow($row, $price, ['decimal' => '3', 'currency' => '450'])]));
        $this->assertEquals([90, [90]], $this->savePrices($parent, '90', [$row->id => $this->sentPriceRow($row, $other, ['decimal' => '3', 'currency' => '90'])]));
    }

    public function testAnEmptyResultOfARowIsWorkedOut(): void
    {
        [$parent, $row, $price] = $this->rowWithAPrice();
        $row->setValue('currency', null)->save();

        $this->assertEquals([300, [300]], $this->savePrices($parent, '300', [$row->id => $this->sentPriceRow($row, $price, ['currency' => ''])]));
    }

    public function testARowAddedOrRemovedDoesNotChangeTheOthers(): void
    {
        [$parent, $row, $price, $other] = $this->rowWithAPrice();

        // the row added has the price of now, the one saved before keeps its result
        $this->assertEquals([500, [200, 300]], $this->savePrices($parent, '500', [
            $row->id => $this->sentPriceRow($row, $price),
            'new_1' => ['value' => ['text' => 'added', 'index_text' => strval($price), 'decimal' => '2', 'currency' => '300'], '_remove_' => 0],
        ]));
        $added = $this->rowsOf($parent->id)[1];
        $this->assertEquals([200, [200]], $this->savePrices($parent, '200', [
            $row->id => $this->sentPriceRow($row, $price),
            $added->id => $this->sentPriceRow($added, $price, ['currency' => '300'], 1),
        ]));
    }

    /**
     * Save the page of a copy (create?copy_id=).
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @param array<string, mixed> $values
     * @return array{0: float, 1: array<int, float>} the total and the results of the rows, as saved
     */
    protected function saveCopy(CustomValue $source, string $total, array $rows, array $values = []): array
    {
        $this->login();
        System::clearRequestSession();
        $max = $this->maxId($this->parent);
        // the form first: a request that starts with "value" is read as a has-one relation
        $this->post(admin_url('data/' . $this->parent->table_name), [
            'formid' => $this->adminForm()->suuid,
            'readonly_copy_id' => strval($source->id),
            'value' => array_merge(['text' => 'copy', 'currency' => $total], $values),
            $this->relation->getRelationName() => $rows,
        ])->assertStatus(302);
        System::clearRequestSession();
        $made = $this->parent->getValueModel()->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
        $this->assertInstanceOf(CustomValue::class, $made, 'the copy was saved');
        $this->assertSame('copy', $made->value['text']);
        return [floatval($made->value['currency'] ?? 0), array_map(function ($row) {
            return floatval($row->value['currency'] ?? 0);
        }, $this->rowsOf(intval($made->id)))];
    }

    /**
     * @return array<string, mixed>
     */
    protected function copiedPriceRow(?CustomValue $from, int $price_id, string $decimal, string $result): array
    {
        return ['id' => isset($from) ? strval($from->id) : '', 'value' => ['text' => 'row', 'index_text' => strval($price_id), 'decimal' => $decimal, 'currency' => $result], '_remove_' => 0];
    }

    public function testACopyKeepsTheResultsOfItsRows(): void
    {
        [$source, $row, $price] = $this->rowWithAPrice();

        // the page of the copy shows the row and the total of the record copied
        $page = strval($this->get(admin_url('data/' . $this->parent->table_name . '/create?copy_id=' . $source->id))->assertOk()->getContent());
        $name = preg_quote($this->relation->getRelationName() . '[' . $row->id . ']', '/');
        $this->assertMatchesRegularExpression('/name="' . $name . '\[value\]\[currency\]" value="200"/', $page);
        $this->assertMatchesRegularExpression('/name="' . $name . '\[id\]" value="' . $row->id . '"/', $page);

        $this->assertEquals([200, [200]], $this->saveCopy($source, '200', [$row->id => $this->copiedPriceRow($row, $price, '2', '200')]));
        $this->assertEquals([200, [200]], $this->saveCopy($source, '200.00', [$row->id => $this->copiedPriceRow($row, $price, '2.00', '200.00')]));
    }

    public function testARowOfACopyChangedOrAddedIsWorkedOut(): void
    {
        [$source, $row, $price, $other] = $this->rowWithAPrice();

        // another number, another choice, and a row added with the numbers of the first one (the price of now)
        $this->assertEquals([450, [450]], $this->saveCopy($source, '450', [$row->id => $this->copiedPriceRow($row, $price, '3', '450')]));
        $this->assertEquals([60, [60]], $this->saveCopy($source, '60', [$row->id => $this->copiedPriceRow($row, $other, '2', '60')]));
        $this->assertEquals([500, [200, 300]], $this->saveCopy($source, '500', [
            $row->id => $this->copiedPriceRow($row, $price, '2', '200'),
            'new_1' => $this->copiedPriceRow(null, $price, '2', '300'),
        ]));
    }

    public function testAResultSentForARowOfACopyIsNotUsed(): void
    {
        [$source, $row, $price] = $this->rowWithAPrice();

        // not the result of the row copied, the result with another number, and the result without a record copied
        $this->assertEquals([300], $this->saveCopy($source, '1', [$row->id => $this->copiedPriceRow($row, $price, '2', '1')])[1]);
        $this->assertEquals([450], $this->saveCopy($source, '200', [$row->id => $this->copiedPriceRow($row, $price, '3', '200')])[1]);
        $this->assertEquals([300], $this->saveCopy($this->newParent('without rows'), '200', [$row->id => $this->copiedPriceRow($row, $price, '2', '200')])[1]);
    }

    public function testARowOfACopyReadsTheParent(): void
    {
        [$source, $line] = $this->rowWithANumberOfTheParent();
        $row = ['id' => strval($line->id), 'value' => ['text' => 'row', 'decimal' => '2', 'currency' => '20'], '_remove_' => 0];

        $this->assertEquals([20], $this->saveCopy($source, '', [$line->id => $row], ['integer' => '15'])[1]);
        $this->assertEquals([24], $this->saveCopy($source, '', [$line->id => $row], ['integer' => '12'])[1]);
    }

    /**
     * A column of the parent with a formula, shown read-only or not.
     */
    protected function parentFormula(string $name, string $formula, bool $readOnly = true): void
    {
        $column = CustomColumn::getEloquent($name, $this->parent);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $column->setOption('calc_formula', $formula);
        $column->setOption('force_caculate', '0');
        $column->save();
        foreach (CustomFormColumn::where('form_column_type', FormColumnType::COLUMN)->where('form_column_target_id', $column->id)->get() as $formColumn) {
            $formColumn->options = array_merge(is_array($formColumn->options) ? $formColumn->options : [], ['field_showing_type' => $readOnly ? 'read_only' : 'default', 'read_only' => $readOnly ? '1' : '0']);
            $formColumn->save();
        }
        System::clearCache();
        System::clearRequestSession();
    }

    /**
     * @return array<string, mixed>
     */
    protected function parentValues(int $id): array
    {
        $saved = $this->reload($this->parent, $id);
        $this->assertNotNull($saved);
        return is_array($saved->value) ? $saved->value : [];
    }

    public function testTheTotalIsWorkedOutFromTheRowsWhenThePageSentTheOldOne(): void
    {
        [$parent, $row, $price, $other] = $this->rowWithAPrice();

        // the page was sent before it worked the total out (200): a number, a choice, a row added, a row removed
        $this->assertEquals([450, [450]], $this->savePrices($parent, '200', [$row->id => $this->sentPriceRow($row, $price, ['decimal' => '3'])]));
        $this->assertEquals([90, [90]], $this->savePrices($parent, '450', [$row->id => $this->sentPriceRow($row, $other, ['decimal' => '3', 'currency' => '450'])]));
        $this->assertEquals([150, [90, 60]], $this->savePrices($parent, '90', [
            $row->id => $this->sentPriceRow($row, $other, ['decimal' => '3', 'currency' => '90']),
            'new_1' => ['value' => ['text' => 'added', 'index_text' => strval($other), 'decimal' => '2', 'currency' => ''], '_remove_' => 0],
        ]));
        $added = $this->rowsOf($parent->id)[1];
        $this->assertEquals([90, [90]], $this->savePrices($parent, '150', [
            $row->id => $this->sentPriceRow($row, $other, ['decimal' => '3', 'currency' => '90']),
            $added->id => $this->sentPriceRow($added, $other, ['currency' => '60'], 1),
        ]));
    }

    public function testATotalSavedBeforeStaysWhileTheRowsStay(): void
    {
        [$parent, $row, $price] = $this->rowWithAPrice();
        // a total that is not the one of the rows (saved long ago)
        $parent = $this->reload($this->parent, $parent->id);
        $this->assertNotNull($parent);
        $parent->setValue('currency', 777)->save();

        // only a memo; the same numbers written another way; and a page that sends no rows
        $this->assertEquals([777, [200]], $this->savePrices($parent, '777', [$row->id => $this->sentPriceRow($row, $price, ['text' => 'row memo'])]));
        $this->assertEquals([777, [200]], $this->savePrices($parent, '777.00', [$row->id => $this->sentPriceRow($row, $price, ['decimal' => '2.00', 'currency' => '200.0'])]));
        $this->login();
        $this->put(admin_url('data/' . $this->parent->table_name . '/' . $parent->id), ['value' => ['text' => 'memo', 'currency' => '777']])->assertStatus(302);
        $this->assertEquals(777, $this->parentValues($parent->id)['currency']);
        // a total sent that is not the one of the rows is not used
        $this->assertEquals([200, [200]], $this->savePrices($parent, '1', [$row->id => $this->sentPriceRow($row, $price)]));
    }

    public function testTheTotalCountsARowThePageDoesNotSend(): void
    {
        [$parent, $row, $price] = $this->rowWithAPrice();
        // a row the page does not show (another user may not see it)
        $this->newChild($parent, ['decimal' => 1, 'currency' => 1000]);

        $this->assertEquals([1450, [450, 1000]], $this->savePrices($parent, '450', [$row->id => $this->sentPriceRow($row, $price, ['decimal' => '3', 'currency' => '450'])]));
    }

    /**
     * A user who may not see every row changes one: the total is the one of all the rows; a memo
     * leaves it. A copy the user makes has the rows they see, and their total.
     */
    public function testTheTotalWithRowsTheUserMayNotSee(): void
    {
        [$parent, $row, $price] = $this->rowWithAPrice();
        $hidden = $this->newChild($parent, ['decimal' => 1, 'currency' => 50]);
        $parent = $this->reload($this->parent, $parent->id);
        $this->assertNotNull($parent);
        $parent->setValue('currency', 250)->save();
        $model = ltrim(strval(getModelName($this->child)), '\\');
        $scopes = $model::getAllGlobalScopes();
        try {
            $model::addGlobalScope('rows of others', function ($query) use ($hidden) {
                $query->where($query->getModel()->getTable() . '.id', '<>', $hidden->id);
            });
            $this->assertEquals([250, [200, 50]], $this->savePrices($parent, '250', [$row->id => $this->sentPriceRow($row, $price)]));
            // the page sums the rows it has
            $this->assertEquals([500, [450, 50]], $this->savePrices($parent, '450', [$row->id => $this->sentPriceRow($row, $price, ['decimal' => '3', 'currency' => '450'])]));
            // the page of a copy shows the total of the record copied
            $this->assertEquals([450, [450]], $this->saveCopy($parent, '500', [$row->id => $this->copiedPriceRow($row, $price, '3', '450')]));
        } finally {
            $model::setAllGlobalScopes($scopes);
        }
    }

    /**
     * A tax only the page works out (round()) is calculated from the total: both are saved as the page
     * has them, so they fit together; the server's total would count the row the user does not see.
     */
    public function testATotalThatThePageCalculatesWithStaysThePagesOne(): void
    {
        [$parent, $row, $price] = $this->rowWithAPrice();
        $this->newChild($parent, ['decimal' => 1, 'currency' => 50]);
        $save = function (array $values) use ($parent, $row, $price): array {
            $this->login();
            $this->put(admin_url('data/' . $this->parent->table_name . '/' . $parent->id), [
                'value' => array_merge(['text' => 'memo'], $values),
                $this->relation->getRelationName() => [$row->id => $this->sentPriceRow($row, $price, ['decimal' => '3', 'currency' => '450'])],
            ])->assertStatus(302);
            $value = $this->parentValues($parent->id);
            return [floatval($value['currency'] ?? 0), floatval($value['decimal'] ?? 0)];
        };

        // the row as it was
        $before = function () use ($row): void {
            $stored = $this->reload($this->child, $row->id);
            $this->assertNotNull($stored);
            $stored->setValue(['decimal' => 2, 'currency' => 200])->save();
        };
        $this->parentFormula('decimal', 'round(${value:currency} / 10)');
        $this->assertEquals([450, 45], $save(['currency' => '450', 'decimal' => '45']));
        // a tax that is not read-only
        $before();
        $this->parentFormula('decimal', '${value:currency} / 10', false);
        $this->assertEquals([450, 45], $save(['currency' => '450', 'decimal' => '45']));
        // through another column: total, subtotal (the server), tax (the page)
        $this->parentFormula('integer', '${value:currency} * 1');
        $this->parentFormula('decimal', 'round(${value:integer} / 10)');
        $before();
        $this->assertEquals([450, 45], $save(['currency' => '450', 'integer' => '450', 'decimal' => '45']));
        $this->assertEquals(450, $this->parentValues($parent->id)['integer']);
        // a tax that sums the rows itself, not the column of the total
        $this->parentFormula('integer', '${count:child_table}');
        $this->parentFormula('decimal', 'round(${sum:child_table.currency} / 10)');
        $before();
        $this->assertEquals([450, 45], $save(['currency' => '450', 'integer' => '1', 'decimal' => '45']));
        $this->assertEquals(1, $this->parentValues($parent->id)['integer']);
        // the server works out both
        $this->parentFormula('integer', '${value:currency} * 1');
        $this->parentFormula('decimal', '${value:currency} / 10');
        $before();
        $this->assertEquals([500, 50], $save(['currency' => '450', 'decimal' => '45']));

        // a copy as it is: the numbers of the page
        $this->parentFormula('decimal', 'round(${value:currency} / 10)');
        $source = $this->reload($this->parent, $parent->id);
        $this->assertNotNull($source);
        $source->setValue(['currency' => 80, 'decimal' => 8])->save();
        $this->assertEquals([80, [450]], $this->saveCopy($source, '80', [$row->id => $this->copiedPriceRow($row, $price, '3', '450')], ['decimal' => '8']));
    }

    /**
     * Another child table (1:n) of the parent.
     */
    protected function secondChildTable(): CustomTable
    {
        $table = CustomTable::getEloquent('child_table_select');
        $this->assertInstanceOf(CustomTable::class, $table);
        CustomRelation::create(['parent_custom_table_id' => $this->parent->id, 'child_custom_table_id' => $table->id, 'relation_type' => RelationType::ONE_TO_MANY]);
        System::clearCache();
        System::clearRequestSession();
        return $table;
    }

    /**
     * The tax only the page works out reads the rows of one child table: its total is the page's one,
     * the total of the other child table is still the server's.
     */
    public function testTheTotalOfAnotherChildTableIsWorkedOut(): void
    {
        [$parent, $row, $price] = $this->rowWithAPrice();
        $this->newChild($parent, ['decimal' => 1, 'currency' => 50]);
        $second = $this->secondChildTable();
        $this->parentFormula('integer', '${sum:child_table_select.integer}');
        $this->parentFormula('decimal', 'round(${sum:child_table.currency} / 10)');
        foreach ([3, 4] as $number) {
            $line = $second->getValueModel();
            $line->parent_id = $parent->id;
            $line->parent_type = $this->parent->table_name;
            $line->setValue(['text' => 'second', 'integer' => $number])->save();
        }

        $this->login();
        $this->put(admin_url('data/' . $this->parent->table_name . '/' . $parent->id), [
            'value' => ['text' => 'memo', 'currency' => '450', 'decimal' => '45', 'integer' => '1'],
            $this->relation->getRelationName() => [$row->id => $this->sentPriceRow($row, $price, ['decimal' => '3', 'currency' => '450'])],
        ])->assertStatus(302);
        $value = $this->parentValues($parent->id);
        $this->assertEquals([450, 45, 7], [$value['currency'], $value['decimal'], $value['integer']]);
    }

    public function testTheTotalOfACopyIsTheOneOfItsRows(): void
    {
        [$source, $row, $price, $other] = $this->rowWithAPrice();
        $source = $this->reload($this->parent, $source->id);
        $this->assertNotNull($source);
        // the total of the record copied is not the one of its rows
        $source->setValue('currency', 80)->save();
        $this->assertEquals([200, [200]], $this->saveCopy($source, '80', [$row->id => $this->copiedPriceRow($row, $price, '2', '200')]));

        // rows without a result are worked out
        $empty = $this->newChild($source, ['index_text' => $other, 'decimal' => 1, 'currency' => null]);
        $this->assertEquals([230, [200, 30]], $this->saveCopy($source, '80', [
            $row->id => $this->copiedPriceRow($row, $price, '2', '200'),
            $empty->id => $this->copiedPriceRow($empty, $other, '1', ''),
        ]));
    }

    public function testTheNumberOfRowsAndAColumnThatReadsTheTotal(): void
    {
        [$parent, $row, $price] = $this->rowWithAPrice();
        $this->parentFormula('integer', '${count:child_table}');
        $this->parentFormula('decimal', '${value:currency} / 10');
        $this->login();
        $this->put(admin_url('data/' . $this->parent->table_name . '/' . $parent->id), [
            'value' => ['text' => 'memo', 'currency' => '200', 'integer' => '1', 'decimal' => '20'],
            $this->relation->getRelationName() => [
                $row->id => $this->sentPriceRow($row, $price),
                'new_1' => ['value' => ['text' => 'added', 'index_text' => strval($price), 'decimal' => '1', 'currency' => ''], '_remove_' => 0],
            ],
        ])->assertStatus(302);

        $value = $this->parentValues($parent->id);
        $this->assertEquals([350, 2, 35], [$value['currency'], $value['integer'], $value['decimal']]);
    }

    public function testTheTotalOfANewRecord(): void
    {
        [, , $price] = $this->rowWithAPrice();
        $create = function (array $rows, string $total): array {
            $this->login();
            System::clearRequestSession();
            $max = $this->maxId($this->parent);
            $this->post(admin_url('data/' . $this->parent->table_name), [
                'formid' => $this->adminForm()->suuid,
                'value' => ['text' => 'new', 'currency' => $total],
                $this->relation->getRelationName() => $rows,
            ])->assertStatus(302);
            $id = $this->maxId($this->parent);
            $this->assertGreaterThan($max, $id);
            return $this->parentValues($id);
        };

        $this->assertEquals(450, $create(['new_1' => $this->copiedPriceRow(null, $price, '3', '')], '')['currency']);
        // no row: empty as on the page, not 0
        $this->assertNull($create([], '')['currency'] ?? null);
    }

    public function testTheTotalOfACopyChangedOnThePage(): void
    {
        [$source, $row, $price] = $this->rowWithAPrice();

        // the old total sent: a row changed, a row added, no row left
        $this->assertEquals([450, [450]], $this->saveCopy($source, '200', [$row->id => $this->copiedPriceRow($row, $price, '3', '')]));
        $this->assertEquals([350, [200, 150]], $this->saveCopy($source, '200', [
            $row->id => $this->copiedPriceRow($row, $price, '2', '200'),
            'new_1' => $this->copiedPriceRow(null, $price, '1', ''),
        ]));
        $this->assertEquals([0, []], $this->saveCopy($source, '200', [$row->id => array_merge($this->copiedPriceRow($row, $price, '2', '200'), ['_remove_' => 1])]));
    }

    public function testATotalTheServerDoesNotWorkOutIsSavedAsSent(): void
    {
        [$parent, $row, $price] = $this->rowWithAPrice();
        $rows = [$row->id => $this->sentPriceRow($row, $price, ['decimal' => '3', 'currency' => '450'])];

        // a function only the page reads, then a total that is not read-only
        $this->parentFormula('currency', 'round(${sum:child_table.currency})');
        $this->assertEquals([451, [450]], $this->savePrices($parent, '451', $rows));
        $this->parentFormula('currency', '${sum:child_table.currency}', false);
        $this->assertEquals([452, [450]], $this->savePrices($parent, '452', $rows));
    }

    public function testThePageKnowsWhatTheServerWorksOut(): void
    {
        $this->rowWithAPrice();
        $this->parentFormula('integer', '${count:child_table}');
        $this->parentFormula('decimal', '${value:currency} / 10');
        $flags = function (): array {
            $flags = [];
            foreach ($this->adminForm()->custom_form_blocks as $block) {
                foreach (CalcService::getCalcFormArray($this->parent, $block) as $formulas) {
                    foreach ($formulas as $formula) {
                        $flags[($block->form_block_type == FormBlockType::DEFAULT ? 'parent.' : 'row.') . $formula['target_column']] = $formula['by_server'];
                    }
                }
            }
            ksort($flags);
            return $flags;
        };

        $this->assertSame(['parent.currency' => true, 'parent.decimal' => true, 'parent.integer' => true, 'row.currency' => true], $flags());
        // a total that a column of the page is calculated from: a function, a column that is not read-only
        // (and the number of the same rows)
        $this->parentFormula('decimal', 'round(${value:currency} / 10)');
        $this->assertSame(['parent.currency' => false, 'parent.decimal' => false, 'parent.integer' => false, 'row.currency' => true], $flags());
        $this->parentFormula('decimal', '${value:currency} / 10', false);
        $this->assertSame(['parent.currency' => false, 'parent.decimal' => false, 'parent.integer' => false, 'row.currency' => true], $flags());
        // the same rows in a formula of the page, a sum or a number of rows
        $this->parentFormula('decimal', 'round(${sum:child_table.currency} / 10)');
        $this->assertSame(['parent.currency' => false, 'parent.decimal' => false, 'parent.integer' => false, 'row.currency' => true], $flags());
        $this->parentFormula('decimal', '${count:child_table} * 10', false);
        $this->assertSame(['parent.currency' => false, 'parent.decimal' => false, 'parent.integer' => false, 'row.currency' => true], $flags());
        // the total of another child table: only the one the page calculates with, unless it needs both
        $this->secondChildTable();
        $this->parentFormula('integer', '${sum:child_table_select.integer}');
        $this->parentFormula('decimal', 'round(${value:integer} / 10)');
        $this->assertSame(['parent.currency' => true, 'parent.decimal' => false, 'parent.integer' => false, 'row.currency' => true], $flags());
        $this->parentFormula('decimal', '${value:currency} + ${value:integer}');
        $this->assertSame(['parent.currency' => true, 'parent.decimal' => true, 'parent.integer' => true, 'row.currency' => true], $flags());
        $this->parentFormula('decimal', 'round(${value:currency} + ${value:integer})');
        $this->assertSame(['parent.currency' => false, 'parent.decimal' => false, 'parent.integer' => false, 'row.currency' => true], $flags());
        // through a column the server works out: what the page waits for leads to the tax
        $this->parentFormula('integer', '${value:currency} * 1');
        $this->parentFormula('decimal', 'round(${value:integer} / 10)');
        $this->assertSame(['parent.currency' => false, 'parent.decimal' => false, 'parent.integer' => true, 'row.currency' => true], $flags());
        $this->parentFormula('integer', '${count:child_table}');
        $this->parentFormula('decimal', 'round(${value:currency} / 10)');
        $this->parentFormula('currency', '${sum:child_table.currency}', false);
        $this->showChildColumns($this->adminForm(), []);
        $this->assertSame(['parent.currency' => false, 'parent.decimal' => false, 'parent.integer' => false, 'row.currency' => false], $flags());
    }

    /**
     * The rows are read once, not once per row or column; and not at all without such a column.
     */
    public function testTheRowsAreReadOnce(): void
    {
        [$parent, $row, $price] = $this->rowWithAPrice();
        for ($i = 0; $i < 20; $i++) {
            $this->newChild($parent, ['index_text' => $price, 'decimal' => 1, 'currency' => 100]);
        }
        $table = getDBTableName($this->child);
        $reads = function () use ($parent, $row, $price, $table): int {
            $count = 0;
            \DB::listen(function ($query) use (&$count, $table) {
                // every row of the parent, without the scopes of the user (readOnlyChildRows)
                $count += preg_match('/^select \* from .' . $table . '. where .deleted_at. is null and .parent_type. = \? and .parent_id. = \?/', $query->sql) ? 1 : 0;
            });
            $this->savePrices($parent, '200', [$row->id => $this->sentPriceRow($row, $price, ['decimal' => '3'])]);
            return $count;
        };

        $this->parentFormula('integer', '${count:child_table}');
        $this->assertSame(1, $reads());
        $this->parentFormula('integer', '${value:decimal}');
        $this->parentFormula('currency', '${value:decimal}');
        $this->assertSame(0, $reads());
    }
}
