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
use Exceedone\Exment\Tests\RunsAfterCommit;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The delete button of a file column takes the key of a file: that of a file the column has.
 * Everything in the database is rolled back.
 */
class FileColumnDeleteKeyTest extends FeatureTestBase
{
    use DatabaseTransactions;
    use RunsAfterCommit;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
    protected const OTHER = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;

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
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function table(string $name): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table);
        return $table;
    }

    protected function file(string $table, string $type = FileType::CUSTOM_VALUE_COLUMN): ExmentFile
    {
        $file = ExmentFile::storeAs($type, 'body', $table, 'name.txt');
        $this->paths[] = $file->path;
        return $file;
    }

    protected function record(string $table = self::TABLE, int $files = 1): CustomValue
    {
        $custom_table = $this->table($table);
        $column = CustomColumn::getEloquent('file', $custom_table);
        $made = [];
        foreach (range(1, $files) as $i) {
            $made[] = $this->file($table);
        }
        $paths = array_map(function ($file) {
            return $file->path;
        }, $made);
        $value = $custom_table->getValueModel();
        $value->setValue(['text' => 'text', 'file' => $files === 1 ? $paths[0] : $paths])->save();
        foreach ($made as $file) {
            $file->saveCustomValueAndColumn($value->id, $column, $custom_table, false);
        }
        System::clearRequestSession();
        return $value;
    }

    /** @return mixed */
    protected function valueOf(CustomValue $value)
    {
        System::clearRequestSession();
        return array_get($value->custom_table->getValueModel()->query()->withoutGlobalScopes()->findOrFail($value->id)->value, 'file');
    }

    protected function press(CustomValue $value, string $key): int
    {
        $this->login();
        return $this->put(admin_url('data/' . $value->custom_table->table_name . '/' . $value->id . '/filedelete'), [
            '_file_del_' => 'file',
            'key' => $key,
        ])->getStatusCode();
    }

    protected function assertThere(ExmentFile $file): void
    {
        $this->assertTrue(ExmentFile::query()->where('uuid', $file->uuid)->exists(), 'the row of the file');
        $this->assertTrue(Storage::disk(config('admin.upload.disk'))->exists($file->path), 'the file on the disk');
    }

    protected function assertGone(ExmentFile $file): void
    {
        $this->assertFalse(ExmentFile::query()->where('uuid', $file->uuid)->exists());
        $this->assertFalse(Storage::disk(config('admin.upload.disk'))->exists($file->path));
    }

    protected function fileOfPath(string $path): ExmentFile
    {
        $file = ExmentFile::getData($path);
        $this->assertNotNull($file);
        return $file;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherFiles(): array
    {
        return [
            'another record' => ['record'],
            'a record of another table' => ['table'],
            'no record' => ['none'],
            'an attachment of the record' => ['attachment'],
            'an attachment of another record' => ['other attachment'],
        ];
    }

    protected function otherFile(string $whose, CustomValue $value): ExmentFile
    {
        if ($whose === 'record' || $whose === 'table') {
            return $this->fileOfPath($this->valueOf($this->record($whose === 'record' ? static::TABLE : static::OTHER)));
        }
        if ($whose === 'none') {
            return $this->file(static::TABLE);
        }
        $owner = $whose === 'attachment' ? $value : $this->record();
        $file = $this->file(static::TABLE, FileType::CUSTOM_VALUE_DOCUMENT)->saveCustomValue($owner->id, null, $owner->custom_table);
        $file->saveDocumentModel($owner, 'name.txt');
        return $file;
    }

    #[DataProvider('otherFiles')]
    public function testAFileTheColumnDoesNotHaveStays(string $whose): void
    {
        $value = $this->record();
        $own = $this->fileOfPath($this->valueOf($value));
        $other = $this->otherFile($whose, $value);

        foreach ([strval($other->uuid), $other->path] as $key) {
            $this->assertSame(404, $this->press($value, $key));
            $this->assertThere($other);
            $this->assertThere($own);
            $this->assertSame($own->path, $this->valueOf($value));
        }
    }

    public function testAnEmptyColumnDeletesNothing(): void
    {
        $value = $this->table(static::TABLE)->getValueModel();
        $value->setValue(['text' => 'no file'])->save();
        $other = $this->otherFile('record', $value);

        $this->assertSame(404, $this->press($value, strval($other->uuid)));
        $this->assertThere($other);
    }

    public function testTheFileOfTheColumnIsDeleted(): void
    {
        $value = $this->record();
        $own = $this->fileOfPath($this->valueOf($value));

        $this->assertSame(200, $this->press($value, strval($own->uuid)));
        $this->assertNull($this->valueOf($value));
        $this->assertGone($own);
    }

    public function testAColumnOfSeveralFiles(): void
    {
        $column = CustomColumn::getEloquent('file', static::TABLE);
        $this->assertNotNull($column);
        $column->setOption('multiple_enabled', '1');
        // without the events of the column: they may change the table, which would end the transaction of the test
        $column->saveQuietly();
        System::clearRequestSession();
        System::clearCache();
        $value = $this->record(static::TABLE, 3);
        $paths = $this->valueOf($value);
        $files = array_map(function ($path) {
            return $this->fileOfPath($path);
        }, $paths);
        $other = $this->fileOfPath($this->valueOf($this->record(static::TABLE, 2))[0]);

        $this->assertSame(404, $this->press($value, strval($other->uuid)));
        $this->assertThere($other);
        $this->assertSame($paths, $this->valueOf($value));

        $this->assertSame(200, $this->press($value, strval($files[1]->uuid)));
        $this->assertSame([$paths[0], $paths[2]], $this->valueOf($value));
        $this->assertGone($files[1]);
        $this->assertThere($files[0]);
        $this->assertThere($files[2]);
    }
}
