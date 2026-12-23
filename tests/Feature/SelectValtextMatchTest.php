<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\ColumnItems\CustomColumns\SelectValtext;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\CopyColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Model\CustomCopyColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Calc\CalcEvaluator;
use Exceedone\Exment\Services\DataImportExport\Providers\Export\DefaultTableProvider;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Validator\SelectValTextRule;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A choice column with values and labels ("value,label"): which choice a text stands for, when a label of one choice is
 * the value of another, or the same number. A save of a record leaves a value that is a choice as it is.
 */
class SelectValtextMatchTest extends ApiTestBase
{
    use DatabaseTransactions;

    private const TABLE = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    private function table(string $items, string $column = 'select_valtext'): CustomTable
    {
        $custom_column = CustomColumn::getEloquent($column, self::TABLE);
        $this->assertInstanceOf(CustomColumn::class, $custom_column);
        // from the database: the object in the cache has the choices of the test before, which were taken back
        CustomColumn::query()->where('id', $custom_column->id)->firstOrFail()->setOption('select_item_valtext', $items)->save();
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent(self::TABLE);
        $this->assertInstanceOf(CustomTable::class, $table);

        return $table;
    }

    private function record(CustomTable $table): CustomValue
    {
        return $table->getValueModel()->newQuery()->firstOrFail();
    }

    private function stored(CustomTable $table, CustomValue $record, string $column = 'select_valtext'): mixed
    {
        System::clearRequestSession();

        return $table->getValueModel($record->id)->value[$column] ?? null;
    }

    private function item(CustomTable $table): SelectValtext
    {
        $item = CustomColumn::getEloquent('select_valtext', $table)->column_item;
        $this->assertInstanceOf(SelectValtext::class, $item);

        return $item;
    }

    /** @return array<string, array{0: mixed, 1: array<int|string, string>, 2: string|null, 3: string|null}> the text, the choices, the choice, the choice in a search */
    public static function textsAndChoices(): array
    {
        $shifted = ['1' => '2', '2' => '3', '3' => '4'];
        $same01 = ['01' => '01', '02' => '02'];
        $same1 = ['1' => '1', '2' => '2'];
        return [
            'a value' => ['a', ['a' => 'A', 'b' => 'B'], 'a', null],
            'a label' => ['B', ['a' => 'A', 'b' => 'B'], 'b', 'b'],
            'neither' => ['c', ['a' => 'A', 'b' => 'B'], null, null],
            'nothing' => [null, ['0' => 'none', 'x' => ''], null, null],
            'an empty text' => ['', ['0' => 'none', 'x' => ''], null, null],
            'a value that is the label of another' => ['2', $shifted, '2', '1'],
            'only a label' => ['4', $shifted, '3', '3'],
            'an int' => [2, $shifted, '2', '1'],
            'zero' => ['0', ['0' => 'none', '1' => 'one'], '0', null],
            'the label zero' => ['0', ['n' => '0', 'y' => '1'], 'n', 'n'],
            'the same number as one label' => ['1', ['a' => '01', 'b' => '02'], 'a', 'a'],
            'the same number as the label and the value of one choice, 01' => ['1', $same01, '01', '01'],
            'the same, an int' => [1, $same01, '01', '01'],
            'the same number as the label and the value of one choice, 1' => ['01', $same1, '1', '1'],
            'the same, 1.0' => ['1.0', $same1, '1', '1'],
            'the same number as two labels' => ['1', ['a' => '01', 'b' => '1.0'], null, 'a'],
            'the same number as the value of another choice' => ['1', ['01' => 'x', 'b' => '1.0'], null, 'b'],
            'the label itself among the same numbers' => ['1', ['a' => '01', 'b' => '1'], 'b', 'b'],
            'true is 1' => [true, ['0' => 'NO', '1' => 'YES'], '1', null],
            'a list' => [['a'], ['a' => 'A'], null, null],
        ];
    }

    /** @param array<int|string, string> $options */
    #[DataProvider('textsAndChoices')]
    public function testTheChoiceOfAText(mixed $value, array $options, ?string $expected, ?string $inSearch): void
    {
        $text = fn ($key) => is_null($key) ? null : strval($key);

        $this->assertSame($expected, $text(SelectValtext::matchOption($value, $options)));
        $this->assertSame($inSearch, $text(SelectValtext::matchOption($value, $options, true)), 'in a search');
    }

    /** The value of a choice that is the label of another one: changed at every save before, whatever was changed in the record. */
    public function testASaveOfAnotherColumnKeepsTheValue(): void
    {
        $table = $this->table("1,2\r\n2,3\r\n3,4");
        $record = $this->record($table);

        foreach (['2', '3', '1'] as $value) {
            $record->setValue('select_valtext', $value)->save();
            $this->assertEquals($value, $this->stored($table, $record), 'the save of the value');
            $fresh = $table->getValueModel($record->id);
            $fresh->setValue('text', 'changed ' . $value)->save();
            $this->assertEquals($value, $this->stored($table, $record), 'the save of another column');
        }
    }

    public function testTheFormKeepsTheValueChosen(): void
    {
        $table = $this->table("1,2\r\n2,3\r\n3,01\r\n4,1.0");
        $record = $this->record($table);
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        foreach (['2', '3', '1', '4'] as $value) {
            $this->put(admin_url('data/' . self::TABLE . "/{$record->id}"), ['formid' => $table->getPriorityForm()->suuid, 'value' => ['select_valtext' => $value]])->assertSessionHasNoErrors();
            $this->assertEquals($value, $this->stored($table, $record));
        }
    }

    public function testTheApiTakesAValueOrALabel(): void
    {
        $table = $this->table("1,2\r\n2,3\r\na,01\r\nb,05\r\nc,5.0");
        $record = $this->record($table);
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE]);
        $put = fn ($value) => $this->withHeaders(['Authorization' => "Bearer $token"])->putJson(exment_api_urls('api', 'data', self::TABLE, $record->id), ['value' => ['select_valtext' => $value]]);

        foreach (['2' => '2', '3' => '2', '01' => 'a', '1' => '1', 'b' => 'b', '1.0' => null, '5' => null, 'x' => null] as $given => $expected) {
            // read again: the object of the round before still has "c", and would not write it
            $table->getValueModel($record->id)->setValue('select_valtext', 'c')->save();
            System::clearRequestSession();
            $put(strval($given))->assertStatus(is_null($expected) ? 400 : 200);
            $this->assertEquals($expected ?? 'c', $this->stored($table, $record), "given $given");
        }
    }

    public function testTheNumberOfOneLabelIsStillTaken(): void
    {
        $table = $this->table("a,01\r\nb,02");
        $record = $this->record($table);
        $record->setValue('select_valtext', '1')->save();

        $this->assertSame('a', $this->stored($table, $record));
    }

    public function testAnImportLooksForTheValueFirst(): void
    {
        $item = $this->item($this->table("1,2\r\n2,3\r\n3,4"));

        foreach (['1' => '1', '2' => '2', '3' => '3', '4' => '3'] as $given => $expected) {
            $result = $item->getImportValue(strval($given));
            $this->assertTrue($result['result']);
            $this->assertEquals($expected, $result['value'], "given $given");
        }
        $this->assertFalse($item->getImportValue('5')['result']);
        $this->assertFalse($item->getImportValue('01')['result'], 'as before: an import compares as text');
    }

    public function testASearchLooksForTheLabel(): void
    {
        $item = $this->item($this->table("1,2\r\n2,3\r\n3,4"));

        $this->assertEquals('1', $item->getPureValue('2'));
        $this->assertNull($item->getPureValue('1'), 'no label: the search looks for the text in the values');
        $this->assertNull($item->getPureValue('9'));
    }

    /** A search for "A" finds the records with the value A and those with AB, as long as no choice has the label "A". */
    public function testASearchForAValueFindsWhatBeginsWithIt(): void
    {
        $table = $this->table("A,first\r\nAB,second\r\nC,third");
        $ids = $table->getValueModel()->newQuery()->orderBy('id')->limit(3)->pluck('id')->all();
        $this->assertCount(3, $ids);
        foreach (array_combine($ids, ['A', 'AB', 'C']) as $id => $value) {
            $table->getValueModel($id)->setValue('select_valtext', $value)->save();
        }
        $found = function (string $q) use ($table, $ids): array {
            [$query] = $this->item($table)->getSearchQueries('LIKE', $q . '%', 1000, $q);

            return array_values(array_intersect($ids, $query->pluck('id')->all()));
        };

        $this->assertEquals([$ids[0], $ids[1]], $found('A'), 'by the beginning of the value');
        $this->assertEquals([$ids[1]], $found('second'), 'by the label');
        $this->assertEquals([$ids[1]], $found('AB'));
    }

    /** @return array<string, array{0: string, 1: array<int, mixed>, 2: string}> the choices, what is sent, the value stored */
    public static function sameNumbers(): array
    {
        return ['written 01' => ["01,01\r\n02,02", ['1', 1, '1.0', '01'], '01'], 'written 1' => ["1,1\r\n2,2", ['01', '1.0', 1, '1'], '1']];
    }

    /**
     * Choices whose value and label are the same number text: another way of writing the number is still taken, as in 7.3.
     *
     * @param array<int, mixed> $sent
     */
    #[DataProvider('sameNumbers')]
    public function testAnotherWayOfWritingTheNumberIsTaken(string $items, array $sent, string $expected): void
    {
        $table = $this->table($items);
        $record = $this->record($table);
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE]);
        $other = $expected === '01' ? '02' : '2';
        $reset = function () use ($table, $record, $other): void {
            $table->getValueModel($record->id)->setValue('select_valtext', $other)->save();
            System::clearRequestSession();
        };

        foreach ($sent as $value) {
            $what = var_export($value, true);
            $reset();
            $this->withHeaders(['Authorization' => "Bearer $token"])->putJson(exment_api_urls('api', 'data', self::TABLE, $record->id), ['value' => ['select_valtext' => $value]])->assertStatus(200);
            $this->assertSame($expected, strval($this->stored($table, $record)), "API: $what");

            $reset();
            $table->getValueModel($record->id)->setValue('select_valtext', $value)->save();
            $this->assertSame($expected, strval($this->stored($table, $record)), "setValue: $what");

            // an import compares as text, as before
            $this->assertSame(strval($value) === $expected, $this->item($table)->getImportValue(strval($value))['result'], "import: $what");
        }
    }

    public function testSeveralValues(): void
    {
        $table = $this->table("1,2\r\n2,3\r\n3,4", 'select_valtext_multiple');
        $record = $this->record($table);
        $record->setValue('select_valtext_multiple', ['2', '3'])->save();
        $this->assertEquals(['2', '3'], $this->stored($table, $record, 'select_valtext_multiple'));
        $table->getValueModel($record->id)->setValue('text', 'changed')->save();
        $this->assertEquals(['2', '3'], $this->stored($table, $record, 'select_valtext_multiple'));
    }

    /** The other ways a record is saved go the same way: a copy of the data, and the calculated columns of a record. */
    public function testACopyAndACalculationKeepTheValue(): void
    {
        $table = $this->table("1,2\r\n2,3\r\n3,4");
        $currency = CustomColumn::query()->where('custom_table_id', $table->id)->where('column_name', 'currency')->firstOrFail();
        $currency->setOption('calc_formula', '${value:integer} * 2')->save();
        $copy = CustomCopy::create(['from_custom_table_id' => $table->id, 'to_custom_table_id' => $table->id, 'options' => ['use_on_create' => '0']]);
        foreach (['select_valtext', 'text'] as $name) {
            CustomCopyColumn::create([
                'custom_copy_id' => $copy->id, 'copy_column_type' => CopyColumnType::DEFAULT,
                'from_column_type' => ConditionType::COLUMN, 'from_column_table_id' => $table->id, 'from_column_target_id' => CustomColumn::getEloquent($name, $table)->id,
                'to_column_type' => ConditionType::COLUMN, 'to_column_table_id' => $table->id, 'to_column_target_id' => CustomColumn::getEloquent($name, $table)->id,
            ]);
        }
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent(self::TABLE);
        $record = $this->record($table);
        $record->setValue('select_valtext', '2')->save();

        $count = $table->getValueModel()->newQuery()->count();
        CustomCopy::where('id', $copy->id)->firstOrFail()->execute($table->getValueModel($record->id));
        $this->assertSame($count + 1, $table->getValueModel()->newQuery()->count());
        $this->assertEquals('2', $this->stored($table, $table->getValueModel()->newQuery()->orderByDesc('id')->firstOrFail()), 'the copy');

        $fresh = $table->getValueModel($record->id);
        $fresh->setValue('integer', 987654);
        CalcEvaluator::recalculate($fresh);
        $fresh->save();
        $this->assertEquals(1975308, $this->stored($table, $record, 'currency'), 'calculated');
        $this->assertEquals('2', $this->stored($table, $record), 'the save after the calculation');
    }

    /** The file of the normal export (it has the values) read again changes no value. */
    public function testTheNormalExportComesBackUnchanged(): void
    {
        $table = $this->table("1,2\r\n2,3\r\n3,1\r\n01,x\r\n5,01");
        $column = CustomColumn::getEloquent('select_valtext', $table);
        $provider = new DefaultTableProvider(['custom_table' => $table, 'grid' => null]);
        $export = new \ReflectionMethod($provider, 'getBodyValue');
        $record = $this->record($table);

        foreach (['1', '2', '3', '01', '5'] as $value) {
            $record->setValue('select_valtext', $value)->save();
            $cell = $export->invoke($provider, $this->stored($table, $record), $column, ConditionType::COLUMN, $record);
            $this->assertEquals($value, $cell, 'the cell');
            $read = $this->item($table)->getImportValue(strval($cell));
            $this->assertTrue($read['result']);
            $this->assertSame($value, strval($read['value']), 'read again');
        }
    }

    public function testTheOverlapsOfTheChoices(): void
    {
        $this->assertSame([], SelectValtext::overlaps(['a' => 'A', 'b' => 'B', '1' => '1']));
        $this->assertEquals(['2' => '1', '3' => '2'], SelectValtext::overlaps(['1' => '2', '2' => '3', '3' => '4']));
        $this->assertEquals(['1' => 'a'], SelectValtext::overlaps(['a' => '01', '1' => 'x']));
    }

    /** The column settings: the choices are saved, and a warning names the values that are a label too. */
    public function testTheSettingsWarn(): void
    {
        // a table with fewer indexes: one with more than 20 is refused by the settings
        $column = CustomColumn::getEloquent('select_valtext', TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        foreach (["1,2\r\n2,3" => '2', "1,x\r\n2,y" => null] as $items => $named) {
            session()->forget('warning');
            $options = array_merge($column->options, ['select_item_valtext' => $items]);
            $this->put(admin_url('column/' . TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS . "/{$column->id}"), ['column_view_name' => $column->column_view_name, 'options' => $options])->assertSessionHasNoErrors();
            System::clearCache();
            $this->assertSame($items, CustomColumn::query()->where('id', $column->id)->firstOrFail()->getOption('select_item_valtext'), 'saved');
            $warning = strval(json_encode(session('warning'), JSON_UNESCAPED_UNICODE));
            if (is_null($named)) {
                $this->assertSame('null', $warning);
            } else {
                $this->assertStringContainsString(exmtrans('custom_column.error.select_valtext_overlap', $named), $warning);
            }
        }
    }

    public function testTheRuleRefusesWhatTheSaveCannotPlace(): void
    {
        $rule = new SelectValTextRule(['a' => '01', 'b' => '1.0', 'c' => '02']);

        foreach (['a', '01', '02', '2', ['a', 'c'], ['01'], collect(['b'])] as $value) {
            $this->assertTrue($rule->passes('c', $value), strval(json_encode($value)));
        }
        foreach (['1', 'x', ['a', '1'], ['x']] as $value) {
            $this->assertFalse($rule->passes('c', $value), strval(json_encode($value)));
        }
    }
}
