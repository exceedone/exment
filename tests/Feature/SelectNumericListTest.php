<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Grid\Tools\GridInlineEditor;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\DataImportExportService;
use Exceedone\Exment\Services\DataImportExport\Providers\Export\DefaultTableProvider;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Validator\SelectRule;

/**
 * A choice column that takes several choices, and whose choices are numbers: a change of another column of the record
 * (by the API, by moving a card of the board) reads its list back from the record as a Collection. And the choice "0" of
 * such a column in an export, and a record named "0" in the export and the import of a reference.
 */
class SelectNumericListTest extends ApiTestBase
{
    use DatabaseTransactions;

    private const COLUMN = 'select_multiple';

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    /**
     * @param array<string> $choices
     * @param array<string> $chosen
     */
    private function record(array $choices, array $chosen): CustomValue
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $column = CustomColumn::getEloquent(self::COLUMN, $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        // from the database: the object in the cache has the choices of the test before, which were taken back
        CustomColumn::query()->where('id', $column->id)->firstOrFail()->setOption('select_item', implode("\r\n", $choices))->save();
        System::clearCache();

        $record = CustomTable::getEloquent($table->table_name)->getValueModel()->newQuery()->firstOrFail();
        $record->setValue(self::COLUMN, $chosen)->save();

        return $record;
    }

    /**
     * @param array<string, mixed> $body
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function putRecord(CustomValue $record, array $body): \Illuminate\Testing\TestResponse
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE]);

        return $this->withHeaders(['Authorization' => "Bearer $token"])
            ->putJson(exment_api_urls('api', 'data', $record->custom_table->table_name, $record->id), $body);
    }

    private function stored(CustomValue $record): CustomValue
    {
        System::clearRequestSession();

        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST)->getValueModel($record->id);
    }

    public function testAnotherColumnIsSavedByTheApi(): void
    {
        $record = $this->record(['1', '2', '3'], ['1', '3']);

        $this->putRecord($record, ['value' => ['text' => 'changed']])->assertStatus(200);

        $this->assertSame('changed', $this->stored($record)->getValue('text'));
        $this->assertEquals(['1', '3'], toArray($this->stored($record)->getValue(self::COLUMN)));
    }

    public function testAnotherColumnIsSavedByAScreen(): void
    {
        $record = $this->record(['1', '2', '3'], ['2']);

        $this->putRecord($record, ['value' => ['text' => 'moved'], GridInlineEditor::SCREEN_WRITE_KEY => 1])->assertStatus(200);

        $this->assertSame('moved', $this->stored($record)->getValue('text'));
        $this->assertEquals(['2'], toArray($this->stored($record)->getValue(self::COLUMN)));
    }

    public function testAChoiceThatIsNotThereIsStillRefused(): void
    {
        $record = $this->record(['1', '2', '3'], ['1']);

        $this->putRecord($record, ['value' => [self::COLUMN => ['1', '9']]])->assertStatus(400);
    }

    /**
     * The choice "0" is in the file of an export too: without it, the import of the same file took it from the record.
     */
    public function testTheChoiceZeroIsExported(): void
    {
        $record = $this->record(['0', '1', 'b'], ['b', '0']);
        $table = $record->custom_table;
        $provider = new DefaultTableProvider(['custom_table' => $table, 'grid' => null]);
        $export = new \ReflectionMethod($provider, 'getBodyValue');
        $column = CustomColumn::getEloquent(self::COLUMN, $table);

        $this->assertSame('b,0', $export->invoke($provider, ['b', '0'], $column, ConditionType::COLUMN, $record));
        $this->assertSame('0', $export->invoke($provider, ['0'], $column, ConditionType::COLUMN, $record));
        $this->assertSame('b,1', $export->invoke($provider, ['b', null, '', '1'], $column, ConditionType::COLUMN, $record));
    }

    /**
     * The export of a column that points at other records, named by a column of theirs, and the import of the same file:
     * the record whose name is "0" too.
     */
    public function testAReferenceToARecordNamedZeroComesBackByTheImport(): void
    {
        $target = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $ids = [];
        foreach (['A1 of the test', '0'] as $name) {
            $model = $target->getValueModel();
            $model->setValue('text', $name)->save();
            $ids[] = intval($model->id);
        }
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $name = CustomColumn::getEloquent('text', $target);
        $this->assertInstanceOf(CustomColumn::class, $name);
        foreach (['select_table', 'select_table_multiple'] as $column) {
            $custom_column = CustomColumn::getEloquent($column, $table);
            $this->assertInstanceOf(CustomColumn::class, $custom_column);
            CustomColumn::query()->where('id', $custom_column->id)->firstOrFail()->setOption('select_export_column_id', $name->id)->save();
        }
        System::clearCache();
        System::clearRequestSession();

        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $record = $table->getValueModel()->newQuery()->firstOrFail();
        $record->setValue(['select_table' => $ids[1], 'select_table_multiple' => $ids])->save();

        $provider = new DefaultTableProvider(['custom_table' => $table, 'grid' => null]);
        $export = new \ReflectionMethod($provider, 'getBodyValue');
        $row = [];
        foreach (['select_table' => $ids[1], 'select_table_multiple' => $ids] as $column => $value) {
            $row["value.$column"] = $export->invoke($provider, $value, CustomColumn::getEloquent($column, $table), ConditionType::COLUMN, $record);
        }
        $this->assertSame(['value.select_table' => '0', 'value.select_table_multiple' => 'A1 of the test,0'], $row);

        $errors = [];
        $read = DataImportExportService::processCustomValue($table->custom_columns, $row, [
            'datalist' => [$row],
            'setting' => [
                ['column_name' => 'value.select_table', 'target_column_name' => 'text'],
                ['column_name' => 'value.select_table_multiple', 'target_column_name' => 'text'],
            ],
            'errorCallback' => function ($message) use (&$errors) {
                $errors[] = $message;
            },
        ]);
        $this->assertSame([], $errors);
        $this->assertEquals(['value.select_table' => $ids[1], 'value.select_table_multiple' => $ids], $read);
    }

    public function testTheRuleReadsAListOfAnyKind(): void
    {
        $numbers = new SelectRule([1, 2, 3]);
        $texts = new SelectRule(['a', 'b']);

        $this->assertTrue($numbers->passes('c', collect(['1', '3'])));
        $this->assertTrue($numbers->passes('c', ['1', '3']));
        $this->assertTrue($numbers->passes('c', '1,3'));
        $this->assertTrue($numbers->passes('c', collect([])));
        $this->assertFalse($numbers->passes('c', collect(['1', '9'])));
        $this->assertTrue($texts->passes('c', collect(['a', 'b'])));
        $this->assertFalse($texts->passes('c', collect(['a', 'c'])));
    }
}
