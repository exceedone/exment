<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Storage\PhysicalColumnType as Type;
use Exceedone\Exment\Services\Storage\TypedComparison;
use Illuminate\Contracts\Database\Query\Expression;
use PHPUnit\Framework\Attributes\DataProvider;

/** The value of a condition on a typed column, before the query (TypedComparison). */
class TypedComparisonTest extends UnitTestBase
{
    /** @return array<int, array{0: string, 1: mixed, 2: int|string|null}> */
    public static function equal(): array
    {
        return [
            [Type::BIGINT, '10', 10], [Type::BIGINT, ' 10 ', 10], [Type::BIGINT, '1,000', 1000], [Type::BIGINT, '-1,000', -1000],
            [Type::BIGINT, '007', 7], [Type::BIGINT, '-0', 0], [Type::BIGINT, 10, 10], [Type::BIGINT, 10.0, 10], [Type::BIGINT, true, 1],
            [Type::BIGINT, '10A', null], [Type::BIGINT, 'abc', null], [Type::BIGINT, '', null], [Type::BIGINT, ',', null],
            [Type::BIGINT, '1 000', null], [Type::BIGINT, '１２', null], [Type::BIGINT, '+5', null], [Type::BIGINT, '10.5', null],
            [Type::BIGINT, 10.5, null], [Type::BIGINT, "10\n", 10], [Type::BIGINT, '12345678901234567890', null],
            [Type::BIGINT, '123456789012345678', 123456789012345678], [Type::BIGINT, '[]', null], [Type::BIGINT, INF, null],
            [Type::UINT, '3', 3], [Type::UINT, '3000000000', null], [Type::UINT, '-1', null],
            [Type::DECIMAL, '12.5', '12.50000000'], [Type::DECIMAL, '12.50', '12.50000000'], [Type::DECIMAL, '12.', '12.00000000'],
            [Type::DECIMAL, '.5', '0.50000000'], [Type::DECIMAL, '1,234.5', '1234.50000000'], [Type::DECIMAL, '-0', '0.00000000'],
            [Type::DECIMAL, '-0.0', '0.00000000'], [Type::DECIMAL, '1e3', '1000.00000000'], [Type::DECIMAL, '1.0E-8', '0.00000001'],
            [Type::DECIMAL, '0.000000001', null], [Type::DECIMAL, '12.123456789', null], [Type::DECIMAL, 0.1 + 0.2, '0.30000000'],
            [Type::DECIMAL, '+5', null], [Type::DECIMAL, '１２', null], [Type::DECIMAL, '12.5A', null], [Type::DECIMAL, '1.2.3', null],
            [Type::DECIMAL, '.', null], [Type::DECIMAL, '123456789012345', null], [Type::DECIMAL, 5, '5.00000000'],
            [Type::DATE, '2026-12-22', '2026-12-22'], [Type::DATE, '2026/12/22', '2026-12-22'], [Type::DATE, '2026/1/2', '2026-01-02'],
            [Type::DATE, '2026-12-22 00:00', '2026-12-22'], [Type::DATE, '2026-12-22 00:00:00', '2026-12-22'], [Type::DATE, '2026-12-22 10:00', null],
            [Type::DATE, '2026-02-30', null], [Type::DATE, '2026-12', null], [Type::DATE, '2026', null], [Type::DATE, '20261222', null],
            [Type::DATE, '2026-12-22x', null], [Type::DATE, '2026-12/22', null], [Type::DATE, 'x', null], [Type::DATE, '0000-00-00', null],
            [Type::DATE, '2026-12-22T00:00:00Z', null],
            [Type::DATETIME, '2026-12-22 10:20:30', '2026-12-22 10:20:30'], [Type::DATETIME, '2026-12-22T10:20', '2026-12-22 10:20:00'],
            [Type::DATETIME, '2026-12-22', '2026-12-22 00:00:00'], [Type::DATETIME, '2026-12-22 10:20:30.000', '2026-12-22 10:20:30'],
            [Type::DATETIME, '2026-12-22 10:20:30.5', null], [Type::DATETIME, '2026-12-22 25:00', null], [Type::DATETIME, 'abc', null],
            [Type::TIME, '10:20', '10:20:00'], [Type::TIME, '10:20:30', '10:20:30'], [Type::TIME, '0', null], [Type::TIME, '24:00', null], [Type::TIME, 'x', null],
            [Type::TINYINT, '1', 1], [Type::TINYINT, '0', 0], [Type::TINYINT, 0, 0], [Type::TINYINT, true, 1], [Type::TINYINT, '2', null],
            [Type::TINYINT, 'YES', null], [Type::TINYINT, '', null], [Type::TINYINT, '[]', null],
        ];
    }

    /**
     * @param mixed $value
     * @param int|string|null $expected
     */
    #[DataProvider('equal')]
    public function testTheValueOfTheType(string $type, $value, $expected): void
    {
        $this->assertSame($expected, TypedComparison::equalTo($type, $value));
    }

    /** @return array<int, array{0: string, 1: string, 2: mixed, 3: string}> */
    public static function conditions(): array
    {
        return [
            [Type::BIGINT, '=', '10A', 'none'], [Type::BIGINT, '<>', '10A', 'filled'], [Type::BIGINT, '!=', '1,000', '!= 1000'],
            [Type::BIGINT, '>', '10.5', '> 10'], [Type::BIGINT, '>=', '10.5', '> 10'], [Type::BIGINT, '<', '10.5', '<= 10'], [Type::BIGINT, '<=', '10.5', '<= 10'],
            [Type::BIGINT, '<', '-10.5', '<= -11'], [Type::BIGINT, '>=', '-10.5', '> -11'], [Type::BIGINT, '>=', '10.0', '>= 10'], [Type::BIGINT, '>', 'abc', 'none'],
            [Type::BIGINT, '<', '1e30', 'filled'], [Type::BIGINT, '>', '1e30', 'none'], [Type::BIGINT, '<', '-1e30', 'none'], [Type::BIGINT, '>', '-1e30', 'filled'],
            [Type::UINT, '>', '-1', '> -1'],
            [Type::DECIMAL, '>', '12.345', '> 12.345'], [Type::DECIMAL, '<=', '1,000', '<= 1000.0'], [Type::DECIMAL, '=', '12.5', '= 12.50000000'],
            [Type::DATE, '<=', '2026-02-31', '<= 2026-02-28'], [Type::DATE, '>=', '2026-02-31', '> 2026-02-28'], [Type::DATE, '<', '2026-02-10 10:00:00', '<= 2026-02-10'],
            [Type::DATE, '>=', '2026-02-10 10:00:00', '> 2026-02-10'], [Type::DATE, '>', '2026-02-10 00:00:00', '> 2026-02-10'], [Type::DATE, '>', 'x', 'none'],
            [Type::DATETIME, '<=', '2026-02-10', '<= 2026-02-10 00:00:00'], [Type::DATETIME, '>', '2026-02-31', '> 2026-02-28 23:59:59'],
            [Type::TIME, '<', '24:00:00', '<= 23:59:59'], [Type::TIME, '>', '0', 'none'],
            [Type::DECIMAL, 'like', '12.5', '= 12.50000000'], [Type::DECIMAL, 'LIKE', '12.50', 'none'], [Type::DECIMAL, 'not like', '12.5', '<> 12.50000000'],
            [Type::DECIMAL, 'not like', 'x', 'filled'], [Type::DECIMAL, 'like', '%50%', 'text like %50%'], [Type::DATE, 'like', '2026-0%', 'text like 2026-0%'],
        ];
    }

    /** @param mixed $value */
    #[DataProvider('conditions')]
    public function testTheConditionOfTheType(string $type, string $operator, $value, string $expected): void
    {
        $condition = TypedComparison::condition($type, $operator, $value);
        $compared = $condition[2] ?? null;
        $compared = $compared instanceof Expression ? $compared->getValue(\DB::connection()->getQueryGrammar()) : $compared;
        $text = $condition[0] === TypedComparison::COMPARE ? ($condition[1] ?? '') . ' ' . strval($compared)
            : ($condition[0] === TypedComparison::TEXT ? 'text ' . ($condition[1] ?? '') . ' ' . strval($compared) : $condition[0]);
        $this->assertSame($expected, $text);
    }

    public function testAKeyThatIsNotATypedColumnIsLeftAlone(): void
    {
        foreach (['id', 'value->code', 'exm__a.column_b', 'pcol_zzzzzzzz', 'x.pcol_', null, 5, \DB::raw('count(*)'), \DB::raw('sum(pcol_abc)')] as $key) {
            $this->assertNull(TypedComparison::typeOf($key));
        }
        $query = \DB::table('custom_tables')->where('id', '10A')->whereIn('table_name', ['a', '1,000'])->where('value->x', '<>', 'b')->whereBetween('id', [1, 2]);
        $this->assertSame(['10A', 'a', '1,000', 'b', 1, 2], $query->getBindings());
    }
}
