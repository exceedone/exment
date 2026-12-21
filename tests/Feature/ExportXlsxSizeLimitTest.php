<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Exceptions\ExportTooLargeException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\CustomTableAction;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;

/**
 * An export in the Excel format larger than "exment.export_xlsx_max_cells" (the rows x the
 * columns of the first sheet) is not started: the list goes back with the message, the command
 * stops with it. Below the limit, CSV, and the writer of openspout are exported as before.
 */
class ExportXlsxSizeLimitTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<int, string> the folders of the files of the tests */
    protected $dirpaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        config(['exment.export_library' => null, 'exment.export_batch_size' => 1000, 'exment.export_xlsx_max_cells' => 1000000]);
    }

    protected function tearDown(): void
    {
        config(['exment.export_library' => null, 'exment.export_batch_size' => 1000, 'exment.export_xlsx_max_cells' => 1000000]);
        foreach ($this->dirpaths as $dirpath) {
            if (\File::isDirectory($dirpath)) {
                \File::deleteDirectory($dirpath);
            }
        }
        System::clearCache();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    protected function action(CustomTable $table): CustomTableAction
    {
        $classname = getModelName($table);
        $grid = new Grid(new $classname());
        /** @var \ExmentAdminCore\Admin\Grid\Model $model */
        $model = $grid->model();
        $model->usePaginate(false);

        return new CustomTableAction([
            'custom_table' => $table,
            'grid' => $grid,
            'add_setting' => false,
            'add_relation' => false,
        ]);
    }

    /**
     * The export of all the rows of the table, as the command exment:export runs it.
     *
     * @return array<string, mixed>
     */
    protected function exportBackground(CustomTable $table, string $format): array
    {
        $dirpath = storage_path('app/tmp/export_xlsx_limit_' . uniqid());
        \File::makeDirectory($dirpath, 0755, true);
        $this->dirpaths[] = $dirpath;

        $service = (new DataImportExport\DataImportExportService())
            ->exportAction($this->action($table))
            ->format($format)
            ->filebasename($table->table_name);
        return $service->exportBackground(['dirpath' => $dirpath]);
    }

    public function testTheSizeIsKnownBeforeTheExport(): void
    {
        $table = $this->table();
        $classname = getModelName($table);
        $count = $classname::query()->count();
        $this->assertGreaterThan(0, $count);

        $size = $this->action($table)->estimateSize();
        $this->assertIsArray($size);
        // the two header rows, then the rows
        $this->assertSame($count + 2, $size[0]);
        // id, suuid, parent_id, parent_type, the columns, created_at, updated_at, deleted_at
        $this->assertSame(4 + $table->custom_columns_cache->count() + 3, $size[1]);
    }

    public function testAnXlsxOverTheLimitIsNotStarted(): void
    {
        config(['exment.export_xlsx_max_cells' => 10]);

        try {
            $this->exportBackground($this->table(), 'xlsx');
            $this->fail('The export was started.');
        } catch (ExportTooLargeException $e) {
            $this->assertStringContainsString('CSV', $e->getMessage());
            $this->assertStringContainsString(number_format(ExportTooLargeException::XLSX_MAX_ROWS), $e->getMessage());
            $this->assertGreaterThan(10, $e->rows * $e->columns);
        }
        $this->assertSame([], \File::files((string) end($this->dirpaths)), 'no file');
    }

    public function testAnXlsxUnderTheLimitIsExported(): void
    {
        $result = $this->exportBackground($this->table(), 'xlsx');
        $this->assertSame(0, $result['status']);
        $this->assertCount(1, \File::files((string) end($this->dirpaths)));

        // 0: no limit
        config(['exment.export_xlsx_max_cells' => 0]);
        $result = $this->exportBackground($this->table(), 'xlsx');
        $this->assertSame(0, $result['status']);
    }

    public function testCsvAndOpenspoutAreNotLimited(): void
    {
        config(['exment.export_xlsx_max_cells' => 10]);

        $result = $this->exportBackground($this->table(), 'csv');
        $this->assertSame(0, $result['status'], 'CSV is written a batch at a time');

        config(['exment.export_library' => 'SP_OUT']);
        $result = $this->exportBackground($this->table(), 'xlsx');
        $this->assertSame(0, $result['status'], 'openspout writes the rows as they come');
    }

    /**
     * Not set: the limit comes from the memory limit of PHP (600 cells for each MB: 614,400 for 1G); none without one.
     */
    public function testTheLimitComesFromTheMemoryLimitWhenNotSet(): void
    {
        $service = \Exceedone\Exment\Services\DataImportExport\DataImportExportService::class;
        $this->assertSame(1073741824, $service::memoryLimitBytes('1G'));
        $this->assertSame(536870912, $service::memoryLimitBytes('512M'));
        $this->assertSame(131072, $service::memoryLimitBytes('128k'));
        $this->assertSame(0, $service::memoryLimitBytes('-1'));
        $this->assertSame(0, $service::memoryLimitBytes(''));

        config(['exment.export_xlsx_max_cells' => null]);
        $bytes = $service::memoryLimitBytes(strval(ini_get('memory_limit')));
        $expected = $bytes <= 0 ? 0 : intval(floor($bytes / 1048576 * 600));
        $this->assertSame($expected, $service::xlsxMaxCells());
        if ($bytes === 1073741824) {
            $this->assertSame(614400, $service::xlsxMaxCells());
        }

        config(['exment.export_xlsx_max_cells' => '250000']);
        $this->assertSame(250000, $service::xlsxMaxCells(), 'a number of the setting');
        config(['exment.export_xlsx_max_cells' => 0]);
        $this->assertSame(0, $service::xlsxMaxCells(), '0: no limit');
    }

    public function testTheListGoesBackWithTheMessage(): void
    {
        config(['exment.export_xlsx_max_cells' => 10]);
        $list = admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);

        // the list is made in output buffers, left open by the refusal: closed here (PHPUnit)
        $level = ob_get_level();
        try {
            $response = $this->withHeaders(['referer' => $list])
                ->get($list . '?_export_=all&action=export&format=xlsx');
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        $response->assertRedirect($list);
        $response->assertSessionHas('toastr');
    }

    /**
     * The URL of the export opened directly (no referer): the list of the table, the view kept, with the message.
     */
    public function testWithoutAReferrerTheListOfTheTable(): void
    {
        config(['exment.export_xlsx_max_cells' => 10]);
        $list = admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $view = \Exceedone\Exment\Model\CustomView::where('custom_table_id', $this->table()->id)
            ->where('view_kind_type', \Exceedone\Exment\Enums\ViewKindType::DEFAULT)->firstOrFail();

        $level = ob_get_level();
        try {
            $response = $this->get($list . '?_export_=all&action=export&format=xlsx');
            $withView = $this->get($list . '?view=' . $view->suuid . '&_export_=all&action=export&format=xlsx');
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        $response->assertRedirect($list);
        $response->assertSessionHas('toastr');
        $withView->assertRedirect($list . '?view=' . $view->suuid);
        $withView->assertSessionHas('toastr');
    }
}
