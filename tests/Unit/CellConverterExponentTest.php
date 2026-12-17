<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Storage\CellConverter;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The typed value of a decimal (decimal, currency) written in the exponent form: PHP writes a small float as
 * "1.0E-8", and the API stored that text. The typed column (DECIMAL(22,8)) held NULL for it, so on a table
 * reading its typed columns a range filter missed the row and the sort put it with the rows without a value,
 * while the numeric index column of a JSON table reads it as 0.00000001.
 */
class CellConverterExponentTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: string|null}>
     */
    public static function exponentProvider(): array
    {
        return [
            'PHP small float' => ['1.0E-8', '0.00000001'],
            'lower case' => ['1.0e-8', '0.00000001'],
            'positive exponent' => ['1E+5', '100000.00000000'],
            'exponent without sign' => ['1.5E3', '1500.00000000'],
            'negative value' => ['-2.5e-3', '-0.00250000'],
            'point first' => ['.5e1', '5.00000000'],
            'beyond the scale, rounded half up' => ['1.23456789E-1', '0.12345679'],
            'beyond the scale, rounded to zero' => ['4E-9', '0.00000000'],
            'beyond the scale, rounded up to the last digit' => ['5E-9', '0.00000001'],
            'negative, beyond the scale' => ['-5E-9', '-0.00000001'],
            'negative zero' => ['-0.0E-5', '0.00000000'],
            'float of PHP' => [1.0E-8, '0.00000001'],
            'the integer part at the limit' => ['9.9999999999999E+13', '99999999999999.00000000'],
            'the integer part too long' => ['1E+14', null],
            'a large exponent' => ['1.0E+25', null],
            'a very small number' => ['1E-300', '0.00000000'],
            'not a number' => ['1E', null],
            'an exponent only' => ['E5', null],
            'an exponent of 5 digits' => ['1E-10000', null],
        ];
    }

    /**
     * @param mixed $value
     */
    #[DataProvider('exponentProvider')]
    public function testTheExponentFormIsTheNumber($value, ?string $typed): void
    {
        $cell = CellConverter::convertAs(PhysicalColumnType::DECIMAL, $value);
        $this->assertSame($typed, $cell->typed());
        // not lossless: the text as written stays in value_original, and is shown as it was
        $this->assertFalse($cell->isLossless());
    }

    public function testThePlainFormIsAsBefore(): void
    {
        $this->assertSame('1.50000000', CellConverter::convertAs(PhysicalColumnType::DECIMAL, '1.5')->typed());
        $this->assertTrue(CellConverter::convertAs(PhysicalColumnType::DECIMAL, '1.5')->isLossless());
        $this->assertSame('-12.00000000', CellConverter::convertAs(PhysicalColumnType::DECIMAL, '-12')->typed());
        // a sign "+" (the numeric index column of a JSON table reads it too)
        $this->assertSame('5.00000000', CellConverter::convertAs(PhysicalColumnType::DECIMAL, '+5')->typed());
        $this->assertFalse(CellConverter::convertAs(PhysicalColumnType::DECIMAL, '+5')->isLossless());
        $this->assertNull(CellConverter::convertAs(PhysicalColumnType::DECIMAL, 'abc')->typed());
        $this->assertNull(CellConverter::convertAs(PhysicalColumnType::DECIMAL, '1,000')->typed());
        $this->assertNull(CellConverter::convertAs(PhysicalColumnType::DECIMAL, '')->typed());
    }
}
