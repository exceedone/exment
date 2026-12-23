<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\FilterSearchType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\ColumnQueryKey;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Dashboard\ColumnOptions;
use Exceedone\Exment\Services\Dashboard\FilterValue;
use Exceedone\Exment\Services\PublicFormService;
use Exceedone\Exment\Services\Search\SearchService;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Values are compared with a column in the type of the column, on the three kinds of tables: JSON ('json'), typed
 * columns with the JSON copy ('copy', a converted table) and typed columns only ('only', a new table of 8.0). "10A" is
 * not the number 10, "abc" is not 0, "x" is no date, and 12.5 is found in a column holding 12.50000000.
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh.
 */
class StorageTypedComparisonTest extends ApiTestBase
{
    use TablesOfEveryStorage;

    /** [code, num, amount, day, moment, at, flag, name] */
    private const ROWS = [
        ['10', '10', '12.5', '2026-02-28', '2026-02-28 00:00:00', '00:00:00', '1', 'ten'],
        ['0', '0', '0', '2026-03-01', '2026-03-01 09:30:00', '09:30:00', '0', 'zero'],
        ['1', '1', '50', '2026-12-31', '2026-12-31 23:59:59', '23:59:59', '1', 'one'],
        ['1000', '-3', '-2.25', '2026-01-15', '2026-01-15 12:00:00', '12:00:00', '0', 'thousand'],
        [null, null, null, null, null, null, '0', 'empty'],
    ];
    private const NAMES = ['code', 'num', 'amount', 'day', 'moment', 'at', 'flag', 'name'];

    /** @var array<int, int> id => row index */
    private array $rowOf = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    private function filled(string $kind): CustomTable
    {
        $index = ['index_enabled' => '1'];
        $table = $this->makeTable($kind, 'hyb_tcm_', [
            ['code', ColumnType::INTEGER, $index],
            ['num', ColumnType::INTEGER, $index],
            ['amount', ColumnType::DECIMAL, $index + ['decimal_digit' => '2']],
            ['day', ColumnType::DATE, $index],
            ['moment', ColumnType::DATETIME, $index],
            ['at', ColumnType::TIME, $index],
            ['flag', ColumnType::YESNO, $index],
            ['name', ColumnType::TEXT, $index],
        ]);
        $this->rowOf = [];
        foreach (self::ROWS as $k => $row) {
            $model = $table->getValueModel();
            foreach (self::NAMES as $i => $name) {
                if ($row[$i] !== null) {
                    $model->setValue($name, $row[$i]);
                }
            }
            $model->save();
            $this->rowOf[intval($model->id)] = $k;
        }
        return $this->fresh($table->table_name);
    }

    /**
     * @param mixed $query
     * @return array<int, int> row indexes
     */
    private function rows($query): array
    {
        return $this->indexes($query->pluck('id')->all());
    }

    /**
     * @param array<mixed> $ids
     * @return array<int, int>
     */
    private function indexes(array $ids): array
    {
        $rows = array_map(function ($id) {
            return $this->rowOf[intval($id)];
        }, array_values($ids));
        sort($rows);
        return $rows;
    }

    // ------------------------------------------------------------------ the unique check

    #[DataProvider('kinds')]
    public function testTheUniqueCheckComparesTheValue(string $kind): void
    {
        $table = $this->filled($kind);
        foreach (['code', 'amount', 'day', 'moment', 'at'] as $name) {
            $this->column($table, $name)->setOption('unique', '1')->save();
        }
        $table = $this->fresh($table->table_name);
        $wrong = [];
        $check = function (string $name, string $value, bool $expected) use ($table, &$wrong) {
            try {
                $found = array_keys($table->validatorUniques(['value.' . $name => $value]));
            } catch (\Throwable $ex) {
                $found = [mb_substr($ex->getMessage(), 0, 120)];
            }
            if ($found !== ($expected ? [$name] : [])) {
                $wrong[] = "$name $value: " . json_encode($found);
            }
        };
        $check('code', '10', true);
        $check('code', '11', false);
        $check('code', '10A', false);
        $check('code', 'abc', false);
        $check('code', '2,000', false);
        // 1,000 is saved as 1000
        $check('code', '1,000', true);
        $check('amount', '12.5', true);
        $check('amount', '12.51', false);
        $check('day', '2026-02-28', true);
        $check('day', 'abc', false);
        $check('moment', 'abc', false);
        $check('at', 'abc', false);
        $this->assertSame([], $wrong, implode("\n", $wrong));

        // a value the rules of the column refuse: an error of the value, not of the server
        $errors = $table->validateValue(['day' => 'abc'], null, ['asApi' => true]);
        $this->assertNotEmpty($errors);
    }

    // ------------------------------------------------------------------ the API

    /** @return array{0: int, 1: mixed} status, body */
    private function api(CustomTable $table, string $path, string $query): array
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(exment_api_urls('api', 'data', $table->table_name, $path) . '?' . $query);
        return [$response->baseResponse->getStatusCode(), json_decode(strval($response->baseResponse->getContent()), true)];
    }

    #[DataProvider('kinds')]
    public function testTheApiQueryColumnFindsTheValueOnly(string $kind): void
    {
        $table = $this->filled($kind);
        $filled = [0, 1, 2, 3];
        $cases = [
            'code eq 10' => [0], 'code eq 10A' => [], 'code eq abc' => [], 'code ne 10' => [1, 2, 3], 'code ne abc' => $filled, 'code ne 10A' => $filled,
            'num gt 0' => [0, 2], 'num gte 1' => [0, 2], 'num lt 0' => [3],
            'amount eq 12.5' => [0], 'amount eq 12.5A' => [], 'amount like 12.5' => [0], 'amount like 12%' => [0], 'amount like %50%' => [2], 'amount like %00%' => [],
            'code like 10%' => [0, 3], 'code like 10' => [0], 'code like 1' => [2],
            'day eq 2026-02-28' => [0], 'day eq abc' => [], 'day ne abc' => $filled, 'day eq 2026-02-30' => [], 'day gte 2026-03-01' => [1, 2],
            'day lte 2026-02-31' => [0, 3], 'day gt 2026-02-31' => [1, 2], 'day like 2026-0%' => [0, 1, 3], 'day like x%' => [],
            'moment eq abc' => [], 'moment eq 2026-03-01 09:30:00' => [1], 'moment like 2026-03%' => [1], 'moment gt 2026-03-01 09:30:00' => [2],
            'at eq 0' => [], 'at eq x' => [], 'at ne 0' => $filled, 'at eq 00:00:00' => [0], 'at like 09%' => [1],
            'flag eq 1' => [0, 2], 'flag eq 0' => [1, 3, 4], 'flag eq x' => [], 'flag ne x' => [0, 1, 2, 3, 4],
            'name eq ten' => [0], 'name eq 0' => [],
        ];
        $wrong = [];
        foreach ($cases as $q => $expected) {
            [$status, $body] = $this->api($table, 'query-column', 'count=100&orderby=id&q=' . rawurlencode($q));
            $found = $status === 200 ? $this->indexes(array_map(fn ($row) => data_get($row, 'id'), (array)data_get($body, 'data', []))) : $status;
            if ($found !== $expected) {
                $wrong[] = "$q: " . json_encode($found) . ', expected ' . json_encode($expected);
            }
        }
        // no value of the type: nothing on a typed column (the text of a JSON table has an order of its own)
        foreach (['code gt abc', 'code lt abc', 'day gt abc', 'day lt abc', 'moment lte x'] as $q) {
            [$status, $body] = $this->api($table, 'query-column', 'count=100&q=' . rawurlencode($q));
            if ($status !== 200 || ($kind === 'only' && data_get($body, 'data') !== [])) {
                $wrong[] = "$q: $status " . json_encode(data_get($body, 'data'));
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /** a year, a month or the beginning of a time in < <= > >= and "between": the place of the text, as 7.3 */
    #[DataProvider('kinds')]
    public function testTheBeginningOfADateHasItsPlaceInTheOrder(string $kind): void
    {
        $table = $this->filled($kind);
        $marks = ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'eq' => '=', 'ne' => '<>'];
        $words = ['day' => ['2026', '2026-', '2026-1', '2026-03', '2026-12', '2026-12-3', '2026-02-28', '2027', '2025-12'],
            'moment' => ['2026', '2026-03', '2026-12', '2026-03-01', '2026-02-28', '2026-03-01 0', '2026-03-01 1', '2026-12-31 23:5', '2026-03-01 09:30', '2026-03-01 09:30:00'],
            'at' => ['0', '1', '12', '12:', '09:3', '09:30', '23:59:59', '2']];
        $wrong = [];
        foreach ($words as $name => $list) {
            $texts = array_filter(array_column(self::ROWS, intval(array_search($name, self::NAMES, true))), fn ($text) => !is_null($text));
            $key = ColumnQueryKey::index($this->column($table, $name))->expression();
            foreach ($list as $word) {
                foreach ($marks as $op => $mark) {
                    // equal by value on a typed column: a day is its 00:00:00, 09:30 is 09:30:00
                    if (in_array($op, ['eq', 'ne'], true) && in_array("$name $word", ['moment 2026-02-28', 'moment 2026-03-01 09:30', 'at 09:30'], true)) {
                        continue;
                    }
                    $expected = array_keys(array_filter($texts, function (string $text) use ($op, $word): bool {
                        $order = strcmp($text, $word);
                        return ['gt' => $order > 0, 'gte' => $order >= 0, 'lt' => $order < 0, 'lte' => $order <= 0, 'eq' => $order === 0, 'ne' => $order !== 0][$op];
                    }));
                    $found = $this->rows($table->getValueQuery()->where($key, $mark, $word));
                    if ($found !== $expected) {
                        $wrong[] = "$name $mark '$word': " . json_encode($found) . ', expected ' . json_encode($expected);
                    }
                }
                foreach ($list as $to) {
                    $expected = array_keys(array_filter($texts, fn (string $text) => strcmp($text, $word) >= 0 && strcmp($text, $to) <= 0));
                    $found = $this->rows($table->getValueQuery()->whereBetween($key, [$word, $to]));
                    if ($found !== $expected) {
                        $wrong[] = "$name between '$word' and '$to': " . json_encode($found) . ', expected ' . json_encode($expected);
                    }
                }
            }
        }
        foreach (['day gte 2026-03' => [1, 2], 'day lt 2026-03' => [0, 3], 'day lte 2026' => [], 'day eq 2026-12' => [], 'moment gte 2026-12' => [2], 'moment lt 2026-03-01 1' => [0, 1, 3], 'at gte 12' => [2, 3]] as $q => $expected) {
            [$status, $body] = $this->api($table, 'query-column', 'count=100&q=' . rawurlencode($q));
            $found = $status === 200 ? $this->indexes(array_map(fn ($row) => data_get($row, 'id'), (array)data_get($body, 'data', []))) : $status;
            if ($found !== $expected) {
                $wrong[] = "$q: " . json_encode($found) . ', expected ' . json_encode($expected);
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    #[DataProvider('kinds')]
    public function testTheApiListsTheValuesAsText(string $kind): void
    {
        $table = $this->filled($kind);
        foreach ([['amount', '12', ['12.5']], ['amount', '5', ['50']], ['code', '10', ['10', '1000']], ['flag', '1', ['1']], ['day', '2026-02', ['2026-02-28']]] as [$name, $q, $expected]) {
            [$status, $body] = $this->api($table, "column/$name", 'query=' . rawurlencode($q));
            $this->assertSame(200, $status);
            $body = array_values((array)$body);
            sort($body, SORT_STRING);
            $this->assertSame($expected, $body, "$name: $q");
        }
    }

    // ------------------------------------------------------------------ the public form

    /** a public form: the unique check of a submission, the choices of the view of a column, and the values listed */
    #[DataProvider('kinds')]
    public function testAPublicFormComparesTheValue(string $kind): void
    {
        $target = $this->filled($kind);
        // the choices: the rows of an amount of 12.5
        $view = CustomView::create(['custom_table_id' => $target->id, 'view_view_name' => 'tcm', 'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT]);
        CustomViewFilter::create([
            'custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $target->id,
            'view_column_target_id' => $this->column($target, 'amount')->id, 'view_filter_condition' => FilterOption::EQ, 'view_filter_condition_value_text' => '12.5',
        ]);
        $table = $this->makeTable($kind, 'hyb_tcp_', [
            ['number', ColumnType::INTEGER, ['index_enabled' => '1', 'unique' => '1']],
            ['price', ColumnType::DECIMAL, ['index_enabled' => '1', 'decimal_digit' => '2']],
            ['ref', ColumnType::SELECT_TABLE, ['index_enabled' => '1', 'select_target_table_name' => $target->table_name, 'select_target_view' => strval($view->id)]],
        ]);
        $this->column($table, 'ref')->setOption('select_target_view', strval($view->id))->save();
        $table = $this->fresh($table->table_name);
        $form = PublicFormService::ensure($table, 'tcm' . $table->id, ['number', 'price', 'ref']);
        $table->getValueModel()->setValue(['number' => '1', 'price' => '12.5'])->save();
        $this->fresh($table->table_name);
        \Auth::guard('admin')->logout();

        // the unique check of a submission, by the value
        $refused = function (string $number) use ($form): bool {
            $response = $this->post($form->getUrl() . '/create', ['value' => ['number' => $number, 'price' => '3.5']]);
            return $response->baseResponse->isRedirect() && str_contains(strval(json_encode(session('errors'))), 'value.number');
        };
        $this->assertTrue($refused('1'), 'the number of the row');
        $this->assertFalse($refused('1000'), 'another number');
        $this->assertFalse($refused('10'), 'another number');

        $url = "publicformapi/{$form->uuid}/data/{$target->table_name}";
        // the form offers the rows of the view of the column: the one of 12.5
        foreach ($this->rowOf as $id => $k) {
            $this->assertSame($k === 0 ? 200 : 403, $this->get("$url/$id")->baseResponse->getStatusCode(), "row $k");
        }
        // (the values of a column are listed by the same code as in the API: testTheApiListsTheValuesAsText)
        $html = strval($this->get($form->getUrl())->assertStatus(200)->baseResponse->getContent());
        $this->assertStringNotContainsString('.50000000', $html);
    }

    // ------------------------------------------------------------------ the services

    #[DataProvider('kinds')]
    public function testTheServicesFindTheValueOnly(string $kind): void
    {
        $table = $this->filled($kind);
        $search = function (string $name, string $value) use ($table): array {
            $service = new SearchService($table);
            $service->where($this->column($table, $name), $value);
            return $this->indexes($service->query()->get()->pluck('id')->all());
        };
        $this->assertSame([0], $search('code', '10'));
        $this->assertSame([], $search('code', '10A'));
        $this->assertSame([], $search('day', 'x'));
        // the filter of a plugin that reads its values from the url (the list of ExmentPM): the key of the column
        // with its table, one value or a list
        $plugin = function (string $name, $value) use ($table): array {
            $key = getDBTableName($table) . '.' . $this->column($table, $name)->getQueryKey();
            $query = $table->getValueQuery();
            is_array($value) ? $query->whereIn($key, $value) : $query->where($key, $value);
            return $this->rows($query);
        };
        $this->assertSame([], $plugin('code', '10A'));
        $this->assertSame([], $plugin('flag', 'x'));
        $this->assertSame([], $plugin('day', 'x'));
        $this->assertSame([0], $plugin('code', ['10', 'abc']));
        $this->assertSame([], $plugin('day', ['x', '']));

        // the dashboard: its options and its filter
        $options = ColumnOptions::distinct($table, $this->column($table, 'amount'))['options'];
        $this->assertSame(['-2.25', '0', '12.5', '50'], array_column($options, 'id'));
        $this->assertSame(['-2.25', '0', '12.5', '50'], array_column($options, 'name'));
        foreach (['amount' => [[['12.5'], [0]], [['12.5', '50'], [0, 2]], [['x'], []], [['x', '50'], [2]]], 'day' => [[['2026-02-30'], []], [['x', '2026-02-28'], [0]]]] as $name => $cases) {
            foreach ($cases as [$in, $expected]) {
                $column = $this->column($table, $name);
                $query = $table->getValueQuery();
                FilterValue::apply($query, $column, ['in' => $in]);
                $this->assertSame($expected, $this->rows($query), "$name in " . json_encode($in));
                $query = $table->getValueQuery();
                FilterValue::applyExpr($query, FilterValue::columnExpr($column), ['in' => $in], FilterValue::kind($column), $column);
                $this->assertSame($expected, $this->rows($query), "expression: $name in " . json_encode($in));
            }
        }
    }

    // ------------------------------------------------------------------ a reference to one record

    /** the id of a reference is found by its text only ("01" is not 1), in the API and in a filter of a view */
    #[DataProvider('kinds')]
    public function testAReferenceIsFoundByItsIdOnly(string $kind): void
    {
        [$table, $ids] = $this->references($kind);
        [$one, $ten] = [$ids[0], $ids[9]];
        $this->rowOf = [];
        foreach ([$one, $ten, null] as $k => $id) {
            $model = $table->getValueModel();
            $model->setValue(['title' => 'a'] + ($id === null ? [] : ['ref' => $id, 'person' => $k === 0 ? '1' : '10', 'team' => $k === 0 ? '1' : '2']))->save();
            $this->rowOf[intval($model->id)] = $k;
        }
        $table = $this->fresh($table->table_name);
        $wrong = [];
        foreach (['ref' => [$one, $ten], 'person' => ['1', '10'], 'team' => ['1', '2']] as $name => [$first, $second]) {
            foreach ([[$first, [0], [1]], [$second, [1], [0]], ["0$first", [], [0, 1]], ["00$second", [], [0, 1]], ["$first.0", [], [0, 1]], ["$first,$second", [], [0, 1]], ['x', [], [0, 1]]] as [$word, $equal, $not]) {
                foreach (['eq' => $equal, 'ne' => $not] as $op => $expected) {
                    [$status, $body] = $this->api($table, 'query-column', 'count=100&q=' . rawurlencode("$name $op " . str_replace(',', ' ', $word)));
                    $found = $status === 200 ? $this->indexes(array_map(fn ($row) => data_get($row, 'id'), (array)data_get($body, 'data', []))) : $status;
                    if ($found !== $expected) {
                        $wrong[] = "$name $op $word: " . json_encode($found) . ', expected ' . json_encode($expected);
                    }
                }
                foreach ([FilterOption::SELECT_EXISTS => $equal, FilterOption::SELECT_NOT_EXISTS => $not] as $option => $expected) {
                    $query = $table->getValueQuery();
                    $filter = \Exceedone\Exment\Services\ViewFilter\ViewFilterBase::make($option, $this->column($table, $name)->column_item);
                    $this->assertNotNull($filter);
                    /** @phpstan-ignore argument.type (a view gives the query of the model) */
                    $filter->setFilter($query, [$word]);
                    if (($found = $this->rows($query)) !== $expected) {
                        $wrong[] = "$name filter $option $word: " . json_encode($found) . ', expected ' . json_encode($expected);
                    }
                }
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /** several ids in one text are refused for a typed column of one reference, with its name; a value that is there already stays; a JSON table takes them as before */
    #[DataProvider('kinds')]
    public function testSeveralIdsAreRefusedForOneReference(string $kind): void
    {
        [$table, $ids] = $this->references($kind);
        $two = $ids[0] . ',' . $ids[1];
        $url = exment_api_urls('api', 'data', $table->table_name);
        $headers = ['Authorization' => 'Bearer ' . $this->getAdminAccessToken([ApiScope::VALUE_WRITE])];
        $db = getDBTableName($table);
        foreach (['ref' => $two, 'person' => '1,2', 'team' => '1,2'] as $name => $value) {
            $response = $this->withHeaders($headers)->postJson($url, ['value' => ['title' => 'a', $name => $value]]);
            if ($kind === 'json') {
                $response->assertStatus(201);
                continue;
            }
            $this->assertSame(400, $response->baseResponse->getStatusCode(), $name);
            $body = strval($response->baseResponse->getContent());
            $message = strval(json_encode(json_decode($body, true)['errors'] ?? null, JSON_UNESCAPED_UNICODE));
            $this->assertStringContainsString($value, $message);
            $this->assertStringContainsString("$name", $message);
        }
        $this->assertSame($kind === 'json' ? 3 : 0, DB::table($db)->count());
        // one id, one id in a list, several in a column that takes several
        foreach ([['ref' => $ids[0]], ['ref' => $ids[0] . ','], ['many' => $two], ['many' => [$ids[0], $ids[1]]]] as $value) {
            $this->withHeaders($headers)->postJson($url, ['value' => ['title' => 'a'] + $value])->assertStatus(201);
        }

        $import = function (string $value) use ($table): bool {
            $table = $this->fresh($table->table_name);
            $result = (new \Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction(['custom_table' => $table]))->import([$table->table_name => [['id', 'value.title', 'value.ref'], ['ID', 't', 'r'], ['', 'b', $value]]]);
            return is_array($result) && ($result['result'] ?? false) === true;
        };
        $this->assertTrue($import($ids[0]));
        // an import has always refused it ("enter an integer"), on every kind of table
        $this->assertFalse($import($two));

        // stored before (an earlier version, a plugin): the record is saved with its value unchanged, not with another list
        $model = $this->fresh($table->table_name)->getValueModel();
        $model->setValue(['title' => 'old', 'ref' => $two])->save();
        $put = fn (array $value) => $this->withHeaders($headers)->putJson("$url/{$model->id}", ['value' => $value])->baseResponse->getStatusCode();
        $this->assertSame(200, $put(['title' => 'new']));
        $this->assertSame(200, $put(['title' => 'newer', 'ref' => $two]));
        if ($kind !== 'json') {
            $this->assertSame(400, $put(['ref' => $ids[1] . ',' . $ids[2]]));
        }
        $value = $this->fresh($table->table_name)->getValueModel($model->id)->value;
        $this->assertSame(['newer', $two], [$value['title'], $value['ref']]);
        $this->assertSame(200, $put(['ref' => $ids[2]]));
    }

    /** @return array{0: CustomTable, 1: array<int, string>} a table with references, and the ids of the 12 rows they can refer to */
    private function references(string $kind): array
    {
        $target = $this->makeTable($kind, 'hyb_tct_', [['title', ColumnType::TEXT, ['index_enabled' => '1']]]);
        $ids = [];
        for ($i = 0; $i < 12; $i++) {
            $model = $target->getValueModel();
            $model->setValue(['title' => "name $i"])->save();
            $ids[] = strval($model->id);
        }
        $index = ['index_enabled' => '1'];
        $table = $this->makeTable($kind, 'hyb_tcf_', [
            ['title', ColumnType::TEXT, []],
            ['ref', ColumnType::SELECT_TABLE, $index + ['select_target_table_name' => $target->table_name]],
            ['many', ColumnType::SELECT_TABLE, $index + ['select_target_table_name' => $target->table_name, 'multiple_enabled' => '1']],
            ['person', ColumnType::USER, $index],
            ['team', ColumnType::ORGANIZATION, $index],
        ]);
        return [$table, $ids];
    }

    // ------------------------------------------------------------------ the search by words

    /** the search box: a word finds the records with a value whose text begins with it, or has it in it */
    #[DataProvider('kinds')]
    public function testAWordFindsTheTextOfTheValue(string $kind): void
    {
        $texts = [
            ['int' => '12', 'dec' => '1000', 'day' => '2026-12-22', 'moment' => '2026-12-22 10:20:30', 'at' => '10:20:30'],
            ['int' => '120', 'dec' => '12.5', 'day' => '2026-12-02', 'moment' => '2026-12-02 00:00:00', 'at' => '00:00:00'],
            ['int' => '-5', 'dec' => '-5.25', 'day' => '2026-02-28', 'moment' => '2027-01-01 23:59:59', 'at' => '23:59:59'],
            ['int' => '0', 'dec' => '0.5', 'day' => '1999-12-31', 'moment' => '1999-12-31 01:00:00', 'at' => '09:05:00'],
            ['int' => '1000000', 'dec' => '50', 'day' => '2031-10-10', 'moment' => '2031-10-10 19:00:00', 'at' => '19:00:00'],
            [],
        ];
        $words = ['12', '12.5', '12.', '2026-12', '2026-12-2', '2026', '1,000', '１２', '-5', '0', '00', '5', '50', '10:2', '2026-12-22 1', '1 2', '東京', 'abc', '1', '-', '2031-10-10', '_', '%', '1_', '2%2'];
        $options = ['index_enabled' => '1', 'freeword_search' => '1'];
        $types = ['int' => ColumnType::INTEGER, 'dec' => ColumnType::DECIMAL, 'day' => ColumnType::DATE, 'moment' => ColumnType::DATETIME, 'at' => ColumnType::TIME];
        $wrong = [];
        foreach ($types as $name => $type) {
            $table = $this->makeTable($kind, 'hyb_tcw_', [[$name, $type, $options], ['memo', ColumnType::TEXT, []]]);
            $this->rowOf = [];
            foreach ($texts as $k => $row) {
                $model = $table->getValueModel();
                $model->setValue(['memo' => 'x'] + (isset($row[$name]) ? [$name => $row[$name]] : []))->save();
                $this->rowOf[intval($model->id)] = $k;
            }
            foreach ([FilterSearchType::FORWARD, FilterSearchType::ALL] as $search) {
                System::filter_search_type($search);
                $table = $this->fresh($table->table_name);
                foreach ($words as $word) {
                    $pattern = '/^' . ($search == FilterSearchType::ALL ? '.*' : '') . strtr(preg_quote($word, '/'), ['%' => '.*', '_' => '.']) . '/u';
                    $expected = array_keys(array_filter($texts, fn (array $row) => isset($row[$name]) && preg_match($pattern, $row[$name]) === 1));
                    $query = $table->getValueQuery();
                    $table->getValueModel()->setSearchQueryOrWhere($query, $word, []);
                    $found = ['list' => $this->rows($query), 'search' => $this->indexes($table->searchValue($word, ['maxCount' => 100])->pluck('id')->all())];
                    foreach ($found as $where => $rows) {
                        if ($rows !== $expected) {
                            $wrong[] = "$name '$word' ($where, search type $search): " . json_encode($rows) . ', expected ' . json_encode($expected);
                        }
                    }
                }
            }
        }
        System::filter_search_type(FilterSearchType::FORWARD);
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /** the search box on yes/no, on two values with labels of their own, and on references: the rows a JSON table gives */
    #[DataProvider('kinds')]
    public function testAWordFindsYesNoAndReferencesAsAJsonTable(string $kind): void
    {
        $found = [];
        foreach (array_unique(['json', $kind]) as $k) {
            $target = $this->makeTable($k, 'hyb_tct_', [['title', ColumnType::TEXT, ['index_enabled' => '1', 'use_label_flg' => '1']]]);
            $refs = [];
            for ($i = 0; $i < 12; $i++) {
                $model = $target->getValueModel();
                $model->setValue(['title' => "name $i"])->save();
                $refs[] = strval($model->id);
            }
            $options = ['index_enabled' => '1', 'freeword_search' => '1'];
            $table = $this->makeTable($k, 'hyb_tcl_', [
                ['flag', ColumnType::YESNO, $options],
                ['two', ColumnType::BOOLEAN, $options + ['true_value' => 'M', 'true_label' => 'Man', 'false_value' => 'W', 'false_label' => 'Woman']],
                ['ref', ColumnType::SELECT_TABLE, $options + ['select_target_table_name' => $target->table_name]],
                ['person', ColumnType::USER, $options],
                ['team', ColumnType::ORGANIZATION, $options],
            ]);
            $this->rowOf = [];
            foreach ([['1', 'M', 0, '1', '1'], ['0', 'W', 9, '2', '2'], ['1', 'W', 10, '10', '3'], ['0', 'M', 11, null, null]] as $n => [$flag, $two, $ref, $person, $team]) {
                $model = $table->getValueModel();
                $model->setValue(array_filter(['flag' => $flag, 'two' => $two, 'ref' => $refs[$ref], 'person' => $person, 'team' => $team], fn ($value) => !is_null($value)))->save();
                $this->rowOf[intval($model->id)] = $n;
            }
            foreach (['flag', 'two', 'ref', 'person', 'team'] as $name) {
                foreach ([FilterSearchType::FORWARD, FilterSearchType::ALL] as $search) {
                    System::filter_search_type($search);
                    $table = $this->fresh($table->table_name);
                    foreach (['1', '0', '10', '12', 'YES', 'NO', 'yes', 'M', 'Man', 'Woman', 'name', 'name 1', 'name 0', 'x', '1,0', '-1', '１', 'user', 'admin'] as $word) {
                        $query = $table->getValueQuery();
                        $table->getValueModel()->setSearchQueryOrWhere($query, $word, ['searchColumns' => collect([$this->column($table, $name)])]);
                        $found[$k]["$name '$word' $search"] = $this->rows($query);
                    }
                }
            }
        }
        System::filter_search_type(FilterSearchType::FORWARD);
        $this->assertSame([0, 2], $found[$kind]["flag '1' " . FilterSearchType::FORWARD]);
        $this->assertSame([0, 3], $found[$kind]["two 'Man' " . FilterSearchType::FORWARD]);
        $this->assertSame($found['json'], $found[$kind]);
    }

    // ------------------------------------------------------------------ a value the typed column cannot hold

    /** a value its typed column cannot hold is kept and shown: the filters "is empty" and "is not empty" see it */
    #[DataProvider('kinds')]
    public function testAValueTheTypedColumnCannotHoldIsNotEmpty(string $kind): void
    {
        $table = $this->makeTable($kind, 'hyb_tce_', [
            ['num', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['amount', ColumnType::DECIMAL, ['index_enabled' => '1']],
            ['at', ColumnType::TIME, ['index_enabled' => '1']],
            ['mail', ColumnType::EMAIL, ['index_enabled' => '1']],
        ]);
        $values = ['num' => '9223372036854775807', 'amount' => '123456789012345', 'at' => '25:00:00', 'mail' => str_repeat('a', 260) . '@example.com'];
        $good = ['num' => '0', 'amount' => '0', 'at' => '00:00:00', 'mail' => 'a@example.com'];
        $this->rowOf = [];
        $db = getDBTableName($table);
        foreach ([$good, $values, []] as $k => $row) {
            // as a plugin that writes around the rules of the columns stores it
            $id = DB::table($db)->insertGetId(['suuid' => short_uuid(), 'created_at' => now(), 'updated_at' => now(), 'value' => json_encode($kind === 'only' ? new \stdClass() : (object)$row)]);
            $this->rowOf[intval($id)] = $k;
            if ($kind !== 'json' && count($row) > 0) {
                $typed = [];
                foreach ($row as $name => $value) {
                    $typed['pcol_' . $this->column($table, $name)->suuid] = $k === 0 ? $value : null;
                }
                DB::table($db)->where('id', $id)->update($typed + ['value_original' => $k === 0 ? null : json_encode($row)]);
            }
        }
        $wrong = [];
        foreach (array_keys($values) as $name) {
            foreach ([[FilterOption::NULL, [2]], [FilterOption::NOT_NULL, [0, 1]]] as [$option, $expected]) {
                $query = $table->getValueQuery();
                $item = $this->column($table, $name)->column_item;
                $filter = \Exceedone\Exment\Services\ViewFilter\ViewFilterBase::make($option, $item);
                $this->assertNotNull($filter);
                /** @phpstan-ignore argument.type (a view gives the query of the model) */
                $filter->setFilter($query, null);
                $found = $this->rows($query);
                if ($found !== $expected) {
                    $wrong[] = "$name " . FilterOption::getFilterOptionText($option) . ': ' . json_encode($found);
                }
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    // ------------------------------------------------------------------ the query builder

    /** every way to write a condition, on the typed columns of a table */
    #[DataProvider('kinds')]
    public function testEveryFormOfACondition(string $kind): void
    {
        $table = $this->filled($kind);
        if ($kind === 'json') {
            // the key of a JSON table is not touched: the text, as it was given
            $key = ColumnQueryKey::index($this->column($table, 'code'))->expression();
            $query = DB::table(getDBTableName($table))->where($key, '1,000')->where('value->code', '10A');
            $this->assertSame(['1,000', '10A'], $query->getBindings());
            return;
        }
        $db = getDBTableName($table);
        [$code, $amount, $day] = array_map(fn ($name) => 'pcol_' . $this->column($table, $name)->suuid, ['code', 'amount', 'day']);
        $new = fn () => DB::table($db);
        $this->assertSame([], $this->rows($new()->where($code, '10A')));
        $this->assertSame([], $this->rows($new()->where([[$code, '=', '10A']])));
        $this->assertSame([], $this->rows($new()->where([$code => '10A'])));
        $this->assertSame([2], $this->rows($new()->where($code, 'abc')->orWhere($code, '1')));
        $this->assertSame([0, 1, 2, 3], $this->rows($new()->whereNot($code, 'abc')));
        $this->assertSame([], $this->rows($new()->whereNot($code, '<>', 'abc')));
        $this->assertSame([1, 2, 3], $this->rows($new()->whereNot($code, '10')));
        $this->assertSame([0, 2], $this->rows($new()->whereIn($code, ['10', 'abc', '1'])));
        $this->assertSame([], $this->rows($new()->whereIn($code, ['abc'])));
        $this->assertSame([], $this->rows($new()->whereIn($code, [])));
        // a null in an "in" finds nothing more and hides nothing; in a "not in" SQL answers no row
        $at = 'pcol_' . $this->column($table, 'at')->suuid;
        foreach ([[$at, ['12:00:00', null], [3]], [$at, [null, '12:00:00', '00:00:00'], [0, 3]], [$code, ['10', null], [0]], [$day, ['2026-02-28', null], [0]], [$amount, ['12.5', null], [0]], [$at, [null], []]] as [$column, $list, $found]) {
            $this->assertSame($found, $this->rows($new()->whereIn($column, $list)), json_encode($list) ?: '');
            $this->assertSame([], $this->rows($new()->whereNotIn($column, $list)));
        }
        $this->assertSame([1, 2, 3], $this->rows($new()->whereNotIn($code, collect(['10', 'abc']))));
        $this->assertSame([0, 1, 2, 3], $this->rows($new()->whereNotIn($code, ['abc'])));
        $this->assertSame([0, 1, 2, 3, 4], $this->rows($new()->whereNotIn($code, [])));
        $this->assertSame([0, 2], $this->rows($new()->whereBetween($code, ['1', '10'])));
        $this->assertSame([], $this->rows($new()->whereBetween($code, ['a', '10'])));
        $this->assertSame([1, 3], $this->rows($new()->whereNotBetween($code, ['1', '10'])));
        $this->assertSame([4], $this->rows($new()->where($code, null)));
        $this->assertSame([0, 2, 3], $this->rows($new()->where($code, '>', '0.5')));
        $this->assertSame([1], $this->rows($new()->where($code, '<', '0.5')));
        $this->assertSame([1], $this->rows($new()->where($code, '<=', '0.5')));
        $this->assertSame([0, 1, 2, 3], $this->rows($new()->where($code, '<', '99999999999999999999')));
        $this->assertSame([0], $this->rows($new()->from("$db as t")->where("t.$code", '10')));
        // @phpstan-ignore argument.type (the quoted name of the column)
        $this->assertSame([], $this->rows($new()->where(DB::raw(DB::getQueryGrammar()->wrap("$db.$code")), '10A')));
        $this->assertSame([0], $this->rows($new()->where($amount, 12.5)));
        $this->assertSame([0], $this->rows($new()->where($amount, '12.500')));
        $this->assertSame([], $this->rows($new()->where($amount, '12.501')));
        $this->assertSame([3], $this->rows($new()->where($day, '<', \Carbon\Carbon::parse('2026-02-28'))));
        $this->assertSame([0, 3], $this->rows($new()->where($day, '<', \Carbon\Carbon::parse('2026-02-28 10:00'))));
        $this->assertSame([0], $this->rows($new()->where($day, '2026/2/28')));
        $this->assertSame([2, 3], $this->rows($new()->where($code, '1')->union(DB::table($db)->select('id')->where($code, '1000'))));
        $this->assertSame(0, $new()->join("$db as j", fn ($join) => $join->on('j.id', "$db.id")->where("j.$code", '10A'))->count());
        $this->assertSame(0, $table->getValueQuery()->where($code, '10A')->paginate(10)->total());
        $this->assertSame([0], $this->rows($table->getValueQuery()->where(fn ($query) => $query->where($code, '10A')->orWhere($code, '10'))));

        // two numbers that are the same as floating point numbers
        $first = array_search(0, $this->rowOf, true);
        $this->assertSame(1, $new()->where('id', $first)->update([$amount => '12345678901234.12345678']));
        $this->assertSame([], $this->rows($new()->where($amount, '12345678901234.12345677')));
        $this->assertSame([0], $this->rows($new()->where($amount, '12345678901234.12345678')));

        // a list of ids given as one text is not an id: "1,2" is not the row of 12
        $refs = $this->makeTable($kind, 'hyb_tcr_', [['ref', ColumnType::SELECT_TABLE, ['index_enabled' => '1', 'select_target_table_name' => $table->table_name]]]);
        $ref = 'pcol_' . $this->column($refs, 'ref')->suuid;
        foreach (['1', '2', '12', '123'] as $value) {
            DB::table(getDBTableName($refs))->insert(['suuid' => short_uuid(), 'value' => '{}', $ref => $value, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['1,2', '1,2,3', '12,'] as $value) {
            $this->assertSame(0, DB::table(getDBTableName($refs))->where($ref, $value)->delete(), "delete $value");
            $this->assertSame(0, DB::table(getDBTableName($refs))->whereIn($ref, [$value])->update(['updated_at' => now()]), "update $value");
        }
        $this->assertSame(1, DB::table(getDBTableName($refs))->where($ref, '12')->delete());

        // a decimal stored with the text "12.50" is found by the word it shows
        $third = array_search(3, $this->rowOf, true);
        $new()->where('id', $third)->update([$amount => '12.5', 'value_original' => json_encode(['amount' => '12.50'])]);
        $this->assertSame([3], $this->rows($new()->where($amount, 'like', '12.50%')));
        $this->assertSame([3], $this->rows($new()->where($amount, 'like', '12.5%')));

        // a change or a delete touches only the row of the value
        foreach (['10A', 'abc', ''] as $value) {
            $this->assertSame(0, $new()->where($code, $value)->update(['updated_at' => '2020-01-01 00:00:00']), "update $value");
            $this->assertSame(0, $new()->where($code, $value)->delete(), "delete $value");
        }
        $this->assertSame(0, $new()->where($day, 'x')->update(['updated_at' => '2020-01-01 00:00:00']));
        $this->assertSame(0, $new()->whereIn($day, ['x', ''])->delete());
        $this->assertSame(0, $table->getValueQuery()->where($code, 'abc')->update(['updated_at' => '2020-01-01 00:00:00']));
        $this->assertSame(1, $new()->where($code, '10')->update(['updated_at' => '2020-01-01 00:00:00']));
        $this->assertSame(5, $new()->count());
    }

    /** a column whose type is changed (while it is empty) is compared in its new type in the same request */
    public function testAChangedColumnIsComparedInItsNewType(): void
    {
        $table = $this->makeTable('only', 'hyb_tcy_', [['c', ColumnType::INTEGER, ['index_enabled' => '1']]]);
        $key = $this->column($table, 'c')->getQueryKey();
        $db = getDBTableName($table);
        $this->assertSame(0, DB::table($db)->where($key, '2026-01-02')->count());
        $column = $this->column($table, 'c');
        $column->column_type = ColumnType::DATE;
        $column->save();
        $model = $this->fresh($table->table_name)->getValueModel();
        $model->setValue('c', '2026-01-02')->save();
        $this->assertSame(1, DB::table($db)->where($key, '2026-01-02')->count());
    }
}
