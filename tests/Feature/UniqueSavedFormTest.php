<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\ImportUniqueCheckIndex;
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
     * Two records have the number already, in two spellings: each can still be saved with the number it has, as before. The
     * same text twice is refused, as before, and so is the number given to a record that does not have it.
     */
    public function testARecordThatHasTheNumberInAnotherSpellingAlready(): void
    {
        $id = $this->save(['integer' => '987070']);
        $other = $this->save(['integer' => '987071']);
        $db = getDBTableName(CustomTable::getEloquent(self::TABLE));
        if (is_null(json_decode(strval(DB::table($db)->where('id', $id)->value('value')), true)['integer'] ?? null)) {
            $this->markTestSkipped('a table without the values in the JSON');
        }
        DB::table($db)->where('id', $other)->update(['value->integer' => '0987070']);
        $table = $this->fresh();
        $record = $table->getValueModel($id);
        $this->assertSame([], $table->validatorUniques(['value.integer' => '987070', 'value.text' => 'changed'], $record), 'the number it has');
        $this->assertSame([], $table->validatorUniques(['value.integer' => '987,070'], $record), 'the number it has, typed in another way');
        $this->assertSame([], $table->validatorUniques(['value.text' => 'changed'], $record), 'the number not given');
        $this->assertSame(['integer'], array_keys($table->validatorUniques(['value.integer' => '987001'], $record)), 'the number of another record');
        $this->assertSame(['integer'], array_keys($table->validatorUniques(['value.integer' => '0987001'], $record)), 'the same in another spelling');
        $this->assertSame(['integer'], array_keys($table->validatorUniques(['value.integer' => '987070'])), 'a new record');

        // the same text twice
        DB::table($db)->where('id', $other)->update(['value->integer' => '987070']);
        $this->assertSame(['integer'], array_keys($this->fresh()->validatorUniques(['value.integer' => '987070', 'value.text' => 'changed'], $record)));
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

    /**
     * The rows of a file, as an import has them.
     *
     * @param array<int, array<string, mixed>> $values
     * @return array<int, array{data: array<string, mixed>, model: null}>
     */
    private static function rowsOf(array $values): array
    {
        $rows = [];
        foreach ($values as $value) {
            $data = [];
            foreach ($value as $name => $v) {
                $data['value.' . $name] = $v;
            }
            $rows[] = ['data' => $data, 'model' => null];
        }
        return $rows;
    }

    /** The rows of a file are found by a hash (ImportUniqueCheckIndex): the answers are those of comparing each row with every other one. */
    public function testTheRowsOfAFileAreComparedAsOneByOne(): void
    {
        $table = $this->fresh();
        $integers = [null, null, '1', '01', ' 1', '1,000', '1000', 1000, '-1', '0', '00', '-0', 0, '', '1.0', '1e3', 'abc', '12345678901234567890', '2', '3', '4', 5, '5'];
        $decimals = [null, null, '1.5', '1.50', '01.5', 1.5, '1.501', '1.509', '1.51', '0', '0.00', 0.0, 0, '', '1,000.5', '1000.5', '.5', '0.5', 'x', '2', '2.0', 2, '1.5E+1', 9007199254740992.0, '9007199254740992', '9007199254740993'];
        mt_srand(20261223);
        $duplicates = 0;
        for ($round = 0; $round < 40; $round++) {
            $values = [];
            for ($i = 0; $i < 14; $i++) {
                $values[] = ['integer' => $integers[mt_rand(0, count($integers) - 1)], 'decimal' => $decimals[mt_rand(0, count($decimals) - 1)], 'currency' => $decimals[mt_rand(0, count($decimals) - 1)]];
            }
            $rows = self::rowsOf($values);
            $index = new ImportUniqueCheckIndex($rows);
            foreach ($rows as $key => $row) {
                $others = array_values(array_map(fn ($other) => $other['data'], array_diff_key($rows, [$key => 1])));
                $expected = $table->validatorUniques($row['data'], null, ['uniqueCheckSiblings' => $others]);
                $actual = $table->validatorUniques($row['data'], null, ['uniqueCheckIndex' => $index, 'uniqueCheckRowKey' => $key]);
                $this->assertSame($expected, $actual, "round $round row $key " . json_encode($values));
                $duplicates += count($expected);
            }
        }
        $this->assertGreaterThan(200, $duplicates);
    }

    /** Each value of a file is brought into its form a few times, whatever the number of rows. */
    public function testTheWorkOfAFileGrowsWithItsRows(): void
    {
        $made = [];
        foreach ([100, 300] as $count) {
            $table = new class () extends CustomTable {
                /** @var string */
                protected $table = 'custom_tables';
                public int $made = 0;

                public function getForeignKey()
                {
                    return 'custom_table_id';
                }

                public function uniqueForm(CustomColumn $column, $value, ?CustomValue $custom_value = null)
                {
                    $this->made++;
                    return parent::uniqueForm($column, $value, $custom_value);
                }
            };
            $table->setRawAttributes($this->fresh()->getAttributes(), true);
            $table->exists = true;
            $values = [];
            for ($i = 1; $i <= $count; $i++) {
                $values[] = ['integer' => strval(500000 + $i), 'decimal' => (500000 + $i) . '.50', 'currency' => null];
            }
            $rows = self::rowsOf($values);
            $index = new ImportUniqueCheckIndex($rows);
            foreach ($rows as $key => $row) {
                $this->assertSame([], $table->validatorUniques($row['data'], null, ['uniqueCheckIndex' => $index, 'uniqueCheckRowKey' => $key]));
            }
            $made[$count] = $table->made;
        }
        // three columns: for the hash, for the row looked up, for the query
        $this->assertGreaterThan(0, $made[100]);
        $this->assertLessThanOrEqual(3 * 3 * 300, $made[300]);
        $this->assertSame($made[100] * 3, $made[300]);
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
