<?php

namespace Exceedone\Exment\Services\Document;

/**
 * The totals of a document (quote, invoice, delivery note, receipt) by tax rate, as a qualified
 * invoice (適格請求書) needs them: the lines are grouped by tax rate (10%, 8% reduced, 0% / exempt),
 * and each rate has its subtotal, its tax and its total with tax, in whole yen.
 *
 * The rule of the qualified invoice system (インボイス制度) on fractions:
 *   消費税額の端数処理は「1 つの適格請求書につき、税率ごとに 1 回」だけ行う。
 *   品目（明細の行）ごとに税を計算して端数を処理し、それを足し合わせてはいけない。
 * So this class first adds up the amounts of the lines of one rate, and rounds the tax of that
 * sum once (floor = 切り捨て by default, or round = 四捨五入, ceil = 切り上げ). It never rounds
 * the tax of a line.
 *
 * - Tax-exclusive lines (税抜): tax = subtotal × rate / 100, rounded once; total = subtotal + tax.
 * - Tax-inclusive lines (税込): tax = total × rate / (100 + rate), rounded once; subtotal = total - tax.
 * - Within one rate, the lines must all be tax-exclusive or all tax-inclusive (the rule needs one
 *   rounding per rate, and a mix has no single sum to round). Different rates may differ.
 * - Negative lines (discounts, a return invoice 返還インボイス) are added like the others. The
 *   rounding is applied to the absolute value, so a negative sum rounds like the positive one
 *   (floor of -95.45 is -95, not -96): the same amount of tax back as the tax first charged.
 * - The arithmetic is in integers (no float), so there is no 1-yen error from binary fractions.
 *
 * Pure logic: no database, no Laravel, no user interface. The line shape is generic: for the
 * sales pack, a line of sales_quote_detail is ['amount' => amount, 'rate' => tax_rate (10/8/0)].
 *
 * Usage:
 *   $summary = TaxSummary::calculate([
 *       ['amount' => 10000, 'rate' => 10],
 *       ['amount' => 3000, 'rate' => 8],
 *       ['amount' => 500, 'rate' => 0],
 *   ]);
 *   $summary->total();      // 14740 (11000 + 3240 + 500)
 *   $summary->byRate();     // [10 => [...], 8 => [...], 0 => [...]]
 *   $summary->toArray();    // for the layout values @tax.*
 */
class TaxSummary
{
    /** 切り捨て (the default, and the most used) */
    public const ROUNDING_FLOOR = 'floor';
    /** 四捨五入 (half away from zero) */
    public const ROUNDING_ROUND = 'round';
    /** 切り上げ */
    public const ROUNDING_CEIL = 'ceil';

    public const ROUNDINGS = [self::ROUNDING_FLOOR, self::ROUNDING_ROUND, self::ROUNDING_CEIL];

    /** the reduced rate of Japan (軽減税率), marked "※" on a qualified invoice */
    public const DEFAULT_REDUCED_RATES = [8];

    /**
     * The largest sum of one rate, in yen (absolute value). The arithmetic multiplies a sum by
     * up to 100 × 200, which must stay inside a 64-bit integer.
     */
    public const MAX_AMOUNT = 100_000_000_000_000; // 100 trillion yen

    /**
     * @var array<int, array{rate: int, reduced: bool, tax_included: bool, subtotal: int, tax: int, total: int, count: int}>
     */
    protected array $rates;

    protected string $rounding;

    /**
     * @param array<int, array{rate: int, reduced: bool, tax_included: bool, subtotal: int, tax: int, total: int, count: int}> $rates
     */
    protected function __construct(array $rates, string $rounding)
    {
        $this->rates = $rates;
        $this->rounding = $rounding;
    }

    /**
     * Compute the totals of the lines.
     *
     * A line is an array with:
     * - amount: the amount of the line in yen (an integer, or a numeric string / float with no
     *   fraction such as "1000.00" from a decimal column). A line whose amount is null or '' is
     *   skipped (a comment line of a quote).
     * - rate: the tax rate in percent, an integer from 0 to 100 (10, 8, 0).
     * - taxIncluded: (optional) true when the amount includes the tax. Default: $taxIncluded.
     *
     * @param iterable<array-key, mixed> $lines the lines (each an array)
     * @param string $rounding one of ROUNDINGS (default floor)
     * @param bool $taxIncluded the default of taxIncluded for the lines that do not have it
     * @param array<int> $reducedRates the rates marked as reduced (default: 8)
     * @throws \InvalidArgumentException a wrong line, rounding, or a sum over MAX_AMOUNT
     */
    public static function calculate(
        iterable $lines,
        string $rounding = self::ROUNDING_FLOOR,
        bool $taxIncluded = false,
        array $reducedRates = self::DEFAULT_REDUCED_RATES
    ): self {
        if (!in_array($rounding, self::ROUNDINGS, true)) {
            throw new \InvalidArgumentException("Unknown rounding: {$rounding}");
        }

        /** @var array<int, array{sum: int, tax_included: bool, count: int}> $groups */
        $groups = [];
        foreach ($lines as $index => $line) {
            if (!is_array($line)) {
                throw new \InvalidArgumentException("Line {$index}: not an array");
            }
            $rawAmount = $line['amount'] ?? null;
            if ($rawAmount === null || $rawAmount === '') {
                continue;
            }
            $amount = static::toYen($rawAmount, $index);
            $rate = static::toRate($line['rate'] ?? null, $index);
            $included = array_key_exists('taxIncluded', $line) ? (bool)$line['taxIncluded'] : $taxIncluded;

            if (!isset($groups[$rate])) {
                $groups[$rate] = ['sum' => 0, 'tax_included' => $included, 'count' => 0];
            } elseif ($groups[$rate]['tax_included'] !== $included) {
                throw new \InvalidArgumentException("Line {$index}: the lines of the rate {$rate}% mix tax-included and tax-excluded amounts");
            }

            $sum = $groups[$rate]['sum'] + $amount;
            if (abs($sum) > self::MAX_AMOUNT) {
                throw new \InvalidArgumentException("Line {$index}: the sum of the rate {$rate}% is over the limit");
            }
            $groups[$rate]['sum'] = $sum;
            $groups[$rate]['count']++;
        }

        // 10%, 8%, 0%: the order of a Japanese invoice
        krsort($groups);

        $rates = [];
        foreach ($groups as $rate => $group) {
            $sum = $group['sum'];
            if ($group['tax_included']) {
                // the tax inside the total with tax: total × rate / (100 + rate), rounded once
                $tax = static::divide($sum * $rate, 100 + $rate, $rounding);
                $subtotal = $sum - $tax;
                $total = $sum;
            } else {
                // the tax on the subtotal: subtotal × rate / 100, rounded once
                $tax = static::divide($sum * $rate, 100, $rounding);
                $subtotal = $sum;
                $total = $sum + $tax;
            }
            $rates[$rate] = [
                'rate' => $rate,
                'reduced' => in_array($rate, $reducedRates, true),
                'tax_included' => $group['tax_included'],
                'subtotal' => $subtotal,
                'tax' => $tax,
                'total' => $total,
                'count' => $group['count'],
            ];
        }

        return new self($rates, $rounding);
    }

    /**
     * The totals of each rate, keyed by the rate, from the highest rate (10, 8, 0).
     * subtotal: without tax (税抜), tax: the tax of the rate (消費税額), total: with tax (税込).
     *
     * @return array<int, array{rate: int, reduced: bool, tax_included: bool, subtotal: int, tax: int, total: int, count: int}>
     */
    public function byRate(): array
    {
        return $this->rates;
    }

    /**
     * The totals of one rate, or null when no line has the rate.
     *
     * @return array{rate: int, reduced: bool, tax_included: bool, subtotal: int, tax: int, total: int, count: int}|null
     */
    public function forRate(int $rate): ?array
    {
        return $this->rates[$rate] ?? null;
    }

    /** The sum without tax of all the rates (税抜の合計) */
    public function subtotal(): int
    {
        return $this->sumOf('subtotal');
    }

    /** The tax of all the rates (消費税の合計): the sum of the taxes of the rates, each rounded once */
    public function tax(): int
    {
        return $this->sumOf('tax');
    }

    /** The total with tax (税込の合計, the amount billed) */
    public function total(): int
    {
        return $this->sumOf('total');
    }

    public function rounding(): string
    {
        return $this->rounding;
    }

    public function isEmpty(): bool
    {
        return count($this->rates) === 0;
    }

    /**
     * The values for a document layout (@tax.subtotal, @tax.tax, @tax.total_with_tax, @tax.rates).
     *
     * @return array{subtotal: int, tax: int, total_with_tax: int, rounding: string, rates: array<int, array{rate: int, reduced: bool, tax_included: bool, subtotal: int, tax: int, total: int, count: int}>}
     */
    public function toArray(): array
    {
        return [
            'subtotal' => $this->subtotal(),
            'tax' => $this->tax(),
            'total_with_tax' => $this->total(),
            'rounding' => $this->rounding,
            'rates' => array_values($this->rates),
        ];
    }

    /**
     * @param 'subtotal'|'tax'|'total' $key
     */
    protected function sumOf(string $key): int
    {
        $sum = 0;
        foreach ($this->rates as $rate) {
            $sum += $rate[$key];
        }
        return $sum;
    }

    /**
     * numerator / denominator (denominator > 0) rounded to an integer, in integers only.
     * The rounding is on the absolute value, then the sign is put back.
     */
    protected static function divide(int $numerator, int $denominator, string $rounding): int
    {
        $sign = $numerator < 0 ? -1 : 1;
        $absolute = abs($numerator);
        $quotient = intdiv($absolute, $denominator);
        $remainder = $absolute % $denominator;

        if ($remainder > 0) {
            if ($rounding === self::ROUNDING_CEIL) {
                $quotient++;
            } elseif ($rounding === self::ROUNDING_ROUND && $remainder * 2 >= $denominator) {
                $quotient++;
            }
        }

        return $sign * $quotient;
    }

    /**
     * @param mixed $value
     * @param array-key $index
     */
    protected static function toYen($value, $index): int
    {
        if (is_int($value)) {
            $yen = $value;
        } elseif (is_float($value) && is_finite($value) && floor($value) === $value) {
            if (abs($value) > self::MAX_AMOUNT) {
                throw new \InvalidArgumentException("Line {$index}: the amount is over the limit");
            }
            $yen = (int)$value;
        } elseif (is_string($value) && preg_match('/^\s*(-?)0*(\d+)(?:\.0*)?\s*$/', $value, $matches) === 1) {
            // more digits than the limit has: refused before the cast (no overflow)
            if (strlen($matches[2]) > strlen((string)self::MAX_AMOUNT)) {
                throw new \InvalidArgumentException("Line {$index}: the amount is over the limit");
            }
            $yen = (int)($matches[1] . $matches[2]);
        } else {
            throw new \InvalidArgumentException("Line {$index}: the amount is not a whole number of yen");
        }

        if (abs($yen) > self::MAX_AMOUNT) {
            throw new \InvalidArgumentException("Line {$index}: the amount is over the limit");
        }
        return $yen;
    }

    /**
     * @param mixed $value
     * @param array-key $index
     */
    protected static function toRate($value, $index): int
    {
        if (is_int($value)) {
            $rate = $value;
        } elseif (is_float($value) && floor($value) === $value) {
            $rate = (int)$value;
        } elseif (is_string($value) && preg_match('/^\s*(\d{1,3})(?:\.0*)?\s*%?\s*$/', $value, $matches) === 1) {
            $rate = (int)$matches[1];
        } else {
            throw new \InvalidArgumentException("Line {$index}: the tax rate is not a whole percent");
        }

        if ($rate < 0 || $rate > 100) {
            throw new \InvalidArgumentException("Line {$index}: the tax rate {$rate}% is out of 0 to 100");
        }
        return $rate;
    }
}
