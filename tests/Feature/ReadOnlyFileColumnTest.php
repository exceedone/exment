<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\RunsAfterCommit;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Form\Field;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The file of a column is taken out by its button only where the form in use lets the user change
 * the column. Everything a test writes is rolled back.
 */
class ReadOnlyFileColumnTest extends FeatureTestBase
{
    use DatabaseTransactions;
    use RunsAfterCommit;

    protected const PARENT = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
    protected const CHILD = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;

    /** @var array<int, string> */
    protected array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->runAfterCommit();
        $this->initAllTest();
        $this->login();
    }

    protected function tearDown(): void
    {
        Storage::disk(config('admin.upload.disk'))->delete($this->paths);
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    protected function login(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function table(string $name): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table);
        return $table;
    }

    /** Show the file column of the table so, in the form of its records or in the child rows of the form of the parent. */
    protected function showAs(string $type, string $table, bool $inParent = false, ?CustomForm $form = null): void
    {
        $form = $form ?? CustomForm::getDefault($this->table($inParent ? static::PARENT : $table));
        $blockType = $inParent ? FormBlockType::ONE_TO_MANY : FormBlockType::DEFAULT;
        $column = CustomColumn::getEloquent('file', $table);
        $this->assertNotNull($column);
        $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', $blockType)
            ->where('form_block_target_table_id', $column->custom_table_id)->first()
            ?? CustomFormBlock::create([
                'custom_form_id' => $form->id,
                'form_block_view_name' => 'block',
                'form_block_type' => $blockType,
                'form_block_target_table_id' => $column->custom_table_id,
                'available' => 1,
            ]);
        DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        $formColumn = CustomFormColumn::where('custom_form_block_id', $block->id)->where('form_column_type', FormColumnType::COLUMN)
            ->where('form_column_target_id', $column->id)->first();
        if (!isset($formColumn)) {
            $formColumn = new CustomFormColumn();
            $formColumn->custom_form_block_id = $block->id;
            $formColumn->form_column_type = FormColumnType::COLUMN;
            $formColumn->form_column_target_id = $column->id;
            $formColumn->row_no = 1;
            $formColumn->column_no = 1;
            $formColumn->order = 100;
        }
        $formColumn->options = array_merge($formColumn->options ?? [], [
            'field_showing_type' => $type,
            'read_only' => $type === 'read_only' ? '1' : '0',
            'view_only' => $type === 'view_only' ? '1' : '0',
        ]);
        $formColumn->save();
        System::clearRequestSession();
        System::clearCache();
    }

    protected function record(?CustomValue $parent = null): CustomValue
    {
        $table = $this->table(isset($parent) ? static::CHILD : static::PARENT);
        $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'a file', $table->table_name, 'file.txt');
        $this->paths[] = $file->path;
        $value = $table->getValueModel();
        if (isset($parent)) {
            $value->parent_id = $parent->id;
            $value->parent_type = static::PARENT;
        }
        $value->setValue(['text' => 'text', 'file' => $file->path])->save();
        $file->saveCustomValue($value->id, CustomColumn::getEloquent('file', $table), $table);
        System::clearRequestSession();
        return $value;
    }

    protected function path(CustomValue $value): ?string
    {
        System::clearRequestSession();
        return array_get($value->custom_table->getValueModel()->query()->withoutGlobalScopes()->findOrFail($value->id)->value, 'file');
    }

    /**
     * @param array<string, string> $more
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function filedelete(CustomValue $value, array $more = [], ?string $key = null): TestResponse
    {
        $key = $key ?? ExmentFile::getData($this->path($value))?->uuid;
        $this->login();
        return $this->put(admin_url('data/' . $value->custom_table->table_name . '/' . $value->id . '/filedelete'), array_merge([
            Field::FILE_DELETE_FLAG => 'file',
            'key' => $key,
        ], $more));
    }

    protected function assertRefused(CustomValue $value): void
    {
        $path = $this->path($value);
        $this->assertNotNull($path);
        $this->filedelete($value)->assertStatus(403);
        $this->assertSame($path, $this->path($value));
        $this->assertTrue(Storage::disk(config('admin.upload.disk'))->exists($path));
        $this->assertNotNull(ExmentFile::getData($path));
    }

    protected function assertDeleted(CustomValue $value): void
    {
        $path = $this->path($value);
        $this->assertNotNull($path);
        $this->filedelete($value)->assertOk()->assertJson(['result' => true]);
        $this->assertNull($this->path($value));
        $this->assertFalse(Storage::disk(config('admin.upload.disk'))->exists($path));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function kept(): array
    {
        return ['read-only' => ['read_only'], 'view only' => ['view_only']];
    }

    #[DataProvider('kept')]
    public function testAColumnTheFormKeepsIsNotEmptied(string $type): void
    {
        $this->showAs($type, static::PARENT);
        $this->assertRefused($this->record());
    }

    public function testAColumnTheFormLetsChangeIsEmptied(): void
    {
        $this->showAs('default', static::PARENT);
        $this->assertDeleted($this->record());
    }

    public function testTheButtonIsShownOnlyWhereTheColumnMayBeChanged(): void
    {
        $value = $this->record();
        $page = function () use ($value) {
            System::clearRequestSession();
            $this->login();
            return strval($this->get(admin_url('data/' . static::PARENT . '/' . $value->id . '/edit'))->assertOk()->getContent());
        };

        $this->showAs('default', static::PARENT);
        $this->assertStringNotContainsString('"initialPreviewShowDelete":false', $page());

        $this->showAs('read_only', static::PARENT);
        $this->assertStringContainsString('"initialPreviewShowDelete":false', $page());
    }

    public function testAChildRowFollowsTheFormOfItsParentToo(): void
    {
        $this->showAs('read_only', static::CHILD);
        $this->showAs('read_only', static::CHILD, true);
        $child = $this->record($this->record());
        $this->assertRefused($child);

        // edited in the rows of the form of the parent
        $this->showAs('default', static::CHILD, true);
        $this->assertDeleted($child);
    }

    public function testTheFormOfThePageCounts(): void
    {
        $this->showAs('read_only', static::PARENT);
        $other = new CustomForm();
        $other->custom_table_id = $this->table(static::PARENT)->id;
        $other->form_view_name = 'another form';
        $other->default_flg = false;
        $other->save();
        $this->showAs('default', static::PARENT, false, $other);
        $value = $this->record();

        // the page of that form: its address names it
        $this->login();
        $page = strval($this->get(admin_url('data/' . static::PARENT . '/' . $value->id . '/edit?formid=' . $other->suuid))->assertOk()->getContent());
        $this->assertStringContainsString('filedelete?formid=' . $other->suuid, stripslashes($page));

        $this->filedelete($value, ['formid' => $other->suuid])->assertOk();
        $this->assertNull($this->path($value));
    }

    /** both hold: another person saved the record since, and the form keeps the column. The right is asked first. */
    public function testAColumnTheFormKeepsIsRefusedOnAnOldPageToo(): void
    {
        $value = $this->record();
        $name = getDBTableName($this->table(static::PARENT));
        DB::table($name)->where('id', $value->id)->update(['updated_at' => '2026-01-05 10:00:01']);
        $path = strval($this->path($value));
        $press = function (string $opened) use ($value) {
            $answer = $this->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                'X-Exment-Updated-At' => $opened,
                'X-Exment-Form-Action' => admin_url('data/' . static::PARENT . '/' . $value->id),
            ])->filedelete($value);
            $this->flushHeaders();
            return $answer;
        };
        $kept = function () use ($value, $path, $name) {
            $this->assertSame($path, $this->path($value));
            $this->assertTrue(Storage::disk(config('admin.upload.disk'))->exists($path));
            $this->assertNotNull(ExmentFile::getData($path));
            $this->assertStringStartsWith('2026-01-05 10:00:01', strval(DB::table($name)->where('id', $value->id)->value('updated_at')));
        };

        $this->showAs('read_only', static::PARENT);
        $press('2026-01-05 10:00:00')->assertStatus(403);
        $kept();
        // the page as the record is: the right alone refuses
        $press('2026-01-05 10:00:01')->assertStatus(403);
        $kept();

        // the form lets the column change: the old page alone refuses
        $this->showAs('default', static::PARENT);
        $this->assertSame(exmtrans('custom_value.help.lock_error'), $press('2026-01-05 10:00:00')->assertJson(['result' => false])->json('error'));
        $kept();

        $press('2026-01-05 10:00:01')->assertOk()->assertJson(['result' => true]);
        $this->assertNull($this->path($value));
    }

    public function testOnlyTheFileOfTheColumnGoes(): void
    {
        $this->showAs('default', static::PARENT);
        $value = $this->record();
        $other = $this->record();
        $path = strval($this->path($value));
        $otherPath = strval($this->path($other));

        $this->filedelete($value, [], ExmentFile::getData($otherPath)?->uuid);

        $this->assertSame($path, $this->path($value));
        $this->assertSame($otherPath, $this->path($other));
        $this->assertNotNull(ExmentFile::getData($otherPath));
        $this->assertTrue(Storage::disk(config('admin.upload.disk'))->exists($otherPath));
    }
}
