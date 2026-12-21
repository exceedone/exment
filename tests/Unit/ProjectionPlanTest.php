<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The columns of a table with a typed column (Projection::plan) are worked out once for a set of columns and reused for
 * every row; the result is the same as working them out each time, and a change of the columns gives a new plan.
 * The time of 3,000 rows is printed (not checked).
 */
class ProjectionPlanTest extends UnitTestBase
{
    use DatabaseTransactions;

    private function table(): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    /**
     * A value for every column with a typed column (the test data may have no row).
     *
     * @return array<string, mixed>
     */
    private function sampleJson(CustomTable $table): array
    {
        $samples = [
            PhysicalColumnType::MEDIUMTEXT => "line 1\nline 2",
            PhysicalColumnType::VARCHAR255 => 'abc',
            PhysicalColumnType::VARCHAR768 => 'abc',
            PhysicalColumnType::BIGINT => '12',
            PhysicalColumnType::UINT => '12',
            PhysicalColumnType::DECIMAL => '1.50',
            PhysicalColumnType::DATE => '2026-12-01',
            PhysicalColumnType::DATETIME => '2026-12-01 10:00:00',
            PhysicalColumnType::TIME => '10:00:00',
            PhysicalColumnType::TINYINT => '1',
        ];
        $json = [];
        foreach (Projection::plan($table) as [, $name, $type]) {
            $json[$name] = $samples[$type] ?? 'abc';
        }
        return $json;
    }

    public function testThePlanIsTheSameAsWorkedOutEachTime(): void
    {
        $table = $this->table();
        $plan = Projection::plan($table);
        $this->assertNotEmpty($plan, 'the table has columns with a typed column');
        $this->assertSame(Projection::buildPlan($table->custom_columns_cache), $plan);
        $this->assertSame($plan, Projection::plan($table), 'the same plan the second time');

        // the projection of a row is what it was: each column converted on its own
        $json = $this->sampleJson($table);
        $projection = Projection::of($table, $json);
        $typed = [];
        $original = [];
        foreach ($table->custom_columns_cache as $column) {
            $one = Projection::ofColumn($column, $json);
            $typed += $one->typed();
            $original += $one->original();
        }
        $this->assertSame($typed, $projection->typed());
        $this->assertSame($original, $projection->original());
    }

    public function testAChangeOfTheColumnsGivesANewPlan(): void
    {
        $table = $this->table();
        $before = Projection::plan($table);
        CustomColumn::create([
            'custom_table_id' => $table->id,
            'column_name' => 'plan_added_' . substr(md5(uniqid('', true)), 0, 6),
            'column_view_name' => 'added',
            'column_type' => ColumnType::INTEGER,
            'options' => [],
        ]);
        $after = Projection::plan($this->table());
        $this->assertCount(count($before) + 1, $after, 'the new column is in the plan');
        $this->assertSame(Projection::buildPlan($this->table()->custom_columns_cache), $after);
    }

    public function testTheTimeOf3000Rows(): void
    {
        $table = $this->table();
        $json = $this->sampleJson($table);

        // what each row cost before on top of the conversion: the plan worked out again
        $start = microtime(true);
        for ($i = 0; $i < 3000; $i++) {
            Projection::buildPlan($table->custom_columns_cache);
        }
        $old = microtime(true) - $start;

        $start = microtime(true);
        for ($i = 0; $i < 3000; $i++) {
            Projection::of($table, $json);
        }
        $new = microtime(true) - $start;

        fwrite(STDERR, sprintf(
            "\n[ProjectionPlanTest] 3,000 rows, %d typed columns: working out the plan for each row (as before, on top) %.0f ms; Projection::of with the kept plan %.0f ms\n",
            count(Projection::plan($table)),
            $old * 1000,
            $new * 1000
        ));
        $this->assertNotEmpty(Projection::plan($table));
    }
}
