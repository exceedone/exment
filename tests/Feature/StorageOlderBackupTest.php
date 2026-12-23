<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\CopiedRows;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An older backup imported over the database (with the mysql command, all of it or a few tables): custom_tables says what was
 * true then, the runs of the conversions done meanwhile stay. A second conversion took them for its own: nothing was copied,
 * and the screens showed empty values.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageOlderBackupTest extends FeatureTestBase
{
    use IsolatedStorageFixture;
    use TablesOfEveryStorage;

    private const NOW = ['storage_mode', 'storage_state', 'storage_generation'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        $this->isolatedStorageSetUp();
        if (DB::connection()->getDriverName() === 'sqlsrv') {
            $this->markTestSkipped('MySQL / MariaDB');
        }
    }

    protected function tearDown(): void
    {
        config(['exment.data_encryption_keys' => '']);
        DataKeys::reset();
        parent::tearDown();
    }

    /** A JSON table with five records, one of them in the trash, and an encrypted column. */
    private function filled(): CustomTable
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
        $table = $this->newTable('hyb_ob_' . substr(md5(uniqid('', true)), 0, 6), [
            ['label', ColumnType::TEXT, []], ['num', ColumnType::INTEGER, []], ['note', ColumnType::TEXTAREA, []],
            ['secret', ColumnType::TEXT, ['encrypted' => '1']],
        ]);
        for ($i = 1; $i <= 5; $i++) {
            $model = $table->getValueModel();
            $model->setValue(['label' => "v$i", 'num' => $i, 'secret' => "s$i"] + ($i % 2 === 0 ? ['note' => "long $i"] : []))->save();
            if ($i === 3) {
                $model->delete();
            }
        }
        return $this->fresh($table->table_name);
    }

    /** @return array<int, string> what the screens show, the trash too */
    private function shown(CustomTable $table): array
    {
        return $this->fresh($table->table_name)->getValueModel()->query()->withTrashed()->orderBy('id')->get()
            ->map(fn ($row) => implode('/', array_map(fn ($name) => strval($row->getValue($name)), ['label', 'num', 'note', 'secret'])))->all();
    }

    /** custom_tables of a backup from before the conversion, and the table of the values too when asked. */
    private function importOlder(CustomTable $table, bool $values): CustomTable
    {
        DB::table('custom_tables')->where('id', $table->id)->update(array_combine(self::NOW, ['json', 'json', 0]));
        if ($values) {
            $db = getDBTableName($table);
            $drop = array_filter(Schema::getColumnListing($db), fn ($column) => PhysicalNaming::isInternalAttribute($column));
            Schema::table($db, fn ($blueprint) => $blueprint->dropColumn(array_values($drop)));
        }
        SchemaColumns::changed();
        TableStorage::forgetInstalled();
        return $this->fresh($table->table_name);
    }

    public function testTheRunsOfAnEarlierConversionDoNotCount(): void
    {
        foreach ([true, false] as $values) {
            $table = $this->filled();
            $expected = $this->shown($table);
            $this->toPhysicalRead($table);
            $before = TableStorage::fresh($table)->generation();
            $table = $this->importOlder($table, $values);
            if (!$values) {
                // the typed columns are still there, with values of then
                $table->getValueModel()->query()->orderBy('id')->first()?->setValue(['label' => 'changed'])->save();
                $expected[0] = str_replace('v1/', 'changed/', $expected[0]);
            }
            $this->toPhysicalRead($table);
            $this->assertSame($expected, $this->shown($table));
            $this->assertGreaterThan($before, TableStorage::fresh($table)->generation());
            $run = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_BACKFILL, TableStorage::fresh($table)->generation() - 1);
            $this->assertSame(5, StorageRunRepository::counts($run)['rows'] ?? null, 'copied again');
        }
    }

    /** Whatever the records say: the screens never read typed columns that miss a value. */
    public function testTheSwitchLooksAtTheRows(): void
    {
        $table = $this->filled();
        $expected = $this->shown($table);
        app(PhysicalSchemaManager::class)->provision($table);
        CopiedRows::assertJsonHasTheValues($table);
        $refused = function (string $why) use ($table): void {
            try {
                CopiedRows::assertCopied($table);
                $this->fail($why);
            } catch (StorageConversionException $ex) {
                $this->assertStringNotContainsString('storage_conversion.', $ex->getMessage());
            }
        };
        $refused('nothing is copied');
        app(PhysicalSchemaManager::class)->deprovision($table);
        $this->toPhysicalRead($this->fresh($table->table_name));
        $table = $this->fresh($table->table_name);
        CopiedRows::assertCopied($table);
        // one value of one record, in the trash
        $db = getDBTableName($table);
        $id = DB::table($db)->whereNotNull('deleted_at')->value('id');
        DB::table($db)->where('id', $id)->update([PhysicalNaming::stagingColumn($this->column($table, 'num')) => null]);
        $refused('a value of a record in the trash is missing');
        // kept in value_original (a value its column cannot hold): shown
        DB::table($db)->where('id', $id)->update([PhysicalNaming::VALUE_ORIGINAL => '{"num": "3"}']);
        CopiedRows::assertCopied($table);
        $this->assertSame($expected, $this->shown($table));
    }

    /** Cancelled, all values of a record emptied, converted again: the typed columns of then are not the values of now. */
    public function testARecordEmptiedAfterACancelIsCopiedAsItIs(): void
    {
        $table = $this->filled();
        app(PhysicalSchemaManager::class)->provision($table);
        $transitions = app(StorageTransitions::class);
        $transitions->startDualWrite($table);
        sleep(1);
        $transitions->startBackfill($table, $this->attestation());
        app(StorageBackfill::class)->run($table, 500, 100);
        $transitions->cancel($table);
        $table = $this->fresh($table->table_name);
        $ids = $table->getValueModel()->query()->orderBy('id')->pluck('id')->all();
        // no key left, as a save leaves it; and the other forms an empty value has
        $empty = ['[]', '{}', '{"label": null, "num": null, "note": null, "secret": null}'];
        foreach ($empty as $i => $value) {
            DB::table(getDBTableName($table))->where('id', $ids[$i])->update(['value' => $value]);
        }
        $expected = $this->shown($table);
        $this->assertCount(3, array_filter($expected, fn ($row) => trim($row, '/') === ''));
        $this->toPhysicalRead($table);
        $this->assertSame($expected, $this->shown($table));
        CopiedRows::assertJsonHasTheValues($this->fresh($table->table_name));
    }

    /** The settings of a table with typed columns only are the older ones of a JSON table: a conversion would empty its columns. */
    public function testValuesThatAreInTheTypedColumnsAloneAreNotOverwritten(): void
    {
        $table = $this->makeTable('only', 'hyb_ob_', [['label', ColumnType::TEXT, []], ['num', ColumnType::INTEGER, []]]);
        $table->getValueModel()->setValue(['label' => 'a', 'num' => 1])->save();
        $was = DB::table('custom_tables')->where('id', $table->id)->first(self::NOW);
        $table = $this->importOlder($table, false);
        app(PhysicalSchemaManager::class)->provision($table);
        $refused = function () use ($table): void {
            try {
                app(StorageTransitions::class)->startDualWrite($table);
                $this->fail('the values are in the typed columns alone');
            } catch (StorageConversionException $ex) {
                $this->assertSame(StorageState::PROVISIONED, TableStorage::fresh($table)->state());
            }
        };
        $refused();
        // the same with older settings from after a cancel
        DB::table('custom_table_storage_transitions')->insert(['custom_table_id' => $table->id, 'from_state' => 'dualwrite', 'to_state' => 'provisioned', 'from_generation' => 0, 'to_generation' => 0]);
        $refused();
        // the settings of now again: everything is there
        DB::table('custom_tables')->where('id', $table->id)->update((array)$was);
        System::clearCache();
        $this->assertSame('a', $this->fresh($table->table_name)->getValueModel()->query()->first()?->getValue('label'));
    }

    /** exment:storage-clean --repair --take=typed with typed columns that were never filled: it counts and stops. */
    public function testTheRepairDoesNotEraseValuesThatWereNeverCopied(): void
    {
        $table = $this->filled();
        $this->toPhysicalRead($table);
        $db = getDBTableName($table);
        $num = PhysicalNaming::stagingColumn($this->column($this->fresh($table->table_name), 'num'));
        $json = fn () => DB::table($db)->orderBy('id')->pluck('value')->map(fn ($value) => json_decode($value, true)['num'] ?? null)->all();
        $was = $json();
        $run = function (array $options) use ($table): array {
            $code = \Artisan::call('exment:storage-clean', ['table' => $table->table_name, '--force' => true, '--repair' => true] + $options);
            return [$code, \Artisan::output()];
        };
        DB::table($db)->update([$num => null]);
        [$code, $output] = $run(['--take' => 'typed']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('num 5', $output);
        $this->assertStringContainsString('--empty-json-values', $output);
        $this->assertSame($was, $json());
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        // these rows only
        $this->assertStringContainsString('num 1', $run(['--take' => 'typed', '--rows' => strval(DB::table($db)->min('id'))])[1]);
        // the typed side was changed outside Exment, and the JSON is the old one: as before
        $id = DB::table($db)->min('id');
        DB::table($db)->update([$num => DB::raw('id + 100')]);
        $this->assertStringNotContainsString('--empty-json-values', $run(['--take' => 'typed', '--rows' => strval($id)])[1]);
        $this->assertEquals($id + 100, $json()[0], 'the other rows still differ: the copy stays');
        // asked for by its name
        DB::table($db)->where('id', $id)->update([$num => null]);
        $run(['--take' => 'typed', '--rows' => strval($id), '--empty-json-values' => true]);
        $this->assertNull($json()[0]);
        $this->assertSame(array_slice($was, 1), array_slice($json(), 1));
    }

    /** The migration that adds the storage columns finds the tables of an 8.0 that ran on this database before. */
    public function testTheMigrationEmptiesTheRecordsOfTheFirstTryOnly(): void
    {
        $rows = DB::table('custom_tables')->get(array_merge(['id'], self::NOW));
        $devices = Schema::hasTable('login_2factor_devices');
        $tables = array_merge(['custom_table_storage_runs', 'custom_table_storage_pending_rows', 'custom_table_storage_transitions'], $devices ? ['login_2factor_devices'] : []);
        $kept = array_map(fn ($name) => array_map(fn ($row) => (array)$row, DB::table($name)->get()->all()), array_combine($tables, $tables));
        $fill = function () use ($devices): void {
            $run = StorageRunRepository::create(1, StorageRunRepository::KIND_BACKFILL, 1, 0);
            StorageRunRepository::addPending($run, 1, 1, 'conflict');
            DB::table('custom_table_storage_transitions')->insert(['custom_table_id' => 1, 'from_state' => 'json', 'to_state' => 'dualwrite', 'from_generation' => 0, 'to_generation' => 1]);
            !$devices || DB::table('login_2factor_devices')->insert(['login_user_id' => 1, 'selector' => substr(md5(uniqid('', true)), 0, 24), 'token_hash' => str_repeat('0', 64), 'expires_at' => now()->addDay()]);
        };
        $counts = fn () => array_map(fn ($name) => DB::table($name)->count(), $tables);
        $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_11_25_000000_add_storage_columns_to_custom_tables.php';
        try {
            $fill();
            $before = $counts();
            $migration->up();
            $this->assertSame($before, $counts(), 'the columns are there: nothing is touched');
            Schema::table('custom_tables', fn ($blueprint) => $blueprint->dropColumn(self::NOW));
            SchemaColumns::changed();
            $migration->up();
            $this->assertSame(array_fill(0, count($tables), 0), $counts());
            $fill();
            $migration->up();
            $this->assertSame(array_fill(0, count($tables), 1), $counts(), 'once only');
        } finally {
            if (!Schema::hasColumn('custom_tables', 'storage_generation')) {
                $migration->up();
            }
            foreach ($rows as $row) {
                DB::table('custom_tables')->where('id', $row->id)->update(array_intersect_key((array)$row, array_flip(self::NOW)));
            }
            foreach ($kept as $name => $all) {
                DB::table($name)->delete();
                foreach (array_chunk($all, 200) as $some) {
                    DB::table($name)->insert($some);
                }
            }
            TableStorage::forgetInstalled();
            System::clearCache();
        }
    }
}
