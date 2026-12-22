<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\SchemaColumns;

/**
 * MariaDB tells no column at all of a table another connection alters at that moment: read again
 * (SchemaColumns::readWhileAltered). A table that is not there, and one that stays empty, end.
 */
class SchemaColumnsWhileAlteredTest extends UnitTestBase
{
    public function testAnEmptyListingOfATableThatIsThereIsReadAgain(): void
    {
        $reads = 0;
        $listing = SchemaColumns::readWhileAltered(function () use (&$reads) {
            return ++$reads < 4 ? [] : ['id', 'value'];
        }, fn () => true, 20, 1);
        $this->assertSame(['id', 'value'], $listing);
        $this->assertSame(4, $reads);
    }

    public function testAListingIsReadOnceAndAMissingTableIsNotWaitedFor(): void
    {
        foreach ([[['id'], true], [['id'], false], [[], false]] as [$columns, $isThere]) {
            $reads = 0;
            $this->assertSame($columns, SchemaColumns::readWhileAltered(function () use (&$reads, $columns) {
                $reads++;
                return $columns;
            }, fn () => $isThere, 20, 1));
            $this->assertSame(1, $reads);
        }
        $this->assertSame([], SchemaColumns::listing('no_such_table_x'));
        $this->assertContains('id', SchemaColumns::listing('custom_tables'));
    }

    public function testItGivesUp(): void
    {
        $reads = 0;
        $this->assertSame([], SchemaColumns::readWhileAltered(function () use (&$reads) {
            $reads++;
            return [];
        }, fn () => true, 3, 1));
        $this->assertSame(4, $reads);
    }

    /** Still empty after the wait, or no index told: not remembered for the request nor for the others */
    public function testWhatTheSchemaDidNotTellIsNotRemembered(): void
    {
        $kept = new \ReflectionMethod(SchemaColumns::class, 'kept');
        $knownOrNull = new \ReflectionMethod(SchemaColumns::class, 'knownOrNull');
        $what = 'columns:test_' . uniqid();
        $reads = 0;
        $answers = [[], ['id', 'value'], ['other']];
        $ask = function () use ($kept, $knownOrNull, $what, &$reads, $answers) {
            return $kept->invoke(null, 'request_' . $what, $what, null, function () use ($knownOrNull, &$reads, $answers) {
                return $knownOrNull->invoke(null, $answers[$reads++], 'custom_tables');
            });
        };
        $this->assertSame([], $ask());
        $this->assertSame(['id', 'value'], $ask(), 'asked again in the same request');
        $this->assertSame(['id', 'value'], $ask(), 'remembered now');
        \Exceedone\Exment\Model\System::clearRequestSession('request_' . $what);
        $this->assertSame(['id', 'value'], $ask(), 'and for the next request');
        $this->assertSame(2, $reads);
        // a table that is not there: "no column" is known
        $this->assertSame([], $knownOrNull->invoke(null, [], 'no_such_table_x'));
        $this->assertNull($knownOrNull->invoke(null, [], 'custom_tables'));
        // every table tells an index: its primary key
        $this->assertContains('id', SchemaColumns::indexLeads('custom_tables'));
    }
}
