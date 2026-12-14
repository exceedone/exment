<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * ISS00064 (2026-12-10): the lists of a converted table were 80-100 ms slower than in JSON, on the PHP side. "value" is
 * read for every column of every row, and each read rebuilt it from the typed columns. It is now kept per row while
 * what it is made from does not change. Here: the same values as before, and every change seen at once.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StoragePublicValueMemoTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    private function convertedTable(): CustomTable
    {
        $table = $this->newTable('hyb_memo_' . substr(md5((string)microtime(true)), 0, 8), [
            ['num', ColumnType::INTEGER, []],
            ['amount', ColumnType::DECIMAL, ['decimal_digit' => '2']],
            ['day', ColumnType::DATE, []],
            ['label', ColumnType::TEXT, []],
        ]);
        foreach ([1, 2, 3] as $i) {
            $table->getValueModel()->setValue(['num' => (string)$i, 'amount' => $i . '.5', 'day' => "2026-12-0{$i}", 'label' => "r{$i}"])->save();
        }
        $this->toPhysicalRead($table);
        return CustomTable::getEloquent($table->table_name);
    }

    private function row(CustomTable $table, int $id): CustomValue
    {
        $row = $table->getValueModel()->query()->findOrFail($id);
        $this->assertInstanceOf(CustomValue::class, $row);
        return $row;
    }

    public function testTheValueOfARowIsKeptAndEveryChangeIsSeen(): void
    {
        $table = $this->convertedTable();
        $id = (int)$table->getValueModel()->query()->orderBy('id')->value('id');
        $row = $this->row($table, $id);
        $this->assertTrue($row->storageReadsPhysical());

        $first = $row->value;
        $this->assertSame(['1', '2026-12-01', 'r1'], [$first['num'], $first['day'], $first['label']]);
        $this->assertSame($first, $row->value, 'read again: the same');

        // a copy: whoever changes what it got changes only its own
        $copy = $row->value;
        $copy['num'] = '999';
        $this->assertSame('1', $row->value['num']);

        // a value set in memory is what the next read gives
        $row->setValue('num', '42');
        $this->assertSame('42', $row->value['num']);
        $row->save();
        $this->assertSame('42', $row->value['num'], 'after the save');
        $this->assertSame('42', $this->row($table, $id)->value['num'], 'read from the database');

        // the typed column changed under the loaded row: refresh() reads it
        $dayColumn = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('day', $table));
        DB::table(getDBTableName($table))->where('id', $id)->update([$dayColumn => '2027-01-31']);
        $this->assertSame('2026-12-01', $row->value['day'], 'the loaded row: as loaded');
        $row->refresh();
        $this->assertSame('2027-01-31', $row->value['day'], 'refreshed: the typed column');

        // a typed attribute set directly
        $row->setAttribute($dayColumn, '2027-02-01');
        $this->assertSame('2027-02-01', $row->value['day']);

        // a new row
        $new = $table->getValueModel();
        $new->setValue('num', '7');
        $this->assertSame('7', $new->value['num']);
    }

    /**
     * A micro-benchmark, printed (not asserted: the time of a CI machine says little): 20 rows read as a list does,
     * every column several times.
     */
    public function testReadingAListOfRowsReadsEachRowOnce(): void
    {
        $table = $this->convertedTable();
        $rows = $table->getValueModel()->query()->orderBy('id')->get();
        $start = microtime(true);
        $reads = 0;
        for ($round = 0; $round < 50; $round++) {
            foreach ($rows as $row) {
                foreach (['num', 'amount', 'day', 'label'] as $name) {
                    $this->assertNotNull($row->getValue($name));
                    $reads++;
                }
            }
        }
        $ms = (microtime(true) - $start) * 1000;
        fwrite(STDERR, sprintf("\n[ISS00064 micro-benchmark] %d getValue on a converted table: %.1f ms (%.3f ms each)\n", $reads, $ms, $ms / max(1, $reads)));
        $this->assertSame(50 * count($rows) * 4, $reads);
    }
}
