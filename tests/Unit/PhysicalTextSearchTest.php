<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\PhysicalTextSearch;
use Illuminate\Support\Facades\DB;

/**
 * The pieces of PhysicalTextSearch that need no table (D-6, exment.storage_text_on_pcol): the binary key, how the query
 * grammar of MySQL / MariaDB writes it, the utf8mb4 version of a collation, and the switches.
 */
class PhysicalTextSearchTest extends UnitTestBase
{
    /** The text columns on the typed columns: on by default (MySQL / MariaDB); a JSON null as NULL (D-3): by default. */
    public function testTheDefaults(): void
    {
        $this->assertTrue(boolval(config('exment.storage_text_on_pcol', true)));
        $this->assertSame(in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true), PhysicalTextSearch::enabled());
        $this->assertFalse(boolval(config('exment.storage_json_null_as_text', false)));
        $this->assertFalse(PhysicalTextSearch::jsonNullAsText());
    }

    public function testTheBinaryKeyIsSplitOnlyForATypedColumn(): void
    {
        $this->assertSame('pcol_abc123 COLLATE utf8mb4_bin', PhysicalTextSearch::binary('pcol_abc123'));
        $this->assertSame(['pcol_abc123', 'utf8mb4_bin'], PhysicalTextSearch::splitBinary('pcol_abc123 COLLATE utf8mb4_bin'));
        foreach (['pcol_abc123', 'column_abc COLLATE utf8mb4_bin', 'pcol_abc COLLATE utf8mb4_general_ci', 'pcol_abc COLLATE utf8mb4_bin; drop', 'value->x'] as $other) {
            $this->assertNull(PhysicalTextSearch::splitBinary($other), $other);
        }
    }

    public function testTheGrammarWritesTheCollateClauseOutsideTheName(): void
    {
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL and MariaDB only');
        }
        $grammar = DB::connection()->getQueryGrammar();
        $this->assertSame('`exm__t`.`pcol_abc` COLLATE utf8mb4_bin', $grammar->wrap('exm__t.pcol_abc COLLATE utf8mb4_bin'));
        $this->assertSame('`pcol_abc` COLLATE utf8mb4_bin', $grammar->wrap('pcol_abc COLLATE utf8mb4_bin'));
        $this->assertSame('`exm__t`.`pcol_abc` COLLATE utf8mb4_bin as `x`', $grammar->wrap('exm__t.pcol_abc COLLATE utf8mb4_bin as x'));
        // every other name as before
        $this->assertSame('`exm__t`.`pcol_abc`', $grammar->wrap('exm__t.pcol_abc'));
        $this->assertSame('`exm__t`.`column_abc`', $grammar->wrap('exm__t.column_abc'));

        $sql = DB::table('exm__t')->where('exm__t.pcol_abc COLLATE utf8mb4_bin', 'x')->orderBy('pcol_abc COLLATE utf8mb4_bin')
            ->groupBy('pcol_abc COLLATE utf8mb4_bin')->toSql();
        $this->assertSame('select * from `exm__t` where `exm__t`.`pcol_abc` COLLATE utf8mb4_bin = ? group by `pcol_abc` COLLATE utf8mb4_bin order by `pcol_abc` COLLATE utf8mb4_bin asc', $sql);
    }

    public function testTheUtf8mb4VersionOfACollation(): void
    {
        $this->assertSame('utf8mb4_general_ci', PhysicalTextSearch::toUtf8mb4('utf8mb3_general_ci'));
        $this->assertSame('utf8mb4_general_ci', PhysicalTextSearch::toUtf8mb4('utf8_general_ci'));
        $this->assertSame('utf8mb4_uca1400_ai_ci', PhysicalTextSearch::toUtf8mb4('utf8mb3_uca1400_ai_ci'));
        $this->assertSame('utf8mb4_unicode_ci', PhysicalTextSearch::toUtf8mb4('utf8mb4_unicode_ci'));
    }

    /** The server's default for utf8mb3 in utf8mb4 (what a column without a generated index column is created with). */
    public function testTheServerDefault(): void
    {
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL and MariaDB only');
        }
        PhysicalTextSearch::forget();
        $this->assertMatchesRegularExpression('/^utf8mb4_[a-z0-9_]+$/', PhysicalTextSearch::serverDefault());
    }
}
