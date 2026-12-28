<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\PhysicalColumnLifecycle;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Database\QueryException;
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

    /**
     * What the rows hold of a name: in the JSON, and in the originals of the typed columns
     * @phpstan-impure
     */
    private function rowsWith(CustomTable $table, string $name): int
    {
        $rows = DB::table(getDBTableName($table))->get()->map(fn ($row) => (array)$row);
        $holds = fn ($json): bool => is_array($values = json_decode(strval($json), true)) && array_key_exists($name, $values);
        return $rows->filter(fn ($row) => $holds($row['value'] ?? '') || $holds($row[PhysicalNaming::VALUE_ORIGINAL] ?? ''))->count();
    }

    /**
     * Runs $do while the statements that begin with $verb on that table fail with an error of the database (a trigger would need
     * a right that the user of the database does not have on MySQL with the binary log).
     * @return int how many statements were stopped
     */
    private function stopping(string $verb, string $db, callable $do): int
    {
        /** @var bool $on turned off below, after $do */
        $on = true;
        $stopped = 0;
        DB::connection()->beforeExecuting(function ($sql, $bindings, $connection) use ($verb, $db, &$on, &$stopped) {
            $start = $verb . ' ' . $connection->getQueryGrammar()->wrapTable($db);
            if ($on && strncasecmp(ltrim($sql), $start, strlen($start)) === 0) {
                $stopped++;
                throw new QueryException((string)$connection->getName(), $sql, $bindings, new \PDOException('stopped by the test'));
            }
        });
        try {
            $do();
        } finally {
            $on = false;
        }
        return $stopped;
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

    /**
     * A table where a version before this one deleted `order-no` half way: its row gone, its typed column and the values in the
     * JSON there. Two records, the second one in the trash.
     */
    private function halfDeleted(string $kind): CustomTable
    {
        $table = $this->makeTable($kind, 'hyb_ha_', [['label', ColumnType::TEXT, []], ['other-no', ColumnType::INTEGER, []], ['order-no', ColumnType::INTEGER, []]]);
        $name = $table->table_name;
        foreach (['5', '05'] as $value) {
            $this->fresh($name)->getValueModel()->setValue(['label' => 'x', 'other-no' => '9', 'order-no' => $value])->save();
        }
        $this->fresh($name)->getValueModel()->query()->orderByDesc('id')->firstOrFail()->delete();
        DB::table('custom_columns')->where('id', $this->column($this->fresh($name), 'order-no')->id)->delete();
        $this->assertSame($kind === 'only' ? 0 : 2, $this->rowsWith($table, 'order-no'));
        return $this->fresh($name);
    }

    /** The column is made again after the update: the old records are opened and saved, the one of the trash too */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testAColumnMadeAgainAfterAHalfDeletionTakesTheOldRecords(string $kind): void
    {
        $table = $this->halfDeleted($kind);
        $name = $table->table_name;
        $lines = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($event) use (&$lines) {
            $lines[] = $event->message;
        });
        $this->add($table, 'order-no', ColumnType::INTEGER, ['index_enabled' => '1']);
        // a JSON table is as before: its deletion never stopped half way, and what stands in the JSON is the value
        $this->assertSame($kind === 'json' ? 2 : 0, $this->rowsWith($table, 'order-no'));
        $this->assertCount($kind === 'copy' ? 1 : 0, array_filter($lines, fn ($line) => str_contains($line, "table $name, column order-no, 2 records")));

        $record = $this->fresh($name)->getValueModel()->query()->firstOrFail();
        $this->get(admin_url("data/$name/{$record->id}/edit"))->assertOk();
        $record->setValue('label', 'saved')->save();
        $record = $this->fresh($name)->getValueModel()->query()->firstOrFail();
        $this->assertSame(['saved', '9', $kind === 'json' ? '5' : ''], array_map(fn ($c) => strval($record->getValue($c)), ['label', 'other-no', 'order-no']));
        $record->setValue('order-no', '3')->save();
        $this->assertSame([0], $this->found($table, 'order-no', '3'));

        $deleted = $this->fresh($name)->getValueModel()->query()->onlyTrashed()->firstOrFail();
        $deleted->restore();
        $this->fresh($name)->getValueModel()->query()->whereKey($deleted->id)->firstOrFail()->setValue('label', 'back')->save();
        $this->assertSame('back', $this->fresh($name)->getValueModel()->query()->whereKey($deleted->id)->firstOrFail()->getValue('label'));
    }

    /** Without the JSON copy: what the typed column could not write back (value_original) does not come back in the new column, of whatever type */
    #[\PHPUnit\Framework\Attributes\TestWith([ColumnType::INTEGER, '5'])]
    #[\PHPUnit\Framework\Attributes\TestWith([ColumnType::TEXT, '"1.50"'])]
    public function testTheOriginalsOfAHalfDeletedColumnDoNotComeBack(string $type, string $original): void
    {
        $table = $this->halfDeleted('only');
        $name = $table->table_name;
        DB::update('update `' . getDBTableName($table) . '` set `' . PhysicalNaming::VALUE_ORIGINAL . '` = ?', ['{"order-no": ' . $original . '}']);
        $this->assertSame(2, $this->rowsWith($table, 'order-no'));
        $this->add($table, 'order-no', $type);
        $this->assertSame(0, $this->rowsWith($table, 'order-no'));
        $record = $this->fresh($name)->getValueModel()->query()->firstOrFail();
        $this->assertNull($record->getValue('order-no'));
        $record->setValue('order-no', '7')->save();
        $this->assertSame('7', strval($this->fresh($name)->getValueModel()->query()->firstOrFail()->getValue('order-no')));
    }

    /** The record of it cannot be written: the values are gone, so the column is made all the same */
    public function testAColumnIsMadeWhenTheRecordOfItCannotBeWritten(): void
    {
        $table = $this->halfDeleted('copy');
        $stopped = $this->stopping('insert into', 'custom_table_storage_transitions', fn () => $this->add($table, 'order-no', ColumnType::INTEGER));
        $this->assertGreaterThan(0, $stopped);
        $this->assertSame(0, $this->rowsWith($table, 'order-no'));
        $this->fresh($table->table_name)->getValueModel()->query()->firstOrFail()->setValue('order-no', '3')->save();
        $this->assertSame([0], $this->found($table, 'order-no', '3'));
    }

    /** Taking the values away fails: the column is not made, nothing of it is left, and the values are as they were */
    public function testAColumnWhoseOldValuesCannotBeTakenAwayIsNotMade(): void
    {
        $table = $this->halfDeleted('copy');
        $name = $table->table_name;
        $db = getDBTableName($table);
        $columns = DB::connection()->getSchemaBuilder()->getColumnListing($db);
        try {
            $this->stopping('update', $db, fn () => CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => 'order-no', 'column_view_name' => 'order-no', 'column_type' => ColumnType::INTEGER, 'options' => ['index_enabled' => '1']]));
            $this->fail('the column was made');
        } catch (QueryException $ex) {
            $this->assertStringContainsString('stopped by the test', $ex->getMessage());
        }
        $this->assertNull(CustomColumn::getEloquent('order-no', $this->fresh($name)));
        $this->assertSame($columns, DB::connection()->getSchemaBuilder()->getColumnListing($db));
        $this->assertSame(2, $this->rowsWith($table, 'order-no'));
        // and then it is made
        $this->add($table, 'order-no', ColumnType::INTEGER, ['index_enabled' => '1']);
        $this->assertSame(0, $this->rowsWith($table, 'order-no'));
    }

    /** Values that came another way (written by a plugin before the column was made) are not taken away */
    public function testValuesOfNoHalfDeletionAreNotTouched(): void
    {
        $table = $this->makeTable('copy', 'hyb_hn_', [['label', ColumnType::TEXT, []]]);
        $this->fresh($table->table_name)->getValueModel()->setValue('label', 'x')->save();
        DB::table(getDBTableName($table))->update(['value->order-no' => 4]);
        $this->assertSame(1, $this->rowsWith($table, 'order-no'));
        $this->add($table, 'order-no', ColumnType::INTEGER);
        $this->assertSame(1, $this->rowsWith($table, 'order-no'));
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
