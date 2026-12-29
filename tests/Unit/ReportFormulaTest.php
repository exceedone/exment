<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Report\Formula;
use InvalidArgumentException;

class ReportFormulaTest extends UnitTestBase
{
    public function testRetailCodesRejectAnIncorrectCheckDigit(): void
    {
        $this->assertSame(['EAN13', '4901234567894'], \Exceedone\Exment\Services\Report\Barcode::encode('EAN13', '490123456789'));
        $this->expectException(\InvalidArgumentException::class);
        \Exceedone\Exment\Services\Report\Barcode::encode('EAN13', '4901234567895');
    }

    public function testMatchingAndCalculationLabelsUsePlainLanguage(): void
    {
        foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
            $labels = require __DIR__."/../../resources/lang/{$locale}/report.php";
            foreach (['groups', 'matches', 'all_matches', 'first_match', 'oldest', 'latest', 'exists', 'missing',
                'fn_ISNULL', 'fn_COALESCE', 'fn_COUNTDISTINCT', 'fn_CONCAT'] as $key) {
                $label = explode(' · ', $labels[$key])[0];
                $this->assertNotEmpty(trim($label), "{$locale}.{$key}");
                $this->assertDoesNotMatchRegularExpression(
                    '/\b(sql|join|group by|order by|having|union|null|distinct|coalesce|isnull|nullwert|nulo)\b|널 값|結合|조인|联接/iu',
                    $label,
                    "{$locale}.{$key}"
                );
            }
        }
    }

    public function testCalculations(): void
    {
        $row = ['数量' => '3', '単価' => '0.1', '明細.金額' => [1, 2, 3, null], '区分' => ['A', 'B', 'A', 'C']];
        $cases = [
            'SUMIF("A","A",12345)' => '12345',
            '[数量] * [単価]' => '0.3', 'ROUND([数量] * [単価] * 1.1, 2)' => '0.33',
            'IF(0=0,0,1/0)' => '0', '(1+2)*3-2/4' => '8.5',
            'SUM([明細].[金額])' => '6', 'AVG([明細.金額])' => '2', 'COUNT([明細.金額])' => 3,
            'COUNTDISTINCT([区分])' => 3, 'MAX([明細.金額])' => 3, 'MIN([明細.金額])' => 1,
            'ROUNDUP(-1.121,2)' => '-1.13', 'ROUNDDOWN(-1.128,2)' => '-1.12',
            'FLOOR(-1.1)' => '-2', 'CEILING(-1.1)' => '-1', 'ABS(-9)' => '9', 'MOD(7,4)' => '3', 'POWER(2,8)' => '256',
            'IFS(1>2,1,2>=1,3)' => '3', 'AND(1=1,NOT(2<>2))' => true, 'OR(0,1)' => true,
            'ISNULL([missing])' => true, 'COALESCE([missing],"n/a")' => 'n/a', 'SWITCH(2,1,"a",2,"b","c")' => 'b',
            'SUMIF([区分],"A",[明細.金額])' => '4', 'COUNTIF([区分],"A")' => '2',
            'CONCAT(LEFT("商品",1),RIGHT("品名",1))' => '商名', 'MID("売上明細",2,2)' => '上明',
            'LEN("東京")' => 2, 'TRIM(" X ")' => 'X', 'REPLACE("ABC",2,1,"G")' => 'AGC',
            'LOWER(UPPER("abc"))' => 'abc', 'SUBSTITUTE("AABB","AA","C")' => 'CBB',
            'DATE(2024,2,29)' => '2024-02-29', 'DATEADD("2024-02-29",1)' => '2024-03-01',
            'DATEDIFF("2024-02-28","2024-03-01")' => 2, 'EOMONTH("2024-01-31",1)' => '2024-02-29',
            'YEAR("2026-12-29")' => 2026, 'MONTH("2026-12-29")' => 12, 'DAY("2026-12-29")' => 29,
            'WEEKDAY("2026-12-27")' => 1,
        ];
        foreach ($cases as $expr => $expected) {
            $this->assertSame($expected, (new Formula($expr))->calculate($row), $expr);
        }
    }

    public function testReportContext(): void
    {
        $rows = [['x' => 4], ['x' => 5]];
        $context = ['PAGE' => 2, 'TOTALPAGES' => 3, 'ROWNUMBER' => 5, 'GROUPSUM' => $rows, 'PAGESUM' => $rows, 'GROUPCOUNT' => $rows, 'RUNNINGSUM' => $rows, 'PREVIOUS' => $rows[0], 'NEXT' => $rows[1]];
        foreach (['PAGE()' => 2, 'TOTALPAGES()' => 3, 'ROWNUMBER()' => 5, 'GROUPSUM([x])' => '9', 'GROUPCOUNT([x])' => 2, 'PAGESUM([x])' => '9', 'RUNNINGSUM([x])' => '9', 'PREVIOUS([x])' => 4, 'NEXT([x])' => 5] as $expr => $value) {
            $this->assertSame($value, (new Formula($expr))->calculate([], $context));
        }
    }

    public function testOnlyKnownFunctionsAndCompleteExpressions(): void
    {
        foreach (['', 'F(1)', '1+', '(1', '1 2', 'ROUND(1)', '1;', '["x"]()', 'POWER(1,99)', 'DATE(2026,2,29)', str_repeat('(', 26).'1'.str_repeat(')', 26)] as $expr) {
            try {
                (new Formula($expr))->calculate([]);
                $this->fail($expr);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\Brick\Math\Exception\DivisionByZeroException::class);
        (new Formula('1/0'))->calculate([]);
    }
}
