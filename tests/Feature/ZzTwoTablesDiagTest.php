<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Scratch (not to merge): what happens when a column is added to a second table in one test.
 */
class ZzTwoTablesDiagTest extends FeatureTestBase
{
    /** @var string[] */
    protected $tables = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tables) as $name) {
            $table = CustomTable::where('table_name', $name)->first();
            if (isset($table)) {
                $table->delete();
            }
        }
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function fresh(): void
    {
        System::clearCache();
        System::clearRequestSession();
    }

    protected function makeTable(string $prefix): string
    {
        $name = $prefix . substr(md5(uniqid('', true)), 0, 8);
        $this->tables[] = $name;
        $this->post(admin_url('table'), ['table_name' => $name, 'table_view_name' => $name, 'options' => []]);
        $this->fresh();
        $this->assertNotNull(CustomTable::where('table_name', $name)->first());
        return $name;
    }

    /**
     * @return string what the request answered, when the column was not made ('' when it was)
     */
    protected function addColumn(string $table, string $name): string
    {
        $response = $this->post(admin_url("column/$table"), [
            'column_name' => $name,
            'column_view_name' => 'Label ' . $name,
            'column_type' => 'text',
            'options' => ['index_enabled' => '1'],
            'add_custom_form_flg' => '1',
            'add_custom_view_flg' => '0',
        ]);
        $this->fresh();
        $tableObj = CustomTable::where('table_name', $table)->first();
        $made = \DB::table('custom_columns')->where('custom_table_id', $tableObj->id)->where('column_name', $name)->exists();
        $byEloquent = CustomColumn::getEloquent($name, $table) !== null;
        if ($made && $byEloquent) {
            return '';
        }
        $errors = session('errors');
        $exception = $response->exception;
        return json_encode([
            'in_db' => $made,
            'by_getEloquent' => $byEloquent,
            'status' => $response->getStatusCode(),
            'location' => $response->headers->get('Location'),
            'errors' => is_object($errors) ? (method_exists($errors, 'getBag') ? $errors->getBag('default')->toArray() : get_class($errors)) : $errors,
            'c1_rows' => \DB::table('custom_columns')->where('column_name', $name)->whereIn('custom_table_id', \DB::table('custom_tables')->whereIn('table_name', $this->tables)->pluck('id')->all())->get(['id', 'custom_table_id', 'column_name'])->toArray(),
            'tables' => \DB::table('custom_tables')->whereIn('table_name', $this->tables)->pluck('id', 'table_name')->all(),
            'old_input' => session('_old_input'),
            'toastr' => session('toastr') ? json_encode(session('toastr')) : null,
            'exception' => $exception ? get_class($exception) . ': ' . $exception->getMessage() . ' @ ' . $exception->getFile() . ':' . $exception->getLine() . "\n" . substr($exception->getTraceAsString(), 0, 3000) : null,
            'body' => substr(strip_tags(strval($response->getContent())), 0, 600),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: 'not made';
    }

    protected function allDataView(string $tableName): ?CustomView
    {
        $table = CustomTable::where('table_name', $tableName)->firstOrFail();
        return CustomView::where('custom_table_id', $table->id)->where('view_kind_type', ViewKindType::ALLDATA)->first();
    }

    public function testV1TwoTablesAColumnEach(): void
    {
        $a = $this->makeTable('zda_');
        $this->assertSame('', $this->addColumn($a, 'c1'), 'A.c1');
        $b = $this->makeTable('zdb_');
        $this->assertSame('', $this->addColumn($b, 'c1'), 'B.c1');
    }

    public function testV6TwoTablesDifferentColumnNames(): void
    {
        $a = $this->makeTable('zdi_');
        $this->assertSame('', $this->addColumn($a, 'c1'), 'A.c1');
        $b = $this->makeTable('zdj_');
        $this->assertSame('', $this->addColumn($b, 'x9'), 'B.x9');
    }

    public function testV7TheSecondTableOnlyGetsAColumn(): void
    {
        $a = $this->makeTable('zdk_');
        $b = $this->makeTable('zdl_');
        $this->assertSame('', $this->addColumn($b, 'c1'), 'B.c1');
        $this->assertSame('', $this->addColumn($a, 'c1'), 'A.c1');
    }

    public function testV2ListOfTheFirstThenTheSecondTable(): void
    {
        $a = $this->makeTable('zdc_');
        $this->assertSame('', $this->addColumn($a, 'c1'), 'A.c1');
        $this->get(admin_url("data/$a"))->assertOk();
        $this->fresh();
        $b = $this->makeTable('zdd_');
        $this->assertSame('', $this->addColumn($b, 'c1'), 'B.c1');
    }

    public function testV3PatchOfTheViewThenAColumnOfTheSameTable(): void
    {
        $a = $this->makeTable('zde_');
        $this->assertSame('', $this->addColumn($a, 'c1'), 'A.c1');
        $this->get(admin_url("data/$a"))->assertOk();
        $this->fresh();
        $view = $this->allDataView($a);
        $this->assertNotNull($view);
        $this->patch(admin_url("view/$a/{$view->id}"), ['view_view_name' => 'Saved by a person'])->assertSessionHasNoErrors();
        $this->fresh();
        $this->assertSame('', $this->addColumn($a, 'c2'), 'A.c2 after the PATCH');
    }

    public function testV4PatchOfTheViewThenTheSecondTable(): void
    {
        $a = $this->makeTable('zdf_');
        $this->assertSame('', $this->addColumn($a, 'c1'), 'A.c1');
        $this->get(admin_url("data/$a"))->assertOk();
        $this->fresh();
        $view = $this->allDataView($a);
        $this->assertNotNull($view);
        $this->patch(admin_url("view/$a/{$view->id}"), ['view_view_name' => 'Saved by a person'])->assertSessionHasNoErrors();
        $this->fresh();
        $b = $this->makeTable('zdg_');
        $this->assertSame('', $this->addColumn($b, 'c1'), 'B.c1 after the PATCH');
    }

    public function testV5PatchWithoutTheListThenAColumn(): void
    {
        $a = $this->makeTable('zdh_');
        $this->assertSame('', $this->addColumn($a, 'c1'), 'A.c1');
        $view = CustomView::getAllData(CustomTable::getEloquent($a));
        $this->fresh();
        $this->patch(admin_url("view/$a/{$view->id}"), ['view_view_name' => 'Saved by a person'])->assertSessionHasNoErrors();
        $this->fresh();
        $this->assertSame('', $this->addColumn($a, 'c2'), 'A.c2 after the PATCH, no list');
    }
}
