<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;

/**
 * A read-only calc column of a form whose formula reads a column the form does not send, on tables
 * that keep the JSON copy (PHYSICAL_READ) and that keep the values in typed columns only (CLEANED):
 * the value of the record is read the same way, for the record of the form and for the parent a row
 * of a child table reads.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageReadOnlyCalcFormTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!StorageDefaults::driverSupported()) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column']);
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function column(string $table_name, string $name, string $type, array $options = []): void
    {
        CustomColumn::create([
            'custom_table_id' => $this->fresh($table_name)->id, 'column_name' => $name, 'column_view_name' => $name,
            'column_type' => $type, 'options' => $options,
        ]);
    }

    /**
     * A table with "price" (not in the form), "qty" and the read-only "amount" (price * qty), and its
     * child with "qty" and the read-only "amount" (the price of the parent * qty).
     *
     * @return array{0: CustomTable, 1: CustomTable, 2: CustomRelation}
     */
    private function tables(string $state): array
    {
        config(['exment.storage_physical_only' => $state === StorageState::CLEANED]);
        $name = 'hyb_calc_' . substr(md5(uniqid('', true)), 0, 6);
        // the relation before a record is read: the class of the records of a table is made once, with its relations
        foreach ([$name, $name . '_c'] as $table_name) {
            CustomTable::create(['table_name' => $table_name, 'table_view_name' => $table_name, 'options' => ['search_enabled' => 1]]);
            $table = $this->fresh($table_name);
            /** @var class-string<\Illuminate\Database\Eloquent\Model> $modelClass */
            $modelClass = ltrim(strval(getModelName($table, true)), '\\');
            \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$table_name => $modelClass]);
            $table->createTable();
        }
        $relation = CustomRelation::create([
            'parent_custom_table_id' => $this->fresh($name)->id,
            'child_custom_table_id' => $this->fresh($name . '_c')->id,
            'relation_type' => RelationType::ONE_TO_MANY,
        ]);
        foreach ([$name, $name . '_c'] as $table_name) {
            $this->assertNull(NewTableStorage::apply($this->fresh($table_name), StorageMode::PHYSICAL, 1));
        }
        $this->column($name, 'title', ColumnType::TEXT);
        $this->column($name, 'price', ColumnType::INTEGER);
        $this->column($name, 'qty', ColumnType::INTEGER);
        $this->column($name, 'amount', ColumnType::INTEGER, ['calc_formula' => '${value:price} * ${value:qty}']);
        $this->column($name . '_c', 'title', ColumnType::TEXT);
        $this->column($name . '_c', 'qty', ColumnType::INTEGER);
        $this->column($name . '_c', 'amount', ColumnType::INTEGER, ['calc_formula' => '${parent:price} * ${value:qty}']);
        $parent = $this->fresh($name);
        $child = $this->fresh($name . '_c');
        foreach ([$parent, $child] as $table) {
            $this->assertSame($state, TableStorage::fresh($table)->state(), $table->table_name);
        }

        $form = CustomForm::getDefault($parent);
        CustomFormColumn::whereIn('custom_form_block_id', CustomFormBlock::where('custom_form_id', $form->id)->pluck('id'))->delete();
        foreach ([[$parent, FormBlockType::DEFAULT], [$child, FormBlockType::ONE_TO_MANY]] as [$table, $type]) {
            $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', $type)->where('form_block_target_table_id', $table->id)->first()
                ?? CustomFormBlock::create(['custom_form_id' => $form->id, 'form_block_type' => $type, 'form_block_target_table_id' => $table->id, 'available' => 1]);
            \DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
            foreach (['title', 'qty', 'amount'] as $order => $column_name) {
                $shown = CustomColumn::getEloquent($column_name, $table);
                $this->assertInstanceOf(CustomColumn::class, $shown);
                $readOnly = $column_name === 'amount';
                CustomFormColumn::create([
                    'custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN, 'form_column_target_id' => $shown->id,
                    'row_no' => 1, 'column_no' => 1, 'width' => 4, 'order' => $order + 1,
                    'options' => ['field_showing_type' => $readOnly ? 'read_only' : 'default', 'read_only' => $readOnly ? '1' : '0'],
                ]);
            }
        }
        return [$this->fresh($name), $this->fresh($name . '_c'), $relation];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function row(CustomTable $table, array $values, ?CustomValue $parent = null): CustomValue
    {
        $row = $table->getValueModel();
        if (isset($parent)) {
            $row->setAttribute('parent_id', $parent->id);
            $row->setAttribute('parent_type', $parent->custom_table->table_name);
        }
        $row->setValue($values)->save();
        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function saved(CustomTable $table, int $id): array
    {
        System::clearRequestSession();
        $row = $table->getValueModel()->query()->find($id);
        $this->assertInstanceOf(CustomValue::class, $row);
        return (array)$row->value;
    }

    /**
     * The storage of the tables, and what the page sends for the result: the one it worked out, or
     * nothing (it has no input of the price to read).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function cases(): array
    {
        return [
            'with the copy, a result sent' => [StorageState::PHYSICAL_READ, '20'],
            'with the copy, nothing sent' => [StorageState::PHYSICAL_READ, ''],
            'columns only, a result sent' => [StorageState::CLEANED, '20'],
            'columns only, nothing sent' => [StorageState::CLEANED, ''],
        ];
    }

    /**
     * @dataProvider cases
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testTheFormulaReadsAColumnTheFormDoesNotSend(string $state, string $sent): void
    {
        [$parent, $child, $relation] = $this->tables($state);
        $record = $this->row($parent, ['title' => 'before', 'price' => 4, 'qty' => 3, 'amount' => 12]);
        $line = $this->row($child, ['title' => 'line', 'qty' => 2, 'amount' => 8], $record);

        System::clearRequestSession();
        $this->put(admin_url('data/' . $parent->table_name . '/' . $record->id), [
            'value' => ['title' => 'after', 'qty' => '5', 'amount' => $sent],
            $relation->getRelationName() => [
                $line->id => ['id' => $line->id, '_remove_' => 0, 'value' => ['title' => 'line after', 'qty' => '6', 'amount' => $sent]],
            ],
        ])->assertStatus(302);

        $value = $this->saved($parent, intval($record->id));
        $row = $this->saved($child, intval($line->id));
        $this->assertSame(['after', 'line after'], [$value['title'] ?? null, $row['title'] ?? null], 'saved');
        $this->assertEquals(
            ['price' => 4, 'qty' => 5, 'amount' => 20, 'qty of the row' => 6, 'amount of the row' => 24],
            ['price' => $value['price'] ?? null, 'qty' => $value['qty'] ?? null, 'amount' => $value['amount'] ?? null, 'qty of the row' => $row['qty'] ?? null, 'amount of the row' => $row['amount'] ?? null]
        );
    }

    /**
     * The total of the rows (sum, count) from the values of the rows as the table keeps them: the page
     * sends the old total and changes one row of two.
     *
     * @dataProvider totalStates
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('totalStates')]
    public function testTheTotalOfTheRows(string $state): void
    {
        [$parent, $child, $relation] = $this->tables($state);
        $title = CustomColumn::getEloquent('qty', $parent);
        $amount = CustomColumn::getEloquent('amount', $parent);
        $this->assertInstanceOf(CustomColumn::class, $title);
        $this->assertInstanceOf(CustomColumn::class, $amount);
        $title->setOption('calc_formula', '${count:' . $child->table_name . '}');
        $title->save();
        $amount->setOption('calc_formula', '${sum:' . $child->table_name . '.amount}');
        $amount->save();
        CustomFormColumn::where('form_column_target_id', $title->id)->update(['options' => json_encode(['field_showing_type' => 'read_only', 'read_only' => '1'])]);
        $parent = $this->fresh($parent->table_name);
        $record = $this->row($parent, ['title' => 'before', 'price' => 4, 'qty' => 2, 'amount' => 20]);
        $lines = [];
        foreach ([[2, 8], [3, 12]] as [$qty, $result]) {
            $lines[] = $this->row($child, ['title' => 'line', 'qty' => $qty, 'amount' => $result], $record);
        }
        $save = function (string $qty, string $sent) use ($parent, $record, $relation, $lines): array {
            System::clearRequestSession();
            $this->put(admin_url('data/' . $parent->table_name . '/' . $record->id), [
                'value' => ['title' => 'after', 'qty' => '2', 'amount' => $sent],
                $relation->getRelationName() => [$lines[0]->id => ['id' => $lines[0]->id, '_remove_' => 0, 'value' => ['title' => 'line', 'qty' => $qty, 'amount' => '8']]],
            ])->assertStatus(302);
            $value = $this->saved($parent, intval($record->id));
            return [$value['amount'] ?? null, $value['qty'] ?? null];
        };

        $this->assertEquals([20, 2], $save('2', '20'), 'only the title');
        $this->assertEquals([36, 2], $save('6', '20'), 'a row changed, and one the page does not send');
        // a stored total that is not the sum stays while the rows stay
        $record = $this->fresh($parent->table_name)->getValueModel()->query()->find($record->id);
        $this->assertInstanceOf(CustomValue::class, $record);
        $record->setValue('amount', 99)->save();
        $this->assertEquals([99, 2], $save('6', '99'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function totalStates(): array
    {
        return ['with the copy' => [StorageState::PHYSICAL_READ], 'columns only' => [StorageState::CLEANED]];
    }
}
