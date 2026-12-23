<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Search\NumericIndexColumn;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\ViewFilter\ViewFilterBase;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The numeric index column of a number column (column_<suuid>_n, NumericIndexColumn): made with a new
 * search index, never by an update, made and dropped by exment:index-numeric, dropped with the search
 * index, read by the sort, the range filters and the API only where it is there, and the CAST again
 * with `exment.sort_number_cast`.
 *
 * Each test makes its own table (numsort_<random>: qty integer, amount decimal with 2 digits, price
 * currency, memo text, all with the search index, and plain: an integer without it) and deletes it at
 * the end. The schema is changed for real (DDL ends a transaction on MySQL): NOT transactional.
 * MySQL 8.0+ and MariaDB 10.11+ only (SQL Server keeps the CAST: not made there).
 */
class NumericIndexColumnTest extends ApiTestBase
{
    /** @var string|null */
    private $tableName;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        if (\Exment::isSqlServer() || !NumericIndexColumn::engineSupported()) {
            $this->markTestSkipped('MySQL 8.0+ / MariaDB 10.11+ only (SQL Server keeps the CAST)');
        }
        $this->tableName = 'numsort_' . substr(md5(uniqid('', true)), 0, 8);
        $table = CustomTable::create([
            'table_name' => $this->tableName,
            'table_view_name' => $this->tableName,
        ]);
        System::clearRequestSession();
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $class */
        $class = ltrim(getModelName($table, true), '\\');
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$this->tableName => $class]);
        foreach ([
            ['qty', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['amount', ColumnType::DECIMAL, ['index_enabled' => '1', 'decimal_digit' => 2]],
            ['price', ColumnType::CURRENCY, ['index_enabled' => '1', 'decimal_digit' => 2, 'currency_symbol' => 'USD']],
            ['memo', ColumnType::TEXT, ['index_enabled' => '1']],
            ['plain', ColumnType::INTEGER, []],
        ] as [$name, $type, $options]) {
            CustomColumn::create([
                'custom_table_id' => $table->id,
                'column_name' => $name,
                'column_view_name' => $name,
                'column_type' => $type,
                'options' => $options,
            ]);
        }
        System::clearCache();
        System::clearRequestSession();
        // EXMENT_TEST_FORCE_PHYSICAL_ONLY, with the JSON copy or without it: the table reads its typed columns, which are
        // compared and sorted as numbers already; no numeric index column is made for it (NumericIndexColumn skips it)
        if (!TableStorage::fresh($this->table())->isJson()) {
            $this->markTestSkipped('the table is not JSON (EXMENT_TEST_FORCE_PHYSICAL_ONLY): its typed columns are read, no numeric index column');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->tableName)) {
            $table = CustomTable::where('table_name', $this->tableName)->first();
            if (isset($table)) {
                $table->delete();
            }
        }
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        System::clearRequestSession();
        $table = CustomTable::getEloquent($this->tableName);
        $this->assertNotNull($table);
        return $table;
    }

    protected function column(string $name): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $this->table());
        $this->assertNotNull($column, $name);
        return $column;
    }

    protected function dbTable(): string
    {
        return \Exment::wrapTable(getDBTableName($this->table()));
    }

    /** `exm__<table>`.`column_<suuid>` of a column, quoted */
    protected function indexColumn(string $name): string
    {
        return \Exment::wrapColumn(getDBTableName($this->table()) . '.' . $this->column($name)->getIndexColumnName(false));
    }

    /** the expression of the sort before this change */
    protected function castOf(string $name): string
    {
        return $name === 'qty' ? 'CAST(' . $this->indexColumn($name) . ' AS signed)' : 'CAST(' . $this->indexColumn($name) . ' AS decimal(50, 2))';
    }

    /**
     * Save rows as the screens save them.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, int> the ids
     */
    protected function save(array $rows): array
    {
        $ids = [];
        foreach ($rows as $values) {
            $row = $this->table()->getValueModel();
            foreach ($values as $name => $value) {
                $row->setValue($name, $value);
            }
            $row->save();
            $ids[] = intval($row->id);
        }
        return $ids;
    }

    /**
     * Write a value into the JSON of a row without a save (as a plugin, an old import or SQL by hand can).
     *
     * The JSON of the row is written whole (MariaDB has no CAST(... AS JSON)): a number of JSON is
     * written by PHP as PHP writes it (1.0e-5), a text as a text.
     *
     * @param string $json the value as JSON ('"abc"', '12', 'null')
     */
    protected function writeJson(int $id, string $name, string $json): void
    {
        $row = DB::table(getDBTableName($this->table()))->where('id', $id)->first();
        $value = json_decode(strval(data_get($row, 'value') ?? '{}'), true);
        $value = is_array($value) ? $value : [];
        $value[$name] = json_decode($json, true);
        DB::table(getDBTableName($this->table()))->where('id', $id)->update(['value' => strval(json_encode($value))]);
    }

    /**
     * @return array<int, int>
     */
    protected function ids(string $sql): array
    {
        return array_map(function ($row) {
            return intval($row->id);
        }, DB::select($sql));
    }

    /** @return array<int, int> the ids of the rows sorted by the expression, then by id in the same direction */
    protected function sorted(string $expression, string $direction): array
    {
        $direction = $direction === 'desc' ? 'desc' : 'asc';
        return $this->ids("select id from {$this->dbTable()} where deleted_at is null order by $expression $direction, id $direction");
    }

    /** A number as the column holds it, for comparing: no trailing zeros, '-0' as '0'. */
    protected static function number(mixed $value): ?string
    {
        if (is_null($value)) {
            return null;
        }
        $value = strval($value);
        if (strpos($value, '.') !== false) {
            $value = rtrim(rtrim($value, '0'), '.');
        }
        return $value === '-0' ? '0' : $value;
    }

    /** Drop the numeric index column of a column, as a table of before this version has none. */
    protected function withoutNumeric(string $name): void
    {
        NumericIndexColumn::drop($this->column($name));
        System::clearCache();
        $this->assertSame('none', NumericIndexColumn::state($this->column($name)));
    }

    // ---------------------------------------------------------------- made with a new search index

    public function testANewNumberColumnWithTheSearchIndexGetsItsColumnAndIndex(): void
    {
        foreach (['qty' => 0, 'amount' => 8, 'price' => 8] as $name => $scale) {
            $column = $this->column($name);
            $this->assertSame('ready', NumericIndexColumn::state($column), $name);
            $this->assertSame([strtolower(NumericIndexColumn::name($column)), 'deleted_at', 'id'], NumericIndexColumn::indexColumns($column), "$name: the index (column_n, deleted_at, id)");
            $row = DB::selectOne(
                'select data_type as t, numeric_scale as s, extra as e from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?',
                [DB::getTablePrefix() . getDBTableName($this->table()), NumericIndexColumn::name($column)]
            );
            $row = array_change_key_case((array)$row, CASE_LOWER);
            $this->assertSame('decimal', strtolower(strval($row['t'])), $name);
            $this->assertSame($scale, intval($row['s']), $name);
            $this->assertStringContainsStringIgnoringCase('VIRTUAL', strval($row['e']), "$name: VIRTUAL (the backup leaves VIRTUAL generated columns out)");
            $this->assertNotNull($column->column_item);
            $this->assertNotNull($column->column_item->getNumericIndexColumn(), $name);
        }
        foreach (['memo', 'plain'] as $name) {
            $this->assertFalse(NumericIndexColumn::present($this->column($name)), "$name: not a number column with the search index");
        }
    }

    // ---------------------------------------------------------------- the values

    /**
     * Every value the JSON may hold is saved without an error (strict mode), and the column holds the
     * number where the text is a number, else NULL.
     */
    public function testNoValueStopsASaveAndTheColumnHoldsTheNumber(): void
    {
        // strict mode, as MySQL and MariaDB have it by default: a generated column that warns stops the statement
        $mode = strval(DB::selectOne('select @@session.sql_mode as m')->m);
        DB::statement("set session sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
        try {
            $this->assertValuesOfTheColumn();
        } finally {
            DB::statement('set session sql_mode = ?', [$mode]);
        }
    }

    protected function assertValuesOfTheColumn(): void
    {
        // the JSON written => [integer column, decimal column] (null: NULL)
        $cases = [
            '"123"' => ['123', '123'],
            '"-5"' => ['-5', '-5'],
            '"+7"' => ['7', '7'],
            '"1.5"' => ['1', '1.5'],
            '"-0.5"' => ['0', '-0.5'],
            '"0.12345678"' => ['0', '0.12345678'],
            '"1.123456789012"' => ['1', '1.12345679'],
            '"1.0E-5"' => [null, '0.00001'],
            '"1.5E-300"' => [null, '0'],
            '"1e99"' => [null, null],
            '"1.0E+20"' => [null, null],
            '"999999999999999999"' => ['999999999999999999', '999999999999999999'],
            '"9999999999999999999"' => ['9999999999999999999', '9999999999999999999'],
            '"99999999999999999999.999999999"' => ['99999999999999999999', '100000000000000000000'],
            '""' => [null, null],
            '"abc"' => [null, null],
            '"1,000"' => [null, null],
            '" 5"' => [null, null],
            'null' => [null, null],
            '12' => ['12', '12'],
            // a number of JSON: the database writes its text back in its own form (MySQL 0.00001: 0 for an
            // integer, as the CAST read it; MariaDB keeps 1.0e-5: NULL). Either is fine for an integer column.
            '0.00001' => [[null, '0'], '0.00001'],
        ];
        $qty = NumericIndexColumn::name($this->column('qty'));
        $amount = NumericIndexColumn::name($this->column('amount'));
        foreach ($cases as $json => [$integer, $decimal]) {
            // a key such as '12' is an int in a PHP array
            $json = strval($json);
            [$id] = $this->save([['qty' => '1', 'amount' => '1']]);
            // an UPDATE of the JSON (an INSERT is the save above)
            $this->writeJson($id, 'qty', $json);
            $this->writeJson($id, 'amount', $json);
            $row = (array)DB::selectOne("select `$qty` as i, `$amount` as d from {$this->dbTable()} where id = ?", [$id]);
            if (is_array($integer)) {
                $this->assertContains(static::number($row['i']), $integer, "integer column: $json");
            } else {
                $this->assertSame($integer, static::number($row['i']), "integer column: $json");
            }
            $this->assertSame($decimal, static::number($row['d']), "decimal column: $json");
        }
        // a row without the key
        [$id] = $this->save([['memo' => 'no number']]);
        $row = (array)DB::selectOne("select `$qty` as i, `$amount` as d from {$this->dbTable()} where id = ?", [$id]);
        $this->assertNull($row['i']);
        $this->assertNull($row['d']);
    }

    // ---------------------------------------------------------------- the sort

    public function testTheSortReadsTheColumnAndTheSettingBringsTheCastBack(): void
    {
        foreach (['qty', 'amount', 'price'] as $name) {
            $item = $this->column($name)->column_item;
            $this->assertSame(\Exment::wrapColumn(getDBTableName($this->table()) . '.' . NumericIndexColumn::name($this->column($name))), $item->getSortWrapTableColumn(), $name);
        }
        config(['exment.sort_number_cast' => true]);
        foreach (['qty', 'amount', 'price'] as $name) {
            $item = $this->column($name)->column_item;
            $this->assertStringStartsWith('CAST(', $item->getSortWrapTableColumn(), $name);
            $this->assertNull($item->getNumericIndexColumn(), $name);
        }
        config(['exment.sort_number_cast' => false]);
        // a table without it (made before this version): the CAST
        $this->withoutNumeric('qty');
        $this->assertStringStartsWith('CAST(', $this->column('qty')->column_item->getSortWrapTableColumn());
    }

    /**
     * The values a save writes (negatives, zero, the same value twice, the largest of the input, decimals
     * with the digits of the column, no value): the same order as the CAST, both directions.
     */
    public function testTheOrderIsTheOrderOfTheCastForTheValuesASaveWrites(): void
    {
        $ids = $this->save([
            ['qty' => '-100', 'amount' => '-1.25', 'price' => '-1.25'],
            ['qty' => '-5', 'amount' => '0', 'price' => '0'],
            ['qty' => '0', 'amount' => '0.5', 'price' => '0.5'],
            ['qty' => '0', 'amount' => '0.5', 'price' => '0.5'],
            ['qty' => '9', 'amount' => '9.99', 'price' => '9.99'],
            ['qty' => '10', 'amount' => '10.01', 'price' => '10.01'],
            ['qty' => '89', 'amount' => '89', 'price' => '89'],
            ['qty' => '100', 'amount' => '100', 'price' => '100'],
            ['qty' => '1000000000000', 'amount' => '999999999999.99', 'price' => '999999999999.99'],
            ['qty' => '-1000000000000', 'amount' => '-999999999999.99', 'price' => '-999999999999.99'],
            [],
            ['memo' => 'no number'],
        ]);
        foreach (['qty', 'amount', 'price'] as $name) {
            $sort = $this->column($name)->column_item->getSortWrapTableColumn();
            $this->assertStringNotContainsStringIgnoringCase('cast(', $sort, $name);
            foreach (['asc', 'desc'] as $direction) {
                $before = $this->sorted($this->castOf($name), $direction);
                $after = $this->sorted($sort, $direction);
                $this->assertSame($before, $after, "$name $direction");
                $this->assertCount(0, array_diff($ids, $after), "$name $direction");
            }
            // no value (NULL): first ascending, last descending, as with the CAST
            $asc = $this->sorted($sort, 'asc');
            $this->assertSame([$ids[10], $ids[11]], array_slice($asc, 0, 2), "$name: no value first");
            $this->assertSame([$ids[11], $ids[10]], array_slice($this->sorted($sort, 'desc'), -2), "$name: no value last");
        }
        // the numbers in the order of the numbers (9 before 89)
        $this->assertSame([$ids[9], $ids[0], $ids[1], $ids[2], $ids[3], $ids[4], $ids[5], $ids[6], $ids[7], $ids[8]], array_slice($this->sorted($this->column('qty')->column_item->getSortWrapTableColumn(), 'asc'), 2));
    }

    /**
     * 9999999999999999999 (19 digits; not written by a save, the input stops at 13 digits): the CAST
     * AS signed turned it into -8446744073709551617, so the old sort put it before every number
     * ascending. The numeric column holds it as it is: after every number.
     */
    public function testA19DigitValueIsInTheOrderOfTheNumbers(): void
    {
        $ids = $this->save([['qty' => '5'], ['qty' => '100'], ['qty' => '-3'], ['qty' => '1']]);
        $big = $ids[3];
        $this->writeJson($big, 'qty', '"9999999999999999999"');

        $cast = (array)DB::selectOne("select {$this->castOf('qty')} as c from {$this->dbTable()} where id = ?", [$big]);
        $this->assertSame('-8446744073709551617', strval($cast['c']), 'the CAST overflows (the old order)');
        $this->assertSame([$big, $ids[2], $ids[0], $ids[1]], $this->sorted($this->castOf('qty'), 'asc'), 'the old order: the 19 digits first');

        $sort = $this->column('qty')->column_item->getSortWrapTableColumn();
        $this->assertSame([$ids[2], $ids[0], $ids[1], $big], $this->sorted($sort, 'asc'), 'the new order: the order of the numbers');
        $this->assertSame([$big, $ids[1], $ids[0], $ids[2]], $this->sorted($sort, 'desc'));
    }

    /**
     * Text that is not a number (written without a save): the CAST read it as 0 (or its first digits),
     * the numeric column is NULL: placed with the rows without a value. The documented difference.
     */
    public function testTextThatIsNotANumberIsPlacedWithTheRowsWithoutAValue(): void
    {
        $ids = $this->save([['qty' => '-1'], ['qty' => '1'], ['qty' => '2'], []]);
        $this->writeJson($ids[2], 'qty', '"abc"');
        $sort = $this->column('qty')->column_item->getSortWrapTableColumn();
        $this->assertSame([$ids[3], $ids[0], $ids[2], $ids[1]], $this->sorted($this->castOf('qty'), 'asc'), 'before: "abc" as 0, between -1 and 1');
        $this->assertSame([$ids[2], $ids[3], $ids[0], $ids[1]], $this->sorted($sort, 'asc'), 'after: "abc" with the rows without a value');
    }

    // ---------------------------------------------------------------- the range filters

    public function testTheRangeFiltersGiveTheRowsOfTheCast(): void
    {
        $this->save([
            ['qty' => '-100', 'amount' => '-1.25'],
            ['qty' => '0', 'amount' => '0'],
            ['qty' => '9', 'amount' => '9.99'],
            ['qty' => '10', 'amount' => '10'],
            ['qty' => '89', 'amount' => '89.5'],
            ['qty' => '100', 'amount' => '100'],
            [],
        ]);
        $marks = [FilterOption::NUMBER_GT => '>', FilterOption::NUMBER_GTE => '>=', FilterOption::NUMBER_LT => '<', FilterOption::NUMBER_LTE => '<='];
        foreach (['qty' => ['9', '10', '-100', '100'], 'amount' => ['9.99', '10', '0', '89.5']] as $name => $bounds) {
            $item = $this->column($name)->column_item;
            foreach ($marks as $option => $mark) {
                foreach ($bounds as $bound) {
                    $query = getModelName($this->table())::query()->withoutGlobalScopes();
                    ViewFilterBase::make($option, $item)->setFilter($query, $bound);
                    $this->assertStringContainsString(NumericIndexColumn::name($this->column($name)), $query->toSql(), "$name $mark $bound: the numeric column");
                    $this->assertStringNotContainsStringIgnoringCase('cast(', $query->toSql());
                    $after = $query->orderBy('id')->pluck('id')->map(fn ($id) => intval($id))->all();
                    $before = $this->ids("select id from {$this->dbTable()} where {$this->castOf($name)} $mark " . ($name === 'qty' ? intval($bound) : floatval($bound)) . ' order by id');
                    $this->assertSame($before, $after, "$name $mark $bound");
                }
            }
        }
        // the setting of the CAST
        config(['exment.sort_number_cast' => true]);
        $query = getModelName($this->table())::query()->withoutGlobalScopes();
        ViewFilterBase::make(FilterOption::NUMBER_GTE, $this->column('qty')->column_item)->setFilter($query, 10);
        $this->assertStringContainsString('CAST(', $query->toSql());
    }

    // ---------------------------------------------------------------- the API

    /**
     * @return array<int, mixed> the values of the column in the order of the answer
     */
    protected function apiValues(string $query, string $name = 'qty'): array
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(exment_api_urls('api', 'data', $this->tableName) . $query)
            ->assertStatus(200);
        $json = json_decode(strval($response->baseResponse->getContent()), true);
        return array_map(function ($row) use ($name) {
            return data_get($row, 'value.' . $name);
        }, (array)data_get($json, 'data', []));
    }

    /**
     * @return array<int, int> the ids in the order of the answer
     */
    protected function apiIds(string $query): array
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(exment_api_urls('api', 'data', $this->tableName) . $query)
            ->assertStatus(200);
        $json = json_decode(strval($response->baseResponse->getContent()), true);
        return array_map(function ($row) {
            return intval(data_get($row, 'id'));
        }, (array)data_get($json, 'data', []));
    }

    public function testTheApiSortsNumbersAsNumbersWhereTheColumnIsThere(): void
    {
        $ids = $this->save([['qty' => '89'], ['qty' => '9'], ['qty' => '100'], ['qty' => '10'], ['qty' => '10']]);

        $this->assertSame(['9', '10', '10', '89', '100'], array_map('strval', $this->apiValues('?orderby=qty%20asc&count=100')));
        $this->assertSame(['100', '89', '10', '10', '9'], array_map('strval', $this->apiValues('?orderby=qty%20desc&count=100')));
        // the same value: the id in the same direction as the column (desc: the later row first)
        $this->assertSame([$ids[2], $ids[0], $ids[4], $ids[3], $ids[1]], $this->apiIds('?orderby=qty%20desc&count=100'));
        $this->assertSame([$ids[1], $ids[3], $ids[4], $ids[0], $ids[2]], $this->apiIds('?orderby=qty%20asc&count=100'));

        // without the column (a table of before this version): the order of the text, the id ascending, as before
        $this->withoutNumeric('qty');
        $this->assertSame(['10', '10', '100', '89', '9'], array_map('strval', $this->apiValues('?orderby=qty%20asc&count=100')));
        $this->assertSame([$ids[1], $ids[0], $ids[2], $ids[3], $ids[4]], $this->apiIds('?orderby=qty%20desc&count=100'));
    }

    public function testTheApiComparesNumbersAsNumbersWhereTheColumnIsThere(): void
    {
        $this->save([['qty' => '89'], ['qty' => '9'], ['qty' => '100'], ['qty' => '10'], ['qty' => '-5']]);
        $query = function (string $q) {
            $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])
                ->get(exment_api_urls('api', 'data', $this->tableName, 'query-column') . '?count=100&orderby=id&q=' . rawurlencode($q))
                ->assertStatus(200);
            $json = json_decode(strval($response->baseResponse->getContent()), true);
            $values = array_map(fn ($row) => strval(data_get($row, 'value.qty')), (array)data_get($json, 'data', []));
            sort($values, SORT_NUMERIC);
            return $values;
        };
        $this->assertSame(['100'], $query('qty gt 89'));
        $this->assertSame(['89', '100'], $query('qty gte 89'));
        $this->assertSame(['-5', '9', '10'], $query('qty lt 89'));
        $this->assertSame(['-5', '9', '10', '89'], $query('qty lte 89'));
        // eq stays on the text
        $this->assertSame(['10'], $query('qty eq 10'));

        // without the column: the text is compared, as before ('9' > '89')
        $this->withoutNumeric('qty');
        $this->assertSame(['9'], $query('qty gt 89'));
    }

    /**
     * The answer of the API has the values of the data only: neither the index column of a column
     * with the search index (column_<suuid>) nor the numeric index column of a number column
     * (column_<suuid>_n), in the list and in one row.
     */
    public function testTheApiAnswerHasNoNumericIndexColumn(): void
    {
        $ids = $this->save([['qty' => '12', 'amount' => '3.5', 'price' => '100']]);
        $names = [];
        foreach (['qty', 'amount', 'price'] as $name) {
            $this->assertNotNull(NumericIndexColumn::readableName($this->column($name)), $name);
            $names[] = NumericIndexColumn::name($this->column($name));
            $names[] = $this->column($name)->getIndexColumnName(false);
        }
        $hidden = $this->table()->getMakeHiddenArray();
        foreach ($names as $name) {
            $this->assertContains($name, $hidden);
        }

        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $list = json_decode(strval($this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(exment_api_urls('api', 'data', $this->tableName) . '?orderby=qty%20asc&count=100')
            ->assertStatus(200)->baseResponse->getContent()), true);
        $find = json_decode(strval($this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(exment_api_urls('api', 'data', $this->tableName, strval($ids[0])))
            ->assertStatus(200)->baseResponse->getContent()), true);
        foreach (['list' => data_get($list, 'data.0'), 'find' => $find] as $what => $row) {
            $this->assertIsArray($row, $what);
            $this->assertSame('12', strval(data_get($row, 'value.qty')), $what);
            foreach ($names as $name) {
                $this->assertArrayNotHasKey($name, $row, $what);
            }
        }
    }

    // ---------------------------------------------------------------- the command

    public function testTheCommandMakesAndDropsTheColumn(): void
    {
        $this->save([['qty' => '1', 'amount' => '1.5'], ['qty' => '2']]);
        $this->withoutNumeric('qty');
        $this->withoutNumeric('amount');

        // dry run: nothing changed
        $this->assertSame(0, \Artisan::call('exment:index-numeric', ['table' => $this->tableName, '--dry-run' => true]));
        $output = \Artisan::output();
        $this->assertStringContainsString('would make', $output);
        $this->assertStringContainsString('dry run', $output);
        $this->assertSame('none', NumericIndexColumn::state($this->column('qty')));
        $this->assertSame('none', NumericIndexColumn::state($this->column('amount')));

        // one column
        $this->assertSame(0, \Artisan::call('exment:index-numeric', ['table' => $this->tableName, '--column' => ['qty']]));
        $this->assertStringContainsString('created', \Artisan::output());
        $this->assertSame('ready', NumericIndexColumn::state($this->column('qty')));
        $this->assertSame('none', NumericIndexColumn::state($this->column('amount')));
        $this->assertSame([strtolower(NumericIndexColumn::name($this->column('qty'))), 'deleted_at', 'id'], NumericIndexColumn::indexColumns($this->column('qty')));

        // the table: the rest; again: nothing to do
        $this->assertSame(0, \Artisan::call('exment:index-numeric', ['table' => $this->tableName]));
        $this->assertSame('ready', NumericIndexColumn::state($this->column('amount')));
        $this->assertSame(0, \Artisan::call('exment:index-numeric', ['table' => $this->tableName]));
        $output = \Artisan::output();
        $this->assertStringContainsString('exists', $output);
        $this->assertStringNotContainsString('created', $output);

        // read at once
        System::clearRequestSession();
        $this->assertNotNull($this->column('qty')->column_item->getNumericIndexColumn());

        // --drop (dry run first)
        $this->assertSame(0, \Artisan::call('exment:index-numeric', ['table' => $this->tableName, '--drop' => true, '--dry-run' => true]));
        $this->assertSame('ready', NumericIndexColumn::state($this->column('qty')));
        $this->assertSame(0, \Artisan::call('exment:index-numeric', ['table' => $this->tableName, '--drop' => true]));
        foreach (['qty', 'amount', 'price'] as $name) {
            $this->assertSame('none', NumericIndexColumn::state($this->column($name)), $name);
        }
        System::clearRequestSession();
        $this->assertStringStartsWith('CAST(', $this->column('qty')->column_item->getSortWrapTableColumn(), 'the CAST again');
        // the values are untouched
        $this->assertSame(2, DB::table(getDBTableName($this->table()))->whereNotNull('value->qty')->count());
    }

    /**
     * A database that cannot have the column (MySQL 5.7, MariaDB before 10.11): the command refuses with
     * a message and an exit code other than 0, so that a script sees it; nothing is changed.
     */
    public function testTheCommandRefusesOnADatabaseThatCannotHaveIt(): void
    {
        $this->save([['qty' => '1']]);
        $this->withoutNumeric('qty');
        $engine = new \ReflectionProperty(NumericIndexColumn::class, 'engine');
        $engine->setAccessible(true);
        $before = $engine->getValue();
        $engine->setValue(null, false);
        try {
            $this->assertSame(1, \Artisan::call('exment:index-numeric', ['table' => $this->tableName]));
            $this->assertStringContainsString('cannot have them', \Artisan::output());
            $this->assertSame(1, \Artisan::call('exment:index-numeric', ['--all' => true, '--dry-run' => true]));
            $this->assertSame('none', NumericIndexColumn::state($this->column('qty')));
        } finally {
            $engine->setValue(null, $before);
        }
    }

    /** When the index cannot be made, the column added is dropped again: nothing half made is left. */
    public function testAFailedIndexLeavesNoColumn(): void
    {
        $this->withoutNumeric('qty');
        $column = $this->column('qty');
        $prefixed = DB::getTablePrefix() . getDBTableName($this->table());
        // an index of the name the command makes, on another column: the index cannot be made
        DB::statement('alter table `' . $prefixed . '` add index `' . NumericIndexColumn::indexName($column) . '` (`id`)');
        try {
            $this->assertSame(1, \Artisan::call('exment:index-numeric', ['table' => $this->tableName, '--column' => ['qty']]));
            $this->assertStringContainsString('failed', \Artisan::output());
            $this->assertSame('none', NumericIndexColumn::state($this->column('qty')), 'the column added was dropped again');
            $this->assertSame(['id'], NumericIndexColumn::indexColumns($this->column('qty')), 'the index it did not make is untouched');
        } finally {
            DB::statement('alter table `' . $prefixed . '` drop index `' . NumericIndexColumn::indexName($column) . '`');
            System::clearCache();
        }
        // the next run makes it
        $this->assertSame(0, \Artisan::call('exment:index-numeric', ['table' => $this->tableName, '--column' => ['qty']]));
        $this->assertSame('ready', NumericIndexColumn::state($this->column('qty')));
    }

    // ---------------------------------------------------------------- the update makes nothing

    public function testTheUpdateMakesNothing(): void
    {
        // a table of before this version: the search index column, no numeric column
        $this->withoutNumeric('qty');
        $this->assertTrue(hasColumn(getDBTableName($this->table()), $this->column('qty')->getIndexColumnName(false)));

        $this->assertSame(0, \Artisan::call('exment:update', ['--force' => true]), \Artisan::output());
        System::clearCache();
        System::clearRequestSession();
        $this->assertSame('none', NumericIndexColumn::state($this->column('qty')), 'exment:update made no numeric column');
        $this->assertSame('ready', NumericIndexColumn::state($this->column('amount')), 'and dropped none');
        $this->assertTrue(NumericIndexColumn::autoCreates(), 'a new search index makes it again after the update');

        // a search index column made while it is suspended (during an update): no numeric column
        $resume = NumericIndexColumn::suspendAutoCreate();
        try {
            $plain = $this->column('plain');
            $plain->setOption('index_enabled', '1');
            $plain->save();
        } finally {
            $resume();
        }
        $this->assertTrue(hasColumn(getDBTableName($this->table()), $this->column('plain')->getIndexColumnName(false)));
        $this->assertSame('none', NumericIndexColumn::state($this->column('plain')));
    }

    /** A read that makes a missing search index column (getIndexColumnName) makes no numeric column. */
    public function testAReadMakesNoNumericColumn(): void
    {
        $column = $this->column('qty');
        NumericIndexColumn::drop($column);
        \Schema::dropIndexColumn(getDBTableName($this->table()), $column->getIndexColumnName(false), 'index_' . $column->getIndexColumnName(false));
        System::clearCache();
        System::clearRequestSession();
        $this->assertFalse(hasColumn(getDBTableName($this->table()), $this->column('qty')->getIndexColumnName(false)));

        // the read makes the search index column again (as before), not the numeric column
        $this->column('qty')->getIndexColumnName();
        System::clearCache();
        $this->assertTrue(hasColumn(getDBTableName($this->table()), $this->column('qty')->getIndexColumnName(false)));
        $this->assertSame('none', NumericIndexColumn::state($this->column('qty')));
    }

    // ---------------------------------------------------------------- the life of the column

    public function testTheSearchIndexOffOrTheColumnDeletedDropsIt(): void
    {
        $qty = $this->column('qty');
        $qty->setOption('index_enabled', '0');
        $qty->save();
        System::clearCache();
        $this->assertSame('none', NumericIndexColumn::state($this->column('qty')));
        $this->assertSame([], NumericIndexColumn::indexColumns($this->column('qty')));
        $this->assertFalse(hasColumn(getDBTableName($this->table()), $this->column('qty')->getIndexColumnName(false)));

        // on again: a new search index, with its numeric column
        $qty = $this->column('qty');
        $qty->setOption('index_enabled', '1');
        $qty->save();
        System::clearCache();
        $this->assertSame('ready', NumericIndexColumn::state($this->column('qty')));

        // the column deleted
        $amount = $this->column('amount');
        $name = NumericIndexColumn::name($amount);
        $prefixed = DB::getTablePrefix() . getDBTableName($this->table());
        $amount->delete();
        System::clearCache();
        $this->assertNull(DB::selectOne('select 1 as e from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?', [$prefixed, $name]));
    }

    public function testTheTypeOfTheColumnChanged(): void
    {
        // decimal -> integer: made again for the integer
        $amount = $this->column('amount');
        $amount->column_type = ColumnType::INTEGER;
        $amount->save();
        System::clearCache();
        $this->assertSame('ready', NumericIndexColumn::state($this->column('amount')));
        $row = (array)DB::selectOne(
            'select numeric_scale as s from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?',
            [DB::getTablePrefix() . getDBTableName($this->table()), NumericIndexColumn::name($this->column('amount'))]
        );
        $this->assertSame(0, intval(array_change_key_case($row, CASE_LOWER)['s']));

        // integer -> text: dropped (the search index column stays)
        $qty = $this->column('qty');
        $qty->column_type = ColumnType::TEXT;
        $qty->save();
        System::clearCache();
        $this->assertSame('none', NumericIndexColumn::state($this->column('qty')));
        $this->assertTrue(hasColumn(getDBTableName($this->table()), $this->column('qty')->getIndexColumnName(false)));

        // text -> integer: nothing made (only a new search index makes it)
        $memo = $this->column('memo');
        $memo->column_type = ColumnType::INTEGER;
        $memo->save();
        System::clearCache();
        $this->assertSame('none', NumericIndexColumn::state($this->column('memo')));
        $this->assertStringStartsWith('CAST(', $this->column('memo')->column_item->getSortWrapTableColumn());
    }

    // ---------------------------------------------------------------- copy, template, backup

    public function testACopyMakesItsOwnAndTheTemplateCarriesNone(): void
    {
        $copyName = $this->tableName . 'c';
        try {
            $this->table()->copyTable(['table_name' => $copyName, 'table_view_name' => $copyName]);
            System::clearCache();
            System::clearRequestSession();
            $copy = CustomTable::getEloquent($copyName);
            $this->assertNotNull($copy);
            $copied = CustomColumn::getEloquent('qty', $copy);
            $this->assertNotSame($this->column('qty')->suuid, $copied->suuid);
            $this->assertSame('ready', NumericIndexColumn::state($copied), 'the copy: a new search index, with its numeric column');
            $this->assertStringNotContainsString('_n"', strval(json_encode($copied->options)));
        } finally {
            $copy = CustomTable::where('table_name', $copyName)->first();
            if (isset($copy)) {
                $copy->delete();
            }
        }

        // what the template export writes for the table (TemplateExporter::setTemplateTable)
        $json = strval(json_encode($this->table()->load('custom_columns')->getTemplateExportItems(false)));
        $this->assertStringContainsString('"qty"', $json);
        $this->assertDoesNotMatchRegularExpression('/column_[0-9a-z]{20}_n/u', $json, 'the template has the settings of the columns only');
    }

    /**
     * The backup writes the data of a value table without its VIRTUAL generated columns (the search
     * index columns, and the numeric ones), and a restore loads the stored columns only: the numeric
     * column is computed again from the JSON. Checked on a copy of the table (CREATE TABLE ... LIKE:
     * the generated columns and their indexes too), so the data of the site is not touched.
     */
    public function testABackupOfATableWithTheColumnRestores(): void
    {
        $this->save([['qty' => '89', 'amount' => '1.5'], ['qty' => '9'], []]);
        $source = DB::getTablePrefix() . getDBTableName($this->table());
        $copy = 'exm__zznumsort' . substr(md5(uniqid('', true)), 0, 8);
        $dir = storage_path('app/numsort_backup_' . substr(md5(uniqid('', true)), 0, 8));
        \File::ensureDirectoryExists($dir);
        DB::statement("create table `$copy` like `$source`");
        try {
            DB::statement("insert into `$copy` (id, suuid, value, created_at, updated_at) select id, suuid, value, created_at, updated_at from `$source`");
            $qty = NumericIndexColumn::name($this->column('qty'));
            $this->assertNotNull(DB::selectOne("select 1 as e from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?", [$copy, $qty]));

            // the backup of the table: the tsv has no generated column
            $connection = DB::connection();
            $backup = new \ReflectionMethod($connection, 'backupTable');
            $this->assertSame(3, $backup->invoke($connection, $dir, $copy));
            $header = str_getcsv(strval(strtok(\File::get($dir . '/' . $copy . '.tsv'), "\n")), "\t", '"', '\\');
            $this->assertContains('value', $header);
            $this->assertNotContains(strtolower($qty), $header);
            $this->assertNotContains(strtolower($this->column('qty')->getIndexColumnName(false)), $header);

            // the table definition: the numeric column is left out of the stored columns
            $create = (array)DB::selectOne("show create table `$copy`");
            $def = $dir . '/def.sql';
            \File::put($def, array_values($create)[1] . ";\n");
            $definition = new \ReflectionMethod($connection, 'definitionColumns');
            $columns = $definition->invoke($connection, $def, $copy);
            $this->assertContains('value', $columns);
            $this->assertNotContains(strtolower($qty), $columns);

            // the restore of the rows: the stored columns only, the numeric column computed again
            $rows = DB::table($copy)->orderBy('id')->get(['id', 'suuid', 'value', 'created_at', 'updated_at'])->map(fn ($row) => (array)$row)->all();
            DB::table($copy)->truncate();
            $restored = false;
            try {
                if ($connection instanceof \Exceedone\Exment\Database\MySqlConnection) {
                    $connection->importTsv($dir);
                }
                $restored = DB::table($copy)->count() === 3;
            } catch (\Throwable $ex) {
                // LOAD DATA LOCAL INFILE is off on this server: the same rows inserted
            }
            if (!$restored) {
                DB::table($copy)->truncate();
                DB::table($copy)->insert($rows);
            }
            $values = DB::table($copy)->orderBy('id')->pluck($qty)->map(fn ($v) => static::number($v))->all();
            $this->assertSame(['89', '9', null], $values);
            $this->assertSame(
                DB::table($copy)->orderBy($qty)->orderBy('id')->pluck('id')->map(fn ($id) => intval($id))->all(),
                $this->sorted($this->column('qty')->column_item->getSortWrapTableColumn(), 'asc')
            );
        } finally {
            DB::statement("drop table if exists `$copy`");
            \File::deleteDirectory($dir);
            System::clearCache();
        }
    }
}
