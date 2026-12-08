<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\DataImportExport\Providers\Export\RelationPivotTableProvider;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The export of "the current page" of a table with a relation n:n: the rows of the pivot table are
 * those of the records of the page (the grid's model is a paginator then, whose chunk() is the
 * one of a collection: chunk($size, $preserveKeys)).
 */
class ExportPivotCurrentPageTest extends UnitTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    public function testThePivotRowsOfTheCurrentPage(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE_MANY_TO_MANY);
        $relation = CustomRelation::getRelationsByParent($table)->first(function ($relation) {
            return $relation->relation_type == RelationType::MANY_TO_MANY;
        });
        $this->assertNotNull($relation);

        $classname = getModelName($table);
        $grid = new Grid(new $classname());
        $grid->paginate(5);
        /** @var \ExmentAdminCore\Admin\Grid\Model $model */
        $model = $grid->model();
        $model->buildData(false);
        $paginator = $model->eloquent();
        $this->assertInstanceOf(LengthAwarePaginator::class, $paginator);
        $pageIds = [];
        foreach ($paginator->items() as $item) {
            $pageIds[] = strval(array_get($item, 'id'));
        }
        $this->assertNotEmpty($pageIds);

        $provider = new RelationPivotTableProvider(['relation' => $relation, 'grid' => $grid]);
        $records = $provider->getRecords();

        $expected = \DB::table($relation->getRelationName())->whereIn('parent_id', $pageIds)->count();
        $this->assertGreaterThan(0, $expected, 'The test data has children for the records of the page.');
        $this->assertCount($expected, $records);
        foreach ($records as $record) {
            $this->assertContains(strval(array_get($record, 'pivot.parent_id')), $pageIds);
        }
    }
}
