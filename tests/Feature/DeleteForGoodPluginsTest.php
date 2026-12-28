<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * What the plugins of the event "deleted" find when a record is deleted for good with its child
 * rows: when they are called, and what is still there. An error of one of them stops the delete.
 *
 * TestPluginEventSaved of the test data is called for the event. It saves the record of
 * custom_value_view_all that has the id of the deleted one: that save tells of the call.
 * Everything in the database is rolled back.
 */
class DeleteForGoodPluginsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
    protected const CHILD = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;
    protected const OTHER = TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL;

    /** @var array<int, string> the files on the disk before the test */
    protected array $before = [];

    /** @var array<int|string, string> id => name of the records of the test */
    protected array $names = [];

    /** @var \ArrayObject<int, string> */
    protected \ArrayObject $calls;

    /** The record whose plugin has an error. */
    protected ?string $refuse = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        $this->calls = new \ArrayObject();
        $this->before = $this->filesOnDisk();

        $plugin = Plugin::where('plugin_name', 'TestPluginEventSaved')->firstOrFail();
        $plugin->setOption('event_triggers', ['deleted'])->setOption('target_tables', [static::TABLE, static::CHILD])->save();
        Event::listen('eloquent.saving: ' . ltrim(getModelName(static::OTHER), '\\'), function ($other) {
            $name = $this->names[$other->id] ?? '?';
            $this->calls->append("plugin of the {$name}");
            if ($this->refuse === $name) {
                throw new \RuntimeException("the plugin of the {$name}");
            }
        });
        $this->login();
    }

    protected function tearDown(): void
    {
        Storage::disk(config('admin.upload.disk'))->delete(array_values(array_diff($this->filesOnDisk(), $this->before)));
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    protected function login(): void
    {
        System::clearRequestSession();
        System::clearCache();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    /** @return array<int, string> */
    protected function filesOnDisk(): array
    {
        $disk = Storage::disk(config('admin.upload.disk'));
        return array_merge($disk->files(static::TABLE), $disk->files(static::CHILD));
    }

    protected function table(string $name): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table);
        return $table;
    }

    protected function record(string $tableName, string $name, ?CustomValue $parent = null): CustomValue
    {
        $table = $this->table($tableName);
        do {
            $value = $table->getValueModel();
            if (isset($parent)) {
                $value->parent_id = $parent->id;
                $value->parent_type = static::TABLE;
            }
            $value->setValue(['text' => $name])->save();
            // a parent and a child row with the same id: the next one
            $again = isset($this->names[$value->id]);
            if ($again) {
                DB::table(getDBTableName($table))->where('id', $value->id)->delete();
            }
        } while ($again);
        $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, $name, $tableName, "{$name}.txt");
        $file->saveCustomValue($value->id, CustomColumn::getEloquent('file', $table), $table);
        $value->setValue('file', $file->path)->save();
        $attached = ExmentFile::storeAs(FileType::CUSTOM_VALUE_DOCUMENT, 'attached', $tableName, 'attached.txt')->saveCustomValue($value->id, null, $table);
        $attached->saveDocumentModel($value, 'attached.txt');

        $this->names[$value->id] = $name;
        $other = getDBTableName(static::OTHER);
        if (!DB::table($other)->where('id', $value->id)->exists()) {
            DB::table($other)->insert(['id' => $value->id, 'suuid' => short_uuid(), 'value' => '{"integer": 1}']);
        }
        return $value;
    }

    /** @return array{0: CustomValue, 1: CustomValue} */
    protected function parentAndChild(): array
    {
        $parent = $this->record(static::TABLE, 'parent');
        $child = $this->record(static::CHILD, 'child', $parent);
        $this->calls->exchangeArray([]);
        $this->login();
        return [$parent, $child];
    }

    protected function find(CustomValue $value): ?CustomValue
    {
        $found = $value->custom_table->getValueModel()->query()->withoutGlobalScopes()->find($value->id);
        return $found instanceof CustomValue ? $found : null;
    }

    /** What is in the database of a record: the row, the rows of its files, its attachments. */
    protected function left(CustomValue $value): string
    {
        $row = DB::table(getDBTableName($value->custom_table))->where('id', $value->id)->exists();
        $files = DB::table('files')->where('parent_type', $value->custom_table->table_name)->where('parent_id', $value->id)->count();
        $attachments = getModelName('document')::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('parent_type', $value->custom_table->table_name)->where('parent_id', $value->id)->count();
        return ($row ? 'row' : 'no row') . ", {$files} files, {$attachments} attachments";
    }

    public function testTheOrderOfTheCallsAndWhatIsStillThere(): void
    {
        [$parent, $child] = $this->parentAndChild();
        config(['exment.delete_force_custom_value' => true]);

        // the row, the files and the attachments at each call, and what a plugin of the child reads of its parent
        Event::listen('eloquent.saving: ' . ltrim(getModelName(static::OTHER), '\\'), function () use ($parent, $child) {
            $this->calls->append('  child: ' . $this->left($child) . '; parent: ' . $this->left($parent));
            if (DB::table(getDBTableName(static::TABLE))->where('id', $parent->id)->exists()) {
                $read = $child->getParentValue();
                $this->calls->append('  the parent of the child: ' . ($read instanceof CustomValue ? $read->getValue('text') : 'none'));
            }
        });
        $names = $this->names;
        $calls = $this->calls;
        $spy = new class ($calls, $names) {
            /**
             * @param \ArrayObject<int, string> $calls
             * @param array<int|string, string> $names
             */
            public function __construct(protected \ArrayObject $calls, protected array $names)
            {
            }

            /** @param mixed $type */
            public function notifyCreateUpdateUser(CustomValue $value, $type): void
            {
                $this->calls->append('notification of the ' . $this->names[$value->id]);
            }
        };
        $record = $this->find($parent);
        $this->assertNotNull($record);
        $record->custom_table->setRelation('notifies', collect([$spy]));
        DB::listen(function ($query) {
            if (preg_match('/^delete from [`"]?revisions/', $query->sql) !== 1) {
                return;
            }
            foreach ($this->names as $id => $name) {
                if (in_array(strval($id), array_map('strval', $query->bindings), true)) {
                    $this->calls->append("history of the {$name}");
                }
            }
        });
        $event = 'Exceedone\\Exment\\Events\\CustomValueForceDeleted';
        Event::listen($event, function ($event) {
            $this->calls->append('event of the ' . $this->names[$event->custom_value->id]);
        });

        $record->delete();

        $expected = [
            'history of the child',
            'plugin of the child',
            '  child: no row, 0 files, 0 attachments; parent: row, 0 files, 0 attachments',
            '  the parent of the child: parent',
            'history of the child',
            'event of the child',
            'history of the parent',
            'plugin of the parent',
            '  child: no row, 0 files, 0 attachments; parent: no row, 0 files, 0 attachments',
            'notification of the parent',
            'history of the parent',
            'event of the parent',
        ];
        if (!class_exists($event)) {
            $expected = array_values(array_filter($expected, fn (string $call) => !str_starts_with($call, 'event')));
        }
        $this->assertSame($expected, $this->calls->getArrayCopy());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function plugins(): array
    {
        return ['of a child row' => ['child'], 'of the record' => ['parent']];
    }

    /**
     * @dataProvider plugins
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('plugins')]
    public function testAnErrorOfAPluginStopsTheWholeDelete(string $of): void
    {
        [$parent, $child] = $this->parentAndChild();
        $before = [$this->left($parent), $this->left($child)];
        $this->assertSame(['row, 2 files, 1 attachments', 'row, 2 files, 1 attachments'], $before);
        $files = array_values(array_diff($this->filesOnDisk(), $this->before));
        $this->assertCount(4, $files);
        config(['exment.delete_force_custom_value' => true]);
        $this->refuse = $of;

        // from the code of a plugin or the api
        $error = null;
        try {
            $this->find($parent)?->delete();
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        $this->assertSame("the plugin of the {$of}", $error);
        $this->assertSame($before, [$this->left($parent), $this->left($child)]);

        // from the page: the error is told
        $this->login();
        $answer = $this->delete(admin_url('data/' . static::TABLE . '/' . $parent->id));
        $this->assertFalse($answer->json('status'));
        $this->assertStringContainsString("the plugin of the {$of}", strval($answer->json('message')));
        $this->assertSame($before, [$this->left($parent), $this->left($child)]);
        $this->assertSame($files, array_values(array_diff($this->filesOnDisk(), $this->before)));

        // without the error it goes
        $this->refuse = null;
        $this->login();
        $this->assertTrue($this->delete(admin_url('data/' . static::TABLE . '/' . $parent->id))->json('status'));
        $this->assertSame(['no row, 0 files, 0 attachments', 'no row, 0 files, 0 attachments'], [$this->left($parent), $this->left($child)]);
    }
}
