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
}
