<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\LateRows;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * Rows written in the form of before: a save that began before a table was converted (or converted back) and lost the
 * lock of its transaction writes after it, in the form it read at its start. The values of such a row are never lost.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageLateRowsTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!StorageDefaults::driverSupported()) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'json']);
    }

    private const CHOICES = ['select_item' => "red\nblue\ngreen"];

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    /** A table made as JSON with one record, converted to $state */
    private function converted(string $state): CustomTable
    {
        $name = 'hyb_late_' . substr(md5(uniqid('', true)), 0, 6);
        $table = $this->newTable($name, [
            ['code', ColumnType::TEXT, ['index_enabled' => '1']], ['qty', ColumnType::INTEGER, ['index_enabled' => '1']], ['color', ColumnType::SELECT, self::CHOICES],
            ['several', ColumnType::SELECT, self::CHOICES + ['multiple_enabled' => '1']],
        ]);
        $table->getValueModel()->setValue(['code' => 'first', 'qty' => '1', 'color' => 'red', 'several' => ['red']])->save();
        if ($state === StorageState::JSON) {
            return $this->fresh($name);
        }
        $this->toPhysicalRead($this->fresh($name));
        if ($state === StorageState::CLEANED) {
            $this->assertSame(0, \Artisan::call('exment:storage-clean', ['table' => $name, '--force' => true]), \Artisan::output());
        }
        $table = $this->fresh($name);
        $this->assertSame($state, TableStorage::fresh($table)->state());
        return $table;
    }

    /**
     * A row as a save of a table that is JSON writes it, whatever the table is now (SQL: no code of Exment sees it).
     *
     * @param array<string, mixed> $values
     */
    private function lateJsonRow(CustomTable $table, array $values): int
    {
        $db = DB::connection()->getQueryGrammar()->wrapTable(getDBTableName($table));
        DB::insert("insert into $db (suuid, value, created_at, updated_at) values (?, ?, ?, ?)", [short_uuid(), json_encode((object)$values), now(), now()]);
        return intval(DB::getPdo()->lastInsertId());
    }

    private function find(CustomTable $table, int $id): CustomValue
    {
        $model = $this->fresh($table->table_name)->getValueModel()->query()->where('id', $id)->first();
        $this->assertInstanceOf(CustomValue::class, $model);
        return $model;
    }

    /** @return array<string, mixed> the row as stored */
    private function stored(CustomTable $table, int $id): array
    {
        return (array)DB::table(getDBTableName($table))->where('id', $id)->first();
    }

    /**
     * @param mixed $json
     * @return array<int, string>
     */
    private function keys($json): array
    {
        $keys = array_map('strval', array_keys((array)json_decode(strval($json), true)));
        sort($keys);
        return $keys;
    }

    /** @return array<string, array{0: string}> */
    public static function converted_states(): array
    {
        return ['typed columns only' => [StorageState::CLEANED], 'with the copy' => [StorageState::PHYSICAL_READ]];
    }

    /** The row is shown with its values, and a save of one column keeps the others */
    #[\PHPUnit\Framework\Attributes\DataProvider('converted_states')]
    public function testARowWrittenLateIsShownAndSaved(string $state): void
    {
        $table = $this->converted($state);
        $id = $this->lateJsonRow($table, ['code' => 'late', 'qty' => '7', 'color' => 'blue', 'several' => ['blue', 'green']]);
        $row = $this->find($table, $id);
        $this->assertSame(['late', '7', 'blue'], [$row->getValue('code'), strval($row->getValue('qty')), $row->getValue('color')]);

        $row->setValue('color', 'green')->save();
        $row = $this->find($table, $id);
        $this->assertSame(['late', '7', 'green'], [$row->getValue('code'), strval($row->getValue('qty')), $row->getValue('color')]);
        $stored = $this->stored($table, $id);
        $this->assertSame('late', $stored[PhysicalNaming::stagingColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent('code', $table))]);
        $this->assertSame($state === StorageState::CLEANED ? ['several'] : ['code', 'color', 'qty', 'several'], $this->keys($stored['value']));
    }

    /**
     * The way back: the table reads its JSON again, and a save that began on typed columns only writes its row without the
     * values in the JSON. Shown, and kept by the next save.
     */
    public function testARowWrittenLateOnTheWayBackIsShownAndSaved(): void
    {
        $table = $this->converted(StorageState::PHYSICAL_READ);
        app(StorageTransitions::class)->rollback($table, $this->attestation(), true);
        $table = $this->fresh($table->table_name);
        $this->assertSame(StorageState::DUALWRITE, TableStorage::fresh($table)->state());
        $id = $this->lateJsonRow($table, ['several' => ['blue']]);
        $column = fn (string $name) => PhysicalNaming::stagingColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent($name, $table));
        DB::table(getDBTableName($table))->where('id', $id)->update([$column('code') => 'late', $column('qty') => 7, $column('color') => 'blue']);
        $row = $this->find($table, $id);
        $this->assertSame(['late', '7', 'blue'], [$row->getValue('code'), strval($row->getValue('qty')), $row->getValue('color')]);
        $row->setValue('color', 'green')->save();
        $row = $this->find($table, $id);
        $this->assertSame(['late', '7', 'green'], [$row->getValue('code'), strval($row->getValue('qty')), $row->getValue('color')]);
        $this->assertSame('late', json_decode($this->stored($table, $id)['value'], true)['code'] ?? null);
    }

    /**
     * A table that went back to JSON (DUALWRITE), and a row a save wrote late as on typed columns only
     *
     * @return array{0: CustomTable, 1: int}
     */
    private function wayBack(): array
    {
        $table = $this->converted(StorageState::PHYSICAL_READ);
        app(StorageTransitions::class)->rollback($table, $this->attestation(), true);
        $table = $this->fresh($table->table_name);
        return [$table, $this->lateTypedRow($table)];
    }

    private function lateTypedRow(CustomTable $table): int
    {
        $id = $this->lateJsonRow($table, ['several' => ['blue']]);
        DB::table(getDBTableName($table))->where('id', $id)->update([$this->pcol($table, 'code') => 'late', $this->pcol($table, 'qty') => 7, $this->pcol($table, 'color') => 'blue']);
        return $id;
    }

    private function pcol(CustomTable $table, string $name): string
    {
        return PhysicalNaming::stagingColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent($name, $table));
    }

    /** @return array<int, mixed> */
    private function values(CustomTable $table, int $id): array
    {
        $row = $this->find($table, $id);
        return [$row->getValue('code'), strval($row->getValue('qty')), $row->getValue('color')];
    }

    /** From typed columns only to typed columns with the copy during a save: the row is shown rightly, and gets its copy */
    public function testARowWithoutItsCopyGetsIt(): void
    {
        $table = $this->converted(StorageState::CLEANED);
        app(StorageTransitions::class)->startRehydrate($table);
        app(\Exceedone\Exment\Services\Storage\StorageRehydrate::class)->run($this->fresh($table->table_name), 500, 1000);
        app(StorageTransitions::class)->finishRehydrate($this->fresh($table->table_name));
        $table = $this->fresh($table->table_name);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
        $id = $this->lateTypedRow($table);
        $this->assertSame(['late', '7', 'blue'], $this->values($table, $id));
        $this->assertTrue(LateRows::due(), 'looked at without a command');
        $this->assertSame(1, LateRows::lookDue(5.0));
        $json = (array)json_decode($this->stored($table, $id)['value'], true);
        ksort($json);
        $this->assertSame(['code' => 'late', 'color' => 'blue', 'qty' => '7', 'several' => ['blue']], array_map(fn ($value) => is_int($value) ? strval($value) : $value, $json));
        $this->assertSame(['late', '7', 'blue'], $this->values($table, $id));
    }

    /** A save that names some columns only - the API, an import - keeps the other ones of a row written late, in every state */
    public function testTheApiAndAnImportOfSomeColumnsKeepTheOthers(): void
    {
        config(['exment.api' => true]);
        foreach ([StorageState::CLEANED, StorageState::PHYSICAL_READ, StorageState::DUALWRITE] as $state) {
            foreach (['api', 'import'] as $way) {
                if ($state === StorageState::DUALWRITE) {
                    [$table, $id] = $this->wayBack();
                } else {
                    $table = $this->converted($state);
                    $id = $this->lateJsonRow($table, ['code' => 'late', 'qty' => '7', 'color' => 'blue']);
                }
                $name = $table->table_name;
                app('router')->getRoutes()->refreshNameLookups();
                foreach (app('router')->getRoutes()->getRoutes() as $route) {
                    $route->flushController();
                }
                $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
                if ($way === 'api') {
                    $answer = $this->put(admin_urls('webapi', 'data', $name, $id), ['value' => ['color' => 'green']])->assertOk()->json();
                    $this->assertSame('late', $answer['value']['code'] ?? null, "$state $way: the answer");
                } else {
                    $csv = "id,value.color\nID,color\n$id,green\n";
                    $this->post(admin_urls('data', $name, 'import'), ['custom_table_file' => \Illuminate\Http\UploadedFile::fake()->createWithContent("$name.csv", $csv), 'select_primary_key' => 'id'])
                        ->assertOk()->assertJson(['result' => true]);
                }
                $this->assertSame(['late', '7', 'green'], $this->values($table, $id), "$state $way");
                $stored = $this->stored($table, $id);
                $this->assertSame(['late', 7], [$stored[$this->pcol($table, 'code')], intval($stored[$this->pcol($table, 'qty')])], "$state $way: in the form of now");
            }
        }
    }

    /** What a person emptied stays empty, in every state, on both sides and also on the way back */
    public function testARowAPersonEmptiedNeverShowsOldValues(): void
    {
        foreach ([StorageState::CLEANED, StorageState::PHYSICAL_READ, StorageState::DUALWRITE, StorageState::PROVISIONED] as $state) {
            $table = $this->converted($state === StorageState::CLEANED ? $state : StorageState::PHYSICAL_READ);
            $before = intval(DB::table(getDBTableName($table))->min('id'));
            $empty = fn (int $id) => $this->find($table, $id)->setValue(['code' => null, 'qty' => null, 'color' => null, 'several' => null])->save();
            $second = $this->fresh($table->table_name)->getValueModel()->setValue(['code' => 'second', 'qty' => '2', 'color' => 'blue', 'several' => ['green']]);
            $second->save();
            $empty($before);
            if (in_array($state, [StorageState::DUALWRITE, StorageState::PROVISIONED], true)) {
                app(StorageTransitions::class)->rollback($table, $this->attestation(), true);
            }
            if ($state === StorageState::PROVISIONED) {
                app(StorageTransitions::class)->cancel($this->fresh($table->table_name));
            }
            $table = $this->fresh($table->table_name);
            $this->assertSame($state, TableStorage::fresh($table)->state());
            $empty(intval($second->id));
            foreach ([$before, intval($second->id)] as $id) {
                $this->assertSame([null, '', null], $this->values($table, $id), $state);
            }
            LateRows::lookAll(60.0);
            foreach ([$before, intval($second->id)] as $id) {
                $this->assertSame([null, '', null], $this->values($table, $id), "$state after the look");
            }
        }
    }

    /** Conversion started again after it was cancelled: the typed columns still hold what a person emptied since */
    public function testStaleTypedColumnsOfACancelledConversionAreNotShown(): void
    {
        $table = $this->converted(StorageState::PHYSICAL_READ);
        $transitions = app(StorageTransitions::class);
        $transitions->rollback($table, $this->attestation(), true);
        $transitions->cancel($this->fresh($table->table_name));
        $id = intval(DB::table(getDBTableName($table))->min('id'));
        $this->find($table, $id)->setValue(['code' => null, 'qty' => null, 'color' => null])->save();
        $this->assertNotNull($this->stored($table, $id)[$this->pcol($table, 'code')], 'left in the typed column');
        $transitions->startDualWrite($this->fresh($table->table_name));
        $this->assertSame([null, '', null], $this->values($table, $id));
        LateRows::lookAll(60.0);
        $this->assertNull($this->find($table, $id)->getValue('code'), 'after the look');
    }

    /** An encrypted column of such a row is read as its plain value, and stays encrypted in the database */
    public function testAnEncryptedColumnIsDecryptedAsAlways(): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        try {
            foreach ([StorageState::CLEANED, StorageState::PHYSICAL_READ, StorageState::DUALWRITE] as $state) {
                $name = 'hyb_late_' . substr(md5(uniqid('', true)), 0, 6);
                $this->newTable($name, [['code', ColumnType::TEXT, ['encrypted' => '1']], ['qty', ColumnType::INTEGER, []]]);
                $this->fresh($name)->getValueModel()->setValue(['code' => 'secret', 'qty' => '1'])->save();
                $table = $this->fresh($name);
                $cipher = strval(json_decode($this->stored($table, 1)['value'], true)['code']);
                $this->assertNotSame('secret', $cipher);
                $this->toPhysicalRead($table);
                if ($state === StorageState::CLEANED) {
                    $this->assertSame(0, \Artisan::call('exment:storage-clean', ['table' => $name, '--force' => true]), \Artisan::output());
                } elseif ($state === StorageState::DUALWRITE) {
                    app(StorageTransitions::class)->rollback($this->fresh($name), $this->attestation(), true);
                }
                $table = $this->fresh($name);
                if ($state === StorageState::DUALWRITE) {
                    $id = $this->lateJsonRow($table, []);
                    DB::table(getDBTableName($table))->where('id', $id)->update([$this->pcol($table, 'code') => $cipher, $this->pcol($table, 'qty') => 7]);
                } else {
                    $id = $this->lateJsonRow($table, ['code' => $cipher, 'qty' => '7']);
                }
                $this->assertSame('secret', $this->find($table, $id)->getValue('code'), $state);
                $this->assertSame(1, LateRows::lookAll(60.0, $table), $state);
                $this->assertSame('secret', $this->find($table, $id)->getValue('code'), "$state after the look");
                $stored = $this->stored($table, $id);
                $this->assertStringNotContainsString('secret', strval(json_encode($stored)), $state);
                $this->assertSame($cipher, $stored[$this->pcol($table, 'code')], $state);
            }
        } finally {
            config(['exment.data_encryption_keys' => '']);
        }
    }

    /** The looks after a conversion: right after, ten minutes, an hour ... later; found by a search only then */
    public function testTheLooksFindTheRowsAndAreDoneAfterAWeek(): void
    {
        $table = $this->converted(StorageState::CLEANED);
        $found = fn () => $this->fresh($table->table_name)->getValueQuery()->where(\Exceedone\Exment\Model\CustomColumn::getEloquent('code', $table)->getQueryKey(), 'late')->count();
        $this->assertFalse(LateRows::due(), 'the look right after was made by the command that converted it');
        $id = $this->lateJsonRow($table, ['code' => 'late', 'qty' => '7', 'color' => 'blue', 'several' => ['blue']]);
        (new \Exceedone\Exment\Middleware\LookForLateRows())->terminate(request(), null);
        $this->assertSame(0, $found());
        try {
            $rows = 0;
            foreach ([601, 3601, 86401, 604801] as $i => $seconds) {
                System::clearCache();
                $this->setLook($table, $seconds);
                $this->assertTrue(LateRows::due(), "$seconds seconds later");
                (new \Exceedone\Exment\Middleware\LookForLateRows())->terminate(request(), null);
                $this->assertFalse(LateRows::due(), "looked at $seconds seconds later");
                $this->assertSame(++$rows, $found(), "$seconds seconds later");
                $this->lateJsonRow($table, ['code' => 'late']);
            }
            $this->assertArrayNotHasKey($table->id, (array)System::storage_late_rows(), 'a week later it is over');
        } finally {
            System::storage_late_rows([]);
        }
        $stored = $this->stored($table, $id);
        $this->assertSame(['several' => ['blue']], json_decode($stored['value'], true));
        $this->assertTrue(DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->where('attestation', 'like', '%late_rows_repaired%')->exists());
        // by hand, and each update
        $this->assertSame(1, LateRows::lookAll(60.0, $table));
    }

    /** The conversion of the table seems to be $seconds ago */
    private function setLook(CustomTable $table, int $seconds): void
    {
        $entries = json_decode(strval(json_encode(System::storage_late_rows())), true);
        $entries[$table->id]['since'] = time() - $seconds;
        System::storage_late_rows($entries);
    }

    /** Out of time: it stops after a portion, and the next look goes on from there */
    public function testItStopsAfterItsTimeAndGoesOn(): void
    {
        $table = $this->converted(StorageState::CLEANED);
        $db = getDBTableName($table);
        $ids = [];
        foreach ([1, 2, 3] as $i) {
            $ids[] = $id = $this->lateJsonRow($table, ['code' => "late $i"]);
            DB::table($db)->where('id', $id)->update(['id' => $i * LateRows::PORTION + 5]);
        }
        $this->setLook($table, 700);
        $repaired = [];
        for ($i = 0; $i < 10 && LateRows::due(); $i++) {
            $repaired[] = LateRows::lookDue(0.000001);
        }
        $this->assertSame([0, 1, 1, 1], $repaired);
    }

    /** Many rows close together: the time is looked at after each, not at the end of a portion */
    public function testTheTimeIsKeptWithinAPortion(): void
    {
        $table = $this->converted(StorageState::CLEANED);
        for ($i = 0; $i < 5; $i++) {
            $this->lateJsonRow($table, ['code' => "late $i"]);
        }
        $this->setLook($table, 700);
        $repaired = [];
        for ($i = 0; $i < 10 && LateRows::due(); $i++) {
            $repaired[] = LateRows::lookDue(0.000001);
        }
        $this->assertSame([1, 1, 1, 1, 1], array_slice($repaired, 0, 5));
        $this->assertSame(5, array_sum($repaired));
    }

    /** A second connection to the same database, as another process has it */
    private function otherConnection(): \Illuminate\Database\Connection
    {
        $default = strval(config('database.default'));
        config(['database.connections.late_rows_other' => config("database.connections.$default")]);
        return DB::connection('late_rows_other');
    }

    /** Another save holds the row for long: a second at the most, the wait of the connection is what it was, and it is tried again */
    public function testARowAnotherSaveHoldsIsNotWaitedFor(): void
    {
        $table = $this->converted(StorageState::CLEANED);
        $id = $this->lateJsonRow($table, ['code' => 'late']);
        $this->setLook($table, 700);
        $waits = fn () => array_map('intval', (array)DB::selectOne('select @@session.innodb_lock_wait_timeout as a, @@session.lock_wait_timeout as b'));
        $before = $waits();
        $other = $this->otherConnection();
        $other->beginTransaction();
        try {
            $other->table(getDBTableName($table))->where('id', $id)->lockForUpdate()->first();
            $start = microtime(true);
            (new \Exceedone\Exment\Middleware\LookForLateRows())->terminate(request(), null);
            $this->assertLessThan(5.0, microtime(true) - $start);
            $this->assertSame($before, $waits());
            $this->assertFalse(LateRows::due(), 'not with the next request');
        } finally {
            $other->rollBack();
            DB::purge('late_rows_other');
        }
        $entries = $this->record();
        $entries[$table->id]['not_before'] = time() - 1;
        System::storage_late_rows($entries);
        $this->assertSame(1, LateRows::lookDue(5.0));
        $this->assertSame('late', $this->stored($table, $id)[$this->pcol($table, 'code')]);
    }

    /** @return array<int, array<string, mixed>> as in the database */
    private function record(): array
    {
        return (array)json_decode(strval(DB::table('systems')->where('system_name', 'storage_late_rows')->value('system_value')), true);
    }

    /**
     * A request that read the record at its start and writes it at its end: the changes another process made in between stay,
     * of other tables and of its own.
     */
    public function testARecordAnotherProcessWroteIsNotTakenBack(): void
    {
        $other = $this->converted(StorageState::PHYSICAL_READ);
        $table = $this->converted(StorageState::PHYSICAL_READ);
        $this->setLook($table, 700);
        $this->setLook($other, 700);
        $old = $this->record();
        System::storage_late_rows(); // read by this request

        // the other process: both tables go back
        foreach ([$table, $other] as $one) {
            app(StorageTransitions::class)->rollback($one, $this->attestation(), true);
        }
        $now = $this->record();
        $this->assertTrue($now[$table->id]['back'] ?? false);
        // what this request still has in its memory
        System::clearRequestSession();
        System::setRequestSession(sprintf(\Exceedone\Exment\Model\Define::SYSTEM_KEY_SESSION_SYSTEM_CONFIG, 'storage_late_rows'), $old);
        $this->assertTrue(LateRows::due());
        LateRows::lookDue(5.0);

        foreach ([$table, $other] as $one) {
            foreach (['generation', 'back', 'since'] as $key) {
                $this->assertSame($now[$one->id][$key], $this->record()[$one->id][$key] ?? null, $key);
            }
        }
        // and with the old record in its memory it knows that the table is on its way back
        System::setRequestSession(sprintf(\Exceedone\Exment\Model\Define::SYSTEM_KEY_SESSION_SYSTEM_CONFIG, 'storage_late_rows'), $old);
        $this->assertTrue(LateRows::onTheWayBack(TableStorage::fresh($table)));
    }

    /** A look that began on the way back, the conversion cancelled during it, and a row emptied then: it stays empty */
    public function testALookEndsWhenTheStateChangesDuringIt(): void
    {
        $table = $this->converted(StorageState::PHYSICAL_READ);
        $second = $this->fresh($table->table_name)->getValueModel()->setValue(['code' => 'second', 'qty' => '2', 'color' => 'blue']);
        $second->save();
        app(StorageTransitions::class)->rollback($table, $this->attestation(), true);
        $table = $this->fresh($table->table_name);
        $begun = TableStorage::fresh($table);
        $since = intval($this->record()[$table->id]['since']);
        app(StorageTransitions::class)->cancel($table);
        $table = $this->fresh($table->table_name);
        $id = intval($second->id);
        $this->find($table, $id)->setValue(['code' => null, 'qty' => null, 'color' => null])->save();
        $before = $this->stored($table, $id);
        $this->assertNotNull($before[$this->pcol($table, 'code')], 'left in the typed column');

        // goes on with what it began with
        $look = new \ReflectionMethod(LateRows::class, 'look');
        $result = $look->invoke(null, $table, $begun, 0, microtime(true) + 30, ['count' => 0, 'ids' => [], 'columns' => [], 'failed' => 0, 'failed_ids' => []], $since);
        $this->assertSame(0, $result['repaired']);
        $this->assertSame($before, $this->stored($table, $id));
        $this->assertSame([null, '', null], $this->values($table, $id));

        // a record that is of the state before (a process that wrote late): nothing is written with it either
        $entries = $this->record();
        $entries[$table->id] = ['since' => $since - 700, 'generation' => $begun->generation(), 'back' => true];
        System::storage_late_rows($entries);
        System::clearRequestSession();
        $this->assertSame(0, LateRows::lookDue(5.0));
        $this->assertSame($before, $this->stored($table, $id));
    }

    /** The cancel button of the page; the message it shows */
    private function cancelOnThePage(CustomTable $table): string
    {
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $this->post(admin_url('storage_conversion/' . $table->id . '/cancel'))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        return implode(' ', (array)(session('toastr') ? session('toastr')->get('message') : []));
    }

    /** Another save holds a row, and the conversion is cancelled on the page: it says so soon, and nothing is changed */
    public function testThePageSaysThatARowIsHeld(): void
    {
        [$table, $id] = $this->wayBack();
        $other = $this->otherConnection();
        $other->beginTransaction();
        try {
            $other->table(getDBTableName($table))->where('id', $id)->lockForUpdate()->first();
            $start = microtime(true);
            $message = $this->cancelOnThePage($table);
            $this->assertLessThan(20.0, microtime(true) - $start);
            $this->assertStringContainsString(strval(exmtrans('storage_conversion.late_rows_busy')), $message);
            $this->assertSame(StorageState::DUALWRITE, TableStorage::fresh($table)->state());
        } finally {
            $other->rollBack();
            DB::purge('late_rows_other');
        }
        $this->assertStringNotContainsString(strval(exmtrans('storage_conversion.late_rows_busy')), $this->cancelOnThePage($table));
        $table = $this->fresh($table->table_name);
        $this->assertSame(StorageState::PROVISIONED, TableStorage::fresh($table)->state());
        $this->assertSame(['late', '7', 'blue'], $this->values($table, $id));
    }

    /**
     * Each UPDATE of the row fails, as $error makes it, $times times
     *
     * @param \Closure(): \Throwable $error
     */
    private function failing(CustomTable $table, int $id, \Closure $error, int $times): \stdClass
    {
        $left = (object)['times' => $times, 'failed' => 0];
        DB::connection()->beforeExecuting(function ($sql, $bindings) use ($table, $id, $error, $left) {
            if ($left->times > 0 && stripos(ltrim($sql), 'update') === 0 && str_contains($sql, getDBTableName($table)) && intval($bindings[count($bindings) - 1] ?? 0) === $id) {
                $left->times--;
                $left->failed++;
                throw $error();
            }
        });
        return $left;
    }

    /** One row can never be written: the others are, it is told, and the look is over */
    public function testARowThatCannotBeWrittenDoesNotStopTheOthers(): void
    {
        $table = $this->converted(StorageState::CLEANED);
        $ids = array_map(fn ($i) => $this->lateJsonRow($table, ['code' => "late $i"]), [1, 2, 3]);
        $fail = $this->failing($table, $ids[1], fn () => new \RuntimeException('a trigger says no: late 2'), 1000);
        $this->setLook($table, 700);
        $this->assertSame(2, LateRows::lookDue(30.0));
        $this->assertGreaterThan(0, $fail->failed);
        $this->assertFalse(LateRows::due());
        $this->assertSame(['count' => 0, 'ids' => [], 'columns' => [], 'failed' => 1, 'failed_ids' => [$ids[1]]], LateRows::left()[$table->id] ?? null);
        $this->assertArrayHasKey("late_rows:{$table->id}:0:1", \Exceedone\Exment\Services\PluginDistribution\AdminNotices::pending());
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $this->assertStringContainsString('exm-storage-late-rows', strval($this->get(admin_url('storage_conversion/' . $table->id))->assertOk()->getContent()));
        $this->assertSame('late 2', $this->find($table, $ids[1])->getValue('code'), 'shown as before');
        // the cause is gone
        $fail->times = 0;
        $this->assertSame(1, LateRows::lookAll(30.0, $table));
        $this->assertArrayNotHasKey($table->id, LateRows::left());
    }

    /** The same before a step that would lose its values: stopped, with its id and the way out */
    public function testAStepStopsForARowThatCannotBeWritten(): void
    {
        [$table, $id] = $this->wayBack();
        $second = $this->lateTypedRow($table);
        $this->failing($table, $id, fn () => new \RuntimeException('a trigger says no'), 1000);
        $message = $this->cancelOnThePage($table);
        $this->assertStringContainsString(strval(exmtrans('storage_conversion.late_rows_stop', ['count' => 1, 'ids' => $id])), $message);
        $this->assertSame(StorageState::DUALWRITE, TableStorage::fresh($table)->state());
        $this->assertSame('late', json_decode($this->stored($table, $second)['value'], true)['code'] ?? null, 'the other one is written');
        config(['exment.storage_late_rows' => false]);
        $this->cancelOnThePage($table);
        $this->assertSame(StorageState::PROVISIONED, TableStorage::fresh($table)->state());
        $this->assertSame('late', $this->find($table, $second)->getValue('code'));
    }

    /** A deadlock: once more at once, then as a row another save holds */
    public function testADeadlockIsTriedAgain(): void
    {
        $deadlock = function () {
            $e = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            $e->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
            return $e;
        };
        foreach ([1 => 1, 2 => 0] as $times => $repaired) {
            $table = $this->converted(StorageState::CLEANED);
            $id = $this->lateJsonRow($table, ['code' => 'late']);
            $fail = $this->failing($table, $id, $deadlock, $times);
            $this->setLook($table, 700);
            $this->assertSame($repaired, LateRows::lookDue(30.0), "$times deadlocks");
            $this->assertSame($times, $fail->failed);
            $this->assertArrayNotHasKey($table->id, LateRows::left());
            $this->assertFalse(LateRows::due());
            $this->assertSame($repaired === 0, isset($this->record()[$table->id]['not_before']), 'ten minutes later again');
        }
    }

    /** Another run has the table, or was killed and left its lock: the command says so, and how long to wait */
    public function testTheCommandSaysThatAnotherRunHasTheTable(): void
    {
        config(['cache.default' => 'array']);
        $table = $this->converted(StorageState::CLEANED);
        $id = $this->lateJsonRow($table, ['code' => 'late']);
        $lock = \Illuminate\Support\Facades\Cache::lock("exment_storage_late_rows_{$table->id}", 600);
        $this->assertTrue($lock->get());
        $minutes = intval(ceil(LateRows::lockSeconds(600.0) / 60));
        $this->assertSame(0, \Artisan::call('exment:storage-late-rows', ['table' => $table->table_name]));
        $output = \Artisan::output();
        $this->assertStringContainsString("{$table->table_name}: not looked at", $output);
        $this->assertStringContainsString("about $minutes minutes", $output);
        $lock->release();
        $this->assertSame(0, \Artisan::call('exment:storage-late-rows', ['table' => $table->table_name]));
        $this->assertStringNotContainsString('not looked at', \Artisan::output());
        $this->assertSame('late', $this->stored($table, $id)[$this->pcol($table, 'code')]);
    }

    /** Only some columns differ: nothing is written; counted, told to the administrators once and on the page */
    public function testARowThatDiffersInSomeColumnsIsLeftAndTold(): void
    {
        $table = $this->converted(StorageState::CLEANED);
        $id = intval(DB::table(getDBTableName($table))->min('id'));
        DB::update('update ' . DB::connection()->getQueryGrammar()->wrapTable(getDBTableName($table)) . " set value = json_set(value, '$.code', 'other') where id = $id");
        $before = $this->stored($table, $id);
        $this->assertSame(0, LateRows::lookAll(60.0, $table));
        $this->assertSame($before, $this->stored($table, $id));
        $this->assertSame(['count' => 1, 'ids' => [$id], 'columns' => ['code'], 'failed' => 0, 'failed_ids' => []], LateRows::left()[$table->id] ?? null);
        $this->assertArrayHasKey("late_rows:{$table->id}:1", \Exceedone\Exment\Services\PluginDistribution\AdminNotices::pending());
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $this->assertStringContainsString('exm-storage-late-rows', strval($this->get(admin_url('storage_conversion/' . $table->id))->assertOk()->getContent()));
    }

    /** What is in the typed columns is written into the JSON before it is lost: the conversion cancelled after the way back */
    public function testNothingIsLostWhenTheTypedColumnsAreEmptied(): void
    {
        [$table, $id] = $this->wayBack();
        $transitions = app(StorageTransitions::class);
        $transitions->cancel($table);
        $table = $this->fresh($table->table_name);
        $this->assertSame(['late', '7', 'blue'], $this->values($table, $id));
        // and one more, written after that
        sleep(1);
        $second = $this->lateTypedRow($table);
        app(\Exceedone\Exment\Services\Storage\StagingCleanup::class)->startConfirmed($table, $table->table_name);
        $this->assertSame(['late', '7', 'blue'], $this->values($table, $second));
    }

    /**
     * A thousand rows as Exment writes them - emptied, with values the typed column cannot hold, with keys of a deleted
     * column, from before a column was added, of several values - are the same after a look, byte for byte.
     */
    public function testRightRowsAreNotTouched(): void
    {
        foreach ([StorageState::CLEANED, StorageState::PHYSICAL_READ, StorageState::DUALWRITE] as $state) {
            $name = 'hyb_late_' . substr(md5(uniqid('', true)), 0, 6);
            $table = $this->newTable($name, [
                ['code', ColumnType::TEXT, ['index_enabled' => '1']], ['qty', ColumnType::INTEGER, []], ['day', ColumnType::DATE, []], ['color', ColumnType::SELECT, self::CHOICES],
                ['several', ColumnType::SELECT, self::CHOICES + ['multiple_enabled' => '1']], ['gone', ColumnType::TEXT, []],
            ]);
            $rows = [];
            for ($i = 0; $i < 1000; $i++) {
                $value = [['code' => "c$i", 'qty' => strval($i), 'day' => '2026-01-02', 'color' => 'red', 'several' => ['red', 'blue'], 'gone' => 'x'], [], ['several' => ['red']],
                    ['code' => str_repeat('長', 300), 'qty' => 'not a number', 'day' => '2026-13-45', 'color' => 'blue'], ['gone' => 'only'], ['code' => ' ', 'qty' => '007', 'no_column' => 'kept'], ['code' => null, 'qty' => '5']][$i % 7];
                $rows[] = ['suuid' => short_uuid(), 'value' => count($value) === 0 ? '{}' : json_encode($value, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => $i % 11 === 0 ? now() : null];
            }
            $db = getDBTableName($table);
            foreach (array_chunk($rows, 200) as $part) {
                foreach ($part as $row) {
                    DB::insert('insert into ' . DB::connection()->getQueryGrammar()->wrapTable($db) . ' (suuid, value, created_at, updated_at, deleted_at) values (?, ?, ?, ?, ?)', array_values($row));
                }
            }
            $this->toPhysicalRead($this->fresh($name));
            if ($state === StorageState::CLEANED) {
                $this->assertSame(0, \Artisan::call('exment:storage-clean', ['table' => $name, '--force' => true]), \Artisan::output());
            }
            // a column deleted, one added, some rows emptied and saved
            \Exceedone\Exment\Model\CustomColumn::getEloquent('gone', $this->fresh($name))->delete();
            \Exceedone\Exment\Model\CustomColumn::create(['custom_table_id' => $this->fresh($name)->id, 'column_name' => 'later', 'column_view_name' => 'later', 'column_type' => ColumnType::TEXT, 'options' => []]);
            if ($state === StorageState::DUALWRITE) {
                app(StorageTransitions::class)->rollback($this->fresh($name), $this->attestation(), true);
            }
            $table = $this->fresh($name);
            foreach (DB::table($db)->whereNull('deleted_at')->orderBy('id')->limit(30)->pluck('id') as $id) {
                $this->find($table, intval($id))->setValue(['code' => null, 'qty' => null, 'day' => null, 'color' => null, 'several' => null])->save();
            }
            $all = fn () => md5(strval(json_encode(DB::table($db)->orderBy('id')->get())));
            $before = $all();
            $this->assertSame(0, LateRows::lookAll(120.0, $table), $state);
            $this->assertSame($before, $all(), $state);
            $this->assertArrayNotHasKey($table->id, LateRows::left(), $state);
        }
    }

    /** A page and a save cost no statement more; a look that fails changes no answer */
    public function testAPageCostsNoStatementMoreAndAFailureIsNotSeen(): void
    {
        $table = $this->converted(StorageState::CLEANED);
        $id = intval(DB::table(getDBTableName($table))->min('id'));
        $this->fresh($table->table_name);
        $count = function (\Closure $do): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $do();
            DB::disableQueryLog();
            return array_column(DB::getQueryLog(), 'query');
        };
        $page = function () use ($table, $id) {
            $row = CustomTable::getEloquent($table->table_name)->getValueModel()->query()->where('id', $id)->first();
            $row->getValue('code');
        };
        $page();
        LateRows::due();
        $statements = $count($page);
        $this->assertCount(1, $statements, implode("\n", $statements));
        $this->assertSame([], $count(fn () => (new \Exceedone\Exment\Middleware\LookForLateRows())->terminate(request(), null)), 'nothing is due');

        $this->setLook($table, 700);
        \Illuminate\Support\Facades\Cache::shouldReceive('lock')->andThrow(new \RuntimeException('no cache'));
        (new \Exceedone\Exment\Middleware\LookForLateRows())->terminate(request(), null);
        $this->assertSame(1, DB::table('custom_tables')->where('id', $table->id)->count(), 'no exception');
    }
}
