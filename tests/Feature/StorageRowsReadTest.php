<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\CustomViewSort;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;

/**
 * The rows the database reads for what a user does every day (search, filter, sort, count, the API, a duplicate check),
 * on a JSON table and on a table without the JSON copy with the same 3,000 rows. Exment is called, not a query written
 * here. When the typed table reads more than FACTOR times the rows of the JSON table (and more than FEW), an index is no
 * longer used: with 3,000 rows nobody feels it, with 300,000 the page takes seconds.
 *
 * The free word search read the whole table until 2026-12-22 (6,048 rows where the JSON table reads 48), because a LIKE
 * on a number or a date column has no use for its index; no test saw it.
 *
 * Counted, not timed: "Handler_read%" of the session, the same on every machine. Fewer rows than 3,000 prove nothing:
 * the database reads a small table whole on purpose. ISOLATED test database only (run-storage-tests.sh); MySQL and
 * MariaDB.
 */
class StorageRowsReadTest extends ApiTestBase
{
    use TablesOfEveryStorage;

    private const ROWS = 3000;
    /** So many times the rows of the JSON table are allowed. */
    private const FACTOR = 5;
    /** So many rows are never too many. */
    private const FEW = 200;

    /**
     * What may read more, and why (name of the call => reason). Take a line off when it is corrected.
     */
    private const ALLOWED = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        if (!in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL and MariaDB only');
        }
    }

    public function testATableWithoutTheCopyReadsNoMoreRowsThanAJsonTable(): void
    {
        $read = ['json' => [], 'only' => []];
        $found = ['json' => [], 'only' => []];
        foreach (array_keys($read) as $kind) {
            $table = $this->filledTable($kind);
            foreach ($this->calls($table) as $name => $call) {
                System::clearRequestSession();
                $call(); // what is read once (settings, columns) is not counted
                [$read[$kind][$name], $found[$kind][$name]] = $this->rowsRead($call);
            }
        }

        $worse = [];
        foreach ($read['json'] as $name => $json) {
            $only = $read['only'][$name];
            fwrite(STDERR, "FACT rows read, $name: JSON $json, without the copy $only\n");
            $this->assertSame($found['json'][$name], $found['only'][$name], "$name finds the same on both tables");
            if ($only > self::FEW && $only > $json * self::FACTOR && !isset(self::ALLOWED[$name])) {
                $worse[] = "$name: $only rows read, the JSON table $json";
            }
        }
        $this->assertSame([], $worse, 'an index is not used on a table without the JSON copy');
    }

    /** The JSON table itself reads few rows for a search: else the comparison would prove nothing. */
    public function testTheMeasureSeesAScan(): void
    {
        $table = $this->filledTable('json');
        [$search] = $this->rowsRead(fn () => count((array)$table->searchValue('code42', ['maxCount' => 20])));
        [$scan] = $this->rowsRead(fn () => DB::table(getDBTableName($table))->where('suuid', 'like', '%zz%')->count());
        $this->assertLessThan(self::FEW, $search);
        $this->assertGreaterThanOrEqual(self::ROWS, $scan);
    }

    private function filledTable(string $kind): CustomTable
    {
        $indexed = ['index_enabled' => '1', 'freeword_search' => '1'];
        $table = $this->makeTable($kind, 'rows', [
            ['code', ColumnType::TEXT, $indexed],
            ['state', ColumnType::SELECT, $indexed + ['select_item' => "open\nclosed\nwaiting"]],
            ['amount', ColumnType::INTEGER, $indexed],
            ['price', ColumnType::DECIMAL, $indexed + ['decimal_digit' => '2']],
            ['day', ColumnType::DATE, $indexed],
        ]);
        DB::transaction(function () use ($table) {
            for ($i = 0; $i < self::ROWS; $i++) {
                $row = $table->getValueModel();
                $row->setValue([
                    'code' => "code$i",
                    'state' => $i % 300 === 0 ? 'waiting' : ($i % 2 === 0 ? 'open' : 'closed'),
                    'amount' => strval($i),
                    'price' => number_format($i / 4, 2, '.', ''),
                    'day' => date('Y-m-d', strtotime('2020-01-01 +' . $i . ' days')),
                ]);
                $row->save();
            }
        });
        DB::statement('ANALYZE TABLE `' . getDBTableName($table) . '`');
        return $this->fresh($table->table_name);
    }

    /**
     * @return array<string, \Closure> name => the call, which returns what it found (a number, or the values)
     */
    private function calls(CustomTable $table): array
    {
        $name = $table->table_name;
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $api = function (string $path, string $query) use ($name, $token) {
            foreach (app('router')->getRoutes()->getRoutes() as $route) {
                $route->flushController(); // each request with its own controller, as on a site
            }
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])->get(exment_api_urls('api', 'data', $name, $path) . '?' . $query);
            $response->assertStatus(200);
            return $response->json('total') ?? count((array)$response->json('data'));
        };
        $calls = [];
        foreach (['code42', '42', '2023-05-0', 'waiting', 'nothing'] as $word) {
            $calls["search '$word'"] = fn () => count((array)$this->fresh($name)->searchValue($word, ['maxCount' => 20]));
            $calls["search '$word', a page"] = fn () => $this->fresh($name)->searchValue($word, ['maxCount' => 20, 'paginate' => true, 'stableOrder' => true])->total();
        }
        $filters = [
            'code' => [FilterOption::EQ, 'code42'], 'state' => [FilterOption::SELECT_EXISTS, 'waiting'], 'amount' => [FilterOption::NUMBER_GTE, '2990'],
            'price' => [FilterOption::EQ, '12.5'], 'day' => [FilterOption::DAY_ON, '2023-05-05'],
        ];
        foreach ($filters as $column => [$option, $value]) {
            $view = $this->view($table, [$column => [$option, $value]], null);
            $calls["list filtered by $column"] = fn () => $this->page($name, $view);
        }
        foreach (array_keys($filters) as $column) {
            $view = $this->view($table, [], $column);
            $calls["list sorted by $column"] = fn () => $this->page($name, $view);
        }
        foreach (['amount eq 42', 'code eq code42', 'day gte 2028-03-10', 'price eq 12.5'] as $q) {
            $calls["API query-column $q"] = fn () => $api('query-column', 'q=' . rawurlencode($q));
        }
        $calls['API query 42'] = fn () => $api('query', 'q=42');
        $calls['API list ordered by amount'] = fn () => $api('', 'orderby=' . rawurlencode('amount desc'));
        foreach (['code' => 'code42', 'amount' => '42'] as $column => $value) {
            $calls["find by $column"] = fn () => $this->fresh($name)->findValue($column, $value)?->getValue('code');
        }
        return $calls;
    }

    /**
     * @param array<string, array{0: int|string, 1: string}> $filters
     */
    private function view(CustomTable $table, array $filters, ?string $sort): int
    {
        $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => 'rows ' . substr(md5(uniqid('', true)), 0, 8),
            'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT]);
        foreach ($filters as $column => [$option, $value]) {
            $filter = new CustomViewFilter();
            $filter->custom_view_id = $view->id;
            $filter->view_column_type = ConditionType::COLUMN;
            $filter->view_column_table_id = $table->id;
            $filter->view_column_target_id = $this->column($table, $column)->id;
            $filter->view_filter_condition = $option;
            $filter->view_filter_condition_value_text = $value;
            $filter->save();
        }
        if ($sort !== null) {
            $order = new CustomViewSort();
            $order->custom_view_id = $view->id;
            $order->view_column_type = ConditionType::COLUMN;
            $order->view_column_table_id = $table->id;
            $order->view_column_target_id = $this->column($table, $sort)->id;
            $order->sort = 1;
            $order->priority = 1;
            $order->save();
        }
        System::clearCache();
        return intval($view->id);
    }

    /** The first page of a list, as the list of data reads it. @return int the rows on it */
    private function page(string $table, int $view): int
    {
        $query = $this->fresh($table)->getValueQuery();
        /** @var CustomView $found */
        $found = CustomView::find($view);
        $found->filterSortModel($query);
        return count($query->paginate(20)->items());
    }

    /**
     * @return array{0: int, 1: mixed} the rows the database read, and what the call returned
     */
    private function rowsRead(\Closure $call): array
    {
        $count = fn () => array_sum(array_map(fn ($row) => intval(array_values((array)$row)[1]), DB::select("SHOW SESSION STATUS LIKE 'Handler_read%'")));
        $before = $count();
        $result = $call();
        $after = $count();
        // SHOW STATUS itself reads some rows (of its own list), the same each time
        return [max(0, $after - $before - max(0, $count() - $after)), $result];
    }
}
