<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Console\StorageCleanCommand;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\RestoreFailedException;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\ValueBulkWriter;
use Exceedone\Exment\Services\BackupRestore\Backup;
use Exceedone\Exment\Services\BackupRestore\Restore;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\StorageBulkWrite;
use Exceedone\Exment\Services\Storage\StorageCellRepair;
use Exceedone\Exment\Services\Storage\StorageCleanup;
use Exceedone\Exment\Services\Storage\StorageRehydrate;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\Support\SavesInBetween;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * The cleanup and the rehydrate of the JSON copy of the single-valued columns (physical-only storage):
 * physical_read -> cleaning -> cleaned by exment:storage-clean, and back with --rehydrate. The public values, the API
 * and the CSV are the same before and after; the JSON written back is the JSON of before; a stopped run goes on from
 * its checkpoint; a dry run changes nothing; a row changed outside Exment stops the run and the table stays in
 * cleaning; a plugin that uses the table without "storage_physical_only_ready" refuses the cleanup; a backup marks the
 * tables without the copy and a restore refuses a newer storage format.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageCleanupTest extends ApiTestBase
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

    /** @var array<string, mixed> values a typed column cannot all give back as written ("0012", "1.50") */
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
     * exment:storage-clean takes the copy out (cleaned); the public values, the API and the CSV are the same. With
     * --rehydrate the JSON comes back as it was (physical_read), and the rollback to JSON works from there.
     */
    public function testCleanThenRehydrateKeepsEveryValue(): void
    {
        $table = $this->physicalTable('hyb_cln_');
        $ids = $this->seedRows($table);
        $live = array_slice($ids, 0, 4);
        $db = getDBTableName($table);
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);

        $raw = $this->rawRows($db);
        $public = $this->publics($table, $live);
        $api = $this->apiValues($table, $token);
        $csv = $this->csvValues($table);

        $this->assertSame(0, $this->clean($table->table_name), $this->commandOutput);
        $table = $this->freshTable($table->table_name);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
        foreach ($ids as $id) {
            $stored = $this->rawRows($db)[$id];
            foreach (array_keys(self::SINGLE) as $name) {
                $this->assertArrayNotHasKey($name, $stored, "row $id: no JSON copy of $name");
            }
            if (array_key_exists('tags', $raw[$id])) {
                $this->assertSame($raw[$id]['tags'], $stored['tags'] ?? null, "row $id: the multi-valued column stays in the JSON");
            }
        }
        $this->assertSame('kept', $this->rawRows($db)[$ids[0]]['extra_key'] ?? null, 'a key that is not a column stays in the JSON');
        $this->assertSame($public, $this->publics($table, $live), 'the public values');
        $this->assertSame($api, $this->apiValues($table, $token), 'the API');
        $this->assertSame($csv, $this->csvValues($table), 'the CSV');
        $this->assertStringContainsString('the snapshots are the same', $this->commandOutput);

        $this->assertSame(0, $this->clean($table->table_name, ['--rehydrate' => true]), $this->commandOutput);
        $table = $this->freshTable($table->table_name);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        $this->assertEquals($raw, $this->rawRows($db), 'the JSON written back is the JSON of before');
        $this->assertSame($public, $this->publics($table, $live), 'the public values');

        // the rollback to JSON as before (the command verified physical_read)
        $transitions = app(StorageTransitions::class);
        $transitions->rollback($table, $this->attestation(), false);
        $transitions->cancel($this->freshTable($table->table_name));
        $table = $this->freshTable($table->table_name);
        $this->assertSame(StorageState::PROVISIONED, TableStorage::fresh($table)->state());
        $this->assertSame($public, $this->publics($table, $live), 'the public values read from the JSON');
    }

    /**
     * A cleanup stopped after one batch goes on from its checkpoint; a save in between (cleaning) keeps no copy. The
     * rehydrate can be stopped too and turned back into the cleanup: the run of the older generation is then stale.
     */
    public function testAStoppedRunGoesOnFromItsCheckpoint(): void
    {
        $table = $this->physicalTable('hyb_clr_');
        $ids = $this->seedRows($table);
        $live = array_slice($ids, 0, 4);
        $db = getDBTableName($table);
        $public = $this->publics($table, $live);
        $transitions = app(StorageTransitions::class);

        $verify = app(StorageVerifier::class)->run($table, 500);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $verify['result'], (string)json_encode($verify));
        $transitions->startCleanup($this->freshTable($table->table_name), $this->attestation());
        $table = $this->freshTable($table->table_name);

        $first = app(StorageCleanup::class)->run($table, 2, 1);
        $this->assertSame(StorageRunRepository::STATUS_RUNNING, $first['status']);
        $this->assertSame($ids[1], $first['checkpoint_id'], 'one batch of two rows');
        $this->assertArrayNotHasKey('text', $this->rawRows($db)[$ids[0]]);
        $this->assertArrayHasKey('text', $this->rawRows($db)[$ids[2]], 'not reached yet');

        // a save while cleaning: the row the run has not reached loses its copy too
        /** @var CustomValue $model */
        $model = $table->getValueModel()->find($ids[3]);
        $model->setValue('text', 'During')->save();
        $this->assertArrayNotHasKey('text', $this->rawRows($db)[$ids[3]]);
        $public[$ids[3]]['value']['text'] = 'During';
        $public[$ids[3]]['text']['text'] = 'During';

        $rest = app(StorageCleanup::class)->run($this->freshTable($table->table_name), 2);
        $this->assertSame($first['run_id'], $rest['run_id'], 'the same run goes on');
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $rest['result'], (string)json_encode($rest));
        // run again: nothing to do (settled)
        $again = app(StorageCleanup::class)->run($this->freshTable($table->table_name), 2);
        $this->assertSame($first['run_id'], $again['run_id']);
        $transitions->finishCleanup($this->freshTable($table->table_name));
        $table = $this->freshTable($table->table_name);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
        $this->assertSame($public, $this->publics($table, $live));

        // the rehydrate stopped, then turned back into the cleanup
        $transitions->startRehydrate($table);
        $table = $this->freshTable($table->table_name);
        $partial = app(StorageRehydrate::class)->run($table, 2, 1);
        $this->assertSame(StorageRunRepository::STATUS_RUNNING, $partial['status']);
        $this->assertArrayHasKey('text', $this->rawRows($db)[$ids[0]], 'written back');
        $transitions->resumeCleanup($table, $this->attestation());
        $table = $this->freshTable($table->table_name);
        $stale = app(StorageRehydrate::class)->step($table, $partial['run_id'], 2);
        $this->assertSame(StorageRunRepository::STATUS_STALE, $stale['status'], 'the run of the older generation stops');
        $this->assertSame(0, $this->clean($table->table_name), $this->commandOutput);
        $table = $this->freshTable($table->table_name);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
        $this->assertArrayNotHasKey('text', $this->rawRows($db)[$ids[0]]);
        $this->assertSame($public, $this->publics($table, $live));
    }

    /** --dry-run takes the snapshot and changes nothing: no row, no state, no run. */
    public function testADryRunChangesNothing(): void
    {
        $table = $this->physicalTable('hyb_cld_');
        $this->seedRows($table);
        $db = getDBTableName($table);
        $rows = DB::table($db)->orderBy('id')->get()->map(function ($row) {
            return (array)$row;
        })->all();
        $storage = TableStorage::fresh($table)->toArray();
        $runs = DB::table(StorageRunRepository::RUNS)->where('custom_table_id', $table->id)->count();
        $transitions = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count();

        $this->assertSame(0, $this->artisanCall(['table' => $table->table_name, '--dry-run' => true, '--force' => true]), $this->commandOutput);
        $this->assertStringContainsString('nothing changed', $this->commandOutput);
        $this->assertStringContainsString('snapshot before', $this->commandOutput);
        // --rehydrate of a table that has its copy: refused
        $this->assertSame(1, $this->artisanCall(['table' => $table->table_name, '--dry-run' => true, '--rehydrate' => true]));

        $this->assertEquals($rows, DB::table($db)->orderBy('id')->get()->map(function ($row) {
            return (array)$row;
        })->all());
        $this->assertSame($storage, TableStorage::fresh($table)->toArray());
        $this->assertSame($runs, DB::table(StorageRunRepository::RUNS)->where('custom_table_id', $table->id)->count());
        $this->assertSame($transitions, DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count());
    }

    /**
     * A row whose JSON says something else than its typed column (written around Exment while cleaning): the run leaves
     * it and completes failed, the table stays in cleaning; repaired, the command goes on.
     */
    public function testARowChangedOutsideExmentStopsTheCleanup(): void
    {
        $table = $this->physicalTable('hyb_clm_');
        $ids = $this->seedRows($table);
        $db = getDBTableName($table);
        $transitions = app(StorageTransitions::class);
        app(StorageVerifier::class)->run($table, 500);
        $transitions->startCleanup($this->freshTable($table->table_name), $this->attestation());

        DB::statement('update `' . $db . '` set `value` = JSON_SET(`value`, \'$."text"\', \'Outside\') where `id` = ?', [$ids[2]]);
        $this->assertSame(1, $this->clean($table->table_name));
        $this->assertStringContainsString("row {$ids[2]}: mismatch", $this->commandOutput);
        $table = $this->freshTable($table->table_name);
        $this->assertSame(StorageState::CLEANING, TableStorage::fresh($table)->state());
        $this->assertSame('Outside', $this->rawRows($db)[$ids[2]]['text'] ?? null, 'the row is left as it is');
        try {
            $transitions->finishCleanup($table);
            $this->fail('cleaned needs a passed run');
        } catch (StorageConversionException $ex) {
            $this->assertStringContainsString('has not passed', $ex->getMessage());
        }

        // repaired (the key taken out: the typed column is the value)
        DB::statement('update `' . $db . '` set `value` = JSON_REMOVE(`value`, \'$."text"\') where `id` = ?', [$ids[2]]);
        $this->assertSame(0, $this->clean($table->table_name), $this->commandOutput);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
    }

    /** A plugin that uses the table and has not declared storage_physical_only_ready: the cleanup is refused. */
    public function testAPluginNotReadyRefusesTheCleanup(): void
    {
        $table = $this->physicalTable('hyb_clp_');
        $name = 'StorageCleanTestPlugin' . uniqid();
        $pluginId = DB::table('plugins')->insertGetId(['uuid' => (string)\Illuminate\Support\Str::uuid(), 'plugin_name' => $name,
            'plugin_view_name' => 'storage clean test', 'plugin_types' => '0', 'active_flg' => 1, 'created_at' => now(), 'updated_at' => now(),
            'options' => json_encode(['target_tables' => [$table->table_name]])]);
        System::clearCache();
        try {
            $this->assertSame([$name], PhysicalOnlyPlugins::notReady($table));
            $this->assertSame(1, $this->clean($table->table_name));
            $this->assertStringContainsString($name, $this->commandOutput);
            $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());

            DB::table('plugins')->where('id', $pluginId)->update(['options' => json_encode(['target_tables' => [$table->table_name], PhysicalOnlyPlugins::READY_KEY => true])]);
            $this->assertSame([], PhysicalOnlyPlugins::notReady($table));
        } finally {
            DB::table('plugins')->where('id', $pluginId)->delete();
            System::clearCache();
        }
    }

    /**
     * A backup says which tables have no copy (storage format 2); a restore refuses a format newer than it reads. A
     * cleaned table is settled (a restore is not refused for it), a table in cleaning is in the middle of a change.
     */
    public function testABackupMarksTheTablesWithoutTheCopy(): void
    {
        $table = $this->physicalTable('hyb_clb_');
        $this->seedRows($table);
        $this->assertNotContains($table->table_name, Backup::storageFormatInfo()['storage_physical_only'] ?? [], 'the table keeps its copy');

        app(StorageVerifier::class)->run($table, 500);
        app(StorageTransitions::class)->startCleanup($this->freshTable($table->table_name), $this->attestation());
        $this->assertContains((int)$table->id, TableStorage::inConversionTableIds(), 'cleaning: in the middle of a change');
        $this->assertSame(0, $this->clean($table->table_name), $this->commandOutput);
        $this->assertNotContains((int)$table->id, TableStorage::inConversionTableIds(), 'cleaned: settled');
        $this->assertContains((int)$table->id, TableStorage::physicalReadTableIds());

        $info = Backup::storageFormatInfo();
        $this->assertSame(2, $info['storage_format'] ?? null);
        $this->assertContains($table->table_name, $info['storage_physical_only'] ?? []);

        Restore::refuseNewerStorageFormat((string)json_encode(['exment' => '8.0.1'] + $info));
        Restore::refuseNewerStorageFormat(null);
        $this->expectException(RestoreFailedException::class);
        Restore::refuseNewerStorageFormat((string)json_encode(['exment' => '9.0.0', 'storage_format' => Backup::STORAGE_FORMAT + 1, 'storage_physical_only' => ['x']]));
    }

    /**
     * A row whose JSON holds null for a text column (written by a writer of the whole value, as an SQL would), a text
     * column without a search index next to one with it, a row without the key: cleaned and written back with the same
     * public values (a JSON null is the same cell as no key, V-2: it may come back as no key). A table the command does
     * not clean says why, in its lines and in the summary.
     */
    public function testAJsonNullAndATextColumnWithoutAnIndex(): void
    {
        $name = 'hyb_cln_n' . substr(md5((string)microtime(true)), 0, 6);
        $table = $this->newTable($name, [
            ['tn', ColumnType::TEXT, []],
            ['ti', ColumnType::TEXT, ['index_enabled' => '1']],
            ['num', ColumnType::INTEGER, []],
        ]);
        $this->toPhysicalRead($table);
        $this->asAdmin();
        $table = $this->freshTable($name);
        $db = getDBTableName($table);
        $ids = [];
        foreach ([['tn' => 'a', 'ti' => 'b', 'num' => 1], ['tn' => 'x', 'ti' => 'y', 'num' => 2], ['num' => 3]] as $values) {
            /** @var CustomValue $model */
            $model = $table->getValueModel();
            $model->setValue($values)->save();
            $ids[] = (int)$model->id;
        }
        // the JSON null of a text cell, written with its projection (a participating writer of the whole value)
        $row = $ids[1];
        StorageBulkWrite::run($db, function () use ($db, $row) {
            return DB::table($db)->where('id', $row)->update(['value' => json_encode(['tn' => null, 'ti' => 'y', 'num' => 2])]);
        }, null, function ($storageTable) use ($db, $row) {
            StorageBulkWrite::projectRow($storageTable, $db, $row);
        });
        $this->assertArrayHasKey('tn', $this->rawRows($db)[$row], 'the JSON has the key');
        $this->assertNull($this->rawRows($db)[$row]['tn'], 'its value is null');

        $values = function () use ($name, $ids) {
            $table = $this->freshTable($name);
            $out = [];
            foreach ($ids as $id) {
                $model = $table->getValueModel()->find($id);
                $this->assertInstanceOf(CustomValue::class, $model);
                $value = is_array($model->value) ? $model->value : [];
                ksort($value);
                $out[$id] = [$value, $model->getValue('tn', true), $model->getValue('ti', true), $model->getValue('num', true)];
            }
            return $out;
        };
        $withoutNull = function (array $rows) {
            return array_map(function ($row) {
                return array_filter($row, function ($v) {
                    return $v !== null;
                });
            }, $rows);
        };
        $raw = $this->rawRows($db);
        $before = $values();

        $this->assertSame(0, $this->clean($name), $this->commandOutput);
        $this->assertStringContainsString("{$name}: cleaned", $this->commandOutput);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
        foreach ($ids as $id) {
            $this->assertSame([], array_intersect_key($this->rawRows($db)[$id], ['tn' => 1, 'ti' => 1, 'num' => 1]), "row $id: no copy");
        }
        // no key left: an empty JSON object, not an array
        foreach ($ids as $id) {
            $this->assertSame('{}', str_replace(' ', '', strval(DB::table($db)->where('id', $id)->value('value'))), "row $id: {} when no key is left");
        }
        $this->assertSame($before, $values(), 'the public values');

        $this->assertSame(0, $this->clean($name, ['--rehydrate' => true]), $this->commandOutput);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        $this->assertEquals($withoutNull($raw), $withoutNull($this->rawRows($db)), 'the JSON written back');
        $this->assertSame($before, $values(), 'the public values');

        // not cleaned: the verification finds a row changed outside Exment; the command says so and changes nothing
        DB::statement('update `' . $db . '` set `value` = JSON_SET(`value`, \'$."tn"\', \'Outside\') where `id` = ?', [$ids[0]]);
        $generation = TableStorage::fresh($table)->generation();
        // the dry run does not compare, and says so; with --repair it lists the cell
        $this->assertSame(0, $this->artisanCall(['table' => $name, '--dry-run' => true]), $this->commandOutput);
        $this->assertStringContainsString(strval(exmtrans('storage_conversion.clean_dry_not_compared')), $this->commandOutput);
        $this->assertSame(0, $this->artisanCall(['table' => $name, '--dry-run' => true, '--repair' => true]), $this->commandOutput);
        $this->assertStringNotContainsString(strval(exmtrans('storage_conversion.clean_dry_not_compared')), $this->commandOutput);
        $this->assertStringContainsString("dry run: would leave row {$ids[0]}: tn", $this->commandOutput);
        $this->assertSame(1, $this->clean($name));
        $this->assertStringContainsString("{$name}: NOT cleaned", $this->commandOutput);
        $this->assertStringContainsString('verification did not pass', $this->commandOutput);
        $this->assertStringContainsString("row {$ids[0]}: mismatch", $this->commandOutput);
        $this->assertStringContainsString('tn: JSON has a string, typed column has a value, value_original no entry -> the JSON says another value', $this->commandOutput);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        $this->assertSame($generation, TableStorage::fresh($table)->generation());
        // --repair does not touch a value that differs
        $this->assertSame(1, $this->clean($name, ['--repair' => true]));
        $this->assertStringContainsString("not repaired row {$ids[0]}: tn", $this->commandOutput);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        DB::statement('update `' . $db . '` set `value` = JSON_SET(`value`, \'$."tn"\', \'a\') where `id` = ?', [$ids[0]]);

        // a JSON number in the text columns whose typed columns hold its text, without value_original (an SQL, a
        // script): the same value in another form - refused with the hint, then repaired by --repair
        $pcol = function (string $column) use ($table) {
            $custom = \Exceedone\Exment\Model\CustomColumn::getEloquent($column, $table);
            $this->assertInstanceOf(\Exceedone\Exment\Model\CustomColumn::class, $custom);
            return PhysicalNaming::stagingColumn($custom);
        };
        $number = $ids[2];
        DB::statement('update `' . $db . '` set `value` = JSON_SET(`value`, \'$."tn"\', 123, \'$."ti"\', 123, \'$."num"\', \'0003\') where `id` = ?', [$number]);
        DB::table($db)->where('id', $number)->update([$pcol('tn') => '123', $pcol('ti') => '123']);
        // what Exment shows now (the typed columns): the text '123', and the integer 3
        $shown = $values()[$number];
        $this->assertSame('123', $shown[0]['tn'] ?? null);
        $this->assertSame(1, $this->clean($name));
        $this->assertStringContainsString("row {$number}: mismatch", $this->commandOutput);
        $this->assertStringContainsString('tn: JSON has a integer, typed column has a value, value_original no entry -> the same value in another form', $this->commandOutput);
        $this->assertStringContainsString('--repair', $this->commandOutput);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());

        $this->assertSame(0, $this->clean($name, ['--repair' => true]), $this->commandOutput);
        $this->assertStringContainsString("repaired row {$number}: tn, ti, num", $this->commandOutput);
        $this->assertStringContainsString("{$name}: cleaned", $this->commandOutput);
        $this->assertStringContainsString('the snapshots are the same', $this->commandOutput);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
        $this->assertSame($shown, $values()[$number], 'the repair and the cleanup do not change what Exment shows');
        $this->assertSame('123', $values()[$number][0]['tn'] ?? null, 'still the text, as the typed column showed it');
        $this->assertArrayNotHasKey('tn', $this->rawRows($db)[$number], 'no copy');

        // the writes of a cleaned table leave {} too: a save through the model, a set-based write of one key
        /** @var CustomValue $model */
        $model = $this->freshTable($name)->getValueModel()->find($ids[0]);
        $model->setValue('tn', 'saved')->save();
        ValueBulkWriter::setKey($db, $ids[1], 'ti', 'set');
        foreach ([$ids[0], $ids[1], $number] as $id) {
            $this->assertSame('{}', str_replace(' ', '', strval(DB::table($db)->where('id', $id)->value('value'))), "row $id: {} when no key is left");
        }
        $this->assertSame('saved', $values()[$ids[0]][0]['tn'] ?? null);
        $this->assertSame('set', $values()[$ids[1]][0]['ti'] ?? null);
    }

    /**
     * The typed text columns without the collation the search needs once the copy is gone (a table converted before
     * exment:storage-text-collation): refused with the command to run first, --dry-run says the same, --force goes on
     * with a warning. With the collation right, no refusal and no warning.
     */
    public function testATextColumnWithoutTheCollationOfTheSearchIsRefused(): void
    {
        $table = $this->physicalTable('hyb_clc_');
        $this->seedRows($table);
        $name = $table->table_name;
        $text = \Exceedone\Exment\Model\CustomColumn::getEloquent('text', $table);
        $this->assertInstanceOf(\Exceedone\Exment\Model\CustomColumn::class, $text);
        $pcol = PhysicalNaming::stagingColumn($text);
        $wants = \Exceedone\Exment\Services\Storage\TextCollationCheck::serverDefault();
        $other = $wants === 'utf8mb4_unicode_ci' ? 'utf8mb4_bin' : 'utf8mb4_unicode_ci';
        DB::statement('ALTER TABLE `' . DB::getTablePrefix() . getDBTableName($table) . "` MODIFY `{$pcol}` " . $this->textSqlType($text) . " CHARACTER SET utf8mb4 COLLATE {$other} NULL");
        $mismatches = \Exceedone\Exment\Services\Storage\TextCollationCheck::mismatches($this->freshTable($name));
        $this->assertContains('text', array_column($mismatches, 'column'));

        $this->assertSame(1, $this->answered(null, ['table' => $name, '--no-interaction' => true, '--yes' => true]));
        $this->assertStringContainsString("run php artisan exment:storage-text-collation {$name} first", $this->commandOutput);
        $this->assertStringContainsString("text ({$pcol}: {$other}, needs {$wants})", $this->commandOutput);
        $this->assertStringContainsString("{$name}: NOT cleaned", $this->commandOutput);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        $this->assertSame(1, $this->artisanCall(['table' => $name, '--dry-run' => true]));
        $this->assertStringContainsString("run php artisan exment:storage-text-collation {$name} first", $this->commandOutput);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());

        // --force: a warning, and the cleanup
        $this->assertSame(0, $this->clean($name), $this->commandOutput);
        $this->assertStringContainsString('warning (--force)', $this->commandOutput);
        $this->assertStringContainsString('search answers may change', $this->commandOutput);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());

        // the collation as the search needs it (what exment:storage-text-collation makes): no refusal, no warning
        $table = $this->physicalTable('hyb_clk_');
        $this->seedRows($table);
        $db = DB::getTablePrefix() . getDBTableName($table);
        foreach (\Exceedone\Exment\Services\Storage\TextCollationCheck::mismatches($table) as $c) {
            $custom = \Exceedone\Exment\Model\CustomColumn::getEloquent($c['column'], $table);
            $this->assertInstanceOf(\Exceedone\Exment\Model\CustomColumn::class, $custom);
            DB::statement("ALTER TABLE `{$db}` MODIFY `{$c['staging_column']}` " . $this->textSqlType($custom) . " CHARACTER SET utf8mb4 COLLATE {$c['wants']} NULL");
        }
        $this->assertSame([], \Exceedone\Exment\Services\Storage\TextCollationCheck::mismatches($this->freshTable($table->table_name)));
        $this->assertSame(0, $this->answered('yes', ['table' => $table->table_name]), $this->commandOutput);
        $this->assertStringNotContainsString('warning (--force)', $this->commandOutput);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
    }

    /**
     * A text cell whose JSON was changed outside Exment to another value (the JSON number 12, the typed column "0012":
     * the rc19 check of 2026-12-20). The save on the screen is refused and says what repairs it; storage-clean stops,
     * and --repair alone leaves it; --repair --take=typed | json repairs it (the side named), after a --dry-run that
     * lists the cell old -> new and changes nothing. --take=json changes what Exment shows in that cell only and keeps a
     * revision of the row; both keep the repair in the storage history of the table.
     */
    public function testACellChangedOutsideExmentIsRepairedOnlyWithTheSideNamed(): void
    {
        // the wrong ways of --take: refused before anything
        $this->assertSame(1, $this->clean('no_such_table_x', ['--repair' => true, '--take' => 'both']));
        $this->assertStringContainsString('--take must be typed or json', $this->commandOutput);
        $this->assertSame(1, $this->clean('no_such_table_x', ['--take' => 'typed']));
        $this->assertStringContainsString('--take goes with --repair', $this->commandOutput);

        foreach ([StorageCellRepair::TAKE_TYPED, StorageCellRepair::TAKE_JSON] as $take) {
            $name = 'hyb_clt_' . $take[0] . substr(md5((string)microtime(true)), 0, 6);
            $table = $this->newTable($name, [
                ['t1', ColumnType::TEXT, []],
                ['num', ColumnType::INTEGER, []],
            ]);
            $this->toPhysicalRead($table);
            $this->asAdmin();
            $table = $this->freshTable($name);
            $db = getDBTableName($table);
            $ids = [];
            foreach ([['t1' => '0012', 'num' => 1], ['t1' => 'other', 'num' => 2]] as $values) {
                /** @var CustomValue $model */
                $model = $table->getValueModel();
                $model->setValue($values)->save();
                $ids[] = (int)$model->id;
            }
            $row = $ids[0];
            // outside Exment: the JSON says the number 12, the typed column still "0012" (another value, not another form)
            DB::statement('update `' . $db . '` set `value` = JSON_SET(`value`, \'$."t1"\', 12) where `id` = ?', [$row]);
            $shownOf = function () use ($name, $row) {
                $model = $this->freshTable($name)->getValueModel()->find($row);
                $this->assertInstanceOf(CustomValue::class, $model);
                return $model->getValue('t1');
            };
            $this->assertSame('0012', $shownOf(), "$take: the screens show the typed column");

            // the save on the screen is refused, and says what repairs it
            /** @var CustomValue $model */
            $model = $this->freshTable($name)->getValueModel()->find($row);
            try {
                $model->setValue('num', 5)->save();
                $this->fail("$take: the save of a row changed outside Exment is refused");
            } catch (StorageConversionException $ex) {
                $this->assertSame(['t1'], $ex->details()['columns'] ?? null);
                $this->assertStringContainsString("exment:storage-clean {$name} --repair --take=typed --rows={$row} --dry-run", $ex->reason());
                $this->assertStringContainsString('--take=json', $ex->reason());
            }

            // storage-clean stops with the hint of the option; --repair alone leaves the cell
            $this->assertSame(1, $this->clean($name));
            $this->assertStringContainsString("row {$row}: mismatch", $this->commandOutput);
            $this->assertStringContainsString('the JSON says another value', $this->commandOutput);
            $this->assertStringContainsString('--repair --take=typed', $this->commandOutput);
            $this->assertStringNotContainsString('save the row again', $this->commandOutput);
            $this->assertSame(1, $this->clean($name, ['--repair' => true]));
            $this->assertStringContainsString("not repaired row {$row}: t1", $this->commandOutput);
            $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
            $this->assertSame(12, $this->rawRows($db)[$row]['t1'] ?? null, "$take: --repair alone changed nothing");

            // --dry-run lists the cell old -> new for the side named, and changes nothing
            $generation = TableStorage::fresh($table)->generation();
            $this->assertSame(0, $this->clean($name, ['--repair' => true, '--take' => $take, '--dry-run' => true]), $this->commandOutput);
            $this->assertStringContainsString("dry run: would repair row {$row}: t1 (differs, take {$take}): JSON 12 -> "
                . ($take === StorageCellRepair::TAKE_TYPED ? '"0012"; shown "0012" -> "0012"' : '12; shown "0012" -> '), $this->commandOutput);
            $this->assertStringContainsString("--repair --take={$take} would write 1 cell(s) and leave 0", $this->commandOutput);
            $this->assertStringContainsString('dry run: nothing changed', $this->commandOutput);
            $this->assertSame(12, $this->rawRows($db)[$row]['t1'] ?? null, "$take: the dry run wrote nothing");
            $this->assertSame([StorageState::PHYSICAL_READ, $generation], [TableStorage::fresh($table)->state(), TableStorage::fresh($table)->generation()]);
            // without --take the dry run says the cell is left, with its hint
            $this->assertSame(0, $this->clean($name, ['--repair' => true, '--dry-run' => true]), $this->commandOutput);
            $this->assertStringContainsString("dry run: would leave row {$row}: t1 -> the JSON says another value", $this->commandOutput);

            $type = $table->getValueModel()->getMorphClass();
            $revisions = DB::table('revisions')->where('revisionable_type', $type)->where('revisionable_id', $row)->count();
            $audits = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count();

            // the repair, then the cleanup
            $this->assertSame(0, $this->clean($name, ['--repair' => true, '--take' => $take]), $this->commandOutput);
            $this->assertStringContainsString("repaired row {$row}: t1", $this->commandOutput);
            $this->assertStringContainsString("took t1 (differs, take {$take}): JSON 12 -> ", $this->commandOutput);
            $this->assertStringContainsString("{$name}: cleaned", $this->commandOutput);
            $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
            $audit = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->orderBy('id')->get()
                ->first(function ($r) {
                    $details = json_decode(strval($r->attestation ?? ''), true);
                    return is_array($details) && ($details['operation'] ?? null) === 'cells_repaired';
                });
            $this->assertNotNull($audit, "$take: the repair is in the storage history");
            $details = json_decode(strval($audit->attestation), true);
            $this->assertSame([$take, 1, ['t1'], [$row]], [$details['take'] ?? null, $details['rows'] ?? null, $details['columns'] ?? null, $details['row_ids'] ?? null]);
            $this->assertGreaterThan($audits, DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count());

            $after = DB::table('revisions')->where('revisionable_type', $type)->where('revisionable_id', $row)->count();
            if ($take === StorageCellRepair::TAKE_TYPED) {
                $this->assertSame('0012', $shownOf(), 'typed: what the screens showed is kept');
                $this->assertStringContainsString('the snapshots are the same', $this->commandOutput);
                $this->assertSame($revisions, $after, 'typed: nothing shown changed, no revision');
            } else {
                $this->assertSame('12', strval($shownOf()), 'json: the value of the JSON is taken');
                $this->assertStringContainsString('--take=json changed what Exment shows in 1 cell(s)', $this->commandOutput);
                $this->assertStringContainsString('the snapshots are the same', $this->commandOutput);
                $this->assertSame($revisions + 1, $after, 'json: a revision of the row');
                $revision = DB::table('revisions')->where('revisionable_type', $type)->where('revisionable_id', $row)->orderByDesc('id')->first();
                $this->assertNotNull($revision);
                $this->assertSame('value', $revision->key);
                $this->assertSame('0012', json_decode(strval($revision->old_value), true)['t1'] ?? null);
                $this->assertSame('12', strval(json_decode(strval($revision->new_value), true)['t1'] ?? ''));
            }
            // the other row and the other column did not change
            $other = $this->freshTable($name)->getValueModel()->find($ids[1]);
            $this->assertInstanceOf(CustomValue::class, $other);
            $this->assertSame('other', $other->getValue('t1'));
            // and the row saves again
            /** @var CustomValue $model */
            $model = $this->freshTable($name)->getValueModel()->find($row);
            $model->setValue('num', 5)->save();
            $this->assertSame($take === StorageCellRepair::TAKE_TYPED ? '0012' : '12', strval($shownOf()), "$take: the save keeps the repaired value");
        }
    }

    /**
     * A reference written as "1.0" or "01" (the API takes them, and an older site can have them in its JSON) names record 1
     * on the screens. No form of the cleanup may lose it: the record is still shown after it, or the command stops with the
     * row in its output.
     */
    public function testAReferenceWrittenAsADecimalIsNotLost(): void
    {
        $ways = ['plain' => [], 'repair' => ['--repair' => true]];
        foreach (StorageCellRepair::TAKES as $take) {
            $ways[$take] = ['--repair' => true, '--take' => $take];
        }
        foreach ($ways as $way => $options) {
            $table = $this->newTable('hyb_clr_' . $way[0] . substr(md5((string)microtime(true)), 0, 6), [
                ['ref', ColumnType::SELECT_TABLE, ['select_target_table' => CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT)?->id]],
                ['usr', ColumnType::USER, []],
            ]);
            $name = $table->table_name;
            $db = getDBTableName($table);
            $this->asAdmin();
            $written = ['1.0', '01', '1'];
            $rows = [];
            // before the first conversion, and by a save of a table that reads its typed columns
            foreach (['before', 'after'] as $when) {
                foreach ($written as $text) {
                    /** @var CustomValue $model */
                    $model = $this->freshTable($name)->getValueModel();
                    $model->setValue(['ref' => $text, 'usr' => $text])->save();
                    $rows[(int)$model->id] = "$when: \"$text\"";
                }
                if ($when === 'before') {
                    $this->toPhysicalRead($table);
                    $this->asAdmin();
                }
            }
            $shown = function () use ($name, $rows): array {
                $out = [];
                foreach (array_keys($rows) as $id) {
                    $model = $this->freshTable($name)->getValueModel()->find($id);
                    $this->assertInstanceOf(CustomValue::class, $model);
                    foreach (['ref', 'usr'] as $column) {
                        $out[$id][$column] = optional($model->getValue($column))->id;
                    }
                }
                return $out;
            };
            $wanted = array_fill_keys(array_keys($rows), ['ref' => 1, 'usr' => 1]);
            $this->assertEquals($wanted, $shown(), "$way: before the cleanup " . json_encode($rows));
            $code = $this->clean($name, $options);
            $this->assertEquals($wanted, $shown(), "$way: after the cleanup " . json_encode($rows) . $this->commandOutput);
            if ($code !== 0) {
                $this->assertMatchesRegularExpression('/row \d+: mismatch/', $this->commandOutput, $way);
            }
        }
    }

    /**
     * Two rows changed outside Exment, each to be repaired from another side: --rows limits --repair --take (and its
     * --dry-run) to the rows named. The first run keeps the typed value of row A and leaves row B (the table stays
     * physical_read); the second takes the JSON of row B, and the table is cleaned. Wrong --rows are refused.
     */
    public function testRowsLetEachRowTakeItsOwnSide(): void
    {
        $name = 'hyb_clw_' . substr(md5((string)microtime(true)), 0, 6);
        $table = $this->newTable($name, [
            ['t1', ColumnType::TEXT, []],
            ['num', ColumnType::INTEGER, []],
        ]);
        $this->toPhysicalRead($table);
        $this->asAdmin();
        $table = $this->freshTable($name);
        $db = getDBTableName($table);
        $ids = [];
        foreach ([['t1' => '0012', 'num' => 1], ['t1' => '0034', 'num' => 2], ['t1' => 'same', 'num' => 3]] as $values) {
            /** @var CustomValue $model */
            $model = $table->getValueModel();
            $model->setValue($values)->save();
            $ids[] = (int)$model->id;
        }
        [$a, $b] = $ids;
        DB::statement('update `' . $db . '` set `value` = JSON_SET(`value`, \'$."t1"\', 12) where `id` = ?', [$a]);
        DB::statement('update `' . $db . '` set `value` = JSON_SET(`value`, \'$."t1"\', 34) where `id` = ?', [$b]);
        $shown = function (int $id) use ($name) {
            $model = $this->freshTable($name)->getValueModel()->find($id);
            $this->assertInstanceOf(CustomValue::class, $model);
            return strval($model->getValue('t1'));
        };

        // wrong --rows: refused, nothing changed
        $this->assertSame(1, $this->clean($name, ['--repair' => true, '--take' => 'typed', '--rows' => 'x,1']));
        $this->assertStringContainsString('--rows must be row ids separated by commas', $this->commandOutput);
        $this->assertSame(1, $this->clean($name, ['--rows' => (string)$a]));
        $this->assertStringContainsString('--rows goes with --repair', $this->commandOutput);
        $this->assertSame(1, $this->clean($name, ['--repair' => true, '--take' => 'typed', '--rows' => "{$a},999999"]));
        $this->assertStringContainsString('--rows names rows the table does not have: 999999', $this->commandOutput);
        $this->assertSame(12, $this->rawRows($db)[$a]['t1'] ?? null);

        // the dry run lists only the rows named
        $this->assertSame(0, $this->clean($name, ['--repair' => true, '--take' => 'json', '--rows' => (string)$b, '--dry-run' => true]), $this->commandOutput);
        $this->assertStringContainsString("would repair row {$b}: t1 (differs, take json)", $this->commandOutput);
        $this->assertStringNotContainsString("row {$a}: t1", $this->commandOutput);
        $this->assertStringContainsString("--take=json --rows={$b} would write 1 cell(s) and leave 0", $this->commandOutput);

        // row A keeps the typed value; row B is left: not cleaned yet
        $this->assertSame(1, $this->clean($name, ['--repair' => true, '--take' => 'typed', '--rows' => (string)$a]));
        $this->assertStringContainsString("took t1 (differs, take typed)", $this->commandOutput);
        $this->assertStringContainsString("repaired row {$a}: t1", $this->commandOutput);
        $this->assertStringNotContainsString("repaired row {$b}", $this->commandOutput);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        $this->assertSame('0012', $this->rawRows($db)[$a]['t1'] ?? null, 'row A: the JSON set to the typed value');
        $this->assertSame(34, $this->rawRows($db)[$b]['t1'] ?? null, 'row B: left as it was');

        // row B takes the JSON: no row differs any more, the table is cleaned
        $this->assertSame(0, $this->clean($name, ['--repair' => true, '--take' => 'json', '--rows' => (string)$b]), $this->commandOutput);
        $this->assertStringContainsString("took t1 (differs, take json)", $this->commandOutput);
        $this->assertStringContainsString("{$name}: cleaned", $this->commandOutput);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
        $this->assertSame('0012', $shown($a), 'row A keeps what the screens showed');
        $this->assertSame('34', $shown($b), 'row B takes the value of the JSON');
        $this->assertSame('same', $shown($ids[2]));
    }

    // ------------------------------------------------------------------ helpers

    /** The SQL type of the typed text column of a column (for an ALTER ... MODIFY of its collation). */
    private function textSqlType(\Exceedone\Exment\Model\CustomColumn $column): string
    {
        $type = \Exceedone\Exment\Services\Storage\PhysicalColumnType::of($column);
        if ($type === \Exceedone\Exment\Services\Storage\PhysicalColumnType::MEDIUMTEXT) {
            return 'MEDIUMTEXT';
        }
        return $type === \Exceedone\Exment\Services\Storage\PhysicalColumnType::VARCHAR768 ? 'VARCHAR(768)' : 'VARCHAR(255)';
    }

    /**
     * @param array<string, mixed> $options
     */
    private function clean(string $name, array $options = []): int
    {
        System::clearCache();
        System::clearRequestSession();
        return $this->artisanCall(['table' => $name, '--force' => true] + $options);
    }

    /** @var string what the last command printed */
    private $commandOutput = '';

    /**
     * exment:storage-clean, its output kept in $this->commandOutput.
     *
     * @param array<string, mixed> $parameters
     */
    private function artisanCall(array $parameters): int
    {
        $buffer = new \Symfony\Component\Console\Output\BufferedOutput();
        $code = Artisan::call('exment:storage-clean', $parameters, $buffer);
        $this->commandOutput = $buffer->fetch();
        return $code;
    }

    /** Something writes while the command runs: the rows are named, and the exit code says it. */
    public function testRowsEmptiedWhileItRunsAreNamed(): void
    {
        $table = $this->physicalTable('hyb_clw_');
        $ids = $this->seedRows($table);
        $db = getDBTableName($table);
        $pcol = PhysicalNaming::stagingColumn(CustomTable::getEloquent($table->table_name)->custom_columns_cache->firstWhere('column_name', 'text'));
        $done = false;
        DB::listen(function ($query) use (&$done, $db, $pcol, $ids) {
            if ($done || !str_contains($query->sql, 'custom_table_storage_transitions') || !in_array(StorageState::CLEANED, $query->bindings, true)) {
                return;
            }
            $done = true;
            DB::table($db)->where('id', $ids[1])->update([$pcol => null]);
            DB::statement("update `{$db}` set `value` = json_set(`value`, '$.text', 'around Exment') where `id` = ?", [$ids[2]]);
            DB::table($db)->where('id', $ids[3])->update([$pcol => 'another value']);
        });
        $this->savedLongAgo($table);
        $this->assertSame(1, $this->clean($table->table_name), $this->commandOutput);
        $this->assertTrue($done);
        $this->assertStringContainsString(exmtrans('storage_conversion.clean_emptied', ['count' => 1]), $this->commandOutput);
        $this->assertStringContainsString("id {$ids[1]}: text (updated_at", $this->commandOutput);
        $this->assertStringContainsString(exmtrans('storage_conversion.clean_json_only', ['count' => 1]), $this->commandOutput);
        $this->assertStringContainsString("id {$ids[2]}: text (updated_at", $this->commandOutput);
        $this->assertStringContainsString(exmtrans('storage_conversion.clean_changed_silently', ['count' => 1]), $this->commandOutput);
        $this->assertStringContainsString("id {$ids[3]} (updated_at 2020-01-02 03:04:05)", $this->commandOutput, 'another value, and nobody saved it');
        $this->assertStringContainsString(exmtrans('storage_conversion.clean_after'), $this->commandOutput);
    }

    protected function tearDown(): void
    {
        foreach (glob(storage_path('logs') . '/storage-clean_hyb_cl*') ?: [] as $file) {
            unlink($file);
        }
        parent::tearDown();
    }

    /** The rows as they are after years: the time of the save is not the time of the test. */
    private function savedLongAgo(CustomTable $table): void
    {
        DB::table(getDBTableName($table))->update(['updated_at' => '2020-01-02 03:04:05']);
    }

    /** Another value in the typed column and no save: not the work of a user, alone and together with one. */
    public function testAValueChangedWithoutASaveIsReported(): void
    {
        foreach ([false, true] as $together) {
            $table = $this->physicalTable('hyb_cls_');
            $ids = $this->seedRows($table);
            $this->savedLongAgo($table);
            DB::table(getDBTableName($table))->where('id', $ids[2])->update(['updated_at' => null]);
            $name = $table->table_name;
            $pcol = PhysicalNaming::stagingColumn(CustomTable::getEloquent($name)->custom_columns_cache->firstWhere('column_name', 'text'));
            $this->whileItRuns(function () use ($name, $ids, $pcol, $together) {
                DB::table(getDBTableName(CustomTable::getEloquent($name)))->whereIn('id', [$ids[1], $ids[2]])->update([$pcol => 'cut']);
                if ($together) {
                    getModelName(CustomTable::getEloquent($name))::find($ids[0])->setValue(['text' => 'changed by a user'])->save();
                }
            });
            $this->assertSame(1, $this->clean($name), $this->commandOutput);
            $this->assertStringContainsString(exmtrans('storage_conversion.clean_changed_silently', ['count' => 2]), $this->commandOutput);
            $this->assertStringContainsString("id {$ids[1]} (updated_at 2020-01-02 03:04:05)", $this->commandOutput);
            $this->assertStringContainsString("id {$ids[2]} (updated_at -)", $this->commandOutput);
            $this->assertStringContainsString('_changed.csv', $this->commandOutput);
            $this->assertStringNotContainsString(exmtrans('storage_conversion.clean_nothing_to_do'), $this->commandOutput);
            $listed = exmtrans('storage_conversion.clean_saved_ids', ['changed' => strval($ids[0]), 'added' => '-', 'deleted' => '-']);
            $this->assertSame($together, str_contains($this->commandOutput, $listed), $this->commandOutput);
        }
    }

    /** The time of the last save is how a save is told from a fault: the command never writes it. */
    public function testTheTimeOfTheLastSaveStays(): void
    {
        $table = $this->physicalTable('hyb_clt_');
        $this->seedRows($table);
        $this->savedLongAgo($table);
        $times = fn () => DB::table(getDBTableName($table))->distinct()->pluck('updated_at')->all();
        $was = $times();
        $this->assertCount(1, $was);
        $this->assertSame(0, $this->clean($table->table_name, ['--repair' => true]), $this->commandOutput);
        $this->assertSame($was, $times());
        $this->assertSame(0, $this->clean($table->table_name, ['--rehydrate' => true]), $this->commandOutput);
        $this->assertSame($was, $times());
    }

    /** What $write does while the command runs, once, just before the table is marked as cleaned. */
    private function whileItRuns(\Closure $write): void
    {
        $done = false;
        DB::listen(function ($query) use (&$done, $write) {
            if ($done || !str_contains($query->sql, 'custom_table_storage_transitions') || !in_array(StorageState::CLEANED, $query->bindings, true)) {
                return;
            }
            $done = true;
            $write();
        });
    }

    /** More rows than the screen lists: every id is in a file, without values; without the file, in the log. */
    public function testEveryIdIsKept(): void
    {
        $files = fn (): array => glob(storage_path('logs') . '/storage-clean_hyb_cl*') ?: [];
        /** @var \ArrayObject<int, \Illuminate\Log\Events\MessageLogged> $log */
        $log = new \ArrayObject();
        \Illuminate\Support\Facades\Log::listen(function (\Illuminate\Log\Events\MessageLogged $message) use ($log) {
            $log->append($message);
        });
        foreach (['file', 'log'] as $where) {
            $table = $this->physicalTable('hyb_clf_');
            $this->seedRows($table);
            $name = $table->table_name;
            $db = getDBTableName($table);
            $columns = implode(', ', array_map(fn ($column) => "`{$column}`", array_filter(DB::getSchemaBuilder()->getColumnListing($db), fn ($column) => !in_array($column, ['id', 'suuid'], true) && !str_starts_with($column, 'column_'))));
            $first = intval(DB::table($db)->min('id'));
            for ($i = 0; $i < StorageCleanCommand::LISTED_CELLS + 20; $i++) {
                DB::statement("insert into `{$db}` (`suuid`, {$columns}) select ?, {$columns} from `{$db}` where `id` = ?", [substr(md5($name . $i), 0, 20), $first]);
            }
            $pcol = PhysicalNaming::stagingColumn(CustomTable::getEloquent($name)->custom_columns_cache->firstWhere('column_name', 'text'));
            $all = DB::table($db)->orderBy('id')->pluck('id')->map(fn ($id) => intval($id))->all();
            $this->whileItRuns(function () use ($db, $pcol) {
                DB::table($db)->update([$pcol => null]);
            });
            $before = $files();
            $log->exchangeArray([]);
            $storage = storage_path();
            if ($where === 'log') {
                app()->useStoragePath($storage . '/no_such_folder');
            }
            try {
                $this->assertSame(1, $this->clean($name), $this->commandOutput);
            } finally {
                app()->useStoragePath($storage);
            }
            $written = array_values(array_diff($files(), $before));
            $this->assertSame(StorageCleanCommand::LISTED_CELLS, substr_count($this->commandOutput, ': text (updated_at'));
            $logged = array_values(array_filter($log->getArrayCopy(), fn ($message) => str_contains($message->message, 'rows to check')));
            $this->assertCount(1, $logged);
            if ($where === 'file') {
                $this->assertCount(1, $written);
                $lines = file($written[0], FILE_IGNORE_NEW_LINES);
                $this->assertSame(array_merge(['id,columns'], array_map(fn ($id) => "{$id},text", $all)), $lines, 'ids and names of columns, no values');
                $this->assertSame(2, substr_count(str_replace('\\', '/', $this->commandOutput), basename($written[0])), 'below the list and in the summary');
                $this->assertSame(basename($written[0]), basename(strval($logged[0]->context['file'] ?? '')));
                unlink($written[0]);
                continue;
            }
            $this->assertSame([], $written);
            $this->assertSame(implode(',', $all), $logged[0]->context['ids'] ?? null);
            $this->assertStringContainsString(exmtrans('storage_conversion.clean_ids_log'), $this->commandOutput);
        }
        // nothing is written by a dry run
        $before = $files();
        $table = $this->physicalTable('hyb_cld_');
        $this->seedRows($table);
        $this->assertSame(0, $this->clean($table->table_name, ['--dry-run' => true]), $this->commandOutput);
        $this->assertSame($before, $files());
    }

    /** Records changed, added and deleted by others meanwhile are their work: counted, and nothing to do. */
    public function testRecordsSavedWhileItRunsAreNoAlarm(): void
    {
        $saves = [
            'changed' => [1, 0, 0, function (string $model, array $ids) {
                $model::find($ids[0])->setValue(['text' => 'changed by a user'])->save();
            }],
            'added' => [0, 1, 0, function (string $model, array $ids) {
                $row = new $model();
                $this->assertInstanceOf(CustomValue::class, $row);
                $row->setValue(['text' => 'added by a user'])->save();
            }],
            'deleted' => [0, 0, 1, function (string $model, array $ids) {
                $model::find($ids[1])->delete();
            }],
            'deleted for good' => [0, 0, 1, function (string $model, array $ids) {
                $model::find($ids[1])->forceDelete();
            }],
        ];
        foreach ($saves as $what => [$changed, $added, $deleted, $save]) {
            $table = $this->physicalTable('hyb_clo_');
            $ids = $this->seedRows($table);
            $this->savedLongAgo($table);
            $name = $table->table_name;
            $this->whileItRuns(fn () => $save(getModelName(CustomTable::getEloquent($name)), $ids));
            $this->assertSame(0, $this->clean($name), $what . $this->commandOutput);
            $this->assertStringContainsString(exmtrans('storage_conversion.clean_saved', compact('changed', 'added', 'deleted')), $this->commandOutput, $what);
            $this->assertStringContainsString(exmtrans('storage_conversion.clean_nothing_to_do'), $this->commandOutput, $what);
            $this->assertStringNotContainsString('restore', $this->commandOutput, $what);
            $this->assertStringNotContainsString(exmtrans('storage_conversion.clean_restore_loses'), $this->commandOutput, $what);
            $listed = match ($what) {
                'changed' => ['changed' => strval($ids[0]), 'added' => '-', 'deleted' => '-'],
                'added' => ['changed' => '-', 'added' => strval(DB::table(getDBTableName($table))->max('id')), 'deleted' => '-'],
                default => ['changed' => '-', 'added' => '-', 'deleted' => strval($ids[1])],
            };
            $this->assertStringContainsString(exmtrans('storage_conversion.clean_saved_ids', $listed), $this->commandOutput, $what);
            $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
        }
    }

    /**
     * Others save without a pause: at each comparison, once the table is in the state $comparison->state, one more record of
     * $ids is saved between the reading of the rows (snapshot()) and the one through the model.
     *
     * @param array<int, int> $ids
     */
    private function saveAtEachComparison(string $name, array $ids): SavesInBetween
    {
        $db = getDBTableName(CustomTable::getEloquent($name));
        $comparison = new SavesInBetween();
        $comparison->state = StorageState::CLEANED;
        DB::listen(function ($query) use ($name, $db, $ids, $comparison) {
            if ($comparison->saving || !isset($ids[$comparison->saves]) || strpos($query->sql, 'select `id`, `value`, `deleted_at`, `value_original`') !== 0
                || strpos($query->sql, $db) === false || DB::table('custom_tables')->where('table_name', $name)->value('storage_state') !== $comparison->state) {
                return;
            }
            $comparison->saving = true;
            getModelName(CustomTable::getEloquent($name))::find($ids[$comparison->saves])->setValue(['text' => 'saved ' . $comparison->saves])->save();
            $comparison->saves++;
            $comparison->saving = false;
        });
        return $comparison;
    }

    /** A record saved in the middle of the comparison is a saved record, not one that is read otherwise; in both directions */
    public function testARecordSavedBetweenTheTwoReadingsIsASavedOne(): void
    {
        $table = $this->physicalTable('hyb_clb_');
        $ids = array_slice($this->seedRows($table), 0, 4);
        $this->savedLongAgo($table);
        $name = $table->table_name;
        $comparison = $this->saveAtEachComparison($name, $ids);
        foreach ([StorageState::CLEANED => [], StorageState::PHYSICAL_READ => ['--rehydrate' => true]] as $state => $options) {
            $comparison->state = $state;
            $before = $comparison->saves;
            $this->assertSame(0, $this->clean($name, $options), $this->commandOutput);
            $this->assertSame($before + 2, $comparison->saves, 'saved at both comparisons');
            $this->assertSame($state, TableStorage::fresh($this->freshTable($name))->state());
        }
        foreach ($ids as $i => $id) {
            $this->assertSame("saved $i", getModelName(CustomTable::getEloquent($name))::find($id)->getValue('text'));
        }
    }

    /** A saved record that the API and the export really read otherwise than it is stored is still named, with exit code 1 */
    public function testASavedRecordReadOtherwiseIsNamed(): void
    {
        $table = $this->physicalTable('hyb_clo_');
        $ids = array_slice($this->seedRows($table), 0, 2);
        $this->savedLongAgo($table);
        $comparison = $this->saveAtEachComparison($table->table_name, $ids);
        // a reader that gives another value than the row has
        getModelName($table)::retrieved(function ($model) use ($ids, $comparison) {
            if (!$comparison->saving && $comparison->saves > 0 && intval($model->id) === $ids[$comparison->saves - 1]) {
                $model->setValue('text', 'not what is stored');
            }
        });
        $this->assertSame(1, $this->clean($table->table_name), $this->commandOutput);
        $this->assertSame(2, $comparison->saves);
        $this->assertStringContainsString(exmtrans('storage_conversion.clean_read_otherwise', ['ids' => strval($ids[1])]), $this->commandOutput);
    }

    /** @return CustomTable a table whose copy was written back by a command that stopped before the verification */
    private function rehydratedNotVerified(): CustomTable
    {
        $table = $this->physicalTable('hyb_clv_');
        $this->seedRows($table);
        $name = $table->table_name;
        $this->assertSame(0, $this->clean($name), $this->commandOutput);
        $transitions = app(StorageTransitions::class);
        $transitions->startRehydrate($this->freshTable($name));
        $status = app(\Exceedone\Exment\Services\Storage\StorageRehydrate::class)->run($this->freshTable($name), 500);
        $this->assertSame('passed', $status['result']);
        $transitions->finishRehydrate($this->freshTable($name));
        return $this->freshTable($name);
    }

    /** Stopped after the copy was written back and before its verification: the same command goes on, and the rollback works */
    public function testARehydrateStoppedBeforeItsVerificationGoesOn(): void
    {
        $name = $this->rehydratedNotVerified()->table_name;
        $transitions = app(StorageTransitions::class);
        // found with --all too; --dry-run says what is left and does not do it: the rollback stays refused
        foreach ([['table' => $name], ['--all' => true]] as $which) {
            $this->assertSame(0, $this->artisanCall($which + ['--rehydrate' => true, '--dry-run' => true]), $this->commandOutput);
            $this->assertMatchesRegularExpression("/^table $name .*\\R.*dry run: would compare/mu", $this->commandOutput);
        }
        try {
            $transitions->rollback($this->freshTable($name), $this->attestation(), false);
            $this->fail('the dry run verified the table');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $e) {
            $this->assertStringContainsString('rollback refused', $e->getMessage());
        }
        $this->assertSame(0, $this->clean($name, ['--rehydrate' => true]), $this->commandOutput);
        $transitions->rollback($this->freshTable($name), $this->attestation(), false);
        $this->assertSame(StorageState::DUALWRITE, TableStorage::fresh($this->freshTable($name))->state());
    }

    /** A plugin wrote another value into the JSON with its own SQL: said before anything is changed, with the row and the column */
    public function testARehydrateThatWouldStopIsNotStarted(): void
    {
        $table = $this->physicalTable('hyb_clp_');
        $ids = $this->seedRows($table);
        $name = $table->table_name;
        $db = getDBTableName($table);
        $this->assertSame(0, $this->clean($name), $this->commandOutput);
        $write = fn (int $id, string $value) => DB::statement('update `' . $db . '` set `value` = JSON_SET(coalesce(`value`, \'{}\'), \'$."text"\', ?) where `id` = ?', [$value, $id]);
        $write($ids[0], 'another');
        $write($ids[1], 'row 2'); // the value it has: no reason to stop
        $rows = fn () => DB::table($db)->orderBy('id')->get()->map(fn ($row) => (array)$row)->all();
        $columns = fn () => DB::connection()->getSchemaBuilder()->getColumnListing($db);
        $before = [$rows(), $columns(), TableStorage::fresh($this->freshTable($name))->generation()];
        $this->assertSame([$ids[0] => ['text']], \Exceedone\Exment\Services\Storage\StorageRehydrate::notAgreeing($this->freshTable($name)));

        $this->assertSame(1, $this->clean($name, ['--rehydrate' => true]), $this->commandOutput);
        $said = exmtrans('storage_conversion.message_json_written_around', ['rows' => "{$ids[0]} (text)", 'command' => "php artisan exment:storage-clean {$name} --repair --take=typed --rows={$ids[0]} --dry-run"]);
        $this->assertStringContainsString($said, $this->commandOutput);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($this->freshTable($name))->state());
        $this->assertSame($before, [$rows(), $columns(), TableStorage::fresh($this->freshTable($name))->generation()]);

        // the key taken away: it goes
        DB::statement('update `' . $db . '` set `value` = JSON_REMOVE(`value`, \'$."text"\') where `id` = ?', [$ids[0]]);
        $this->assertSame(0, $this->clean($name, ['--rehydrate' => true]), $this->commandOutput);
        $this->assertSame('row 1', getModelName($this->freshTable($name))::find($ids[0])->getValue('text'));
    }

    /** A record saved between the reading of the JSON and the one of the typed columns: both sides are of one moment, nothing to repair */
    public function testARecordSavedWhileTheJsonIsLookedAtAgrees(): void
    {
        $table = $this->physicalTable('hyb_clw_');
        $ids = $this->seedRows($table);
        $name = $table->table_name;
        $db = getDBTableName($table);
        // stopped while the copy is taken out: the rows still have it, a saved one no longer
        app(StorageVerifier::class)->run($table, 500);
        app(StorageTransitions::class)->startCleanup($this->freshTable($name), $this->attestation());
        $saved = 0;
        DB::listen(function ($query) use (&$saved, $name, $db, $ids) {
            if ($saved === 0 && strpos($query->sql, "select `id`, `value` from `$db`") === 0) {
                $saved = 1;
                getModelName(CustomTable::getEloquent($name))::find($ids[1])->setValue(['text' => 'saved meanwhile'])->save();
            }
        });
        $this->assertSame([], \Exceedone\Exment\Services\Storage\StorageRehydrate::notAgreeing($this->freshTable($name)));
        $this->assertSame(1, $saved);
        $this->assertSame(0, $this->clean($name, ['--rehydrate' => true]), $this->commandOutput);
        $this->assertSame('saved meanwhile', getModelName($this->freshTable($name))::find($ids[1])->getValue('text'));
    }

    /** The JSON and the typed columns do not agree any more: named, exit code 1, nothing changes, and the way back stays closed */
    public function testARehydrateThatDoesNotAgreeStops(): void
    {
        $table = $this->rehydratedNotVerified();
        $name = $table->table_name;
        $db = getDBTableName($table);
        $id = intval(DB::table($db)->min('id'));
        // written around Exment
        DB::statement('update `' . $db . '` set `value` = JSON_SET(`value`, \'$."text"\', \'another\') where `id` = ?', [$id]);
        $rows = fn () => DB::table($db)->orderBy('id')->get()->map(fn ($row) => (array)$row)->all();
        $before = $rows();
        $this->assertSame(1, $this->clean($name, ['--rehydrate' => true]), $this->commandOutput);
        $this->assertStringContainsString("row $id", $this->commandOutput);
        $this->assertStringContainsString('nothing was changed', $this->commandOutput);
        $this->assertSame($before, $rows());
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($this->freshTable($name))->state());
        try {
            app(StorageTransitions::class)->rollback($this->freshTable($name), $this->attestation(), false);
            $this->fail('the rollback was not refused');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $e) {
            $this->assertStringContainsString('rollback refused', $e->getMessage());
        }
    }

    /** A record saved by a user and another one emptied: the emptied one is named, and a restore says what it loses. */
    public function testASaveDoesNotHideAnEmptiedRow(): void
    {
        $table = $this->physicalTable('hyb_clm_');
        $ids = $this->seedRows($table);
        $name = $table->table_name;
        $pcol = PhysicalNaming::stagingColumn(CustomTable::getEloquent($name)->custom_columns_cache->firstWhere('column_name', 'text'));
        $this->whileItRuns(function () use ($name, $ids, $pcol) {
            getModelName(CustomTable::getEloquent($name))::find($ids[0])->setValue(['text' => 'changed by a user'])->save();
            DB::table(getDBTableName(CustomTable::getEloquent($name)))->where('id', $ids[1])->update([$pcol => null]);
        });
        $this->assertSame(1, $this->clean($name), $this->commandOutput);
        $this->assertStringContainsString("id {$ids[1]}: text (updated_at", $this->commandOutput);
        $this->assertStringContainsString(exmtrans('storage_conversion.clean_saved', ['changed' => 1, 'added' => 0, 'deleted' => 0]), $this->commandOutput);
        $this->assertStringContainsString(exmtrans('storage_conversion.clean_find_values'), $this->commandOutput);
        // the table is cleaned: it does not say that it is not
        $this->assertStringContainsString("{$name}: cleaned (now cleaned/", $this->commandOutput);
        $this->assertStringContainsString(exmtrans('storage_conversion.clean_done_check'), $this->commandOutput);
        $this->assertStringNotContainsString('NOT cleaned', $this->commandOutput);
        $this->assertStringNotContainsString(exmtrans('storage_conversion.clean_nothing_to_do'), $this->commandOutput);
    }

    /** It asks at a terminal; with --yes or --force it prints the same; without a terminal and them it changes nothing. */
    public function testTheQuestionBeforeItStarts(): void
    {
        $table = $this->physicalTable('hyb_clq_');
        $this->seedRows($table);
        $ask = exmtrans('storage_conversion.clean_before_ask');
        $notice = exmtrans('storage_conversion.clean_before', ['tables' => $table->table_name]);
        $run = function (?string $answer, array $options = []) use ($table): array {
            $code = $this->answered($answer, ['table' => $table->table_name] + $options);
            return [$code, preg_replace('/\s+/u', '', $this->commandOutput)];
        };
        $has = fn (string $text, string $output): bool => str_contains($output, preg_replace('/\s+/u', '', $text));

        [$code, $output] = $run('no');
        $this->assertSame(1, $code);
        $this->assertTrue($has($ask, $output) && $has($notice, $output), $output);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());

        [$code, $output] = $run('yes');
        $this->assertSame(0, $code, $output);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());

        // --force: no question, the notice
        [$code, $output] = $run('no', ['--rehydrate' => true, '--force' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertTrue($has($notice, $output) && !$has($ask, $output), $output);

        // an automatic run: nobody can answer, so nothing is changed without --yes
        [$code, $output] = $run(null, ['--no-interaction' => true]);
        $this->assertSame(1, $code, $output);
        $this->assertTrue($has(exmtrans('storage_conversion.clean_needs_yes'), $output) && !$has($ask, $output), $output);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        [$code, $output] = $run(null, ['--no-interaction' => true, '--dry-run' => true]);
        $this->assertSame(0, $code, $output);
        [$code, $output] = $run(null, ['--no-interaction' => true, '--yes' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertTrue($has($notice, $output), $output);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
    }

    /** In production --yes is asked for, and is enough. */
    public function testInProductionYesIsEnough(): void
    {
        $table = $this->physicalTable('hyb_clp_');
        $this->seedRows($table);
        $env = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->assertSame(1, $this->artisanCall(['table' => $table->table_name]), $this->commandOutput);
            $this->assertStringContainsString('production: run it with --yes', $this->commandOutput);
            $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
            $this->assertSame(0, $this->artisanCall(['table' => $table->table_name, '--yes' => true]), $this->commandOutput);
        } finally {
            $this->app['env'] = $env;
        }
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($table)->state());
    }

    /**
     * The command with an answer to its question, as at a terminal (null: none).
     *
     * @param array<string, mixed> $parameters
     */
    private function answered(?string $answer, array $parameters): int
    {
        $input = new \Symfony\Component\Console\Input\ArrayInput(['command' => 'exment:storage-clean'] + $parameters);
        if ($answer !== null) {
            $stream = fopen('php://memory', 'r+');
            $this->assertNotFalse($stream);
            fwrite($stream, $answer . PHP_EOL);
            rewind($stream);
            $input->setStream($stream);
        }
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        $code = app(\Illuminate\Contracts\Console\Kernel::class)->handle($input, $output);
        $this->commandOutput = $output->fetch();
        return $code;
    }

    /**
     * Five rows: values a typed column cannot give back as written, a value longer than its typed column, a key that is
     * not a column, and a deleted row (the last).
     *
     * @return array<int, int>
     */
    private function seedRows(CustomTable $table): array
    {
        $ids = [];
        foreach ([1, 2, 3, 4, 5] as $i) {
            $values = ['text' => "row $i"] + self::VALUES;
            if ($i === 3) {
                $values['email'] = str_repeat('m', 300) . '@example.com';
            }
            if ($i === 4) {
                $values['int'] = '7';
                $values['tags'] = ['c'];
            }
            /** @var CustomValue $model */
            $model = $table->getValueModel();
            $model->setValue($values)->save();
            $ids[] = (int)$model->id;
        }
        ValueBulkWriter::setKey(getDBTableName($table), $ids[0], 'extra_key', 'kept');
        /** @var CustomValue $last */
        $last = $table->getValueModel()->find($ids[4]);
        $last->delete();
        $this->assertNotNull(DB::table(getDBTableName($table))->where('id', $ids[4])->value('deleted_at'));
        return $ids;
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

    /**
     * The stored JSON of every row, its keys in order.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rawRows(string $db): array
    {
        $out = [];
        foreach (DB::table($db)->orderBy('id')->get(['id', 'value', PhysicalNaming::VALUE_ORIGINAL]) as $row) {
            $value = json_decode((string)$row->value, true);
            $value = is_array($value) ? $value : [];
            ksort($value);
            $out[(int)$row->id] = $value;
        }
        return $out;
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array{value: array<string, mixed>, text: array<string, mixed>}>
     */
    private function publics(CustomTable $table, array $ids): array
    {
        $table = $this->freshTable($table->table_name);
        $out = [];
        foreach ($ids as $id) {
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
            $out[$id] = ['value' => $value, 'text' => $text];
        }
        return $out;
    }

    /**
     * The values of the rows of the API list, in the order of the ids.
     *
     * @return array<int, mixed>
     */
    private function apiValues(CustomTable $table, string $token): array
    {
        System::clearCache();
        System::clearRequestSession();
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $route->controller = null;
        }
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
        $format->filebasename('storageclean')->background();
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
