<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SummaryCondition;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewColumn;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\CustomViewSummary;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\ImportParentLookup;
use Exceedone\Exment\Services\Dashboard\ColumnOptions;
use Exceedone\Exment\Services\Dashboard\FilterValue;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Characters outside the BMP (😀, the first character of 𠮷野) in a text column with the search index, on every kind of
 * table: the index column of a JSON table and of a converted one holds "?" for each of them, and the typed column takes
 * them all for the same character. WideCharacterSearchTest has the search, the API and the screen on the tables of the
 * ordinary test data. ISOLATED test database only.
 */
class StorageWideCharactersTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    private const ROWS = ['😀絵', '😀絵', '😁絵', '?絵', '𠮷野', '𡈽野', 'Abc', 'abc', 'Abc😀', 'q?', '絵'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->setUpTablesOfEveryStorage();
        if (DB::connection()->getDriverName() === 'sqlsrv') {
            $this->markTestSkipped('the index column of SQL Server has every character');
        }
    }

    private function rows(string $kind): CustomTable
    {
        $table = $this->makeTable($kind, 'wide_', [
            ['name', ColumnType::TEXT, ['index_enabled' => '1', 'freeword_search' => '1']],
            ['marks', ColumnType::SELECT, ['index_enabled' => '1', 'multiple_enabled' => '1', 'select_item' => "😀\n😁\n?"]],
        ]);
        foreach (self::ROWS as $i => $name) {
            $row = $table->getValueModel();
            $row->setValue(['name' => $name, 'marks' => $i === 0 ? ['😀', '?'] : ($i === 1 ? ['😁'] : [])]);
            $row->save();
        }
        return $this->fresh(strval($table->table_name));
    }

    /**
     * @param mixed $query
     * @return array<int, string>
     */
    private function names($query, string $column = 'name'): array
    {
        $names = $query->get()->map(fn ($row) => $row->getValue($column))->map(fn ($v) => is_iterable($v) ? collect($v)->implode(',') : strval($v))->all();
        sort($names);
        return $names;
    }

    /**
     * @param array<int, string> $values
     * @return array<int, string>
     */
    private static function sorted(array $values): array
    {
        sort($values);
        return $values;
    }

    #[DataProvider('kinds')]
    public function testEveryComparison(string $kind): void
    {
        $table = $this->rows($kind);
        $key = $this->column($table, 'name')->getQueryKey();
        $find = fn (string $operator, string $value) => $this->names($table->getValueQuery()->where($key, $operator, $value));
        $this->assertSame(['😀絵', '😀絵'], $find('=', '😀絵'));
        $this->assertSame(['?絵'], $find('=', '?絵'));
        // the other characters are compared as before: upper and lower case are the same
        $this->assertSame(['Abc😀'], $find('=', 'aBC😀'));
        $this->assertSame(['Abc😀'], $find('like', 'aBC😀%'));
        $this->assertSame(['Abc', 'abc'], $find('=', 'ABC'));
        $this->assertSame(['Abc😀', '😀絵', '😀絵'], $find('like', '%😀%'));
        $this->assertSame(['😀絵', '😀絵'], $find('like', '%😀絵%'));
        $this->assertSame([], $find('like', '%😀\\%%'));
        $this->assertSame(['?絵', 'q?'], $find('like', '%?%'));
        $this->assertCount(count(self::ROWS) - 2, $find('<>', '😀絵'));
        $this->assertCount(count(self::ROWS) - 3, $find('not like', '%😀%'));
        // before and after such a text: an answer, not an error
        $this->assertCount(count(self::ROWS), array_merge($find('<', '😀絵'), $find('>=', '😀絵')));
        $this->assertCount(count(self::ROWS), array_merge($find('<=', '😀絵'), $find('>', '😀絵')));
        $this->assertNotContains('Abc', $this->names($table->getValueQuery()->whereBetween($key, ['😀', '😁'])));
        $in = fn (array $values, string $method = 'whereIn') => $this->names($table->getValueQuery()->{$method}($key, $values));
        $this->assertSame(['?絵', 'q?', '絵', '😀絵', '😀絵'], $in(['😀絵', '絵', 'q?', '?絵', '😂']));
        $this->assertSame(self::sorted(['Abc', 'Abc😀', 'abc', '𠮷野', '𡈽野', '😁絵']), $in(['😀絵', '絵', 'q?', '?絵', '😂'], 'whereNotIn'));
        // the conditions of the ordinary texts are the ones of Laravel, and the index is there for the others too
        $sql = fn (string $value) => $table->getValueQuery()->where($key, $value)->toSql();
        $this->assertStringNotContainsString('collate', $sql('Abc'));
        $this->assertStringContainsString("`$key` = ?", $sql('😀絵'));
        $plan = json_encode(DB::select('explain ' . $sql('😀絵'), $table->getValueQuery()->where($key, '😀絵')->getBindings()));
        $this->assertStringContainsString("index_$key", strval($plan));
    }

    /**
     * The key of a column with the search index is used without the name of its table, also where tables are joined: every
     * table has a column `value`.
     */
    #[DataProvider('kinds')]
    public function testTheKeyWithoutItsTableWhereTablesAreJoined(string $kind): void
    {
        $table = $this->rows($kind);
        $other = $this->rows($kind);
        [$from, $joined] = [getDBTableName($table), getDBTableName($other)];
        $key = $this->column($table, 'name')->getQueryKey();
        $otherKey = $this->column($other, 'name')->getQueryKey();
        $marks = $this->column($table, 'marks')->getQueryKey();
        $query = fn () => DB::table($from)->join($joined, "$joined.id", '=', "$from.id")->select("$from.id");
        $first = DB::table($from)->min('id');
        foreach (['𠮷野' => 4, '?絵' => 3, 'q?' => 9] as $value => $at) {
            $expected = [$first + $at];
            $this->assertEquals($expected, $query()->where($key, $value)->pluck('id')->all(), "= $value");
            $this->assertEquals($expected, $query()->where($key, 'like', "$value%")->pluck('id')->all(), "like $value");
            $this->assertEquals($expected, $query()->whereIn($key, [$value, '😂'])->pluck('id')->all(), "in $value");
            // the column of the joined table, and a key in an expression
            $this->assertEquals($expected, $query()->where($otherKey, $value)->pluck('id')->all(), "joined = $value");
            // @phpstan-ignore argument.type (the name of a column, quoted)
            $this->assertEquals($expected, $query()->where(DB::raw("`$key`"), $value)->pluck('id')->all(), "raw = $value");
            // a closure: its builder knows the "from" only
            $this->assertEquals($expected, $query()->where(fn ($q) => $q->where($key, $value)->orWhere($key, '😂'))->pluck('id')->all(), "closure = $value");
            // the column of the joined table there, with the name of its table
            $this->assertEquals($expected, $query()->where(fn ($q) => $q->where("$joined.$otherKey", $value)->orWhere("$joined.$otherKey", '😂'))->pluck('id')->all(), "closure, joined = $value");
            // the join after the condition, and the condition in the join
            $this->assertEquals($expected, DB::table($from)->where($key, $value)->join($joined, "$joined.id", '=', "$from.id")->pluck("$from.id")->all(), "join after = $value");
            $this->assertEquals($expected, DB::table($from)->join($joined, fn ($join) => $join->on("$joined.id", '=', "$from.id")->where($otherKey, $value))->pluck("$from.id")->all(), "in the join = $value");
            // another name of the table
            $this->assertEquals($expected, DB::table("$from as a")->join("$joined as b", 'b.id', '=', 'a.id')->where($key, $value)->where($otherKey, $value)->pluck('a.id')->all(), "alias = $value");
        }
        $this->assertEquals([$first], $table->getValueQuery()->join($joined, "$joined.id", '=', "$from.id")->whereInArrayString($marks, [\ExmentDB::isUseUnicodeMultipleColumn() ? json_list_item('😀') : '😀'])->pluck("$from.id")->all(), 'a list');
        // a "?" in a closure on the column of the joined table: the closure does not know that table, the condition of before
        $this->assertContainsEquals($first + 9, $query()->where(fn ($q) => $q->where($otherKey, 'q?'))->pluck('id')->all());
        $this->assertEquals([$first + 9], DB::table($from)->whereExists(fn ($q) => $q->selectRaw('1')->from($joined)->whereColumn("$joined.id", "$from.id")->where($otherKey, 'q?'))->pluck('id')->all());
        // rows changed and deleted with a join
        $this->assertSame(1, $query()->where($key, '𠮷野')->update(["$from.suuid" => 'x']));
        $this->assertEquals([$first + 4], DB::table($from)->where('suuid', 'x')->pluck('id')->all());
        $this->assertSame(1, $query()->where($key, '𠮷野')->delete());
        $this->assertSame(count(self::ROWS) - 1, DB::table($from)->count());
    }

    /**
     * A subquery that gives the index column under its own name and has no `value`: the condition on it is the one of Laravel.
     */
    #[DataProvider('kinds')]
    public function testASubqueryThatHasNoValue(string $kind): void
    {
        $table = $this->rows($kind);
        $from = getDBTableName($table);
        $key = $this->column($table, 'name')->getQueryKey();
        $inner = DB::table($from)->select(["$from.id", "$from.$key"]);
        $first = DB::table($from)->min('id');
        $queries = [
            // also under the name of the table itself
            'from' => fn (string $k) => DB::query()->fromSub(clone $inner, 'sub')->where($k, 'q?'),
            'from, the name of the table' => fn (string $k) => DB::query()->fromSub(clone $inner, $from)->where($k, 'q?'),
            'in a closure' => fn (string $k) => DB::query()->fromSub(clone $inner, 'sub')->where(fn ($q) => $q->where($k, 'q?')->orWhereIn($k, ['q?', 'Abc'])),
            // @phpstan-ignore argument.type (names of columns, quoted)
            'an expression' => fn (string $k) => DB::query()->from(DB::raw("(select id, `$key` from `$from`) as sub"))->where($k, 'q?'),
        ];
        foreach ($queries as $what => $query) {
            foreach ([$key, ($what === 'from, the name of the table' ? $from : 'sub') . ".$key"] as $k) {
                $this->assertStringNotContainsString('collate', $query($k)->toSql(), "$what: $k");
                $this->assertContainsEquals($first + 9, $query($k)->pluck('id')->all(), "$what: $k");
            }
        }
        $joined = DB::table('users as u0')->joinSub(clone $inner, 'sub', fn ($join) => $join->whereRaw('1 = 1'));
        foreach ([$key, "sub.$key"] as $k) {
            $this->assertStringNotContainsString('collate', (clone $joined)->where($k, 'q?')->toSql(), "a joined subquery: $k");
        }
    }

    /**
     * A name the query does not know (a query in a closure does not know the joins outside of it): the condition of Laravel, to
     * the letter, whether the name is one of a subquery without `value` or of a table.
     */
    #[DataProvider('kinds')]
    public function testANameTheQueryDoesNotKnow(string $kind): void
    {
        $table = $this->rows($kind);
        $other = $this->rows($kind);
        [$from, $joined] = [getDBTableName($table), getDBTableName($other)];
        $key = $this->column($other, 'name')->getQueryKey();
        $marks = $this->column($other, 'marks')->getQueryKey();
        $inner = DB::table($joined)->select(["$joined.id", "$joined.$key", "$joined.$marks"]);
        $first = DB::table($from)->min('id');
        $shapes = [
            'a subquery' => fn () => $table->getValueQuery()->joinSub(clone $inner, 'sub', 'sub.id', '=', "$from.id"),
            'a table' => fn () => $table->getValueQuery()->join("$joined as sub", 'sub.id', '=', "$from.id"),
        ];
        $conditions = [
            '=' => fn ($q, string $v) => $q->where("sub.$key", $v),
            'like' => fn ($q, string $v) => $q->where("sub.$key", 'like', "$v%"),
            'in' => fn ($q, string $v) => $q->whereIn("sub.$key", [$v, 'nothing']),
            'between' => fn ($q, string $v) => $q->whereBetween("sub.$key", [$v, $v]),
            'without the name' => fn ($q, string $v) => $q->where($key, $v),
            'a list' => fn ($q, string $v) => $q->whereInArrayString("sub.$marks", [$v]),
        ];
        foreach ($shapes as $shape => $query) {
            foreach ($conditions as $what => $condition) {
                $asked = fn (string $v) => $query()->where(fn ($q) => $condition($q, $v));
                foreach (['q?', 'a?b', '😀'] as $value) {
                    $this->assertSame($asked('Abc')->toSql(), $asked($value)->toSql(), "$shape, $what: $value");
                }
                $this->assertEquals($what === 'a list' ? [] : [$first + 9], $asked('q?')->pluck("$from.id")->all(), "$shape, $what");
                $this->assertSame([], $asked('a?b')->pluck("$from.id")->all(), "$shape, $what");
            }
        }
        // the condition in the inner query: found, on every kind of table
        foreach (['😀絵' => 2, '?絵' => 1, 'q?' => 1] as $value => $count) {
            $sub = DB::table($joined)->select(["$joined.id"])->where($key, $value);
            $this->assertCount($count, $table->getValueQuery()->joinSub($sub, 'sub', 'sub.id', '=', "$from.id")->get(), "the inner query: $value");
        }
    }

    /**
     * A view filtered by a text of the table a reference goes to, and of the parent table: Exment joins it under a name of its
     * own and writes the condition in a closure.
     */
    #[DataProvider('kinds')]
    public function testAViewFilteredByAColumnOfAReferenceAndOfTheParent(string $kind): void
    {
        $master = $this->rows($kind);
        $table = $this->makeTable($kind, 'widev_', [['ref', ColumnType::SELECT_TABLE, ['index_enabled' => '1', 'select_target_table' => $master->id]], ['memo', ColumnType::TEXT, []]]);
        CustomRelation::create(['parent_custom_table_id' => $master->id, 'child_custom_table_id' => $table->id, 'relation_type' => RelationType::ONE_TO_MANY]);
        foreach ($master->getValueModel()->newQuery()->orderBy('id')->get() as $record) {
            $row = $table->getValueModel();
            $row->setValue(['ref' => $record->id, 'memo' => $record->getValue('name')]);
            $row->save();
            DB::table(getDBTableName($table))->where('id', $row->id)->update(['parent_id' => $record->id, 'parent_type' => $master->table_name]);
        }
        if ($kind === 'json') {
            DB::table(getDBTableName($master))->where('id', $master->getValueModel()->newQuery()->min('id') + 2)->update(['value->marks' => '😁']);
        }
        $find = function ($pivot, int $option, string $text, string $of = 'name') use ($master, $table): array {
            $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => uniqid(), 'view_type' => 0, 'view_kind_type' => 0]);
            $filter = new CustomViewFilter();
            $filter->custom_view_id = $view->id;
            $filter->view_column_type = ConditionType::COLUMN;
            $filter->view_column_table_id = $master->id;
            $filter->view_column_target_id = $this->column($master, $of)->id;
            $filter->view_filter_condition = $option;
            $filter->view_filter_condition_value_text = $text;
            $filter->setOption('view_pivot_table_id', $table->id);
            $filter->setOption('view_pivot_column_id', $pivot);
            $filter->save();
            System::clearCache();
            $view = CustomView::getEloquent($view->id);
            $this->assertInstanceOf(CustomView::class, $view);
            $query = $this->fresh(strval($table->table_name))->getValueQuery();
            $view->filterModel($query);
            // the columns of the table itself: the joined one has a `value` too
            return $this->names($query->select(getDBTableName($table) . '.*'), 'memo');
        };
        foreach (['a reference' => $this->column($table, 'ref')->id, 'the parent' => Define::PARENT_ID_NAME] as $what => $pivot) {
            foreach (['😀絵' => 2, '?絵' => 1, '𠮷野' => 1] as $text => $count) {
                $this->assertSame(array_fill(0, $count, $text), $find($pivot, FilterOption::EQ, $text), "$what: $text");
                $this->assertCount(count(self::ROWS) - $count, $find($pivot, FilterOption::NE, $text), "$what: not $text");
            }
            $this->assertSame(['Abc😀'], $find($pivot, FilterOption::EQ, 'aBC😀'), $what);
            // a column that takes several choices, also a record saved while it took one (it has no list)
            foreach (['😀' => ['😀絵'], '😁' => $kind === 'json' ? ['😀絵', '😁絵'] : ['😀絵'], '?' => ['😀絵']] as $mark => $names) {
                $list = json_encode([$mark], JSON_UNESCAPED_UNICODE) ?: '';
                $this->assertSame($names, $find($pivot, FilterOption::SELECT_EXISTS, $list, 'marks'), "$what: has $mark");
                $this->assertCount(count(self::ROWS) - count($names), $find($pivot, FilterOption::SELECT_NOT_EXISTS, $list, 'marks'), "$what: has not $mark");
            }
        }
    }

    /**
     * A summary view grouped by a text of the table a reference goes to: Exment joins that table under a name of its own.
     */
    public function testASummaryViewByAColumnOfAReference(): void
    {
        $master = $this->rows('json');
        $table = $this->makeTable('json', 'wider_', [['ref', ColumnType::SELECT_TABLE, ['index_enabled' => '1', 'select_target_table' => $master->id]]]);
        foreach ($master->getValueModel()->newQuery()->orderBy('id')->limit(4)->pluck('id') as $id) {
            $row = $table->getValueModel();
            $row->setValue(['ref' => $id]);
            $row->save();
        }
        $pivot = ['view_pivot_table_id' => $table->id, 'view_pivot_column_id' => $this->column($table, 'ref')->id];
        $target = ['view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $master->id, 'view_column_target_id' => $this->column($master, 'name')->id, 'options' => $pivot];
        $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => uniqid(), 'view_type' => 0, 'view_kind_type' => ViewKindType::AGGREGATE]);
        CustomViewColumn::create(['custom_view_id' => $view->id, 'order' => 1] + $target);
        CustomViewSummary::create(['custom_view_id' => $view->id, 'view_summary_condition' => SummaryCondition::COUNT] + $target);
        System::clearCache();
        $view = CustomView::getEloquent($view->id);
        $this->assertInstanceOf(CustomView::class, $view);
        $counts = [];
        foreach ($view->grid_item->getQuery($this->fresh(strval($table->table_name))->getValueModel()->newQuery())->get() as $row) {
            $cells = array_values($row->getAttributes());
            $counts[strval($cells[0])] = intval($cells[1]);
        }
        ksort($counts);
        $this->assertSame(['?絵' => 1, '😀絵' => 2, '😁絵' => 1], $counts);
    }

    #[DataProvider('kinds')]
    public function testAListOfChoices(string $kind): void
    {
        $table = $this->rows($kind);
        $column = $this->column($table, 'marks');
        // MariaDB keeps a list as json_encode wrote it, and the callers give the choice in the same form
        $written = fn (string $choice) => \ExmentDB::isUseUnicodeMultipleColumn() ? json_list_item($choice) : $choice;
        $this->assertSame(['😀絵'], $this->names($table->getValueQuery()->whereInArrayString($column->getQueryKey(), [$written('😀')])));
        $this->assertCount(count(self::ROWS) - 1, $this->names($table->getValueQuery()->whereNotInArrayString($column->getQueryKey(), [$written('😁')])));
        foreach (['😀' => 1, '😁' => 1, '?' => 1] as $choice => $count) {
            $query = $table->getValueQuery();
            FilterValue::apply($query, $column, ['in' => [strval($choice)]]);
            $this->assertCount($count, $query->get(), strval($choice));
        }
    }

    #[DataProvider('kinds')]
    public function testASummaryViewAndTheRecordsOfAGroup(string $kind): void
    {
        $table = $this->rows($kind);
        $column = $this->column($table, 'name');
        $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => uniqid(), 'view_type' => 0, 'view_kind_type' => ViewKindType::AGGREGATE]);
        $group = CustomViewColumn::create(['custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $table->id, 'view_column_target_id' => $column->id, 'order' => 1]);
        CustomViewSummary::create(['custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $table->id, 'view_column_target_id' => $column->id, 'view_summary_condition' => SummaryCondition::COUNT]);
        System::clearCache();
        $view = CustomView::getEloquent($view->id);
        $this->assertInstanceOf(CustomView::class, $view);
        $rows = $view->grid_item->getQuery($table->getValueModel()->newQuery())->get();
        $counts = [];
        foreach ($rows as $row) {
            $cells = array_values($row->getAttributes());
            $counts[mb_strtolower(strval($cells[0]))] = intval($cells[1]);
        }
        ksort($counts);
        $expected = ['?絵' => 1, 'abc' => 2, 'abc😀' => 1, 'q?' => 1, '絵' => 1, '😀絵' => 2, '😁絵' => 1, '𠮷野' => 1, '𡈽野' => 1];
        if ($kind === 'only' || $kind === 'copy') {
            // the typed column takes them all for the same character: grouped together, as before
            $this->assertSame(count(self::ROWS), array_sum($counts));
            $this->assertArrayNotHasKey('??', $counts);
        } else {
            $this->assertSame($expected, $counts);
        }
        // the screen: the names, and the records behind a group
        $this->get(admin_url("data/{$table->table_name}") . "?view={$view->suuid}")->assertOk()->assertSee('😀絵');
        $all = CustomView::getAllData($table);
        $keys = rawurlencode(strval(json_encode([strval($group->suuid) => '😀絵'])));
        $page = $this->get(admin_url("data/{$table->table_name}") . "?view={$all->suuid}&group_view={$view->suuid}&group_key=$keys");
        $page->assertOk()->assertSee('😀絵')->assertDontSee('😁絵');
    }

    public function testASummaryViewByAColumnOfTheChildRecords(): void
    {
        $child = $this->rows('json');
        $parent = $this->makeTable('json', 'widep_', [['title', ColumnType::TEXT, ['index_enabled' => '1']]]);
        CustomRelation::create(['parent_custom_table_id' => $parent->id, 'child_custom_table_id' => $child->id, 'relation_type' => RelationType::ONE_TO_MANY]);
        $row = $parent->getValueModel();
        $row->setValue(['title' => 'p']);
        $row->save();
        DB::table(getDBTableName($child))->update(['parent_id' => $row->id, 'parent_type' => $parent->table_name]);
        $column = $this->column($child, 'name');
        $view = CustomView::create(['custom_table_id' => $parent->id, 'view_view_name' => uniqid(), 'view_type' => 0, 'view_kind_type' => ViewKindType::AGGREGATE]);
        CustomViewColumn::create(['custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $child->id, 'view_column_target_id' => $column->id, 'order' => 1]);
        CustomViewSummary::create(['custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $child->id, 'view_column_target_id' => $column->id, 'view_summary_condition' => SummaryCondition::COUNT]);
        System::clearCache();
        $view = CustomView::getEloquent($view->id);
        $this->assertInstanceOf(CustomView::class, $view);
        $counts = [];
        foreach ($view->grid_item->getQuery($this->fresh(strval($parent->table_name))->getValueModel()->newQuery())->get() as $row) {
            $cells = array_values($row->getAttributes());
            $counts[mb_strtolower(strval($cells[0]))] = intval($cells[1]);
        }
        $this->assertSame([2, 1, 2, 1], [$counts['😀絵'] ?? 0, $counts['😁絵'] ?? 0, $counts['abc'] ?? 0, $counts['?絵'] ?? 0], strval(json_encode($counts, JSON_UNESCAPED_UNICODE)));
    }

    #[DataProvider('kinds')]
    public function testTheFilterOfADashboard(string $kind): void
    {
        $table = $this->rows($kind);
        $column = $this->column($table, 'name');
        $options = json_encode(ColumnOptions::choices($table, $column, null, false), JSON_UNESCAPED_UNICODE);
        foreach (['😀絵', '?絵', '𠮷野'] as $value) {
            $this->assertStringContainsString($value, strval($options), 'a choice of the filter');
            $query = $table->getValueQuery();
            FilterValue::apply($query, $column, ['in' => [$value]]);
            $this->assertSame([$value], array_values(array_unique($this->names($query))));
        }
        $query = $table->getValueQuery();
        FilterValue::apply($query, $column, ['in' => ['𠮷野', '😁絵', 'abc']]);
        $this->assertSame(self::sorted(['Abc', 'abc', '𠮷野', '😁絵']), $this->names($query));
    }

    #[DataProvider('kinds')]
    public function testTheParentOfAnImportedRecord(string $kind): void
    {
        $table = $this->rows($kind);
        $ids = $table->getValueModel()->newQuery()->orderBy('id')->pluck('id')->all();
        $names = ['𠮷野', '?絵', 'q?', '絵', '😂'];
        $lookup = new ImportParentLookup(array_map(fn ($name) => ['parent_type' => $table->table_name, 'parent_id' => $name], $names));
        foreach (['𠮷野' => 4, '?絵' => 3, 'q?' => 9, '絵' => 10, '😂' => null] as $name => $at) {
            $found = $table->findValue('name', $name);
            $this->assertSame($at === null ? null : $ids[$at], $found === null ? null : $found->id, "the record of $name");
            $this->assertSame($at === null ? ['found' => false] : ['found' => true, 'id' => $ids[$at]], $lookup->resolve($table, 'name', $name), "the parent $name");
        }
    }
}
