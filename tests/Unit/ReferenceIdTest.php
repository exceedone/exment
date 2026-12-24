<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Storage\CellConverter;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\ReferenceId;
use PHPUnit\Framework\Attributes\DataProvider;

/** The id a value of a reference column means: a number in another form is the id, nothing is rounded. */
class ReferenceIdTest extends UnitTestBase
{
    /** @return array<int, array{0: mixed, 1: string|null}> */
    public static function values(): array
    {
        return [
            ['1', '1'], ['0', '0'], ['120', '120'], ['1.0', '1'], ['1.00', '1'], ['1.', '1'], ['01', '1'], ['007.0', '7'], [' 1 ', '1'], ['+1', '1'],
            ['1e0', '1'], ['1.2E+1', '12'], ['1,', '1'], ['00', '0'], [1, '1'], [1.0, '1'], [12.0, '12'],
            ['1.5', null], [1.5, null], ['abc', null], ['', null], [' ', null], ['1,2', null], ['1,000', null], ['-1', null], [-1, null], ['1 2', null],
            ['1.5e0', null], ['１', null], ["1\n2", null], ['0x1', null], ['1e9999', null], ['12345678901.0', null], ['1234567890.0', '1234567890'], [1e10, null], [true, null], [null, null], [['1'], null],
        ];
    }

    /** @param mixed $value */
    #[DataProvider('values')]
    public function testTheIdOfAValue($value, ?string $id): void
    {
        $this->assertSame($id, ReferenceId::of($value));
    }

    /** the typed column has the id; the text given in another form is kept beside it; what is no id stays NULL with its text */
    public function testTheTypedColumnOfAReference(): void
    {
        foreach (['1' => [1, true, null], '1.0' => [1, false, 'text_form'], '01' => [1, false, 'text_form'], '1.5' => [null, false, 'invalid'], 'abc' => [null, false, 'invalid'],
            '-1' => [null, false, 'out_of_range'], '4000000000.0' => [null, false, 'out_of_range'], '' => [null, false, 'empty']] as $value => [$typed, $lossless, $reason]) {
            $cell = CellConverter::convertAs(PhysicalColumnType::UINT, strval($value));
            $this->assertSame([$typed, $lossless, $reason], [$cell->typed(), $cell->isLossless(), $cell->reason()], "'$value'");
        }
        // a number column is not an id: as before
        $this->assertNull(CellConverter::convertAs(PhysicalColumnType::BIGINT, '1.0')->typed());
    }
}
