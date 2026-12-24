<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;

/**
 * A file that did not arrive whole (UPLOAD_ERR_*: larger than the limit of the server, cut on the way, no room to write
 * it) is refused with a message: nothing is saved, and the file the record has stays, in the record and in the storage.
 * On the form of a record (new, edited, one file, several files, the frame of the kanban), in the rows of a child table,
 * on a public form with and without the confirm page, and for the attachments of a record.
 */
class FileNotReceivedTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->login();
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    protected function login(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function table(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        return $table;
    }

    /** A file as PHP gives it when it did not arrive: no temporary file, and why. */
    protected function broken(string $name = 'large.txt', int $error = UPLOAD_ERR_INI_SIZE): UploadedFile
    {
        return new UploadedFile('', $name, 'application/octet-stream', $error, true);
    }

    protected function good(string $name = 'small.txt'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, 'the file');
    }

    protected function maxId(CustomTable $table): int
    {
        return intval($table->getValueModel()->query()->withoutGlobalScopes()->max('id'));
    }

    protected function record(CustomTable $table, int $id): CustomValue
    {
        System::clearRequestSession();
        $record = $table->getValueModel()->query()->withoutGlobalScopes()->find($id);
        $this->assertInstanceOf(CustomValue::class, $record);
        return $record;
    }

    /**
     * @param mixed $path
     */
    protected function assertStored($path, string $message = ''): void
    {
        $this->assertIsString($path, $message);
        $file = ExmentFile::getData($path);
        $this->assertInstanceOf(ExmentFile::class, $file, $message);
        $this->assertTrue(\Storage::disk(config('admin.upload.disk'))->exists($file->path), "$message: the file is in the storage");
    }

    protected function text(string $name): string
    {
        return \Exceedone\Exment\Validator\FileReceivedRule::text($name);
    }

    protected function assertRefused(string $column, CustomTable $table): void
    {
        $errors = session('errors');
        $this->assertNotNull($errors, 'the form is refused');
        $label = CustomColumn::getEloquent($column, $table)->column_view_name ?? '';
        // Laravel 13 keeps the errors as an array
        $this->assertContains($this->text($label), is_array($errors) ? array_flatten($errors) : $errors->all());
        session()->forget('errors');
    }

    /**
     * A record with a file in "file" and one in "file_multiple", saved with the form.
     */
    protected function recordWithFiles(): CustomValue
    {
        $before = $this->maxId($this->table());
        $this->post(admin_urls('data', $this->table()->table_name), [
            '_token' => 'test',
            'value' => ['textarea' => 'before', 'file' => $this->good(), 'file_multiple' => [$this->good('one.txt')]],
        ]);
        $id = $this->maxId($this->table());
        $this->assertGreaterThan($before, $id, 'a file that arrives is saved');
        $record = $this->record($this->table(), $id);
        $this->assertStored($record->value['file']);
        $this->assertCount(1, $record->value['file_multiple']);
        return $record;
    }

    public function testTheFileOfARecordStaysWhenTheNewOneDoesNotArrive(): void
    {
        $record = $this->recordWithFiles();
        $file = $record->value['file'];

        // larger than the limit, only a part of it, no room to write it; in the page and in the frame of the kanban
        foreach ([[UPLOAD_ERR_INI_SIZE, ''], [UPLOAD_ERR_PARTIAL, ''], [UPLOAD_ERR_CANT_WRITE, ''], [UPLOAD_ERR_INI_SIZE, '?formframe=1']] as [$error, $query]) {
            System::clearRequestSession();
            $this->put(admin_urls('data', $this->table()->table_name, $record->id) . $query, [
                '_token' => 'test',
                'value' => ['textarea' => 'after', 'file' => $this->broken('large.txt', $error)],
            ]);
            $this->assertRefused('file', $this->table());
            $after = $this->record($this->table(), $record->id);
            $this->assertSame('before', $after->value['textarea'], "error $error: nothing is saved");
            $this->assertSame($file, $after->value['file']);
            $this->assertStored($file, "error $error");
        }

        // one that arrives takes its place
        System::clearRequestSession();
        $this->put(admin_urls('data', $this->table()->table_name, $record->id), [
            '_token' => 'test',
            'value' => ['textarea' => 'after', 'file' => $this->good('new.txt')],
        ]);
        $after = $this->record($this->table(), $record->id);
        $this->assertSame('after', $after->value['textarea']);
        $this->assertNotSame($file, $after->value['file']);
        $this->assertStored($after->value['file']);
    }

    public function testNothingChosenKeepsTheFile(): void
    {
        $record = $this->recordWithFiles();
        System::clearRequestSession();
        $this->put(admin_urls('data', $this->table()->table_name, $record->id), [
            '_token' => 'test',
            // an empty input (UPLOAD_ERR_NO_FILE) is not in the request of Laravel
            'value' => ['textarea' => 'after'],
        ]);

        $after = $this->record($this->table(), $record->id);
        $this->assertSame('after', $after->value['textarea']);
        $this->assertSame($record->value['file'], $after->value['file']);
        $this->assertStored($after->value['file']);
    }

    public function testANewRecordIsNotSavedWithoutItsFile(): void
    {
        $before = $this->maxId($this->table());
        $this->post(admin_urls('data', $this->table()->table_name), [
            '_token' => 'test',
            'value' => ['textarea' => 'new', 'file' => $this->broken()],
        ]);
        $this->assertRefused('file', $this->table());
        $this->assertSame($before, $this->maxId($this->table()));
    }

    public function testOneOfSeveralFilesThatDoesNotArrive(): void
    {
        $record = $this->recordWithFiles();
        System::clearRequestSession();
        $this->put(admin_urls('data', $this->table()->table_name, $record->id), [
            '_token' => 'test',
            'value' => ['textarea' => 'after', 'file_multiple' => [$this->good('two.txt'), $this->broken()]],
        ]);
        $this->assertRefused('file_multiple', $this->table());
        $after = $this->record($this->table(), $record->id);
        $this->assertSame('before', $after->value['textarea']);
        $this->assertSame($record->value['file_multiple'], $after->value['file_multiple']);
        $this->assertStored($after->value['file_multiple'][0]);
    }

    public function testARowOfAChildTable(): void
    {
        $parentTable = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $childTable = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $this->assertNotNull($parentTable);
        $this->assertNotNull($childTable);
        $relation = CustomRelation::getRelationByParentChild($parentTable, $childTable, RelationType::ONE_TO_MANY, true);
        $this->assertNotNull($relation);
        $this->showFileOfRows($parentTable->getPriorityForm(), $childTable);
        $rows = $relation->getRelationName();

        $before = $this->maxId($childTable);
        $this->post(admin_urls('data', $parentTable->table_name), [
            '_token' => 'test',
            'value' => ['text' => 'parent'],
            $rows => ['new_1' => ['value' => ['text' => 'row', 'file' => $this->good()], '_remove_' => 0]],
        ]);
        $id = $this->maxId($childTable);
        $this->assertGreaterThan($before, $id);
        $row = $this->record($childTable, $id);
        $this->assertStored($row->value['file']);

        // the file of the row, and that of a new row
        foreach ([$id => ['id' => $id], 'new_1' => []] as $key => $keys) {
            System::clearRequestSession();
            $this->put(admin_urls('data', $parentTable->table_name, $row->parent_id), [
                '_token' => 'test',
                'value' => ['text' => 'parent edited'],
                $rows => [$key => $keys + ['value' => ['text' => 'row edited', 'file' => $this->broken()], '_remove_' => 0]],
            ]);
            $this->assertRefused('file', $childTable);
            $this->assertSame('parent', $this->record($parentTable, intval($row->parent_id))->value['text']);
            $after = $this->record($childTable, $id);
            $this->assertSame('row', $after->value['text']);
            $this->assertSame($row->value['file'], $after->value['file']);
            $this->assertStored($after->value['file']);
            $this->assertSame($id, $this->maxId($childTable), 'no row is added');
        }
    }

    /** What was typed comes back without files: the form shows the ones the record and its rows have. */
    public function testTheStoredFilesAreShownAfterARefusedSave(): void
    {
        $record = $this->recordWithFiles();
        $edit = admin_urls('data', $this->table()->table_name, $record->id, 'edit');
        System::clearRequestSession();
        $this->from($edit)->put(admin_urls('data', $this->table()->table_name, $record->id), [
            '_token' => 'test',
            'value' => ['textarea' => 'typed', 'file' => $this->broken(), 'file_multiple' => [$this->good('two.txt')]],
        ])->assertRedirect($edit);
        System::clearRequestSession();
        $html = strval($this->get($edit)->assertOk()->getContent());
        $this->assertStringContainsString('typed', $html);
        foreach (['small.txt', 'one.txt'] as $name) {
            $this->assertStringContainsString('"caption":"' . $name . '"', $html);
        }
        $this->assertStringNotContainsString('two.txt', $html);
    }

    public function testTheStoredFilesOfTheRowsAreShownAfterARefusedSave(): void
    {
        $parentTable = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $childTable = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $this->assertNotNull($parentTable);
        $this->assertNotNull($childTable);
        $relation = CustomRelation::getRelationByParentChild($parentTable, $childTable, RelationType::ONE_TO_MANY, true);
        $this->assertNotNull($relation);
        $form = $parentTable->getPriorityForm();
        $this->showFileOfRows($form, $childTable);
        $rows = $relation->getRelationName();
        $ids = [];
        foreach (['mine.txt', 'other.txt'] as $name) {
            System::clearRequestSession();
            $this->post(admin_urls('data', $parentTable->table_name), [
                '_token' => 'test',
                'value' => ['text' => 'parent'],
                $rows => ['new_1' => ['value' => ['text' => 'row', 'file' => $this->good($name)], '_remove_' => 0]],
            ]);
            $ids[] = $this->maxId($childTable);
        }
        [$mine, $other] = $ids;
        $parent = $this->record($childTable, $mine)->parent_id;
        $edit = admin_urls('data', $parentTable->table_name, $parent, 'edit');

        // each row a box, and the rows of a table
        foreach (['0', '1'] as $type) {
            $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_target_table_id', $childTable->id)->firstOrFail();
            $block->setOption('hasmany_type', $type);
            $block->save();
            System::clearCache();
            System::clearRequestSession();
            $this->from($edit)->put(admin_urls('data', $parentTable->table_name, $parent), [
                '_token' => 'test',
                'value' => ['text' => 'parent'],
                $rows => [
                    $mine => ['id' => $mine, 'value' => ['text' => 'typed'], '_remove_' => 0],
                    // the row of another record
                    $other => ['id' => $other, 'value' => ['text' => 'typed'], '_remove_' => 0],
                    'new_1' => ['value' => ['text' => 'new', 'file' => $this->broken()], '_remove_' => 0],
                ],
            ])->assertRedirect($edit);
            System::clearRequestSession();
            $html = strval($this->get($edit)->assertOk()->getContent());
            $this->assertStringContainsString('typed', $html);
            $this->assertSame(1, substr_count($html, 'data-initial-caption="mine.txt"'), "type $type: in its row, not in the new one");
            $this->assertStringNotContainsString('other.txt', $html);
        }
    }

    protected function showFileOfRows(CustomForm $form, CustomTable $childTable): void
    {
        $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', FormBlockType::ONE_TO_MANY)
            ->where('form_block_target_table_id', $childTable->id)->first();
        if (!isset($block)) {
            $block = CustomFormBlock::create(['custom_form_id' => $form->id, 'form_block_view_name' => 'rows', 'form_block_type' => FormBlockType::ONE_TO_MANY,
                'form_block_target_table_id' => $childTable->id, 'available' => 1]);
        }
        \DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        foreach (['text', 'file'] as $order => $name) {
            $column = CustomColumn::getEloquent($name, $childTable);
            $this->assertNotNull($column);
            CustomFormColumn::firstOrCreate(
                ['custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN, 'form_column_target_id' => $column->id],
                ['row_no' => 1, 'column_no' => 1, 'order' => 100 + $order]
            );
        }
        System::clearRequestSession();
        System::clearCache();
    }

    public function testAPublicForm(): void
    {
        $form = CustomForm::getDefault($this->table());
        /** @var PublicForm|null $public */
        $public = PublicForm::query()->where('custom_form_id', $form->id)->where('active_flg', 1)->orderBy('id')->first();
        $this->assertInstanceOf(PublicForm::class, $public);
        foreach (['1' => 'confirm', '0' => 'create'] as $confirm => $to) {
            $public->setOption('use_confirm', strval($confirm));
            $public->save();
            \Auth::guard('admin')->logout();
            // what a confirm page keeps
            session()->flush();
            System::clearCache();
            System::clearRequestSession();
            $before = $this->maxId($this->table());

            $this->post($public->getUrl($to), ['_token' => 'test', 'value' => ['textarea' => 'sent', 'file' => $this->broken()]]);

            $this->assertRefused('file', $this->table());
            $this->assertSame($before, $this->maxId($this->table()), $to);

            System::clearRequestSession();
            $response = $this->post($public->getUrl($to), ['_token' => 'test', 'value' => ['textarea' => 'sent', 'file' => $this->good()]]);
            $response->assertOk();
            $this->assertSame($to === 'create', $this->maxId($this->table()) > $before, "$to: a file that arrives is taken");
        }
    }

    public function testAnAttachmentOfARecord(): void
    {
        $record = $this->recordWithFiles();
        $count = function () use ($record): int {
            return \DB::table('files')->where('parent_id', $record->id)->where('parent_type', $this->table()->table_name)->count();
        };
        $before = $count();
        $url = admin_urls('data', $this->table()->table_name, $record->id, 'fileupload');

        System::clearRequestSession();
        $this->post($url, ['file_data' => [$this->good('a.txt'), $this->broken('b.txt')]], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertJson(['result' => false, 'message' => $this->text('b.txt')]);
        $this->assertSame($before, $count(), 'none of them is saved');

        System::clearRequestSession();
        $this->post($url, ['file_data' => $this->good('a.txt')], ['X-Requested-With' => 'XMLHttpRequest'])->assertJson(['result' => true]);
        $this->assertSame($before + 1, $count());
    }
}
