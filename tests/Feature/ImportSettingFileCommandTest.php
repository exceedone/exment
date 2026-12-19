<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;

/**
 * The zip of an export of all data has the file "##setting##.csv" (the settings of the import).
 * The command exment:import took it for a table whose name has "#" and stopped before any file
 * was imported. Now it reads it as the settings of the csv files beside it, as the import of
 * the zip from the screen does.
 */
class ImportSettingFileCommandTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const DIR = 'unittest_setting_file';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $this->cleanImportPath();
        \Exment::makeDirectory($this->importPath());
    }

    protected function tearDown(): void
    {
        $this->cleanImportPath();
        System::clearCache();
        parent::tearDown();
    }

    protected function importPath(): string
    {
        return storage_path(path_join_os('app', 'import', static::DIR));
    }

    protected function cleanImportPath(): void
    {
        if (\File::exists($this->importPath())) {
            \File::deleteDirectory($this->importPath());
        }
    }

    /**
     * The csv files of the zip of an export of "all data" of the rows, put where exment:import reads.
     *
     * @param array<int, int> $ids
     * @return array<int, string> the names of the files
     */
    protected function exportToImportPath(CustomTable $table, array $ids): array
    {
        $classname = getModelName($table);
        $grid = new Grid(new $classname());
        /** @var \ExmentAdminCore\Admin\Grid\Model $model */
        $model = $grid->model();
        $model->usePaginate(false);
        $model->whereIn('id', $ids);

        $action = new CustomTableAction([
            'custom_table' => $table,
            'grid' => $grid,
            'add_setting' => true,
            'add_relation' => true,
        ]);
        $format = new PhpSpreadSheet\Csv();
        $format->filebasename('export_setting_file_test');
        $format->datalist($action->datalistLazy());

        $names = [];
        foreach ($format->createFile() as $file) {
            $name = strval($file['name']);
            \File::copy($file['path'], path_join_os($this->importPath(), $name));
            $names[] = $name;
        }
        return $names;
    }

    public function testTheExportedZipIsImportedByTheCommand(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertInstanceOf(CustomTable::class, $table);

        $row = $table->getValueModel();
        $row->setValue('text', 'the text when exported');
        $row->save();
        $id = intval($row->id);
        System::clearRequestSession();

        $names = $this->exportToImportPath($table, [$id]);
        $this->assertContains(Define::SETTING_SHEET_NAME . '.csv', $names);
        $this->assertContains($table->table_name . '.csv', $names);

        // the row changes after the export; the import puts back what was exported
        $row->setValue('text', 'changed after the export');
        $row->save();
        System::clearRequestSession();
        $count = $table->getValueModel()->query()->count();

        $code = \Artisan::call('exment:import', ['dir' => static::DIR]);
        $output = \Artisan::output();

        $this->assertSame(0, $code, $output);
        // the file of settings is not a table: not imported, not reported
        $this->assertStringNotContainsString(Define::SETTING_SHEET_NAME, $output);
        // the files are numbered 1, 2, ... as many as the count shown (not from 2: the file of
        // settings taken out is not counted)
        $tableFiles = count($names) - 1;
        $this->assertStringContainsString(exmtrans('command.import.file_count') . $tableFiles, $output);
        $started = preg_quote(exmtrans('command.import.file_info', ''), '/');
        preg_match_all('/^(\d+)' . $started . '/mu', $output, $match);
        $this->assertSame(range(1, $tableFiles), array_map(fn ($n) => intval($n), $match[1]), $output);
        // the rows read: the one row exported, no range past it ("1-100", "101-200")
        $this->assertMatchesRegularExpression('/\\D1-1(\\D|$)/mu', $output);
        $this->assertStringNotContainsString('1-100', $output);
        $this->assertStringNotContainsString('101-200', $output);
        System::clearRequestSession();
        $after = $table->getValueModel()->query()->findOrFail($id);
        $this->assertSame('the text when exported', $after->getValue('text'), $output);
        $this->assertSame($count, $table->getValueModel()->query()->count(), $output);
    }

    public function testTheFileOfSettingsAloneDoesNotStopTheCommand(): void
    {
        file_put_contents(
            path_join_os($this->importPath(), Define::SETTING_SHEET_NAME . '.csv'),
            '"table_name","column_name","target_column_name"' . "\n" . '"Table","Column","Target column"' . "\n"
        );

        $code = \Artisan::call('exment:import', ['dir' => static::DIR]);

        $this->assertSame(0, $code, \Artisan::output());
    }
}
