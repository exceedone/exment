<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Tests\Support\DriverSql;

/**
 * CustomTable::isImpossibleId(): a value that can never be the id of a row is answered "no row" without a query.
 * SQL Server raises an error where MySQL compares and finds nothing (an import value of 12345678901 or 1.5 for a
 * select-table column was a 500 error on SQL Server); MySQL and MariaDB behave as before for every number.
 */
class ImpossibleIdTest extends UnitTestBase
{
    use DriverSql;

    public function testWhatIsNotAStringIsNeverImpossible(): void
    {
        foreach ([null, 0, 1, 12345678901, 1.5, true] as $id) {
            $this->assertFalse(CustomTable::isImpossibleId($id), var_export($id, true));
        }
    }

    public function testATextThatIsNotANumberIsImpossibleOnEveryDriver(): void
    {
        foreach (['abc', '', '1abc', '1"><img src=1>', '--1', '1,234'] as $id) {
            $this->assertTrue(CustomTable::isImpossibleId($id), var_export($id, true));
        }
    }

    public function testAWholeNumberInTheIdRangeIsPossible(): void
    {
        foreach (['0', '1', '42', ' 12', '2147483647', '+7'] as $id) {
            $this->assertFalse(CustomTable::isImpossibleId($id), var_export($id, true));
        }
    }

    public function testANumberThatSqlServerCannotConvertToTheIntegerIdIsImpossibleOnlyThere(): void
    {
        $sqlServer = static::sqlServer();
        foreach (['2147483648', '12345678901', '12345678901234567890', '-2147483649', '1.5', '1e3', '1.0'] as $id) {
            $this->assertSame($sqlServer, CustomTable::isImpossibleId($id), var_export($id, true));
        }
    }
}
