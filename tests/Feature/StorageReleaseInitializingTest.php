<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Exceptions\TableInitializingException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\StorageAudit;
use Exceedone\Exment\Services\Storage\StuckInitialization;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * php artisan exment:storage-release: user tables left in "initializing" by a creation that stopped (pre-release 8.0
 * builds did not release them) are released to JSON tables that take rows again, kept in the storage history. A table
 * whose last storage change is recent (it may be initializing now) is left alone unless named with --force; --dry-run
 * changes nothing; system tables are never touched.
 *
 * ISOLATED test database only (DDL, not transactional), like StoragePhysicalCreationTest.
 */
class StorageReleaseInitializingTest extends FeatureTestBase
{
    /** @var string */
    private $commandOutput = '';

    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || \Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        if (!TableStorage::installed()) {
            $this->markTestSkipped('the storage columns of custom_tables are not installed');
        }
        $this->app->instance(ConversionAvailability::class, new class () implements ConversionAvailability {
            public function isAvailable(): bool
            {
                return true;
            }

            public function missing(): array
            {
                return [];
            }
        });
        config(['queue.default' => 'sync']);
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    // ------------------------------------------------------------------ helpers

    /** A new JSON user table with a text column, claimed for its initialization (json -> initializing) without its DDL. */
    private function initializingTable(string $name, int $minutesAgo): CustomTable
    {
        CustomTable::create([
            'table_name' => $name,
            'table_view_name' => $name,
            'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
        ]);
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $table->createTable();
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
        $model = ltrim(getModelName($table, true), '\\');
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$name => $model]);
        CustomColumn::create([
            'custom_table_id' => $table->id,
            'column_name' => 'label',
            'column_view_name' => 'label',
            'column_type' => ColumnType::TEXT,
            'options' => [],
        ]);
        $table = $this->fresh($name);
        $storage = TableStorage::fresh($table);
        if ($storage->state() !== StorageState::JSON || $storage->mode() !== StorageMode::JSON) {
            $this->markTestSkipped('a new table is not JSON here (' . $storage->mode() . '/' . $storage->state() . ')');
        }
        DB::transaction(function () use ($table) {
            $locked = TableStorage::lockedForTransition((int)$table->id);
            $next = $locked->transitionTo(StorageState::INITIALIZING, StorageMode::JSON, true);
            $this->assertNotNull($next);
            StorageAudit::record((int)$table->id, StorageState::JSON, StorageState::INITIALIZING, $locked->generation(), $next->generation(), ['operation' => 'initialize_physical'], 1);
        });
        DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)
            ->update(['created_at' => now()->subMinutes($minutesAgo)]);
        $table = $this->fresh($name);
        $this->assertSame(StorageState::INITIALIZING, TableStorage::fresh($table)->state());
        return $table;
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        return CustomTable::getEloquent($name);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function release(array $parameters): int
    {
        $buffer = new \Symfony\Component\Console\Output\BufferedOutput();
        $code = Artisan::call('exment:storage-release', $parameters, $buffer);
        $this->commandOutput = $buffer->fetch();
        System::clearCache();
        System::clearRequestSession();
        return $code;
    }

    private function historyCount(CustomTable $table): int
    {
        return DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->count();
    }

    // ------------------------------------------------------------------ tests

    public function testAStuckTableIsReleasedToJsonTakesRowsAndIsKeptInTheHistory(): void
    {
        $table = $this->initializingTable('hyb_rel_stuck', 30);
        try {
            $table->getValueModel()->setValue(['label' => 'x'])->save();
            $this->fail('an initializing table refuses its rows');
        } catch (TableInitializingException $ex) {
            $this->assertSame('hyb_rel_stuck', $ex->tableName());
        }
        $this->assertTrue(StuckInitialization::isStuck($table));

        // without names nor --all: only the list
        $this->assertSame(0, $this->release([]));
        $this->assertStringContainsString('hyb_rel_stuck', $this->commandOutput);
        $this->assertStringContainsString('stuck', $this->commandOutput);
        $this->assertSame(StorageState::INITIALIZING, TableStorage::fresh($this->fresh('hyb_rel_stuck'))->state());

        $before = $this->historyCount($table);
        $this->assertSame(0, $this->release(['table' => ['hyb_rel_stuck']]), $this->commandOutput);
        $this->assertStringContainsString('released to JSON', $this->commandOutput);

        $table = $this->fresh('hyb_rel_stuck');
        $storage = TableStorage::fresh($table);
        $this->assertSame([StorageState::JSON, StorageMode::JSON], [$storage->state(), $storage->mode()]);
        $last = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->orderByDesc('id')->first();
        $this->assertSame($before + 1, $this->historyCount($table));
        $this->assertSame([StorageState::INITIALIZING, StorageState::JSON], [$last->from_state, $last->to_state]);
        $this->assertContains(json_decode(strval($last->attestation), true)['operation'] ?? null, ['initialize_cancelled', 'initialize_released']);

        $table->getValueModel()->setValue(['label' => 'ok'])->save();
        $this->assertSame(1, $table->getValueModel()->query()->count());
        $this->assertSame('ok', $table->getValueModel()->query()->first()->getValue('label'));
    }

    public function testAFreshInitializingTableIsLeftAloneWithoutForce(): void
    {
        $table = $this->initializingTable('hyb_rel_fresh', 0);
        $this->assertFalse(StuckInitialization::isStuck($table));
        $before = $this->historyCount($table);

        // named without --force: refused, nothing changed
        $this->assertSame(1, $this->release(['table' => ['hyb_rel_fresh']]));
        $this->assertStringContainsString('NOT released', $this->commandOutput);
        // --all: skipped (not an error)
        $this->assertSame(0, $this->release(['--all' => true]));
        $this->assertStringContainsString('skipped', $this->commandOutput);
        $this->assertSame(StorageState::INITIALIZING, TableStorage::fresh($this->fresh('hyb_rel_fresh'))->state());
        $this->assertSame($before, $this->historyCount($table));

        // named with --force: released
        $this->assertSame(0, $this->release(['table' => ['hyb_rel_fresh'], '--force' => true]), $this->commandOutput);
        $this->assertSame(StorageState::JSON, TableStorage::fresh($this->fresh('hyb_rel_fresh'))->state());
    }

    public function testDryRunChangesNothing(): void
    {
        $table = $this->initializingTable('hyb_rel_dry', 30);
        $before = $this->historyCount($table);
        $generation = TableStorage::fresh($table)->generation();

        $this->assertSame(0, $this->release(['--all' => true, '--dry-run' => true]), $this->commandOutput);
        $this->assertStringContainsString('would be released', $this->commandOutput);

        $storage = TableStorage::fresh($this->fresh('hyb_rel_dry'));
        $this->assertSame([StorageState::INITIALIZING, $generation], [$storage->state(), $storage->generation()]);
        $this->assertSame($before, $this->historyCount($table));
    }

    public function testASystemTableIsNeverTouched(): void
    {
        $user = CustomTable::getEloquent(SystemTableName::USER);
        $this->assertInstanceOf(CustomTable::class, $user);
        $saved = (array)DB::table('custom_tables')->where('id', $user->id)->first(['storage_mode', 'storage_state', 'storage_generation']);
        $before = $this->historyCount($user);
        try {
            DB::table('custom_tables')->where('id', $user->id)->update(['storage_mode' => StorageMode::JSON, 'storage_state' => StorageState::INITIALIZING]);
            System::clearCache();
            $user = $this->fresh(SystemTableName::USER);
            $this->assertFalse(StuckInitialization::isStuck($user, 0));

            $this->assertSame(1, $this->release(['table' => [SystemTableName::USER], '--force' => true, '--older-than' => 0]));
            $this->assertStringContainsString('system table', $this->commandOutput);
            $this->assertSame(0, $this->release(['--all' => true, '--older-than' => 0]));
            $this->assertStringNotContainsString('(id ' . $user->id . ')', $this->commandOutput);

            $row = DB::table('custom_tables')->where('id', $user->id)->first(['storage_state']);
            $this->assertSame(StorageState::INITIALIZING, $row->storage_state);
            $this->assertSame($before, $this->historyCount($user));
        } finally {
            DB::table('custom_tables')->where('id', $user->id)->update($saved);
            System::clearCache();
            System::clearRequestSession();
        }
    }
}
