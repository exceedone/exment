<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Exceptions\TransactionRolledBackException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Tests\Support\RealDeadlock;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * SwallowedRollbackTest on each kind of table: what comes after the caught deadlock, a save (it asks for the lock of its
 * table, which begins a transaction again) or a statement of DB::table (saved by itself), is refused.
 *
 * ISOLATED test database only (DDL, real deadlocks): run by tests/Support/run-storage-tests.sh.
 */
class StorageSwallowedRollbackTest extends FeatureTestBase
{
    use RealDeadlock;
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        $this->makeDeadlockTable();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $this->dropDeadlockTable();
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function cases(): array
    {
        $cases = [];
        foreach (array_keys(self::kinds()) as $kind) {
            foreach (['save', 'DB::table'] as $then) {
                $cases["$kind, $then"] = [$kind, $then];
            }
        }
        return $cases;
    }

    private function make(CustomTable $table, string $code): int
    {
        $record = $table->getValueModel();
        $record->setValue(['code' => $code]);
        $record->saved_notify(false);
        $record->save();
        return intval($record->id);
    }

    /** @return array<int, string> */
    private function codes(CustomTable $table): array
    {
        return $table->getValueModel()->newQuery()->orderBy('id')->get()->map(fn ($r) => strval($r->getValue('code')))->all();
    }

    #[DataProvider('cases')]
    public function testWhatComesAfterTheDeadlock(string $kind, string $then): void
    {
        $table = $this->makeTable($kind, 'hyb_srb_', [['code', ColumnType::TEXT, ['index_enabled' => '1']]]);
        $before = $this->make($table, 'before');
        $db = getDBTableName($table);
        $created = strval(DB::table($db)->where('id', $before)->value('created_at'));
        $work = fn (bool $deadlock) => DB::transaction(function () use ($table, $then, $db, $before, $deadlock) {
            $this->make($table, 'one');
            try {
                if ($deadlock) {
                    $this->deadlock();
                }
            } catch (\PDOException $e) {
                // as a plugin does
            }
            $then === 'save' ? $this->make($table, 'three') : DB::table($db)->where('id', $before)->update(['created_at' => '2001-02-03 04:05:06']);
        });
        $told = 'success';
        try {
            $work(true);
        } catch (TransactionRolledBackException $e) {
            $told = 'rolled back';
        }
        $now = strval(DB::table($db)->where('id', $before)->value('created_at'));
        $this->assertSame(['rolled back', ['before'], $created, 0], [$told, $this->codes($table), $now, DB::transactionLevel()]);

        // once more, without a deadlock: once
        $work(false);
        $this->assertSame($then === 'save' ? ['before', 'one', 'three'] : ['before', 'one'], $this->codes($table));
        $now = strval(DB::table($db)->where('id', $before)->value('created_at'));
        $this->assertSame($then === 'save' ? $created : '2001-02-03 04:05:06', substr($now, 0, 19) === substr($created, 0, 19) ? $created : substr($now, 0, 19));
    }
}
