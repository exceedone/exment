<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\DatabaseDataType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Search\NumericIndexColumn;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\TypedComparison;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;

/**
 * The numbers of a table keeping its values as JSON are compared and sorted by the API as numbers on SQL Server too,
 * which has no numeric index column; and the SQL of MySQL and MariaDB is the one it was.
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh.
 */
class NumbersOfJsonTablesTest extends ApiTestBase
{
    use TablesOfEveryStorage;

    private const ROWS = [['10', '12.5'], ['9', '9'], ['-3', '-2.25'], ['3000000000', '100'], [null, null]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    private function filled(): CustomTable
    {
        $table = $this->makeTable('json', 'hyb_njt_', [
            ['num', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['amount', ColumnType::DECIMAL, ['index_enabled' => '1', 'decimal_digit' => '2']],
            ['name', ColumnType::TEXT, ['index_enabled' => '1']],
        ]);
        foreach (self::ROWS as [$num, $amount]) {
            $model = $table->getValueModel();
            if ($num !== null) {
                $model->setValue(['num' => $num, 'amount' => $amount]);
            }
            $model->setValue('name', 'row')->save();
        }
        return $this->fresh($table->table_name);
    }

    /** @return array<int, string|null> the value of the column in each row of the answer */
    private function values(CustomTable $table, string $path, string $query, string $column): array
    {
        $url = $path === '' ? exment_api_urls('api', 'data', $table->table_name) : exment_api_urls('api', 'data', $table->table_name, $path);
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->getAdminAccessToken([ApiScope::VALUE_READ])])
            ->get($url . '?count=100&' . $query)->assertStatus(200);
        $body = json_decode(strval($response->baseResponse->getContent()), true);
        return array_map(function ($row) use ($column) {
            $value = data_get($row, "value.$column");
            return $value === null ? null : strval($value);
        }, (array)data_get($body, 'data', []));
    }

    public function testTheApiComparesAndSortsTheNumbers(): void
    {
        $table = $this->filled();
        $numeric = NumericIndexColumn::readableName($this->column($table, 'num')) !== null;
        if (!$numeric && \DB::connection()->getDriverName() !== 'sqlsrv') {
            $this->markTestSkipped('a database without the numeric index column keeps the text');
        }
        $cases = [
            'num gt 9' => ['10', '3000000000'], 'num gte 9' => ['10', '9', '3000000000'], 'num lt 0' => ['-3'], 'num lte 10' => ['10', '9', '-3'],
            'num gt 2147483647' => ['3000000000'], 'num gt 9.5' => ['10', '3000000000'],
        ];
        foreach ($cases as $q => $expected) {
            $this->assertSame($expected, $this->values($table, 'query-column', 'orderby=id&q=' . rawurlencode($q), 'num'), $q);
        }
        $this->assertSame(['12.5', '100'], array_map(fn ($v) => strval(floatval($v)), $this->values($table, 'query-column', 'orderby=id&q=' . rawurlencode('amount gt 9'), 'amount')));
        $this->assertSame([null, '-3', '9', '10', '3000000000'], $this->values($table, '', 'orderby=num', 'num'));
        $this->assertSame(['3000000000', '10', '9', '-3', null], $this->values($table, '', 'orderby=' . rawurlencode('num desc'), 'num'));
    }

    /** a text that is no number (written by an old import or a plugin) is no row, and does not stop the list */
    public function testATextThatIsNoNumberDoesNotStopTheAnswer(): void
    {
        $table = $this->filled();
        if (NumericIndexColumn::readableName($this->column($table, 'num')) === null && \DB::connection()->getDriverName() !== 'sqlsrv') {
            $this->markTestSkipped('a database without the numeric index column keeps the text');
        }
        $id = $table->getValueModel()->query()->orderBy('id')->value('id');
        \DB::table(getDBTableName($table))->where('id', $id)->update(['value' => json_encode(['num' => 'abc', 'name' => 'row'])]);
        $this->assertNotContains('abc', $this->values($table, 'query-column', 'orderby=id&q=' . rawurlencode('num gt 9999'), 'num'), 'not a number over 9999');
        $this->assertCount(count(self::ROWS), $this->values($table, '', 'orderby=num', 'num'));
    }

    public function testTheSqlOfMySqlIsAsItWas(): void
    {
        $table = $this->filled();
        $column = $this->column($table, 'num');
        /** @var \Exceedone\Exment\Database\Query\Grammars\GrammarInterface $grammar */
        $grammar = \DB::getQueryGrammar();
        $text = TypedComparison::textExpression(PhysicalColumnType::DECIMAL, 'x');
        $this->assertNull(TypedComparison::textExpression(PhysicalColumnType::BIGINT, 'x'));
        if (\DB::connection()->getDriverName() === 'sqlsrv') {
            $this->assertSame('bigint', $grammar->getCastString(DatabaseDataType::TYPE_INTEGER, true));
            $this->assertTrue(NumericIndexColumn::castsWithoutKey($column));
            foreach (['12.50000000' => '12.5', '0.00000000' => '0', '100.00000000' => '100', '-0.05000000' => '-0.05', '10.01000000' => '10.01'] as $stored => $shown) {
                $row = (array)\DB::selectOne('select ' . str_replace('x)', 'cast(? as decimal(22,8)))', strval($text)) . ' as t', [$stored]);
                $this->assertSame($shown, $row['t'], strval($stored));
            }
            return;
        }
        $this->assertSame('signed', $grammar->getCastString(DatabaseDataType::TYPE_INTEGER, true));
        $this->assertFalse(NumericIndexColumn::castsWithoutKey($column));
        $this->assertSame($column->column_item->getCastWrapTableColumn(), NumericIndexColumn::castExpression($column));
        $this->assertSame("trim(trailing '.' from trim(trailing '0' from cast(x as char)))", $text);
    }
}
