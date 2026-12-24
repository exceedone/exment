<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The search of a column referring to a record of another table finds the records pointing to every matching
 * referenced record, the same on a JSON table, a table with typed columns and the JSON copy, and a table with typed
 * columns only; the free word search, the search of the list, and the pages of the free word search.
 */
class StorageSelectTableSearchTest extends ApiTestBase
{
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    #[DataProvider('kinds')]
    public function testEveryMatchingReferenceIsFoundOnEveryStorage(string $kind): void
    {
        $ref = $this->makeTable($kind, 'hyb_stsr_', [['name', ColumnType::TEXT, ['index_enabled' => '1']]]);
        $ids = [];
        foreach (['取引先A', '取引先B', '取引先C', 'その他'] as $name) {
            $row = $ref->getValueModel();
            $row->setValue('name', $name);
            $row->save();
            $ids[$name] = intval($row->id);
        }
        $main = $this->makeTable($kind, 'hyb_stsm_', [
            ['ref', ColumnType::SELECT_TABLE, ['index_enabled' => '1', 'freeword_search' => '1', 'select_target_table_name' => $ref->table_name]],
            ['note', ColumnType::TEXT, []],
        ]);
        $column = $this->column($main, 'ref');
        $this->assertSame($ref->id, $column->select_target_table?->id, 'the column refers to the table');
        // 30 rows for each referenced record
        for ($i = 0; $i < 30; $i++) {
            foreach ($ids as $name => $id) {
                $row = $main->getValueModel();
                $row->setValue(['ref' => $id, 'note' => $name . ' ' . $i]);
                $row->save();
            }
        }
        $main = $this->fresh($main->table_name);
        $column = $this->column($main, 'ref');

        System::clearRequestSession();
        $found = $main->searchValue('取引先', ['maxCount' => 1000, 'searchColumns' => [$column]]) ?? collect();
        $this->assertCount(90, $found, "$kind: free word search");

        System::clearRequestSession();
        $query = $main->getValueQuery();
        $main->getValueModel()->setSearchQueryOrWhere($query, '取引先', ['searchColumns' => [$column]]);
        $this->assertSame(90, $query->count(), "$kind: search of the list");

        // the pages: 90 rows, 40 a page, each once
        System::clearRequestSession();
        $seen = [];
        foreach ([1, 2, 3] as $page) {
            \Illuminate\Pagination\Paginator::currentPageResolver(fn () => $page);
            $paginator = $main->searchValue('取引先', ['paginate' => true, 'maxCount' => 40, 'searchColumns' => [$column], 'stableOrder' => true]);
            if ($paginator === null) {
                $this->fail("$kind: no page $page");
            }
            foreach ($paginator->items() as $row) {
                $seen[] = intval($row->id);
            }
        }
        $this->assertCount(90, $seen, "$kind: the pages");
        $this->assertCount(90, array_unique($seen), "$kind: each row on one page");
        \Illuminate\Pagination\Paginator::currentPageResolver(fn () => 1);
    }
}
