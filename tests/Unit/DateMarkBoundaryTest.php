<?php

namespace Exceedone\Exment\Tests\Unit;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "On or before a day" on a DATETIME column (whereDateMarkExment, used by the filters 指定日以前,
 * 今日以前, X日前/後の日付以前 and by the log screen): the day ends at 00:00 of the next day, and that
 * instant is not in the day, so the end is "<", not "<=" (a row at exactly 00:00:00 of the next day
 * was listed; ISS00064 H-04, TTM B-04). Only the SQL is built: nothing is read or written.
 */
class DateMarkBoundaryTest extends UnitTestBase
{
    /**
     * @return array<mixed>
     */
    private function where(string $mark, bool $isDatetime, string $day = '2026-12-05'): array
    {
        $query = DB::table('custom_tables')->whereDateMarkExment('created_at', Carbon::parse($day), $mark, $isDatetime);
        $wheres = $query->wheres;
        $this->assertCount(1, $wheres);
        return [$wheres[0]['operator'], $query->getBindings()[0]];
    }

    public function testOnOrBeforeADayEndsBeforeTheNextDay(): void
    {
        [$operator, $binding] = $this->where('<=', true);
        $this->assertSame('<', $operator);
        $this->assertStringStartsWith('2026-12-06', (string)$binding);
    }

    public function testOnOrAfterADayStartsAtItsStart(): void
    {
        [$operator, $binding] = $this->where('>=', true);
        $this->assertSame('>=', $operator);
        $this->assertStringStartsWith('2026-12-05', (string)$binding);
    }

    public function testAfterADayStartsAtTheNextDay(): void
    {
        [$operator, $binding] = $this->where('>', true);
        $this->assertSame('>=', $operator);
        $this->assertStringStartsWith('2026-12-06', (string)$binding);
    }

    public function testBeforeADayEndsBeforeItsStart(): void
    {
        [$operator, $binding] = $this->where('<', true);
        $this->assertSame('<', $operator);
        $this->assertStringStartsWith('2026-12-05', (string)$binding);
    }

    public function testADateColumnIsComparedAsItIs(): void
    {
        foreach (['<=', '>=', '<', '>'] as $mark) {
            [$operator, $binding] = $this->where($mark, false);
            $this->assertSame($mark, $operator);
            $this->assertSame('2026-12-05', $binding);
        }
    }
}
