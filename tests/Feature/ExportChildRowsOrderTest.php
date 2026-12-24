<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The child rows of an export are in the order of their ID: without an ORDER BY the database gave them in the order of the
 * index it took, so the same data was written in another order on another day.
 */
class ExportChildRowsOrderTest extends FeatureTestBase
{
    use DatabaseTransactions;

    public function testTheChildRowsAreInTheOrderOfTheirId(): void
    {
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $child = getDBTableName(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE));
        $directory = storage_path('app/export-child-order-' . uniqid());

        /** @var array<int, string> $queries */
        $queries = [];
        DB::listen(function ($query) use (&$queries, $child) {
            if (str_contains($query->sql, $child) && preg_match('/^select \*.*parent_id.? in \(/', $query->sql)) {
                $queries[] = $query->sql;
            }
        });
        try {
            $this->assertSame(0, \Artisan::call('exment:export', ['table_name' => TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE,
                '--format' => 'xlsx', '--add_relation' => 1, '--dirpath' => $directory]));
        } finally {
            \File::deleteDirectory($directory);
        }

        $this->assertNotEmpty($queries, 'the child rows are read');
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/order by .?id.? asc$/', $sql);
        }
    }
}
