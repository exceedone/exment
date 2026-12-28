<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Console\UpdateCommand;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewColumn;
use Exceedone\Exment\Model\DataArchive;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Jobs\EncryptColumnJob;
use Exceedone\Exment\Middleware\LogOperation;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataArchive\ArchiveStore;
use Exceedone\Exment\Services\DataArchive\DataArchiver;
use Exceedone\Exment\Services\DataArchive\TableRows;
use Exceedone\Exment\Services\DataMaintenance\AttachmentCleanup;
use Exceedone\Exment\Services\Encryption\ColumnConverter;
use Exceedone\Exment\Services\Encryption\ColumnSize;
use Exceedone\Exment\Services\Encryption\DataKeyCheck;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\Encryption\PlainValues;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Exceedone\Exment\Services\Notify\JsonWebhook;
use Exceedone\Exment\Services\TrashPurge;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * An encrypted column is encrypted in the database whatever writes the row: a save without events, a command, a screen of
 * the administration (ISS00148). The column "text" of the table of all columns is the encrypted one.
 */
class EncryptedColumnsEveryWriteTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;
    protected const SECRET = '090-1234-5678';
    protected const OTHER = '080-9999-0000';

    /** @var array<int, string|null> the options of every column before the test */
    private array $optionsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->optionsBefore = DB::table('custom_columns')->pluck('options', 'id')->all();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Notification::fake();
        $this->keys('k1:' . base64_encode(str_repeat('a', 32)));
        $this->encrypted(true);
    }

    protected function tearDown(): void
    {
        EncryptedColumns::$formPost = null;
        $this->keys('');
        // a column made on a table with typed columns ends the transaction of the test: no column may stay encrypted then,
        // the tests after this one have no key
        foreach (DB::table('custom_columns')->pluck('options', 'id')->all() as $id => $options) {
            if (array_key_exists($id, $this->optionsBefore) && $this->optionsBefore[$id] !== $options) {
                DB::table('custom_columns')->where('id', $id)->update(['options' => $this->optionsBefore[$id]]);
            }
        }
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function keys(string $keys): void
    {
        config(['exment.data_encryption_keys' => $keys]);
        DataKeys::reset();
    }

    protected function encrypted(bool $encrypted): void
    {
        $column = $this->column('text');
        $column->setOption('encrypted', $encrypted ? '1' : '0');
        $column->save();
        System::clearCache();
        System::clearRequestSession();
    }

    protected function table(): CustomTable
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    protected function column(string $name): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $this->table());
        $this->assertInstanceOf(CustomColumn::class, $column);
        return $column;
    }

    /** @param array<string, mixed> $values */
    protected function record(array $values = []): CustomValue
    {
        $record = $this->table()->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $record);
        $record->setValue($values + ['text' => static::SECRET, 'integer' => 1])->save();
        return $this->find($record);
    }

    protected function find(CustomValue $record): CustomValue
    {
        System::clearRequestSession();
        $found = getModelName(static::TABLE)::withTrashed()->find($record->id);
        $this->assertInstanceOf(CustomValue::class, $found);
        return $found;
    }

    /**
     * The encrypted texts of the row in the database, wherever they are (the JSON, a typed column). No plain one is there.
     *
     * @phpstan-impure
     * @return array<int, string>
     */
    protected function stored(CustomValue $record): array
    {
        return $this->ciphers((array)DB::table(getDBTableName($this->table()))->where('id', $record->id)->first());
    }

    /**
     * @param array<string, mixed> $row
     * @return array<int, string>
     */
    protected function ciphers(array $row): array
    {
        $found = [];
        array_walk_recursive($row, function ($value) use (&$found) {
            $json = is_string($value) ? json_decode($value, true) : null;
            foreach (is_array($json) ? $json : [$value] as $v) {
                if (!is_string($v)) {
                    continue;
                }
                $this->assertStringNotContainsString(static::SECRET, $v, 'plain text in the database');
                $this->assertStringNotContainsString(static::OTHER, $v, 'plain text in the database');
                if (EncryptedValue::isEncrypted($v)) {
                    $found[] = $v;
                }
            }
        });
        return array_values(array_unique($found));
    }

    /** a row that is not converted yet, e.g. written by an SQL */
    /** @param array<string, mixed> $values */
    protected function plainRecord(array $values = []): CustomValue
    {
        $this->encrypted(false);
        $record = $this->record($values);
        $this->encrypted(true);
        $this->assertStringContainsString(static::SECRET, strval(json_encode((array)DB::table(getDBTableName($this->table()))->where('id', $record->id)->first())));
        return $this->find($record);
    }

    /** @return array<string, array{0: \Closure(CustomValue): mixed, 1: string, 2: bool}> what writes, the value after it, whether the text in the database stays */
    public static function writes(): array
    {
        return [
            'quietly, another column' => [fn (CustomValue $v) => $v->setValue('integer', 5)->saveQuietly(), self::SECRET, true],
            'quietly, the same value' => [fn (CustomValue $v) => $v->setValue('text', self::SECRET)->saveQuietly(), self::SECRET, true],
            'quietly, a new value' => [fn (CustomValue $v) => $v->setValue('text', self::OTHER)->saveQuietly(), self::OTHER, false],
            'without events' => [fn (CustomValue $v) => $v::withoutEvents(fn () => $v->setValue(['text' => self::OTHER, 'integer' => 5])->save()), self::OTHER, false],
            'quietly, twice' => [function (CustomValue $v) {
                $v->setValue('integer', 5)->saveQuietly();
                $v->setValue('integer', 6)->saveQuietly();
            }, self::SECRET, true],
            'quietly, then with events' => [function (CustomValue $v) {
                $v->setValue('integer', 5)->saveQuietly();
                $v->setValue('integer', 6)->save();
            }, self::SECRET, true],
            'quietly, its masked value' => [fn (CustomValue $v) => $v->setValue('text', '****5678')->saveQuietly(), self::SECRET, true],
            'with events' => [fn (CustomValue $v) => $v->setValue('integer', 5)->save(), self::SECRET, true],
            'the saving event switched off' => [fn (CustomValue $v) => $v->setValue('integer', 5)->disable_saving_event(true)->save(), self::SECRET, true],
            'touch' => [fn (CustomValue $v) => $v->touch(), self::SECRET, true],
            'to the trash and back' => [function (CustomValue $v) {
                $v->delete();
                $v->restore();
            }, self::SECRET, true],
        ];
    }

    /** @param \Closure(CustomValue): mixed $write */
    #[DataProvider('writes')]
    public function testEveryWriteOfARecordIsEncrypted(\Closure $write, string $after, bool $stays): void
    {
        $record = $this->record();
        $before = $this->stored($record);
        $this->assertCount(1, $before);

        $write($record);

        $stored = $this->stored($record);
        $this->assertCount(1, $stored);
        $this->assertSame($stays, $stored === $before);
        $this->assertSame($after, EncryptedValue::decrypt($stored[0]), 'encrypted once');
        // read as before: the record in memory, and read again
        $this->assertSame($after, array_get($record->value, 'text'));
        $this->assertSame($after, $record->getValue('text'));
        $this->assertSame($after, $this->find($record)->getValue('text'));
    }

    /** @return array<string, array{0: bool, 1: string}> the row in the database (plain text or encrypted), the way it is saved */
    public static function rowsAndWays(): array
    {
        $cases = [];
        foreach (['plain' => true, 'encrypted' => false] as $row => $plain) {
            foreach (['form', 'model'] as $way) {
                $cases["$row row, $way"] = [$plain, $way];
            }
        }
        return $cases;
    }

    /**
     * The form of a record shows the value empty and says that it stays when left so: also for a row that is not converted
     * yet (it is written encrypted then).
     */
    #[DataProvider('rowsAndWays')]
    public function testTheFormLeftEmptyKeepsTheValue(bool $plain, string $way): void
    {
        // (a number of its own: the table takes a number once)
        $first = random_int(100000, 900000);
        $sent = [
            'another field changed' => [['text' => null, 'integer' => 5], static::SECRET],
            'nothing changed' => [['text' => null, 'integer' => 0], static::SECRET],
            'an empty text' => [['text' => '', 'integer' => 5], static::SECRET],
            'its masked value sent back' => [['text' => '****5678', 'integer' => 5], static::SECRET],
            'a new value' => [['text' => static::OTHER, 'integer' => 5], static::OTHER],
        ];
        foreach ($sent as $what => [$values, $text]) {
            $first += 10;
            $integer = $first + $values['integer'];
            $values['integer'] = $integer;
            $record = $plain ? $this->plainRecord(['integer' => $first]) : $this->record(['integer' => $first]);
            $last = count($this->revisions($record));
            EncryptedColumns::$formPost = true;
            if ($way === 'form') {
                $this->put(admin_urls('data', static::TABLE, $record->id), ['value' => $values])->assertRedirect()->assertSessionHasNoErrors();
            } else {
                $record->setValue($values)->save();
            }
            EncryptedColumns::$formPost = null;

            // (a save that changes nothing may write nothing: the row stays as it is, for the command)
            if ($what !== 'nothing changed') {
                $this->assertCount(1, $stored = $this->stored($record), $what);
                $this->assertSame($text, EncryptedValue::decrypt($stored[0]), $what);
            }
            $this->assertSame([$text, $integer], [$this->find($record)->getValue('text'), intval($this->find($record)->getValue('integer'))], $what);
            foreach (array_slice($this->revisions($record), $last) as $revision) {
                $this->ciphers($revision);
            }
        }
    }

    /** the rows of a child table in the form of their parent, left empty there */
    #[DataProvider('rowsAndWays')]
    public function testTheChildRowsOfAFormKeepTheirValue(bool $plain, string $way): void
    {
        $child = CustomTable::getEloquent('child_table');
        $parent = CustomTable::getEloquent('parent_table');
        $this->assertInstanceOf(CustomTable::class, $child);
        $this->assertInstanceOf(CustomTable::class, $parent);
        $column = CustomColumn::getEloquent('init_text', $child);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $encrypt = function (bool $on) use ($column) {
            $column->setOption('encrypted', $on ? '1' : '0');
            $column->save();
            System::clearCache();
            System::clearRequestSession();
        };
        // the rows of the child on the form of the parent, with two of their columns
        $block = CustomFormBlock::query()->updateOrCreate(
            ['custom_form_id' => $parent->getPriorityForm()->id, 'form_block_type' => FormBlockType::ONE_TO_MANY, 'form_block_target_table_id' => $child->id],
            ['form_block_view_name' => 'child rows', 'available' => 1]
        );
        foreach (['init_text', 'index_text'] as $order => $name) {
            $target = CustomColumn::getEloquent($name, $child);
            $this->assertInstanceOf(CustomColumn::class, $target);
            CustomFormColumn::query()->updateOrCreate(
                ['custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN, 'form_column_target_id' => $target->id],
                ['row_no' => 1, 'column_no' => 1, 'order' => $order + 1]
            );
        }
        $encrypt(!$plain);
        $of = $parent->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $of);
        $of->setValue(['text' => 'a parent', 'index_text' => 'a', 'odd_even' => 'odd'])->save();
        $row = $child->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $row);
        $row->parent_type = 'parent_table';
        $row->parent_id = $of->id;
        $row->setValue(['text' => 'a', 'init_text' => static::SECRET, 'index_text' => 'a'])->save();
        $encrypt(true);
        $stored = fn (): string => strval(json_encode((array)DB::table(getDBTableName($child))->where('id', $row->id)->first()));
        $this->assertSame($plain, str_contains($stored(), static::SECRET));

        EncryptedColumns::$formPost = true;
        $relation = strval(CustomRelation::getRelationNameByTables('parent_table', 'child_table'));
        $this->put(admin_urls('data', 'parent_table', $of->id), [
            'value' => ['text' => 'a parent', 'index_text' => 'a', 'odd_even' => 'odd'],
            $relation => [$row->id => ['id' => $row->id, 'value' => ['init_text' => $way === 'form' ? '' : null, 'index_text' => 'changed'], '_remove_' => 0]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        EncryptedColumns::$formPost = null;

        System::clearRequestSession();
        $found = getModelName('child_table')::query()->find($row->id);
        $this->assertInstanceOf(CustomValue::class, $found);
        $this->assertSame(['changed', static::SECRET], [$found->getValue('index_text'), $found->getValue('init_text')]);
        $this->assertStringNotContainsString(static::SECRET, $stored());
    }

    /**
     * A value that is only in the history, and not converted yet: the update converts it, also of a row that is empty now,
     * in the trash or gone.
     */
    public function testTheUpdateEncryptsTheHistoryOfAnEmptiedValue(): void
    {
        $records = [];
        foreach (['empty', 'another value', 'in the trash', 'gone'] as $now) {
            $record = $this->plainRecord(['integer' => random_int(100000, 900000)]);
            // an entry of the history that is not converted yet
            $this->encrypted(false);
            $record = $this->find($record);
            $record->setValue('text', null)->save();
            $this->encrypted(true);
            if ($now === 'another value') {
                $this->find($record)->setValue('text', static::OTHER)->save();
            } elseif ($now === 'in the trash') {
                $this->find($record)->delete();
            } elseif ($now === 'gone') {
                DB::table(getDBTableName($this->table()))->where('id', $record->id)->delete();
            }
            $this->assertStringContainsString(static::SECRET, strval(json_encode($this->revisions($record))), $now);
            $records[$now] = $record;
        }

        $told = $this->update();
        $this->assertStringContainsString(static::TABLE . '.text:', $told);
        foreach ($records as $now => $record) {
            $kept = [];
            foreach ($this->revisions($record) as $revision) {
                $kept = array_merge($kept, array_map(fn ($text) => EncryptedValue::decrypt($text), $this->ciphers($revision)));
            }
            $this->assertContains(static::SECRET, $kept, "$now: it can be brought back from the history");
        }
        $this->assertSame('', $this->update());
    }

    /** a program and the API with a token: a value not sent stays, a masked one stays, null or an empty text empties the column on purpose (a page's own request to webapi counts as the form: isFormPost()) */
    #[DataProvider('rowsAndWays')]
    public function testTheApiKeepsOrEmptiesTheValue(bool $plain, string $way): void
    {
        $first = random_int(100000, 900000);
        $sent = [
            'another column' => [['integer' => 5], static::SECRET],
            'its masked value' => [['text' => '****5678', 'integer' => 5], static::SECRET],
            'null' => [['text' => null, 'integer' => 5], ''],
            'an empty text' => [['text' => '', 'integer' => 5], ''],
        ];
        foreach ($sent as $what => [$values, $text]) {
            $first += 10;
            $integer = $first + $values['integer'];
            $values['integer'] = $integer;
            $record = $plain ? $this->plainRecord(['integer' => $first]) : $this->record(['integer' => $first]);
            if ($way === 'form') {
                $this->putJson(admin_urls('webapi', 'data', static::TABLE, $record->id), ['value' => $values])->assertSuccessful();
            } else {
                $record->setValue($values)->save();
            }
            $this->assertCount($text === '' ? 0 : 1, $this->stored($record), $what);
            $this->assertSame([$text, $integer], [strval($this->find($record)->getValue('text')), intval($this->find($record)->getValue('integer'))], $what);
        }
    }

    /** the key is not here: neither the form left empty nor the sentence shown for the value writes over it */
    public function testAValueThatCannotBeReadStays(): void
    {
        $record = $this->record();
        $stored = $this->stored($record);
        $this->keys('k2:' . base64_encode(str_repeat('b', 32)));
        $sentence = EncryptedColumns::masked($this->column('text'), $stored[0]);
        $this->assertSame(strval(exmtrans('encrypted.unreadable')), $sentence);

        EncryptedColumns::$formPost = true;
        $this->find($record)->setValue(['text' => null, 'integer' => 7])->save();
        EncryptedColumns::$formPost = null;
        $this->assertSame($stored, $this->stored($record));
        foreach ([$sentence, strval(trans('exment::exment.encrypted.unreadable', [], 'de')), strval(trans('exment::exment.encrypted.unavailable', [], 'en'))] as $i => $text) {
            $this->find($record)->setValue(['text' => $text, 'integer' => 10 + $i])->save();
            $this->assertSame($stored, $this->stored($record), $text);
            $this->find($record)->setValue(['text' => $text, 'integer' => 20 + $i])->saveQuietly();
            $this->assertSame($stored, $this->stored($record), $text);
        }
        $this->keys('k1:' . base64_encode(str_repeat('a', 32)));
        $this->assertSame([static::SECRET, 22], [$this->find($record)->getValue('text'), intval($this->find($record)->getValue('integer'))]);
        // a text in brackets is a text
        $this->find($record)->setValue('text', '(a note)')->save();
        $this->assertSame('(a note)', $this->find($record)->getValue('text'));
    }

    public function testANewRecordSavedQuietlyIsEncrypted(): void
    {
        $record = $this->table()->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $record);
        $record->setValue(['text' => static::SECRET])->saveQuietly();
        $this->assertCount(1, $this->stored($record));
        $this->assertSame(static::SECRET, $record->getValue('text'));

        // a copy of it
        $found = $this->find($record);
        $copy = $found->replicate(array_values(array_filter(array_keys($found->getAttributes()), fn ($name) => str_starts_with($name, 'column_') || $name === 'laravel_admin_escape')));
        $copy->suuid = short_uuid();
        $copy->saveQuietly();
        $this->assertCount(1, $this->stored($copy));
        $this->assertSame(static::SECRET, $this->find($copy)->getValue('text'));

        // a number given for the text
        $number = $this->table()->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $number);
        $number->setValue(['text' => 9012345678])->saveQuietly();
        $this->assertSame('9012345678', EncryptedValue::decrypt($this->stored($number)[0] ?? ''));
    }

    /** the revision has the encrypted text of the row, not one of its own */
    public function testTheRevisionHasTheTextOfTheRow(): void
    {
        $record = $this->record();
        $record->setValue('text', static::OTHER)->save();
        $revision = DB::table('revisions')->where('revisionable_type', static::TABLE)->where('revisionable_id', $record->id)
            ->where('key', 'value')->orderByDesc('id')->first();
        $this->assertNotNull($revision);
        $this->assertSame($this->stored($record), $this->ciphers(['value' => $revision->new_value]));
        $this->ciphers(['value' => $revision->old_value]);
    }

    /** a row that is not converted yet: read, and converted by the next save or by the command */
    public function testARowInPlainTextIsReadAndEncryptedAgain(): void
    {
        $record = $this->plainRecord();
        $revisions = $this->revisions($record);
        $this->assertSame(static::SECRET, $record->getValue('text'));
        // a save with nothing changed writes nothing (the command finds such a row)
        $record->save();
        $this->assertCount(count($revisions), $this->revisions($record));

        // a change: the history has no plain text, before and after
        $record = $this->plainRecord();
        $last = $this->revisions($record);
        $record->setValue('integer', 7)->save();
        $new = array_slice($this->revisions($record), count($last));
        $this->assertCount(1, $new);
        $this->assertSame($this->stored($record), $this->ciphers($new[0]));

        // to the trash: nothing of the row is written but the history
        $record = $this->plainRecord();
        $last = $this->revisions($record);
        $record->delete();
        foreach (array_slice($this->revisions($record), count($last)) as $revision) {
            $this->ciphers($revision);
        }

        $record = $this->plainRecord();
        $record->setValue('integer', 7)->saveQuietly();
        $this->assertCount(1, $this->stored($record));

        $record = $this->plainRecord();
        $this->command('exment:encrypt-column', ['table' => static::TABLE, 'column' => 'text'])->assertExitCode(0);
        $stored = $this->stored($record);
        $this->assertCount(1, $stored);
        $this->assertSame(static::SECRET, $this->find($record)->getValue('text'));
        // once more: nothing left to do, the text stays
        $this->command('exment:encrypt-column', ['table' => static::TABLE, 'column' => 'text'])->expectsOutput('Encrypted: 0')->assertExitCode(0);
        $this->assertSame($stored, $this->stored($record));
    }

    /** @param array<string, mixed> $options */
    protected function command(string $name, array $options): PendingCommand
    {
        $command = $this->artisan($name, $options);
        $this->assertInstanceOf(PendingCommand::class, $command);
        return $command;
    }

    /** @return array<int, array<string, mixed>> the history of the value, the old and the new json */
    protected function revisions(CustomValue $record): array
    {
        return DB::table('revisions')->where('revisionable_type', static::TABLE)->where('revisionable_id', $record->id)->where('key', 'value')
            ->orderBy('id')->get(['old_value', 'new_value'])->map(fn ($row) => (array)$row)->all();
    }

    /** the command that converts the values not converted yet: the rows, the history, the archive of the deleted rows */
    public function testTheCommandFindsAndEncryptsThePlainValues(): void
    {
        $archives = 'archive of the deleted rows: 1 entries';
        $this->command('exment:encrypt-column', ['--all' => true, '--archives' => true])->run();
        $this->command('exment:encrypt-column', ['--all' => true, '--check' => true])->expectsOutput('Not encrypted: 0')->assertExitCode(0);

        $this->encrypted(false);
        $live = $this->record();
        $trashed = $this->record();
        $trashed->delete();
        $gone = $this->record();
        $archive = \Exceedone\Exment\Model\DeletedArchive::create([
            'custom_table_id' => $this->table()->id, 'custom_table_name' => static::TABLE, 'value_id' => $gone->id, 'value' => TrashPurge::row($gone),
            'children' => [['table_name' => static::TABLE, 'id' => 1, 'value' => ['text' => static::OTHER], 'revisions' => [], 'children' => []]],
            'comments' => [], 'revisions' => TrashPurge::revisions($gone), 'files' => [], 'archived_at' => now(),
        ]);
        $gone->forceDelete();
        $this->encrypted(true);
        $before = [DB::table(getDBTableName($this->table()))->where('id', $live->id)->first(), $this->revisions($live)];

        // found, and nothing changed
        $this->command('exment:encrypt-column', ['--all' => true, '--check' => true])
            ->expectsOutput(static::TABLE . '.text: 2 rows, ' . (count($this->revisions($live)) + count($this->revisions($trashed))) . ' in the history')
            ->expectsOutput($archives . ' (not changed without --archives)')->assertExitCode(0);
        $this->assertEquals($before, [DB::table(getDBTableName($this->table()))->where('id', $live->id)->first(), $this->revisions($live)]);

        $this->command('exment:encrypt-column', ['--all' => true])->assertExitCode(0);
        // the row is not "changed" by it: its dates and the number of the entries of its history stay
        $this->assertSame($before[0]->updated_at, DB::table(getDBTableName($this->table()))->where('id', $live->id)->value('updated_at'));
        $this->assertCount(count($before[1]), $this->revisions($live));
        // the archive only when asked for
        $this->assertStringContainsString(static::OTHER, strval(DB::table('deleted_archives')->where('id', $archive->id)->value('children')));
        $this->command('exment:encrypt-column', ['--all' => true, '--archives' => true])->expectsOutput($archives)->assertExitCode(0);
        foreach ([$live, $trashed] as $record) {
            $this->assertCount(1, $this->stored($record));
            array_map(fn ($revision) => $this->ciphers($revision), $this->revisions($record));
            $this->assertSame(static::SECRET, $this->find($record)->getValue('text'));
        }
        $row = (array)DB::table('deleted_archives')->where('id', $archive->id)->first();
        foreach (['value', 'children', 'revisions'] as $name) {
            $this->assertStringNotContainsString(static::SECRET, strval($row[$name]));
            $this->assertStringNotContainsString(static::OTHER, strval($row[$name]));
        }
        $archive->refresh();
        $this->assertSame(static::SECRET, EncryptedValue::decrypt($archive->value['value']['text']));
        $this->assertSame(static::OTHER, EncryptedValue::decrypt($archive->children[0]['value']['text']));
        $this->assertSame($gone->id, $archive->value['id']);

        $this->command('exment:encrypt-column', ['--all' => true, '--check' => true])->expectsOutput('Not encrypted: 0')->assertExitCode(0);
        // a table or --all
        $this->command('exment:encrypt-column', ['--check' => true])->assertExitCode(1);
        $this->command('exment:encrypt-column', ['table' => static::TABLE, '--check' => true])->expectsOutput('Not encrypted: 0')->assertExitCode(0);
    }

    /** the entries of the logs that are not masked yet: counted by the check, masked when asked for */
    public function testTheCommandCountsAndMasksTheLogs(): void
    {
        $input = ['_token' => '***', 'value' => ['text' => static::SECRET, 'integer' => '5']];
        $id = DB::table('admin_operation_log')->insertGetId([
            'user_id' => 1, 'path' => 'admin/data/' . static::TABLE . '/1', 'method' => 'PUT', 'ip' => '::1', 'input' => json_encode($input), 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
        $other = DB::table('admin_operation_log')->insertGetId([
            'user_id' => 1, 'path' => 'admin/data/custom_value_view_all/1', 'method' => 'PUT', 'ip' => '::1', 'input' => json_encode($input), 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
        $row = fn (int $id) => (array)DB::table('admin_operation_log')->where('id', $id)->first();
        $this->command('exment:encrypt-column', ['--all' => true, '--check' => true])
            ->expectsOutput('operation log: 1 entries (not changed without --logs)')->assertExitCode(0);
        $this->command('exment:encrypt-column', ['--all' => true])->assertExitCode(0);
        $this->assertSame($input, json_decode($row($id)['input'], true));

        $this->command('exment:encrypt-column', ['--all' => true, '--logs' => true])->expectsOutput('operation log: 1 entries')->assertExitCode(0);
        $input['value']['text'] = '***';
        $this->assertSame($input, json_decode($row($id)['input'], true));
        $this->assertSame('2026-01-01 00:00:00', $row($id)['updated_at']);
        $this->assertStringContainsString(static::SECRET, $row($other)['input'], 'a column of the same name of another table');
    }

    /** the rows of an archive come back encrypted */
    public function testTheRowsOfAnArchiveComeBackEncrypted(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $this->assertInstanceOf(CustomTable::class, $table);
        DataArchive::forgetTableExists();
        System::data_archive_driver(ArchiveStore::DRIVER_LOCAL);
        TableRows::savePolicy($table, ['date_column' => 'updated_at', 'older_days' => 0, 'trash_days' => 30]);
        System::clearCache();
        $db = getDBTableName($table);
        $model = $table->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $model);
        $model->setValue('text', static::SECRET)->save();
        DB::table($db)->where('id', $model->id)->update(['updated_at' => '2001-06-01 10:00:00']);
        $archive = DataArchiver::archive(TableRows::keyOf($table), Carbon::parse('2002-01-01'), 1, 1);
        try {
            $this->assertSame(0, DB::table($db)->where('id', $model->id)->count());
            $column = CustomColumn::getEloquent('text', $table);
            $this->assertInstanceOf(CustomColumn::class, $column);
            $column->setOption('encrypted', '1');
            $column->save();
            System::clearCache();
            System::clearRequestSession();

            $this->assertSame(1, DataArchiver::restore($archive, 1));
            $this->assertCount(1, $this->ciphers((array)DB::table($db)->where('id', $model->id)->first()));

            // without a key the rows come back all the same
            DB::table($db)->where('id', $model->id)->delete();
            $this->keys('');
            $this->assertSame(1, DataArchiver::restore($archive, 1));
            $this->assertSame(1, DB::table($db)->where('id', $model->id)->count());
        } finally {
            ArchiveStore::delete(strval($archive->disk), strval($archive->path));
        }
    }

    /** @return array<string, array{0: string}> */
    public static function conversions(): array
    {
        return ['the command' => ['command'], 'switched on' => ['on'], 'switched off' => ['off'], 'a new key' => ['rotate']];
    }

    /** a save of a person between the reading and the writing of a conversion is not lost */
    #[DataProvider('conversions')]
    public function testASaveDuringAConversionIsNotLost(string $how): void
    {
        $record = in_array($how, ['command', 'on'], true) ? $this->plainRecord() : $this->record();
        if ($how === 'off') {
            $this->encrypted(false);
        } elseif ($how === 'rotate') {
            $this->keys('k2:' . base64_encode(str_repeat('b', 32)) . ',k1:' . base64_encode(str_repeat('a', 32)));
        }
        $db = getDBTableName($this->table());
        $saved = false;
        DB::listen(function ($query) use (&$saved, $record, $db) {
            // the rows were read for the conversion
            if (!$saved && str_contains($query->sql, $db) && str_contains($query->sql, 'value') && str_contains($query->sql, 'order by')) {
                $saved = true;
                $this->find($record)->setValue(['text' => static::OTHER, 'integer' => 77])->save();
            }
        });
        if ($how === 'command') {
            $this->command('exment:encrypt-column', ['table' => static::TABLE, 'column' => 'text'])->assertExitCode(0);
        } elseif ($how === 'rotate') {
            $this->command('exment:data-key', ['action' => 'rotate'])->assertExitCode(0);
        } else {
            // the job of the screen of the column
            (new EncryptColumnJob($this->column('text')->id, $how === 'on'))->handle();
        }
        $this->assertTrue($saved);
        $found = $this->find($record);
        $this->assertSame([static::OTHER, 77], [$found->getValue('text'), intval($found->getValue('integer'))]);
        if ($how === 'off') {
            $row = strval(json_encode((array)DB::table($db)->where('id', $record->id)->first()));
            $this->assertStringNotContainsString(EncryptedValue::PREFIX, $row);
        } else {
            $stored = $this->stored($record);
            $this->assertCount(1, $stored);
            $this->assertSame($how === 'rotate' ? 'k2' : 'k1', EncryptedValue::keyId($stored[0]));
        }
    }

    /** with a key that is not the one of the values, nothing is written */
    public function testAnotherKeyChangesNothing(): void
    {
        $this->record();
        $record = $this->plainRecord();
        $row = fn () => DB::table(getDBTableName($this->table()))->where('id', $record->id)->first();
        $before = $row();
        foreach (['k1', 'k2'] as $id) {
            $this->keys($id . ':' . base64_encode(str_repeat('z', 32)));
            $this->command('exment:encrypt-column', ['--all' => true])->assertExitCode(1);
            $this->command('exment:encrypt-column', ['--all' => true, '--archives' => true])->assertExitCode(1);
            $this->assertStringContainsString('is not the one of the values', $this->update());
            $this->assertEquals($before, $row());
        }
    }

    /** the update does the same: one line with the counts, nothing when there is nothing, never an error */
    /** @return array<int, CustomValue> records whose history is not converted yet (two entries each) */
    protected function recordsWithAPlainHistory(int $count): array
    {
        $this->encrypted(false);
        $records = [];
        for ($i = 0; $i < $count; $i++) {
            $record = $this->record(['integer' => random_int(100000, 900000)]);
            $record->setValue('text', static::OTHER)->save();
            $records[] = $record;
        }
        $this->encrypted(true);
        return $records;
    }

    /** @return array{phase: string, after: int, done: bool, converted: int, unreadable: int, tooLong: array<int, int>} one part of the history, from the first of a record on */
    protected function convertTheHistory(CustomValue $record): array
    {
        $first = DB::table('revisions')->where('revisionable_type', static::TABLE)->where('revisionable_id', $record->id)->min('id');
        return ColumnConverter::step($this->table(), 'text', true, ColumnConverter::PHASE_REVISIONS, intval($first) - 1);
    }

    /** the history is written together, not with a commit for each entry of it */
    public function testTheHistoryIsWrittenInOneTransaction(): void
    {
        $records = $this->recordsWithAPlainHistory(3);
        $outside = DB::transactionLevel();
        $begun = 0;
        $levels = [];
        Event::listen(TransactionBeginning::class, function () use (&$begun) {
            $begun++;
        });
        DB::listen(function ($query) use (&$levels) {
            if (str_starts_with($query->sql, 'update `revisions`')) {
                $levels[] = DB::transactionLevel();
            }
        });
        $result = $this->convertTheHistory($records[0]);
        $this->assertGreaterThanOrEqual(6, count($levels));
        $this->assertSame([$outside + 1], array_values(array_unique($levels)));
        $this->assertSame(1, $begun);
        // each entry has a new text, all but the first an old one too
        $this->assertGreaterThanOrEqual(9, $result['converted']);
        foreach ($records as $record) {
            foreach ($this->revisions($record) as $revision) {
                $this->assertNotCount(0, $this->ciphers($revision));
            }
        }
    }

    /** an entry of the history changed or deleted by somebody else since it was read */
    public function testAnEntryOfTheHistoryChangedMeanwhileIsNotLost(): void
    {
        $record = $this->recordsWithAPlainHistory(1)[0];
        $other = $this->recordsWithAPlainHistory(1)[0];
        $ids = DB::table('revisions')->where('revisionable_type', static::TABLE)->whereIn('revisionable_id', [$record->id, $other->id])->where('key', 'value')->orderBy('id')->pluck('id')->all();
        $this->assertGreaterThanOrEqual(4, count($ids));
        $done = false;
        DB::listen(function ($query) use (&$done, $ids) {
            if (!$done && str_contains($query->sql, '`revisions`') && str_contains($query->sql, 'limit')) {
                $done = true;
                DB::table('revisions')->where('id', $ids[1])->update(['new_value' => json_encode(['text' => 'changed meanwhile', 'integer' => 99])]);
                DB::table('revisions')->where('id', $ids[2])->delete();
            }
        });
        $this->convertTheHistory($record);
        $this->assertTrue($done);
        $changed = json_decode(strval(DB::table('revisions')->where('id', $ids[1])->value('new_value')), true);
        $this->assertSame(['changed meanwhile', 99], [EncryptedValue::decrypt($changed['text']), $changed['integer']]);
        $this->assertFalse(DB::table('revisions')->where('id', $ids[2])->exists());
        foreach (array_merge($this->revisions($record), $this->revisions($other)) as $revision) {
            $this->assertNotCount(0, $this->ciphers($revision));
        }
    }

    /** the database broke the part off for the save of somebody else: the whole part once more, each text encrypted once */
    public function testAPartOfTheHistoryBrokenOffIsWrittenAgain(): void
    {
        // the part is written again only outside a transaction of the caller: this test takes its rows away itself
        while (DB::transactionLevel() > 0) {
            DB::commit();
        }
        $records = [];
        try {
            $records = $this->recordsWithAPlainHistory(2);
            $updates = 0;
            DB::connection()->beforeExecuting(function ($query) use (&$updates) {
                if (str_starts_with($query, 'update `revisions`') && ++$updates === 3) {
                    throw new \RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
                }
            });
            $this->convertTheHistory($records[0]);
            $this->assertGreaterThanOrEqual(3 + 4, $updates, 'two were written, the third broke it off, then all of them again');
            foreach ($records as $record) {
                foreach ($this->revisions($record) as $revision) {
                    foreach ($this->ciphers($revision) as $text) {
                        $this->assertContains(EncryptedValue::decrypt($text), [static::SECRET, static::OTHER], 'encrypted once');
                    }
                }
            }
        } finally {
            foreach ($records as $record) {
                DB::table('revisions')->where('revisionable_type', static::TABLE)->where('revisionable_id', $record->id)->delete();
                DB::table(getDBTableName($this->table()))->where('id', $record->id)->delete();
            }
            $this->encrypted(false);
            DB::beginTransaction();
        }
    }

    /** @return array<string, array{0: string}> */
    public static function sqlModes(): array
    {
        return ['not strict (as Exment sets it)' => ['NO_ENGINE_SUBSTITUTION'], 'strict' => ['STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION']];
    }

    /** an encrypted text that is too long for the column of the history: left as it is and told, the others are encrypted */
    #[DataProvider('sqlModes')]
    public function testAnEntryTooLongForTheHistoryIsLeftAndTold(string $mode): void
    {
        $this->command('exment:encrypt-column', ['--all' => true])->run();
        $before = strval(DB::selectOne('select @@session.sql_mode as m')->m);
        DB::statement('set session sql_mode = ?', [$mode]);
        try {
            $records = $this->recordsWithAPlainHistory(3);
            $id = intval(DB::table('revisions')->where('revisionable_type', static::TABLE)->where('revisionable_id', $records[1]->id)->where('key', 'value')->max('id'));
            $long = strval(json_encode(['text' => 'LONG' . str_repeat('x', 40000), 'integer' => 7]));
            // Japanese as Exment writes it, and as another program may have written it (fewer bytes before than after)
            $japanese = strval(json_encode(['text' => str_repeat('あ', 10000)]));
            $raw = strval(json_encode(['text' => str_repeat('あ', 15000)], JSON_UNESCAPED_UNICODE));
            $entry = fn (string $old, string $new) => DB::table('revisions')->insertGetId([
                'suuid' => short_uuid(), 'revisionable_type' => static::TABLE, 'revisionable_id' => $records[1]->id, 'revision_no' => 9,
                'key' => 'value', 'old_value' => $old, 'new_value' => $new, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('revisions')->where('id', $id)->update(['old_value' => json_encode(['text' => static::SECRET]), 'new_value' => $long]);
            $fits = $entry($japanese, $japanese);
            $rawId = $entry($raw, strval(json_encode(['text' => static::OTHER])));
            $name = static::TABLE . '.text';
            $value = fn (int $id, string $field) => strval(DB::table('revisions')->where('id', $id)->value($field));

            // the check says which ones cannot be encrypted, and why
            $this->command('exment:encrypt-column', ['--all' => true, '--check' => true])
                ->expectsOutputToContain("(revisions.id: {$id}, {$rawId})")->assertExitCode(0);

            foreach ([1, 2] as $time) {
                $position = null;
                $tooLong = [];
                $found = PlainValues::run(null, null, true, null, $position, $tooLong);
                $this->assertSame([$name => [$id, $rawId]], $tooLong, "time {$time}");
                $this->assertNull($position);
                $time === 1 ? $this->assertGreaterThanOrEqual(6, $found[$name]['revisions']) : $this->assertSame([], $found);
                // as it was, to the last character; the other text of the same entry is encrypted
                $this->assertSame($long, $value($id, 'new_value'));
                $this->assertSame($raw, $value($rawId, 'old_value'));
                $this->assertSame(static::SECRET, EncryptedValue::decrypt(json_decode($value($id, 'old_value'), true)['text']));
                $this->assertSame(static::OTHER, EncryptedValue::decrypt(json_decode($value($rawId, 'new_value'), true)['text']));
                foreach (['old_value', 'new_value'] as $field) {
                    $this->assertSame(str_repeat('あ', 10000), EncryptedValue::decrypt(json_decode($value($fits, $field), true)['text']));
                }
                foreach ([$records[0], $records[2]] as $record) {
                    foreach ($this->revisions($record) as $revision) {
                        $this->assertNotCount(0, $this->ciphers($revision));
                    }
                }
            }

            // each update tells them again and comes to its end; no value is shown
            foreach ([1, 2] as $time) {
                $told = $this->update();
                $this->assertStringContainsString("{$name}: 2 entries of the history were left as they are", $told);
                $this->assertStringContainsString("(revisions.id: {$id}, {$rawId})", $told);
                $this->assertStringNotContainsString('LONG', $told);
                $this->assertStringNotContainsString('are encrypted now', $told);
                $this->assertStringNotContainsString('not all rows were looked at', $told);
                $this->assertEmpty(System::encrypted_values_position());
            }

            // away when the entries are deleted
            DB::table('revisions')->whereIn('id', [$id, $rawId])->delete();
            $this->assertStringNotContainsString('left as they are', $this->update());
        } finally {
            DB::statement('set session sql_mode = ?', [$before]);
        }
    }

    /** the size is the one the column has in the database of the site */
    public function testTheSizeOfAColumnIsReadFromTheDatabase(): void
    {
        $history = new ColumnSize(DB::connection(), 'revisions');
        $this->assertTrue($history->fits('new_value', str_repeat('x', 65535)));
        $this->assertFalse($history->fits('new_value', str_repeat('x', 65536)));
        $this->assertFalse($history->fits('new_value', str_repeat('あ', 21846)), 'bytes, not characters');
        $this->assertFalse($history->fits('via', str_repeat('x', 17)));
        // no size: JSON, a number, a column there is not
        $this->assertTrue($history->fits('id', str_repeat('x', 70000)));
        $this->assertTrue((new ColumnSize(DB::connection(), getDBTableName($this->table())))->fits('value', str_repeat('x', 70000)));
        $this->assertTrue($history->fits('none', str_repeat('x', 70000)));
    }

    /** a log that is full: the mask is longer than the value it is for */
    #[DataProvider('sqlModes')]
    public function testAFullLogIsMaskedToo(string $mode): void
    {
        $before = strval(DB::selectOne('select @@session.sql_mode as m')->m);
        DB::statement('set session sql_mode = ?', [$mode]);
        try {
            $this->encrypted(true);
            $input = ['value' => ['text' => 'a', 'textarea' => '']];
            $input['value']['textarea'] = str_repeat('/', 65535 - strlen(strval(json_encode($input, JSON_UNESCAPED_SLASHES))));
            $id = DB::table('admin_operation_log')->insertGetId([
                'user_id' => 1, 'path' => 'admin/data/' . static::TABLE . '/1', 'method' => 'PUT', 'ip' => '::1', 'input' => json_encode($input, JSON_UNESCAPED_SLASHES), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->command('exment:encrypt-column', ['--all' => true, '--logs' => true])->assertExitCode(0);
            $masked = json_decode(strval(DB::table('admin_operation_log')->where('id', $id)->value('input')), true);
            $this->assertSame('', $masked['value']['text'] ?? null);
            $this->assertSame($input['value']['textarea'], $masked['value']['textarea']);
        } finally {
            DB::statement('set session sql_mode = ?', [$before]);
        }
    }

    /** a worker that started before the table was made: it does not know the name of the table for the class of its rows */
    public function testAWorkerOlderThanTheTableConvertsTheHistory(): void
    {
        $map = Relation::morphMap();
        try {
            // the history of a row, with the name of the table and (written by such a worker) with the class
            $this->encrypted(false);
            $record = $this->record(['integer' => random_int(100000, 900000)]);
            $record->setValue('text', static::OTHER)->save();
            $class = get_class($record);
            Relation::morphMap(array_diff($map, [$class]), false);
            $this->assertSame($class, $record->getMorphClass());
            $this->find($record)->setValue('text', static::SECRET)->save();
            $history = fn () => DB::table('revisions')->whereIn('revisionable_type', [static::TABLE, $class])->where('revisionable_id', $record->id)->where('key', 'value')->get(['revisionable_type', 'old_value', 'new_value']);
            // the part of the job with this row, then the one with its history
            $convert = function (bool $encrypt) use ($record, $class) {
                $first = DB::table('revisions')->whereIn('revisionable_type', [static::TABLE, $class])->where('revisionable_id', $record->id)->min('id');
                foreach ([ColumnConverter::PHASE_ROWS => $record->id, ColumnConverter::PHASE_REVISIONS => $first] as $phase => $id) {
                    (new EncryptColumnJob($this->column('text')->id, $encrypt, $phase, intval($id) - 1))->handle();
                }
            };
            $this->assertSame([static::TABLE, $class], $history()->pluck('revisionable_type')->unique()->sort()->reverse()->values()->all());

            $this->encrypted(true);
            $convert(true);
            foreach ($history() as $revision) {
                $this->assertNotCount(0, $this->ciphers((array)$revision));
            }
            $this->assertSame(['k1'], array_values(array_unique(DataKeyCheck::usedIds())));

            // turned off again: plain text, the history too
            $this->encrypted(false);
            $convert(false);
            $this->assertStringNotContainsString(EncryptedValue::PREFIX, strval(json_encode($history())));
        } finally {
            Relation::morphMap($map, false);
        }
    }

    public function testTheUpdateEncryptsThePlainValues(): void
    {
        $this->command('exment:encrypt-column', ['--all' => true])->run();
        $this->assertSame('', $this->update());

        $record = $this->plainRecord();
        config(['exment.update_encrypts_plain_values' => false]);
        $this->assertSame('', $this->update());
        config(['exment.update_encrypts_plain_values' => true]);
        $this->keys('');
        $this->assertStringContainsString('exment:encrypt-column --all', $this->update());
        $this->assertStringContainsString(static::SECRET, strval(json_encode(DB::table(getDBTableName($this->table()))->where('id', $record->id)->first())));

        $this->keys('k1:' . base64_encode(str_repeat('a', 32)));
        $told = $this->update();
        $this->assertStringContainsString(static::TABLE . '.text: 1 rows', $told);
        $this->assertStringNotContainsString(static::SECRET, $told);
        $this->assertCount(1, $this->stored($record));
        $this->assertSame('', $this->update());

        // no encrypted column: nothing is said, with or without a key
        $this->encrypted(false);
        $this->keys('');
        $this->assertSame('', $this->update());
    }

    /** @phpstan-impure what the update says (the data between two calls differs) */
    private function update(): string
    {
        $command = new UpdateCommand();
        $command->setLaravel($this->app);
        $output = new BufferedOutput();
        $command->setOutput(new OutputStyle(new ArrayInput([]), $output));
        $command->encryptPlainValues();
        return trim($output->fetch());
    }

    /** the time of an update is limited: a part is looked at and repaired, and the next update goes on there */
    public function testTheUpdateStopsInTimeAndGoesOn(): void
    {
        $this->command('exment:encrypt-column', ['--all' => true])->run();
        PlainValues::keepPosition(null);
        $record = $this->plainRecord();
        // time for one part only, each time: every one of them gets further
        $position = null;
        $places = [];
        do {
            PlainValues::run(null, null, true, microtime(true) - 1, $position);
            $places[] = $position;
            if (count($places) === 1) {
                $this->assertCount(1, $this->stored($record), 'the part that was looked at is repaired');
                $this->assertGreaterThan(0, PlainValues::count($this->table())['text']['revisions']);
            }
        } while ($position !== null && count($places) < 100);
        $this->assertNull($position);
        $this->assertGreaterThan(1, count($places));
        $this->assertSame($places, array_values(array_unique($places)));
        $this->assertSame(['rows' => 0, 'revisions' => 0], PlainValues::count($this->table())['text']);

        // kept between two updates, with the columns it was for
        PlainValues::keepPosition('5:rows:100');
        $this->assertSame('5:rows:100', PlainValues::position());
        $column = $this->column('email');
        $column->setOption('encrypted', '1');
        $column->save();
        System::clearCache();
        System::clearRequestSession();
        $this->assertNull(PlainValues::position());
        // not converted before that place: found all the same
        $record = $this->plainRecord();
        $last = intval(collect(PlainValues::tables())->max('id'));
        PlainValues::keepPosition($last . ':revisions:' . intval(DB::table('revisions')->max('id')));
        $this->assertStringContainsString('.text: 1 rows', $this->update());
        $this->assertCount(1, $this->stored($record));
        // an update that comes to the end forgets the place
        $this->assertEmpty(System::encrypted_values_position());
    }

    /** the calendar gives the values of the records as the API does */
    public function testTheCalendarMasksTheValue(): void
    {
        $record = $this->record(['date' => '2026-10-10']);
        $calendar = CustomView::create([
            'custom_table_id' => $this->table()->id, 'view_view_name' => 'enc calendar', 'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::CALENDAR,
        ]);
        $column = new CustomViewColumn();
        $column->custom_view_id = $calendar->id;
        $column->view_column_type = ConditionType::COLUMN;
        $column->view_column_table_id = $this->table()->id;
        $column->view_column_target_id = $this->column('date')->id;
        $column->order = 1;
        $column->save();
        $url = admin_urls('webapi', 'data', static::TABLE, 'calendar') . '?view=' . $calendar->suuid . '&start=2026-10-01&end=2026-11-01';
        foreach ([false, true] as $value) {
            config(['exment.calendar_data_get_value' => $value]);
            $body = strval($this->get($url, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->baseResponse->getContent());
            $task = collect((array)json_decode($body, true))->first(fn ($task) => array_get($task, 'id') == $record->id);
            $this->assertSame('****5678', array_get($task, 'value.text'));
            $this->assertStringNotContainsString(static::SECRET, $body);
        }
    }

    /** what leaves Exment, or is kept in a log, has the masked value */
    /** the cards of a board are in the source of the page, with the values the browser sorts and searches by */
    public function testTheBoardMasksTheValue(): void
    {
        $record = $this->record(['integer' => random_int(100000, 900000)]);
        $view = CustomView::create([
            'custom_table_id' => $this->table()->id, 'view_view_name' => 'a board', 'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::KANBAN,
            'options' => [
                'kanban_group_column_id' => $this->column('select')->id, 'kanban_title_column_id' => $this->column('text')->id,
                'kanban_labels_column_id' => $this->column('text')->id, 'kanban_max_count' => 2000,
            ],
        ]);
        foreach (['text', 'integer'] as $order => $name) {
            CustomViewColumn::create(['custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $this->table()->id,
                'view_column_target_id' => $this->column($name)->id, 'order' => $order + 1]);
        }
        System::clearRequestSession();
        $content = strval($this->get(admin_urls('data', static::TABLE) . '?view=' . $view->suuid)->assertOk()->getContent());
        $this->assertStringContainsString('data/' . static::TABLE . '/' . $record->id, stripslashes($content), 'its card is there');
        $this->assertStringContainsString('****5678', $content);
        $this->assertStringNotContainsString(static::SECRET, $content);
        $this->assertStringNotContainsString('enc:v1:', $content);
    }

    /** @return array<string, array{0: string, 1: string}> the table of the board, the other table */
    public static function otherTables(): array
    {
        return ['a parent' => ['child_table', 'parent_table'], 'a linked record' => ['child_table_select', 'parent_table_select']];
    }

    /** a column of another table on the card (the parent, a linked record): masked in the source of the page too */
    #[DataProvider('otherTables')]
    public function testTheBoardMasksAColumnOfAnotherTable(string $tableName, string $otherName): void
    {
        $table = CustomTable::getEloquent($tableName);
        $other = CustomTable::getEloquent($otherName);
        $this->assertInstanceOf(CustomTable::class, $table);
        $this->assertInstanceOf(CustomTable::class, $other);
        $secret = CustomColumn::getEloquent('init_text', $other);
        $this->assertInstanceOf(CustomColumn::class, $secret);
        $secret->setOption('encrypted', '1');
        $secret->save();
        $group = CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => 'zz_state', 'column_view_name' => 'state', 'column_type' => ColumnType::SELECT, 'options' => ['select_item' => "a\nb"]]);
        System::clearCache();
        System::clearRequestSession();
        $link = $table->custom_columns->first(fn ($column) => $column->column_type === ColumnType::SELECT_TABLE && $column->select_target_table?->id == $other->id);
        $of = $other->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $of);
        $of->setValue(['text' => 'the other', 'init_text' => static::SECRET, 'index_text' => 'a', 'odd_even' => 'odd'])->save();
        $row = CustomTable::getEloquent($tableName)?->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $row);
        if (isset($link)) {
            $row->setValue($link->column_name, $of->id);
        } else {
            $row->parent_type = $otherName;
            $row->parent_id = $of->id;
        }
        $row->setValue(['text' => 'the card', 'index_text' => 'a', 'zz_state' => 'a'])->save();

        $view = CustomView::create([
            'custom_table_id' => $table->id, 'view_view_name' => 'a board', 'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::KANBAN,
            'options' => ['kanban_group_column_id' => $group->id, 'kanban_max_count' => 2000],
        ]);
        CustomViewColumn::create(['custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $other->id,
            'view_column_target_id' => $secret->id, 'order' => 1, 'options' => ['view_pivot_column_id' => $link->id ?? 'parent_id', 'view_pivot_table_id' => $table->id]]);
        try {
            System::clearRequestSession();
            $content = strval($this->get(admin_urls('data', $tableName) . '?view=' . $view->suuid)->assertOk()->getContent());
            $this->assertStringContainsString('data/' . $tableName . '/' . $row->id, stripslashes($content), 'its card is there');
            $this->assertStringContainsString('****5678', $content);
            $this->assertStringNotContainsString(static::SECRET, $content);
            $this->assertStringNotContainsString('enc:v1:', $content);
        } finally {
            // see tearDown(): what the test made stays then, and goes here
            $view->delete();
            $row->forceDelete();
            $of->forceDelete();
            $group->delete();
        }
    }

    public function testTheWebhookAndTheLogHaveNoPlainText(): void
    {
        $record = $this->record();
        $payload = JsonWebhook::payload('1', null, ['webhook_columns' => [$this->column('text')->id, $this->column('integer')->id]], $record, $this->table(), [], null, null);
        $this->assertSame('****5678', ((array)$payload['record']['values'])['text']);
        $this->assertEquals(1, ((array)$payload['record']['values'])['integer']);

        // empty: nothing to mask
        $empty = $this->record(['text' => null]);
        $payload = JsonWebhook::payload('1', null, ['webhook_columns' => [$this->column('text')->id]], $empty, $this->table(), [], null, null);
        $this->assertNull(((array)$payload['record']['values'])['text']);

        LogPrivacy::$storeInput = true;
        try {
            foreach (['admin/data/' . static::TABLE . '/1', 'admin/api/data/' . static::TABLE] as $path) {
                $kept = LogOperation::maskInputArray(['value' => ['text' => static::SECRET, 'integer' => '5']], $path);
                $this->assertSame(['text' => '***', 'integer' => '5'], $kept['value']);
            }
            $kept = LogOperation::maskInputArray(['table' => static::TABLE, 'values' => ['text' => static::SECRET]], 'mcp');
            $this->assertSame('***', $kept['values']['text']);
            $this->assertSame('x', LogOperation::maskInputArray(['text' => 'x'], 'admin/data/no_such_table')['text']);
        } finally {
            LogPrivacy::$storeInput = null;
        }
    }

    /** without a key nothing is written: never the plain text */
    public function testWithoutAKeyAQuietSaveIsRefused(): void
    {
        $record = $this->record();
        $before = $this->stored($record);
        $record->setValue('text', static::OTHER);
        $this->keys('');
        try {
            $record->saveQuietly();
            $this->fail('saved without a key');
        } catch (\RuntimeException $e) {
            $this->assertSame($before, $this->stored($record));
        }
    }

    /** exment:fix-decimal-notation saves the rows without events */
    public function testTheCommandOfTheDecimalsKeepsTheEncryption(): void
    {
        $record = $this->record(['decimal' => '0.5']);
        $before = $this->stored($record);
        $db = getDBTableName($this->table());
        // as 7.3.17 to 7.3.19 wrote a small decimal
        DB::table($db)->where('id', $record->id)->update(['value->decimal' => '5.0E-1']);
        $this->command('exment:fix-decimal-notation', ['table' => static::TABLE])->run();
        $this->assertSame($before, $this->stored($record));
        $this->assertSame(static::SECRET, $this->find($record)->getValue('text'));
    }

    /** the deletion of old attachments writes the value of the record itself */
    public function testTheDeletionOfAttachmentsKeepsTheEncryption(): void
    {
        $record = $this->record();
        $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'body', static::TABLE, 'enc-col.txt')
            ->saveCustomValue($record->id, $this->column('file'), $this->table());
        try {
            $record->setValue('file', $file->path)->save();
            $before = $this->stored($record);
            (new AttachmentCleanup($this->table(), [AttachmentCleanup::KIND_COLUMN]))->execute(1);
            $this->assertNull(array_get($this->find($record)->value, 'file'));
            $this->assertSame($before, $this->stored($record));
        } finally {
            Storage::disk(config('admin.upload.disk'))->delete($file->path);
        }
    }

    /** the archive of a row deleted for good is in the database too */
    public function testTheArchiveOfADeletedRowIsEncrypted(): void
    {
        $record = $this->record();
        $row = TrashPurge::row($record);
        $this->assertSame($this->stored($record), $this->ciphers($row));
        $this->assertSame(static::SECRET, EncryptedColumns::decryptValues($row['value'], $this->table())['text']);
    }
}
