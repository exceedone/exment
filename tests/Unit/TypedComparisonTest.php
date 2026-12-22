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
            [Type::UINT, '3', 3], [Type::UINT, '1,2', null], [Type::UINT, '01', null], [Type::UINT, ' 3', null], [Type::UINT, '3 ', 3], [Type::UINT, '3.0', null], [Type::UINT, 3, 3], [Type::UINT, '1,2,3', null], [Type::UINT, '1,', null], [Type::UINT, '3000000000', null], [Type::UINT, '-1', null],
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
            [Type::UINT, '>', '-1', '> -1'], [Type::UINT, '=', '1,2', 'none'], [Type::UINT, '<>', '1,2', 'filled'], [Type::UINT, '>', '1,2', 'none'],
            [Type::DECIMAL, '>', '12.345', '> 12.345'], [Type::DECIMAL, '<=', '1,000', '<= 1000.0'], [Type::DECIMAL, '=', '12.5', '= 12.50000000'],
            [Type::DATE, '<=', '2026-02-31', '<= 2026-02-28'], [Type::DATE, '>=', '2026-02-31', '> 2026-02-28'], [Type::DATE, '<', '2026-02-10 10:00:00', '<= 2026-02-10'],
            [Type::DATE, '>=', '2026-02-10 10:00:00', '> 2026-02-10'], [Type::DATE, '>', '2026-02-10 00:00:00', '> 2026-02-10'], [Type::DATE, '>', 'x', 'none'],
            [Type::DATETIME, '<=', '2026-02-10', '< 2026-02-10 00:00:00'], [Type::DATETIME, '>', '2026-02-10 1', '>= 2026-02-10 10:00:00'], [Type::DATETIME, '<', '2026/02/10', '< 2026-02-10 00:00:00'],
            [Type::DATE, '>', '2026-12', '>= 2026-12-01'], [Type::DATE, '<=', '2026-12', '< 2026-12-01'], [Type::DATE, '>=', '2026', '>= 2026-01-01'], [Type::DATE, '=', '2026-12', 'none'], [Type::DATE, '<>', '2026-12', 'filled'], [Type::DATE, '>=', '2026-13', 'none'],
            [Type::TIME, '>=', '12:3', '>= 12:30:00'], [Type::TIME, '<=', '12', '< 12:00:00'], [Type::DATETIME, '>', '2026-02-31', '> 2026-02-28 23:59:59'],
            [Type::TIME, '<', '24:00:00', '<= 23:59:59'], [Type::TIME, '>', 'x', 'none'],
            [Type::DECIMAL, 'like', '12.5', '= 12.50000000'], [Type::DECIMAL, 'LIKE', '12.50', 'none'], [Type::DECIMAL, 'not like', '12.5', '<> 12.50000000'],
            [Type::DECIMAL, 'not like', 'x', 'filled'], [Type::DECIMAL, 'like', '%50%', 'text like %50%'], [Type::DATE, 'like', '%-0%', 'text like %-0%'], [Type::BIGINT, 'not like', '12%', 'text not like 12%'],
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

    /**
     * The values found for a word are the ones whose text begins with it, as a text index finds them.
     */
    public function testTheValuesThatBeginWithAWord(): void
    {
        $texts = [
            Type::BIGINT => ['0', '1', '-1', '5', '-5', '10', '12', '-12', '100', '120', '123', '129', '130', '1000', '1200', '1299', '-120', '-129', '-1299', '12345', '100000', '999999999999999999', '-999999999999999999', '123456789012345678'],
            Type::UINT => ['0', '1', '2', '12', '120', '129', '2147483647', '1299999999'],
            Type::DECIMAL => ['0', '0.5', '-0.5', '0.05', '1', '-1', '10', '12', '12.5', '12.05', '12.50000001', '12.55', '12.6', '12.99999999', '13', '120', '120.5', '129.9', '1000', '1000.5', '-12', '-12.5', '-12.05', '-12.6', '-120', '99999999999999.99999999', '-99999999999999.99999999', '0.00000001', '1200000000000.1'],
            Type::DATE => ['1000-01-01', '1999-12-31', '2024-02-29', '2025-02-28', '2026-01-01', '2026-01-09', '2026-01-10', '2026-02-20', '2026-02-28', '2026-10-01', '2026-11-30', '2026-12-01', '2026-12-02', '2026-12-20', '2026-12-22', '2026-12-29', '2026-12-31', '2027-01-01', '9999-12-31'],
            Type::DATETIME => ['2026-12-02 00:00:00', '2026-12-20 00:00:00', '2026-12-22 01:59:59', '2026-12-22 09:05:00', '2026-12-22 10:00:00', '2026-12-22 19:59:59', '2026-12-22 23:59:59', '2026-12-29 23:59:59', '2027-01-01 00:00:00'],
            Type::TIME => ['00:00:00', '01:02:03', '09:59:59', '10:00:00', '12:30:00', '12:34:56', '12:39:59', '19:59:59', '20:00:00', '23:59:59'],
            Type::TINYINT => ['0', '1'],
        ];
        $words = ['0', '00', '1', '2', '5', '9', '10', '12', '13', '120', '1,000', '１２', '-', '-0', '-0.', '-1', '-12', '-12.', '-12.0', '-12.5', '-5', '.5', '0.', '0.0', '0.5', '12.', '12.0', '12.5', '12.50', '12.500000000',
            '12.00000000', '12.5000000', '2026', '2026-', '2026-0', '2026-00', '2026-1', '2026-12', '2026-13', '2026-12-', '2026-12-0', '2026-12-2', '2026-12-22', '2026-12-32', '2026-12-3', '2026-02-3', '2026-02-29', '202', '20260', '2026-12-22 ',
            '2026-12-22 0', '2026-12-22 1', '2026-12-22 2', '2026-12-22 10:', '2026-12-22 10:0', '2026-12-22 24', '2026-12-2 1', '12:', '12:3', '12:30', '12:34:5', '12:3:', '23:59:59', '24', '1 2', 'abc', '東京', 'yes', '99999999999999', '999999999999999999', '9999999999999999999', '12345678901234567890'];
        $wrong = [];
        foreach ($texts as $type => $values) {
            foreach ($words as $word) {
                $expected = array_values(array_filter($values, function (string $value) use ($type, $word): bool {
                    // "12.50" also finds 12.5 in a decimal column: a value stored with that text is shown so
                    $zeros = $type === Type::DECIMAL && preg_match('/^(-?)\d+\.\d{0,7}0$/D', $word) === 1
                        && rtrim(rtrim($word, '0'), '.') === $value;
                    return $zeros || str_starts_with($value, $word);
                }));
                $found = array_values(array_filter($values, fn (string $value) => $this->passes($type, $value, TypedComparison::condition($type, 'like', $word . '%'))));
                if ($found !== $expected) {
                    $wrong[] = "$type '$word%': " . json_encode($found) . ', expected ' . json_encode($expected);
                }
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
        // a word no value begins with asks nothing of the column
        $this->assertSame([TypedComparison::NONE], TypedComparison::condition(Type::BIGINT, 'like', 'abc%'));
        $this->assertSame([TypedComparison::NONE], TypedComparison::condition(Type::DATE, 'like', '%東京%'));
        $this->assertSame([TypedComparison::FILLED], TypedComparison::condition(Type::DATE, 'not like', '%x%'));
        $this->assertSame([TypedComparison::FILLED], TypedComparison::condition(Type::DATE, 'like', '%'));
        // a wildcard inside the word: the text of the column, as on a JSON table
        $this->assertSame([TypedComparison::TEXT, 'like', '1_2%'], TypedComparison::condition(Type::BIGINT, 'like', '1_2%'));
        $this->assertSame([TypedComparison::TEXT, 'like', '1%2%'], TypedComparison::condition(Type::BIGINT, 'like', '1%2%'));
    }

    /** The order of two numbers, digit by digit (a float does not keep 18 digits). */
    private function order(string $a, string $b): int
    {
        $digits = function (string $number): string {
            [$int, $fraction] = explode('.', ltrim($number, '-') . '.');
            return str_pad($int, 25, '0', STR_PAD_LEFT) . str_pad($fraction, 8, '0');
        };
        $sign = fn (string $number): int => trim($number, '-0.') === '' ? 0 : ($number[0] === '-' ? -1 : 1);
        return $sign($a) !== $sign($b) ? $sign($a) <=> $sign($b) : $sign($a) * strcmp($digits($a), $digits($b));
    }

    /**
     * Whether a value is in the ranges of a condition.
     *
     * @param array{0: string, 1?: string, 2?: mixed} $condition
     */
    private function passes(string $type, string $value, array $condition): bool
    {
        if ($condition[0] !== TypedComparison::RANGES) {
            return $condition[0] === TypedComparison::FILLED;
        }
        $number = !in_array($type, [Type::DATE, Type::DATETIME, Type::TIME], true);
        $compare = function (string $operator, $bound) use ($value, $number): bool {
            $bound = $bound instanceof Expression ? $bound->getValue(\DB::connection()->getQueryGrammar()) : $bound;
            $order = $number ? $this->order($value, strval($bound)) : strcmp($value, strval($bound));
            return ['>=' => $order >= 0, '>' => $order > 0, '<=' => $order <= 0, '<' => $order < 0][$operator];
        };
        foreach ((array)($condition[2] ?? []) as [$low, $from, $high, $to]) {
            if ($compare($low, $from) && $compare($high, $to)) {
                return true;
            }
        }
        return false;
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
