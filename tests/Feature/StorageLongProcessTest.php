<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StagingCleanup;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageCleanup;
use Exceedone\Exment\Services\Storage\StorageRehydrate;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A process that runs for a long time (a script of a plugin, a job, an export) reads and saves records while this one
 * converts their table, with the real conversion: no value of a record is lost, what it saved is there, and what it reads is
 * whole (TableStorage::keepCurrent, waitForReaders, CustomValue::readAgainWhenConverted). Before, the process went on with the
 * form it knew: it read empty values, and its saves wrote them.
 *
 * ISOLATED test database only (DDL, two processes): run by tests/Support/run-storage-tests.sh.
 */
class StorageLongProcessTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    private const ROWS = 60;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        config(['exment.storage_look_seconds' => 1]);
    }

    /** What the other process does with the rows; it prints a JSON line. */
    private const CHILD = <<<'PHP'
        <?php
        namespace App\Plugins\ZzLong;
        require getcwd() . '/vendor/autoload.php';
        $app = require getcwd() . '/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $app->instance(\Exceedone\Exment\Services\Storage\ConversionAvailability::class, new class () implements \Exceedone\Exment\Services\Storage\ConversionAvailability {
            public function isAvailable(): bool
            {
                return true;
            }
            public function missing(): array
            {
                return [];
            }
        });
        \Auth::guard('admin')->setUser(\Exceedone\Exment\Model\LoginUser::orderBy('id')->first());
        class Batch
        {
            public static function run(string $name, string $how): array
            {
                $t = \Exceedone\Exment\Model\CustomTable::getEloquent($name);
                $db = getDBTableName($t);
                $ids = \DB::table($db)->orderBy('id')->pluck('id')->all();
                $out = ['saved' => [], 'empty' => 0, 'errors' => []];
                $held = $how === 'held' ? $t->getValueModel()->query()->orderBy('id')->get()->keyBy('id') : null;
                echo "ready\n";
                foreach ($ids as $n => $id) {
                    // until the conversion is over, and some rows more
                    if ($held !== null && $n === 0) {
                        while (!file_exists($_SERVER['argv'][3])) {
                            usleep(50000);
                        }
                    }
                    usleep($held !== null ? 0 : 200000);
                    try {
                        if ($how === 'DB::table()') {
                            $v = json_decode(\DB::table($db)->where('id', $id)->value('value'), true);
                            $out['empty'] += isset($v['title']) ? 0 : 1;
                            $v['qty'] = '5' . $id;
                            \DB::table($db)->where('id', $id)->update(['value' => json_encode($v)]);
                        } elseif ($how === 'value->x') {
                            $out['empty'] += \DB::table($db)->where('id', $id)->whereNotNull('value->title')->exists() ? 0 : 1;
                            \DB::table($db)->where('id', $id)->update(['value->qty' => '5' . $id]);
                        } else {
                            $r = $held !== null ? $held[$id] : $t->getValueModel()->query()->find($id);
                            $out['empty'] += $r->getValue('title') === null ? 1 : 0;
                            $r->setValue('qty', '5' . $id);
                            $r->save();
                        }
                        $out['saved'][] = $id;
                    } catch (\Throwable $e) {
                        $out['errors'][] = $id . ': ' . mb_substr($e->getMessage(), 0, 200);
                    }
                }
                return $out;
            }
        }
        echo json_encode(Batch::run($_SERVER['argv'][1], $_SERVER['argv'][2])), "\n";
        PHP;

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function runs(): array
    {
        $out = [];
        foreach (['json' => ['only', 'copy'], 'copy' => ['only', 'json'], 'only' => ['copy', 'json']] as $from => $all) {
            foreach ($all as $to) {
                foreach (['a model', 'held', 'DB::table()', 'value->x'] as $how) {
                    if (in_array($how, ['a model', 'held'], true) || "$from $to" === 'json only') {
                        $out["$from to $to, $how"] = [$from, $to, $how];
                    }
                }
            }
        }
        return $out;
    }

    #[DataProvider('runs')]
    public function testNoValueIsLostInALongProcess(string $from, string $to, string $how): void
    {
        $table = $this->makeTable($from, 'hyb_lpr_', [
            ['title', ColumnType::TEXT, ['index_enabled' => '1']], ['qty', ColumnType::INTEGER, []], ['memo', ColumnType::TEXTAREA, []], ['day', ColumnType::DATE, []],
            ['tags', ColumnType::SELECT, ['select_item' => "a\nb", 'multiple_enabled' => '1']],
        ]);
        $db = getDBTableName($table);
        $value = fn (int $i): array => ['title' => "title $i", 'qty' => (string)$i, 'memo' => "memo $i", 'day' => '2027-02-01', 'tags' => ['a', 'b']];
        foreach (range(1, self::ROWS) as $i) {
            DB::table($db)->insert(['id' => $i, 'suuid' => "lpr$i", 'value' => json_encode($value($i)), 'created_at' => now(), 'updated_at' => now()]);
        }
        $file = storage_path('app/zz_long_' . $table->id . '.php');
        $over = $file . '.over';
        file_put_contents($file, self::CHILD);
        $process = proc_open([PHP_BINARY, $file, $table->table_name, $how, $over], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_merge(getenv(), ['EXMENT_STORAGE_LOOK_SECONDS' => '1']));
        $this->assertIsResource($process);
        try {
            $this->assertSame("ready\n", fgets($pipes[1]));
            usleep(500000);
            $this->convert($table, $to);
            touch($over);
            $line = strval(stream_get_contents($pipes[1]));
            $error = strval(stream_get_contents($pipes[2]));
        } finally {
            proc_close($process);
            @unlink($file);
            @unlink($over);
        }
        $said = json_decode(trim($line), true);
        $this->assertIsArray($said, $line . $error);
        $label = "$from to $to, $how: " . mb_substr((string)json_encode(['empty' => $said['empty'], 'saved' => count($said['saved']), 'errors' => $said['errors']]), 0, 600);
        $this->assertSame([], $said['errors'], $label);
        $this->assertSame(0, $said['empty'], $label);
        $this->assertCount(self::ROWS, $said['saved'], $label);
        $fresh = $this->fresh($table->table_name);
        foreach ($fresh->getValueModel()->query()->orderBy('id')->get() as $row) {
            /** @var CustomValue $row */
            $shown = (array)$row->value;
            $expected = ['qty' => '5' . $row->id] + $value(intval($row->id));
            ksort($shown);
            ksort($expected);
            $this->assertSame($expected, $shown, "row {$row->id}, $label");
            $this->assertSame([], \Exceedone\Exment\Services\Storage\PublicValueResolver::shadowCopies($row), "row {$row->id}, $label");
            $this->assertSame([], \Exceedone\Exment\Services\Storage\PublicValueResolver::divergentColumns($row), "row {$row->id}, $label");
        }
    }

    /** The conversion, step by step as the jobs make it. */
    private function convert(CustomTable $table, string $to): void
    {
        $goal = ['json' => StorageState::JSON, 'copy' => StorageState::PHYSICAL_READ, 'only' => StorageState::CLEANED][$to];
        $steps = app(StorageTransitions::class);
        $attest = fn () => new DrainAttestation('test', new \DateTimeImmutable(), array_fill_keys(DrainAttestation::REQUIRED, true), 'test');
        $state = fn () => TableStorage::fresh($table)->state();
        for ($i = 0; $i < 20 && ($now = $state()) !== $goal; $i++) {
            $table = $this->fresh($table->table_name);
            $up = $to === 'only' || ($to === 'copy' && !in_array($now, [StorageState::CLEANED, StorageState::REHYDRATING], true));
            if ($up) {
                match ($now) {
                    StorageState::JSON => app(PhysicalSchemaManager::class)->provision($table),
                    StorageState::PROVISIONED => $steps->startDualWrite($table),
                    StorageState::DUALWRITE => sleep(1) === 0 ? $steps->startBackfill($table, $attest()) : null,
                    StorageState::BACKFILLING => $this->ran(app(StorageBackfill::class)->run($table)) ? $steps->startVerification($table) : null,
                    StorageState::VERIFYING => $this->ran(app(StorageVerifier::class)->run($table)) ? $steps->awaitConfirmation($table) : null,
                    StorageState::AWAITING_CONFIRMATION => $this->cutover($table, $attest()),
                    StorageState::PHYSICAL_READ => $this->ran(app(StorageVerifier::class)->again()->run($table)) ? $steps->startCleanup($table, $attest()) : null,
                    StorageState::CLEANING => $this->ran(app(StorageCleanup::class)->again()->run($table)) ? $steps->finishCleanup($table) : null,
                    default => $this->fail($now),
                };
            } else {
                match ($now) {
                    StorageState::CLEANED => $steps->startRehydrate($table),
                    StorageState::REHYDRATING => $this->ran(app(StorageRehydrate::class)->again()->run($table)) ? $steps->finishRehydrate($table) : null,
                    StorageState::PHYSICAL_READ => $steps->rollback($table, $attest(), true),
                    StorageState::DUALWRITE => $steps->cancel($table),
                    StorageState::PROVISIONED => $this->deprovision($table),
                    default => $this->fail($now),
                };
            }
        }
        $this->assertSame($goal, $state());
    }

    /** @param array<string, mixed> $status */
    private function ran(array $status): bool
    {
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $status['status'], (string)json_encode($status));
        return true;
    }

    private function cutover(CustomTable $table, DrainAttestation $attestation): void
    {
        sleep(1);
        $run = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, TableStorage::fresh($table)->generation());
        $this->assertNotNull($run);
        app(StorageTransitions::class)->cutover($table, new \Exceedone\Exment\Services\Storage\CutoverConfirmation(
            1,
            (int)$run->id,
            (int)$run->generation,
            \Exceedone\Exment\Services\Storage\StorageL5Report::fromRun($run)->version(),
            new \DateTimeImmutable()
        ), $attestation);
    }

    private function deprovision(CustomTable $table): void
    {
        $cleanup = app(StagingCleanup::class);
        $cleanup->startConfirmed($table, (string)$table->table_name);
        $this->ran($cleanup->run($table));
        app(PhysicalSchemaManager::class)->deprovision($table);
    }

    private function small(string $kind): CustomTable
    {
        $table = $this->makeTable($kind, 'hyb_lpr_', [
            ['title', ColumnType::TEXT, []], ['qty', ColumnType::INTEGER, []], ['memo', ColumnType::TEXTAREA, []], ['day', ColumnType::DATE, []],
            ['tags', ColumnType::SELECT, ['select_item' => "a\nb", 'multiple_enabled' => '1']],
        ]);
        foreach ([1, 2, 3] as $i) {
            DB::table(getDBTableName($table))->insert(['id' => $i, 'suuid' => "lps$i", 'value' => json_encode(['title' => "title $i", 'qty' => (string)$i, 'memo' => "memo $i", 'tags' => ['a']]), 'created_at' => now(), 'updated_at' => now()]);
        }
        return $table;
    }

    /** Converts the table in another process and waits for it. */
    private function convertElsewhere(CustomTable $table, string $to): void
    {
        $file = storage_path('app/zz_convert_' . $table->id . '.php');
        file_put_contents($file, '<?php putenv("ZZ_CONVERT=" . $argv[1] . "," . $argv[2]); $_ENV["ZZ_CONVERT"] = $argv[1] . "," . $argv[2]; require getcwd() . "/vendor/autoload.php";'
            . '$t = new \Exceedone\Exment\Tests\Feature\StorageLongProcessTest("convertByName"); $t->convertByName($argv[1], $argv[2]); echo "converted";');
        $process = proc_open([PHP_BINARY, $file, $table->table_name, $to], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_merge(getenv(), ['EXMENT_STORAGE_LOOK_SECONDS' => '0']));
        $this->assertIsResource($process);
        $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);
        @unlink($file);
        $this->assertStringEndsWith('converted', $said);
    }

    /** Only for convertElsewhere(): the same conversion, in a process of its own. */
    public function convertByName(string $name, string $to): void
    {
        $this->setUp();
        $this->convert($this->fresh($name), $to);
    }

    /** A long transaction sees the rows and the state as they were when it began: whole. Its save writes the form of now. */
    public function testALongTransactionReadsWholeRecordsAndSavesThem(): void
    {
        foreach (['json' => 'only', 'only' => 'copy'] as $from => $to) {
            $table = $this->small($from);
            if ($from === 'json') {
                app(PhysicalSchemaManager::class)->provision($table); // an ALTER waits for a transaction that has read the table
                $table = $this->fresh($table->table_name);
            }
            $m = fn (int $id): CustomValue => $table->getValueModel()->query()->findOrFail($id);
            $names = fn (CustomValue $row): array => [$row->getValue('title'), $row->getValue('memo')];
            DB::beginTransaction();
            $this->assertSame(['title 1', 'memo 1'], $names($m(1)));
            $held = $m(3);
            // the conversion of the table waits for a transaction that saved; this one has only read
            $error = null;
            try {
                $this->convertElsewhere($table, $to);
                TableStorage::look();
                $this->assertSame(['title 2', 'memo 2'], $names($m(2)), "$from to $to: read in the old snapshot");
                $held->setValue('qty', '33')->save();
            } catch (\Illuminate\Database\QueryException $ex) {
                // "Table definition has changed, please retry transaction": the database says so itself
                $error = $ex->getMessage();
            }
            $error === null ? DB::commit() : DB::rollBack();
            $row = $this->fresh($table->table_name)->getValueModel()->query()->findOrFail(3);
            $this->assertSame(['title 3', 'memo 3', $error === null ? '33' : '3'], [$row->getValue('title'), $row->getValue('memo'), strval($row->getValue('qty', \Exceedone\Exment\Enums\ValueType::PURE_VALUE))], "$from to $to: $error");
            if ($error !== null) {
                $this->assertStringContainsString('1412', $error);
            }
        }
    }

    /** A record read before a conversion and saved after it: the values another process changed meanwhile stay, and what was changed here is there. */
    public function testARecordHeldOverAConversionIsSavedWhole(): void
    {
        foreach (['json' => 'only', 'copy' => 'only', 'only' => 'json'] as $from => $to) {
            $table = $this->small($from);
            $row = $table->getValueModel()->query()->findOrFail(1);
            $untouched = $table->getValueModel()->query()->findOrFail(2);
            $this->assertSame('title 1', $row->getValue('title'));
            $this->convertElsewhere($table, $to);
            // somebody else changes another column
            $other = $this->fresh($table->table_name)->getValueModel()->query()->findOrFail(1);
            $other->setValue('memo', 'of somebody else')->save();
            $seen = null;
            $class = getModelName($table);
            $class::saving(function ($model) use (&$seen) {
                $seen = intval($model->id) === 1 ? $model->value : $seen;
            });
            $row->setValue('qty', '11')->save();
            $untouched->save();
            $this->assertSame(['title 1', 'of somebody else', '11'], [$seen['title'] ?? null, $seen['memo'] ?? null, strval($seen['qty'] ?? '')], "$from to $to: an event sees the whole record");
            $now = $this->fresh($table->table_name)->getValueModel()->query()->orderBy('id')->get()->map(fn ($r) => array_intersect_key((array)$r->value, ['title' => 1, 'memo' => 1, 'qty' => 1]))->all();
            $this->assertEquals([['title' => 'title 1', 'memo' => 'of somebody else', 'qty' => '11'], ['title' => 'title 2', 'memo' => 'memo 2', 'qty' => '2'], ['title' => 'title 3', 'memo' => 'memo 3', 'qty' => '3']], $now, "$from to $to");
        }
    }

    /** What a process shows that has not looked again: a row whose values left the JSON makes it look. */
    public function testARowWithoutItsValuesMakesTheProcessLook(): void
    {
        config(['exment.storage_look_seconds' => 0]);
        $table = $this->small('json');
        $this->assertSame('title 1', $table->getValueModel()->query()->findOrFail(1)->getValue('title'));
        $this->convertElsewhere($table, 'only');
        sleep(1);
        $this->assertSame('json', TableStorage::fromModel($table)->state(), 'this process does not know');
        $row = $table->getValueModel()->query()->findOrFail(1);
        $this->assertSame('title 1', $row->getValue('title'));
        $row->setValue('qty', '9')->save();
        $this->assertSame(['title 1', 'memo 1', '9'], array_values(array_map('strval', array_intersect_key(array_merge(['title' => '', 'memo' => '', 'qty' => ''], (array)$this->fresh($table->table_name)->getValueModel()->query()->findOrFail(1)->value), ['title' => 1, 'memo' => 1, 'qty' => 1]))));
    }

    /** The queries: none more for a short request; one in lookSeconds() for a long one. */
    public function testTheQueriesOfTheLook(): void
    {
        $table = $this->small('only');
        $looks = 0;
        DB::listen(function ($query) use (&$looks) {
            $looks += str_contains($query->sql, 'select `id`, `storage_mode`') ? 1 : 0;
        });
        TableStorage::look();
        $looks = 0;
        for ($i = 0; $i < 300; $i++) {
            $table->getValueModel()->query()->findOrFail(1)->getValue('title');
        }
        $short = $looks;
        $end = microtime(true) + 3.3;
        while (microtime(true) < $end) {
            $table->getValueModel()->query()->findOrFail(1)->getValue('title');
            usleep(5000);
        }
        $this->assertLessThanOrEqual(3, $short);
        $this->assertGreaterThanOrEqual(2, $looks);
        $this->assertLessThanOrEqual($short + 4, $looks);
    }

    /** A record whose values were not shown is not saved: what the caller made of them would be wrong. */
    public function testARecordShownWithoutItsValuesIsRefused(): void
    {
        config(['exment.storage_look_seconds' => 0]);
        $table = $this->small('json');
        $class = getModelName($table);
        $this->assertSame('title 1', $table->getValueModel()->query()->findOrFail(1)->getValue('title'));
        $this->convertElsewhere($table, 'only');
        // as a process sees it that asked for these two columns before it knew of the conversion
        /** @var CustomValue $row */
        $row = new $class();
        $row->exists = true;
        $row->setRawAttributes((array)DB::selectOne('select id, value from `' . getDBTableName($table) . '` where id = 2'), true);
        $this->assertNull($row->getValue('qty'));
        $sum = intval($row->getValue('qty')) + 1;
        try {
            $row->setValue('qty', $sum)->save();
            $this->fail('saved');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $this->assertStringContainsString(strval(exmtrans('storage_conversion.message_read_before_conversion', ['table' => $table->table_view_name, 'id' => 2])), $ex->getMessage());
        }
        $this->assertSame(['title 2', 'memo 2', '2'], $this->three($table, 2));
        // read again: saved
        $row = $table->getValueModel()->query()->findOrFail(2);
        $row->setValue('qty', intval($row->getValue('qty', \Exceedone\Exment\Enums\ValueType::PURE_VALUE)) + 1)->save();
        $this->assertSame(['title 2', 'memo 2', '3'], $this->three($table, 2));
    }

    /** @return array<int, string> title, memo and qty of a record, read by nobody who knows of before */
    private function three(CustomTable $table, int $id): array
    {
        $value = (array)$this->fresh($table->table_name)->getValueModel()->query()->findOrFail($id)->value;
        return [strval($value['title'] ?? ''), strval($value['memo'] ?? ''), strval($value['qty'] ?? '')];
    }

    /** A key taken out of the value of a model does not empty its column, as on every table; null does; a restore and a delete of a record that was held keep its values. */
    public function testWhatAHeldRecordDoesNotHaveAnyMore(): void
    {
        foreach (['json' => 'only', 'only' => 'json'] as $from => $to) {
            $table = $this->small($from);
            $rows = $table->getValueModel()->query()->orderBy('id')->get()->keyBy('id');
            $rows[2]->delete();
            $deleted = $table->getValueModel()->query()->withTrashed()->findOrFail(2);
            $this->convertElsewhere($table, $to);
            $value = (array)$rows[1]->value;
            unset($value['memo']);
            $value['day'] = null;
            $value['qty'] = null;
            $rows[1]->value = $value;
            $rows[1]->save();
            $deleted->restore();
            $rows[3]->delete();
            $this->assertSame(['title 1', 'memo 1', ''], $this->three($table, 1), "$from to $to");
            $this->assertSame(['title 2', 'memo 2', '2'], $this->three($table, 2), "$from to $to");
            $held = $this->fresh($table->table_name)->getValueModel()->query()->withTrashed()->findOrFail(3);
            $this->assertNotNull($held->deleted_at);
            $this->assertSame('memo 3', $held->getValue('memo'), "$from to $to");
        }
    }

    /** A query made before the table went back to JSON and run after it: refused, not answered as if there was nothing. */
    public function testAnOldQueryOnColumnsThatAreEmptyNow(): void
    {
        $table = $this->small('only');
        $column = $table->custom_columns_cache->firstWhere('column_name', 'qty');
        $this->assertNotNull($column);
        $pcol = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn($column);
        $byColumn = $table->getValueModel()->query()->where($pcol, '>', 0);
        $byKey = $table->getValueModel()->query()->where('value->title', 'title 2');
        $this->assertSame([3, 1], [(clone $byColumn)->count("id"), (clone $byKey)->count("id")]);
        $this->convertElsewhere($table, 'json');
        sleep(1);
        TableStorage::look();
        $this->assertSame(1, (clone $byKey)->count("id"));
        $this->expectException(\Exceedone\Exment\Exceptions\StorageConversionException::class);
        (clone $byColumn)->get();
    }
}
