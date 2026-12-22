<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomValueAuthoritable;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\DefaultTableProvider;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\RunsAfterCommit;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A record made by a data copy gets files of its own; the records made before that keep the path
 * of the file of the other record, and no way of letting a file go takes it from the other one.
 * Everything in the database is rolled back.
 */
class SharedFilesTest extends FeatureTestBase
{
    use DatabaseTransactions;
    use RunsAfterCommit;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
    protected const CHILD = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;

    /** @var array<int, string> the files on the disk before the test */
    protected array $before = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->runAfterCommit();
        $this->initAllTest();
        Notification::fake();
        $this->login();
        $this->before = $this->filesOnDisk();
    }

    protected function tearDown(): void
    {
        $this->disk()->delete($this->newFiles());
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    protected function login(string $id = TestDefine::TESTDATA_USER_LOGINID_ADMIN): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail($id), 'admin');
    }

    protected function disk(): Filesystem
    {
        return Storage::disk(config('admin.upload.disk'));
    }

    /** @return array<int, string> */
    protected function filesOnDisk(): array
    {
        return array_merge($this->disk()->files(static::TABLE), $this->disk()->files(static::CHILD), $this->disk()->files(TestDefine::TESTDATA_TABLE_NAME_EDIT));
    }

    /** @return array<int, string> */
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

    /** A copy setting with the text and the file column. */
    protected function copySetting(string $table = self::TABLE): CustomCopy
    {
        $copy = new CustomCopy();
        $copy->from_custom_table_id = $copy->to_custom_table_id = $this->table($table)->id;
        $copy->options = [];
        $copy->save();
        foreach (['text', 'file'] as $name) {
            $id = CustomColumn::getEloquent($name, $table)?->id;
            DB::table('custom_copy_columns')->insert([
                'custom_copy_id' => $copy->id, 'copy_column_type' => 0,
                'from_column_type' => 0, 'from_column_target_id' => $id,
                'to_column_type' => 0, 'to_column_target_id' => $id,
            ]);
        }
        System::clearRequestSession();
        return $copy;
    }

    protected function record(string $table = self::TABLE, ?CustomValue $parent = null): CustomValue
    {
        $custom_table = $this->table($table);
        $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'body', $table, 'name.txt');
        $value = $custom_table->getValueModel();
        if (isset($parent)) {
            $value->parent_id = $parent->id;
            $value->parent_type = $parent->custom_table->table_name;
        }
        $value->setValue(['text' => 'text', 'file' => $file->path])->save();
        $file->saveCustomValue($value->id, $this->column($table), $custom_table);
        System::clearRequestSession();
        return $value;
    }

    /** A record made by a data copy before it gave it files of its own: the same path. */
    protected function oldCopy(CustomValue $value): CustomValue
    {
        $copy = $value->custom_table->getValueModel();
        $copy->setValue(['text' => 'copy', 'file' => $this->file($value)])->save();
        System::clearRequestSession();
        return $copy;
    }

    /** @return mixed */
    protected function file(CustomValue $value)
    {
        System::clearRequestSession();
        $found = $value->custom_table->getValueModel()->query()->withoutGlobalScopes()->findOrFail($value->id);
        return array_get($found->value, 'file');
    }

    protected function maxId(string $table = self::TABLE): int
    {
        return intval($this->table($table)->getValueModel()->query()->withoutGlobalScopes()->max('id'));
    }

    protected function made(int $after, string $table = self::TABLE): CustomValue
    {
        System::clearRequestSession();
        return $this->table($table)->getValueModel()->query()->withoutGlobalScopes()->where('id', '>', $after)->orderBy('id')->firstOrFail();
    }

    protected function pressCopy(CustomValue $value, CustomCopy $copy): CustomValue
    {
        $table = $value->custom_table->table_name;
        $max = $this->maxId($table);
        $this->login();
        $this->post(admin_url("data/{$table}/{$value->id}/copyClick"), ['uuid' => $copy->suuid])->assertOk();
        return $this->made($max, $table);
    }

    protected function assertOwnFile(CustomValue $value, string $path, string $body = 'body'): void
    {
        $file = ExmentFile::getData($path);
        $this->assertNotNull($file);
        $this->assertSame($value->custom_table->table_name, $file->parent_type);
        $this->assertEquals($value->id, $file->parent_id);
        $this->assertSame($body, $this->disk()->get($path));
        $this->assertSame('name.txt', $file->filename);
    }

    public function testACopyHasAFileOfItsOwn(): void
    {
        $value = $this->record();
        $path = $this->file($value);

        $made = $this->pressCopy($value, $this->copySetting());

        $this->assertNotSame($path, $this->file($made));
        $this->assertOwnFile($made, $this->file($made));
        $this->assertSame($path, $this->file($value));
        $this->assertOwnFile($value, $path);
        $this->assertSame('text', array_get($made->value, 'text'));
        $this->assertCount(2, $this->newFiles());
    }

    public function testACopyOfAColumnOfSeveralFiles(): void
    {
        $column = $this->column();
        $column->setOption('multiple_enabled', '1');
        // without the events of the column: they may change the table, which would end the transaction of the test
        $column->saveQuietly();
        System::clearRequestSession();
        System::clearCache();
        $value = $this->record();
        $second = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'second', static::TABLE, 'name.txt');
        $second->saveCustomValueAndColumn($value->id, $this->column(), $this->table(), false);
        $paths = [$this->file($value), $second->path];
        $value->setValue('file', $paths)->save();

        $made = $this->pressCopy($value, $this->copySetting());

        $copies = $this->file($made);
        $this->assertCount(2, $copies);
        $this->assertOwnFile($made, $copies[0]);
        $this->assertOwnFile($made, $copies[1], 'second');
        $this->assertSame([], array_intersect($paths, $copies));
        $this->assertSame($paths, $this->file($value));
    }

    public function testTheChildRowsCopiedAlongHaveTheirOwnFiles(): void
    {
        $value = $this->record();
        $child = $this->record(static::CHILD, $value);
        $path = $this->file($child);
        $copy = $this->copySetting();
        $childCopy = $this->copySetting(static::CHILD);
        $copy->options = ['child_copy' => $childCopy->id];
        $copy->save();
        if (is_null($copy->childCopy())) {
            $this->markTestSkipped('the child copy is set another way');
        }

        $max = $this->maxId(static::CHILD);
        $made = $this->pressCopy($value, $copy);
        $madeChild = $this->made($max, static::CHILD);

        $this->assertEquals($made->id, $madeChild->parent_id);
        $this->assertNotSame($path, $this->file($madeChild));
        $this->assertOwnFile($madeChild, $this->file($madeChild));
        $this->assertOwnFile($child, $path);
    }

    public function testAFileNotOnTheDiskIsLeftOut(): void
    {
        $value = $this->record();
        $this->disk()->delete($this->file($value));
        \Log::shouldReceive('warning')->once()->withArgs(function ($message) {
            return strpos($message, 'not on the disk') !== false;
        });
        \Log::shouldReceive('info', 'debug', 'error', 'channel')->andReturnSelf();

        $made = $this->pressCopy($value, $this->copySetting());

        $this->assertSame('text', array_get($made->value, 'text'));
        $this->assertNull($this->file($made));
        $this->assertNotNull($this->file($value));
    }

    public function testTheStorageCopiesTheFileItself(): void
    {
        $disk = $this->disk();
        $this->assertInstanceOf(FilesystemAdapter::class, $disk);
        $watched = new class ($disk->getDriver(), $disk->getAdapter(), $disk->getConfig()) extends FilesystemAdapter {
            /** @var array<int, string> */
            public array $calls = [];
            public bool $refuses = false;

            public function copy($from, $to)
            {
                $this->calls[] = 'copy';
                if ($this->refuses) {
                    throw new \RuntimeException('no right to copy');
                }
                return parent::copy($from, $to);
            }

            public function get($path)
            {
                $this->calls[] = 'get';
                return parent::get($path);
            }

            public function readStream($path)
            {
                $this->calls[] = 'readStream';
                return parent::readStream($path);
            }
        };
        $value = $this->record();
        $copy = $this->copySetting();
        Storage::set(strval(config('admin.upload.disk')), $watched);

        // on the storage: nothing is read
        $made = $this->pressCopy($value, $copy);
        $this->assertSame(['copy'], $watched->calls);
        $this->assertOwnFile($made, $this->file($made));

        // the storage refuses: as a stream, never the whole file in the memory
        $watched->calls = [];
        $watched->refuses = true;
        $made = $this->pressCopy($value, $copy);
        $this->assertSame(['copy', 'readStream'], $watched->calls);
        $this->assertOwnFile($made, $this->file($made));
    }

    public function testACopyThatIsNotSavedLeavesNoFile(): void
    {
        $value = $this->record();
        $copy = $this->copySetting();
        $files = $this->newFiles();
        $rows = ExmentFile::query()->count();
        $class = get_class($value);
        Event::listen('eloquent.created: ' . $class, function () {
            throw new \RuntimeException('refused');
        });

        try {
            $copy->execute($value);
            $this->fail('the copy was refused');
        } catch (\RuntimeException $e) {
            $this->assertSame('refused', $e->getMessage());
        }

        $this->assertSame($files, $this->newFiles());
        $this->assertSame($rows, ExmentFile::query()->count());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function waysToLetGo(): array
    {
        $ways = [];
        foreach (['another file' => 'replace', 'the delete button' => 'button', 'a purge' => 'purge', 'the api' => 'api', 'an import of files' => 'import'] as $name => $way) {
            $ways["$name, on the record copied"] = [$way, false];
            $ways["$name, on the copy"] = [$way, true];
        }
        return $ways;
    }

    #[DataProvider('waysToLetGo')]
    public function testTheOtherRecordKeepsTheFile(string $way, bool $onCopy): void
    {
        $this->copySetting();
        $value = $this->record();
        $copy = $this->oldCopy($value);
        $path = $this->file($value);
        $target = $onCopy ? $copy : $value;
        $other = $onCopy ? $value : $copy;
        if ($way === 'api' && $onCopy) {
            // the file is that of the record copied: the api takes it from that record
            $target = $value;
            $other = $copy;
        }

        $this->letGo($way, $target, $path);

        $this->assertSame($path, $this->file($other));
        $this->assertOwnFile($other, $path);

        // the last record that shows it takes it along
        $this->letGo($way, $other, $path);
        $this->assertNull(ExmentFile::getData($path));
        $this->assertFalse($this->disk()->exists($path));
    }

    protected function letGo(string $way, CustomValue $value, string $path): void
    {
        $this->login();
        $url = admin_url('data/' . static::TABLE . '/' . $value->id);
        $value = $value->custom_table->getValueModel()->query()->withoutGlobalScopes()->findOrFail($value->id);
        if ($way === 'replace') {
            $this->put($url, ['value' => ['text' => 'edited', 'file' => UploadedFile::fake()->createWithContent('new.txt', 'new')]])->assertStatus(302);
            $this->assertSame('new', $this->disk()->get($this->file($value)));
        } elseif ($way === 'button') {
            $this->put($url . '/filedelete', ['_file_del_' => 'file', 'key' => ExmentFile::getData($path)?->uuid])->assertOk();
            $this->assertNull($this->file($value));
        } elseif ($way === 'purge') {
            $value->forceDelete();
        } elseif ($way === 'api') {
            $this->delete(admin_url('webapi/files/' . ExmentFile::getData($path)?->uuid))->assertNoContent();
            $this->assertEmpty($this->file($value));
        } else {
            $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'new', static::TABLE, 'new.txt')
                ->saveCustomValueAndColumn($value->id, $this->column(), $this->table());
            $value->setValue('file', $file->path)->save();
            if (ExmentFile::getData($path)?->parent_id != $value->id) {
                return;
            }
            $this->fail('the row of the file is still that of the record');
        }
    }

    public function testAnOrdinaryUserOpensTheFileOfTheCopyWhenTheRecordCopiedIsGone(): void
    {
        $table = TestDefine::TESTDATA_TABLE_NAME_EDIT;
        $this->copySetting($table);
        $value = $this->record($table);
        $copy = $this->oldCopy($value);
        $path = $this->file($value);
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        CustomValueAuthoritable::create([
            'parent_id' => $copy->id, 'parent_type' => $table, 'authoritable_type' => 'custom_value_view',
            'authoritable_user_org_type' => SystemTableName::USER, 'authoritable_target_id' => $user->base_user_id,
        ]);
        $url = admin_url('files/' . ExmentFile::getData($path)?->uuid);

        $this->login(strval($user->id));
        $this->assertTrue($this->table($table)->hasPermissionData($copy->id));
        $this->assertNotTrue($this->table($table)->hasPermissionData($value->id));
        $this->get($url)->assertStatus(403);

        $this->login();
        $this->table($table)->getValueModel()->query()->where('id', $value->id)->firstOrFail()->forceDelete();

        $this->login(strval($user->id));
        $this->get($url)->assertOk();
    }

    public function testARecordImportedWithTheAddressOfAFileHasItsOwn(): void
    {
        $value = $this->record();
        $path = $this->file($value);
        $provider = new DefaultTableProvider(['custom_table' => $this->table(), 'primary_key' => 'id']);
        $import = function (CustomValue $model, ?int $id) use ($provider, $path) {
            $this->login();
            return $provider->importData(['model' => $model, 'data' => ['id' => $id, 'value' => ['text' => 'imported', 'file' => $path]]]);
        };

        $made = $import($this->table()->getValueModel(), null);
        $this->assertNotSame($path, $this->file($made));
        $this->assertOwnFile($made, $this->file($made));

        // the same record again: its file stays
        $files = $this->newFiles();
        $import($this->table()->getValueModel()->query()->where('id', $value->id)->firstOrFail(), $value->id);
        $this->assertSame($path, $this->file($value));
        $this->assertSame($files, $this->newFiles());
    }

    public function testAFileTheUserMayNotSeeIsNotCopied(): void
    {
        $table = TestDefine::TESTDATA_TABLE_NAME_EDIT;
        $value = $this->record($table);
        $path = $this->file($value);
        $files = $this->newFiles();

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertNotTrue($this->table($table)->hasPermissionData($value->id));
        $model = $this->table($table)->getValueModel();
        $model->setValue(['text' => 'imported', 'file' => $path]);
        \Exceedone\Exment\Services\SharedFiles::own($model);

        $this->assertSame($path, array_get($model->value, 'file'));
        $this->assertSame($files, $this->newFiles());
    }
}
