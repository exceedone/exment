<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Database\Schema\Grammars\SqlServerGrammar;
use Exceedone\Exment\Services\Search\NumericIndexColumn;

/**
 * The statements of the numeric index column of a number column (NumericIndexColumn) and the
 * databases that get it. No table is changed.
 */
class NumericIndexColumnStatementsTest extends UnitTestBase
{
    public function testTheVersionsThatGetIt(): void
    {
        foreach ([
            '8.0.36' => true,
            '8.0.0' => true,
            '8.4.3' => true,
            '9.1.0' => true,
            '5.7.44' => false,
            '5.7.44-log' => false,
            '10.11.6-MariaDB-1:10.11.6+maria~ubu2204' => true,
            '5.5.5-10.11.6-MariaDB' => true,
            '11.4.2-MariaDB' => true,
            '10.6.18-MariaDB' => false,
            '10.5.25-MariaDB-log' => false,
            '' => false,
            'unknown' => false,
        ] as $version => $expected) {
            $this->assertSame($expected, NumericIndexColumn::versionSupported($version), $version);
        }
    }

    public function testSqlServerGetsNone(): void
    {
        $grammar = (new \ReflectionClass(SqlServerGrammar::class))->newInstanceWithoutConstructor();
        $this->assertSame([], $grammar->compileAlterNumericIndexColumn('exm__t', 'column_x_n', 'index_column_x_n', 'qty', NumericIndexColumn::KIND_INTEGER));
    }

    public function testTheStatementsOfMySqlAndMariaDB(): void
    {
        if (\Exment::isSqlServer()) {
            $this->markTestSkipped('MySQL / MariaDB');
        }
        /** @phpstan-ignore-next-line */
        $integer = \Schema::numericIndexColumnStatements('exm__t', 'column_x_n', 'index_column_x_n', 'qty', NumericIndexColumn::KIND_INTEGER);
        $this->assertCount(2, $integer);
        $this->assertStringContainsString('add `column_x_n` decimal(30,0) generated always as (case when ', $integer[0]);
        $this->assertStringContainsString("json_unquote(json_extract(`value`,'$.\"qty\"')) regexp '^[-+]?[0-9]{1,20}([.][0-9]{0,30})?$'", $integer[0]);
        $this->assertStringContainsString("cast(substring_index(json_unquote(json_extract(`value`,'$.\"qty\"')), '.', 1) as decimal(30,0))", $integer[0]);
        $this->assertStringEndsWith(' end) virtual', $integer[0]);
        $this->assertStringNotContainsString('\\', $integer[0], 'no backslash in the regular expression');
        $this->assertStringContainsString('add index `index_column_x_n`(`column_x_n`, `deleted_at`, `id`), algorithm=inplace, lock=none', $integer[1]);

        /** @phpstan-ignore-next-line */
        $decimal = \Schema::numericIndexColumnStatements('exm__t', 'column_y_n', 'index_column_y_n', 'amount', NumericIndexColumn::KIND_DECIMAL);
        $this->assertStringContainsString('add `column_y_n` decimal(30,8) generated always as (case when ', $decimal[0]);
        $this->assertStringContainsString("regexp '^[-+]?([0-9]{1,20}([.][0-9]{0,30})?|[0-9]([.][0-9]{1,30})?[eE]-[0-9]{1,3})$'", $decimal[0]);
        $this->assertStringContainsString("then cast(json_unquote(json_extract(`value`,'$.\"amount\"')) as decimal(30,8)) end) virtual", $decimal[0]);
        $this->assertStringContainsString('(`column_y_n`, `deleted_at`, `id`)', $decimal[1]);
    }
}
