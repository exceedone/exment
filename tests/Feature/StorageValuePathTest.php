<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageBulkWrite;
use Exceedone\Exment\Services\Storage\ValuePath;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A query with `value-><column>`, as the plugins written for Exment 7 make it, gives the same answer and changes the
 * same rows on a table whose JSON keeps no copy of the single-valued columns (CLEANED) as on a JSON table and on a table
 * with the copy (ValuePath, Query\Grammars\TranslatesValuePaths, Query\WritesValuePaths). The rows hold what a site
 * has: values as Exment saves them, and values written by a plugin or an old import (a number in the JSON, "007", "10A",
 * a date with slashes, an empty text, a text too long for its typed column).
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageValuePathTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    /** @var array<string, array{0: string, 1: array<string, mixed>}> name => type, options */
    private const COLUMNS = [
        'text' => [ColumnType::TEXT, []],
        'code' => [ColumnType::TEXT, ['index_enabled' => '1']],
        'code-h' => [ColumnType::TEXT, []],
        'qty' => [ColumnType::INTEGER, []],
        'num' => [ColumnType::INTEGER, ['index_enabled' => '1']],
        'price' => [ColumnType::DECIMAL, ['decimal_digit' => 2]],
        'day' => [ColumnType::DATE, []],
        'at' => [ColumnType::DATETIME, ['index_enabled' => '1']],
        'tm' => [ColumnType::TIME, []],
        'yn' => [ColumnType::YESNO, []],
        'sel' => [ColumnType::SELECT, ['select_item' => "a\nb\nc", 'index_enabled' => '1']],
        'usr' => [ColumnType::USER, []],
        'tags' => [ColumnType::SELECT, ['select_item' => "a\nb\nc", 'multiple_enabled' => '1']],
        'memo' => [ColumnType::TEXTAREA, []],
    ];

    /** @var array<string, array<int, mixed>> the values the columns are compared with */
    private const VALUES = [
        'text' => ['日本/東京', '日本', 'Alpha', 'alpha', 'Alpha ', '10', 10, 'true', '', 'été', 'ete'],
        'code' => ['a/b"c', 'a/b', 'A-1', 'a-1', '10', 10, 'true', true, 'ete', '1'],
        'code-h' => ["t\ta\\b", 'x', '', 'X'],
        'qty' => ['10', 10, '9', '007', 7, '', '10A', -5, true],
        'num' => ['10', 10, '007', 7, '7', '10 ', '123456789012345678'],
        'price' => ['12.5', 12.5, '12.50', '0', 0, 3.14, 'abc', '-12.5'],
        'day' => ['2024-01-02', '2024/01/02', '2024-02-31', '', '2024-01-02 00:00:00'],
        'at' => ['2024-01-02 03:04:05', '2024-01-02', '2024-01-02 00:00:00'],
        'tm' => ['09:00:00', '09:00'],
        'yn' => ['1', 1, true, '0', false],
        'sel' => ['a', 'A', ''],
        'usr' => ['1', 1, '01', '99999999999'],
        'tags' => ['a', '["a"]'],
        'memo' => ['http://e.com/x?a=1&b=<b>', '', 'null', "l1\nl2 \"q\" 'x' \\ é日😀"],
        'unknown' => ['u'],
    ];

    /** @var array<string, string>|null the names of the tables of the class: json, copy, only (made once) */
    private static $tables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync', 'exment.storage_value_path' => true]);
    }

    private function freshTable(string $name): CustomTable
    {
        \Exceedone\Exment\Model\System::clearCache();
        \Exceedone\Exment\Model\System::clearRequestSession();
        return CustomTable::getEloquent($name);
    }

    /** @return array<int, array<string, mixed>> the JSON of the rows, as a JSON table holds it */
    private function rows(): array
    {
        return [
            ['text' => 'Alpha', 'code' => 'A-1', 'code-h' => 'x', 'qty' => '10', 'num' => '10', 'price' => '12.5', 'day' => '2024-01-02', 'at' => '2024-01-02 03:04:05', 'tm' => '09:00:00', 'yn' => '1', 'sel' => 'a', 'usr' => '1', 'tags' => ['a', 'b'], 'memo' => "l1\nl2 \"q\" 'x' \\ é日😀"],
            ['text' => 'alpha', 'code' => 'a-1', 'code-h' => '', 'qty' => '9', 'num' => '9', 'price' => '12.50', 'day' => '2024-03-04', 'at' => '2024-03-04 00:00:00', 'tm' => '18:30:00', 'yn' => '0', 'sel' => 'b', 'usr' => '2', 'tags' => ['b'], 'memo' => ''],
            ['text' => 'Alpha ', 'code' => 'A-1 ', 'qty' => 10, 'num' => 10, 'price' => 3.14, 'day' => '2024/01/02', 'at' => '2024-01-02', 'tm' => '09:00', 'yn' => 1, 'sel' => 'c', 'usr' => 1, 'tags' => [], 'memo' => 'null'],
            ['text' => '10', 'code' => '10', 'qty' => '007', 'num' => '007', 'price' => '0', 'yn' => true, 'sel' => '', 'memo' => '{"a":{"b":1}}'],
            ['text' => 'été', 'code' => 'ETE', 'qty' => '10A', 'num' => '10 ', 'price' => 'abc', 'day' => '2024-02-31', 'at' => ['date' => '2024-05-06 07:08:09.000000', 'timezone' => 'Asia/Tokyo'], 'tags' => ['c', 'a'], 'usr' => '99999999999'],
            ['text' => 5, 'code' => true, 'qty' => '', 'num' => '', 'price' => '', 'day' => '', 'memo' => ['x' => 1, 'y' => [1, 2]]],
            [],
            ['text' => '日本/東京', 'code' => 'a/b"c', 'code-h' => "t\ta\\b", 'sel' => 'b', 'day' => '2024-01-02', 'memo' => 'http://e.com/x?a=1&b=<b>'],
            ['text' => str_repeat('長', 300), 'code' => str_repeat('k', 300), 'sel' => str_repeat('z', 300), 'qty' => '-5', 'num' => '-5', 'price' => '-12.5'],
            ['unknown' => 'u', 'text' => 'true', 'code' => 'true', 'qty' => '1', 'num' => '123456789012345678'],
        ];
    }

    /**
     * The three tables with the same rows (the ids are the same in each).
     *
     * @return array<string, CustomTable>
     */
    private function tables(): array
    {
        if (self::$tables === null) {
            $columns = [];
            foreach (self::COLUMNS as $name => [$type, $options]) {
                $columns[] = [$name, $type, $options];
            }
            $names = [];
            foreach (['json', 'copy', 'only'] as $kind) {
                $names[$kind] = 'hyb_vp_' . $kind . '_' . strtolower(\Illuminate\Support\Str::random(6));
                $table = $this->newTable($names[$kind], $columns);
                if ($kind !== 'json') {
                    $this->toPhysicalRead($table);
                }
                if ($kind !== 'json') {
                    // the indexes of the search columns, as a site has them
                    $table = $this->freshTable($names[$kind]);
                    foreach ($table->custom_columns_cache as $column) {
                        if (boolval($column->index_enabled)) {
                            app(StorageAutoIndexer::class)->ensureSearchIndex($table, $column);
                        }
                    }
                }
                if ($kind === 'only') {
                    DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::CLEANED]);
                }
            }
            \Exceedone\Exment\Model\System::clearCache();
            self::$tables = $names;
        }
        $this->isolatedStorageSetUp();
        \Exceedone\Exment\Model\System::clearCache();
        $tables = array_map(fn ($name) => CustomTable::getEloquent($name), self::$tables);
        $this->assertFalse(ShadowlessQuery::appliesTo($tables['json']));
        $this->assertFalse(ShadowlessQuery::appliesTo($tables['copy']));
        $this->assertTrue(ShadowlessQuery::appliesTo($tables['only']));
        foreach ($tables as $kind => $table) {
            $db = getDBTableName($table);
            DB::table($db)->delete();
            foreach ($this->rows() as $i => $row) {
                DB::table($db)->insert(['id' => $i + 1, 'suuid' => 'vp' . $i, 'value' => json_encode((object)$row), 'created_at' => '2024-01-01', 'updated_at' => '2024-01-01']);
                if ($kind === 'copy') {
                    StorageBulkWrite::projectRow($table, $db, $i + 1);
                }
            }
        }
        return $tables;
    }

    /**
     * The answer of a query on a table as a text ("refused": the database or Laravel refuses it).
     *
     * @param \Closure(Builder, string): mixed $ask
     */
    private function answer(CustomTable $table, \Closure $ask): string
    {
        $db = getDBTableName($table);
        try {
            $answer = $ask(DB::table($db), $db);
        } catch (StorageConversionException $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            return 'refused';
        }
        return str_replace($db, 'T', strval(json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, \Closure(Builder, string): mixed> $cases
     */
    private function assertSameAnswers(array $cases): void
    {
        $tables = $this->tables();
        $found = 0;
        foreach ($cases as $name => $ask) {
            $json = $this->answer($tables['json'], $ask);
            $this->assertSame($json, $this->answer($tables['copy'], $ask), "$name: the table with the copy");
            $this->assertSame($json, $this->answer($tables['only'], $ask), "$name: the table without the copy");
            $found += in_array($json, ['[]', 'refused', 'null', '0'], true) ? 0 : 1;
        }
        $this->assertGreaterThan(count($cases) / 2, $found, 'most questions have an answer');
    }

    /** @return array<int, mixed> */
    private static function ids(Builder $query): array
    {
        return $query->orderBy('id')->pluck('id')->all();
    }

    /** @return array<int, array<string, mixed>> */
    private static function got(Builder $query): array
    {
        return array_map(fn ($row) => (array)$row, $query->get()->all());
    }

    public function testTheConditionsFindTheSameRows(): void
    {
        $cases = [];
        foreach (self::VALUES as $column => $values) {
            $key = "value->$column";
            foreach ($values as $value) {
                $label = $column . ' ' . json_encode($value, JSON_UNESCAPED_UNICODE);
                foreach (['=', '<>', '<', '>=', 'like'] as $operator) {
                    $cases["$label $operator"] = fn ($q) => self::ids($q->where($key, $operator, $value));
                }
                $cases["$label not"] = fn ($q) => self::ids($q->whereNot($key, $value));
                $cases["$label json contains"] = fn ($q) => self::ids($q->whereJsonContains($key, $value));
            }
            $texts = array_values(array_filter($values, 'is_string'));
            $cases["$column in"] = fn ($q) => self::ids($q->whereIn($key, $texts));
            $cases["$column in one"] = fn ($q) => self::ids($q->whereIn($key, [$texts[0]]));
            $cases["$column in, numbers too"] = fn ($q) => self::ids($q->whereIn($key, array_merge($texts, [10])));
            $cases["$column not in"] = fn ($q) => self::ids($q->whereNotIn($key, $texts));
            $cases["$column not in one"] = fn ($q) => self::ids($q->whereNotIn($key, [$texts[0]]));
            $cases["$column in numbers"] = fn ($q) => self::ids($q->whereIntegerInRaw($key, [1, 10]));
            $cases["$column between"] = fn ($q) => self::ids($q->whereBetween($key, [min($texts), max($texts)]));
            $cases["$column not between"] = fn ($q) => self::ids($q->whereNotBetween($key, [min($texts), max($texts)]));
            $cases["$column null"] = fn ($q) => self::ids($q->whereNull($key));
            $cases["$column not null"] = fn ($q) => self::ids($q->whereNotNull($key));
            $cases["$column has the key"] = fn ($q) => self::ids($q->whereJsonContainsKey($key));
            $cases["$column json without"] = fn ($q) => self::ids($q->whereJsonDoesntContain($key, $texts[0]));
            $cases["$column length"] = fn ($q) => self::ids($q->whereJsonLength($key, '>', 0));
            $cases["$column of a day"] = fn ($q) => self::ids($q->whereDate($key, '2024-01-02'));
            $cases["$column or"] = fn ($q) => self::ids($q->where('id', 1)->orWhere($key, $texts[0])->orWhereNull($key));
        }
        $cases['nested'] = fn ($q) => self::ids($q->where(fn ($w) => $w->where('value->sel', 'a')->orWhere(fn ($x) => $x->whereNull('value->day')->where('value->qty', '-5'))));
        $cases['not nested'] = fn ($q) => self::ids($q->whereNot(fn ($w) => $w->where('value->code', 'a-1')->orWhere('value->sel', '<>', 'A')));
        $cases['array'] = fn ($q) => self::ids($q->where(['value->sel' => 'a', 'value->qty' => '10']));
        $cases['below the column'] = fn ($q) => self::ids($q->where('value->memo->x', 1));
        $cases['below the column, in a list'] = fn ($q) => self::ids($q->where('value->memo->y[1]', 2));
        $cases['the first of a list'] = fn ($q) => self::ids($q->where('value->tags[0]', 'a'));
        $cases['two columns'] = fn ($q) => self::ids($q->whereColumn('value->text', 'value->code'));
        $cases['a column and the id'] = fn ($q) => self::ids($q->whereColumn('value->qty', '>', 'id'));
        $cases['exists'] = fn ($q) => $q->where('value->text', 'Alpha')->exists();
        $this->assertSameAnswers($cases);
    }

    public function testTheSortsGroupsAndSelectsAreTheSame(): void
    {
        $cases = [];
        foreach (array_keys(self::VALUES) as $column) {
            $key = "value->$column";
            $cases["$column asc"] = fn ($q) => self::ids($q->orderBy($key));
            $cases["$column desc"] = fn ($q) => self::ids($q->orderByDesc($key));
            // the name of the result too
            $cases["$column select"] = fn ($q) => self::got($q->orderBy('id')->select('id', $key));
            $cases["$column select as"] = fn ($q) => $q->orderBy('id')->select("$key as v")->pluck('v')->all();
            $cases["$column group"] = fn ($q) => self::got($q->select("$key as v")->selectRaw('count(*) as n')->groupBy($key)->orderBy($key));
            $cases["$column distinct"] = fn ($q) => $q->select("$key as v")->distinct()->get()->count();
            $cases["$column distinct, sorted"] = fn ($q) => self::got($q->select("$key as v")->distinct()->orderBy($key));
            $cases["$column count of distinct"] = fn ($q) => $q->distinct()->count($key);
            foreach (['max', 'min', 'sum', 'count'] as $aggregate) {
                $cases["$column $aggregate"] = fn ($q) => $q->{$aggregate}($key);
            }
        }
        $this->assertSameAnswers($cases);
    }

    public function testTheJoinsAliasesAndSubqueriesAreTheSame(): void
    {
        $this->assertSameAnswers([
            'qualified' => fn ($q, $db) => $q->where("$db.value->text", 'Alpha')->orderBy("$db.value->num")->pluck("$db.id")->all(),
            'alias' => fn ($q, $db) => DB::table("$db as a")->where('a.value->text', 'Alpha')->orderByDesc('a.value->qty')->pluck('a.id')->all(),
            'the table twice' => fn ($q, $db) => self::got(DB::table("$db as a")->join("$db as b", 'a.value->qty', '=', 'b.value->num')->orderBy('a.id')->orderBy('b.id')->select('a.id', 'b.id as other', 'a.value->text as at', 'b.value->text as bt')),
            'left join with a condition' => fn ($q, $db) => self::got(DB::table("$db as a")->leftJoin("$db as b", fn ($j) => $j->on('a.id', '=', 'b.value->usr')->where('b.value->sel', 'a'))->orderBy('a.id')->orderBy('b.id')->select('a.id', 'b.id as other')),
            'joined to another table' => fn ($q, $db) => DB::table('login_users')->join($db, 'login_users.id', '=', 'value->usr')->orderBy("$db.id")->pluck("$db.id")->all(),
            'in a subquery' => fn ($q, $db) => self::ids(DB::table($db)->whereIn('value->qty', fn ($s) => $s->from($db)->select('value->num')->where('value->code', 'A-1'))),
            'exists, the outer table' => fn ($q, $db) => DB::table("$db as a")->whereExists(fn ($s) => $s->from("$db as b")->whereColumn('b.value->num', 'a.value->qty')->where('b.value->sel', 'b'))->orderBy('a.id')->pluck('a.id')->all(),
            'exists, the outer table not named' => fn ($q, $db) => self::ids(DB::table($db)->whereExists(fn ($s) => $s->from('login_users')->whereColumn('login_users.id', 'value->usr'))),
            'not exists, a choice in capitals' => fn ($q, $db) => DB::table("$db as a")->whereNot(fn ($w) => $w->whereExists(fn ($s) => $s->from("$db as b")->whereColumn('b.id', 'a.id')->where('b.value->sel', 'A')))->orderBy('a.id')->pluck('a.id')->all(),
            'whereNotExists, a choice in capitals' => fn ($q, $db) => DB::table("$db as a")->whereNotExists(fn ($s) => $s->from("$db as b")->whereColumn('b.id', 'a.id')->where('b.value->sel', 'A'))->orderBy('a.id')->pluck('a.id')->all(),
            'or whereNotExists, a choice in capitals' => fn ($q, $db) => DB::table("$db as a")->where('a.id', 3)->orWhereNotExists(fn ($s) => $s->from("$db as b")->whereColumn('b.id', 'a.id')->where('b.value->sel', 'A'))->orderBy('a.id')->pluck('a.id')->all(),
            'exists, a choice in capitals' => fn ($q, $db) => DB::table("$db as a")->whereExists(fn ($s) => $s->from("$db as b")->whereColumn('b.id', 'a.id')->where('b.value->sel', 'A'))->orderBy('a.id')->pluck('a.id')->all(),
            'in a subquery, a choice in capitals' => fn ($q, $db) => self::ids(DB::table($db)->whereIn('id', DB::table($db)->where('value->sel', 'A')->select('id'))),
            'exists, not a choice in capitals' => fn ($q, $db) => DB::table("$db as a")->whereExists(fn ($s) => $s->from("$db as b")->whereColumn('b.id', 'a.id')->whereNot('b.value->sel', 'A'))->orderBy('a.id')->pluck('a.id')->all(),
            'from a subquery' => fn ($q, $db) => DB::query()->fromSub(DB::table($db)->select('id', 'value->text as t'), 's')->where('t', 'Alpha')->pluck('id')->all(),
            'joined to a subquery' => fn ($q, $db) => DB::table($db)->joinSub(DB::table($db)->select('value->sel as s')->selectRaw('count(*) as n')->groupBy('value->sel'), 'g', "$db.value->sel", '=', 'g.s')->orderBy("$db.id")->pluck('n', "$db.id")->all(),
            'union' => fn ($q, $db) => self::got(DB::table($db)->where('value->sel', 'a')->select('id', 'value->text as t')->union(DB::table($db)->where('value->sel', 'b')->select('id', 'value->text as t'))->orderBy('id')),
            'a page' => fn ($q, $db) => DB::table($db)->whereNotNull('value->text')->orderBy('value->text')->orderBy('id')->paginate(3, ['id'], 'p', 2)->pluck('id')->all(),
        ]);
        // and through the model
        $tables = $this->tables();
        $first = fn (string $kind) => $tables[$kind]->getValueModel()->query()->where('value->code', 'A-1')->orderBy('value->qty')->pluck('id')->all();
        $this->assertNotEmpty($first('json'));
        $this->assertSame($first('json'), $first('only'));
    }

    /** The first rows of a list sorted by a choice or a date with the search index: read by the index (MySQL). */
    public function testTheFirstRowsOfASortUseTheIndex(): void
    {
        $tables = $this->tables();
        // without the two values a typed column cannot hold (a text of 300 letters, a list): they are not in its order
        foreach ($tables as $table) {
            DB::table(getDBTableName($table))->whereIn('id', [5, 9])->delete();
        }
        foreach (['sel', 'at', 'day', 'num', 'code', 'text'] as $column) {
            foreach (['asc', 'desc'] as $direction) {
                $first = fn (string $kind) => DB::table(getDBTableName($tables[$kind]))->orderBy("value->$column", $direction)->orderBy('id')->limit(4)->pluck('id')->all();
                $this->assertSame($first('json'), $first('only'), "$column $direction");
            }
        }
        $query = fn (string $column) => DB::table(getDBTableName($tables['only']))->orderBy("value->$column")->limit(4);
        $mysql = \Exceedone\Exment\Services\Storage\PhysicalSchemaManager::driverFamily() === 'mysql';
        foreach (['sel' => $mysql, 'at' => $mysql, 'day' => false, 'num' => false, 'code' => false] as $column => $typed) {
            $this->assertSame($typed, !str_contains($query($column)->toSql(), 'json_'), $column);
        }
        // the rows a delete takes are the ones of the text
        $this->assertStringContainsString('json_unquote', $query('sel')->getGrammar()->compileDelete($query('sel')));
    }

    /**
     * The rows of a table after a write: the public value of each, and the ids the write marked.
     *
     * @return array<string, mixed>
     */
    private function state(CustomTable $table): array
    {
        $values = [];
        foreach ($table->getValueModel()->query()->orderBy('id')->get() as $row) {
            $value = array_filter((array)$row->value, fn ($v) => $v !== null);
            ksort($value);
            $values[$row->id] = $value;
        }
        return ['values' => $values, 'marked' => DB::table(getDBTableName($table))->where('updated_user_id', 77)->orderBy('id')->pluck('id')->all()];
    }

    /**
     * @param array<string, \Closure(Builder, string): mixed> $writes
     */
    private function assertSameWrites(array $writes): void
    {
        $tables = $this->tables();
        $names = array_column(Projection::plan($tables['only']), 1);
        foreach ($writes as $label => $write) {
            $states = [];
            foreach (['json', 'copy', 'only'] as $kind) {
                $db = getDBTableName($tables[$kind]);
                DB::beginTransaction();
                try {
                    $write(DB::table($db), $db);
                    $states[$kind] = $this->state($tables[$kind]);
                    if ($kind === 'copy') {
                        // the JSON and the typed columns say the same: each row can be saved
                        foreach ($tables[$kind]->getValueModel()->query()->get() as $row) {
                            $this->assertSame([], PublicValueResolver::divergentColumns($row), "$label: the copy");
                        }
                    }
                    if ($kind === 'only') {
                        foreach (DB::table($db)->pluck('value') as $json) {
                            $this->assertSame([], array_intersect(array_keys(Projection::decode($json) ?? []), $names), "$label: no copy in the JSON");
                        }
                    }
                } finally {
                    DB::rollBack();
                }
            }
            foreach (['copy', 'only'] as $kind) {
                $this->assertEquals($states['json'], $states[$kind], "$label ($kind)");
                $this->assertSame(json_encode($states['json']), json_encode($this->inOrderOf($states['json'], $states[$kind])), "$label ($kind): the types too");
            }
        }
    }

    /**
     * $b with its keys in the order of $a (a row lists its columns in another order).
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     * @return array<mixed>
     */
    private function inOrderOf(array $a, array $b): array
    {
        $out = [];
        foreach ($a as $key => $value) {
            $out[$key] = is_array($value) && is_array($b[$key] ?? null) ? $this->inOrderOf($value, $b[$key]) : ($b[$key] ?? null);
        }
        return $out + $b;
    }

    public function testDeleteAndUpdateTouchTheSameRows(): void
    {
        $writes = [];
        $wheres = [['text', '=', 'Alpha'], ['qty', '<', '5'], ['qty', '=', 7], ['code', '=', 'A-1'], ['num', '<>', '10'], ['price', '=', '12.5'], ['sel', '<>', 'a'], ['day', 'like', '2024%'], ['usr', '=', '1'], ['text', '=', '']];
        foreach ($wheres as [$column, $operator, $value]) {
            $label = "$column $operator $value";
            $writes["delete $label"] = fn ($q) => $q->where("value->$column", $operator, $value)->delete();
            $writes["mark $label"] = fn ($q) => $q->where("value->$column", $operator, $value)->update(['updated_user_id' => 77]);
            $writes["write $label"] = fn ($q) => $q->where("value->$column", $operator, $value)->update(['value->text' => 'new', 'updated_user_id' => 77]);
        }
        $writes['delete the first two'] = fn ($q) => $q->whereNotNull('value->qty')->orderBy('value->qty')->orderBy('id')->limit(2)->delete();
        $writes['write the first two'] = fn ($q) => $q->orderByDesc('value->qty')->orderBy('id')->limit(2)->update(['value->text' => 'top']);
        $writes['write with a join'] = fn ($q, $db) => DB::table("$db as a")->join("$db as b", 'a.value->qty', '=', 'b.value->num')->where('b.value->sel', 'a')->update(['a.value->text' => 'j']);
        $writes['delete with a join'] = fn ($q, $db) => DB::table("$db as a")->join("$db as b", 'a.value->qty', '=', 'b.value->num')->where('b.value->sel', 'b')->delete();
        $writes['delete by a JSON condition'] = fn ($q) => $q->whereJsonContains('value->text', '日本/東京')->delete();
        $writes['delete by its opposite'] = fn ($q) => $q->whereJsonDoesntContain('value->text', '日本/東京')->delete();
        $writes['delete the last choice'] = fn ($q) => $q->orderByDesc('value->sel')->orderBy('id')->limit(2)->delete();
        $writes['delete the last date'] = fn ($q) => $q->orderByDesc('value->at')->orderBy('id')->limit(2)->delete();
        $writes['write the column of the condition'] = fn ($q) => $q->where('value->qty', '10')->update(['value->qty' => '11', 'value->price' => 7]);
        $this->assertSameWrites($writes);
    }

    public function testAnUpdateWritesTheTypedColumn(): void
    {
        $given = [
            'text' => ['n', '', null, 5, true, 1.5, "q\"'\\ é日😀"], 'qty' => ['12', 12, null, '', '007'], 'price' => ['1.50', '1.5', 2, 2.5, null, '1.123456789'],
            'day' => ['2025-01-01', null, '2025-01-01 10:00:00', ''], 'at' => ['2025-01-01 01:02:03', new \DateTimeImmutable('2025-02-03 04:05:06')], 'yn' => [1, '1', true, false], 'usr' => ['1', 2, null],
            'tm' => ['10:00', '10:00:00'], 'code-h' => ['h'], 'sel' => ['b'], 'unknown' => ['z'],
        ];
        $writes = [];
        foreach ($given as $column => $values) {
            foreach ($values as $i => $value) {
                $writes["$column #$i"] = fn ($q) => $q->where('id', '<', 7)->update(["value->$column" => $value]);
            }
        }
        $writes['two columns and one that stays in the JSON'] = fn ($q) => $q->update(['value->qty' => 3, 'value->text' => 'x', 'value->unknown' => 'y']);
        // a null empties a column; the keys of a row without a value may be left out
        $all = array_fill_keys(array_diff(array_keys(self::COLUMNS), ['tags']), null);
        $writes['the whole value'] = fn ($q) => $q->where('id', 1)->update(['value' => json_encode(['text' => 'W', 'qty' => 4, 'tags' => ['a'], 'unknown' => 1] + $all)]);
        $writes['the whole value as an array'] = fn ($q) => $q->where('id', 1)->update(['value' => ['text' => '日本', 'qty' => 4] + $all]);
        $writes['the whole value, with the name of the table'] = fn ($q, $db) => $q->where('id', 1)->update(["$db.value" => json_encode(['text' => 'W'] + $all)]);
        $writes['null for the whole value'] = fn ($q) => $q->where('id', 1)->update(['value' => null]);
        $writes['null for every row'] = fn ($q) => $q->update(['value' => null]);
        $writes['a Stringable'] = fn ($q) => $q->where('id', 1)->update(['value' => \Illuminate\Support\Str::of(strval(json_encode(['text' => 'S'] + $all)))]);
        $writes['a Stringable for a column'] = fn ($q) => $q->where('id', 1)->update(['value->text' => \Illuminate\Support\Str::of('S')]);
        $writes['the whole value of a row without values'] = fn ($q) => $q->where('id', 7)->update(['value' => '{"text":"W"}']);
        $this->assertSameWrites($writes);

        // the row can be saved after it
        $table = $this->tables()['only'];
        DB::table(getDBTableName($table))->where('id', 1)->update(['value->text' => 'by a plugin', 'value->qty' => 5]);
        /** @var CustomValue $row */
        $row = $table->getValueModel()->query()->find(1);
        $row->setValue('sel', 'b')->save();
        $row = $table->getValueModel()->query()->find(1);
        $this->assertSame(['by a plugin', '5', 'b', '12.5'], array_map('strval', [$row->value['text'], $row->value['qty'], $row->value['sel'], $row->value['price']]));
    }

    /** A row written around Exment before (its value in the JSON only) can be saved again once the column is written. */
    public function testAnUpdateTakesAnOldKeyOutOfTheJson(): void
    {
        $table = $this->tables()['only'];
        $db = getDBTableName($table);
        DB::statement("update `$db` set `value` = json_set(`value`, '$.\"text\"', 'around') where id = 1");
        DB::table($db)->where('id', 1)->update(['value->text' => 'now']);
        $this->assertArrayNotHasKey('text', Projection::decode(DB::table($db)->where('id', 1)->value('value')) ?? []);
        $row = $table->getValueModel()->query()->find(1);
        $this->assertSame('now', $row->value['text']);
        $row->setValue('sel', 'c')->save();
        $this->assertSame('c', $table->getValueModel()->query()->find(1)->value['sel']);
    }

    public function testAWriteThatCannotBeTranslatedIsRefused(): void
    {
        $tables = $this->tables();
        $refused = [
            'a value of another type' => ['qty', fn ($q) => $q->update(['value->qty' => 'abc'])],
            'too long' => ['sel', fn ($q) => $q->update(['value->sel' => str_repeat('x', 256)])],
            'a list' => ['text', fn ($q) => $q->update(['value->text' => ['a']])],
            'increment' => ['qty', fn ($q) => $q->increment('value->qty')],
            'SQL' => ['qty', fn ($q) => $q->update(['value->qty' => DB::raw('1')])],
            'below the column' => ['memo', fn ($q) => $q->update(['value->memo->x' => 1])],
        ];
        foreach (['copy', 'only'] as $kind) {
            $before = $this->state($tables[$kind]);
            foreach ($refused as $label => [$column, $write]) {
                try {
                    $write(DB::table(getDBTableName($tables[$kind])));
                    $this->fail("$label ($kind): refused");
                } catch (StorageConversionException $ex) {
                    $this->assertStringContainsString("value->$column of the table " . $tables[$kind]->table_name, $ex->getMessage(), $label);
                    $this->assertStringContainsString("setValue('$column'", $ex->getMessage(), $label);
                }
            }
            $this->assertEquals($before, $this->state($tables[$kind]), "nothing changed ($kind)");
        }
    }

    /** `increment` and `column + number` of a number: as on a JSON table, on both sides. */
    public function testANumberIsAddedToAsOnAJsonTable(): void
    {
        $tables = $this->tables();
        // @phpstan-ignore argument.type (the quoted name of the column)
        $plus = fn (string $key) => DB::raw(DB::getQueryGrammar()->wrap($key) . ' + 10');
        $adds = [
            'increment' => fn ($q, $key) => $q->increment($key),
            'decrement by 3' => fn ($q, $key) => $q->decrement($key, 3),
            'by a negative number' => fn ($q, $key) => $q->increment($key, -4),
            'with another column' => fn ($q, $key) => $q->increment($key, 2, ['value->text' => 'added']),
            'written as SQL' => fn ($q, $key) => $q->update([$key => $plus($key)]),
            'the first rows' => fn ($q, $key) => $q->orderBy('id')->limit(1)->update([$key => $plus($key)]),
        ];
        foreach (['qty' => ['12', 12, '007', '', null], 'price' => ['12.50', 1.5, '0', '', null], 'num' => ['12']] as $column => $values) {
            foreach ($values as $value) {
                $all = $adds + ($column === 'price' ? ['a part' => fn ($q, $key) => $q->increment($key, 2.25), 'a third' => fn ($q, $key) => $q->increment($key, 10 / 3), 'very small' => fn ($q, $key) => $q->decrement($key, 0.00000123), 'written 1.0E-5' => fn ($q, $key) => $q->increment($key, 1.0E-5)] : []);
                foreach ($all as $label => $add) {
                    $results = [];
                    foreach ($tables as $kind => $table) {
                        $db = getDBTableName($table);
                        $key = "value->$column";
                        DB::beginTransaction();
                        // a column without a value has no key in the JSON, as a save writes it
                        $json = array_merge(array_fill_keys(array_column(Projection::plan($tables['only']), 1), null), ['text' => 't', 'qty' => '5', 'price' => '5', 'num' => '5'], [$column => $value]);
                        DB::table($db)->where('id', 1)->update(['value' => json_encode($kind === 'only' ? $json : array_filter($json, fn ($v) => $v !== null))]);
                        $affected = $add(DB::table($db)->where('id', 1), $key);
                        $row = $table->getValueModel()->query()->find(1);
                        if ($kind === 'copy') {
                            $this->assertSame([], PublicValueResolver::divergentColumns($row), "$column $label");
                        }
                        $shown = array_filter(array_intersect_key((array)$row->value, array_flip(['text', 'qty', 'price', 'num'])), fn ($v) => $v !== null && $v !== '');
                        $results[$kind] = [$value === null ? null : $affected, array_map(fn ($v) => is_numeric($v) ? round(floatval($v), 8) : $v, $shown)];
                        $this->assertNull(json_decode(strval(DB::table($db)->where('id', 1)->value($kind === 'json' ? 'suuid' : 'value_original')), true)[$column] ?? null, 'the old text is gone');
                        $row->setValue('sel', 'c')->save();
                        DB::rollBack();
                    }
                    ksort($results['json'][1]);
                    foreach (['copy', 'only'] as $kind) {
                        ksort($results[$kind][1]);
                        $this->assertSame($results['json'], $results[$kind], "$column " . json_encode($value) . " $label ($kind)");
                    }
                }
            }
        }
        // refused: a row with a text that is no number, a part of a whole number, a column that is no number
        foreach (['copy', 'only'] as $kind) {
            $before = $this->state($tables[$kind]);
            foreach ([
                'the value of the row 5 is not a number' => fn ($q) => $q->where('id', 5)->increment('value->qty'),
                '1.5 cannot be added to a column of whole numbers' => fn ($q) => $q->where('id', 1)->increment('value->qty', 1.5),
                'only a column of numbers' => fn ($q) => $q->where('id', 1)->increment('value->usr'),
                'too large' => fn ($q) => $q->where('id', 1)->increment('value->price', 1.0E+15),
                'an SQL expression' => fn ($q) => $q->where('id', 1)->update(['value->qty' => DB::raw('id + 1')]),
            ] as $i => $write) {
                try {
                    $write(DB::table(getDBTableName($tables[$kind])));
                    $this->fail("$kind $i");
                } catch (StorageConversionException $ex) {
                    $this->assertStringContainsString($i, $ex->getMessage());
                }
            }
            $this->assertEquals($before, $this->state($tables[$kind]), $kind);
        }
    }

    /** While a table is being converted it still reads its JSON: every update goes there, and to the typed column when it can. */
    public function testATableBeingConvertedTakesEveryUpdate(): void
    {
        $name = 'hyb_vp_dual_' . strtolower(\Illuminate\Support\Str::random(6));
        $table = $this->newTable($name, [['qty', ColumnType::INTEGER, []], ['text', ColumnType::TEXT, []]]);
        app(\Exceedone\Exment\Services\Storage\PhysicalSchemaManager::class)->provision($table);
        app(\Exceedone\Exment\Services\Storage\StorageTransitions::class)->startDualWrite($table);
        $table = $this->freshTable($name);
        $db = getDBTableName($table);
        $qty = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('qty', $table));
        DB::table($db)->insert(['id' => 1, 'suuid' => 'dual', 'value' => '{"qty":"1","text":"a"}']);
        $this->assertEquals(1, DB::table($db)->where('id', 1)->value($qty));
        $this->assertSame(1, DB::table($db)->where('value->text', 'a')->update(['value->qty' => '2']));
        $this->assertEquals(2, DB::table($db)->where('id', 1)->value($qty));
        DB::table($db)->where('id', 1)->update(['value->qty' => 'abc']);
        $this->assertSame('abc', $table->getValueModel()->query()->find(1)->value['qty']);
        DB::table($db)->where('id', 1)->update(['value->qty' => '3', 'value->text' => 'b']);
        $row = (array)DB::table($db)->where('id', 1)->first();
        $this->assertEquals(3, $row[$qty]);
        $this->assertNull($row[PhysicalNaming::VALUE_ORIGINAL]);
        $this->assertSame(['qty' => '3', 'text' => 'b'], Projection::decode($row['value']));
    }

    public function testAPlainValueOfAnEncryptedColumnIsRefused(): void
    {
        $table = $this->tables()['only'];
        $db = getDBTableName($table);
        $column = CustomColumn::getEloquent('code-h', $table);
        $column->setOption('encrypted', '1');
        try {
            foreach ([
                fn () => DB::table($db)->where('id', 1)->update(['value->code-h' => 'plain']),
                fn () => DB::table($db)->insert(['id' => 60, 'suuid' => 'enc', 'value' => '{"code-h":"plain"}']),
                fn () => DB::table($db)->insert(['id' => 60, 'suuid' => 'enc', 'value' => '{"text":"t"}', PhysicalNaming::stagingColumn($column) => 'plain']),
                fn () => DB::table($db)->insert(['id' => 60, 'suuid' => 'enc', 'value' => '{}', PhysicalNaming::stagingColumn($column) => 'plain']),
                fn () => DB::table($db)->insert(['id' => 60, 'suuid' => 'enc', 'value' => '{"tags":["a"]}', PhysicalNaming::stagingColumn($column) => 'plain']),
                fn () => DB::table($db)->where('id', 1)->update(['value' => '{}', PhysicalNaming::stagingColumn($column) => 'plain']),
            ] as $write) {
                try {
                    $write();
                    $this->fail('refused');
                } catch (StorageConversionException $ex) {
                    $this->assertStringContainsString('encrypted', $ex->getMessage());
                    $this->assertStringNotContainsString('plain', $ex->getMessage());
                }
            }
            DB::table($db)->where('id', 1)->update(['value->code-h' => EncryptedValue::PREFIX . 'x']);
            $this->assertSame(EncryptedValue::PREFIX . 'x', DB::table($db)->where('id', 1)->value(PhysicalNaming::stagingColumn($column)));
        } finally {
            \Exceedone\Exment\Model\System::clearCache();
        }
    }

    public function testAnInsertWithTheWholeValueIsSplit(): void
    {
        $row = '{"text":"ins","qty":"3","price":1.5,"tags":["b"],"sel":"a","unknown":1}';
        $this->assertSameWrites([
            'one row' => fn ($q) => $q->insert(['id' => 50, 'suuid' => 'i1', 'value' => $row]),
            'rows' => fn ($q) => $q->insert([['id' => 51, 'suuid' => 'i1', 'value' => $row], ['id' => 52, 'suuid' => 'i2', 'value' => '{"unknown":1}'], ['id' => 53, 'suuid' => 'i3', 'value' => null]]),
            'insertGetId' => function ($q) use ($row) {
                $this->assertEquals(54, $q->insertGetId(['id' => 54, 'suuid' => 'g', 'value' => $row]));
            },
            'a Stringable' => fn ($q) => $q->insert(['id' => 56, 'suuid' => 's', 'value' => \Illuminate\Support\Str::of($row)]),
            'insertOrIgnore' => function ($q) {
                $this->assertSame(1, $q->insertOrIgnore([['id' => 1, 'suuid' => 'x', 'value' => '{"text":"no"}'], ['id' => 55, 'suuid' => 'y', 'value' => '{"text":"yes"}']]));
            },
        ]);
    }

    /**
     * The values of the row 1 of a table and of every other row, as the screens show them.
     *
     * @return array<int, array<string, mixed>>
     */
    private function shown(CustomTable $table): array
    {
        return $this->state($table)['values'];
    }

    /** What a plugin of Exment 7 does: read `value` with DB::table(), change one key, write the whole back. */
    public function testReadChangeWriteNeverEmptiesTheOtherColumns(): void
    {
        foreach ($this->tables() as $kind => $table) {
            $db = getDBTableName($table);
            $before = $this->shown($table);
            $write = function ($query, array $change) use ($db) {
                $value = json_decode(strval(DB::table($db)->where('id', 1)->value('value')), true);
                return $query->update(['value' => json_encode(array_merge($value, $change))]);
            };
            foreach ([
                'the row' => fn () => $write(DB::table($db)->where('id', 1), ['text' => 'changed']),
                'by an alias' => fn () => $write(DB::table("$db as a")->where('a.value->code', 'A-1')->where('a.id', 1), ['text' => 'changed']),
                'the first of a sort' => fn () => $write(DB::table($db)->where('id', 1)->orderBy('id')->limit(1), ['text' => 'changed']),
                'by the model query' => fn () => $write($table->getValueModel()->query()->where('id', 1), ['text' => 'changed']),
                'updateOrInsert' => fn () => DB::table($db)->updateOrInsert(['id' => 1], ['value' => json_encode(array_merge(json_decode(strval(DB::table($db)->where('id', 1)->value('value')), true), ['text' => 'changed']))]),
            ] as $label => $change) {
                DB::beginTransaction();
                try {
                    DB::table($db)->where('id', 2)->update(['value->memo' => 'before']);
                    try {
                        $change();
                        $this->assertNotSame('only', $kind, "$label: refused on a table without the copy");
                    } catch (StorageConversionException $ex) {
                        $this->assertSame('only', $kind, "$label: " . $ex->getMessage());
                        $this->assertStringContainsString($table->table_name, $ex->getMessage());
                        $this->assertStringContainsString('code', $ex->getMessage());
                        $this->assertStringContainsString("update(['value->", $ex->getMessage());
                    }
                    $after = $this->shown($table);
                    $this->assertSame($kind === 'only' ? $before[1]['text'] : 'changed', $after[1]['text'], "$label ($kind)");
                    unset($after[1]['text'], $after[2]['memo']);
                    $rest = $before;
                    unset($rest[1]['text'], $rest[2]['memo']);
                    $this->assertEquals($rest, $after, "$label ($kind): every other column of every row");
                } finally {
                    DB::rollBack();
                }
            }

            // a multi-valued column is in the JSON of every table
            $write(DB::table($db)->where('id', 1), ['tags' => ['c']]);
            $after = $this->shown($table);
            $this->assertSame(['c'], $after[1]['tags'], $kind);
            unset($after[1]['tags']);
            $rest = $before;
            unset($rest[1]['tags']);
            $this->assertEquals($rest, $after, "a multi-valued column ($kind): every other column");
        }
    }

    /** A value that only value_original holds, a row in the trash, several rows with one that would lose a value. */
    public function testEveryRowOfTheUpdateIsLookedAt(): void
    {
        $table = $this->tables()['only'];
        $db = getDBTableName($table);
        $names = array_diff(array_keys(self::COLUMNS), ['tags']);
        $without = fn (string $name) => json_encode(array_fill_keys(array_diff($names, [$name]), null));
        DB::table($db)->where('id', 1)->update(['deleted_at' => '2024-01-01']);
        foreach ([
            // the text of 300 letters in a choice, "10A" in a number
            [9, 'sel'], [5, 'qty'], [1, 'code'],
        ] as [$id, $name]) {
            $before = $this->shown($table);
            foreach ([DB::table($db)->where('id', $id), DB::table($db)->whereIn('id', [7, $id])] as $query) {
                try {
                    $query->update(['value' => $without($name)]);
                    $this->fail("$name of the row $id: refused");
                } catch (StorageConversionException $ex) {
                    $this->assertContains($name, $ex->details()['missing'] ?? []);
                    $this->assertStringContainsString('null', $ex->reason());
                }
            }
            $this->assertEquals($before, $this->shown($table));
        }
        $this->assertSame(1, DB::table($db)->where('id', 7)->update(['value' => '{"text":"alone"}']));
    }

    /** The value as the model gives it is whole: changed and saved, or written back, the other columns stay. */
    public function testTheValueOfTheModelIsWhole(): void
    {
        foreach ($this->tables() as $kind => $table) {
            $db = getDBTableName($table);
            $before = $this->shown($table);
            $model = fn (int $id) => $table->getValueModel()->query()->find($id);
            foreach ([
                // as ExmentPM's upgrade does
                'value assigned' => function () use ($model) {
                    $row = $model(1);
                    $value = (array)$row->value;
                    $value['text'] = 'changed';
                    $row->saved_notify(false);
                    $row->value = $value;
                    $row->save();
                },
                'setValue of the whole' => function () use ($model) {
                    $row = $model(1);
                    $row->setValue(array_merge((array)$row->value, ['text' => 'changed']))->save();
                },
                'the whole written with DB::table()' => fn () => DB::table($db)->where('id', 1)->update(['value' => json_encode(array_merge((array)$model(1)->value, ['text' => 'changed']))]),
            ] as $label => $change) {
                DB::beginTransaction();
                try {
                    $change();
                    $after = $this->shown($table);
                    $this->assertSame('changed', $after[1]['text'], "$label ($kind)");
                    $rest = $before;
                    unset($rest[1]['text'], $after[1]['text']);
                    $this->assertEquals(array_map(fn ($v) => array_map(fn ($x) => is_scalar($x) ? strval($x) : $x, $v), $rest), array_map(fn ($v) => array_map(fn ($x) => is_scalar($x) ? strval($x) : $x, $v), $after), "$label ($kind): every other column");
                } finally {
                    DB::rollBack();
                }
            }
        }
    }

    /** A row read with every column of the table and put in as a new one, also with a key of its JSON changed. */
    public function testACopyOfARowKeepsItsValues(): void
    {
        foreach ($this->tables() as $kind => $table) {
            $db = getDBTableName($table);
            foreach ([[], ['text' => 'copied', 'qty' => 77]] as $change) {
                foreach ([1, 5, 9] as $id) {
                    $row = (array)DB::table($db)->where('id', $id)->first();
                    // not the index columns, which the database makes itself
                    $row = array_filter($row, fn ($name) => $name !== 'id' && !str_starts_with($name, 'column_'), ARRAY_FILTER_USE_KEY);
                    $row['suuid'] = 'cp' . $id . count($change);
                    $row['value'] = json_encode((object)array_merge((array)json_decode(strval($row['value']), true), $change));
                    $new = DB::table($db)->insertGetId($row);
                    $shown = $this->shown($table);
                    $this->assertEquals(array_merge($shown[$id], $change), $shown[$new], "row $id ($kind)");
                    // and saved by Exment
                    $table->getValueModel()->query()->find($new)->setValue('code', 'saved')->save();
                    // the whole row written back with a changed key
                    $row['value'] = json_encode((object)array_merge((array)json_decode(strval(DB::table($db)->where('id', $new)->value('value')), true), ['text' => 'again']));
                    $whole = array_filter((array)DB::table($db)->where('id', $new)->first(), fn ($name) => !str_starts_with($name, 'column_'), ARRAY_FILTER_USE_KEY);
                    DB::table($db)->where('id', $new)->update(['value' => $row['value']] + $whole);
                    $again = $this->shown($table)[$new];
                    $this->assertSame(['again', 'saved'], [$again['text'], $again['code']], "row $id written back ($kind)");
                    DB::table($db)->where('id', $new)->delete();
                }
            }
        }
    }

    /** `value` and typed columns named in one write: nothing given is emptied, two different values are refused. */
    public function testATypedColumnNamedNextToTheValueIsKept(): void
    {
        foreach (['copy', 'only'] as $kind) {
            $table = $this->tables()[$kind];
            $db = getDBTableName($table);
            $pcol = fn (string $name) => PhysicalNaming::stagingColumn(CustomColumn::getEloquent($name, $table));
            $shown = fn (int $id) => array_filter(array_intersect_key($this->shown($table)[$id], array_flip(['text', 'qty', 'price', 'day', 'sel', 'code'])), fn ($v) => $v !== null);
            $json = fn (int $id) => json_decode(strval(DB::table($db)->where('id', $id)->value('value')), true) ?? [];
            $now = ['created_at' => now(), 'updated_at' => now()];
            $insert = fn (array $row) => (int)DB::table($db)->insertGetId(['suuid' => short_uuid()] + $row + $now);

            // in an insert: the JSON does not name them
            foreach (['{}', '{"text":"t"}'] as $value) {
                $id = $insert(['value' => $value, $pcol('qty') => '12', $pcol('price') => '12.50000000', $pcol('day') => \Carbon\Carbon::parse('2024-01-02')]);
                $expected = (array)json_decode($value, true) + ['qty' => '12', 'price' => '12.5', 'day' => '2024-01-02'];
                $this->assertEquals($expected, $shown($id), "$kind $value");
                $this->assertEquals($kind === 'copy' ? $expected : [], array_filter(array_intersect_key($json($id), $expected)), "$kind $value: the JSON");
                $this->assertSame(1, DB::table($db)->where('id', $id)->where($pcol('qty'), '12')->count());
                $table->getValueModel()->query()->find($id)->setValue('code', 'saved')->save();
                $this->assertEquals($expected + ['code' => 'saved'], $shown($id));
            }
            // without `value`: the JSON copy is made of them
            $id = $insert([$pcol('qty') => '12', $pcol('text') => 'typed']);
            $this->assertEquals(['qty' => '12', 'text' => 'typed'], $shown($id), $kind);
            $this->assertEquals($kind === 'copy' ? ['qty' => '12', 'text' => 'typed'] : [], array_filter($json($id)), $kind);
            $table->getValueModel()->query()->find($id)->setValue('code', 'saved')->save();
            $this->assertEquals(['qty' => '12', 'text' => 'typed', 'code' => 'saved'], $shown($id));
            // two rows at once, one with the column and one with a null
            DB::table($db)->insert([
                ['suuid' => 'zzn1' . $kind, 'value' => '{"text":"a"}', $pcol('qty') => 5] + $now,
                ['suuid' => 'zzn2' . $kind, 'value' => '{"text":"b"}', $pcol('qty') => null] + $now,
            ]);
            $two = array_map('intval', DB::table($db)->whereIn('suuid', ['zzn1' . $kind, 'zzn2' . $kind])->orderBy('id')->pluck('id')->all());
            $this->assertEquals([['text' => 'a', 'qty' => '5'], ['text' => 'b']], array_map($shown, $two), $kind);

            // in an update, also with the name of the table in front
            foreach (['', "$db."] as $of) {
                $id = $insert(['value' => '{"text":"t","qty":"1"}']);
                DB::table($db)->where('id', $id)->update(['value' => '{"text":"u"}', $of . $pcol('qty') => 13]);
                $this->assertEquals(['text' => 'u', 'qty' => '13'], $shown($id), "$kind update $of");
                DB::table($db)->where('id', $id)->update(['value' => '{"text":"u"}', $of . $pcol('qty') => null]);
                $this->assertEquals(['text' => 'u'], $shown($id), "$kind emptied by name");
            }
            // a JSON without a single-valued column: the text kept in another form goes, the other columns stay
            if ($kind === 'only') {
                foreach (['{}' => null, '{"tags":["b"]}' => ['b']] as $value => $tags) {
                    $id = $insert(['value' => '{"text":"t","qty":"007","price":"1.50"}']);
                    $this->assertSame(1, DB::table($db)->where('id', $id)->update(['value' => $value, $pcol('qty') => '13']));
                    $this->assertEquals(['text' => 't', 'qty' => '13', 'price' => '1.50'], $shown($id), $value);
                    $this->assertSame($tags, $this->shown($table)[$id]['tags'] ?? null);
                    $this->assertSame(['price' => '1.50'], json_decode(DB::table($db)->where('id', $id)->value('value_original'), true));
                    $id = $insert(['value' => $value, $pcol('qty') => 13]);
                    $this->assertEquals(['qty' => '13'], $shown($id), $value);
                }
            }
            // both say the same
            $id = $insert(['value' => '{"price":"12.50","qty":"12"}', $pcol('price') => 12.5, $pcol('qty') => '12']);
            $this->assertEquals(['price' => '12.50', 'qty' => '12'], $shown($id), $kind);
            DB::table($db)->where('id', $id)->update([$pcol('qty') => '14', 'value->qty' => '14']);
            $this->assertEquals(['price' => '12.50', 'qty' => '14'], $shown($id), $kind);

            // two values, or a value that cannot be known or does not fit: refused, and nothing is changed
            $before = [DB::table($db)->count(), $shown($id)];
            foreach ([
                fn () => $insert(['value' => '{"qty":"12"}', $pcol('qty') => '13']),
                fn () => $insert(['value' => '{"qty":"12"}', $pcol('qty') => null]),
                fn () => $insert(['value' => '{"text":"t"}', $pcol('qty') => DB::raw('1 + 1')]),
                fn () => $insert(['value' => '{"text":"t"}', $pcol('qty') => '10A']),
                fn () => DB::table($db)->where('id', $id)->update(['value' => '{"qty":"12","price":"1"}', $pcol('qty') => '13']),
                fn () => DB::table($db)->where('id', $id)->update(['value->qty' => '12', $pcol('qty') => '13']),
                fn () => DB::table($db)->where('id', $id)->update([$pcol('qty') => '13', 'value->qty' => '12']),
                fn () => DB::table($db)->upsert([['id' => $id, 'suuid' => 'x', 'value' => '{}', $pcol('qty') => '13']], ['id']),
            ] as $i => $write) {
                try {
                    $write();
                    $this->fail("$kind $i: not refused");
                } catch (StorageConversionException $ex) {
                    $this->assertStringContainsString('write refused', $ex->getMessage());
                }
            }
            $this->assertSame($before, [DB::table($db)->count(), $shown($id)], $kind);
        }
    }

    /** On a table with the copy, a whole row read, changed in its JSON and written back changes both sides. */
    public function testAWholeRowWrittenBackIsNotTakenForASave(): void
    {
        foreach ($this->tables() as $kind => $table) {
            $db = getDBTableName($table);
            $row = array_filter((array)DB::table($db)->where('id', 1)->first(), fn ($name) => !str_starts_with($name, 'column_'), ARRAY_FILTER_USE_KEY);
            unset($row['id']);
            $row['value'] = json_encode((object)array_merge((array)json_decode(strval($row['value']), true), ['text' => 'back', 'qty' => '8']));
            DB::table($db)->where('id', 1)->update($row);
            $shown = $this->shown($table)[1];
            $this->assertSame(['back', '8', 'A-1'], [$shown['text'], strval($shown['qty']), $shown['code']], $kind);
            $table->getValueModel()->query()->find(1)->setValue('code', 'saved')->save();
            $this->assertSame('saved', $this->shown($table)[1]['code']);
        }
    }

    /** A plugin that writes with the query builder in an event of a save: looked at as any other write. */
    public function testAWriteInAnEventOfASaveIsLookedAt(): void
    {
        foreach ($this->tables() as $kind => $table) {
            $db = getDBTableName($table);
            $class = getModelName($table);
            $refused = 0;
            $class::updated(function ($row) use ($db, &$refused) {
                if ($row->id === 1) {
                    DB::table($db)->where('id', 2)->update(['value->text' => 'by the event']);
                    try {
                        DB::table($db)->where('id', 2)->update(['value' => '{"text":"alone"}']);
                    } catch (StorageConversionException $ex) {
                        $refused++;
                    }
                }
            });
            try {
                $table->getValueModel()->query()->find(1)->setValue('text', 'saved')->save();
            } finally {
                $class::flushEventListeners();
                $class::clearBootedModels();
            }
            $shown = $this->shown($table);
            $this->assertSame('saved', $shown[1]['text'], $kind);
            $this->assertSame($kind === 'only' ? 1 : 0, $refused, $kind);
            $this->assertSame($kind === 'only' ? 'by the event' : 'alone', $shown[2]['text'], $kind);
        }
    }

    /** The conditions of the caller stay in brackets, and an update of the first rows looks at those only. */
    public function testTheRowsLookedAtAreTheOnesOfTheUpdate(): void
    {
        $table = $this->tables()['only'];
        $db = getDBTableName($table);
        $empty = [];
        for ($i = 0; $i < 700; $i++) {
            $empty[] = ['id' => 1000 + $i, 'suuid' => 'e' . $i, 'value' => '{}', 'parent_id' => 5];
        }
        DB::table($db)->insert($empty);
        $before = $this->shown($table);
        // 700 rows that lose nothing, or a row that would
        try {
            DB::table($db)->where('parent_id', 5)->orWhere('id', 1)->update(['value' => '{"text":"x"}']);
            $this->fail('refused');
        } catch (StorageConversionException $ex) {
            $this->assertSame('1', $ex->details()['id'] ?? null);
        }
        $this->assertEquals($before, $this->shown($table));
        $this->assertSame(700, DB::table($db)->where('parent_id', 5)->orWhere('id', 7)->where('parent_id', 5)->update(['value' => '{"text":"x"}']));

        // the first row of the sort has no value; another row of the condition has
        $first = fn () => DB::table($db)->whereIn('id', [1, 7])->orderByDesc('id')->limit(1);
        $this->assertSame(1, $first()->update(['value' => '{"text":"first"}']));
        $shown = $this->shown($table);
        $this->assertSame(['first', 'Alpha', 'A-1'], [$shown[7]['text'], $shown[1]['text'], $shown[1]['code']]);
        try {
            DB::table($db)->whereIn('id', [1, 7])->orderBy('id')->limit(1)->update(['value' => '{"text":"first"}']);
            $this->fail('refused');
        } catch (StorageConversionException $ex) {
            $this->assertSame('1', $ex->details()['id'] ?? null);
        }
    }

    /**
     * A date written with slashes, as a save takes it: given back as it was written, as on a JSON table, and held by the
     * typed column, so the filter and the sort of a list find it. The same in a whole `value` and in an insert.
     */
    public function testADateWithSlashesIsKeptAndFound(): void
    {
        foreach (['copy', 'only'] as $kind) {
            $table = $this->tables()[$kind];
            $db = getDBTableName($table);
            foreach ([['day', '2027/02/01', '2027-02-01'], ['day', '2027/2/1', '2027-02-01'], ['at', '2027/02/01 10:00', '2027-02-01 10:00:00'], ['at', '2027/2/1', '2027-02-01 00:00:00'], ['day', '2027-2-1', '2027-02-01']] as [$name, $given, $normal]) {
                $all = (array)$table->getValueModel()->query()->find(1)->value;
                foreach ([
                    'a column' => fn () => DB::table($db)->where('id', 1)->update(["value->$name" => $given]),
                    'the whole' => fn () => DB::table($db)->where('id', 1)->update(['value' => json_encode([$name => $given] + $all)]),
                    'insert' => fn () => DB::table($db)->insert(['id' => 80, 'suuid' => 'sl', 'value' => json_encode([$name => $given])]),
                ] as $label => $write) {
                    DB::beginTransaction();
                    $write();
                    $id = $label === 'insert' ? 80 : 1;
                    $this->assertSame($given, $this->shown($table)[$id][$name], "$given, $label ($kind)");
                    $column = CustomColumn::getEloquent($name, $table);
                    $this->assertSame($normal, DB::table($db)->where('id', $id)->value(PhysicalNaming::stagingColumn($column)), "$given, $label ($kind)");
                    $this->assertSame([], PublicValueResolver::divergentColumns($table->getValueModel()->query()->find($id)));
                    $this->assertContains($id, DB::table($db)->where("value->$name", $given)->pluck('id')->map(fn ($found) => intval($found))->all());
                    // a save of another column keeps it found
                    $table->getValueModel()->query()->find($id)->setValue('memo', 'saved')->save();
                    $this->assertSame($normal, DB::table($db)->where('id', $id)->value(PhysicalNaming::stagingColumn($column)), "$given, saved ($kind)");
                    DB::rollBack();
                }
            }
            foreach (['x', '2026-02-30', '2026/13/01', '10:00'] as $no) {
                try {
                    DB::table($db)->where('id', 1)->update(['value->day' => $no]);
                    $this->fail("$no: refused");
                } catch (StorageConversionException $ex) {
                    $this->assertStringContainsString('does not fit', $ex->getMessage());
                }
            }
        }
    }

    /** The JSON copy is being written back: a whole value waits until it is done. */
    public function testAWholeValueIsRefusedWhileTheCopyIsWrittenBack(): void
    {
        $table = $this->tables()['only'];
        $db = getDBTableName($table);
        DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::REHYDRATING]);
        \Exceedone\Exment\Model\System::clearCache();
        \Exceedone\Exment\Model\System::clearRequestSession();
        try {
            foreach ([
                fn () => DB::table($db)->where('id', 1)->update(['value' => '{"text":"x"}']),
                fn () => DB::table($db)->insert(['id' => 90, 'suuid' => 'rh', 'value' => '{"text":"x"}']),
                fn () => DB::table($db)->where('id', 1)->update(['value->text' => 'x']),
            ] as $write) {
                try {
                    $write();
                    $this->fail('refused');
                } catch (StorageConversionException $ex) {
                    $this->assertSame('write refused: ' . strval(exmtrans('storage_conversion.message_being_converted', ['table' => strval($table->table_view_name)])), $ex->reason());
                }
            }
        } finally {
            DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::CLEANED]);
            \Exceedone\Exment\Model\System::clearCache();
        }
    }

    public function testAnExpressionOrAnUpsertOfTheWholeValueIsRefused(): void
    {
        foreach ($this->tables() as $kind => $table) {
            $db = getDBTableName($table);
            $before = $this->shown($table);
            $expression = DB::raw("json_set(value, '$.text', 'x')");
            foreach ([
                'update' => fn () => DB::table($db)->where('id', 1)->update(['value' => $expression]),
                'insert' => fn () => DB::table($db)->insert(['id' => 70, 'suuid' => 'ex', 'value' => DB::raw("json_object('text', 'x')")]),
                'upsert' => fn () => DB::table($db)->upsert([['id' => 1, 'suuid' => 'vp0', 'value' => '{"text":"x"}']], ['id']),
                'upsert without a single value' => fn () => DB::table($db)->upsert([['id' => 1, 'suuid' => 'vp0', 'value' => '{"tags":["a"]}']], ['id'], ['value']),
                'upsert of null' => fn () => DB::table($db)->upsert(['id' => 1, 'suuid' => 'vp0', 'value' => null], ['id']),
                'insertUsing' => fn () => DB::table($db)->insertUsing(['suuid', 'value'], DB::table($db)->where('id', 1)->select('suuid', 'value')),
                'insertOrIgnoreUsing' => fn () => DB::table($db)->insertOrIgnoreUsing(['suuid', 'value'], DB::table($db)->where('id', 1)->select('suuid', 'value')),
                'the whole and a column' => fn () => DB::table($db)->where('id', 1)->update(['value->text' => 'x', 'value' => '{"text":"x"}']),
            ] as $label => $write) {
                if ($kind === 'json') {
                    if ($label !== 'the whole and a column') {
                        DB::beginTransaction();
                        $write();
                        DB::rollBack();
                    }
                    continue;
                }
                try {
                    $write();
                    $this->fail("$label ($kind): refused");
                } catch (StorageConversionException $ex) {
                    $this->assertStringContainsString($table->table_name, $ex->getMessage());
                }
            }
            $this->assertEquals($before, $this->shown($table), $kind);
        }
    }

    /** The manual teaches create(['value->code' => ...]), and a plugin updates a record the same way. */
    public function testARecordIsMadeAndChangedByTheNamesOfItsValues(): void
    {
        foreach ($this->tables() as $kind => $table) {
            $class = getModelName($table);
            $made = $class::create(['value->text' => 'made', 'value->qty' => '7', 'value->tags' => ['a']]);
            $class::query()->find($made->id)->update(['value->day' => '2025-01-01']);
            $value = $class::query()->find($made->id)->value;
            $this->assertSame(['made', '7', ['a'], '2025-01-01'], [$value['text'], $value['qty'], $value['tags'], $value['day']], $kind);
        }
    }

    /** Off: the query is written as Laravel writes it, on every table. */
    public function testOffTheQueryIsAsItIsWritten(): void
    {
        $tables = $this->tables();
        $db = getDBTableName($tables['only']);
        $this->assertSame(1, DB::table($db)->where('value->code-h', 'x')->count());
        config(['exment.storage_value_path' => false]);
        $this->assertSame(0, DB::table($db)->where('value->code-h', 'x')->count());
        $this->assertStringContainsString('json_unquote(json_extract(`value`', DB::table($db)->where('value->text', 'a')->toSql());
        $this->assertNull(ValuePath::update(DB::table($db), ['value->text' => 'a']));
        $this->assertNull(ValuePath::insert(DB::table($db), [['value' => '{"text":"a"}']]));
    }

    /** Every other table, a multi-valued column and a name that is not a column: the SQL of Laravel. */
    public function testTheOtherQueriesAreWrittenAsBefore(): void
    {
        $tables = $this->tables();
        $plain = new \Illuminate\Database\Query\Grammars\MySqlGrammar(DB::connection());
        $written = function (string $db, string $a, string $b) {
            return [
                DB::table($db)->where("value->$a", 'x')->orWhereNull("value->$b")->orderBy("value->$a")->select('id', "value->$b", "value->$a as v"),
                DB::table("$db as t")->join('login_users as u', 'u.id', '=', "t.value->$a")->whereIn("t.value->$b", ['a', 'b'])->groupBy("t.value->$a")->select("t.value->$a"),
                DB::table($db)->whereNot("value->$a", 'x')->whereBetween("value->$b", [1, 2])->whereJsonContains("value->$a", 'x')->distinct()->select("value->$b"),
                DB::table($db)->whereNot(fn ($w) => $w->where("value->$a", '<', 1)->whereNotIn("value->$b", [1]))->limit(3),
            ];
        };
        $queries = array_merge(
            $written(getDBTableName($tables['json']), 'text', 'code'),
            $written(getDBTableName($tables['copy']), 'text', 'num'),
            $written(getDBTableName($tables['only']), 'tags', 'unknown'),
            [DB::table('custom_tables')->where('options->search_enabled', '1')->orderBy('options->icon')]
        );
        foreach ($queries as $query) {
            $this->assertSame($plain->compileSelect(clone $query), $query->toSql());
            $this->assertSame($plain->compileDelete(clone $query), $query->getGrammar()->compileDelete(clone $query));
        }
        $json = DB::table(getDBTableName($tables['json']))->where('value->text', 'x');
        $this->assertSame($plain->compileUpdate(clone $json, ['value->text' => 'a', 'id' => 1]), $json->getGrammar()->compileUpdate(clone $json, ['value->text' => 'a', 'id' => 1]));
        $this->assertNull(ValuePath::update($json, ['value->text' => 'a', 'value' => '{"text":"a"}']));
    }
}
