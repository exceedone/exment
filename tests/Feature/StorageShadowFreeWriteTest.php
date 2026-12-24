<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DataArchive;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\ValueBulkWriter;
use Exceedone\Exment\Services\DataArchive\ArchiveStore;
use Exceedone\Exment\Services\DataArchive\DataArchiver;
use Exceedone\Exment\Services\DataArchive\TableArchiver;
use Exceedone\Exment\Services\DataArchive\TableRows;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalOnlyDefault;
use Exceedone\Exment\Services\Storage\StorageBulkWrite;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The writes of a table whose JSON `value` keeps no copy of the single-valued columns (StorageState::CLEANED): a save
 * through the model, the form, the API and the import, and the set-based writes, put the single-valued columns in
 * their typed columns and value_original only; the multi-valued column stays in the JSON; the public value (the model,
 * getValue, the API, the CSV) is the same as on a table that keeps the copy. The check of a row changed outside
 * Exment, and an archive of such a table and its restore. The same writes on a table that reads physical
 * (PHYSICAL_READ, every table of today) still keep the JSON copy.
 *
 * No code enters CLEANED yet: the test puts the table there itself (toCleaned()), right after it reads physical,
 * before it has rows.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageShadowFreeWriteTest extends ApiTestBase
{
    use IsolatedStorageFixture;

    /** @var array<string, array{0: string, 1: array<string, mixed>}> name => type, options (single-valued) */
    private const SINGLE = [
        'text' => [ColumnType::TEXT, []],
        'int' => [ColumnType::INTEGER, []],
        'dec' => [ColumnType::DECIMAL, ['decimal_digit' => '2']],
        'day' => [ColumnType::DATE, []],
        'dt' => [ColumnType::DATETIME, []],
        'sel' => [ColumnType::SELECT, ['select_item' => "a\nb\nc"]],
        'email' => [ColumnType::EMAIL, []],
        'yesno' => [ColumnType::YESNO, []],
        'usr' => [ColumnType::USER, []],
    ];

    /** @var array<string, array{0: string, 1: array<string, mixed>}> the multi-valued column: stays in the JSON */
    private const MULTI = [
        'tags' => [ColumnType::SELECT, ['select_item' => "a\nb\nc", 'multiple_enabled' => '1']],
    ];

    /** @var array<string, mixed> the values of a row (the save may write "0012" as 12: both tables are compared) */
    private const VALUES = [
        'text' => 'Alpha', 'int' => '0012', 'dec' => '1.50', 'day' => '2024-01-02', 'dt' => '2024-01-02 03:04:05',
        'sel' => 'b', 'yesno' => '1', 'usr' => 1, 'tags' => ['a', 'b'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync']);
    }

    /**
     * A save through the model (new, the value given in part, setValue twice on the same instance): no JSON copy, the
     * typed columns and value_original hold the values, the public value is that of the table with the copy, and the
     * revision has the whole value before.
     */
    public function testAModelSaveWritesTheTypedColumnsOnly(): void
    {
        $tables = $this->bothTables('hyb_sfm_');
        $ids = [];
        foreach ($tables as $mode => $table) {
            /** @var CustomValue $model */
            $model = $table->getValueModel();
            $model->setValue(self::VALUES)->save();
            $ids[$mode]['new'] = (int)$model->id;
            $this->assertSame('Alpha', $model->getValue('text'), "$mode: the value in memory after the save");
            // the same instance saved again: the row as stored is what it was loaded with (not a row changed outside)
            $model->setValue('text', 'Again')->save();
            $model->setValue('dec', '2.50')->save();

            // longer than its typed column (varchar 255): kept in value_original
            /** @var CustomValue $model */
            $model = $table->getValueModel();
            $model->setValue(self::VALUES + ['email' => self::longEmail()])->save();
            $id = (int)$model->id;
            $ids[$mode]['partial'] = $id;
            // only one column given: the others are kept (taken from the typed columns where there is no copy)
            $table = $this->freshTable($table->table_name);
            /** @var CustomValue $model */
            $model = $table->getValueModel()->find($id);
            $model->value = ['text' => 'Changed', 'tags' => ['c']];
            $model->save();

            $revision = DB::table('revisions')->where('revisionable_id', $id)->where('key', 'value')
                ->where('revisionable_type', $model->getMorphClass())->orderByDesc('id')->first();
            $this->assertNotNull($revision, "$mode: a revision is kept");
            $old = json_decode((string)$revision->old_value, true);
            $this->assertIsArray($old);
            $this->assertSame('Alpha', $old['text'] ?? null, "$mode: the revision has the whole value before");
            $this->assertArrayHasKey('int', $old, "$mode: the revision has the whole value before");
            $this->assertSame(self::longEmail(), $old['email'] ?? null, "$mode: the revision has the whole value before");
            $new = json_decode((string)$revision->new_value, true);
            $this->assertIsArray($new);
            $this->assertSame('Changed', $new['text'] ?? null, "$mode: the revision has the whole value after");
            $this->assertSame('b', $new['sel'] ?? null, "$mode: the revision has the whole value after");
        }
        $this->assertStoredAndPublic($tables, $ids);
        $this->assertSame('Again', $this->publicOf($tables['cleaned'], $ids['cleaned']['new'])['value']['text']);
        $this->assertEquals(2.5, floatval($this->publicOf($tables['cleaned'], $ids['cleaned']['new'])['value']['dec']));
        $this->assertSame('Changed', $this->publicOf($tables['cleaned'], $ids['cleaned']['partial'])['value']['text']);
        $this->assertSame(self::longEmail(), $this->publicOf($tables['cleaned'], $ids['cleaned']['partial'])['value']['email']);
        $original = json_decode((string)DB::table(getDBTableName($tables['cleaned']))->where('id', $ids['cleaned']['partial'])->value(PhysicalNaming::VALUE_ORIGINAL), true);
        $this->assertSame(self::longEmail(), is_array($original) ? ($original['email'] ?? null) : null, 'value_original holds the value its typed column cannot');
    }

    /** A save through the form, the API and the import of a file. */
    public function testTheFormTheApiAndTheImportWriteTheTypedColumnsOnly(): void
    {
        $tables = $this->bothTables('hyb_sff_');
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $ids = [];
        foreach ($tables as $mode => $table) {
            $db = getDBTableName($table);

            // the form (its page first: the default form of the table is made there)
            $this->asAdmin();
            $this->get(admin_urls('data', $table->table_name, 'create'))->assertOk();
            System::clearRequestSession();
            $form = \Exceedone\Exment\Model\CustomForm::getDefault($table);
            System::clearRequestSession();
            $this->forgetControllers();
            $response = $this->post(admin_urls('data', $table->table_name), ['formid' => $form->suuid, 'value' => [
                'text' => 'Form', 'int' => '0012', 'dec' => '1.50', 'day' => '2024-01-02', 'sel' => 'b', 'tags' => ['a', 'c'],
            ]]);
            $id = (int)DB::table($db)->max('id');
            $this->assertGreaterThan(0, $id, "$mode: the form saved a row (" . $response->getStatusCode() . ' ' . strval($response->headers->get('Location')) . ')');
            $this->assertSame('Form', $this->publicOf($table, $id)['value']['text'] ?? null, "$mode: the form saved the row");
            $ids[$mode]['form'] = $id;

            // the API
            System::clearRequestSession();
            $this->forgetControllers();
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])
                ->post(exment_api_urls('api', 'data', $table->table_name), ['value' => self::VALUES]);
            $this->assertContains($response->getStatusCode(), [200, 201], "$mode: the API saved the row");
            $this->flushHeaders();
            $id = (int)DB::table($db)->max('id');
            $this->assertSame('Alpha', $this->publicOf($table, $id)['value']['text'] ?? null, "$mode: the API saved the row");
            $ids[$mode]['api'] = $id;
            // and changed through the API
            System::clearRequestSession();
            $this->forgetControllers();
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])
                ->put(exment_api_urls('api', 'data', $table->table_name, $id), ['value' => ['text' => 'Put']]);
            $this->assertContains($response->getStatusCode(), [200, 201], "$mode: the API changed the row " . $response->getContent());
            $this->flushHeaders();

            // the import of a CSV file
            $this->asAdmin();
            $rows = [
                ['id', 'value.text', 'value.int', 'value.dec', 'value.day', 'value.sel'],
                ['ID', 'text', 'int', 'dec', 'day', 'sel'],
                ['', 'Imported', '0012', '1.50', '2024-01-02', 'c'],
            ];
            $content = '';
            foreach ($rows as $row) {
                $content .= implode(',', array_map(function ($value) {
                    return '"' . str_replace('"', '""', $value) . '"';
                }, $row)) . "\n";
            }
            $this->forgetControllers();
            $this->post(admin_urls('data', $table->table_name, 'import'), [
                'custom_table_file' => UploadedFile::fake()->createWithContent($table->table_name . '.csv', $content),
                'select_primary_key' => 'id',
            ])->assertOk()->assertJson(['result' => true]);
            $id = (int)DB::table($db)->max('id');
            $this->assertSame('Imported', $this->publicOf($table, $id)['value']['text'] ?? null, "$mode: the import saved the row");
            $ids[$mode]['import'] = $id;
        }
        $this->assertStoredAndPublic($tables, $ids);
        $this->assertSame('Put', $this->publicOf($tables['cleaned'], $ids['cleaned']['api'])['value']['text']);

        // the API and the CSV of the two tables say the same
        $this->assertSame($this->apiValues($tables['physical'], $token), $this->apiValues($tables['cleaned'], $token), 'the API');
        $this->assertSame($this->csvValues($tables['physical']), $this->csvValues($tables['cleaned']), 'the CSV');
    }

    /**
     * The set-based writes: setKey of a single-valued column goes to its typed column (and value_original), of a key
     * that is not a column to the JSON; removeKey empties the typed column; a writer that writes the whole value and
     * then projects it (projectRow) leaves no copy; and a projectKey after a JSON_SET (SafetyCheck) neither.
     */
    public function testTheSetBasedWritesWriteTheTypedColumnsOnly(): void
    {
        $tables = $this->bothTables('hyb_sfb_');
        $ids = [];
        foreach ($tables as $mode => $table) {
            $db = getDBTableName($table);
            /** @var CustomValue $model */
            $model = $table->getValueModel();
            $model->setValue(self::VALUES)->save();
            $id = (int)$model->id;
            $ids[$mode]['bulk'] = $id;

            $this->assertSame(1, ValueBulkWriter::setKey($db, $id, 'text', 'Bulk'), "$mode: setKey writes the row");
            ValueBulkWriter::setKey($db, $id, 'dec', '3.50');
            // a key that is not a column: in the JSON on both tables
            ValueBulkWriter::setKey($db, $id, 'extra_key', 'kept');
            // the statement of removeKey has no bindings (ExtendedBuilderTrait::updateRemovingJsonKey)
            ValueBulkWriter::removeKey(DB::table($db)->where('id', DB::raw($id)), 'int');
            $this->assertSame(0, ValueBulkWriter::setKey($db, $id + 1000, 'text', 'Nobody'), "$mode: no such row");

            // a writer of the whole value (archive, attachment cleanup) followed by the projection of the row
            /** @var CustomValue $model */
            $model = $table->getValueModel();
            $model->setValue(['text' => 'Row'])->save();
            $row = (int)$model->id;
            $ids[$mode]['row'] = $row;
            $whole = json_encode(['text' => 'Whole', 'int' => '0007', 'dec' => '1.50', 'sel' => 'a', 'tags' => ['b']]);
            StorageBulkWrite::run($db, function () use ($db, $row, $whole) {
                return DB::table($db)->where('id', $row)->update(['value' => $whole]);
            }, null, function ($storageTable) use ($db, $row) {
                StorageBulkWrite::projectRow($storageTable, $db, $row);
            });
            // the projection of one key after a JSON statement of that key (SafetyCheck)
            StorageBulkWrite::run($db, function () use ($db, $row) {
                return DB::table($db)->where('id', $row)->update(['value->day' => '2025-03-04']);
            }, null, function ($storageTable) use ($db, $row) {
                StorageBulkWrite::projectKey($storageTable, $db, $row, 'day');
            });
        }
        $this->assertStoredAndPublic($tables, $ids);
        $bulk = $this->publicOf($tables['cleaned'], $ids['cleaned']['bulk'])['value'];
        $this->assertSame('Bulk', $bulk['text']);
        $this->assertSame('3.50', $bulk['dec']);
        $this->assertSame('kept', $bulk['extra_key'] ?? null);
        $this->assertSame('kept', $this->rawValue(getDBTableName($tables['cleaned']), $ids['cleaned']['bulk'])['extra_key'] ?? null);
        $this->assertArrayNotHasKey('int', $bulk, 'removeKey emptied the column');
        $this->assertNull($this->typedOf($tables['cleaned'], $ids['cleaned']['bulk'], 'int'));
        $row = $this->publicOf($tables['cleaned'], $ids['cleaned']['row'])['value'];
        $this->assertSame('Whole', $row['text']);
        $this->assertSame('0007', $row['int']);
        $this->assertSame('2025-03-04', $row['day']);
        $this->assertSame(['b'], $row['tags']);
    }

    /**
     * The check of a row changed outside Exment: on a table without the copy, a key of a single-valued column in the
     * JSON is such a change (refused); a change of the multi-valued column in the JSON is not. On a table with the copy
     * the check of today (the JSON differs from the typed column).
     */
    public function testAKeyOfASingleValuedColumnInTheJsonIsAWriteOutsideExment(): void
    {
        $tables = $this->bothTables('hyb_sfg_');
        foreach ($tables as $mode => $table) {
            $db = getDBTableName($table);
            /** @var CustomValue $model */
            $model = $table->getValueModel();
            $model->setValue(self::VALUES)->save();
            $id = (int)$model->id;

            // the multi-valued column changed in the JSON: it is read from there, nothing to refuse
            $this->outside($db, $id, "JSON_SET(`value`, '$.\"tags\"', JSON_ARRAY('c'))");
            $table = $this->freshTable($table->table_name);
            /** @var CustomValue $model */
            $model = $table->getValueModel()->find($id);
            $this->assertSame(['c'], $model->value['tags'] ?? null);
            $model->setValue('sel', 'a')->save();

            // a single-valued column written into the JSON around Exment
            $this->outside($db, $id, "JSON_SET(`value`, '$.\"text\"', 'Outside')");
            $table = $this->freshTable($table->table_name);
            /** @var CustomValue $model */
            $model = $table->getValueModel()->find($id);
            try {
                $model->setValue('sel', 'c')->save();
                $this->fail("$mode: the save of a row changed outside Exment is refused");
            } catch (StorageConversionException $ex) {
                if ($mode === 'cleaned') {
                    $this->assertStringContainsString('value of a single-valued column in its JSON', $ex->getMessage(), $mode);
                } else {
                    // the screen is told what repairs it: the command, as a save cannot
                    $this->assertSame(['text'], $ex->details()['columns'] ?? null, $mode);
                    $this->assertStringContainsString('exment:storage-clean ' . $table->table_name . ' --repair --take=typed', $ex->reason(), $mode);
                }
            }
            $this->assertSame('a', $this->publicOf($table, $id)['value']['sel'], "$mode: nothing was written");
        }
    }

    /**
     * An archive of the rows of a table without the copy holds the whole value (taken from the typed columns), and
     * its restore puts them back into the typed columns, without the copy: the same public values. An archive of the
     * whole table holds the whole values too, and its restore gives the same public values, in typed columns as before.
     */
    public function testAnArchiveOfATableWithoutTheCopyIsCompleteAndComesBack(): void
    {
        DataArchive::forgetTableExists();
        System::data_archive_driver(ArchiveStore::DRIVER_LOCAL);
        System::data_archive_policies([]);
        System::clearCache();

        $table = $this->cleanedTable('hyb_sfa_');
        $db = getDBTableName($table);
        $ids = [];
        foreach ([1, 2, 3] as $i) {
            /** @var CustomValue $model */
            $model = $table->getValueModel();
            $model->setValue(['text' => "row $i"] + self::VALUES)->save();
            $ids[] = (int)$model->id;
        }
        $this->assertNoCopy($table, $ids);
        $before = [];
        foreach ($ids as $id) {
            $before[$id] = $this->publicOf($table, $id);
        }

        // the rows of the table
        DB::table($db)->whereIn('id', $ids)->update(['updated_at' => '2001-06-01 10:00:00']);
        TableRows::savePolicy($table, ['date_column' => 'updated_at', 'older_days' => 0, 'trash_days' => 30]);
        System::clearCache();
        try {
            // the size told before it: the one of the rows as they are written, their whole value
            $written = $this->writtenBytes($table, $ids);
            $this->assertEqualsWithDelta($written, DataArchiver::preview(TableRows::keyOf($table), Carbon::parse('2002-01-01'), 1, false)['bytes'], 3, 'the size of the rows');
            $this->assertEqualsWithDelta($written, TableArchiver::preview($table)['bytes'], 3, 'the size of the table');
            $archive = DataArchiver::archive(TableRows::keyOf($table), Carbon::parse('2002-01-01'), 3, 1);
            $this->assertSame(0, DB::table($db)->whereIn('id', $ids)->count(), 'archived');
            $found = DataArchiver::search($archive, 'row 2', 50);
            $this->assertCount(1, $found['rows'], 'the archive has the text of the single-valued column');
            foreach (DataArchiver::search($archive, '', 50)['rows'] as $row) {
                $value = json_decode((string)$row['value'], true);
                $this->assertIsArray($value);
                foreach (['text', 'int', 'dec', 'day', 'dt', 'sel', 'yesno', 'usr', 'tags'] as $name) {
                    $this->assertArrayHasKey($name, $value, "the archive holds $name");
                }
            }
            $this->assertSame(3, DataArchiver::restore($archive, 1));
            ArchiveStore::delete(strval($archive->disk), strval($archive->path));
        } finally {
            TableRows::savePolicy($table, null);
            System::clearCache();
        }
        $table = $this->freshTable($table->table_name);
        $this->assertNoCopy($table, $ids);
        foreach ($ids as $id) {
            $this->assertSame($before[$id]['value'], $this->publicOf($table, $id)['value'], "row $id came back");
            $this->assertSame($before[$id]['text'], $this->publicOf($table, $id)['text'], "row $id came back");
        }

        // the whole table: it comes back in the form it had
        $name = $table->table_name;
        $archive = TableArchiver::archive($table, 3, 1);
        System::clearCache();
        System::clearRequestSession();
        $this->assertNull(CustomTable::getEloquent($name), 'the table went into the archive');
        try {
            $this->assertSame(3, DataArchiver::restore($archive, 1));
        } finally {
            ArchiveStore::delete(strval($archive->disk), strval($archive->path));
        }
        $table = $this->freshTable($name);
        $this->assertTrue(TableStorage::fresh($table)->readsPhysical(), 'in typed columns, as it was');
        if (PhysicalOnlyDefault::enabled()) {
            $this->assertNoCopy($table, $ids);
        }
        foreach ($ids as $id) {
            if (!PhysicalOnlyDefault::enabled()) {
                $this->assertArrayHasKey('int', $this->rawValue(getDBTableName($table), $id), "row $id: where new tables keep the JSON copy, it has it");
            }
            $this->assertSame($before[$id]['value'], $this->publicOf($table, $id)['value'], "row $id came back");
            $this->assertSame($before[$id]['text'], $this->publicOf($table, $id)['text'], "row $id came back");
        }
    }

    /**
     * The bytes of the rows as an archive writes them: a line for each, with the whole value.
     *
     * @param array<int, int> $ids
     */
    private function writtenBytes(CustomTable $table, array $ids): int
    {
        $db = getDBTableName($table);
        $rows = DB::table($db)->whereIn('id', $ids)->select(\Schema::getColumnListing('custom_values'))->get()->map(fn ($row) => (array)$row)->all();
        $stored = strlen(strval(json_encode($rows)));
        $rows = \Exceedone\Exment\Services\Storage\ShadowFreeRows::withValues($table, $db, $rows);
        $this->assertGreaterThan($stored + 100, strlen(strval(json_encode($rows))), 'the values are not in the JSON of the rows');
        return array_sum(array_map(fn ($row) => strlen(strval(json_encode($row, JSON_UNESCAPED_UNICODE))) + 1, $rows));
    }

    // ------------------------------------------------------------------ the tables

    /**
     * Two tables with the same columns: one that reads physical (keeps the copy, as every table today), one without
     * the copy.
     *
     * @return array{physical: CustomTable, cleaned: CustomTable}
     */
    private function bothTables(string $prefix): array
    {
        return ['physical' => $this->physicalTable($prefix . 'p'), 'cleaned' => $this->cleanedTable($prefix . 'c')];
    }

    private function physicalTable(string $prefix): CustomTable
    {
        $name = $prefix . substr(md5((string)microtime(true)), 0, 6);
        $columns = [];
        foreach (array_merge(self::SINGLE, self::MULTI) as $column => [$type, $options]) {
            $columns[] = [$column, $type, $options];
        }
        $table = $this->newTable($name, $columns);
        $this->toPhysicalRead($table);
        $this->asAdmin();
        return $this->freshTable($name);
    }

    private function cleanedTable(string $prefix): CustomTable
    {
        $table = $this->physicalTable($prefix);
        $this->toCleaned($table);
        return $this->freshTable($table->table_name);
    }

    /**
     * Test only: put an empty table that reads physical into CLEANED (no code enters it yet).
     */
    private function toCleaned(CustomTable $table): void
    {
        $this->assertSame(0, DB::table(getDBTableName($table))->count(), 'an empty table');
        DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::CLEANED]);
        System::clearCache();
        System::clearRequestSession();
        $storage = TableStorage::fresh($table);
        $this->assertTrue($storage->writesWithoutShadow());
        $this->assertTrue($storage->readsPhysical());
        $this->assertFalse($storage->hasCompleteShadow());
    }

    // ------------------------------------------------------------------ the checks

    /**
     * Each row: on the table without the copy no key of a single-valued column in the JSON, on the other every key;
     * the multi-valued column in the JSON on both; the typed columns hold the values; the public value (the value, and
     * getValue as text) is the same on both tables.
     *
     * @param array{physical: CustomTable, cleaned: CustomTable} $tables
     * @param array<string, array<string, int>> $ids mode => case => id
     */
    private function assertStoredAndPublic(array $tables, array $ids): void
    {
        $physical = $this->freshTable($tables['physical']->table_name);
        $cleaned = $this->freshTable($tables['cleaned']->table_name);
        $this->assertNoCopy($cleaned, array_values($ids['cleaned']));
        foreach ($ids['physical'] as $case => $id) {
            $raw = $this->rawValue(getDBTableName($physical), $id);
            $public = $this->publicOf($physical, $id)['value'];
            foreach (array_keys(self::SINGLE) as $name) {
                if (array_key_exists($name, $public)) {
                    $this->assertArrayHasKey($name, $raw, "$case: the table that reads physical keeps the JSON copy of $name");
                }
            }
        }
        foreach ($ids['cleaned'] as $case => $id) {
            $raw = $this->rawValue(getDBTableName($cleaned), $id);
            $public = $this->publicOf($cleaned, $id);
            if (array_key_exists('tags', $public['value'])) {
                $this->assertSame($public['value']['tags'], $raw['tags'] ?? null, "$case: the multi-valued column is in the JSON");
            }
            foreach (array_keys(self::SINGLE) as $name) {
                if (array_key_exists($name, $public['value'])) {
                    // a value its typed column cannot hold (the long email) is in value_original only
                    $original = json_decode((string)DB::table(getDBTableName($cleaned))->where('id', $id)->value(PhysicalNaming::VALUE_ORIGINAL), true);
                    $this->assertTrue(
                        $this->typedOf($cleaned, $id, $name) !== null || (is_array($original) && array_key_exists($name, $original)),
                        "$case: the typed column or value_original of $name has the value"
                    );
                }
            }
            $this->assertSame($this->publicOf($physical, $ids['physical'][$case]), $public, "$case: the same public value on both tables");
        }
    }

    /**
     * @param array<int, int> $ids
     */
    private function assertNoCopy(CustomTable $table, array $ids): void
    {
        foreach ($ids as $id) {
            $raw = $this->rawValue(getDBTableName($table), $id);
            foreach (array_keys(self::SINGLE) as $name) {
                $this->assertArrayNotHasKey($name, $raw, "row $id: no JSON copy of $name");
            }
        }
    }

    /**
     * @return array{value: array<string, mixed>, text: array<string, mixed>}
     */
    private function publicOf(CustomTable $table, int $id): array
    {
        $table = $this->freshTable($table->table_name);
        $model = $table->getValueModel()->find($id);
        if (!($model instanceof CustomValue)) {
            $this->fail("row $id");
        }
        $value = $model->value;
        $value = is_array($value) ? $value : [];
        ksort($value);
        $text = [];
        foreach (array_keys(array_merge(self::SINGLE, self::MULTI)) as $name) {
            $text[$name] = $model->getValue($name, true);
        }
        return ['value' => $value, 'text' => $text];
    }

    /**
     * @return mixed the typed column of the column $name of the row
     */
    private function typedOf(CustomTable $table, int $id, string $name)
    {
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        return DB::table(getDBTableName($table))->where('id', $id)->value(PhysicalNaming::stagingColumn($column));
    }

    /**
     * @return array<string, mixed> the stored JSON
     */
    private function rawValue(string $db, int $id): array
    {
        $value = json_decode((string)DB::table($db)->where('id', $id)->value('value'), true);
        return is_array($value) ? $value : [];
    }

    /**
     * The values of the rows of the API list, in the order of the ids.
     *
     * @return array<int, mixed>
     */
    private function apiValues(CustomTable $table, string $token): array
    {
        System::clearRequestSession();
        $this->forgetControllers();
        $list = json_decode((string)$this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(admin_urls('api', 'data', $table->table_name) . '?count=100&orderby=id')->getContent(), true);
        $this->flushHeaders();
        $out = [];
        foreach ((is_array($list) ? ($list['data'] ?? []) : []) as $row) {
            $value = is_array($row['value'] ?? null) ? $row['value'] : [];
            ksort($value);
            $out[] = $value;
        }
        $this->assertNotEmpty($out, 'the API lists the rows');
        return $out;
    }

    /**
     * The cells of the columns of the CSV export, in the order of the ids.
     *
     * @return array<int, array<string, string>>
     */
    private function csvValues(CustomTable $table): array
    {
        $this->asAdmin();
        $table = $this->freshTable($table->table_name);
        $classname = getModelName($table);
        $grid = new Grid(new $classname());
        /** @var \ExmentAdminCore\Admin\Grid\Model $gridModel */
        $gridModel = $grid->model();
        $gridModel->usePaginate(false);
        $action = new CustomTableAction(['custom_table' => $table, 'grid' => $grid, 'add_setting' => false, 'add_relation' => false]);
        $format = new PhpSpreadSheet\Csv();
        $format->filebasename('shadowfree')->background();
        $format->datalist($action->datalist());
        $files = $format->createFile();
        $handle = fopen($files[0]['path'], 'rb');
        if ($handle === false) {
            $this->fail('the CSV is not readable');
        }
        $rows = [];
        $header = null;
        $idIndex = null;
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($header === null) {
                $header = $row;
                $idIndex = array_search('id', $header, true);
                $this->assertIsInt($idIndex, 'the CSV has the id');
                continue;
            }
            $named = [];
            foreach ($header as $index => $name) {
                if (strncmp((string)$name, 'value.', 6) === 0) {
                    $named[(string)$name] = (string)($row[$index] ?? '');
                }
            }
            $id = intval($row[$idIndex] ?? 0);
            if ($id > 0) {
                $rows[$id] = $named;
            }
        }
        fclose($handle);
        ksort($rows);
        $this->assertNotEmpty($rows, 'the CSV has the rows');
        return array_values($rows);
    }

    /**
     * The routes keep the controller they made for their first request, with the table it was made for (the API of
     * the data): forgotten before a request to the other table.
     */
    private function forgetControllers(): void
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $route->controller = null;
        }
    }

    private static function longEmail(): string
    {
        return str_repeat('m', 300) . '@example.com';
    }

    /** A write around Exment: the JSON of a row changed by an SQL (as a plugin may do). */
    private function outside(string $db, int $id, string $expression): void
    {
        DB::statement('update `' . $db . '` set `value` = ' . $expression . ' where `id` = ?', [$id]);
    }

    private function asAdmin(): void
    {
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    private function freshTable(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }
}
