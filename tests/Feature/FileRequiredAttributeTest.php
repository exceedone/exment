<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;

/**
 * What the form gives file-required.js: the input of a required file column has data-file-required, with
 * or without a stored file (with one it is drawn without "required"); a column that is not required has
 * neither. The script itself: tests/js/file_required.test.js.
 */
class FileRequiredAttributeTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected ?string $path = null;

    protected string $html = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function tearDown(): void
    {
        if (isset($this->path)) {
            Storage::disk(config('admin.upload.disk'))->delete($this->path);
        }
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    /** The file input of the page, as html. */
    protected function input(string $page): string
    {
        System::clearRequestSession();
        System::clearCache();
        $html = strval($this->get(admin_url('data/' . TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL . '/' . $page))->assertOk()->getContent());
        $this->html = $html;
        $this->assertSame(1, preg_match('/<input type="file"[^>]*data-column_type="file"[^>]*>/', $html, $match), $page);
        return strval($match[0] ?? '');
    }

    public function testTheInputSaysWhetherTheColumnIsRequired(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $column = CustomColumn::getEloquent('file', $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $record = $table->getValueModel();
        $record->setValue('text', 'with a file')->save();
        $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'body', $table->table_name, 'required.txt');
        $file->saveCustomValueAndColumn($record->id, $column, $table);
        $this->path = strval($file->path);
        $record->setValue('file', $file->path)->save();
        // its file was deleted
        $empty = $table->getValueModel();
        $empty->setValue('text', 'without a file')->save();

        foreach ([false, true] as $required) {
            $column->setOption('required', $required ? '1' : '0');
            $column->save();
            // [data-file-required, required] with a stored file, and on a new record
            foreach ([$record->id . '/edit' => [$required, false], 'create' => [$required, $required]] as $page => $expected) {
                $input = $this->input($page);
                $this->assertSame($expected, [str_contains($input, 'data-file-required="1"'), preg_match('/\srequired(=|\s|\/|>)/', $input) === 1], $page . ': ' . $input);
            }
            // the page drawn again after an error of another field: the file is no part of the old input
            foreach ([$record->id . '/edit' => [$required, false], $empty->id . '/edit' => [$required, $required], 'create' => [$required, $required]] as $page => $expected) {
                $this->withSession(['_old_input' => ['value' => ['text' => 'typed before'], '_token' => 'x']]);
                $input = $this->input($page);
                $this->assertStringContainsString('typed before', $this->html, $page);
                $this->assertSame($expected, [str_contains($input, 'data-file-required="1"'), preg_match('/\srequired(=|\s|\/|>)/', $input) === 1], 'after an error, ' . $page . ': ' . $input);
            }
        }
    }
}
