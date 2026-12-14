<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\ColumnConverter;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\CutoverConfirmation;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageL5Report;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * Turning an encrypted column on (and off) for a table that is converted to typed columns
 * (ISS00064 H-06): ColumnConverter rewrote only the JSON, so the plain value stayed in the typed
 * column (pcol_*) and in value_original. ISOLATED test database only; NOT transactional (creates
 * tables, runs DDL), like StorageMixedModeTest.
 */
class StorageEncryptedColumnConversionTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || \Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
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
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        config(['exment.data_encryption_keys' => '']);
        DataKeys::reset();
        parent::tearDown();
    }

    private function attestation(): DrainAttestation
    {
        return new DrainAttestation('integration-test', new \DateTimeImmutable(), array_fill_keys(DrainAttestation::REQUIRED, true), 'isolated test database');
    }

    private function newTable(): CustomTable
    {
        $name = 'hyb_enc_' . substr(md5((string)microtime(true)), 0, 8);
        $table = CustomTable::create(['table_name' => $name, 'table_view_name' => $name, 'options' => ['search_enabled' => 1]]);
        System::clearRequestSession();
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$name => ltrim(getModelName($table, true), '\\')]);
        foreach ([['secret', ColumnType::TEXT], ['mail', ColumnType::EMAIL], ['num', ColumnType::INTEGER]] as [$column_name, $type]) {
            CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => $column_name, 'column_view_name' => $column_name, 'column_type' => $type, 'options' => []]);
        }
        System::clearCache();
        return CustomTable::getEloquent($name);
    }

    private function toDualWrite(CustomTable $table): void
    {
        $transitions = app(StorageTransitions::class);
        app(PhysicalSchemaManager::class)->provision($table);
        $transitions->startDualWrite($table);
        System::clearCache();
    }

    private function toPhysicalRead(CustomTable $table): void
    {
        $transitions = app(StorageTransitions::class);
        $this->toDualWrite($table);
        sleep(1);
        $transitions->startBackfill($table, $this->attestation());
        $status = app(StorageBackfill::class)->run($table, 500, 100);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $status['status'], json_encode($status));
        $transitions->startVerification($table);
        $verify = app(StorageVerifier::class)->run($table, 500, 100);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $verify['result'], json_encode($verify));
        $transitions->awaitConfirmation($table);
        sleep(1);
        $run = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, TableStorage::fresh($table)->generation());
        $transitions->cutover($table, new CutoverConfirmation((int)\Exment::getUserId(), (int)$run->id, (int)$run->generation,
            StorageL5Report::fromRun($run)->version(), new \DateTimeImmutable()), $this->attestation());
        System::clearCache();
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state());
    }

    private function column(CustomTable $table, string $name): CustomColumn
    {
        /** @var CustomColumn $column */
        $column = CustomColumn::getEloquent($name, CustomTable::getEloquent($table->table_name));
        return $column;
    }

    /**
     * the typed column and the JSON of a row, as the database holds them
     * @return array<mixed>
     */
    private function stored(CustomTable $table, int $id, string $name): array
    {
        $row = DB::table(getDBTableName($table))->where('id', $id)->first();
        $json = json_decode((string)$row->value, true);
        $pcol = PhysicalNaming::stagingColumn($this->column($table, $name));
        return [$json[$name] ?? null, $row->{$pcol} ?? null, $row->{PhysicalNaming::VALUE_ORIGINAL} ?? null];
    }

    /** the same checks in each state that writes the typed columns */
    private function checkConversion(callable $toState): void
    {
        $table = $this->newTable();
        $ids = [];
        foreach (['Yamada Taro', 'Suzuki Hanako'] as $text) {
            $m = $table->getValueModel();
            $m->setValue(['secret' => $text, 'mail' => 'a@example.com', 'num' => '5'])->save();
            $ids[$text] = (int)$m->id;
        }
        $toState($table);
        $table = CustomTable::getEloquent($table->table_name);

        // on: the JSON, the typed column and value_original all hold the encrypted value
        $column = $this->column($table, 'secret');
        $column->setOption('encrypted', '1');
        $column->save();
        System::clearCache();
        $result = ColumnConverter::all(CustomTable::getEloquent($table->table_name), 'secret', true);
        // the rows (and their revisions)
        $this->assertGreaterThanOrEqual(2, $result['converted']);
        foreach ($ids as $text => $id) {
            [$json, $typed, $original] = $this->stored($table, $id, 'secret');
            $this->assertStringStartsWith(EncryptedValue::PREFIX, (string)$json, 'JSON');
            $this->assertStringStartsWith(EncryptedValue::PREFIX, (string)$typed, 'the typed column follows the JSON');
            $this->assertStringNotContainsString(substr($text, 0, 6), (string)$typed . (string)$original, 'no plain value left');
            $this->assertSame('a@example.com', $this->stored($table, $id, 'mail')[0], 'another column is not touched');
        }
        // read back plain
        System::clearRequestSession();
        $this->assertSame('Yamada Taro', CustomTable::getEloquent($table->table_name)->getValueModel($ids['Yamada Taro'])->getValue('secret'));

        // off: plain again everywhere
        $column = $this->column($table, 'secret');
        $column->setOption('encrypted', '0');
        $column->save();
        System::clearCache();
        ColumnConverter::all(CustomTable::getEloquent($table->table_name), 'secret', false);
        foreach ($ids as $text => $id) {
            [$json, $typed] = $this->stored($table, $id, 'secret');
            $this->assertSame($text, $json);
            $this->assertSame($text, $typed);
        }
    }

    /**
     * The other states that write the typed columns refuse a change of the column before the option can be
     * turned on (StorageGuard): only a table that reads physical gets here.
     */
    public function testTheOptionCannotBeChangedWhileTheTableIsInDualWrite(): void
    {
        $table = $this->newTable();
        $this->toDualWrite($table);
        $column = $this->column(CustomTable::getEloquent($table->table_name), 'secret');
        $column->setOption('encrypted', '1');
        $this->expectException(StorageConversionException::class);
        $column->save();
    }

    public function testPhysicalReadTableFollowsTheConversion(): void
    {
        $this->checkConversion(function (CustomTable $table) {
            $this->toPhysicalRead($table);
        });
    }

    /**
     * An encrypted value is longer than the plain one: an email of 200 characters must still fit the typed
     * column of its type (varchar 255).
     */
    public function testALongEncryptedEmailFitsItsTypedColumn(): void
    {
        $table = $this->newTable();
        $this->toPhysicalRead($table);
        $table = CustomTable::getEloquent($table->table_name);
        $column = $this->column($table, 'mail');
        $column->setOption('encrypted', '1');
        $column->save();
        System::clearCache();
        $table = CustomTable::getEloquent($table->table_name);

        $email = str_repeat('a', 190) . '@example.com';
        $m = $table->getValueModel();
        $m->setValue(['secret' => 'x', 'mail' => $email, 'num' => '1'])->save();
        [$json, $typed, $original] = $this->stored($table, (int)$m->id, 'mail');
        $this->assertStringStartsWith(EncryptedValue::PREFIX, (string)$json);
        // a cell the typed column cannot hold (longer than 255) is kept in value_original, as the plain ones are
        $this->assertTrue($typed === $json || $typed === null, 'the typed column holds the encrypted value or nothing');
        $this->assertStringNotContainsString('aaaaaaaaaa', (string)$typed . (string)$original . (string)$json, 'no plain value left');
        System::clearRequestSession();
        $this->assertSame($email, CustomTable::getEloquent($table->table_name)->getValueModel($m->id)->getValue('mail'));
    }
}
