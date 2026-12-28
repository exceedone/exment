<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\DecimalText;

/**
 * A decimal as plain text (DecimalText): never the exponent form PHP writes a small or a large float in
 * (strval(0.00005) is "5.0E-5"), the digits of a text as they are.
 */
class DecimalTextTest extends UnitTestBase
{
    public function testPlainTextOfNumbers(): void
    {
        $cases = [
            ['0.00005', null, '0.00005'],
            ['5E-5', null, '0.00005'],
            ['5.0E-5', null, '0.00005'],
            ['1.0E-8', null, '0.00000001'],
            ['-1.2E-4', null, '-0.00012'],
            ['1.2345678901235E+14', null, '123456789012350'],
            ['123456789012345.5', null, '123456789012345.5'],
            ['999999999999.99', null, '999999999999.99'],
            ['12.50', null, '12.5'],
            ['1,234.5', null, '1234.5'],
            ['-0.000', null, '0'],
            ['.5', null, '0.5'],
            ['100', null, '100'],
            ['12.3456', 2, '12.34'],
            ['5E-5', 2, '0'],
            [0.00005, null, '0.00005'],
            [1.0E-8, null, '0.00000001'],
            [12.5, null, '12.5'],
            [-3, null, '-3'],
        ];
        foreach ($cases as [$value, $digit, $expected]) {
            $this->assertSame($expected, DecimalText::plain($value, $digit), json_encode([$value, $digit]) ?: '');
        }
    }

    /** floorDigit() cut "5.0E-5" after the point as text ("5.0E" for 2 digits): 0.00005 became 5 */
    public function testFloorDigitOfASmallFloat(): void
    {
        $this->assertEquals(0, floorDigit(0.00005, 2));
        $this->assertEquals(0.00005, floorDigit(0.00005, 8));
        $this->assertEquals(0.00000001, floorDigit(1.0E-8, 8));
        $this->assertEquals(12.34, floorDigit(12.3456, 2));
    }

    public function testAnythingElseIsKept(): void
    {
        $this->assertSame('abc', DecimalText::plain('abc'));
        $this->assertSame('', DecimalText::plain(''));
        $this->assertNull(DecimalText::plain(null));
        $this->assertSame(['x' => 1], DecimalText::plain(['x' => 1]));
        $this->assertSame('E-mail', DecimalText::plainIfExponent('E-mail'));
        $this->assertSame('12.5', DecimalText::plainIfExponent('12.5'));
        $this->assertSame(['0.00005', '3'], DecimalText::plainIfExponent(['5.0E-5', '3']));
    }
}
