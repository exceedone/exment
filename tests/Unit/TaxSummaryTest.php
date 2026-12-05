<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Document\TaxSummary;

/**
 * The totals of a document by tax rate (forms without templates, phase F1): the lines are
 * grouped by rate, and the tax of each rate is rounded once (the qualified invoice rule).
 */
class TaxSummaryTest extends UnitTestBase
{
    public function testMixedRatesAreGroupedFromTheHighestRate(): void
    {
        $summary = TaxSummary::calculate([
            ['amount' => 500, 'rate' => 0],
            ['amount' => 6000, 'rate' => 10],
            ['amount' => 3000, 'rate' => 8],
            ['amount' => 4000, 'rate' => 10],
        ]);

        $this->assertSame([10, 8, 0], array_keys($summary->byRate()));
        $this->assertSame(
            ['rate' => 10, 'reduced' => false, 'tax_included' => false, 'subtotal' => 10000, 'tax' => 1000, 'total' => 11000, 'count' => 2],
            $summary->forRate(10)
        );
        $this->assertSame(
            ['rate' => 8, 'reduced' => true, 'tax_included' => false, 'subtotal' => 3000, 'tax' => 240, 'total' => 3240, 'count' => 1],
            $summary->forRate(8)
        );
        $this->assertSame(
            ['rate' => 0, 'reduced' => false, 'tax_included' => false, 'subtotal' => 500, 'tax' => 0, 'total' => 500, 'count' => 1],
            $summary->forRate(0)
        );
        $this->assertNull($summary->forRate(5));
        $this->assertSame(13500, $summary->subtotal());
        $this->assertSame(1240, $summary->tax());
        $this->assertSame(14740, $summary->total());
        $this->assertFalse($summary->isEmpty());
    }

    public function testTheTaxIsRoundedOncePerRateNotPerLine(): void
    {
        // per line: 105 × 8% = 8.4 → 8, three times = 24. Once per rate: 315 × 8% = 25.2 → 25
        // per line: 99 × 10% = 9.9 → 9, three times = 27. Once per rate: 297 × 10% = 29.7 → 29
        $summary = TaxSummary::calculate([
            ['amount' => 105, 'rate' => 8],
            ['amount' => 99, 'rate' => 10],
            ['amount' => 105, 'rate' => 8],
            ['amount' => 99, 'rate' => 10],
            ['amount' => 105, 'rate' => 8],
            ['amount' => 99, 'rate' => 10],
        ]);

        $this->assertSame(25, $summary->forRate(8)['tax'] ?? null);
        $this->assertSame(29, $summary->forRate(10)['tax'] ?? null);
        $this->assertSame(54, $summary->tax());
        $this->assertSame(612 + 54, $summary->total());
    }

    public function testRoundingModes(): void
    {
        $cases = [
            // amount, rate, floor, round, ceil
            [1234, 10, 123, 123, 124], // 123.4
            [1235, 10, 123, 124, 124], // 123.5: half goes up
            [1236, 10, 123, 124, 124], // 123.6
            [1250, 8, 100, 100, 100],  // 100 exactly: no rounding
            [1, 8, 0, 0, 1],           // 0.08
            [7, 8, 0, 1, 1],           // 0.56
        ];
        foreach ($cases as [$amount, $rate, $floor, $round, $ceil]) {
            foreach ([TaxSummary::ROUNDING_FLOOR => $floor, TaxSummary::ROUNDING_ROUND => $round, TaxSummary::ROUNDING_CEIL => $ceil] as $mode => $expected) {
                $summary = TaxSummary::calculate([['amount' => $amount, 'rate' => $rate]], $mode);
                $this->assertSame($expected, $summary->tax(), "{$amount} × {$rate}% {$mode}");
                $this->assertSame($amount + $expected, $summary->total(), "{$amount} × {$rate}% {$mode}");
                $this->assertSame($mode, $summary->rounding());
            }
        }
    }

    public function testTheDefaultRoundingIsFloor(): void
    {
        $this->assertSame(TaxSummary::ROUNDING_FLOOR, TaxSummary::calculate([])->rounding());
        $this->assertSame(123, TaxSummary::calculate([['amount' => 1239, 'rate' => 10]])->tax());
    }

    public function testAnUnknownRoundingIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TaxSummary::calculate([['amount' => 100, 'rate' => 10]], 'truncate');
    }

    public function testTaxIncludedLines(): void
    {
        $summary = TaxSummary::calculate([
            ['amount' => 11000, 'rate' => 10, 'taxIncluded' => true],
            ['amount' => 1080, 'rate' => 8, 'taxIncluded' => true],
        ]);

        $this->assertSame(
            ['rate' => 10, 'reduced' => false, 'tax_included' => true, 'subtotal' => 10000, 'tax' => 1000, 'total' => 11000, 'count' => 1],
            $summary->forRate(10)
        );
        $this->assertSame(
            ['rate' => 8, 'reduced' => true, 'tax_included' => true, 'subtotal' => 1000, 'tax' => 80, 'total' => 1080, 'count' => 1],
            $summary->forRate(8)
        );
        $this->assertSame(11000, $summary->subtotal());
        $this->assertSame(1080, $summary->tax());
        $this->assertSame(12080, $summary->total());
    }

    public function testTaxIncludedRoundingIsOnTheTaxInsideTheTotal(): void
    {
        // 1000 × 10 / 110 = 90.909...
        foreach ([TaxSummary::ROUNDING_FLOOR => 90, TaxSummary::ROUNDING_ROUND => 91, TaxSummary::ROUNDING_CEIL => 91] as $mode => $tax) {
            $rate = TaxSummary::calculate([['amount' => 1000, 'rate' => 10, 'taxIncluded' => true]], $mode)->forRate(10);
            $this->assertNotNull($rate, $mode);
            $this->assertSame($tax, $rate['tax'], $mode);
            $this->assertSame(1000 - $tax, $rate['subtotal'], $mode);
            $this->assertSame(1000, $rate['total'], $mode);
        }

        // once per rate: 3 × 330 = 990 → 990 × 8 / 108 = 73.33 → 73 (per line: 24.44 → 24, × 3 = 72)
        $summary = TaxSummary::calculate(array_fill(0, 3, ['amount' => 330, 'rate' => 8, 'taxIncluded' => true]));
        $this->assertSame(73, $summary->tax());
        $this->assertSame(917, $summary->subtotal());
        $this->assertSame(990, $summary->total());
    }

    public function testTheDefaultOfTaxIncludedAndOneRateEachWay(): void
    {
        // the default (the price mode of the whole document) is used when a line does not say
        $summary = TaxSummary::calculate([
            ['amount' => 2200, 'rate' => 10],
            ['amount' => 1000, 'rate' => 8, 'taxIncluded' => false],
        ], TaxSummary::ROUNDING_FLOOR, true);

        $this->assertSame(['subtotal' => 2000, 'tax' => 200, 'total' => 2200], array_intersect_key($summary->forRate(10) ?? [], array_flip(['subtotal', 'tax', 'total'])));
        $this->assertSame(['subtotal' => 1000, 'tax' => 80, 'total' => 1080], array_intersect_key($summary->forRate(8) ?? [], array_flip(['subtotal', 'tax', 'total'])));
        $this->assertSame(3280, $summary->total());
    }

    public function testTaxIncludedAndExcludedLinesOfOneRateAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Line 1');
        TaxSummary::calculate([
            ['amount' => 1000, 'rate' => 10, 'taxIncluded' => false],
            ['amount' => 1100, 'rate' => 10, 'taxIncluded' => true],
        ]);
    }

    public function testZeroPercentLines(): void
    {
        foreach ([false, true] as $included) {
            foreach (TaxSummary::ROUNDINGS as $mode) {
                $summary = TaxSummary::calculate([
                    ['amount' => 5000, 'rate' => 0, 'taxIncluded' => $included],
                    ['amount' => 333, 'rate' => '0'],
                ], $mode, $included);
                $this->assertSame(
                    ['rate' => 0, 'reduced' => false, 'tax_included' => $included, 'subtotal' => 5333, 'tax' => 0, 'total' => 5333, 'count' => 2],
                    $summary->forRate(0),
                    $mode
                );
                $this->assertSame([0], array_keys($summary->byRate()));
            }
        }

        // a line of 0 yen still shows its rate
        $summary = TaxSummary::calculate([['amount' => 0, 'rate' => 10]]);
        $this->assertSame([10], array_keys($summary->byRate()));
        $this->assertSame(0, $summary->total());
    }

    public function testEmptyInput(): void
    {
        foreach ([[], [['amount' => null, 'rate' => 10], ['amount' => '', 'rate' => null], ['rate' => 8]]] as $lines) {
            $summary = TaxSummary::calculate($lines);
            $this->assertTrue($summary->isEmpty());
            $this->assertSame([], $summary->byRate());
            $this->assertSame(0, $summary->subtotal());
            $this->assertSame(0, $summary->tax());
            $this->assertSame(0, $summary->total());
            $this->assertSame(['subtotal' => 0, 'tax' => 0, 'total_with_tax' => 0, 'rounding' => 'floor', 'rates' => []], $summary->toArray());
        }

        // any iterable
        $this->assertTrue(TaxSummary::calculate(new \ArrayIterator([]))->isEmpty());
    }

    public function testLargeNumbers(): void
    {
        // 12,345,678,901,234 × 10% = 1,234,567,890,123.4
        $summary = TaxSummary::calculate([['amount' => 12_345_678_901_234, 'rate' => 10]]);
        $this->assertSame(1_234_567_890_123, $summary->tax());
        $this->assertSame(13_580_246_791_357, $summary->total());

        // 11,000,000,000,001 with 10% tax inside: 1,000,000,000,000.09
        $summary = TaxSummary::calculate([['amount' => '11000000000001', 'rate' => 10, 'taxIncluded' => true]], TaxSummary::ROUNDING_CEIL);
        $this->assertSame(1_000_000_000_001, $summary->tax());
        $this->assertSame(10_000_000_000_000, $summary->subtotal());

        // many lines
        $summary = TaxSummary::calculate(array_fill(0, 2000, ['amount' => 999_999, 'rate' => 8]));
        $this->assertSame(1_999_998_000, $summary->subtotal());
        $this->assertSame(159_999_840, $summary->tax());

        // the limit
        $summary = TaxSummary::calculate([['amount' => TaxSummary::MAX_AMOUNT, 'rate' => 10]]);
        $this->assertSame(TaxSummary::MAX_AMOUNT / 10, $summary->tax());
    }

    public function testAnAmountOverTheLimitIsRefused(): void
    {
        foreach ([
            [['amount' => TaxSummary::MAX_AMOUNT + 1, 'rate' => 10]],
            [['amount' => '99999999999999999999', 'rate' => 10]],
            [['amount' => 1.0e20, 'rate' => 10]],
            [['amount' => 60_000_000_000_000, 'rate' => 10], ['amount' => 60_000_000_000_000, 'rate' => 10]],
            [['amount' => -60_000_000_000_000, 'rate' => 8], ['amount' => -60_000_000_000_000, 'rate' => 8]],
        ] as $index => $lines) {
            try {
                TaxSummary::calculate($lines);
                $this->fail("case {$index}: no exception");
            } catch (\InvalidArgumentException $ex) {
                $this->assertStringContainsString('limit', $ex->getMessage(), "case {$index}");
            }
        }
    }

    public function testDiscountLines(): void
    {
        // a discount is a negative line of the rate it discounts
        $summary = TaxSummary::calculate([
            ['amount' => 10000, 'rate' => 10],
            ['amount' => -1000, 'rate' => 10],
            ['amount' => 5000, 'rate' => 8],
            ['amount' => -555, 'rate' => 8],
        ]);
        $this->assertSame(['subtotal' => 9000, 'tax' => 900, 'total' => 9900], array_intersect_key($summary->forRate(10) ?? [], array_flip(['subtotal', 'tax', 'total'])));
        // 4445 × 8% = 355.6 → 355
        $this->assertSame(['subtotal' => 4445, 'tax' => 355, 'total' => 4800], array_intersect_key($summary->forRate(8) ?? [], array_flip(['subtotal', 'tax', 'total'])));
        $this->assertSame(14700, $summary->total());

        // a discount larger than the lines of the rate
        $summary = TaxSummary::calculate([['amount' => 100, 'rate' => 10], ['amount' => -1155, 'rate' => 10]]);
        $this->assertSame(-1055, $summary->subtotal());
        $this->assertSame(-105, $summary->tax());
    }

    public function testReturnInvoiceRoundsLikeThePositiveAmount(): void
    {
        // a return invoice (返還インボイス): the rounding is on the absolute value, so the tax
        // given back is the tax first charged, with the sign turned
        $cases = [
            // amount, rate, tax included, floor, round, ceil
            [-1055, 10, false, -105, -106, -106], // -105.5
            [-1054, 10, false, -105, -105, -106], // -105.4
            [-3000, 8, false, -240, -240, -240],
            [-1000, 10, true, -90, -91, -91],    // -90.9 inside
        ];
        foreach ($cases as [$amount, $rate, $included, $floor, $round, $ceil]) {
            foreach ([TaxSummary::ROUNDING_FLOOR => $floor, TaxSummary::ROUNDING_ROUND => $round, TaxSummary::ROUNDING_CEIL => $ceil] as $mode => $expected) {
                $negative = TaxSummary::calculate([['amount' => $amount, 'rate' => $rate, 'taxIncluded' => $included]], $mode);
                $positive = TaxSummary::calculate([['amount' => -$amount, 'rate' => $rate, 'taxIncluded' => $included]], $mode);
                $this->assertSame($expected, $negative->tax(), "{$amount} {$rate}% {$mode}");
                $this->assertSame(-$positive->tax(), $negative->tax(), "{$amount} {$rate}% {$mode}");
                $this->assertSame(-$positive->total(), $negative->total(), "{$amount} {$rate}% {$mode}");
                $this->assertSame(-$positive->subtotal(), $negative->subtotal(), "{$amount} {$rate}% {$mode}");
            }
        }
    }

    public function testValuesFromColumns(): void
    {
        // a decimal column gives "1000.00", a select of the rate may give "10" or "8%"
        $summary = TaxSummary::calculate([
            ['amount' => '1000.00', 'rate' => '10'],
            ['amount' => ' 2000 ', 'rate' => '8%'],
            ['amount' => 300.0, 'rate' => 8.0],
            ['amount' => '-100', 'rate' => 10],
        ]);
        $this->assertSame(['subtotal' => 900, 'tax' => 90, 'total' => 990], array_intersect_key($summary->forRate(10) ?? [], array_flip(['subtotal', 'tax', 'total'])));
        $this->assertSame(['subtotal' => 2300, 'tax' => 184, 'total' => 2484], array_intersect_key($summary->forRate(8) ?? [], array_flip(['subtotal', 'tax', 'total'])));
    }

    public function testWrongLinesAreRefused(): void
    {
        foreach ([
            'a fraction of a yen' => [['amount' => 100.5, 'rate' => 10]],
            'a fraction of a yen in a string' => [['amount' => '100.50', 'rate' => 10]],
            'not a number' => [['amount' => 'abc', 'rate' => 10]],
            'no rate' => [['amount' => 100]],
            'an empty rate' => [['amount' => 100, 'rate' => '']],
            'a rate over 100' => [['amount' => 100, 'rate' => 101]],
            'a negative rate' => [['amount' => 100, 'rate' => -8]],
            'a fraction of a percent' => [['amount' => 100, 'rate' => '6.5']],
            'not an array' => [100],
        ] as $case => $lines) {
            try {
                TaxSummary::calculate($lines);
                $this->fail("{$case}: no exception");
            } catch (\InvalidArgumentException $ex) {
                $this->assertStringStartsWith('Line 0', $ex->getMessage(), $case);
            }
        }
    }

    public function testReducedRatesCanBeChanged(): void
    {
        $summary = TaxSummary::calculate([['amount' => 100, 'rate' => 8], ['amount' => 100, 'rate' => 5]], TaxSummary::ROUNDING_FLOOR, false, [5]);
        $this->assertFalse($summary->forRate(8)['reduced'] ?? null);
        $this->assertTrue($summary->forRate(5)['reduced'] ?? null);
    }

    public function testToArrayForTheLayoutValues(): void
    {
        $summary = TaxSummary::calculate([
            ['amount' => 3000, 'rate' => 8],
            ['amount' => 10000, 'rate' => 10],
        ], TaxSummary::ROUNDING_ROUND);

        $this->assertSame([
            'subtotal' => 13000,
            'tax' => 1240,
            'total_with_tax' => 14240,
            'rounding' => 'round',
            'rates' => [
                ['rate' => 10, 'reduced' => false, 'tax_included' => false, 'subtotal' => 10000, 'tax' => 1000, 'total' => 11000, 'count' => 1],
                ['rate' => 8, 'reduced' => true, 'tax_included' => false, 'subtotal' => 3000, 'tax' => 240, 'total' => 3240, 'count' => 1],
            ],
        ], $summary->toArray());
    }
}
