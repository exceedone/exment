<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Search\SummaryIndexHint;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageListIndexHint;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The GROUP BY of a summary view on MariaDB does not read the index of deleted_at alone (SummaryIndexHint): MariaDB
 * read every row through it and looked each one up by its primary key (2,741 ms against 1,759 ms for 100,000 rows,
 * 2026-12-19). MySQL: as before. The rows are the same with and without the hint.
 */
class SummaryIndexHintTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        StorageListIndexHint::forget();
    }

    /** @return array{0: CustomTable, 1: CustomView} */
    protected function summaryView(): array
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $this->assertNotNull($table);
        $view = CustomView::query()->where('custom_table_id', $table->id)->where('view_kind_type', ViewKindType::AGGREGATE)->first();
        $this->assertNotNull($view, 'the test data has a summary view');
        return [$table, $view];
    }

    /**
     * The rows of a query, as the database gives them.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> $query
     * @return array<int, array<string, mixed>>
     */
    protected function rowsOf($query): array
    {
        return $query->toBase()->get()->map(function ($row) {
            return (array)$row;
        })->all();
    }

    public function testTheSummaryOfAViewIgnoresTheIndexOfDeletedAtOnMariaDBOnly(): void
    {
        [$table, $view] = $this->summaryView();
        $index = StorageListIndexHint::deletedAtIndex(getDBTableName($table));
        $this->assertNotNull($index, 'a value table has the index of deleted_at alone (custom_values_deleted_at_index)');

        $sql = strtolower($view->getQuery($table->getValueQuery())->toSql());
        $this->assertStringContainsString('group by', $sql);
        if (PhysicalSchemaManager::driverFamily() === 'mariadb') {
            // a table read from its typed columns: the indexes of the columns of the summary too (StorageGroupByColumnTest)
            $ignored = array_merge([$index], SummaryIndexHint::indexesOfTheSummary($table, $view));
            $this->assertStringContainsString('ignore index (' . strtolower(implode(',', $ignored)) . ')', $sql);
        } else {
            $this->assertStringNotContainsString('ignore index', $sql, 'MySQL: the summary as before');
        }
    }

    public function testTheRowsAreTheSameWithAndWithoutTheHint(): void
    {
        [$table, $view] = $this->summaryView();
        $index = StorageListIndexHint::deletedAtIndex(getDBTableName($table));
        $this->assertNotNull($index);

        // with the hint, on every database (MySQL reads it too)
        $hinted = $view->getQuery($table->getValueQuery());
        $this->assertInstanceOf(EloquentBuilder::class, $hinted);
        SummaryIndexHint::applyOn($hinted, $table);
        $this->assertStringContainsString('ignore index', strtolower($hinted->toSql()));

        // without
        $plain = $view->getQuery($table->getValueQuery());
        $this->assertInstanceOf(EloquentBuilder::class, $plain);
        $plain->getQuery()->indexHint = null;
        $this->assertStringNotContainsString('ignore index', strtolower($plain->toSql()));

        $rows = $this->rowsOf($plain);
        $this->assertNotEmpty($rows, 'the test data has rows to sum');
        $this->assertSame($rows, $this->rowsOf($hinted));
    }

    public function testNoHintOnAnotherTableOrAQueryThatHasOne(): void
    {
        [$table] = $this->summaryView();
        $db_table_name = getDBTableName($table);

        $other = DB::table('custom_tables');
        $this->assertNull(SummaryIndexHint::applyOn($other, $table), 'another table');
        $this->assertNull($other->indexHint);

        $hinted = $table->getValueQuery();
        $hinted->getQuery()->useIndex('PRIMARY');
        $this->assertNull(SummaryIndexHint::applyOn($hinted, $table), 'a hint already there is kept');
        $kept = $hinted->getQuery()->indexHint;
        $this->assertNotNull($kept);
        $this->assertSame('PRIMARY', $kept->index);

        $query = DB::table($db_table_name);
        $this->assertSame(StorageListIndexHint::deletedAtIndex($db_table_name), SummaryIndexHint::applyOn($query, $table));
        $hint = $query->indexHint;
        $this->assertNotNull($hint);
        $this->assertSame('ignore', $hint->type);
    }
}
