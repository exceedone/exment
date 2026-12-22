<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\EditConflict;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Form\Field;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * A file deleted with its button on the edit page saves the record at once. The page then has the
 * version of the record after it, so its own deletion does not stop its save as a change of another
 * person; a save of another person still does, before the deletion or after it (EditConflict).
 */
class EditConflictFileDeleteTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<int, string> the files a test put on the disk */
    protected array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::data_optimistic_lock(true);
        System::clearCache();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    protected function tearDown(): void
    {
        Storage::disk(config('admin.upload.disk'))->delete($this->paths);
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    protected function login(string $id): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail($id), 'admin');
    }

    protected function table(string $name = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    /**
     * A record with a file in each of the columns.
     *
     * @param array<int, string> $columns
     * @return array{0: CustomValue, 1: array<string, ExmentFile>} the record, the files by the name of the column
     */
    protected function recordWithFiles(CustomTable $table, array $columns, ?CustomValue $parent = null, int $each = 1): array
    {
        $record = $table->getValueModel();
        if (isset($parent)) {
            $record->setAttribute('parent_id', $parent->id);
            $record->setAttribute('parent_type', $parent->custom_table->table_name);
        }
        $record->setValue('text', 'before')->save();
        $files = [];
        foreach ($columns as $name) {
            $column = CustomColumn::getEloquent($name, $table);
            $this->assertInstanceOf(CustomColumn::class, $column);
            $paths = [];
            for ($i = 0; $i < $each; $i++) {
                $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, "body $name $i", $table->table_name, "$name$i.txt");
                $file->saveCustomValueAndColumn($record->id, $column, $table, !$column->isMultipleEnabled());
                $this->paths[] = $paths[] = strval($file->path);
                $files[$each === 1 ? $name : "$name$i"] = $file;
            }
            $record->setValue($name, $column->isMultipleEnabled() ? $paths : $paths[0]);
        }
        $record->save();
        return [$this->reload($table, intval($record->id)), $files];
    }

    protected function reload(CustomTable $table, int $id): CustomValue
    {
        System::clearRequestSession();
        $record = $table->getValueModel()->query()->find($id);
        $this->assertInstanceOf(CustomValue::class, $record);
        return $record;
    }

    /**
     * What the edit page of a record has in its hidden fields.
     *
     * @return array<string, string>
     */
    protected function open(CustomTable $table, int $id): array
    {
        System::clearRequestSession();
        $html = strval($this->get(admin_url("data/{$table->table_name}/$id/edit"))->assertOk()->getContent());
        $page = [];
        foreach ([EditConflict::FIELD, EditConflict::CHILDREN_FIELD] as $field) {
            $this->assertSame(1, preg_match('#name="' . $field . '" value="([^"]+)"#', $html, $match), "the edit page has $field");
            $page[$field] = strval($match[1] ?? '');
        }
        return $page;
    }

    /**
     * The button of a file pressed on the page: the page sends its version, and takes the new one.
     *
     * @param array<string, string> $page
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function deleteFile(array &$page, CustomTable $table, int $id, string $column, ExmentFile $file, ?string $pageUrl = null)
    {
        System::clearRequestSession();
        $response = $this->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'referer' => $pageUrl ?? admin_url("data/{$table->table_name}/$id/edit"),
            EditConflict::HEADER => $page[EditConflict::FIELD],
            EditConflict::CHILDREN_HEADER => $page[EditConflict::CHILDREN_FIELD],
        ])->put(admin_url("data/{$table->table_name}/$id/filedelete"), [Field::FILE_DELETE_FLAG => $column, 'key' => $file->uuid]);
        $this->flushHeaders();
        $page[EditConflict::FIELD] = strval($response->json('updateValue.' . EditConflict::FIELD) ?? $page[EditConflict::FIELD]);
        return $response;
    }

    /**
     * Save the page.
     *
     * @param array<string, string> $page
     */
    protected function save(array $page, CustomTable $table, int $id, string $text): void
    {
        System::clearRequestSession();
        $this->put(admin_url("data/{$table->table_name}/$id"), $page + ['value' => ['text' => $text]])->assertStatus(302);
    }

    protected function saveByAnother(CustomTable $table, int $id, string $text): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->reload($table, $id)->setValue('text', $text)->save();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    public function testAFileDeletedOnThePageDoesNotStopItsSave(): void
    {
        $table = $this->table();
        [$record, $files] = $this->recordWithFiles($table, ['file']);
        $id = intval($record->id);
        $page = $this->open($table, $id);
        $opened = $page[EditConflict::FIELD];

        $this->deleteFile($page, $table, $id, 'file', $files['file'])->assertOk()->assertJson(['result' => true]);
        $this->assertNotSame($opened, $page[EditConflict::FIELD], 'the page has the version after the deletion');
        $this->assertSame($this->open($table, $id), $page, 'the one of a page opened now');

        $this->save($page, $table, $id, 'saved');
        $this->assertNull(EditConflict::toldFor($table->table_name, $id));
        $value = (array)$this->reload($table, $id)->value;
        $this->assertSame('saved', $value['text'] ?? null);
        $this->assertArrayNotHasKey('file', $value);
        $this->assertFalse(ExmentFile::where('uuid', $files['file']->uuid)->exists());
    }

    public function testTwoFilesDeletedInARow(): void
    {
        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        [$record, $files] = $this->recordWithFiles($table, ['file_multiple'], null, 3);
        $id = intval($record->id);
        $page = $this->open($table, $id);

        $this->deleteFile($page, $table, $id, 'file_multiple', $files['file_multiple0'])->assertOk();
        $this->deleteFile($page, $table, $id, 'file_multiple', $files['file_multiple2'])->assertOk();
        $this->save($page, $table, $id, 'saved');

        $value = (array)$this->reload($table, $id)->value;
        $this->assertSame('saved', $value['text'] ?? null);
        $this->assertSame([$files['file_multiple1']->path], array_values((array)($value['file_multiple'] ?? null)), 'the other file stays');
    }

    public function testASaveOfAnotherPersonBeforeTheDeletionIsTold(): void
    {
        $table = $this->table();
        [$record, $files] = $this->recordWithFiles($table, ['file']);
        $id = intval($record->id);
        $page = $this->open($table, $id);
        $opened = $page[EditConflict::FIELD];
        $this->saveByAnother($table, $id, 'saved by user1');

        // nothing is deleted, the page is told and keeps its version
        $this->deleteFile($page, $table, $id, 'file', $files['file'])->assertStatus(400)
            ->assertJson(['result' => false, 'error' => exmtrans('custom_value.help.lock_error')]);
        $this->assertSame($opened, $page[EditConflict::FIELD]);
        $this->assertTrue(ExmentFile::where('uuid', $files['file']->uuid)->exists());
        $this->assertTrue(Storage::disk(config('admin.upload.disk'))->exists($files['file']->path));

        // the save too, with the name of the other person and what was changed
        $this->save($page, $table, $id, 'typed by admin');
        $this->assertSame('saved by user1', $this->reload($table, $id)->value['text'] ?? null);
        $told = EditConflict::toldFor($table->table_name, $id);
        $this->assertNotNull($told);
        $this->assertSame(['text'], array_column($told['conflict']['columns'], 'column'));
        // the page drawn again has not the files chosen: the box says so on a table with a file column
        $this->assertStringContainsString(esc_html(exmtrans('custom_value.conflict.kept_files')), EditConflict::boxHtml($told, ''));
        $told['table'] = SystemTableName::COMMENT;
        $this->assertStringNotContainsString(esc_html(exmtrans('custom_value.conflict.kept_files')), EditConflict::boxHtml($told, ''));
    }

    public function testASaveOfAnotherPersonAfterTheDeletionIsTold(): void
    {
        $table = $this->table();
        [$record, $files] = $this->recordWithFiles($table, ['file']);
        $id = intval($record->id);
        $page = $this->open($table, $id);

        $this->deleteFile($page, $table, $id, 'file', $files['file'])->assertOk();
        $this->saveByAnother($table, $id, 'saved by user1');
        $this->save($page, $table, $id, 'typed by admin');

        $this->assertSame('saved by user1', $this->reload($table, $id)->value['text'] ?? null);
        $this->assertNotNull(EditConflict::toldFor($table->table_name, $id));
    }

    public function testAFileOfAChildRowDeletedOnThePageOfTheParent(): void
    {
        $parentTable = $this->table(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $childTable = $this->table(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        // the form of the page shows the child table
        $block = CustomFormBlock::query()->firstOrCreate([
            'custom_form_id' => $parentTable->getPriorityForm()->id,
            'form_block_type' => FormBlockType::ONE_TO_MANY,
            'form_block_target_table_id' => $childTable->id,
        ], ['form_block_view_name' => 'child rows', 'available' => 1]);
        DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        System::clearCache();

        [$parent] = $this->recordWithFiles($parentTable, []);
        [$child, $files] = $this->recordWithFiles($childTable, ['file'], $parent);
        $id = intval($parent->id);
        $pageUrl = admin_url("data/{$parentTable->table_name}/$id/edit");
        $page = $this->open($parentTable, $id);
        $this->assertContains(intval($childTable->id), (array)EditConflict::childTableIdsFrom($page[EditConflict::CHILDREN_FIELD]), 'the form shows the child table');
        // a later second: the version has the updated time of the child rows
        $this->travel(5)->seconds();

        $this->deleteFile($page, $childTable, intval($child->id), 'file', $files['file'], $pageUrl)->assertOk();
        $this->assertSame($this->open($parentTable, $id), $page, 'the version of the parent');
        $this->save($page, $parentTable, $id, 'saved');
        $this->assertSame('saved', $this->reload($parentTable, $id)->value['text'] ?? null);

        // the row changed by another person since: told
        $this->travel(5)->seconds();
        $this->saveByAnother($childTable, intval($child->id), 'saved by user1');
        $this->save($page, $parentTable, $id, 'typed by admin');
        $this->assertSame('saved', $this->reload($parentTable, $id)->value['text'] ?? null);
    }

    public function testAPageWithoutAVersionDeletesAsBefore(): void
    {
        $table = $this->table();
        [$record, $files] = $this->recordWithFiles($table, ['file']);
        $id = intval($record->id);
        $page = [EditConflict::FIELD => '', EditConflict::CHILDREN_FIELD => ''];
        $response = $this->deleteFile($page, $table, $id, 'file', $files['file'])->assertOk();
        $this->assertSame(['updated_at'], array_keys((array)$response->json('updateValue')));
    }
}
