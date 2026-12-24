<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\CopyColumnType;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Model\CustomCopyColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentVersion;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Revisionable\Revision;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A record deleted for good takes its comments and attachments with it: the rows leave the
 * database (they are not only marked as deleted), the files leave the disk after the commit, and
 * nothing of another record goes. The trash and the restore keep all of them.
 *
 * Everything in the database is rolled back. The testing manager of Laravel takes the transaction
 * of the test for the wrapper, so that what waits for a commit runs as it does in a request.
 */
class PurgeRelatedRowsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;

    /** @var array<int, string> the files a test made */
    protected array $paths = [];

    /** Whether the delete of a record fails after its row is deleted. */
    protected bool $refuse = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        config(['exment.delete_force_custom_value' => false]);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $connection = DB::connection();
        $manager = new DatabaseTransactionsManager([$connection->getName()]);
        $manager->begin($connection->getName(), $connection->transactionLevel());
        $connection->setTransactionManager($manager);
        // DB::afterCommit() asks the connection, the queue asks the container
        $this->app->instance('db.transactions', $manager);
    }

    protected function tearDown(): void
    {
        $this->disk()->delete($this->paths);
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function disk(): Filesystem
    {
        return Storage::disk(config('admin.upload.disk'));
    }

    protected function table(string $name = self::TABLE): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table, "the test data has the table $name");
        return $table;
    }

    protected function file(CustomTable $table, string $type = FileType::CUSTOM_VALUE_DOCUMENT): ExmentFile
    {
        $file = ExmentFile::storeAs($type, 'purge test', $table->table_name, 'purge.txt');
        $this->paths[] = $file->path;
        return $file;
    }

    /** A record with a file in a column, saved. */
    protected function record(?\Closure $callback = null): CustomValue
    {
        $table = $this->table();
        $file = $this->file($table, FileType::CUSTOM_VALUE_COLUMN);
        $value = $table->getValueModel();
        $value->setValue('file', $file->path)->setValue('text', make_uuid());
        if ($callback) {
            $callback($value);
        }
        $value->save();
        $file->saveCustomValue($value->id, CustomColumn::getEloquent('file', $table), $table);
        return $value;
    }

    protected function attach(CustomValue $value): CustomValue
    {
        return $this->file($value->custom_table)
            ->saveCustomValue($value->id, null, $value->custom_table)
            ->saveDocumentModel($value, 'purge.txt');
    }

    /**
     * A record with a file in a column, two comments and a comment deleted before, an attachment with an
     * older version, and an attachment deleted before.
     */
    protected function recordWithAll(): CustomValue
    {
        $value = $this->record();

        $value->addComment('a comment');
        $comment = $value->addComment('a comment written');
        $comment->setValue('comment_detail', 'a comment written again')->save();
        $this->assertTrue($value->deleteComment($value->addComment('a comment deleted')->suuid));

        $document = $this->attach($value);
        $older = $this->file($value->custom_table)->saveCustomValue($value->id, null, $value->custom_table);
        DocumentVersion::create(['document_id' => $document->id, 'version_no' => 1, 'file_uuid' => $older->uuid, 'document_name' => 'purge.txt']);
        ExmentFile::deleteDocumentModel($this->attach($value)->getValue('file_uuid', true));

        DB::table('file_texts')->insert([
            'file_uuid' => $older->uuid, 'parent_type' => $value->custom_table->table_name, 'parent_id' => $value->id,
            'file_key' => '__attachments', 'text' => 'the text of an attachment',
        ]);

        return $value;
    }

    /**
     * The number of rows of each kind that belong to the record, the deleted ones too.
     *
     * @param array<string, array<int, int>>|null $ids the ids of the comments and attachments, read before
     * @return array<string, int>
     */
    protected function counts(CustomValue $value, ?array $ids = null): array
    {
        $ids = $ids ?? $this->ids($value);
        $rows = function (string $table) use ($value) {
            return DB::table($table)->where('parent_type', $value->custom_table->table_name)->where('parent_id', $value->id)->count();
        };
        return [
            'comments' => $rows(getDBTableName(SystemTableName::COMMENT)),
            'comment revisions' => Revision::where('revisionable_type', SystemTableName::COMMENT)->whereIn('revisionable_id', $ids[SystemTableName::COMMENT])->count(),
            'documents' => $rows(getDBTableName(SystemTableName::DOCUMENT)),
            'document revisions' => Revision::where('revisionable_type', SystemTableName::DOCUMENT)->whereIn('revisionable_id', $ids[SystemTableName::DOCUMENT])->count(),
            'versions' => DocumentVersion::query()->whereIn('document_id', $ids[SystemTableName::DOCUMENT])->count(),
            'files' => $rows('files'),
            'file texts' => $rows('file_texts'),
        ];
    }

    /**
     * @return array<string, array<int, int>>
     */
    protected function ids(CustomValue $value): array
    {
        $ids = [];
        foreach ([SystemTableName::COMMENT, SystemTableName::DOCUMENT] as $name) {
            $ids[$name] = DB::table(getDBTableName($name))->where('parent_type', $value->custom_table->table_name)
                ->where('parent_id', $value->id)->pluck('id')->all();
        }
        return $ids;
    }

    /**
     * @return array<int, string>
     */
    protected function filesOnDisk(CustomValue $value): array
    {
        return ExmentFile::query()->where('parent_type', $value->custom_table->table_name)->where('parent_id', $value->id)->get()
            ->map(function ($file) {
                return $file->path;
            })->filter(function ($path) {
                return $this->disk()->exists($path);
            })->values()->all();
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function waysToPurge(): array
    {
        return ['from the trash' => [true], 'at once' => [false]];
    }

    #[DataProvider('waysToPurge')]
    public function testCommentsAndAttachmentsGoWithTheRecord(bool $trashed): void
    {
        $value = $this->recordWithAll();
        $other = $this->recordWithAll();
        $ids = $this->ids($value);
        $before = $this->counts($value, $ids);
        $this->assertSame([3, 3, 2, 1, 3, 1], [count($ids[SystemTableName::COMMENT]), $before['comments'], $before['documents'], $before['versions'], $before['files'], $before['file texts']]);
        $this->assertGreaterThan(0, $before['comment revisions']);
        $paths = $this->filesOnDisk($value);
        $this->assertCount(3, $paths);
        $otherBefore = $this->counts($other);

        if ($trashed) {
            $value->delete();
            System::clearRequestSession();
            $value = getModelName(static::TABLE)::onlyTrashed()->findOrFail($value->id);
        }
        $value->forceDelete();

        $this->assertSame(array_fill_keys(array_keys($before), 0), $this->counts($value, $ids));
        foreach ($paths as $path) {
            $this->assertFalse($this->disk()->exists($path), $path);
        }

        // another record keeps its own
        $this->assertSame($otherBefore, $this->counts($other));
        $this->assertCount(3, $this->filesOnDisk($other));
    }

    public function testTheTrashAndTheRestoreKeepAll(): void
    {
        $value = $this->recordWithAll();
        $before = $this->counts($value);
        $rows = function () use ($value) {
            return [
                DB::table(getDBTableName(SystemTableName::COMMENT))->where('parent_type', static::TABLE)->where('parent_id', $value->id)->orderBy('id')->get()->toArray(),
                DB::table(getDBTableName(SystemTableName::DOCUMENT))->where('parent_type', static::TABLE)->where('parent_id', $value->id)->orderBy('id')->get()->toArray(),
            ];
        };
        $rowsBefore = $rows();

        $value->delete();
        $this->assertSame($before, $this->counts($value));
        $this->assertEquals($rowsBefore, $rows());

        System::clearRequestSession();
        $value = getModelName(static::TABLE)::onlyTrashed()->findOrFail($value->id);
        $value->restore();
        $this->assertSame($before, $this->counts($value));
        $this->assertEquals($rowsBefore, $rows());
        $this->assertCount(3, $this->filesOnDisk($value));
        $this->assertCount(2, $value->getComments());
        $this->assertCount(1, $value->getDocuments());
    }

    public function testAPurgeRolledBackKeepsTheRowsAndTheFiles(): void
    {
        $value = $this->recordWithAll();
        $before = $this->counts($value);
        $paths = $this->filesOnDisk($value);

        // the caller goes back
        DB::beginTransaction();
        $value->forceDelete();
        $this->assertSame($paths, array_values(array_filter($paths, function ($path) {
            return $this->disk()->exists($path);
        })), 'the files stay until the commit');
        DB::rollBack();
        System::clearRequestSession();
        $this->assertNotNull(getModelName(static::TABLE)::find($value->id));
        $this->assertSame($before, $this->counts($value));
        $this->assertSame($paths, $this->filesOnDisk($value));

        // something of the delete itself fails
        $this->refuse = true;
        \Event::listen('eloquent.deleted: ' . get_class($value), function () {
            if ($this->refuse) {
                throw new \RuntimeException('refused');
            }
        });
        try {
            getModelName(static::TABLE)::findOrFail($value->id)->forceDelete();
            $this->fail('the delete was refused');
        } catch (\RuntimeException $e) {
            $this->assertSame('refused', $e->getMessage());
        } finally {
            $this->refuse = false;
        }
        System::clearRequestSession();
        $this->assertNotNull(getModelName(static::TABLE)::find($value->id));
        $this->assertSame($before, $this->counts($value));
        $this->assertSame($paths, $this->filesOnDisk($value));
    }

    public function testAnAttachmentAnotherRecordShowsStays(): void
    {
        $value = $this->record();
        $other = $this->record();
        $document = $this->attach($value);
        $file = ExmentFile::getData($document->getValue('file_uuid', true));
        $this->assertNotNull($file);
        // the same file, attached to another record
        $file->saveDocumentModel($other, 'purge.txt');

        $value->forceDelete();
        $this->assertSame(1, $other->getDocuments()->count());
        $this->assertTrue($this->disk()->exists($file->path));
        $file = ExmentFile::getData($file->uuid);
        $this->assertNotNull($file);
        $this->assertEquals($other->id, $file->parent_id, 'the file belongs to the record that still shows it');

        $other->forceDelete();
        $this->assertNull(ExmentFile::getData($file->uuid));
        $this->assertFalse($this->disk()->exists($file->path));
    }

    public function testAFileOfARecordAndItsCopyStaysUntilBothAreGone(): void
    {
        $table = $this->table();
        $column = CustomColumn::getEloquent('file', $table);
        $copy = new CustomCopy();
        $copy->from_custom_table_id = $table->id;
        $copy->to_custom_table_id = $table->id;
        $copy->options = [];
        $copy->save();
        $copyColumn = new CustomCopyColumn();
        $copyColumn->custom_copy_id = $copy->id;
        $copyColumn->from_column_type = ConditionType::COLUMN;
        $copyColumn->from_column_target_id = $column->id;
        $copyColumn->to_column_type = ConditionType::COLUMN;
        $copyColumn->to_column_target_id = $column->id;
        $copyColumn->copy_column_type = CopyColumnType::DEFAULT;
        $copyColumn->save();

        $value = $this->record();
        $path = array_get($value->value, 'file');
        $made = function () use ($copy, $value, $path) {
            $copy->execute($value);
            $made = getModelName(static::TABLE)::query()->orderByDesc('id')->first();
            $this->assertNotEquals($value->id, $made->id);
            $this->assertSame($path, array_get($made->value, 'file'));
            return $made;
        };
        $first = $made();
        $second = $made();

        // a copy goes: the file is of the record it was put in
        $first->forceDelete();
        $this->assertTrue($this->disk()->exists($path));
        $this->assertNotNull(ExmentFile::getData($path));

        // that record goes: the copy still has the file
        getModelName(static::TABLE)::findOrFail($value->id)->forceDelete();
        System::clearRequestSession();
        $this->assertTrue($this->disk()->exists($path));
        $this->assertEquals($second->id, ExmentFile::query()->where('local_filename', basename($path))->value('parent_id'));

        // the last one goes
        getModelName(static::TABLE)::findOrFail($second->id)->forceDelete();
        System::clearRequestSession();
        $this->assertFalse($this->disk()->exists($path));
        $this->assertNull(ExmentFile::getData($path));
    }

    public function testManyCommentsAreDeletedTogether(): void
    {
        $queries = function (int $comments): int {
            $value = $this->record();
            foreach (range(1, $comments) as $i) {
                $value->addComment("comment $i");
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $value->forceDelete();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame(0, $this->counts($value)['comments']);
            return $count;
        };
        $queries(1);
        $this->assertSame($queries(2), $queries(40));
    }
}
