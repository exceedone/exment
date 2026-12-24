<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Grid\Tools\GridInlineEditor;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Providers\Export\DefaultTableProvider;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Validator\SelectRule;

/**
 * A choice column that takes several choices, and whose choices are numbers: a change of another column of the record
 * (by the API, by moving a card of the board) reads its list back from the record as a Collection. And the choice "0" of
 * such a column in an export.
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
