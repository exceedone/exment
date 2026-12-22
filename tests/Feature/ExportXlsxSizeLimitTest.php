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

    /**
     * The largest exports of 7.3.20: MB of the memory limit, rows, columns of the file (47: a table of 40 columns).
     *
     * @var array<int, array{0: int, 1: int, 2: int}>
     */
    protected const MADE_BY_73 = [
        // numbers, choices and references, texts of 200 characters, most of the columns empty
        [512, 12977, 47], [512, 6488, 107], [512, 12288, 47], [512, 5926, 107], [512, 6113, 47], [512, 2628, 107], [512, 14032, 47], [512, 7021, 107],
        [1024, 30663, 47], [1024, 14809, 107], [1024, 28899, 47], [1024, 13752, 107], [1024, 13795, 47], [1024, 5927, 107], [1024, 32197, 47], [1024, 15809, 107],
    ];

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

    /**
     * What 7.3 (PhpSpreadsheet 1) made with a memory limit is not refused: the largest exports it made with 512M and
     * 1G, measured (rows with the two header rows, the columns of the file).
     */
    public function testWhatIsMadeWithAMemoryLimitIsNotRefused(): void
    {
        $perMb = \Exceedone\Exment\Services\DataImportExport\DataImportExportService::XLSX_CELLS_PER_MB;
        foreach (static::MADE_BY_73 as [$mb, $rows, $columns]) {
            $this->assertLessThan($mb * $perMb, ($rows + 2) * $columns, "{$mb}M: {$rows} rows x {$columns} columns");
        }
        // the export that stopped on the memory limit (500,000 rows x 20 columns, 1G) is
        $this->assertGreaterThan(1024 * $perMb, 500002 * 27);
    }

    /**
     * How to raise the limit: told to an administrator and a command, not to the other users, and not when the rows of
     * a sheet of Excel are the reason.
     */
    public function testAnAdministratorIsToldHowToRaiseTheLimit(): void
    {
        config(['exment.export_xlsx_max_cells' => 10]);
        $message = function (int $rows = 100): string {
            $action = new class ($rows) {
                public function __construct(protected int $rows)
                {
                }

                /** @return array<int, int> */
                public function estimateSize(): array
                {
                    return [$this->rows, 2];
                }
            };
            $service = new DataImportExport\DataImportExportService();
            $format = \Exceedone\Exment\Services\DataImportExport\Formats\FormatBase::getFormatClass('xlsx', \Exceedone\Exment\Enums\ExportImportLibrary::PHP_SPREAD_SHEET, true);
            try {
                (new \ReflectionMethod($service, 'checkExportSize'))->invoke($service, $action, $format);
            } catch (ExportTooLargeException $e) {
                return $e->getMessage();
            }
            $this->fail('The export was started.');
        };

        $this->assertStringContainsString('EXMENT_EXPORT_XLSX_MAX_CELLS', $message());
        $this->assertStringContainsString('CSV', $message());
        $this->assertStringNotContainsString('EXMENT_EXPORT_XLSX_MAX_CELLS', $message(ExportTooLargeException::XLSX_MAX_ROWS + 1));

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        System::clearRequestSession();
        $this->assertStringContainsString('CSV', $message());
        $this->assertStringNotContainsString('EXMENT_', $message());

        // in each language: the two names an administrator needs
        foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
            $text = strval(trans('exment::exment.custom_value.export_xlsx_too_large_admin', ['max' => '1,234'], $locale));
            foreach (['EXMENT_EXPORT_XLSX_MAX_CELLS', '1,234', 'memory_limit'] as $word) {
                $this->assertStringContainsString($word, $text, $locale);
            }
        }
    }

    /**
     * What is kept for the case that the memory runs out (ExportMemory) ends with the export: after a refusal, an
     * exception and a file. The process can go on with other work (a queue worker).
     */
    public function testNothingIsKeptAfterTheExport(): void
    {
        config(['exment.export_xlsx_max_cells' => 10]);
        $error = new \RuntimeException('Allowed memory size of 1 bytes exhausted');
        foreach (['export', 'exportBackground'] as $method) {
            // 100 rows: refused; 1 row: started, and the rows cannot be read
            foreach ([100 => ExportTooLargeException::class, 1 => \LogicException::class] as $rows => $class) {
                $action = new class ($rows, $error) {
                    /** @var string|null */
                    public $during;

                    public function __construct(protected int $rows, protected \Throwable $error)
                    {
                    }

                    /** @return array<int, int> */
                    public function estimateSize(): array
                    {
                        $this->during = DataImportExport\ExportMemory::message($this->error);
                        return [$this->rows, 2];
                    }

                    public function filebasename(): string
                    {
                        return 'test';
                    }

                    /** @return array<int, mixed> */
                    public function datalist(): array
                    {
                        throw new \LogicException('the rows');
                    }
                };
                $service = (new DataImportExport\DataImportExportService())->exportAction($action)->format('xlsx');
                $thrown = null;
                try {
                    $method === 'export' ? $service->export() : $service->exportBackground(['dirpath' => 'not-used']);
                } catch (\Exception $e) {
                    $thrown = $e;
                }
                $this->assertInstanceOf($class, $thrown, "$method $rows");
                $this->assertStringContainsString('CSV', strval($action->during), "$method $rows");
                $this->assertNull(DataImportExport\ExportMemory::message($error), "$method $rows");
            }
        }

        config(['exment.export_xlsx_max_cells' => 0]);
        $this->assertSame(0, $this->exportBackground($this->table(), 'xlsx')['status']);
        $this->assertNull(DataImportExport\ExportMemory::message($error));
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
     * Not set: the limit comes from the memory limit of PHP (2,200 cells for each MB: 2,252,800 for 1G); none without one.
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
        $expected = $bytes <= 0 ? 0 : intval(floor($bytes / 1048576 * 2200));
        $this->assertSame($expected, $service::xlsxMaxCells());
        if ($bytes === 1073741824) {
            $this->assertSame(2252800, $service::xlsxMaxCells());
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
