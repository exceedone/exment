<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The rows of a child table (1:n) in a form: a read-only column keeps the value and the files the
 * row has, whatever is sent for it. Every request changes another column of the row too
 * (index_text), and that change has to be saved.
 */
class FormReadOnlyChildRowsSentTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var CustomTable */
    protected $parent;
    /** @var CustomTable */
    protected $child;
    /** @var array<int, string> the files on the disk before the test */
    protected $filesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $this->assertInstanceOf(CustomTable::class, $parent);
        $this->assertInstanceOf(CustomTable::class, $child);
        $this->parent = $parent;
        $this->child = $child;
        $this->filesBefore = $this->disk()->allFiles($child->table_name);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        // the disk is not rolled back
        $this->disk()->delete(array_values(array_diff($this->disk()->allFiles($this->child->table_name), $this->filesBefore)));
        System::clearCache();
        parent::tearDown();
    }

    protected function disk(): Filesystem
    {
        return Storage::disk(config('admin.upload.disk'));
    }

    protected function column(string $name): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $this->child);
        $this->assertInstanceOf(CustomColumn::class, $column);
        return $column;
    }

    /**
     * The block of the child table: text and index_text, and the read-only columns.
     *
     * @param array<int, string> $readOnly
     * @param array<string, mixed> $more options of the read-only columns
     */
    protected function form(array $readOnly, array $more = [], string $type = 'read_only'): void
    {
        $form = CustomForm::getDefault($this->parent);
        $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_target_table_id', $this->child->id)->first()
            ?? CustomFormBlock::create([
                'custom_form_id' => $form->id,
                'form_block_type' => FormBlockType::ONE_TO_MANY,
                'form_block_target_table_id' => $this->child->id,
                'available' => 1,
            ]);
        \DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        CustomFormColumn::where('custom_form_block_id', $block->id)->delete();
        foreach (array_unique(array_merge(['text', 'index_text'], $readOnly)) as $name) {
            $options = ['field_showing_type' => 'default', 'read_only' => '0'];
            if (in_array($name, $readOnly)) {
                $options = array_merge(['field_showing_type' => $type, 'read_only' => $type === 'read_only' ? '1' : '0'], $more);
            }
            CustomFormColumn::create([
                'custom_form_block_id' => $block->id,
                'form_column_type' => FormColumnType::COLUMN,
                'form_column_target_id' => $this->column($name)->id,
                'row_no' => 1,
                'column_no' => 1,
                'width' => 4,
                'options' => $options,
                'order' => 1,
            ]);
        }
        System::clearCache();
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function row(array $values, ?CustomValue $record = null): CustomValue
    {
        if (!isset($record)) {
            $record = $this->parent->getValueModel();
            $record->setValue(['text' => 'parent'])->save();
        }
        $row = $this->child->getValueModel();
        $row->parent_id = $record->id;
        $row->parent_type = $this->parent->table_name;
        $row->setValue(array_merge(['text' => 'row', 'index_text' => 'before'], $values))->save();
        $this->assertInstanceOf(CustomValue::class, $row);
        return $row;
    }

    /**
     * Files for a row, set to it.
     *
     * @return string|array<int, string> the value of the column
     */
    protected function files(CustomValue $row, int $count)
    {
        $paths = [];
        for ($i = 0; $i < $count; $i++) {
            $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'stored', $this->child->table_name, "stored{$i}.txt");
            $file->saveCustomValueAndColumn($row->id, $this->column('file'), $this->child, false);
            $paths[] = strval($file->path);
        }
        $value = $count === 1 ? $paths[0] : $paths;
        $row->setValue('file', $value)->save();
        return $value;
    }

    protected function severalFiles(): void
    {
        // not by the model: saving this option changes the table, which ends the transaction of the test
        \DB::table('custom_columns')->where('id', $this->column('file')->id)->update(['options->multiple_enabled' => '1']);
        System::clearRequestSession();
        System::clearCache();
    }

    protected function find(int $id): CustomValue
    {
        System::clearRequestSession();
        $row = $this->child->getValueModel()->query()->withoutGlobalScopes()->find($id);
        $this->assertInstanceOf(CustomValue::class, $row);
        return $row;
    }

    /**
     * Save the parent with one row.
     *
     * @param int|string $parentId
     * @param array<string, mixed> $row
     */
    protected function save($parentId, string $key, array $row): void
    {
        System::clearRequestSession();
        $response = $this->put(admin_url('data/' . $this->parent->table_name . '/' . $parentId), [
            'value' => ['text' => 'parent after'],
            CustomRelation::getRelationNameByTables($this->parent, $this->child) => [$key => $row],
        ]);
        $this->assertNull($response->exception ? get_class($response->exception) . ': ' . $response->exception->getMessage() : null);
        $this->assertSame(302, $response->getStatusCode());
        $response->assertSessionHasNoErrors();
    }

    /**
     * Save a row with another index_text and the values sent; the row saved.
     *
     * @param array<string, mixed> $sent
     */
    protected function edit(CustomValue $row, array $sent): CustomValue
    {
        $this->save($row->parent_id, strval($row->id), [
            'id' => strval($row->id),
            '_remove_' => '0',
            'value' => array_merge(['text' => 'row', 'index_text' => 'after'], $sent),
        ]);
        $saved = $this->find($row->id);
        $this->assertSame('after', array_get($saved->value, 'index_text'), 'the row is saved');
        return $saved;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function values(): array
    {
        return [
            'a text' => ['odd_even', 'stored', 'sent'],
            'a text, empty' => ['odd_even', 'stored', ''],
            'a date' => ['date', '2026-01-05', '2020-02-02'],
            'a yes/no' => ['multiples_of_3', 1, '0'],
            'a number' => ['integer', 5, '999'],
            'a user' => ['user', '1', '2'],
            'a user, empty' => ['user', '1', ''],
        ];
    }

    /**
     * @dataProvider values
     * @param mixed $stored
     * @param mixed $sent
     */
    public function testAReadOnlyColumnKeepsTheValueOfTheRow(string $name, $stored, $sent): void
    {
        $this->form([$name]);
        $row = $this->row([$name => $stored]);

        $saved = $this->edit($row, [$name => $sent]);
        $this->assertEquals($stored, array_get($saved->value, $name));

        // nothing sent for it
        $saved = $this->edit($row, []);
        $this->assertEquals($stored, array_get($saved->value, $name));
    }

    public function testAnEmptyReadOnlyColumnStaysEmpty(): void
    {
        $this->form(['odd_even']);

        $saved = $this->edit($this->row([]), ['odd_even' => 'sent']);

        $this->assertNull(array_get($saved->value, 'odd_even'));
    }

    public function testAColumnNotReadOnlyIsSavedAsSent(): void
    {
        $this->form(['odd_even'], [], 'default');

        $saved = $this->edit($this->row(['odd_even' => 'stored']), ['odd_even' => 'sent']);

        $this->assertSame('sent', array_get($saved->value, 'odd_even'));
    }

    public function testAColumnFilledByTheDataLinkageIsSavedAsSent(): void
    {
        $this->form(['odd_even'], ['changedata_target_column_id' => '1', 'changedata_column_id' => '1']);

        $saved = $this->edit($this->row(['odd_even' => 'stored']), ['odd_even' => 'sent']);

        $this->assertSame('sent', array_get($saved->value, 'odd_even'));
    }

    /**
     * @return array<string, array<int, int>>
     */
    public static function counts(): array
    {
        return ['one file' => [1], 'several files' => [2]];
    }

    /**
     * @dataProvider counts
     */
    public function testAReadOnlyFileKeepsTheFilesOfTheRow(int $count): void
    {
        if ($count > 1) {
            $this->severalFiles();
        }
        $this->form(['file']);
        $row = $this->row([]);
        $stored = $this->files($row, $count);
        $other = strval(ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'other', $this->child->table_name, 'other.txt')->path);
        $files = count($this->disk()->allFiles($this->child->table_name));

        $upload = UploadedFile::fake()->createWithContent('sent.txt', 'sent');
        foreach (['nothing' => [], 'null' => ['file' => null], 'an empty text' => ['file' => ''], 'a list of nothing' => ['file' => [null]],
            'a path' => ['file' => $count > 1 ? [$other] : $other], 'an upload' => ['file' => $count > 1 ? [$upload] : $upload]] as $what => $sent) {
            \DB::table(getDBTableName($this->child))->where('id', $row->id)->update(['value->index_text' => 'before']);
            $saved = $this->edit($row, $sent);
            $this->assertSame($stored, array_get($saved->value, 'file'), $what);
            foreach ((array)$stored as $path) {
                $this->assertTrue($this->disk()->exists($path), $what . ': the file is on the disk');
                $this->assertNotNull(ExmentFile::getData($path), $what . ': the file has its row');
            }
            $this->assertCount($files, $this->disk()->allFiles($this->child->table_name), $what . ': nothing sent is stored');
        }
    }

    public function testAReadOnlyCalcColumnIsWorkedOutOfTheRow(): void
    {
        $column = $this->column('currency');
        $column->setOption('calc_formula', '${value:integer} * 2');
        $column->save();
        $this->form(['currency']);
        $row = $this->row(['integer' => 5, 'currency' => 10]);

        foreach (['999', ''] as $sent) {
            \DB::table(getDBTableName($this->child))->where('id', $row->id)->update(['value->index_text' => 'before']);
            $this->assertEquals(10, array_get($this->edit($row, ['currency' => $sent])->value, 'currency'));
        }
    }

    public function testANewRowIsSaved(): void
    {
        $this->severalFiles();
        $this->form(['odd_even', 'file']);
        $row = $this->row(['odd_even' => 'stored']);

        // the read-only text of a new row is its default, not the one sent
        $this->save($row->parent_id, 'new_1', ['id' => '', '_remove_' => '0', 'value' => ['text' => 'new row', 'index_text' => 'after', 'odd_even' => 'sent', 'file' => [null]]]);

        $made = $this->child->getValueModel()->query()->withoutGlobalScopes()->where('parent_id', $row->parent_id)->where('id', '>', $row->id)->orderByDesc('id')->first();
        $this->assertInstanceOf(CustomValue::class, $made);
        $this->assertSame('after', array_get($made->value, 'index_text'));
        $this->assertEmpty(array_get($made->value, 'odd_even'));
        $this->assertEmpty(array_get($made->value, 'file'));
    }

    public function testTheValuesOfARowOfAnotherRecordAreNotTaken(): void
    {
        $this->form(['odd_even']);
        $mine = $this->row(['odd_even' => 'mine']);
        $other = $this->row(['odd_even' => 'secret']);

        System::clearRequestSession();
        $this->put(admin_url('data/' . $this->parent->table_name . '/' . $mine->parent_id), [
            'value' => ['text' => 'parent after'],
            CustomRelation::getRelationNameByTables($this->parent, $this->child) => [
                strval($other->id) => ['id' => strval($other->id), '_remove_' => '0', 'value' => ['text' => 'row', 'index_text' => 'after', 'odd_even' => 'sent']],
            ],
        ]);

        foreach ($this->child->getValueModel()->query()->withoutGlobalScopes()->where('parent_id', $mine->parent_id)->get() as $row) {
            $this->assertNotSame('secret', array_get($row->value, 'odd_even'));
        }
    }
}
