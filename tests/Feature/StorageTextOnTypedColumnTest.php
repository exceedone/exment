<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\FilterSearchType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\PhysicalTextSearch;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Text columns read from their typed column (D-6 as recommended, behind exment.storage_text_on_pcol; PhysicalTextSearch).
 *
 * The golden matrix of physical-only-d6-collation-20261220.md (inputs()): the same rows go into a JSON table and a table
 * with typed columns, each in a text column with the search index (ti), one without (tn), and a select column with
 * (si) and without (sn) it (varchar(255)); every search, sort, group, lookup, uniqueness count, free word search and API
 * query must give on the typed table what the JSON table gives ON THE SAME DATABASE (no hard-coded expectation: MariaDB
 * 11.5+ compares otherwise than MySQL 8 and MariaDB 10.x, and the typed side must follow it).
 *
 * The JSON null of input 15 (a cleared value) is left out of the comparison: it is the text 'null' on the JSON side and
 * NULL in the typed column (D-3, not decided here).
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh. MySQL and MariaDB
 * (SQL Server keeps the JSON side: the switch does nothing there).
 */
class StorageTextOnTypedColumnTest extends ApiTestBase
{
    /** The input whose JSON is null (D-3): left out of the comparison. */
    private const JSON_NULL = 15;
    /** The input that sets no key. */
    private const NO_KEY = 14;

    private const COLUMNS = ['ti', 'tn', 'si', 'sn'];

    /** Whether labels() keeps the JSON null (only testTheJsonNullIsTheOnlyExpectedDifference). */
    private bool $keepJsonNull = false;

    /**
     * D-3 (not decided): the operations whose result differs ONLY because of the JSON null of input 15 - the text
     * 'null' on the JSON side, NULL in the typed column. Any other difference fails the test.
     */
    private const JSON_NULL_DIFFERS = [
        "/^t[in] view = 'null'$/",           // the JSON side finds the text 'null'
        "/^t[in] view != '/",                // the JSON side: 'null' <> x is true; NULL <> x is not
        "/^t[in] view not like\\(/",       // 'null' NOT LIKE x is true; NULL is not
        '/^t[in] view empty$/',              // the typed column: NULL is empty
        '/^t[in] view not empty$/',          // the JSON side: 'null' is a value
        '/^t[in] sort (asc|desc)$/',         // NULL first, 'null' among the n
        '/^t[in] group by$/',                // NULL with the row without the key; 'null' alone
        "/^s[in] view = 'null'$/",
        "/^s[in] view != '/",
        "/^s[in] view not like\\(/",
        '/^s[in] view empty$/',
        '/^s[in] view not empty$/',
        '/^s[in] sort (asc|desc)$/',
        '/^s[in] group by$/',
    ];

    /** @var array<string, array<string, string>> switch state => side => table name (made once per process) */
    private static array $names = [];
    /** @var array<string, array<string, array<int, int>>> switch state => side => id => input number */
    private static array $labelOf = [];

    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL and MariaDB only');
        }
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column', 'exment.storage_text_on_pcol' => true,
            'exment.storage_json_null_as_text' => false]);
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
    }

    /**
     * The 21 inputs of the D-6 matrix: [input number, the value] (NO_KEY: no key, JSON_NULL: null, NUMBER: 123).
     *
     * @return array<string, array{0: int, 1: string|int|null}>
     */
    public static function inputs(): array
    {
        $rows = [
            1 => 'abc', 2 => 'ABC', 3 => 'ａｂｃ', 4 => 'abc ', 5 => 'あいう', 6 => 'アイウ', 7 => 'ｱｲｳ', 8 => 'cafe', 9 => 'café',
            10 => 'は', 11 => 'ば', 12 => 'ぱ', 13 => '', 14 => null, 15 => null, 16 => 123, 17 => '123', 18 => '0123',
            19 => ' abc', 21 => 'ﾊﾟ', 22 => 'Ａｂｃ',
        ];
        $out = [];
        foreach ($rows as $n => $value) {
            $out["input $n"] = [$n, $value];
        }
        return $out;
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table, $name);
        return $table;
    }

    private function column(CustomTable $table, string $name): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertInstanceOf(CustomColumn::class, $column, $name);
        return $column;
    }

    /**
     * The JSON table and the typed table with the rows of inputs(), made with the switch $on (once per process for
     * each $state: 'on', 'off', 'cmd' for the tables the command changes, and 'jn' made with
     * exment.storage_json_null_as_text on).
     *
     * @return array<string, CustomTable> side => table
     */
    private function tables(string $state, bool $on): array
    {
        if (isset(self::$names[$state])) {
            $tables = [];
            foreach (self::$names[$state] as $side => $name) {
                $tables[$side] = $this->fresh($name);
            }
            return $tables;
        }
        config(['exment.storage_text_on_pcol' => $on, 'exment.storage_json_null_as_text' => $state === 'jn']);
        $suffix = substr(md5(uniqid('', true)), 0, 6);
        $columns = [
            ['ti', ColumnType::TEXT, ['index_enabled' => '1']],
            ['tn', ColumnType::TEXT, []],
            ['si', ColumnType::SELECT, ['index_enabled' => '1', 'select_item' => "abc\nABC"]],
            ['sn', ColumnType::SELECT, ['select_item' => "abc\nABC"]],
        ];
        $tables = [];
        foreach (['json' => StorageMode::JSON, 'physical' => StorageMode::PHYSICAL] as $side => $mode) {
            $name = "hyb_txt_{$state}{$side[0]}_$suffix";
            (new TemplateImporter())->setStorageMode($mode)->import(['custom_tables' => [[
                'table_name' => $name,
                'table_view_name' => $name,
                'description' => '',
                'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
                'custom_columns' => array_map(function ($column) {
                    return ['column_name' => $column[0], 'column_view_name' => $column[0], 'column_type' => $column[1], 'options' => $column[2]];
                }, $columns),
            ]]]);
            $table = $this->fresh($name);
            $this->assertSame($mode === StorageMode::PHYSICAL, TableStorage::fromModel($table)->readsPhysical(), "$name reads its typed columns");
            self::$labelOf[$state][$side] = [];
            foreach (static::inputs() as [$n, $value]) {
                $model = $table->getValueModel();
                if ($n !== self::NO_KEY) {
                    foreach (self::COLUMNS as $column) {
                        $model->setValue($column, $value);
                    }
                }
                $model->save();
                if ($n === self::JSON_NULL) {
                    $this->writeJsonNull($table, intval($model->id));
                }
                self::$labelOf[$state][$side][intval($model->id)] = $n;
            }
            self::$names[$state][$side] = $name;
            $tables[$side] = $table;
        }
        config(['exment.storage_text_on_pcol' => true, 'exment.storage_json_null_as_text' => false]);
        return $tables;
    }

    /**
     * Input 15: the keys of the row set to a JSON null, written from outside Exment (Exment removes the key when a value
     * is emptied, on every screen, the API and the imports: 207, rc18), then projected as the storage projects a
     * statement that wrote the whole value (StorageBulkWrite::projectRow) on the typed table.
     */
    private function writeJsonNull(CustomTable $table, int $id): void
    {
        if (ShadowlessQuery::appliesTo($table)) {
            // no JSON copy: a cleared value is NULL in the typed column, there is no JSON null to write
            return;
        }
        $db = getDBTableName($table);
        $value = json_decode(strval(DB::table($db)->where('id', $id)->value('value')), true);
        $value = is_array($value) ? $value : [];
        foreach (self::COLUMNS as $column) {
            $value[$column] = null;
        }
        DB::table($db)->where('id', $id)->update(['value' => json_encode($value)]);
        if (TableStorage::fromModel($table)->readsPhysical()) {
            DB::transaction(function () use ($table, $db, $id) {
                \Exceedone\Exment\Services\Storage\StorageBulkWrite::projectRow($table, $db, $id);
            });
        }
        $json = DB::table($db)->where('id', $id)->selectRaw("JSON_TYPE(JSON_EXTRACT(`value`, '$.\"ti\"')) AS t")->value('t');
        $this->assertSame('NULL', $json, 'input 15 holds a JSON null');
    }

    /**
     * The input numbers of ids, in their order, without the JSON null.
     *
     * @param iterable<mixed> $ids
     * @return array<int, int>
     */
    private function labels(string $state, string $side, iterable $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $n = self::$labelOf[$state][$side][intval($id)] ?? null;
            $this->assertNotNull($n, "id $id is a row of the test");
            if ($n !== self::JSON_NULL || $this->keepJsonNull) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /**
     * @param iterable<mixed> $ids
     * @return array<int, int> sorted
     */
    private function set(string $state, string $side, iterable $ids): array
    {
        $out = $this->labels($state, $side, $ids);
        sort($out);
        return $out;
    }

    /**
     * The rows a view with this filter gives (sorted input numbers).
     *
     * @return array<int, int>
     */
    private function viewFilter(string $state, string $side, CustomTable $table, string $column, int $condition, ?string $value): array
    {
        $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => 'txt ' . substr(md5(uniqid('', true)), 0, 8),
            'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT]);
        $filter = new CustomViewFilter();
        $filter->custom_view_id = $view->id;
        $filter->view_column_type = ConditionType::COLUMN;
        $filter->view_column_table_id = $table->id;
        $filter->view_column_target_id = $this->column($table, $column)->id;
        $filter->view_filter_condition = $condition;
        $filter->view_filter_condition_value_text = $value;
        $filter->save();

        $query = $this->fresh($table->table_name)->getValueQuery();
        /** @var CustomView $found */
        $found = CustomView::find($view->id);
        $found->filterModel($query);
        return $this->set($state, $side, $query->pluck('id')->all());
    }

    /**
     * Every result of the matrix on one side, by the name of the operation.
     *
     * @return array<string, mixed>
     */
    private function results(string $state, string $side, CustomTable $table): array
    {
        $db = getDBTableName($table);
        $out = [];
        foreach (self::COLUMNS as $name) {
            $c = $this->column($table, $name);
            $general = $c->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL);
            $q = function () use ($table) {
                return $this->fresh($table->table_name)->getValueQuery();
            };

            // view filters: =, !=, like (starts with / contains), not like, empty, not empty
            foreach (['abc', 'abc ', 'ａｂｃ', 'アイウ', 'cafe', 'ば', '', '123', 'ABC', 'は', 'null'] as $v) {
                $out["$name view = '$v'"] = $this->viewFilter($state, $side, $table, $name, FilterOption::EQ, $v);
            }
            foreach (['abc', 'ば'] as $v) {
                $out["$name view != '$v'"] = $this->viewFilter($state, $side, $table, $name, FilterOption::NE, $v);
            }
            foreach ([FilterSearchType::FORWARD, FilterSearchType::ALL] as $searchType) {
                System::filter_search_type($searchType);
                foreach (['b', 'AB', 'ab', 'ｂ', 'は', 'é', 'c'] as $v) {
                    $out["$name view like($searchType) '$v'"] = $this->viewFilter($state, $side, $table, $name, FilterOption::LIKE, $v);
                }
                $out["$name view not like($searchType) 'b'"] = $this->viewFilter($state, $side, $table, $name, FilterOption::NOT_LIKE, 'b');
            }
            System::filter_search_type(FilterSearchType::FORWARD);
            $out["$name view empty"] = $this->viewFilter($state, $side, $table, $name, FilterOption::NULL, null);
            $out["$name view not empty"] = $this->viewFilter($state, $side, $table, $name, FilterOption::NOT_NULL, null);

            // like: contains / starts with / ends with
            foreach (['%b%', 'AB%', 'ab%', '%c', '%c ', '%é', '%ｂ%', '%は%'] as $v) {
                $out["$name like '$v'"] = $this->set($state, $side, $q()->where("$db.$general", 'like', $v)->pluck('id')->all());
            }
            // in
            foreach ([['abc', 'は'], ['ａｂｃ', 'ｱｲｳ'], ['123', 'cafe']] as $vs) {
                $out["$name in " . implode('|', $vs)] = $this->set($state, $side, $q()->whereIn("$db.$general", $vs)->pluck('id')->all());
            }
            // sort ascending / descending (ties by id), as the list of a view sorts
            $sort = $c->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_SORT);
            foreach (['asc', 'desc'] as $dir) {
                $out["$name sort $dir"] = $this->labels($state, $side, $q()->orderBy("$db.$sort", $dir)->orderBy("$db.id")->pluck("$db.id")->all());
            }
            // group by: the rows of each group
            $groups = [];
            foreach ($q()->toBase()->groupBy("$db.$general")->selectRaw('GROUP_CONCAT(id) AS ids')->pluck('ids') as $ids) {
                $group = $this->set($state, $side, explode(',', strval($ids)));
                if (!empty($group)) {
                    $groups[] = implode(',', $group);
                }
            }
            sort($groups, SORT_STRING);
            $out["$name group by"] = $groups;

            // lookup (find one), uniqueness count, the JSON path, the index-or-value key, contains
            $lookup = $c->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_LOOKUP);
            $unique = $c->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_UNIQUE);
            $contains = $c->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_CONTAINS);
            foreach (['abc', 'ABC', 'ａｂｃ', 'cafe', 'ば', '', '123'] as $v) {
                $out["$name lookup '$v'"] = $this->set($state, $side, $q()->where("$db.$lookup", $v)->pluck('id')->all());
                $found = $this->fresh($table->table_name)->findValue($name, $v);
                $out["$name findValue '$v' found"] = $found !== null;
                $out["$name unique count '$v'"] = DB::table($db)->whereNull('deleted_at')->where($unique, $v)->count();
                $out["$name value path '$v'"] = $this->set($state, $side, $q()->where(ValueKey::of($table, $name, ValueKey::VALUE, $db), $v)->pluck('id')->all());
                $out["$name index or value '$v'"] = $this->set($state, $side, $q()->where(ValueKey::of($table, $name, ValueKey::INDEX_OR_VALUE, $db), $v)->pluck('id')->all());
                $query = $q();
                call_user_func([$query, 'whereInArrayString'], "$db.$contains", $v);
                $out["$name contains '$v'"] = $this->set($state, $side, $query->pluck('id')->all());
            }
        }

        // free word search (the columns with the search index)
        foreach (['abc', 'ＡＢＣ', 'は', 'b', 'アイウ', 'cafe'] as $word) {
            $found = $this->fresh($table->table_name)->searchValue($word, ['maxCount' => 1000]) ?? [];
            $ids = [];
            foreach ($found as $value) {
                $ids[] = $value->id;
            }
            $out["free word '$word'"] = $this->set($state, $side, $ids);
        }
        return $out;
    }

    /**
     * The ids the data API gives for a request (every page of 100).
     *
     * @return array<int, int>
     */
    private function api(string $state, string $side, string $table, string $endpoint, string $q, string $token): array
    {
        \Auth::forgetGuards();
        $json = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(exment_api_urls('api', 'data', $table, $endpoint) . '?' . http_build_query(['q' => $q, 'count' => 100]))
            ->assertStatus(200)
            ->json();
        return $this->set($state, $side, array_column((array)($json['data'] ?? []), 'id'));
    }

    /**
     * @param array<string, mixed> $json
     * @param array<string, mixed> $physical
     */
    private function assertSameResults(array $json, array $physical): void
    {
        $wrong = [];
        foreach ($json as $op => $expected) {
            if (!array_key_exists($op, $physical)) {
                $wrong[] = "$op: missing on the typed table";
                continue;
            }
            if ($physical[$op] !== $expected) {
                $wrong[] = "$op: the typed table " . json_encode($physical[$op], JSON_UNESCAPED_UNICODE) . ', the JSON table ' . json_encode($expected, JSON_UNESCAPED_UNICODE);
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /**
     * Each input is stored alike: the typed text column holds what the JSON side reads (the generated index column and
     * json_unquote), the JSON null aside.
     *
     * @dataProvider inputs
     */
    #[DataProvider('inputs')]
    public function testEachInputIsHeldInTheTypedColumnAsTheJsonSideReadsIt(int $n, string|int|null $value): void
    {
        $tables = $this->tables('on', true);
        $table = $tables['physical'];
        $db = getDBTableName($table);
        $id = array_search($n, self::$labelOf['on']['physical'], true);
        $this->assertNotFalse($id, "input $n is a row");
        // the JSON side: the same row, or (no JSON copy) the row of the same input in the JSON table
        $jsonDb = $db;
        $jsonId = $id;
        if (ShadowlessQuery::appliesTo($table)) {
            $jsonDb = getDBTableName($tables['json']);
            $jsonId = array_search($n, self::$labelOf['on']['json'], true);
            $this->assertNotFalse($jsonId, "input $n is a row of the JSON table");
        }
        foreach (self::COLUMNS as $name) {
            $c = $this->column($table, $name);
            // the typed column, and the JSON key as the JSON side reads it (json_unquote(json_extract(...)))
            $row = (array)DB::table($db)->where('id', $id)->select([PhysicalNaming::stagingColumn($c) . ' as typed'])->first()
                + (array)DB::table($jsonDb)->where('id', $jsonId)->select(["value->$name as j"])->first();
            if ($n === self::JSON_NULL) {
                $this->assertNull($row['typed'], "$name: a JSON null is NULL in the typed column (D-3)");
                continue;
            }
            $this->assertSame($row['j'], $row['typed'], "$name input $n: " . json_encode($value, JSON_UNESCAPED_UNICODE));
        }
    }

    /** The golden matrix with the switch on: the typed table finds, sorts and groups what the JSON table does. */
    public function testTheTypedTableGivesWhatTheJsonTableGives(): void
    {
        $tables = $this->tables('on', true);
        // the typed table really reads its typed text columns (else the comparison proves nothing)
        foreach (self::COLUMNS as $name) {
            $c = $this->column($tables['physical'], $name);
            $key = $c->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL);
            $pcol = PhysicalNaming::stagingColumn($c);
            $this->assertSame($c->index_enabled ? $pcol : PhysicalTextSearch::binary($pcol), $key, "$name reads its typed column");
            // the JSON path compares as binary; on MySQL an equality of an indexed column as its generated column
            $this->assertSame(PhysicalTextSearch::jsonPathComparesAsIndex($c) ? $pcol : PhysicalTextSearch::binary($pcol), ValueKey::of($tables['physical'], $name), "$name: the JSON path");
            $jsonColumn = $this->column($tables['json'], $name);
            $this->assertStringNotContainsString('pcol_', $jsonColumn->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL));
        }
        $this->assertSameResults($this->results('on', 'json', $tables['json']), $this->results('on', 'physical', $tables['physical']));
    }

    /**
     * The JSON null (input 15, a value cleared on a save) kept in: the typed table differs from the JSON table only in
     * the operations of JSON_NULL_DIFFERS (D-3, documented, not decided), and only by input 15.
     */
    public function testTheJsonNullIsTheOnlyExpectedDifference(): void
    {
        $tables = $this->tables('on', true);
        $this->keepJsonNull = true;
        try {
            $json = $this->results('on', 'json', $tables['json']);
            $physical = $this->results('on', 'physical', $tables['physical']);
        } finally {
            $this->keepJsonNull = false;
        }
        $without = function ($value) {
            if (!is_array($value)) {
                return $value;
            }
            $out = [];
            foreach ($value as $v) {
                if (is_string($v)) { // a group "1,4" of group by
                    $v = implode(',', array_values(array_diff(explode(',', $v), [strval(self::JSON_NULL)])));
                    if ($v !== '') {
                        $out[] = $v;
                    }
                } elseif ($v !== self::JSON_NULL) {
                    $out[] = $v;
                }
            }
            if (count($out) > 0 && is_string($out[0])) {
                sort($out, SORT_STRING);
            }
            return $out;
        };
        $differs = [];
        $wrong = [];
        foreach ($json as $op => $expected) {
            if (($physical[$op] ?? null) === $expected) {
                continue;
            }
            $differs[] = $op;
            $documented = false;
            foreach (self::JSON_NULL_DIFFERS as $pattern) {
                $documented = $documented || preg_match($pattern, $op) === 1;
            }
            if (!$documented || $without($physical[$op] ?? null) !== $without($expected)) {
                $wrong[] = "$op: the typed table " . json_encode($physical[$op] ?? null, JSON_UNESCAPED_UNICODE) . ', the JSON table ' . json_encode($expected, JSON_UNESCAPED_UNICODE);
            }
        }
        $this->assertSame([], $wrong, "not only the JSON null (D-3):\n" . implode("\n", $wrong));
        $this->assertNotEmpty($differs, 'the JSON null makes a difference somewhere (else this test proves nothing)');
    }

    /**
     * exment.storage_json_null_as_text on (D-3 as the JSON side): the text cell whose JSON is null (input 15) holds the
     * text 'null' and value_original null (the public value stays null), and every result of the matrix is the JSON
     * table's, input 15 included, but for "empty" / "not empty" of a column without the search index (see below).
     */
    public function testWithTheJsonNullAsTextOnlyTheEmptyCheckOfANonIndexedColumnDiffers(): void
    {
        $tables = $this->tables('jn', true);
        config(['exment.storage_json_null_as_text' => true]);
        $table = $tables['physical'];
        $db = getDBTableName($table);
        $id = array_search(self::JSON_NULL, self::$labelOf['jn']['physical'], true);
        $this->assertNotFalse($id);
        $raw = (array)DB::table($db)->where('id', $id)->first();
        $original = json_decode(strval($raw[PhysicalNaming::VALUE_ORIGINAL] ?? ''), true);
        foreach (self::COLUMNS as $name) {
            $c = $this->column($table, $name);
            $this->assertSame(PhysicalTextSearch::JSON_NULL_TEXT, $raw[PhysicalNaming::stagingColumn($c)], "$name: the text 'null'");
            $this->assertTrue(is_array($original) && array_key_exists($name, $original) && $original[$name] === null, "$name: value_original null");
        }
        $model = $this->fresh($table->table_name)->getValueModel($id);
        $this->assertNotNull($model);
        $this->assertNull($model->getValue('ti'), 'the public value stays null');

        $this->keepJsonNull = true;
        try {
            $json = $this->results('jn', 'json', $tables['json']);
            $physical = $this->results('jn', 'physical', $table);
        } finally {
            $this->keepJsonNull = false;
        }
        // the one difference left: "empty" / "not empty" of a column WITHOUT the search index. The JSON side itself
        // counts a JSON null as empty there (whereNull of `value->x` is `json_extract(...) is null or json_type(...) =
        // 'NULL'`) while it reads it as the text 'null' everywhere else; the typed column holds 'null'.
        foreach (['tn', 'sn'] as $name) {
            foreach (['view empty', 'view not empty'] as $op) {
                $this->assertNotSame($json["$name $op"], $physical["$name $op"], "$name $op: the documented difference");
                unset($json["$name $op"], $physical["$name $op"]);
            }
        }
        $this->assertSameResults($json, $physical);
    }

    /** The data API: the search by words and the search by a column (the columns with the search index). */
    public function testTheApiGivesWhatTheJsonTableGives(): void
    {
        $tables = $this->tables('on', true);
        // the free word search and the API query-column read the typed column (ColumnQueryKey::index), not the
        // generated index column of the JSON copy (which a table without the JSON copy no longer fills)
        foreach (['ti', 'si'] as $name) {
            $c = $this->column($tables['physical'], $name);
            $this->assertSame(PhysicalNaming::stagingColumn($c), \Exceedone\Exment\Model\ColumnQueryKey::index($c)->expression(), $name);
        }
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $wrong = [];
        foreach (['abc', 'ＡＢＣ', 'は', 'b'] as $word) {
            $json = $this->api('on', 'json', $tables['json']->table_name, 'query', $word, $token);
            $physical = $this->api('on', 'physical', $tables['physical']->table_name, 'query', $word, $token);
            if ($json !== $physical) {
                $wrong[] = "query '$word': " . json_encode($physical) . ' / ' . json_encode($json);
            }
        }
        foreach (['ti eq abc', 'ti ne abc', 'ti like ab', 'si eq ABC', 'si like a'] as $q) {
            $json = $this->api('on', 'json', $tables['json']->table_name, 'query-column', $q, $token);
            $physical = $this->api('on', 'physical', $tables['physical']->table_name, 'query-column', $q, $token);
            if ($json !== $physical) {
                $wrong[] = "query-column '$q': " . json_encode($physical) . ' / ' . json_encode($json);
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /**
     * R1: a new typed text column is created with the utf8mb4 version of the collation of its generated index column
     * (or of the server's default for utf8mb3), and gets an index when the search index is on (mediumtext: a prefix).
     */
    public function testANewTypedTextColumnHasTheCollationOfItsIndexColumn(): void
    {
        $tables = $this->tables('on', true);
        $table = $tables['physical'];
        $db = getDBTableName($table);
        $collations = SchemaColumns::collations($db);
        foreach (self::COLUMNS as $name) {
            $c = $this->column($table, $name);
            $pcol = PhysicalNaming::stagingColumn($c);
            $generated = $collations[PhysicalNaming::virtualColumn($c)] ?? null;
            $wants = $generated !== null ? PhysicalTextSearch::toUtf8mb4($generated) : PhysicalTextSearch::serverDefault();
            $this->assertSame($wants, strtolower($collations[$pcol] ?? ''), "$name: $pcol");
            $this->assertTrue(PhysicalTextSearch::ready($c, boolval($c->index_enabled)), "$name is ready");
        }
        $this->assertSame([], PhysicalTextSearch::collationChanges($table), 'nothing for exment:storage-text-collation to change');

        // the automatic indexes plan the text columns of the search index (mediumtext with a prefix)
        $plan = app(StorageAutoIndexer::class)->plan($table);
        $byColumn = [];
        foreach ($plan['candidates'] as $candidate) {
            $byColumn[$candidate['column']] = $candidate;
        }
        foreach (['ti', 'si'] as $name) {
            $this->assertArrayHasKey($name, $byColumn);
            $this->assertNotSame('excluded_not_routed', $byColumn[$name]['status'], $name);
            $this->assertNotSame('excluded_key_type', $byColumn[$name]['status'], $name);
        }
        $this->assertSame(PhysicalTextSearch::MEDIUMTEXT_INDEX_PREFIX, $byColumn['ti']['prefix'] ?? null);
        $this->assertNull($byColumn['si']['prefix'] ?? null);

        // made: the index of the mediumtext column is a prefix index the engine accepts
        $indexer = app(StorageAutoIndexer::class);
        for ($i = 0; $i < 10; $i++) {
            $step = $indexer->runOnce($table);
            if ($step['outcome'] !== 'created') {
                break;
            }
        }
        $names = array_map(function ($index) {
            return strval($index['name']);
        }, DB::connection()->getSchemaBuilder()->getIndexes($db));
        foreach (['ti', 'si'] as $name) {
            $c = $this->column($table, $name);
            if (in_array($byColumn[$name]['status'], ['candidate'], true)) {
                $this->assertContains(PhysicalNaming::stagingIndex($c), $names, "$name: its index is made");
            }
        }
        // the results stay the same with the indexes
        $this->assertSameResults($this->results('on', 'json', $tables['json']), $this->results('on', 'physical', $table));
    }

    /**
     * The switch off: nothing changes - the text columns of a typed table keep the keys of the JSON side, a new typed
     * text column has the default collation of the table, the automatic indexes leave the text columns out.
     */
    public function testWithTheSwitchOffNothingChanges(): void
    {
        $tables = $this->tables('off', false);
        config(['exment.storage_text_on_pcol' => false]);
        $table = $this->fresh($tables['physical']->table_name);
        $db = getDBTableName($table);
        $collations = SchemaColumns::collations($db);
        $tableCollation = strtolower(strval(DB::selectOne('SELECT TABLE_COLLATION AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$db])->c ?? ''));
        foreach (self::COLUMNS as $name) {
            $c = $this->column($table, $name);
            foreach ([CustomColumn::QUERY_PURPOSE_GENERAL, CustomColumn::QUERY_PURPOSE_SORT, CustomColumn::QUERY_PURPOSE_CAST, CustomColumn::QUERY_PURPOSE_NULL_CHECK,
                CustomColumn::QUERY_PURPOSE_LOOKUP, CustomColumn::QUERY_PURPOSE_CONTAINS, CustomColumn::QUERY_PURPOSE_UNIQUE] as $purpose) {
                $this->assertSame($c->getQueryKey(), $c->getQueryKeyFor($purpose), "$name $purpose");
            }
            $this->assertSame('value->' . $name, ValueKey::of($table, $name));
            $this->assertSame($c->getQueryKey(), ValueKey::of($table, $name, ValueKey::INDEX_OR_VALUE));
            $this->assertSame($tableCollation, strtolower($collations[PhysicalNaming::stagingColumn($c)] ?? ''), "$name: the default collation of the table");
        }
        foreach (app(StorageAutoIndexer::class)->plan($table)['candidates'] as $candidate) {
            if (in_array($candidate['column'], self::COLUMNS, true)) {
                $this->assertSame('excluded_not_routed', $candidate['status'], $candidate['column']);
            }
        }
        $this->assertSameResults($this->results('off', 'json', $this->fresh($tables['json']->table_name)), $this->results('off', 'physical', $table));
    }

    /**
     * A typed table made with the switch off (the default collation of the table, utf8mb4_unicode_ci) and the switch
     * turned on: its text columns with the search index keep the JSON side (the collation would match full-width,
     * kana and voiced marks together) until exment:storage-text-collation changes it; then they read the typed column,
     * with the same results.
     */
    public function testATableMadeBeforeReadsItsTypedTextColumnsAfterTheCommand(): void
    {
        $tables = $this->tables('cmd', false);
        config(['exment.storage_text_on_pcol' => true]);
        $table = $this->fresh($tables['physical']->table_name);
        $ti = $this->column($table, 'ti');
        $tn = $this->column($table, 'tn');
        $changes = PhysicalTextSearch::collationChanges($table);
        if (empty($changes)) {
            $this->markTestSkipped('the default collation of the table is already the one R1 asks for');
        }
        $this->assertSame($ti->getQueryKey(), $ti->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL), 'not ready: the JSON side');
        // without the search index the typed column is compared as binary: its own collation does not matter
        $this->assertSame(PhysicalTextSearch::binary(PhysicalNaming::stagingColumn($tn)), $tn->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL));

        $this->assertSame(0, \Artisan::call('exment:storage-text-collation', ['table' => [$table->table_name], '--dry-run' => true]));
        $this->assertNotEmpty(PhysicalTextSearch::collationChanges($this->fresh($table->table_name)), 'a dry run changes nothing');
        $this->assertSame(0, \Artisan::call('exment:storage-text-collation', ['table' => [$table->table_name]]), \Artisan::output());

        $table = $this->fresh($table->table_name);
        $this->assertSame([], PhysicalTextSearch::collationChanges($table));
        $ti = $this->column($table, 'ti');
        $this->assertSame(PhysicalNaming::stagingColumn($ti), $ti->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL), 'ready: the typed column');
        $this->assertSameResults($this->results('cmd', 'json', $this->fresh($tables['json']->table_name)), $this->results('cmd', 'physical', $table));
    }
    /**
     * exment:storage-text-collation brings the JSON-null cells to exment.storage_json_null_as_text in both directions:
     * off -> the cells written as 'null' because of the setting (value_original marks them) back to NULL, and a text
     * "null" typed by a user stays; on again -> 'null' again. --dry-run changes nothing.
     */
    public function testTheCommandWritesTheJsonNullCellsBothWays(): void
    {
        $tables = $this->tables('jn', true);
        $table = $tables['physical'];
        $db = getDBTableName($table);
        $id = array_search(self::JSON_NULL, self::$labelOf['jn']['physical'], true);
        $this->assertNotFalse($id);
        // a user's text "null" (no marker) must stay
        $model = $table->getValueModel();
        $model->setValue('ti', 'null')->setValue('tn', 'null');
        $model->save();
        $userId = intval($model->id);
        $ti = PhysicalNaming::stagingColumn($this->column($table, 'ti'));
        $tn = PhysicalNaming::stagingColumn($this->column($table, 'tn'));
        $cells = function () use ($db, $id, $userId, $ti, $tn) {
            $out = [];
            foreach ([$id, $userId] as $row) {
                $r = (array)DB::table($db)->where('id', $row)->first();
                $original = json_decode(strval($r[PhysicalNaming::VALUE_ORIGINAL] ?? ''), true);
                $out[] = [$r[$ti], $r[$tn], is_array($original) && array_key_exists('ti', $original)];
            }
            return $out;
        };
        $this->assertSame([['null', 'null', true], ['null', 'null', false]], $cells(), 'on: the JSON null and the user text');

        config(['exment.storage_json_null_as_text' => false]);
        System::clearCache();
        $this->assertSame(0, \Artisan::call('exment:storage-text-collation', ['table' => [$table->table_name], '--dry-run' => true]));
        $this->assertSame([['null', 'null', true], ['null', 'null', false]], $cells(), 'a dry run changes nothing');
        $this->assertSame(0, \Artisan::call('exment:storage-text-collation', ['table' => [$table->table_name]]), \Artisan::output());
        $this->assertSame([[null, null, false], ['null', 'null', false]], $cells(), 'off: back to NULL, the user text stays');
        $this->assertSame([], \Exceedone\Exment\Services\Storage\PhysicalTextSearch::jsonNullRows($this->fresh($table->table_name)), 'nothing left');

        config(['exment.storage_json_null_as_text' => true]);
        System::clearCache();
        $this->assertSame(0, \Artisan::call('exment:storage-text-collation', ['table' => [$table->table_name]]), \Artisan::output());
        $this->assertSame([['null', 'null', true], ['null', 'null', false]], $cells(), 'on again');
        config(['exment.storage_json_null_as_text' => false]);
    }
}
