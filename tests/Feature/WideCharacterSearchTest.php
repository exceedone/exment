<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * A text column with the search index, and characters outside the BMP: kanji of names (𠮷野, 𡈽田) and emoji. They are
 * searched, filtered, checked for duplicates and found as the key of an import, on every way; a "?" finds a "?" only.
 */
class WideCharacterSearchTest extends ApiTestBase
{
    /** a table of its own for each test: creating one ends the transaction, so the rows stay */
    private string $name = '';

    private const VALUES = ['𠮷野', '𡈽野', '?野', '😀', '😁', 'Abc?', 'a😀b', 'plain', '吉野'];

    private function prepare(): CustomTable
    {
        $this->initAllTest();
        $this->name = 'wide_' . strtolower(substr(uniqid(), -8));
        $this->actingAs(LoginUser::find(1), 'admin');
        $table = CustomTable::create(['table_name' => $this->name, 'table_view_name' => $this->name, 'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1']]);
        System::clearRequestSession();
        $model = $table->getValueModel();
        if (!$model instanceof CustomValue) {
            $this->fail('the table has a model');
        }
        Relation::morphMap([$this->name => get_class($model)]);
        foreach (['found' => ['index_enabled' => '1', 'freeword_search' => '1'], 'only' => ['index_enabled' => '1', 'unique' => '1'], 'without' => []] as $name => $options) {
            CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => $name, 'column_view_name' => $name, 'column_type' => ColumnType::TEXT, 'options' => $options]);
        }
        System::clearCache();
        foreach (self::VALUES as $value) {
            $row = $this->table()->getValueModel();
            $row->setValue(['found' => $value, 'only' => $value, 'without' => $value]);
            $row->save();
        }
        return $this->table();
    }

    private function table(): CustomTable
    {
        return CustomTable::getEloquent($this->name);
    }

    /**
     * @param iterable<mixed> $rows
     * @return array<int, string>
     */
    private function texts($rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = strval($row->getValue('found'));
        }
        sort($out);
        return $out;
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

    /**
     * @param array<int, string> $without
     * @return array<int, string>
     */
    private static function others(array $without): array
    {
        return self::sorted(array_values(array_diff(self::VALUES, $without)));
    }

    public function testAFilterOfAView(): void
    {
        $table = $this->prepare();
        $filter = function (string $name, int $option, string $value) use ($table): array {
            $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => uniqid(), 'view_type' => 0, 'view_kind_type' => 0]);
            $filter = new CustomViewFilter();
            $filter->custom_view_id = $view->id;
            $filter->view_column_type = ConditionType::COLUMN;
            $filter->view_column_table_id = $table->id;
            $filter->view_column_target_id = CustomColumn::getEloquent($name, $table)->id;
            $filter->view_filter_condition = $option;
            $filter->view_filter_condition_value_text = $value;
            $filter->save();
            System::clearCache();
            $query = $this->table()->getValueQuery();
            $view = CustomView::getEloquent($view->id);
            $this->assertInstanceOf(CustomView::class, $view);
            $view->filterModel($query);
            return $this->texts($query->get());
        };
        foreach (['found', 'without'] as $name) {
            foreach (['𠮷野', '𡈽野', '😀', '?野', '吉野'] as $value) {
                $this->assertSame([$value], $filter($name, FilterOption::EQ, $value), "$name = $value");
                $this->assertSame(self::others([$value]), $filter($name, FilterOption::NE, $value), "$name is not $value");
            }
        }
        foreach (['𠮷' => ['𠮷野'], '😀' => ['a😀b', '😀'], '?' => ['?野', 'Abc?'], '野' => ['𠮷野', '𡈽野', '?野', '吉野']] as $value => $expected) {
            // "contains" is the beginning of the text, or any part of it: as the setting of the site is
            $like = $filter('found', FilterOption::LIKE, $value);
            $this->assertSame([], array_values(array_diff($like, $expected)), "contains $value");
            $this->assertNotContains($value === '?' ? '😀' : '😁', $like);
            $this->assertSame(self::others($like), $filter('found', FilterOption::NOT_LIKE, $value), "does not contain $value");
        }
        $this->assertSame(['𠮷野'], $filter('found', FilterOption::LIKE, '𠮷'));
        // upper and lower case as before
        $this->assertSame(['Abc?'], $filter('found', FilterOption::EQ, 'abc?'));
    }

    public function testTheSearchBoxAndTheApi(): void
    {
        $this->prepare();
        $search = function (string $word, array $options): array {
            System::clearRequestSession();
            $rows = $this->table()->searchValue($word, $options);
            return $this->texts($rows instanceof Paginator ? $rows->items() : $rows);
        };
        foreach (['𠮷' => ['𠮷野'], '𠮷野' => ['𠮷野'], '😁' => ['😁'], '?野' => ['?野'], 'pl' => ['plain']] as $word => $expected) {
            $this->assertSame($expected, $search($word, ['maxCount' => 10]), "the first rows: $word");
            $this->assertSame($expected, $search($word, ['maxCount' => 10, 'paginate' => true]), "a page: $word");
        }
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $call = function (string $address, string $q) use ($token): array {
            foreach (app('router')->getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])->get(admin_urls('api', 'data', $this->name, $address) . '?q=' . rawurlencode($q));
            $response->assertStatus(200);
            return self::sorted(array_map(fn ($row) => strval(array_get($row, 'value.found')), (array)$response->json('data')));
        };
        $this->assertSame(['𠮷野'], $call('query', '𠮷野'));
        $this->assertSame(['𠮷野'], $call('query-column', 'found eq 𠮷野'));
        $this->assertSame(['?野'], $call('query-column', 'found eq ?野'));
        $this->assertSame(self::others(['𠮷野']), $call('query-column', 'found ne 𠮷野'));
        $this->assertSame(['𠮷野'], $call('query-column', 'found like 𠮷%'));
    }

    public function testTheCheckForDuplicatesAndTheScreen(): void
    {
        $table = $this->prepare();
        $duplicate = fn (string $value) => count($this->table()->validatorUniques(['value' => ['only' => $value]])) > 0;
        foreach (['𠮷野', '😀', '?野', 'plain'] as $value) {
            $this->assertTrue($duplicate($value), "$value is there");
        }
        foreach (['𠮷田', '𠮟野', '😂', '?', 'a?b'] as $value) {
            $this->assertFalse($duplicate($value), "$value is new");
        }
        $count = fn () => $table->getValueModel()::count();
        $before = $count();
        $form = CustomForm::getDefault($table)->suuid;
        $this->post(admin_url('data/' . $this->name), ['formid' => $form, 'value' => ['found' => 'x', 'only' => '𠮷田', 'without' => 'x']]);
        $this->assertSame($before + 1, $count(), 'a new record is saved');
        $this->assertSame('𠮷田', $table->getValueModel()::orderByDesc('id')->first()->getValue('only'));
        $this->post(admin_url('data/' . $this->name), ['formid' => $form, 'value' => ['found' => 'x', 'only' => '𠮷田', 'without' => 'x']]);
        $this->assertSame($before + 1, $count(), 'the same again is refused');
    }

    public function testTheKeyOfAnImport(): void
    {
        $table = $this->prepare();
        foreach (['𠮷野', '😁', '?野', 'plain'] as $value) {
            $this->assertSame($value, optional($table->findValue('only', $value))->getValue('only'));
        }
        $key = CustomColumn::getEloquent('only', $table)->getQueryKey();
        $in = fn (array $values, string $method = 'whereIn') => $this->texts($table->getValueModel()->newQuery()->{$method}($key, $values)->get());
        $this->assertSame(self::sorted(['𠮷野', '?野', 'plain']), $in(['𠮷野', 'plain', '?野', 'nothing']));
        $this->assertSame(['😁'], $in(['😁']));
        $this->assertSame([], $in(['😂', '?']));
        $this->assertSame(self::others(['𠮷野', 'plain']), $in(['𠮷野', 'plain'], 'whereNotIn'));
        // with other conditions around it
        $this->assertSame(['𠮷野'], $this->texts($table->getValueModel()->newQuery()->where('id', '>', 0)->whereIn($key, ['𠮷野', 'plain'])->where($key, '<>', 'plain')->get()));
        $this->assertSame(self::others(['𠮷野']), $this->texts($table->getValueModel()->newQuery()->whereNot($key, '𠮷野')->get()));
    }

    public function testTheIndexIsUsedAndOtherConditionsAreAsBefore(): void
    {
        $table = $this->prepare();
        $key = CustomColumn::getEloquent('only', $table)->getQueryKey();
        $sql = fn ($value) => $table->getValueModel()->newQuery()->where($key, $value)->toSql();
        $this->assertStringContainsString("`$key` = ? and ", $sql('𠮷野'));
        $this->assertStringEndsWith("where `$key` = ?" . substr($sql('plain'), strpos($sql('plain'), '= ?') + 3), $sql('plain'));
        $this->assertStringNotContainsString('collate', $sql('plain'));
        // a column of Exment's own tables, and a "?" there
        $this->assertStringNotContainsString('collate', CustomColumn::where('column_name', 'a?')->toSql());
    }
}
