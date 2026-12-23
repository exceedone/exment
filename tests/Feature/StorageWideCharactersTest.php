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
use Exceedone\Exment\Model\CustomViewSummary;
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
