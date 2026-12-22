<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * A unique number column compares a value as it will be saved: "01" and " 1" are saved as 1, "1,000" as 1000 and "1.50" as
 * 1.5, so a second record with that number is refused - by an import (also two rows of one file), by the API (create,
 * create of many, update) and by the form (CustomTable::validatorUniques).
 */
class UniqueSavedFormTest extends ApiTestBase
{
    use DatabaseTransactions;

    private const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Notification::fake();
        // the validator of the test data refuses an integer without a currency: not the subject here
        DB::table('plugins')->where('plugin_name', 'TestPluginValidator')->update(['active_flg' => 0]);
        // unique for this test only (rolled back); two decimal places
        foreach (['integer' => [], 'decimal' => ['decimal_digit' => '2'], 'currency' => ['decimal_digit' => '2']] as $name => $options) {
            $column = $this->column($name);
            DB::table('custom_columns')->where('id', $column->id)->update(['options' => json_encode(array_merge((array)$column->options, $options, ['unique' => '1']))]);
        }
        $this->fresh();
        $this->save(['integer' => '987001', 'decimal' => '9871.5', 'currency' => '9872.5']);
        $this->save(['integer' => '9870020', 'decimal' => '98715', 'currency' => '98000']);
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    private function fresh(): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent(self::TABLE);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    private function column(string $name): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, CustomTable::getEloquent(self::TABLE));
        $this->assertInstanceOf(CustomColumn::class, $column);
        return $column;
    }

    /** @param array<string, string> $value */
    private function save(array $value): int
    {
        $model = $this->fresh()->getValueModel();
        $model->setValue($value + ['text' => 'unique'])->save();
        return intval($model->id);
    }

    private function countRows(): int
    {
        return DB::table(getDBTableName(CustomTable::getEloquent(self::TABLE)))->whereNull('deleted_at')->count();
    }

    /**
     * [column, value, whether a record has that number]
     *
     * @return array<int, array{0: string, 1: string, 2: bool}>
     */
    private static function cases(): array
    {
        return [
            ['integer', '987001', true], ['integer', '0987001', true], ['integer', '00987001', true], ['integer', ' 987001', true], ['integer', '987,001', true],
            ['integer', '987002', false], ['integer', '0987002', false], ['integer', '987,002', false], ['integer', '-987001', false], ['integer', '98700', false],
            ['decimal', '9871.5', true], ['decimal', '9871.50', true], ['decimal', '09871.5', true], ['decimal', '9,871.5', true], ['decimal', '9871.509', true],
            ['decimal', '9871.51', false], ['decimal', '9871', false], ['decimal', '98715.0', true],
            ['currency', '9872.5', true], ['currency', '9872.50', true], ['currency', '98,000', true], ['currency', '98000.00', true], ['currency', '9872.6', false],
        ];
    }

    public function testTheUniqueCheckComparesTheSavedForm(): void
    {
        $table = $this->fresh();
        $wrong = [];
        foreach (self::cases() as [$name, $value, $exists]) {
            foreach (['value.' . $name => $value] as $key => $given) {
                $found = array_keys($table->validatorUniques([$key => $given])) === [$name];
                if ($found !== $exists) {
                    $wrong[] = "$name '$value': " . json_encode($found);
                }
            }
        }
        // a number, as the JSON of the API gives it
        $this->assertSame(['integer'], array_keys($table->validatorUniques(['value.integer' => 987001])));
        $this->assertSame(['decimal'], array_keys($table->validatorUniques(['value.decimal' => 9871.5])));
        $this->assertSame([], $table->validatorUniques(['value.decimal' => 9871.25]));
        // no value: nothing to compare
        $this->assertSame([], $table->validatorUniques(['value.integer' => null]));
        $this->assertSame([], $table->validatorUniques(['value.integer' => '']));
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /** a value stored in another form (by a plugin, an earlier version) is still found as it is given */
    public function testAValueStoredInAnotherFormIsFound(): void
    {
        $id = $this->save(['integer' => '987050']);
        $db = getDBTableName(CustomTable::getEloquent(self::TABLE));
        if (is_null(json_decode(strval(DB::table($db)->where('id', $id)->value('value')), true)['integer'] ?? null)) {
            $this->markTestSkipped('a table without the values in the JSON');
        }
        DB::table($db)->where('id', $id)->update(['value->integer' => '0987050']);
        $this->assertSame(['integer'], array_keys($this->fresh()->validatorUniques(['value.integer' => '0987050'])));
    }

    /** the record itself is no duplicate; another one is */
    public function testTheRecordItselfIsNoDuplicate(): void
    {
        $id = $this->save(['integer' => '987060', 'decimal' => '9860.5']);
        $record = $this->fresh()->getValueModel($id);
        $table = $this->fresh();
        $this->assertSame([], $table->validatorUniques(['value.integer' => '0987060', 'value.decimal' => '9860.50'], $record));
        $this->assertSame(['integer'], array_keys($table->validatorUniques(['value.integer' => '0987001'], $record)));
    }

    /**
     * @param array<int, string> $values
     */
    private function import(string $name, array $values): bool
    {
        $table = $this->fresh();
        $sheet = [['id', 'value.text', 'value.' . $name], ['ID', 'text', $name]];
        foreach ($values as $value) {
            $sheet[] = ['', 'unique', $value];
        }
        $result = (new CustomTableAction(['custom_table' => $table]))->import([$table->table_name => $sheet]);
        return is_array($result) && ($result['result'] ?? false) === true;
    }

    public function testAnImport(): void
    {
        $before = $this->countRows();
        foreach (self::cases() as [$name, $value, $exists]) {
            if ($exists) {
                $this->assertFalse($this->import($name, [$value]), "$name '$value'");
                $this->assertSame($before, $this->countRows(), "$name '$value'");
            }
        }
        // twice in one file
        foreach ([['integer', ['988001', '0988001']], ['integer', ['988001', '988,001']], ['integer', ['988,001', '0988001']], ['decimal', ['9881.5', '9881.50']],
            ['decimal', ['9,881.5', '9881.5']], ['decimal', ['9881.501', '9881.502']], ['currency', ['988000', '988,000']]] as [$name, $values]) {
            $this->assertFalse($this->import($name, $values), "$name " . implode(' / ', $values));
            $this->assertSame($before, $this->countRows());
        }
        $this->assertTrue($this->import('integer', ['0988001', '988,002', '988003']));
        $this->assertSame($before + 3, $this->countRows());
        $this->assertFalse($this->import('integer', ['988001']), 'saved as 988001');
    }

    public function testTheApi(): void
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE]);
        $headers = ['Authorization' => "Bearer $token"];
        $url = exment_api_urls('api', 'data', self::TABLE);
        $before = $this->countRows();
        $post = fn (array $body) => $this->withHeaders($headers)->postJson($url, $body)->baseResponse->getStatusCode();
        $this->assertSame(400, $post(['value' => ['text' => 'a', 'integer' => '0987001']]));
        $this->assertSame(400, $post(['value' => ['text' => 'a', 'decimal' => '9871.50']]));
        $this->assertSame(400, $post(['data' => [['value' => ['text' => 'a', 'integer' => '989001']], ['value' => ['text' => 'b', 'integer' => '0987001']]]]));
        $this->assertSame($before, $this->countRows());
        $this->assertSame(201, $post(['value' => ['text' => 'a', 'integer' => '0989001']]));
        $id = DB::table(getDBTableName(CustomTable::getEloquent(self::TABLE)))->max('id');
        $put = fn (array $value) => $this->withHeaders($headers)->putJson("$url/$id", ['value' => $value])->baseResponse->getStatusCode();
        $this->assertSame(400, $put(['integer' => '0987001']));
        $this->assertSame(200, $put(['integer' => '00989001']), 'its own number');
        $this->assertSame('989001', strval(array_get($this->fresh()->getValueModel($id)->value, 'integer')));
    }
}
