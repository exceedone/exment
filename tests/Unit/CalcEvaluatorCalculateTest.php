<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Calc\CalcEvaluator;
use PHPUnit\Framework\TestCase;

/**
 * The arithmetic of CalcEvaluator: + - * / ^ and brackets, with the precedence of math.js
 * (the browser). Anything else is not worked out (null).
 */
class CalcEvaluatorCalculateTest extends TestCase
{
    public function testTheFourOperations(): void
    {
        $this->assertEquals(14.0, CalcEvaluator::calculate('2 + 3 * 4'));
        $this->assertEquals(20.0, CalcEvaluator::calculate('(2 + 3) * 4'));
        $this->assertEquals(2.5, CalcEvaluator::calculate('5 / 2'));
        $this->assertEquals(-1.0, CalcEvaluator::calculate('-(3) + (2)'));
    }

    public function testAPowerAsMathJs(): void
    {
        $this->assertEquals(9.0, CalcEvaluator::calculate('(3) ^ 2'));
        $this->assertEquals(512.0, CalcEvaluator::calculate('2 ^ 3 ^ 2'));
        $this->assertEquals(-4.0, CalcEvaluator::calculate('-2 ^ 2'));
        $this->assertEquals(0.5, CalcEvaluator::calculate('2 ^ -1'));
        $this->assertEquals(19.0, CalcEvaluator::calculate('1 + 2 * 3 ^ 2'));
        $this->assertEquals(1.0, CalcEvaluator::calculate('0 ^ 0'));
    }

    public function testWhatIsNotWorkedOut(): void
    {
        // a division by zero (math.js: Infinity, the page shows nothing)
        $this->assertNull(CalcEvaluator::calculate('1 / 0'));
        $this->assertNull(CalcEvaluator::calculate('0 ^ -1'));
        // read by math.js only
        $this->assertNull(CalcEvaluator::calculate('7 % 3'));
        $this->assertNull(CalcEvaluator::calculate('round(2.5)'));
        $this->assertNull(CalcEvaluator::calculate('(-8) ^ 0.5'));
        $this->assertNull(CalcEvaluator::calculate('2 +'));
        $this->assertNull(CalcEvaluator::calculate('(2'));
    }
}
