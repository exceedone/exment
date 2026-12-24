<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Search\NumericIndexColumn;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The API compares and sorts the numbers of a number column (integer, decimal) as numbers in every state of a table
 * that reads its values from the JSON: plain JSON, and the states of the hybrid storage between the forms (dual write,
 * verifying, waiting for the confirmation, and after "back to reading from the JSON"). Before, only a plain JSON table
 * read its numeric index column; in the states between, the API compared and sorted the text ("qty gte 199" gave the
 * rows of 90; "orderby=qty desc" began with 99, 98, 97).
 *
 * Each state with the numeric index column, and once more without it (the cast of the value, never the text; a
 * plain JSON table without it keeps the text, as before).
 */
class StorageNumbersBetweenStatesTest extends ApiTestBase
{
    /** [qty (integer), price (decimal), cost (currency)] of each row, in the order they are saved */
    private const ROWS = [
        ['2', '0.5', '1000'],
        ['9', '9.99', '99'],
        ['10', '10', '100'],
        ['50', '2.75', '5'],
        ['90', '100.5', '90.5'],
        ['97', '-1.5', '-3'],
        ['98', '1000.125', '10000'],
        ['99', '0', '0'],
        ['100', '3', '12.25'],
        ['150', '20.25', '150'],
        ['199', '7.5', '19.9'],
        ['200', '199', '2'],
        [null, null, null],
    ];

    private const COLUMNS = ['qty' => 0, 'price' => 1, 'cost' => 2];

    /** [storage_mode, storage_state] of the states that read the JSON */
    private const STATES = [
        'json' => [StorageMode::JSON, StorageState::JSON],
        'provisioned' => [StorageMode::JSON, StorageState::PROVISIONED],
        'dualwrite' => [StorageMode::JSON, StorageState::DUALWRITE],
        'backfilling' => [StorageMode::JSON, StorageState::BACKFILLING],
        'verifying' => [StorageMode::JSON, StorageState::VERIFYING],
        'awaiting_confirmation' => [StorageMode::JSON, StorageState::AWAITING_CONFIRMATION],
        // "back to reading from the JSON": the typed columns are still written, the JSON is read
        'physical_read, read from the JSON' => [StorageMode::JSON, StorageState::PHYSICAL_READ],
    ];

    /** @var array<int, int> row index => id */
    private $ids = [];

    /** @var string|null the table of the test, removed after it */
    private $tableName;

    protected function setUp(): void
    {
        parent::setUp();
        if (!NumericIndexColumn::engineSupported()) {
            $this->markTestSkipped('MySQL 8.0+ / MariaDB 10.11+ only (the numeric index column)');
        }
        // the states here read the JSON, so the table is made as a JSON table and its JSON has the values, also where every
        // table of the tests is made in typed columns only (EXMENT_TEST_FORCE_PHYSICAL_ONLY). A site gets from such a table
        // to these states only after its values were written back to the JSON (StorageState::REHYDRATING)
        config(['exment.test_force_physical_only' => false, 'exment.storage_new_table_mode' => 'json']);
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    private function makeTable(): CustomTable
    {
        $name = 'num_states_' . substr(md5(uniqid('', true)), 0, 6);
        CustomTable::create([
            'table_name' => $name,
            'table_view_name' => $name,
            'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
        ]);
        $this->tableName = $name;
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $table->createTable();
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $class */
        $class = ltrim(getModelName($table, true), '\\');
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$name => $class]);
        foreach ([
            'qty' => [ColumnType::INTEGER, ['index_enabled' => '1']],
            'price' => [ColumnType::DECIMAL, ['index_enabled' => '1']],
            'cost' => [ColumnType::CURRENCY, ['index_enabled' => '1', 'currency_symbol' => 'JPY']],
        ] as $column => [$type, $options]) {
            CustomColumn::create([
                'custom_table_id' => $table->id,
                'column_name' => $column,
                'column_view_name' => $column,
                'column_type' => $type,
                'options' => $options,
            ]);
        }
        $table = $this->freshTable($name);
        foreach (self::ROWS as $k => $row) {
            $model = $table->getValueModel();
            foreach (self::COLUMNS as $column => $i) {
                if ($row[$i] !== null) {
                    $model->setValue($column, $row[$i]);
                }
            }
            $model->save();
            $this->ids[$k] = (int)$model->id;
        }
        $this->assertTrue(TableStorage::fromModel($table)->isJson(), 'made as a JSON table');
        $json = json_decode(strval(DB::table(getDBTableName($table))->where('id', $this->ids[0])->value('value')), true);
        $this->assertEquals(self::ROWS[0][0], $json['qty'] ?? null, 'its JSON has the values');
        return $table;
    }

    private function freshTable(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table, $name);
        return $table;
    }

    /** The table in a state (its row in custom_tables), read again. */
    private function inState(CustomTable $table, string $mode, string $state): CustomTable
    {
        DB::table('custom_tables')->where('id', $table->id)->update(['storage_mode' => $mode, 'storage_state' => $state]);
        $table = $this->freshTable($table->table_name);
        $this->assertFalse(TableStorage::fromModel($table)->readsPhysical(), "$mode/$state reads the JSON");
        return $table;
    }

    /**
     * The row indexes in the order of the numbers (no value first ascending, last descending; the same value by id).
     *
     * @return array<int, int>
     */
    private function expectedOrder(string $column, string $direction): array
    {
        $i = self::COLUMNS[$column];
        $keys = array_keys(self::ROWS);
        usort($keys, function ($a, $b) use ($i) {
            $va = self::ROWS[$a][$i];
            $vb = self::ROWS[$b][$i];
            if ($va === null || $vb === null) {
                $c = ($va === null ? 0 : 1) <=> ($vb === null ? 0 : 1);
            } else {
                $c = floatval($va) <=> floatval($vb);
            }
            return $c !== 0 ? $c : $a <=> $b;
        });
        return $direction === 'desc' ? array_reverse($keys) : $keys;
    }

    /**
     * The row indexes (ascending) whose value passes every condition [op, bound].
     *
     * @param array<int, array{0: string, 1: string}> $conditions
     * @return array<int, int>
     */
    private function expectedMatches(string $column, array $conditions): array
    {
        $i = self::COLUMNS[$column];
        $out = [];
        foreach (self::ROWS as $k => $row) {
            if ($row[$i] === null) {
                continue;
            }
            $v = floatval($row[$i]);
            $pass = true;
            foreach ($conditions as [$op, $bound]) {
                $b = floatval($bound);
                $pass = $pass && match ($op) {
                    'eq' => $v == $b,
                    'gt' => $v > $b,
                    'gte' => $v >= $b,
                    'lt' => $v < $b,
                    'lte' => $v <= $b,
                    default => false,
                };
            }
            if ($pass) {
                $out[] = $k;
            }
        }
        return $out;
    }

    /** @return array<int, int> the row indexes in the order of the answer of the API */
    private function api(CustomTable $table, string $path, string $query): array
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $url = $path === '' ? exment_api_urls('api', 'data', $table->table_name) : exment_api_urls('api', 'data', $table->table_name, $path);
        $this->app['auth']->forgetGuards();
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])->get($url . '?count=100&' . $query)->assertStatus(200);
        $json = json_decode(strval($response->baseResponse->getContent()), true);
        $flip = array_flip($this->ids);
        return array_map(function ($row) use ($flip) {
            $id = intval(data_get($row, 'id'));
            $this->assertArrayHasKey($id, $flip, "id $id");
            return $flip[$id];
        }, (array)data_get($json, 'data', []));
    }

    /** Every comparison and both orders of both columns, in the state. */
    private function assertNumbers(CustomTable $table, string $label): void
    {
        $cases = [
            'qty' => [[['gte', '199']], [['gt', '50']], [['lt', '10']], [['lte', '99']], [['eq', '100']], [['gte', '10'], ['lte', '150']]],
            'price' => [[['gte', '20']], [['gt', '9.99']], [['lt', '2.75']], [['lte', '0']], [['eq', '3']], [['gte', '2.75'], ['lte', '100.5']]],
            'cost' => [[['gte', '100']], [['gt', '19.9']], [['lt', '12.25']], [['lte', '0']], [['eq', '150']], [['gte', '5'], ['lte', '1000']]],
        ];
        foreach ($cases as $column => $list) {
            foreach ($list as $conditions) {
                $q = implode(',', array_map(fn ($c) => "$column {$c[0]} {$c[1]}", $conditions));
                $this->assertSame($this->expectedMatches($column, $conditions), $this->api($table, 'query-column', 'orderby=id&q=' . rawurlencode($q)), "$label: $q");
            }
            foreach (['asc', 'desc'] as $direction) {
                $this->assertSame($this->expectedOrder($column, $direction), $this->api($table, '', 'orderby=' . rawurlencode("$column $direction")), "$label: orderby $column $direction");
            }
            // the same in the webapi of the screen (the session of the person)
            $q = "$column gte {$list[0][0][1]}";
            $this->assertSame($this->expectedMatches($column, [$list[0][0]]), $this->webapi($table, 'orderby=id&q=' . rawurlencode($q)), "$label: webapi $q");
        }
    }

    /** @return array<int, int> the row indexes of the answer of the webapi (query-column) */
    private function webapi(CustomTable $table, string $query): array
    {
        $this->app['auth']->forgetGuards();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(admin_urls('webapi', 'data', $table->table_name, 'query-column') . '?count=100&' . $query)->assertStatus(200);
        $this->flushHeaders();
        $json = json_decode(strval($response->baseResponse->getContent()), true);
        $flip = array_flip($this->ids);
        return array_map(function ($row) use ($flip) {
            $id = intval(data_get($row, 'id'));
            $this->assertArrayHasKey($id, $flip, "id $id");
            return $flip[$id];
        }, (array)data_get($json, 'data', []));
    }

    public function testEveryStateThatReadsTheJsonComparesNumbersAsNumbers(): void
    {
        $table = $this->makeTable();
        $this->assertNotNull(NumericIndexColumn::readableName(CustomColumn::getEloquent('qty', $table)), 'the numeric index column was made');
        foreach (self::STATES as $label => [$mode, $state]) {
            $table = $this->inState($table, $mode, $state);
            $this->assertNotNull(NumericIndexColumn::readableName(CustomColumn::getEloquent('qty', $table)), "$label: the numeric index column is read");
            $this->assertNumbers($table, "$label, numeric index column");
        }
    }

    public function testWithoutTheNumericIndexColumnTheCastNotTheText(): void
    {
        $table = $this->makeTable();
        foreach (['qty', 'price', 'cost'] as $column) {
            NumericIndexColumn::drop(CustomColumn::getEloquent($column, $table));
        }
        foreach (self::STATES as $label => [$mode, $state]) {
            // a plain JSON table without the column keeps the text, as before (NumericIndexColumnTest)
            if ($label === 'json') {
                continue;
            }
            $table = $this->inState($table, $mode, $state);
            $this->assertNull(NumericIndexColumn::readableName(CustomColumn::getEloquent('qty', $table)), "$label: no numeric index column");
            $this->assertNumbers($table, "$label, cast");
        }
    }

    /** What is made and dropped is unchanged: only a plain JSON table is a target to make the column for. */
    public function testOnlyAPlainJsonTableIsATargetToMake(): void
    {
        $table = $this->makeTable();
        foreach (self::STATES as $label => [$mode, $state]) {
            $table = $this->inState($table, $mode, $state);
            $column = CustomColumn::getEloquent('qty', $table);
            $this->assertSame($label === 'json', NumericIndexColumn::isTarget($column), "$label: target to make");
            $this->assertTrue(NumericIndexColumn::isReadable($column), "$label: read");
        }
    }

    protected function tearDown(): void
    {
        // the table is made with DDL, so nothing takes it back: one left in a state of the conversion makes the page of the
        // conversion reachable for every test after this one on the same database
        if ($this->tableName !== null) {
            DB::table('custom_tables')->where('table_name', $this->tableName)->update(['storage_mode' => StorageMode::JSON, 'storage_state' => StorageState::JSON]);
            System::clearCache();
            System::clearRequestSession();
            $table = CustomTable::where('table_name', $this->tableName)->first();
            if ($table !== null) {
                $table->delete();
            }
        }
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }
}
