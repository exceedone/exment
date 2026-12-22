<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentVersion;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\FileColumnProvider;
use Exceedone\Exment\Services\DocumentVersionService;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\RunsAfterCommit;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Form\Field;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The file a file or image column had goes once the save that replaces or removes it has
 * committed. When the save fails, for any reason, the record keeps its file, and the new file
 * does not stay on the disk.
 *
 * Everything in the database is rolled back.
 */
class ReplacedFileAfterCommitTest extends FeatureTestBase
{
    use DatabaseTransactions;
    use RunsAfterCommit;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
    protected const CHILD = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;

    /** @var array<int, string> the files on the disk before the test */
    protected array $before = [];

    /** The class of the records whose save fails, after they are written. */
    protected ?string $refuse = null;

    /** When it fails (an event of the model), and with what. */
    protected string $refuseOn = 'saved';
    protected ?\Throwable $refuseWith = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        $this->login();

        $this->runAfterCommit();
        $this->before = $this->filesOnDisk();
        Event::listen(['eloquent.saving: *', 'eloquent.saved: *', 'eloquent.deleting: *', 'eloquent.deleted: *'], function ($event, array $data) {
            if (isset($this->refuse) && get_class($data[0]) === $this->refuse && str_starts_with($event, "eloquent.{$this->refuseOn}:")) {
                throw $this->refuseWith ?? new \RuntimeException('refused');
            }
        });
    }

    protected function tearDown(): void
    {
        $this->disk()->delete($this->newFiles());
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    protected function login(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function disk(): Filesystem
    {
        return Storage::disk(config('admin.upload.disk'));
    }

    /** @return array<int, string> */
    protected function filesOnDisk(): array
    {
        return array_merge($this->disk()->files(static::TABLE), $this->disk()->files(static::CHILD));
    }

    /** @return array<int, string> the files put on the disk by the test and still there */
    protected function newFiles(): array
    {
        return array_values(array_diff($this->filesOnDisk(), $this->before));
    }

    protected function table(string $name = self::TABLE): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table);
        return $table;
    }

    protected function column(string $table = self::TABLE): CustomColumn
    {
        $column = CustomColumn::getEloquent('file', $table);
        $this->assertNotNull($column);
        return $column;
    }

    /** A record with a file in the column. */
    protected function record(?CustomValue $parent = null): CustomValue
    {
        $table = $this->table(isset($parent) ? static::CHILD : static::TABLE);
        $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'before', $table->table_name, 'before.txt');
        $value = $table->getValueModel();
        if (isset($parent)) {
            $value->parent_id = $parent->id;
            $value->parent_type = static::TABLE;
        }
        $value->setValue(['text' => 'before', 'file' => $file->path])->save();
        $file->saveCustomValue($value->id, $this->column($table->table_name), $table);
        System::clearRequestSession();
        return $value;
    }

    protected function reload(CustomValue $value): CustomValue
    {
        System::clearRequestSession();
        return $value->custom_table->getValueModel()->query()->withoutGlobalScopes()->findOrFail($value->id);
    }

    protected function path(CustomValue $value): ?string
    {
        return array_get($this->reload($value)->value, 'file');
    }

    protected function upload(string $body = 'after'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($body . '.txt', $body);
    }

    /** The record has the file it had, on the disk and in the table files, and no other file is left. */
    protected function assertKeepsFile(CustomValue $value, string $path, int $files = 1): void
    {
        $this->assertSame($path, $this->path($value));
        $this->assertTrue($this->disk()->exists($path), 'the file before is still there');
        $this->assertSame('before', $this->disk()->get($path));
        $this->assertNotNull(ExmentFile::getData($path));
        $this->assertCount($files, $this->newFiles(), 'the new file does not stay');
    }

    /** The record has another file, and the one before is gone. */
    protected function assertHasNewFile(CustomValue $value, string $path): void
    {
        $new = $this->path($value);
        $this->assertNotNull($new);
        $this->assertNotSame($path, $new);
        $this->assertSame('after', $this->disk()->get($new));
        $file = ExmentFile::getData($new);
        $this->assertNotNull($file);
        $this->assertEquals($value->id, $file->parent_id);
        $this->assertFalse($this->disk()->exists($path), 'the file before is gone');
        $this->assertNull(ExmentFile::getData($path));
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function submit(CustomValue $value, array $data): void
    {
        $this->login();
        $this->put(admin_url('data/' . $value->custom_table->table_name . '/' . $value->id), $data);
    }

    protected function filedelete(CustomValue $value, string $path): void
    {
        $this->login();
        $this->put(admin_url('data/' . $value->custom_table->table_name . '/' . $value->id . '/filedelete'), [
            Field::FILE_DELETE_FLAG => 'file',
            'key' => ExmentFile::getData($path)?->uuid,
        ]);
    }

    protected function api(CustomValue $value): void
    {
        $this->login();
        $this->put(admin_url('webapi/data/' . static::TABLE . '/' . $value->id), [
            'value' => ['file' => ['name' => 'after.txt', 'base64' => base64_encode('after')]],
        ]);
    }

    protected function import(CustomValue $value): void
    {
        $path = strval(tempnam(sys_get_temp_dir(), 'replaced'));
        file_put_contents($path, 'after');
        try {
            (new FileColumnProvider(['custom_table' => $this->table()]))->importData([
                'data' => ['column_name' => 'file', 'file_name' => 'after.txt'],
                'model' => $this->reload($value),
                'fileFullPath' => $path,
            ]);
        } catch (\RuntimeException $e) {
            $this->assertSame('refused', $e->getMessage());
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function waysToReplace(): array
    {
        return ['the form' => ['form'], 'the api' => ['api'], 'an import of files' => ['import']];
    }

    protected function replace(string $way, CustomValue $value): void
    {
        if ($way === 'form') {
            $this->submit($value, ['value' => ['text' => 'after', 'file' => $this->upload()]]);
        } elseif ($way === 'api') {
            $this->api($value);
        } else {
            $this->import($value);
        }
    }

    #[DataProvider('waysToReplace')]
    public function testTheFileBeforeGoesOnceSaved(string $way): void
    {
        $value = $this->record();
        $path = strval($this->path($value));

        $this->replace($way, $value);

        $this->assertHasNewFile($value, $path);
        $this->assertCount(1, $this->newFiles());
    }

    #[DataProvider('waysToReplace')]
    public function testASaveThatFailsKeepsTheFileBefore(string $way): void
    {
        $value = $this->record();
        $path = strval($this->path($value));

        $this->refuse = get_class($value);
        $this->replace($way, $value);
        $this->refuse = null;

        $this->assertKeepsFile($value, $path);
    }

    public function testAnErrorInAChildRowKeepsTheFilesOfTheRecordAndOfItsRows(): void
    {
        $relation = CustomRelation::getRelationByParentChild($this->table(), $this->table(static::CHILD), RelationType::ONE_TO_MANY, true);
        $this->assertNotNull($relation);
        $this->showFileOfTheRows();
        $value = $this->record();
        $child = $this->record($value);
        $path = strval($this->path($value));
        $childPath = strval($this->path($child));
        $data = function () use ($relation, $child) {
            return [
                'value' => ['text' => 'after', 'file' => $this->upload()],
                $relation->getRelationName() => [
                    $child->id => ['id' => $child->id, 'value' => ['text' => 'after', 'file' => $this->upload()], '_remove_' => 0],
                ],
            ];
        };

        $this->refuse = get_class($child);
        $this->submit($value, $data());
        $this->refuse = null;

        $this->assertKeepsFile($value, $path, 2);
        $this->assertKeepsFile($child, $childPath, 2);

        // the same save, without the error
        $this->submit($value, $data());
        $this->assertHasNewFile($value, $path);
        $this->assertHasNewFile($child, $childPath);
        $this->assertCount(2, $this->newFiles());
    }

    /** The form of the record shows the file column of its child rows. */
    protected function showFileOfTheRows(): void
    {
        $form = $this->table()->getPriorityForm();
        $child = $this->table(static::CHILD);
        $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', FormBlockType::ONE_TO_MANY)
            ->where('form_block_target_table_id', $child->id)->first()
            ?? CustomFormBlock::create([
                'custom_form_id' => $form->id,
                'form_block_view_name' => 'rows',
                'form_block_type' => FormBlockType::ONE_TO_MANY,
                'form_block_target_table_id' => $child->id,
                'available' => 1,
            ]);
        DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        foreach (['text', 'file'] as $order => $name) {
            $column = CustomColumn::getEloquent($name, $child);
            $this->assertNotNull($column);
            if (CustomFormColumn::where('custom_form_block_id', $block->id)->where('form_column_type', FormColumnType::COLUMN)->where('form_column_target_id', $column->id)->exists()) {
                continue;
            }
            $formColumn = new CustomFormColumn();
            $formColumn->custom_form_block_id = $block->id;
            $formColumn->form_column_type = FormColumnType::COLUMN;
            $formColumn->form_column_target_id = $column->id;
            $formColumn->row_no = 1;
            $formColumn->column_no = 1;
            $formColumn->order = 100 + $order;
            $formColumn->save();
        }
        System::clearRequestSession();
        System::clearCache();
    }

    public function testTheFileRemovedByItsButtonGoesOnceSaved(): void
    {
        $value = $this->record();
        $path = strval($this->path($value));

        $this->refuse = get_class($value);
        $this->filedelete($value, $path);
        $this->refuse = null;
        $this->assertKeepsFile($value, $path);

        $this->filedelete($value, $path);
        $this->assertNull($this->path($value));
        $this->assertNull(ExmentFile::getData($path));
        $this->assertCount(0, $this->newFiles());
    }

    public function testTheFileRemovedByTheApiGoesOnceSaved(): void
    {
        $value = $this->record();
        $path = strval($this->path($value));
        $url = admin_url('webapi/files/' . ExmentFile::getData($path)?->uuid);

        $this->refuse = get_class($value);
        $this->login();
        $this->delete($url);
        $this->refuse = null;
        $this->assertKeepsFile($value, $path);

        $this->login();
        $this->delete($url)->assertNoContent();
        $this->assertEmpty($this->path($value));
        $this->assertCount(0, $this->newFiles());
    }

    public function testAColumnOfSeveralFiles(): void
    {
        $column = $this->column();
        $column->setOption('multiple_enabled', '1');
        // without the events of the column: they may change the table, which would end the transaction of the test
        $column->saveQuietly();
        System::clearRequestSession();
        System::clearCache();
        $value = $this->record();
        $value->setValue('file', [array_get($value->value, 'file')])->save();
        $before = array_get($this->reload($value)->value, 'file');

        $this->refuse = get_class($value);
        $this->submit($value, ['value' => ['text' => 'after', 'file' => [$this->upload(), $this->upload('other')]]]);
        $this->refuse = null;
        $this->assertSame($before, array_get($this->reload($value)->value, 'file'));
        $this->assertSame($before, $this->newFiles());

        $this->submit($value, ['value' => ['text' => 'after', 'file' => [$this->upload(), $this->upload('other')]]]);
        $files = array_get($this->reload($value)->value, 'file');
        $this->assertCount(3, $files);
        $this->assertSame($before[0], $files[0]);
        $this->assertCount(3, $this->newFiles());

        $this->filedelete($value, $files[1]);
        $this->assertSame([$files[0], $files[2]], array_get($this->reload($value)->value, 'file'));
        $this->assertFalse($this->disk()->exists($files[1]));
        $this->assertCount(2, $this->newFiles());
    }

    public function testTheFileOfAnotherRecordStays(): void
    {
        $value = $this->record();
        $path = strval($this->path($value));
        // a data copy keeps the path of the file, not a file of its own
        $copy = $this->table()->getValueModel();
        $copy->setValue(['text' => 'copy', 'file' => $path])->save();

        $this->submit($copy, ['value' => ['text' => 'after', 'file' => $this->upload()]]);

        $this->assertNotSame($path, $this->path($copy));
        $this->assertKeepsFile($value, $path, 2);
    }

    public function testAFileBeforeWithoutARecordGoes(): void
    {
        $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'before', static::TABLE, 'before.txt');
        $value = $this->table()->getValueModel();
        $value->setValue(['text' => 'before', 'file' => $file->path])->save();

        $this->submit($value, ['value' => ['text' => 'after', 'file' => $this->upload()]]);

        $this->assertHasNewFile($value, $file->path);
    }

    public function testANewRecordThatIsNotSavedLeavesNoFile(): void
    {
        $this->refuse = ltrim(getModelName(static::TABLE), '\\');
        $this->login();
        $this->post(admin_url('data/' . static::TABLE), ['value' => ['text' => 'new', 'file' => $this->upload()]]);
        $this->refuse = null;

        $this->assertSame([], $this->newFiles());
    }

    /**
     * An error of a plugin before the record is written, and an error of PHP after it.
     */
    public function testAnErrorBeforeTheRecordIsWrittenAndAnErrorOfPhp(): void
    {
        $value = $this->record();
        $path = strval($this->path($value));
        $this->refuse = get_class($value);

        foreach (['saving' => new \Exception('a plugin'), 'saved' => new \TypeError('a bug')] as $on => $error) {
            $this->refuseOn = $on;
            $this->refuseWith = $error;
            $this->submit($value, ['value' => ['text' => 'after', 'file' => $this->upload()]]);
            $this->assertKeepsFile($value, $path);
        }
    }

    /**
     * The save succeeds, and the transaction around it (an import, a plugin) is rolled back later.
     */
    #[DataProvider('waysToReplace')]
    public function testATransactionAroundTheSaveIsRolledBack(string $way): void
    {
        $value = $this->record();
        $path = strval($this->path($value));

        DB::beginTransaction();
        $this->replace($way, $value);
        $this->assertNotSame($path, $this->path($value));
        $this->assertTrue($this->disk()->exists($path), 'nothing is deleted before the commit');
        DB::rollBack();
        $this->assertKeepsFile($value, $path);

        DB::transaction(function () use ($way, $value) {
            $this->replace($way, $value);
        });
        $this->assertHasNewFile($value, $path);
        $this->assertCount(1, $this->newFiles());
    }

    /**
     * One save of many fails and is left out, the others are committed.
     */
    public function testASaveLeftOutOfATransactionThatCommits(): void
    {
        $value = $this->record();
        $other = $this->record();
        $path = strval($this->path($value));
        $otherPath = strval($this->path($other));

        DB::transaction(function () use ($value, $other) {
            try {
                DB::transaction(function () use ($value) {
                    $this->import($value);
                    throw new \RuntimeException('the next step');
                });
            } catch (\RuntimeException $e) {
                $this->assertSame('the next step', $e->getMessage());
            }
            $this->import($other);
        });

        $this->assertSame($path, $this->path($value));
        $this->assertSame('before', $this->disk()->get($path));
        $this->assertNotNull(ExmentFile::getData($path));
        $this->assertHasNewFile($other, $otherPath);
    }

    /**
     * The storage (S3) refuses to delete the file before: the save is committed all the same.
     */
    public function testAStorageThatDoesNotDelete(): void
    {
        $value = $this->record();
        $path = strval($this->path($value));
        $real = $this->disk();
        $name = strval(config('admin.upload.disk'));
        $disk = \Mockery::mock($real)->makePartial();
        $disk->shouldReceive('delete')->once()->andThrow(new \RuntimeException('the storage does not answer'));
        Storage::set($name, $disk);
        try {
            $this->submit($value, ['value' => ['text' => 'after', 'file' => $this->upload()]]);
        } finally {
            Storage::set($name, $real);
        }

        $new = $this->path($value);
        $this->assertNotSame($path, $new);
        $this->assertSame('after', $this->disk()->get(strval($new)));
        $this->assertNull(ExmentFile::getData($path));
    }

    /** An image column: its field saves the file in a way of its own. */
    public function testAnImageColumn(): void
    {
        DB::table('custom_columns')->where('id', $this->column()->id)->update(['column_type' => 'image']);
        System::clearRequestSession();
        System::clearCache();
        $this->assertSame('image', $this->column()->column_type);
        $value = $this->record();
        $path = strval($this->path($value));
        $png = strval(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $data = function () use ($png) {
            return ['value' => ['text' => 'after', 'file' => UploadedFile::fake()->createWithContent('after.png', $png)]];
        };

        $this->refuse = get_class($value);
        $this->submit($value, $data());
        $this->refuse = null;
        $this->assertKeepsFile($value, $path);

        $this->submit($value, $data());
        $this->assertSame($png, $this->disk()->get(strval($this->path($value))));
        $this->assertFalse($this->disk()->exists($path));
        $this->assertNull(ExmentFile::getData($path));
        $this->assertCount(1, $this->newFiles());
    }

    /** An attachment of the record. */
    protected function attach(CustomValue $value, string $body): ExmentFile
    {
        $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_DOCUMENT, $body, $value->custom_table->table_name, "$body.txt")
            ->saveCustomValue($value->id, null, $value->custom_table);
        $file->saveDocumentModel($value, "$body.txt");
        return $file;
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function waysToDeleteForGood(): array
    {
        return ['at once' => [true], 'from the trash' => [false]];
    }

    /**
     * A record deleted for good whose delete fails at its end keeps its files, those of its rows
     * and its attachments.
     */
    #[DataProvider('waysToDeleteForGood')]
    public function testADeleteForGoodThatFailsKeepsEveryFile(bool $atOnce): void
    {
        $value = $this->record();
        $child = $this->record($value);
        $attached = $this->attach($value, 'attached');
        $paths = [strval($this->path($value)), strval($this->path($child)), $attached->path];
        config(['exment.delete_force_custom_value' => $atOnce]);
        if (!$atOnce) {
            $this->reload($value)->delete();
        }
        $delete = function () use ($value) {
            System::clearRequestSession();
            $this->login();
            try {
                $this->reload($value)->forceDelete();
            } catch (\RuntimeException $e) {
                $this->assertSame('refused', $e->getMessage());
            }
        };

        $this->refuse = get_class($value);
        $this->refuseOn = 'deleted';
        $delete();
        $this->refuse = null;
        foreach ($paths as $path) {
            $this->assertTrue($this->disk()->exists($path), "$path is still there");
            $this->assertNotNull(ExmentFile::getData($path));
        }
        $this->assertSame($paths[0], $this->path($value));
        $this->assertSame($paths[1], $this->path($child));

        $delete();
        foreach ($paths as $path) {
            $this->assertFalse($this->disk()->exists($path), "$path is gone");
            $this->assertNull(ExmentFile::getData($path));
        }
    }

    /** The same by the button of the page, where the records are deleted at once. */
    public function testTheDeleteButtonThatFailsKeepsEveryFile(): void
    {
        $value = $this->record();
        $path = strval($this->path($value));
        config(['exment.delete_force_custom_value' => true]);
        $url = admin_url('data/' . static::TABLE . '/' . $value->id);

        $this->refuse = get_class($value);
        $this->refuseOn = 'deleted';
        $this->login();
        $this->delete($url);
        $this->refuse = null;
        $this->assertKeepsFile($value, $path);

        $this->login();
        $this->delete($url);
        $this->assertSame([], $this->newFiles());
        $this->assertNull(ExmentFile::getData($path));
    }

    /** A row taken out of the form and deleted at once, and the save fails after it. */
    public function testARowTakenOutOfTheFormKeepsItsFile(): void
    {
        config(['exment.delete_force_custom_value' => true]);
        $relation = CustomRelation::getRelationByParentChild($this->table(), $this->table(static::CHILD), RelationType::ONE_TO_MANY, true);
        $this->assertNotNull($relation);
        $this->showFileOfTheRows();
        $value = $this->record();
        $out = $this->record($value);
        $outPath = strval($this->path($out));
        $data = [
            'value' => ['text' => 'after'],
            $relation->getRelationName() => [
                $out->id => ['id' => $out->id, 'value' => ['text' => 'before'], '_remove_' => 1],
            ],
        ];

        $this->refuse = get_class($out);
        $this->refuseOn = 'deleted';
        $this->submit($value, $data);
        $this->refuse = null;
        $this->assertKeepsFile($out, $outPath, 2);
        $this->assertSame('before', array_get($this->reload($value)->value, 'text'));

        $this->submit($value, $data);
        $this->assertFalse($this->disk()->exists($outPath));
        $this->assertNull(ExmentFile::getData($outPath));
    }

    /** The file of an attachment replaced: the file before stays as an older version, or as the attachment. */
    public function testAnAttachmentWhoseReplaceFailsKeepsItsFile(): void
    {
        if (!DocumentVersionService::available()) {
            $this->markTestSkipped('the older versions of attachments are not available');
        }
        $value = $this->record();
        $first = $this->attach($value, 'attached');
        $document = $this->reload($value)->getDocuments()->first();
        $this->assertInstanceOf(CustomValue::class, $document);
        $files = $this->newFiles();
        $rows = ExmentFile::query()->count();
        $replace = function () use ($value, $document) {
            $this->login();
            $this->post(admin_url('data/' . static::TABLE . '/' . $value->id . '/documents/' . $document->id . '/replace'), ['file_data' => $this->upload()]);
        };

        $this->refuse = get_class($document);
        $replace();
        $this->refuse = null;
        $this->assertSame($first->uuid, array_get($this->reload($document)->value, 'file_uuid'));
        $this->assertSame('attached', $this->disk()->get($first->path));
        $this->assertSame(0, DocumentVersion::where('document_id', $document->id)->count());
        $this->assertSame($files, $this->newFiles(), 'the new file does not stay');
        $this->assertSame($rows, ExmentFile::query()->count());

        // the limit of older versions: none, and the older version cannot be deleted
        config(['exment.document_version_limit' => 0]);
        $this->refuse = DocumentVersion::class;
        $this->refuseOn = 'deleting';
        $replace();
        $this->refuse = null;
        $this->assertSame(1, DocumentVersion::where('document_id', $document->id)->count());
        $this->assertSame('attached', $this->disk()->get($first->path));
        $this->assertNotNull(ExmentFile::getData($first->uuid));

        $replace();
        $this->assertSame(0, DocumentVersion::where('document_id', $document->id)->count());
        $this->assertFalse($this->disk()->exists($first->path));
        $this->assertNull(ExmentFile::getData($first->uuid));
    }

    /**
     * A page opened before another user put another file: its delete button is for a file that is gone.
     */
    public function testThePageOfTheFileBeforeDoesNotDeleteTheFileOfNow(): void
    {
        $value = $this->record();
        $uuid = strval(ExmentFile::getData($this->path($value))?->uuid);
        $this->api($value);
        $now = strval($this->path($value));
        $this->assertNull(ExmentFile::getData($uuid));

        $this->login();
        $url = admin_url('data/' . static::TABLE . '/' . $value->id . '/filedelete');
        $answer = $this->put($url, [Field::FILE_DELETE_FLAG => 'file', 'key' => $uuid]);
        $this->assertSame(404, $answer->getStatusCode());
        $this->assertNotEmpty($answer->json('toastr'));
        $this->assertSame($now, $this->path($value));
        $this->assertSame('after', $this->disk()->get($now));
        $this->assertNotNull(ExmentFile::getData($now));

        // a file without a row: its button has no uuid, and an old page has the uuid of the row it had
        foreach (['0', $uuid] as $key) {
            $this->disk()->put(static::TABLE . '/without-a-row.txt', 'old');
            DB::table(getDBTableName(static::TABLE))->where('id', $value->id)->update(['value->file' => static::TABLE . '/without-a-row.txt']);
            System::clearRequestSession();
            $this->login();
            $this->put($url, [Field::FILE_DELETE_FLAG => 'file', 'key' => $key])->assertOk();
            $this->assertNull($this->path($value));
            $this->assertFalse($this->disk()->exists(static::TABLE . '/without-a-row.txt'));
        }
    }

    /**
     * The plugins of a delete are called once a record is gone for good, and only then; an error of
     * one of them does not bring the record back.
     */
    public function testThePluginsOfADeleteForGoodAreCalledAfterTheCommit(): void
    {
        $plugin = Plugin::where('plugin_name', 'TestPluginEventSaved')->firstOrFail();
        $plugin->setOption('event_triggers', ['deleted'])->setOption('target_tables', [static::TABLE])->save();
        // the plugin saves the record of this table that has the id of the deleted one
        $other = $this->table('custom_value_view_all');
        $calls = new \ArrayObject();
        $id = 0;
        Event::listen('eloquent.saving: ' . ltrim(getModelName($other), '\\'), function () use ($calls, &$id) {
            $calls->append([DB::transactionLevel(), DB::table(getDBTableName(static::TABLE))->where('id', $id)->exists()]);
            throw new \RuntimeException('the plugin');
        });
        $record = function () use (&$id, $other): CustomValue {
            $value = $this->record();
            $id = intval($value->id);
            if (!DB::table(getDBTableName($other))->where('id', $value->id)->exists()) {
                DB::table(getDBTableName($other))->insert(['id' => $value->id, 'suuid' => short_uuid(), 'value' => '{"integer": 1}']);
            }
            System::clearRequestSession();
            System::clearCache();
            $this->login();
            return $value;
        };
        $level = DB::transactionLevel();

        // rolled back by what is around it: nobody is told
        $value = $record();
        $path = strval($this->path($value));
        DB::beginTransaction();
        $this->reload($value)->forceDelete();
        $this->assertCount(0, $calls);
        DB::rollBack();
        $this->assertCount(0, $calls);
        $this->assertKeepsFile($value, $path);

        // committed: told after it, the record is gone and stays gone
        DB::transaction(function () use ($value, $calls) {
            $this->reload($value)->forceDelete();
            $this->assertCount(0, $calls);
        });
        $this->assertSame([[$level, false]], $calls->getArrayCopy());
        $this->assertFalse(DB::table(getDBTableName(static::TABLE))->where('id', $value->id)->exists());
        $this->assertFalse($this->disk()->exists($path));

        // the trash is as before: called at once, the row is there
        $calls->exchangeArray([]);
        $value = $record();
        try {
            $this->reload($value)->delete();
        } catch (\RuntimeException $e) {
            $this->assertSame('the plugin', $e->getMessage());
        }
        $this->assertSame([[$level, true]], $calls->getArrayCopy());
    }
}
