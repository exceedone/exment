<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageListIndexHint;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A page of the whole table sorted by a column, as the API asks for it ("orderby=day desc", then the id ascending), does not
 * read the index of deleted_at on a table with typed columns (StorageListIndexHint::readsSortedByAnIndex), and gives
 * the same records in the same order on every kind of table. Every other query is left as it was.
 * ISOLATED test database only (DDL, not transactional).
 */
class StorageSortedPageTest extends ApiTestBase
{
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        StorageListIndexHint::forget();
    }

    private function filled(string $kind): CustomTable
    {
        $table = $this->makeTable($kind, 'hyb_sp_', [
            ['day', ColumnType::DATE, ['index_enabled' => '1']],
            ['kind', ColumnType::SELECT, ['index_enabled' => '1', 'select_item' => "a\nb\nc"]],
            ['title', ColumnType::TEXT, ['index_enabled' => '1']],
            ['n', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        foreach ([['2026-01-03', 'b', 'x', 5], ['2026-01-01', 'a', 'y', 3], ['2026-01-03', 'c', 'x', 4], [null, null, null, null], ['2026-01-02', 'a', 'z', 3], ['2026-01-03', 'b', 'w', 1], ['2026-01-04', 'a', 'v', 9]] as $i => $row) {
            $model = $table->getValueModel();
            $model->setValue(array_combine(['day', 'kind', 'title', 'n'], $row))->save();
            if ($i === 6) {
                $model->delete();
            }
        }
        app(StorageAutoIndexer::class)->ensureSearchIndexes($table);
        return $this->fresh($table->table_name);
    }

    /** @return array{0: array<int, int>, 1: string} the ids of a page and the SQL that chose them */
    private function page(CustomTable $table, string $orderby, int $page): array
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->getAdminAccessToken([ApiScope::VALUE_READ])])
            ->get(admin_urls('api', 'data', $table->table_name) . '?count=2&page=' . $page . '&orderby=' . rawurlencode($orderby))->assertOk();
        $sql = array_values(array_filter($queries, fn ($q) => preg_match('/join \(select .+\) s on/is', $q) === 1));
        $first = intval($table->getValueModel()->query()->withTrashed()->min('id'));
        return [array_map(fn ($row) => intval($row['id']) - $first, $response->json('data')), strtolower($sql[0] ?? '')];
    }

    #[DataProvider('kinds')]
    public function testThePagesOfTheApiAreTheSame(string $kind): void
    {
        $table = $this->filled($kind);
        $orders = [
            'day desc' => [0, 2, 5, 4, 1, 3], 'day asc' => [3, 1, 4, 0, 2, 5], 'kind desc' => [2, 0, 5, 1, 4, 3], 'title desc' => [4, 1, 0, 2, 5, 3], 'day desc,kind asc' => [0, 5, 2, 4, 1, 3],
        ];
        foreach ($orders as $orderby => $expected) {
            $ids = [];
            $sql = '';
            foreach ([1, 2, 3] as $page) {
                [$found, $sql] = $this->page($table, $orderby, $page);
                $ids = array_merge($ids, $found);
            }
            $this->assertSame($expected, $ids, "$kind $orderby");
            // one sorted column with an index that holds all: not the long text, not two columns, not a JSON table
            $hinted = $kind === 'only' && in_array($orderby, ['day desc', 'day asc', 'kind desc'], true) && DB::connection()->getDriverName() !== 'sqlsrv';
            if ($kind !== 'copy') {
                $this->assertSame($hinted, str_contains($sql, 'ignore index'), "$kind $orderby: $sql");
            }
        }
    }

    public function testOnlyAPageOfTheWholeTableIsHinted(): void
    {
        $table = $this->filled(DB::connection()->getDriverName() === 'sqlsrv' ? 'copy' : 'only');
        $db = getDBTableName($table);
        $day = $this->column($table, 'day')->getQueryKey();
        $kind = $this->column($table, 'kind')->getQueryKey();
        $title = $this->column($table, 'title')->getQueryKey();
        $base = fn (): Builder => DB::table($db)->select("$db.id as sid")->whereNull("$db.deleted_at")->limit(20);
        $is = fn (Builder $query): bool => StorageListIndexHint::readsSortedByAnIndex($query, $db);
        $this->assertTrue($is($base()->orderBy($day, 'desc')->orderBy("$db.id")));
        // the hint itself: every record all the same
        $sorted = $base()->orderBy($day, 'desc')->orderBy("$db.id");
        $expected = $sorted->clone()->pluck('sid')->all();
        $this->assertCount(6, $expected);
        if (DB::connection()->getDriverName() !== 'sqlsrv') {
            $this->assertNotNull(StorageListIndexHint::apply($sorted, $table));
            $this->assertStringContainsString('ignore index', $sorted->toSql());
        }
        $this->assertSame($expected, $sorted->pluck('sid')->all());
        $this->assertTrue($is($base()->orderBy("$db.$kind")));
        $this->assertFalse($is($base()->orderBy("$db.id")), 'by the id');
        $this->assertFalse($is($base()), 'not sorted');
        $this->assertFalse($is($base()->orderBy($title)), 'a long text: its index has the first characters');
        $this->assertFalse($is($base()->orderBy($day)->orderBy($kind)), 'two columns');
        $this->assertFalse($is($base()->orderBy($day)->where($kind, 'a')), 'a condition may read its own index');
        $this->assertFalse($is($base()->orderBy($day)->join('custom_tables as j', 'j.id', '=', "$db.id")), 'a join');
        $this->assertFalse($is($base()->orderBy($day)->join('custom_tables as j', 'j.id', '=', "$db.id")->where('j.id', 1)), 'a condition on a joined table');
        $this->assertFalse($is($base()->orderBy($day)->select("$db.*")), 'more than the id');
        $this->assertFalse($is(DB::table($db)->select('id')->whereNull('deleted_at')->orderBy($day)), 'no limit');
        $this->assertFalse($is(DB::table($db)->select('id')->whereNotNull('deleted_at')->orderBy($day)->limit(20)), 'the trash');
        $this->assertFalse($is(DB::table($db)->select('id')->orderBy($day)->limit(20)), 'the deleted ones too');
    }
}
