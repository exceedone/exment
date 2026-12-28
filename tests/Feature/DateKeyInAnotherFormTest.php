<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\ImportUniqueCheckIndex;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * A date written in another way (2026/01/12) is the date a save stores (2026-01-12) when a record is looked for: the key
 * of an import and the check of a unique column (import, API, form). Otherwise the save made a second record of the same day.
 */
class DateKeyInAnotherFormTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Notification::fake();
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    protected function table(bool $unique): CustomTable
    {
        $column = CustomColumn::getEloquent('date', CustomTable::getEloquent(static::TABLE));
        $column->setOption('unique', $unique ? '1' : '0')->save();
        System::clearCache();
        System::clearRequestSession();
        return CustomTable::getEloquent(static::TABLE);
    }

    protected function record(CustomTable $table, string $date): int
    {
        $model = $table->getValueModel();
        $model->setValue(['text' => 'first', 'date' => $date])->save();
        System::clearRequestSession();
        return intval($model->id);
    }

    /**
     * @param array<int, string> $dates
     * @return bool whether the file was imported (an error is given as a response)
     */
    protected function import(CustomTable $table, array $dates, string $key = 'value.date'): bool
    {
        $sheet = [['id', 'suuid', 'value.text', 'value.date'], ['ID', 'suuid', 'text', 'date']];
        foreach ($dates as $i => $date) {
            $sheet[] = ['', '', "imported $i", $date];
        }
        $result = (new CustomTableAction(['custom_table' => $table, 'primary_key' => $key]))->import([$table->table_name => $sheet]);
        System::clearRequestSession();
        return is_array($result) && ($result['result'] ?? false) === true;
    }

    /** @return array<int, string> id => the date stored, of the records of these days */
    protected function stored(CustomTable $table): array
    {
        // through the model: a table with typed columns only has no date in its JSON
        return $table->getValueModel()->query()->whereIn('value->date', ['2031-01-12', '2031/01/12', '2031-1-12'])->orderBy('id')->get()
            ->mapWithKeys(fn ($row) => [intval($row->id) => $row->value['date']])->all();
    }

    public function testAnImportFindsTheRecordOfTheDate(): void
    {
        foreach ([true, false] as $unique) {
            foreach (['1/12/2031', '12 Jan 2031', '2031/01/12', '2031-1-12', '20310112', '2031/1/12', '2031-01-12'] as $date) {
                DB::beginTransaction();
                $table = $this->table($unique);
                $id = $this->record($table, '2031-01-12');
                $this->assertTrue($this->import($table, [$date]), $date);
                $this->assertSame([$id => '2031-01-12'], $this->stored($table), $date);
                $this->assertSame('imported 0', $table->getValueModel()->find($id)->getValue('text'));
                DB::rollBack();
                System::clearRequestSession();
                System::clearCache();
            }
        }
    }

    /** A record whose text was written by something else is found by that text, as before, also when the usual form is there too. */
    public function testARecordStoredWithThatTextComesFirst(): void
    {
        $table = $this->table(false);
        $usual = $this->record($table, '2031-01-12');
        $other = $this->record($table, '2031-01-13');
        DB::table(getDBTableName($table))->where('id', $other)->update(['value->date' => '2031/01/12']);
        $found = $table->getMatchedCustomValues(['2031/01/12', '2031-01-12', '2031/13/45', 'text'], 'value.date');
        $this->assertSame([$other, $usual], [$found['2031/01/12']->id, $found['2031-01-12']->id]);
        $this->assertCount(2, $found);
    }

    public function testAUniqueColumnRefusesTheSameDayInAnImport(): void
    {
        $table = $this->table(true);
        $id = $this->record($table, '2031-01-12');
        $this->assertFalse($this->import($table, ['2031-01-12'], 'id'));
        $this->assertFalse($this->import($table, ['2031/01/12'], 'id'));
        // two rows of one file
        $this->assertFalse($this->import($table, ['2031/02/12', '2031-02-12'], 'id'));
        $this->assertSame([$id => '2031-01-12'], $this->stored($table));
        $this->assertTrue($this->import($table, ['2031/02/12', '2031/02/13'], 'id'));
        // the record itself keeps its date
        $this->assertSame([], $table->validatorUniques(['value' => ['date' => '2031/01/12']], $table->getValueModel($id)));
    }

    public function testAUniqueColumnRefusesTheSameDayInTheApi(): void
    {
        $table = $this->table(true);
        $id = $this->record($table, '2031-01-12');
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE]);
        $post = fn (string $date) => $this->withHeaders(['Authorization' => "Bearer $token"])
            ->postJson(exment_api_urls('api', 'data', $table->table_name), ['value' => ['text' => 'api', 'date' => $date]])->baseResponse->getStatusCode();
        $this->assertSame([400, 400, 400, 201, 400], [$post('2031-01-12'), $post('2031/01/12'), $post('1/12/2031'), $post('1/14/2031'), $post('2031/01/14')]);
        $this->assertSame([$id => '2031-01-12'], $this->stored($table));
    }

    public function testAUniqueColumnRefusesTheSameDayInTheForm(): void
    {
        $table = $this->table(true);
        $id = $this->record($table, '2031-01-12');
        $post = function (string $date) use ($table): int {
            $before = DB::table(getDBTableName($table))->count();
            $this->post(admin_urls('data', $table->table_name), ['value' => ['text' => 'form', 'date' => $date]]);
            System::clearRequestSession();
            return DB::table(getDBTableName($table))->count() - $before;
        };
        $this->assertSame([0, 0, 1], [$post('2031-01-12'), $post('2031/01/12'), $post('2031/01/15')]);
        $this->assertSame([$id => '2031-01-12'], $this->stored($table));
    }

    /** The rows of a file are found by a hash (ImportUniqueCheckIndex): the answers are those of comparing each row with every other one. */
    public function testTheRowsOfAFileAreComparedAsOneByOne(): void
    {
        $table = $this->table(true);
        $dates = [null, null, '2031-01-12', '1/12/2031', '12.01.2031', '2031/01/12', '2031/1/12', '20310112', 20310112, '20310112.0', '2031/1/12 0:00', '2031-01-13', '2031/01/13', '', 'x', '2031/02/30', 0, '2031-01-14', '2031-01-15'];
        mt_srand(20261223);
        $duplicates = 0;
        for ($round = 0; $round < 40; $round++) {
            $rows = [];
            for ($i = 0; $i < 10; $i++) {
                $rows[] = ['data' => ['value.date' => $dates[mt_rand(0, count($dates) - 1)]], 'model' => null];
            }
            $index = new ImportUniqueCheckIndex($rows);
            foreach ($rows as $key => $row) {
                $others = array_values(array_map(fn ($other) => $other['data'], array_diff_key($rows, [$key => 1])));
                $expected = $table->validatorUniques($row['data'], null, ['uniqueCheckSiblings' => $others]);
                $actual = $table->validatorUniques($row['data'], null, ['uniqueCheckIndex' => $index, 'uniqueCheckRowKey' => $key]);
                $this->assertSame($expected, $actual, "round $round row $key " . json_encode($rows));
                $duplicates += count($expected);
            }
        }
        $this->assertGreaterThan(100, $duplicates);
    }

    /** Whatever text of a date the rules of the column accept: found as the record its own save makes. */
    public function testEveryFormIsReadAsTheSaveReadsIt(): void
    {
        $table = $this->table(true);
        $db = getDBTableName($table);
        foreach (['2031-01-12', '1/12/2031', '12/1/2031', '1-12-2031', '12.01.2031', 'January 12, 2031', '12 Jan 2031', '12-Jan-2031', '2031/1/12 23:59', '2031-01-12T10:00:00Z', '20310112',
            '2031012', '1/12/31', '2031-01', 'Sunday 2031-01-12', '12/13/2031', '13/12/2031', '1/12', 'tomorrow', '2031', '2031-02-30'] as $text) {
            $accepted = \Validator::make(['x' => $text], ['x' => 'date'])->passes();
            DB::beginTransaction();
            $id = $this->record($table, $text);
            $stored = strval($table->getValueModel($id)->value['date'] ?? '');
            System::clearRequestSession();
            if ($accepted) {
                $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $stored, $text);
                $this->assertSame($stored, $table->uniqueForm(CustomColumn::getEloquent('date', $table), $text), $text);
                $this->assertSame(['date'], array_keys($table->validatorUniques(['value.date' => $text])), "$text: the unique check");
                $this->assertSame([$text], array_map('strval', array_keys(array_intersect_key($table->getMatchedCustomValues([$text], 'value.date'), [$text => 1]))), "$text: the key of an import");
                $this->assertSame([], $table->validatorUniques(['value.date' => '1/13/2031']), $text);
            }
            DB::rollBack();
        }
    }

    public function testTheFormASaveStores(): void
    {
        $cases = [
            'date' => ['2026/01/12' => '2026-01-12', '2026-1-2' => '2026-01-02', '20260112' => '2026-01-12', '2026/1/2 10:20' => '2026-01-02', '2026-01-12' => null, '2026/02/30' => null, '2026/01-12' => null, '12/01/2026' => '2026-12-01', '1/2/2026' => '2026-01-02', '2 Jan 2026' => '2026-01-02', '02.01.2026' => '2026-01-02', '13/01/2026' => null, '2026-01-10x' => null, '1/2' => null, 'tomorrow' => null, 'abc' => null, '' => null, '2026' => null, '1234567' => null],
            'datetime' => ['2026/01/12 9:05' => '2026-01-12 09:05:00', '2026-01-12' => '2026-01-12 00:00:00', '2026-01-12T10:11:12' => '2026-01-12 10:11:12', '2026-01-12 10:11:12' => null, '2026/01/12 25:00' => null, 'now' => null, '1/2/2026 9:05 PM' => '2026-01-02 21:05:00'],
            'time' => ['9:05' => '09:05:00', '09:05' => '09:05:00', '0905' => '09:05:00', '09:05:00' => null, '25:00' => null, '2560' => null, '2026/01/12' => null],
        ];
        foreach ($cases as $type => $values) {
            $column = new CustomColumn();
            $column->column_type = $type;
            $column->column_name = 'x';
            $class = 'Exceedone\\Exment\\ColumnItems\\CustomColumns\\' . ucfirst($type);
            /** @var \Exceedone\Exment\ColumnItems\CustomColumns\Date $item */
            $item = new $class($column, null);
            foreach ($values as $value => $stored) {
                $this->assertSame($stored, $item->storedForm(strval($value)), "$type $value");
            }
        }
    }
}
