<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Dashboard\ColumnOptions;
use Exceedone\Exment\Services\Dashboard\FilterValue;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Capital and small letters (and ä / a) are told apart in a text column WITHOUT the search index, as in 7.3, on every kind
 * of table: by the key a plugin asks for (CustomColumn::getQueryKey()), the filter of a dashboard and its choices, and
 * the order of the rows of a child table. In a column with the search index they are not, as in 7.3.
 * ISOLATED test database only (DDL, not transactional).
 */
class StorageLetterCaseTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    private const TEXTS = ['abc', 'ABC', 'Abc', 'b', 'B', 'a', 'ä', null, 'abc'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        if (DB::connection()->getDriverName() === 'sqlsrv') {
            $this->markTestSkipped('MySQL / MariaDB: SQL Server keeps the JSON copy');
        }
    }

    /** @return array{0: CustomTable, 1: array<int, int>} the table and id => the number of the text */
    private function filled(string $kind): array
    {
        $table = $this->makeTable($kind, 'hyb_lc_', [
            ['plain', ColumnType::TEXT, []],
            ['choice', ColumnType::SELECT, ['select_item' => "abc\nABC\nAbc\nb\nB\na\nä"]],
            ['searched', ColumnType::TEXT, ['index_enabled' => '1']],
        ]);
        $ids = [];
        foreach (self::TEXTS as $i => $text) {
            $model = $table->getValueModel();
            $model->setValue(['plain' => $text, 'choice' => $text, 'searched' => $text])->save();
            $ids[intval($model->id)] = $i;
        }
        return [$this->fresh($table->table_name), $ids];
    }

    /**
     * @param array<int, int> $ids
     * @param mixed $query
     * @return array<int, int>
     */
    private function rows(array $ids, $query): array
    {
        return array_map(fn ($id) => $ids[intval($id)], array_values($query->orderBy('id')->pluck('id')->all()));
    }

    #[DataProvider('kinds')]
    public function testAColumnWithoutTheSearchIndexTellsThemApart(string $kind): void
    {
        [$table, $ids] = $this->filled($kind);
        foreach (['plain', 'choice'] as $name) {
            $column = $this->column($table, $name);
            foreach (['getQueryKey' => $column->getQueryKey(), 'getQueryKeyWithoutAlter' => $column->getQueryKeyWithoutAlter()] as $what => $key) {
                $query = fn () => $table->getValueModel()->query();
                $qualified = getDBTableName($table) . '.' . $key;
                $this->assertSame([0, 8], $this->rows($ids, $query()->where($key, 'abc')), "$name $what =");
                $this->assertSame([1], $this->rows($ids, $query()->where($qualified, 'ABC')), "$name $what = with the table");
                $this->assertSame([0, 5, 8], $this->rows($ids, $query()->where($key, 'like', 'a%')), "$name $what like");
                $this->assertSame([1, 2], $this->rows($ids, $query()->whereIn($key, ['ABC', 'Abc'])), "$name $what in");
                $this->assertSame([3], $this->rows($ids, $query()->whereNotNull($key)->where($key, '>=', 'b')->where($key, '<', 'c')), "$name $what between");
                // the capital letters first, as the bytes are
                $order = array_map(fn ($id) => self::TEXTS[$ids[intval($id)]], $query()->whereNotNull($key)->orderBy($key)->orderBy('id')->pluck('id')->all());
                $this->assertSame(['ABC', 'Abc', 'B', 'a', 'abc', 'abc', 'b', 'ä'], $order, "$name $what order by");
                $groups = $query()->toBase()->whereNotNull($key)->select($key . ' as g')->selectRaw('count(*) as c')->groupBy($key)->get()->map(fn ($r) => $r->g . $r->c)->sort()->values()->all();
                $this->assertSame(['ABC1', 'Abc1', 'B1', 'a1', 'abc2', 'b1', 'ä1'], $groups, "$name $what group by");
                // SQL written by hand with the key wrapped by the grammar
                /** @phpstan-ignore-next-line the key of the column, not a text of a user */
                $raw = DB::raw(DB::getQueryGrammar()->wrap($key));
                $this->assertSame([1], $this->rows($ids, $query()->where($raw, '=', 'ABC')), "$name $what raw");
            }
        }
    }

    #[DataProvider('kinds')]
    public function testAFilterOfADashboardAndItsChoicesTellThemApart(string $kind): void
    {
        [$table, $ids] = $this->filled($kind);
        foreach (['plain', 'choice'] as $name) {
            $column = $this->column($table, $name);
            foreach (['abc' => [0, 8], 'ABC' => [1], 'ä' => [6]] as $value => $expected) {
                $query = $table->getValueModel()->query();
                FilterValue::apply($query, $column, ['in' => [$value]]);
                $this->assertSame($expected, $this->rows($ids, $query), "$name = $value");
            }
            $choices = array_map('strval', array_column(ColumnOptions::distinct($table, $column)['options'], 'id'));
            sort($choices, SORT_STRING);
            $this->assertSame(['ABC', 'Abc', 'B', 'a', 'abc', 'b', 'ä'], $choices, "the choices of $name");
        }
    }

    /** as in 7.3: the search index does not tell them apart */
    #[DataProvider('kinds')]
    public function testAColumnWithTheSearchIndexDoesNot(string $kind): void
    {
        [$table, $ids] = $this->filled($kind);
        $column = $this->column($table, 'searched');
        $this->assertInstanceOf(CustomColumn::class, $column);
        $this->assertSame([0, 1, 2, 8], $this->rows($ids, $table->getValueModel()->query()->where($column->getQueryKey(), 'abc')));
        $query = $table->getValueModel()->query();
        FilterValue::apply($query, $column, ['in' => ['ABC']]);
        $this->assertSame([0, 1, 2, 8], $this->rows($ids, $query));
    }

    /**
     * The other ways a plugin uses the key (CustomColumn::getQueryKey()): the answers of a JSON table. Not here: pluck()
     * of the key of a column without the search index, which Laravel cannot do for `value->column` either (it looks for a
     * column of the answer with the name of the key).
     */
    #[DataProvider('kinds')]
    public function testTheOtherWaysToUseTheKey(string $kind): void
    {
        [$table, $ids] = $this->filled($kind);
        $db = getDBTableName($table);
        [$plain, $choice, $searched] = array_map(fn ($name) => $this->column($table, $name)->getQueryKey(), ['plain', 'choice', 'searched']);
        $query = fn () => $table->getValueModel()->query();
        $base = fn () => DB::table($db);
        $this->assertSame('abc', $base()->orderBy('id')->value($plain));
        $this->assertSame(self::TEXTS, $base()->orderBy('id')->select([$plain])->get()->map(fn ($row) => array_values((array)$row)[0])->all());
        $this->assertSame(self::TEXTS, $base()->orderBy('id')->pluck("$db.$plain as x")->all());
        $this->assertSame([8, 7], [$query()->count($plain), $query()->distinct()->count($plain)]);
        $this->assertSame(['ABC', 'ä'], [$base()->min($plain), $base()->max("$db.$plain")]);
        $this->assertSame([1, 2, 4], $this->rows($ids, $query()->where($plain, '<', 'a')));
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $this->rows($ids, $query()->where(fn ($q) => $q->where($plain, '<>', 'abc')->orWhereNull($plain))));
        $this->assertSame([1, 2, 3, 4, 5, 6], $this->rows($ids, $query()->whereNotIn($plain, ['abc'])));
        $this->assertSame([3, 4, 5, 6], $this->rows($ids, $query()->whereNotIn($searched, ['abc'])));

        // two columns: both without the search index, and one with it
        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 8], $this->rows($ids, $query()->whereColumn($plain, $choice)));
        $first = intval(array_search(0, $ids, true));
        $base()->where('id', $first)->update([$searched === 'column_' . $this->column($table, 'searched')->suuid ? 'value->searched' : $searched => 'ABC']);
        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 8], $this->rows($ids, $query()->whereColumn($searched, $plain)), 'the search index decides');
        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 8], $this->rows($ids, $query()->whereColumn("$db.$plain", '=', "$db.$searched")), 'the search index decides');

        // a join: abc 2 x 2, the other six once
        $this->assertSame(10, $base()->join("$db as z", "z.$plain", '=', "$db.$choice")->count());
        $this->assertSame(1, $base()->join("$db as z", "z.$plain", '=', "$db.$plain")->where("z.$plain", 'ABC')->count());
        // a subquery
        $this->assertSame([1], $this->rows($ids, $query()->whereIn($plain, fn ($sub) => $sub->select($choice)->from($db)->where($choice, 'ABC'))));
        $this->assertSame([0, 8], $this->rows($ids, $query()->whereIn('id', $query()->where($plain, 'abc')->select('id'))));
    }

    /** the data of a table found by a scanned code (StudioAppController::searchTable), in a text without the search index */
    #[DataProvider('kinds')]
    public function testAScannedCodeIsFoundAsItIsWritten(string $kind): void
    {
        $table = $this->makeTable($kind, 'hyb_lcc_', [['plain', ColumnType::TEXT, []], ['n', ColumnType::INTEGER, []]]);
        $ids = [];
        foreach (['code-1', 'CODE-1', '77', null] as $text) {
            $model = $table->getValueModel();
            $model->setValue(['plain' => $text, 'n' => '77'])->save();
            $ids[] = intval($model->id);
        }
        $found = function (string $code) use ($table): array {
            \Exceedone\Exment\Model\System::clearRequestSession();
            return array_column($this->getJson(admin_url('app/code') . '?' . http_build_query(['table' => $table->table_name, 'value' => $code]))->assertOk()->json('found'), 'id');
        };
        $this->assertSame([$ids[0]], $found('code-1'));
        $this->assertSame([$ids[1]], $found('CODE-1'));
        $this->assertSame([], $found('Code-1'));
        $this->assertContains($ids[2], $found('77'), 'a text and a number');
    }
}
