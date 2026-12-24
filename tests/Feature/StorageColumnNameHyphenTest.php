<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\PhysicalColumnLifecycle;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;

/**
 * A column whose name has a hyphen (the screen takes `order-no`): made, saved, searched, deleted and made again, on the three
 * kinds of tables. And the index of a column that takes one value again.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageColumnNameHyphenTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->setUpTablesOfEveryStorage();
    }

    /** @param array<string, mixed> $options */
    private function add(CustomTable $table, string $name, string $type, array $options = []): CustomColumn
    {
        $this->fresh($table->table_name);
        $this->post(admin_url('column/' . $table->table_name), ['column_name' => $name, 'column_view_name' => $name, 'column_type' => $type, 'options' => $options]);
        return $this->column($this->fresh($table->table_name), $name);
    }

    /** @return array<int, mixed> the ids found, from 0 */
    private function found(CustomTable $table, string $column, string $value): array
    {
        $table = $this->fresh($table->table_name);
        $first = intval($table->getValueModel()->query()->min('id'));
        return $table->getValueQuery()->where($this->column($table, $column)->getQueryKey(), $value)->orderBy('id')->pluck('id')->map(fn ($id) => intval($id) - $first)->all();
    }

    /** What the rows hold of a name: in the JSON, and in the originals of the typed columns */
    private function rowsWith(CustomTable $table, string $name): int
    {
        $rows = DB::table(getDBTableName($table))->get()->map(fn ($row) => (array)$row);
        return $rows->filter(fn ($row) => str_contains(strval($row['value'] ?? ''), "\"$name\"") || str_contains(strval($row[PhysicalNaming::VALUE_ORIGINAL] ?? ''), "\"$name\""))->count();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testAColumnWithAHyphenIsDeletedWhole(string $kind): void
    {
        $table = $this->makeTable($kind, 'hyb_hy_', [['label', ColumnType::TEXT, []]]);
        $name = $table->table_name;
        $db = getDBTableName($table);
        $columns = fn (): array => array_values(array_diff(DB::connection()->getSchemaBuilder()->getColumnListing($db), [PhysicalNaming::VALUE_ORIGINAL]));
        $before = $columns();
        $types = ['order-no' => ColumnType::INTEGER, 'order-name' => ColumnType::TEXT, 'order-kind' => ColumnType::SELECT, 'order-mail' => ColumnType::EMAIL];
        $values = ['order-no' => ['5', '7', null], 'order-name' => ['b', 'a', ''], 'order-kind' => ['x', 'y', 'x'], 'order-mail' => ['a@example.com', null, 'b@example.com']];
        $make = function () use ($table, $types) {
            foreach ($types as $column => $type) {
                $this->add($table, $column, $type, ['index_enabled' => '1', 'freeword_search' => '1'] + ($type === ColumnType::SELECT ? ['select_item' => "x\ny"] : []));
            }
        };
        $make();
        for ($i = 0; $i < 3; $i++) {
            $this->fresh($name)->getValueModel()->setValue(['label' => "label $i"] + array_map(fn ($v) => $v[$i], $values))->save();
        }
        $this->assertSame([1], $this->found($table, 'order-no', '7'));
        $this->assertSame([0], $this->found($table, 'order-name', 'b'));
        $this->assertSame([0, 2], $this->found($table, 'order-kind', 'x'));
        $this->assertSame([2], $this->found($table, 'order-mail', 'b@example.com'));
        $this->assertCount(1, $this->fresh($name)->searchValue('b@example.com'));
        // written with a path, as a plugin does, and emptied
        $first = intval(DB::table($db)->min('id'));
        DB::table($db)->where('id', $first)->update(['value->order-no' => 6]);
        $this->assertSame([0], $this->found($table, 'order-no', '6'));
        $record = $this->fresh($name)->getValueModel()->query()->findOrFail($first);
        $record->setValue(['order-no' => null, 'order-name' => null])->save();
        $this->assertSame([], $this->found($table, 'order-no', '6'));

        // deleted on the screen: nothing of them is left, the rest is as it was
        foreach (array_keys($types) as $column) {
            $id = $this->column($this->fresh($name), $column)->id;
            $this->delete(admin_url("column/$name/$id"))->assertOk();
            $this->assertNull(CustomColumn::getEloquent($column, $this->fresh($name)), $column);
            $this->assertSame(0, $this->rowsWith($table, $column), $column);
        }
        $this->assertEqualsCanonicalizing($before, $columns());
        $this->assertSame(['label 0', 'label 1', 'label 2'], $this->fresh($name)->getValueModel()->query()->orderBy('id')->get()->map(fn ($row) => $row->getValue('label'))->all());

        // made again: no old value comes back, and the records are saved
        $make();
        foreach ($this->fresh($name)->getValueModel()->query()->orderBy('id')->get() as $i => $row) {
            $this->assertSame([null, null, null, null], array_map(fn ($column) => $row->getValue($column), array_keys($types)));
            $row->setValue('order-no', strval($i + 1))->save();
        }
        $this->assertSame([2], $this->found($table, 'order-no', '3'));
    }

    /** What a version before this one left of such a column (its row gone, its values and its typed column there) goes when it is made and deleted again */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testAHalfDeletedColumnIsCleanedUp(string $kind): void
    {
        $table = $this->makeTable($kind, 'hyb_hh_', [['label', ColumnType::TEXT, []], ['order-no', ColumnType::INTEGER, []]]);
        $name = $table->table_name;
        $db = getDBTableName($table);
        foreach (['5', '05'] as $value) {
            $this->fresh($name)->getValueModel()->setValue(['label' => 'x', 'order-no' => $value])->save();
        }
        DB::table('custom_columns')->where('id', $this->column($this->fresh($name), 'order-no')->id)->delete();
        $column = $this->add($table, 'order-no', ColumnType::INTEGER);
        $this->delete(admin_url("column/$name/{$column->id}"))->assertOk();
        $this->assertSame(0, $this->rowsWith($table, 'order-no'));
        if ($kind !== 'json') {
            $schema = app(\Exceedone\Exment\Services\Storage\PhysicalSchemaManager::class);
            $this->assertCount(1, $schema->orphanStagingColumns($this->fresh($name)), 'the typed column of then, which nothing reads');
            $this->assertStringContainsString("/{$table->id}/reconcile\"", strval($this->get(admin_url("storage_conversion/{$table->id}"))->getContent()));
            app(PhysicalColumnLifecycle::class)->reconcile($this->fresh($name), 1);
            $this->assertCount(0, $schema->orphanStagingColumns($this->fresh($name)));
        }
        $this->fresh($name)->getValueModel()->query()->firstOrFail()->setValue('label', 'saved')->save();
        $this->assertSame('saved', $this->fresh($name)->getValueModel()->query()->orderBy('id')->firstOrFail()->getValue('label'));
    }

    /** Several values turned off on an empty column with the search index: its typed column has its index */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testAColumnOfOneValueAgainHasItsIndex(string $kind): void
    {
        $table = $this->makeTable($kind, 'hyb_hs_', [['label', ColumnType::TEXT, []]]);
        $options = ['index_enabled' => '1', 'multiple_enabled' => '1'];
        foreach (['kind' => [ColumnType::SELECT, ['select_item' => "x\ny"]], 'who' => [ColumnType::USER, []]] as $name => [$type, $more]) {
            $this->add($table, $name, $type, $options + $more);
            $column = $this->column($this->fresh($table->table_name), $name);
            $this->assertTrue($column->isMultipleEnabled());
            $column->setOption('multiple_enabled', '0')->save();
            $column = $this->column($this->fresh($table->table_name), $name);
            $this->assertFalse($column->isMultipleEnabled());
            $key = $kind === 'json' ? PhysicalNaming::virtualColumn($column) : PhysicalNaming::stagingColumn($column);
            $this->assertTrue(SchemaColumns::leadsIndex(getDBTableName($table), $key), $name);
        }
        $this->fresh($table->table_name)->getValueModel()->setValue(['kind' => 'y', 'who' => '1'])->save();
        $this->assertSame([0], $this->found($table, 'kind', 'y'));
        $this->assertSame([0], $this->found($table, 'who', '1'));
    }
}
