<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Form\Field;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The trash button of a stored file on the edit page, after another person saved the record: nothing is deleted and the page
 * is told. Before, the answer brought the time of the other person's save into the page, and the next save of the page went over that
 * change without a word (DefaultShow::filedelete, file-required.js).
 */
class FileDeleteOtherChangeTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<int, string> the files a test put on the disk */
    protected array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function tearDown(): void
    {
        Storage::disk(config('admin.upload.disk'))->delete($this->paths);
        System::clearRequestSession();
        parent::tearDown();
    }

    private function table(string $name): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    /** @return array{0: int, 1: ExmentFile} the id of a record saved at 10:00:00 and its file */
    private function record(CustomTable $table, ?CustomValue $parent = null): array
    {
        $record = $table->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $record);
        if (isset($parent)) {
            $record->setAttribute('parent_id', $parent->id);
            $record->setAttribute('parent_type', $parent->custom_table->table_name);
        }
        $record->setValue('text', 'before')->save();
        $id = intval($record->id);
        $column = CustomColumn::getEloquent('file', $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'body', $table->table_name, 'a.txt');
        $file->saveCustomValueAndColumn($id, $column, $table);
        $this->paths[] = strval($file->path);
        $record->setValue('file', $file->path)->save();
        $this->savedAt($table, $id, '10:00:00');
        return [$id, $file];
    }

    private function savedAt(CustomTable $table, int $id, string $time): void
    {
        DB::table(getDBTableName($table))->where('id', $id)->update(['updated_at' => '2026-01-05 ' . $time]);
        System::clearRequestSession();
    }

    private function reload(CustomTable $table, int $id): CustomValue
    {
        System::clearRequestSession();
        $record = $table->getValueModel()->query()->find($id);
        $this->assertInstanceOf(CustomValue::class, $record);
        return $record;
    }

    /**
     * @param string|null $opened the updated time the page has; null: a page that sends none
     * @param string|null $form the address of the form; null: the one of the record of the file
     * @param string|null $page the address of the page; null: the browser tells none
     * @return array<string, mixed> the answer
     */
    private function press(CustomTable $table, int $id, ExmentFile $file, ?string $opened, ?string $form = null, ?string $page = null): array
    {
        System::clearRequestSession();
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        if (isset($page)) {
            $headers['referer'] = $page;
        }
        if (isset($opened)) {
            $headers['X-Exment-Updated-At'] = $opened;
            $headers['X-Exment-Form-Action'] = $form ?? admin_url("data/{$table->table_name}/$id");
        }
        $answer = $this->withHeaders($headers)->put(admin_url("data/{$table->table_name}/$id/filedelete"), [Field::FILE_DELETE_FLAG => 'file', 'key' => $file->uuid]);
        $this->flushHeaders();
        $this->assertContains($answer->getStatusCode(), [200, 400]);
        return (array)$answer->json();
    }

    public function testNothingIsDeletedWhenAnotherPersonSavedSince(): void
    {
        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        [$id, $file] = $this->record($table);
        $this->savedAt($table, $id, '10:00:01');

        $answer = $this->press($table, $id, $file, '2026-01-05 10:00:00');
        $this->assertFalse($answer['result']);
        $this->assertSame(exmtrans('custom_value.help.lock_error'), $answer['error'] ?? null);
        $this->assertEmpty($answer['updateValue'] ?? null, 'the page keeps the time it has: its save is stopped too');
        $this->assertNotEmpty($this->reload($table, $id)->value['file'] ?? null);
        $this->assertTrue(ExmentFile::query()->where('uuid', $file->uuid)->exists());

        // the page opened again
        $this->assertTrue($this->press($table, $id, $file, '2026-01-05 10:00:01')['result']);
        $this->assertEmpty($this->reload($table, $id)->value['file'] ?? null);
    }

    public function testThePageOfTheRecordAsItIsDeletesAndGetsTheNewTime(): void
    {
        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        [$id, $file] = $this->record($table);
        $answer = $this->press($table, $id, $file, '2026-01-05 10:00:00');
        $this->assertTrue($answer['result']);
        $record = $this->reload($table, $id);
        $this->assertEmpty($record->value['file'] ?? null);
        $this->assertSame($record->updated_at->format('Y-m-d H:i:s'), $answer['updateValue']['updated_at']);
        $this->assertNotSame('2026-01-05 10:00:00', $answer['updateValue']['updated_at']);
    }

    /** the script of an older version still in the browser, and a header that is no time: as before */
    public function testAPageThatSendsNoTimeDeletesAsBefore(): void
    {
        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        foreach ([null, '', 'x'] as $opened) {
            [$id, $file] = $this->record($table);
            $this->assertTrue($this->press($table, $id, $file, $opened)['result']);
            $this->assertEmpty($this->reload($table, $id)->value['file'] ?? null);
        }
    }

    /** @return array<string, array{0: string|null}> the page a form is on, which is not asked: an edit page, a window over another page, not told */
    public static function pages(): array
    {
        return ['the edit page of the parent' => ['data/{parent}/{id}/edit'], 'a window over the kanban of the parent' => ['data/{parent}?view=abc'], 'a window over a dashboard' => ['dashboard'], 'a browser that tells none' => [null]];
    }

    /** a file of a row in the form of the parent: the form has the time of the parent, and its save compares that one */
    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function testAFileOfAChildRowInTheFormOfTheParent(?string $page): void
    {
        $parentTable = $this->table(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $childTable = $this->table(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        [$parentId] = $this->record($parentTable);
        [$id, $file] = $this->record($childTable, $this->reload($parentTable, $parentId));
        $page = isset($page) ? admin_url(str_replace(['{parent}', '{id}'], [$parentTable->table_name, strval($parentId)], $page)) : null;
        $form = admin_url("data/{$parentTable->table_name}/$parentId");

        // both were saved in one second: the parent has another time now
        $this->savedAt($parentTable, $parentId, '10:00:05');
        $this->assertFalse($this->press($childTable, $id, $file, '2026-01-05 10:00:00', $form, $page)['result']);
        $this->assertNotEmpty($this->reload($childTable, $id)->value['file'] ?? null);

        // the row was saved by another person, the parent was not: as the save of the page, which looks at the parent
        $this->savedAt($childTable, $id, '10:00:09');
        $answer = $this->press($childTable, $id, $file, '2026-01-05 10:00:05', $form, $page);
        $this->assertTrue($answer['result']);
        $this->assertSame('2026-01-05 10:00:05', $answer['updateValue']['updated_at'], 'the time of the parent');
        $this->assertEmpty($this->reload($childTable, $id)->value['file'] ?? null);
    }

    /** the form of the row itself, opened in a window over a page of the parent: the time of the row */
    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function testAFileOfAChildRowInItsOwnForm(?string $page): void
    {
        $parentTable = $this->table(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $childTable = $this->table(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        [$parentId] = $this->record($parentTable);
        [$id, $file] = $this->record($childTable, $this->reload($parentTable, $parentId));
        $page = isset($page) ? admin_url(str_replace(['{parent}', '{id}'], [$parentTable->table_name, strval($parentId)], $page)) : null;

        $this->savedAt($parentTable, $parentId, '10:00:05');
        $answer = $this->press($childTable, $id, $file, '2026-01-05 10:00:00', null, $page);
        $this->assertTrue($answer['result'], 'nobody saved the row');
        $this->assertSame($this->reload($childTable, $id)->updated_at->format('Y-m-d H:i:s'), $answer['updateValue']['updated_at'], 'the new time of the row');
        $this->assertNotSame('2026-01-05 10:00:05', $answer['updateValue']['updated_at']);
    }

    /** a form whose address names neither (a page of a plugin): the record that has the time, and refused when none has it */
    public function testAFormOfAnotherAddress(): void
    {
        $parentTable = $this->table(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $childTable = $this->table(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        [$parentId] = $this->record($parentTable);
        [$id, $file] = $this->record($childTable, $this->reload($parentTable, $parentId));
        $this->savedAt($parentTable, $parentId, '10:00:05');
        $this->assertFalse($this->press($childTable, $id, $file, '2026-01-05 09:00:00', admin_url('plugins/x'))['result']);
        $this->assertSame('2026-01-05 10:00:05', $this->press($childTable, $id, $file, '2026-01-05 10:00:05', admin_url('plugins/x'))['updateValue']['updated_at']);
    }
}
