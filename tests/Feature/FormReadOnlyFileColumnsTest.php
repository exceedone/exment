<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * File and image columns (one file or several) the form shows as read-only: the record is saved,
 * the files it has stay as they are, and nothing sent for the column is used. Another file column
 * of the same form, not read-only, is saved as before.
 */
class FormReadOnlyFileColumnsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var array<int, string> the files on the disk before the test */
    protected $filesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->filesBefore = $this->disk()->allFiles($this->table()->table_name);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        // the disk is not rolled back
        $this->disk()->delete(array_values(array_diff($this->disk()->allFiles($this->table()->table_name), $this->filesBefore)));
        System::clearCache();
        parent::tearDown();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function columns(): array
    {
        return [
            'file' => ['file'],
            'image' => ['image'],
            'several files' => ['file_multiple'],
            'several images' => ['image_multiple'],
        ];
    }

    protected function disk(): Filesystem
    {
        return Storage::disk(config('admin.upload.disk'));
    }

    protected function table(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        return $table;
    }

    protected function readOnly(string $name): void
    {
        $form = CustomForm::getDefault($this->table());
        $column = CustomColumn::getEloquent($name, $this->table());
        foreach ($form->custom_form_blocks as $block) {
            /** @var CustomFormColumn $formColumn */
            foreach ($block->custom_form_columns as $formColumn) {
                if ($formColumn->form_column_target_id == $column->id && $formColumn->form_column_type == 0) {
                    $options = $formColumn->options ?? [];
                    $options['field_showing_type'] = 'read_only';
                    $options['read_only'] = '1';
                    $options['view_only'] = '0';
                    $formColumn->options = $options;
                    $formColumn->save();
                    System::clearCache();
                    return;
                }
            }
        }
        $this->fail('the form has no column ' . $name);
    }

    protected function isMultiple(string $name): bool
    {
        return strpos($name, '_multiple') !== false;
    }

    protected function extension(string $name): string
    {
        return strpos($name, 'image') === 0 ? 'png' : 'txt';
    }

    /**
     * The path of a file of the site (a row of "files" and the file on the disk).
     */
    protected function stored(string $name): ExmentFile
    {
        return ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, base64_decode(static::PNG), $this->table()->table_name, 'stored.' . $this->extension($name));
    }

    /**
     * A record with files in the columns.
     *
     * @param array<int, string> $names
     */
    protected function record(array $names = []): CustomValue
    {
        $record = $this->table()->getValueModel();
        $record->setValue(['text' => 'before', 'integer' => rand(1, 99999999)]);
        $record->save();
        foreach ($names as $name) {
            $paths = [];
            for ($i = 0; $i < ($this->isMultiple($name) ? 2 : 1); $i++) {
                $file = $this->stored($name);
                $file->saveCustomValueAndColumn($record->id, CustomColumn::getEloquent($name, $this->table()), $this->table(), false);
                $paths[] = $file->path;
            }
            $record->setValue($name, $this->isMultiple($name) ? $paths : $paths[0]);
        }
        if (count($names) > 0) {
            $record->save();
        }
        System::clearRequestSession();
        return $record;
    }

    protected function reload(CustomValue $record): CustomValue
    {
        System::clearRequestSession();
        $reloaded = $this->table()->getValueModel()->query()->withoutGlobalScopes()->find($record->id);
        $this->assertInstanceOf(CustomValue::class, $reloaded);
        return $reloaded;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $others the other inputs of the request
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function edit(CustomValue $record, array $values, array $others = [])
    {
        System::clearRequestSession();
        $response = $this->put(admin_url('data/' . $this->table()->table_name . '/' . $record->id), array_merge($others, ['value' => $values]));
        $this->assertSaved($response);
        return $response;
    }

    /**
     * The page of an error has the status 200 here: a record saved gives a redirect.
     *
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    protected function assertSaved($response): void
    {
        $this->assertNull($response->exception ? get_class($response->exception) . ': ' . $response->exception->getMessage() : null);
        $this->assertSame(302, $response->getStatusCode());
        $response->assertSessionHasNoErrors();
    }

    /**
     * @param mixed $value the paths of a column
     */
    protected function assertStored($value): void
    {
        foreach ((array)$value as $path) {
            $this->assertTrue($this->disk()->exists($path), 'the file is on the disk');
            $this->assertNotNull(ExmentFile::getData($path), 'the file has its row');
        }
    }

    protected function upload(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('sent.' . $this->extension($name), base64_decode(static::PNG));
    }

    /**
     * @dataProvider columns
     */
    public function testAnEditKeepsTheFiles(string $name): void
    {
        $this->readOnly($name);
        $record = $this->record([$name]);
        $before = array_get($this->reload($record)->value, $name);
        $this->assertNotEmpty($before);

        $this->edit($record, ['text' => 'after']);

        $reloaded = $this->reload($record);
        $this->assertSame('after', $reloaded->getValue('text'));
        $this->assertSame($before, array_get($reloaded->value, $name));
        $this->assertStored($before);
    }

    /**
     * @dataProvider columns
     */
    public function testAnEditOfARecordWithoutAFileIsSaved(string $name): void
    {
        $this->readOnly($name);
        $record = $this->record();

        $this->edit($record, ['text' => 'after']);

        $reloaded = $this->reload($record);
        $this->assertSame('after', $reloaded->getValue('text'));
        $this->assertEmpty(array_get($reloaded->value, $name));
    }

    /**
     * @dataProvider columns
     */
    public function testAPathSentIsNotUsed(string $name): void
    {
        $this->readOnly($name);
        $record = $this->record([$name]);
        $empty = $this->record();
        $before = array_get($this->reload($record)->value, $name);
        $other = $this->stored($name)->path;
        $sent = $this->isMultiple($name) ? [$other] : $other;

        $this->edit($record, ['text' => 'after', $name => $sent]);
        $this->edit($empty, ['text' => 'after', $name => $sent]);

        $this->assertSame($before, array_get($this->reload($record)->value, $name));
        $this->assertStored($before);
        $this->assertSame('after', $this->reload($empty)->getValue('text'));
        $this->assertEmpty(array_get($this->reload($empty)->value, $name));
    }

    /**
     * @dataProvider columns
     */
    public function testAFileSentIsNotUsed(string $name): void
    {
        $this->readOnly($name);
        $record = $this->record([$name]);
        $before = array_get($this->reload($record)->value, $name);
        $files = count($this->disk()->allFiles($this->table()->table_name));

        $upload = $this->upload($name);
        $this->edit($record, ['text' => 'after', $name => $this->isMultiple($name) ? [$upload] : $upload]);

        $this->assertSame('after', $this->reload($record)->getValue('text'));
        $this->assertSame($before, array_get($this->reload($record)->value, $name));
        $this->assertStored($before);
        $this->assertCount($files, $this->disk()->allFiles($this->table()->table_name), 'the file sent is not stored');
    }

    /**
     * @dataProvider columns
     */
    public function testAnEmptyValueSentDoesNotRemoveTheFiles(string $name): void
    {
        $this->readOnly($name);
        $record = $this->record([$name]);
        $before = array_get($this->reload($record)->value, $name);

        $this->edit($record, ['text' => 'after', $name => null]);
        $after = array_get($this->reload($record)->value, $name);
        $this->assertSame($before, $after);

        $this->edit($record, ['text' => 'again', $name => []], ['_file_del_' => $name, 'key' => '0']);
        $again = array_get($this->reload($record)->value, $name);
        $this->assertSame($before, $again);
        $this->assertStored($before);
    }

    /**
     * @dataProvider columns
     */
    public function testANewRecordIsSaved(string $name): void
    {
        $this->readOnly($name);
        $other = $this->stored($name)->path;
        $model = $this->table()->getValueModel();

        foreach ([[], [$name => $this->isMultiple($name) ? [$other] : $other]] as $sent) {
            $max = intval($model->query()->withoutGlobalScopes()->max('id'));
            System::clearRequestSession();
            // the form first: a request that starts with "value" is read as a has-one relation and
            // saves no value (a browser sends other inputs first)
            $response = $this->post(admin_url('data/' . $this->table()->table_name), [
                'formid' => CustomForm::getDefault($this->table())->suuid,
                'value' => array_merge(['text' => 'new', 'integer' => rand(1, 99999999)], $sent),
            ]);
            $this->assertSaved($response);
            System::clearRequestSession();
            $made = $model->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
            $this->assertInstanceOf(CustomValue::class, $made, 'the record was made');
            $this->assertSame('new', $made->getValue('text'));
            $this->assertEmpty(array_get($made->value, $name));
        }
    }

    /**
     * @dataProvider columns
     */
    public function testAPublicFormIsSaved(string $name): void
    {
        $this->readOnly($name);
        $form = CustomForm::getDefault($this->table());
        /** @var PublicForm|null $public */
        $public = PublicForm::query()->where('custom_form_id', $form->id)->where('active_flg', 1)->orderBy('id')->first();
        $this->assertNotNull($public);
        $model = $this->table()->getValueModel();
        $max = intval($model->query()->withoutGlobalScopes()->max('id'));

        \Auth::guard('admin')->logout();
        System::clearRequestSession();
        $this->post($public->getUrl('create'), ['_token' => 'test', 'value' => ['text' => 'public', 'integer' => rand(1, 99999999)]]);

        System::clearRequestSession();
        $made = $model->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->first();
        $this->assertInstanceOf(CustomValue::class, $made, 'the public form saved a record');
        $this->assertSame('public', $made->getValue('text'));
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function pairs(): array
    {
        return [
            'a file, with a read-only image' => ['file', 'image'],
            'an image, with a read-only file' => ['image', 'file'],
            'a file, with read-only files' => ['file', 'file_multiple'],
            'files, with a read-only file' => ['file_multiple', 'file'],
        ];
    }

    /**
     * @dataProvider pairs
     */
    public function testAnotherFileColumnIsReplaced(string $editable, string $readOnly): void
    {
        $this->readOnly($readOnly);
        $record = $this->record([$editable, $readOnly]);
        $value = $this->reload($record)->value;

        $upload = $this->upload($editable);
        $this->edit($record, ['text' => 'after', $editable => $this->isMultiple($editable) ? [$upload] : $upload]);

        $after = $this->reload($record)->value;
        $this->assertSame('after', $after['text']);
        $this->assertSame(array_get($value, $readOnly), array_get($after, $readOnly));
        $this->assertStored(array_get($after, $readOnly));
        $this->assertStored(array_get($after, $editable));
        if ($this->isMultiple($editable)) {
            $this->assertCount(3, array_get($after, $editable), 'the file sent is added');
        } else {
            $this->assertNotSame(array_get($value, $editable), array_get($after, $editable), 'the file sent is the new one');
        }
    }
}
