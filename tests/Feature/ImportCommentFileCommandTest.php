<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;

/**
 * The zip of an export "with comments" has the file "comment.csv" (the comments of the rows, for
 * reading only). The import of the zip from the screen ignores it; the command exment:import took
 * it for the data of the system table "comment" and reported an error on every row of it (the
 * table "comment" takes no parent on import). Now it skips it. A "comment.csv" of the table
 * "comment" itself (the columns of "exment:export comment") is read as before.
 */
class ImportCommentFileCommandTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const DIR = 'unittest_comment_file';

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
     * The csv files of the zip of an export "all, with comments" of the rows, put where exment:import reads.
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
            'add_comment' => true,
        ]);
        $format = new PhpSpreadSheet\Csv();
        $format->filebasename('export_comment_file_test');
        $format->datalist($action->datalistLazy());

        $names = [];
        foreach ($format->createFile() as $file) {
            $name = strval($file['name']);
            \File::copy($file['path'], path_join_os($this->importPath(), $name));
            $names[] = $name;
        }
        return $names;
    }

    protected function commentTable(): CustomTable
    {
        $comment_table = CustomTable::getEloquent(SystemTableName::COMMENT);
        $this->assertInstanceOf(CustomTable::class, $comment_table);
        return $comment_table;
    }

    protected function addComment(CustomValue $row, string $detail): CustomValue
    {
        $comment = $this->commentTable()->getValueModel();
        $comment->parent_id = $row->id;
        $comment->parent_type = $row->custom_table->table_name;
        $comment->setValue(['comment_detail' => $detail]);
        $comment->save();
        return $comment;
    }

    /**
     * The details of the comments of the row, read from the database.
     *
     * @return array<int, string>
     */
    protected function commentDetails(CustomValue $row): array
    {
        // read through the model: a comment table without the JSON copy of its single values keeps the detail in its
        // typed column only
        return $this->commentTable()->getValueModel()->query()->withoutGlobalScopes()
            ->where('parent_id', $row->id)
            ->where('parent_type', $row->custom_table->table_name)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get()
            ->map(function ($comment) {
                return strval($comment->getValue('comment_detail'));
            })
            ->values()
            ->all();
    }

    public function testTheCommentsOfTheExportAreNotImportedByTheCommand(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertInstanceOf(CustomTable::class, $table);

        $row = $table->getValueModel();
        $row->setValue('text', 'the text when exported');
        $row->save();
        $comment = $this->addComment($row, 'the comment when exported');
        System::clearRequestSession();

        $names = $this->exportToImportPath($table, [intval($row->id)]);
        $this->assertContains(SystemTableName::COMMENT . '.csv', $names);
        $this->assertContains($table->table_name . '.csv', $names);
        $this->assertContains(Define::SETTING_SHEET_NAME . '.csv', $names);

        // the row and its comment change after the export
        $row->setValue('text', 'changed after the export');
        $row->save();
        $comment->setValue(['comment_detail' => 'the comment changed after the export']);
        $comment->save();
        System::clearRequestSession();
        $count = $table->getValueModel()->query()->count();
        $commentCount = \DB::table(getDBTableName($this->commentTable()))->count();

        $code = \Artisan::call('exment:import', ['dir' => static::DIR]);
        $output = \Artisan::output();

        $this->assertSame(0, $code, $output);
        // the file of the comments is not imported, not reported
        $this->assertStringNotContainsString(SystemTableName::COMMENT . '.csv', $output);
        System::clearRequestSession();

        // the data rows are imported
        $after = $table->getValueModel()->query()->findOrFail(intval($row->id));
        $this->assertSame('the text when exported', $after->getValue('text'), $output);
        $this->assertSame($count, $table->getValueModel()->query()->count(), $output);

        // the comments stay as they are: not written again from the file
        $this->assertSame(['the comment changed after the export'], $this->commentDetails($row), $output);
        $this->assertSame($commentCount, \DB::table(getDBTableName($this->commentTable()))->count(), $output);
    }

    public function testACommentFileOfTheTableCommentIsStillRead(): void
    {
        // the columns of an export of the table "comment" itself: "deleted_at", no "created_user"
        // (the table "comment" has no relation: the import takes only a blank parent)
        $detail = 'a comment from a file of the table comment';
        file_put_contents(
            path_join_os($this->importPath(), SystemTableName::COMMENT . '.csv'),
            '"id","suuid","parent_id","parent_type","value.comment_detail","created_at","updated_at","deleted_at"' . "\n"
            . '"ID","SUUID","Parent ID","Parent type","Comment","Created","Updated","Deleted"' . "\n"
            . '"","","","","' . $detail . '","","",""' . "\n"
        );

        $code = \Artisan::call('exment:import', ['dir' => static::DIR]);
        $output = \Artisan::output();

        $this->assertSame(0, $code, $output);
        // the file is read and imported as before
        $this->assertStringContainsString(SystemTableName::COMMENT . '.csv', $output);
        System::clearRequestSession();
        $this->assertSame(1, \DB::table(getDBTableName($this->commentTable()))
            ->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::COMMENT, 'comment_detail'), $detail)
            ->count(), $output);
    }
}
