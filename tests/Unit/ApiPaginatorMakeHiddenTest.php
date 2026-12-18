<?php

namespace Exceedone\Exment\Tests\Unit;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The list of the data API hides columns through the paginator (ApiDataTrait::modifyAfterGetValue).
 * The models are changed in place, so nothing is set back on the paginator.
 */
class ApiPaginatorMakeHiddenTest extends UnitTestBase
{
    public function testMakeHiddenChangesTheCollectionOfThePaginator(): void
    {
        $model = new class () extends Model {
        };
        $model->forceFill(['id' => 1, 'name' => 'a', 'secret' => 'x']);

        $paginator = new LengthAwarePaginator(new EloquentCollection([$model]), 1, 20, 1);

        /** @phpstan-ignore-next-line Call to an undefined method Illuminate\Pagination\LengthAwarePaginator::makeHidden(). */
        $results = $paginator->makeHidden(['secret']);

        $this->assertSame($paginator->getCollection(), $results);
        $data = $paginator->toArray()['data'];
        $this->assertArrayNotHasKey('secret', $data[0]);
        $this->assertSame('a', $data[0]['name']);
    }
}
