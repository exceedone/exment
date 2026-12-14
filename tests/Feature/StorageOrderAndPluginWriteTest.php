<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewSort;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;

/**
 * On a table that reads physical (ISS00064 H-11 items 7 and 9): the direction of a view's sort (the id follows it),
 * and a write done the way a plugin does it (CustomValue::setValue()->save()). ISOLATED test database only;
 * NOT transactional (creates tables, runs DDL).
 */
class StorageOrderAndPluginWriteTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    /** @return array{0: CustomTable, 1: array<int, int>} the table, and the ids in creation order */
    private function convertedTable(): array
    {
        $table = $this->newTable('hyb_ord_' . substr(md5((string)microtime(true)), 0, 8), [
            ['label', ColumnType::TEXT, []],
            ['day', ColumnType::DATE, ['index_enabled' => '1']],
            ['qty', ColumnType::INTEGER, ['index_enabled' => '1']],
        ]);
        $ids = [];
        // two rows share the date and the number, so the tie is broken by the id only
        foreach ([['a', '2026-01-05', '3'], ['b', '2026-01-20', '1'], ['c', '2026-01-20', '1'], ['d', '2026-02-03', '2']] as [$label, $day, $qty]) {
            $m = $table->getValueModel();
            $m->setValue(['label' => $label, 'day' => $day, 'qty' => $qty])->save();
            $ids[] = (int)$m->id;
        }
        $this->toPhysicalRead($table);
        return [CustomTable::getEloquent($table->table_name), $ids];
    }

    /**
     * @return array<mixed>
     */
    private function sortedIds(CustomTable $table, string $columnName, int $sort): array
    {
        $column = CustomColumn::getEloquent($columnName, $table);
        $view = CustomView::create([
            'custom_table_id' => $table->id, 'view_view_name' => 'h11 ' . uniqid(),
            'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT, 'options' => [],
        ]);
        $viewSort = new CustomViewSort();
        $viewSort->custom_view_id = $view->id;
        $viewSort->view_column_type = ConditionType::COLUMN;
        $viewSort->view_column_table_id = $table->id;
        $viewSort->view_column_target_id = $column->id;
        $viewSort->sort = $sort;
        $viewSort->priority = 1;
        $viewSort->save();
        System::clearCache();
        $view = CustomView::find($view->id);

        $query = $table->getValueModel()->query();
        $view->sortModel($query);
        return $query->pluck('id')->map(fn ($id) => (int)$id)->all();
    }

    /** the typed column decides the order, in both directions (the id tie-break is the grid's: see ListOrderTest) */
    public function testTheDirectionOfASortOfATypedColumnIsKept(): void
    {
        [$table, $ids] = $this->convertedTable();
        [$a, $b, $c, $d] = $ids;
        // day: a(01-05) < b = c (01-20) < d (02-03); qty: b = c (1) < d (2) < a (3)
        $this->assertSame([$a, [$b, $c], $d], $this->grouped($this->sortedIds($table, 'day', 1), [1, 2, 1]));
        $this->assertSame([$d, [$b, $c], $a], $this->grouped($this->sortedIds($table, 'day', -1), [1, 2, 1]));
        $this->assertSame([[$b, $c], $d, $a], $this->grouped($this->sortedIds($table, 'qty', 1), [2, 1, 1]));
        $this->assertSame([$a, $d, [$b, $c]], $this->grouped($this->sortedIds($table, 'qty', -1), [1, 1, 2]));
    }

    /**
     * cut the ids into runs of the given sizes; a run of several ids is sorted (their order is a tie)
     * @param array<mixed> $ids
     * @param array<mixed> $sizes
     * @return array<mixed>
     */
    private function grouped(array $ids, array $sizes): array
    {
        $out = [];
        foreach ($sizes as $size) {
            $run = array_splice($ids, 0, $size);
            sort($run);
            $out[] = $size === 1 ? $run[0] : $run;
        }
        return $out;
    }

    /** a plugin updates a row of a converted table through the model: the typed columns follow the JSON */
    public function testAPluginWriteToAConvertedTableKeepsTheTypedColumnsAndTheJsonTogether(): void
    {
        [$table, $ids] = $this->convertedTable();
        $row = $table->getValueModel($ids[0]);
        $row->setValue(['label' => 'a2', 'day' => '2026-03-01', 'qty' => '9'])->save();

        System::clearRequestSession();
        $table = CustomTable::getEloquent($table->table_name);
        $row = $table->getValueModel($ids[0]);
        $this->assertSame('a2', $row->getValue('label'));
        $this->assertSame('2026-03-01', (string)$row->getValue('day'));
        $this->assertSame(9, (int)$row->getValue('qty'));
        // the list (which reads the typed columns) sees the new values, in the new order
        $this->assertSame($ids[0], $this->sortedIds($table, 'qty', -1)[0]);
        $this->assertSame($ids[0], array_slice($this->sortedIds($table, 'day', 1), -1)[0]);
    }

    /**
     * the typed value and the JSON of one row, read from the value table
     * @return array<mixed>
     */
    private function rawRow(CustomTable $table, int $id): array
    {
        $row = (array)\Illuminate\Support\Facades\DB::table(getDBTableName($table))->where('id', $id)->first();
        $json = json_decode((string)$row['value'], true);
        $typed = [];
        foreach (['day', 'qty'] as $name) {
            $typed[$name] = $row[\Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn(CustomColumn::getEloquent($name, $table))] ?? null;
        }
        return [$json, $typed];
    }

    /**
     * ISS00064 H-11 item 7: the API data endpoints (the session webapi the screens use, same controller as the
     * token API) create and update a row of a converted table: the typed columns and the JSON follow each other.
     */
    public function testTheDataApiWritesToAConvertedTable(): void
    {
        [$table, $ids] = $this->convertedTable();
        $name = $table->table_name;

        System::clearRequestSession();
        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->put(admin_url("webapi/data/{$name}/{$ids[0]}"), ['value' => ['label' => 'api-a', 'day' => '2026-05-01', 'qty' => 11]]);
        $response->assertStatus(200);
        [$json, $typed] = $this->rawRow($table, $ids[0]);
        $this->assertSame('api-a', $json['label']);
        $this->assertSame('2026-05-01', $json['day']);
        $this->assertSame(11, (int)$json['qty']);
        $this->assertSame('2026-05-01', substr((string)$typed['day'], 0, 10));
        $this->assertSame(11, (int)$typed['qty']);

        System::clearRequestSession();
        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post(admin_url("webapi/data/{$name}"), ['value' => ['label' => 'api-new', 'day' => '2026-06-01', 'qty' => 12]]);
        $response->assertStatus(201);
        $newId = (int)($response->json('id') ?? 0);
        $this->assertGreaterThan(0, $newId, 'the response carries the id of the new row');
        [$json, $typed] = $this->rawRow($table, $newId);
        $this->assertSame('api-new', $json['label']);
        $this->assertSame('2026-06-01', substr((string)$typed['day'], 0, 10));
        $this->assertSame(12, (int)$typed['qty']);

        // the list, which reads the typed columns, sees both writes
        $table = CustomTable::getEloquent($name);
        $this->assertSame([$newId, $ids[0]], array_slice($this->sortedIds($table, 'qty', -1), 0, 2));
    }

    /** a plugin that creates a row of a converted table gets a row the list and the typed columns both see */
    public function testAPluginCreateOnAConvertedTableIsVisibleToTheList(): void
    {
        [$table] = $this->convertedTable();
        $m = $table->getValueModel();
        $m->setValue(['label' => 'p', 'day' => '2026-04-01', 'qty' => '7'])->save();
        $this->assertNotNull($m->id);

        $sorted = $this->sortedIds(CustomTable::getEloquent($table->table_name), 'day', -1);
        $this->assertSame((int)$m->id, $sorted[0]);
    }
}
