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
 * LONG_ALL=1: every way in every direction (about 20 minutes).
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
        // off: the process began before the conversion was switched on
        $_SERVER['argv'][4] === 'off' or $app->instance(\Exceedone\Exment\Services\Storage\ConversionAvailability::class, new class () implements \Exceedone\Exment\Services\Storage\ConversionAvailability {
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
        $app->setLocale($_SERVER['argv'][5]);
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
                if ($how === 'an import by the title') {
                    // the tables are known; a large file is read until the conversion is over; the records are found by a text
                    while (!file_exists($_SERVER['argv'][3])) {
                        usleep(50000);
                    }
                    $rows = [['value.title', 'value.qty'], ['title', 'qty']];
                    foreach ($ids as $id) {
                        $rows[] = ["title $id", '5' . $id];
                    }
                    $action = new \Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction(['custom_table' => $t, 'primary_key' => 'value.title']);
                    $done = $action->importChunk([$name => $rows], ['take' => 100]);
                    return $done['result'] ? ['saved' => $ids] + $out : ['errors' => ['not saved: ' . $done['data_import_cnt']]] + $out;
                }
                if ($how === 'exment:import') {
                    // a row takes 100 ms: the command runs while the table is converted
                    getModelName($t)::saving(function () {
                        usleep(100000);
                    });
                    $code = \Artisan::call('exment:import', ['dir' => $name]);
                    return $code === 0 ? ['saved' => $ids] + $out : ['errors' => [$code . ': ' . \Artisan::output()]] + $out;
                }
                if ($how === 'a transaction') {
                    // 5 records at a time: open for longer than a look
                    foreach (array_chunk($ids, 5) as $part) {
                        try {
                            $out = \DB::transaction(function () use ($t, $part, $db, $out) {
                                usleep(1200000);
                                return self::loop($t, $part, $db, 'a model', null, $out);
                            });
                        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $e) {
                            // a step came between its first read and its first write (on a slow machine): refused as a whole
                            $out['refused'][$e->getMessage()] = array_merge($out['refused'][$e->getMessage()] ?? [], $part);
                        }
                    }
                    return $out;
                }
                if ($how === 'a job') {
                    \Exceedone\Exment\Tests\Support\LongJob::$work = fn () => self::loop($t, $ids, $db, 'a model', null, $out);
                    \Exceedone\Exment\Tests\Support\LongJob::dispatchSync();
                    return \Exceedone\Exment\Tests\Support\LongJob::$did;
                }
                return self::loop($t, $ids, $db, $how, $held, $out);
            }
            private static function loop($t, array $ids, string $db, string $how, $held, array $out): array
            {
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

    /** @return array<string, array{0: string, 1: string, 2: string, 3?: string}> */
    public static function runs(): array
    {
        $out = [];
        foreach (['json' => ['only', 'copy'], 'copy' => ['only', 'json'], 'only' => ['copy', 'json']] as $from => $all) {
            foreach ($all as $to) {
                foreach (['a model', 'held', 'exment:import', 'an import by the title', 'a job', 'DB::table()', 'value->x'] as $how) {
                    if (in_array($how, ['a model', 'held', 'exment:import', 'an import by the title', 'a job'], true) || "$from $to" === 'json only') {
                        $out["$from to $to, $how"] = [$from, $to, $how];
                    }
                }
            }
        }
        foreach (['exment:import', 'an import by the title', 'a model', 'held', 'a job', 'DB::table()', 'value->x', 'a transaction'] as $how) {
            $out["json to only, $how, begun while the conversion was off"] = ['json', 'only', $how, 'off'];
        }
        if (!getenv('LONG_ALL')) {
            // the ways that lost values before, once each: every run takes about 10 seconds
            $out = array_intersect_key($out, array_flip(['json to only, a model', 'json to only, exment:import', 'json to only, an import by the title', 'json to only, a job', 'json to only, DB::table()', 'json to only, value->x',
                'copy to only, held', 'only to json, a model', 'only to copy, held',
                'json to only, exment:import, begun while the conversion was off', 'json to only, a transaction, begun while the conversion was off']));
        }
        return $out;
    }

    #[DataProvider('runs')]
    public function testNoValueIsLostInALongProcess(string $from, string $to, string $how, string $switch = 'on'): void
    {
        $table = $this->makeTable($from, 'hyb_lpr_', [
            ['title', ColumnType::TEXT, ['index_enabled' => '1']], ['qty', ColumnType::INTEGER, []], ['memo', ColumnType::TEXTAREA, []], ['day', ColumnType::DATE, []],
            ['tags', ColumnType::SELECT, ['select_item' => "a\nb", 'multiple_enabled' => '1']],
        ]);
        $db = getDBTableName($table);
        $value = fn (int $i): array => ['title' => "title $i", 'qty' => (string)$i, 'memo' => "memo $i", 'day' => '2027-02-01', 'tags' => ['a', 'b']];
        $rows = $how === 'exment:import' ? 130 : self::ROWS; // more than one part of the import (100 rows)
        foreach (range(1, $rows) as $i) {
            DB::table($db)->insert(['id' => $i, 'suuid' => "lpr$i", 'value' => json_encode($value($i)), 'created_at' => now(), 'updated_at' => now()]);
        }
        $dir = storage_path('app/import/' . $table->table_name);
        if ($how === 'exment:import') {
            // the id and one column: the others are not in the file
            \File::makeDirectory($dir, 0777, true, true);
            file_put_contents("$dir/{$table->table_name}.csv", "id,value.qty\nid,qty\n" . implode("\n", array_map(fn ($i) => "$i,5$i", range(1, $rows))) . "\n");
        }
        $file = storage_path('app/zz_long_' . $table->id . '.php');
        $over = $file . '.over';
        file_put_contents($file, self::CHILD);
        $process = proc_open([PHP_BINARY, $file, $table->table_name, $how, $over, $switch, app()->getLocale()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_merge(getenv(), ['EXMENT_STORAGE_LOOK_SECONDS' => '1']));
        $this->assertIsResource($process);
        try {
            $this->assertSame("ready\n", fgets($pipes[1]));
            usleep(500000);
            $this->convert($table, $to);
            touch($over);
            $line = strval(stream_get_contents($pipes[1]));
            $error = strval(stream_get_contents($pipes[2]));
        } finally {
            touch($over); // also after an error here: the other process waits for it
            proc_close($process);
            @unlink($file);
            @unlink($over);
            \File::deleteDirectory($dir);
        }
        $said = json_decode(trim($line), true);
        $this->assertIsArray($said, $line . $error);
        // a transaction may be refused, in words; then not one of its rows is stored (below), and it does not say so of any
        $refused = $how === 'a transaction' ? array_map(fn ($id) => intval($id), array_merge([], ...array_values($said['refused'] ?? []))) : [];
        foreach (array_keys($said['refused'] ?? []) as $why) {
            // this refusal, no other one (a table in another state than the write expects is refused too)
            $this->assertSame('write refused: ' . strval(exmtrans('storage_conversion.message_changed_in_transaction', ['table' => strval($table->table_view_name)]))
                . ' ' . json_encode(['table' => $table->table_name]), strval($why));
        }
        $label = "$from to $to, $how: " . mb_substr((string)json_encode(['empty' => $said['empty'], 'saved' => count($said['saved']), 'errors' => $said['errors']]), 0, 600);
        $this->assertSame([], $said['errors'], $label);
        $this->assertSame(0, $said['empty'], $label);
        $told = array_merge(array_map(fn ($id) => intval($id), $said['saved']), $refused);
        sort($told);
        $this->assertSame(range(1, $rows), $told, "every row is told of once, $label");
        // one of them at a time: a step meets the transaction that is open then
        $this->assertLessThanOrEqual(intdiv($rows, 2), count($refused), $label);
        $this->assertSame($rows, DB::table($db)->count(), "no record twice, $label");
        $fresh = $this->fresh($table->table_name);
        foreach ($fresh->getValueModel()->query()->orderBy('id')->get() as $row) {
            /** @var CustomValue $row */
            $shown = (array)$row->value;
            $expected = (in_array(intval($row->id), $refused, true) ? [] : ['qty' => '5' . $row->id]) + $value(intval($row->id));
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
        $goal = ['provisioned and cleaned up' => StorageState::PROVISIONED, 'json' => StorageState::JSON, 'copy' => StorageState::PHYSICAL_READ, 'only' => StorageState::CLEANED][$to];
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
        if ($to === 'provisioned and cleaned up') {
            $table = $this->fresh($table->table_name);
            app(StagingCleanup::class)->startConfirmed($table, (string)$table->table_name);
            $this->ran(app(StagingCleanup::class)->run($table));
        }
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

    /** A long transaction sees the rows and the state as they were when it began: whole. Its save is refused, or writes the form of now. */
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
            } catch (\Illuminate\Database\QueryException|\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                // "Table definition has changed, please retry transaction": the database says so itself
                $error = $ex->getMessage();
            }
            $error === null ? DB::commit() : DB::rollBack();
            $row = $this->fresh($table->table_name)->getValueModel()->query()->findOrFail(3);
            $this->assertSame(['title 3', 'memo 3', $error === null ? '33' : '3'], [$row->getValue('title'), $row->getValue('memo'), strval($row->getValue('qty', \Exceedone\Exment\Enums\ValueType::PURE_VALUE))], "$from to $to: $error");
            if ($error !== null) {
                $this->assertTrue(str_contains($error, '1412') || str_contains($error, 'write refused'), $error);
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

    /** @var \Throwable|null what the record 2 is refused with */
    private static $refuse = null;

    /** An import with a row that is refused: it is not "Done", and it says how many rows are saved and which are not. */
    public function testAnImportWithARefusedRowSaysSo(): void
    {
        $table = $this->small('json');
        $dir = storage_path('app/import/' . $table->table_name);
        \File::makeDirectory($dir, 0777, true, true);
        file_put_contents("$dir/{$table->table_name}.csv", "id,value.qty\nid,qty\n1,51\n2,52\n3,53\n");
        $class = getModelName($table);
        $class::saving(function ($model) {
            if (intval($model->id) === 2 && self::$refuse !== null) {
                throw self::$refuse;
            }
        });
        try {
            self::$refuse = new \Exceedone\Exment\Exceptions\StorageConversionException('write refused: a test');
            $this->assertSame(1, \Artisan::call('exment:import', ['dir' => $table->table_name]));
            $said = \Artisan::output();
            $this->assertStringContainsString(strval(exmtrans('command.import.not_all', '2', '1', '4')), $said);
            $this->assertStringContainsString(sprintf(strval(exmtrans('custom_value.import.import_error_format')), 4, 'write refused: a test'), $said);
            $this->assertStringNotContainsString(strval(exmtrans('command.import.success_message', "{$table->table_name}.csv", '2')), $said);
            $this->assertSame(['51', '2', '53'], [$this->three($table, 1)[2], $this->three($table, 2)[2], $this->three($table, 3)[2]]);
            // any other error stops the import, as before; the rows before it are told
            self::$refuse = new \RuntimeException('an error of a test');
            $this->assertSame(-1, \Artisan::call('exment:import', ['dir' => $table->table_name]));
            $said = \Artisan::output();
            $this->assertStringContainsString(strval(exmtrans('command.import.stopped', '4', '1')), $said);
            $this->assertStringContainsString('an error of a test', $said);
            self::$refuse = null;
            $this->assertSame(0, \Artisan::call('exment:import', ['dir' => $table->table_name]));
            $this->assertSame('52', $this->three($table, 2)[2]);
        } finally {
            \File::deleteDirectory($dir);
        }
    }

    /** On the way back the typed columns keep what they held: it is not taken for what a record shows. */
    public function testAValueLikeTheOldOneOfTheTypedColumn(): void
    {
        $table = $this->small('copy');
        app(StorageTransitions::class)->rollback($table, new DrainAttestation('test', new \DateTimeImmutable(), array_fill_keys(DrainAttestation::REQUIRED, true), 'test'), true);
        $table = $this->fresh($table->table_name);
        app(StorageTransitions::class)->cancel($table);
        $table = $this->fresh($table->table_name);
        $row = $table->getValueModel()->query()->findOrFail(1);
        $row->setValue(['title' => null, 'memo' => null, 'qty' => null, 'day' => null])->save();
        foreach (['read' => fn ($row) => $row->getValue('qty'), 'not read' => fn ($row) => null] as $label => $first) {
            $row = $this->fresh($table->table_name)->getValueModel()->query()->findOrFail(1);
            $first($row);
            $row->setValue('qty', $label === 'read' ? '1' : '7')->save();
            $this->assertSame(['', '', $label === 'read' ? '1' : '7'], $this->three($table, 1), $label);
        }
    }

    /** A long list by an indexed column, read in parts, while the index column loses the JSON it is made of: not a short list. */
    public function testAListInPartsByAnIndexedColumn(): void
    {
        $table = $this->makeTable('json', 'hyb_lpr_', [['title', ColumnType::TEXT, ['index_enabled' => '1']], ['qty', ColumnType::INTEGER, ['index_enabled' => '1']]]);
        $db = getDBTableName($table);
        foreach (range(1, 40) as $i) {
            DB::table($db)->insert(['id' => $i, 'suuid' => "lpx$i", 'value' => json_encode(['title' => 'same', 'qty' => (string)$i]), 'created_at' => now(), 'updated_at' => now()]);
        }
        $column = $table->custom_columns_cache->firstWhere('column_name', 'qty');
        $this->assertNotNull($column);
        $this->assertStringContainsString('column_', $column->getIndexColumnName());
        $read = 0;
        $error = null;
        try {
            $table->getValueModel()->query()->where($column->getIndexColumnName(), '>', 0)->orderBy('id')->chunk(10, function ($rows) use (&$read, $table) {
                if ($read === 0) {
                    $this->convertElsewhere($table, 'only');
                    sleep(1);
                    TableStorage::look();
                }
                $read += count($rows);
            });
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $error = $ex->getMessage();
        }
        $this->assertTrue($read === 40 || $error !== null, "$read of 40 rows, and no word");
        if ($error !== null) {
            $this->assertStringContainsString(strval(exmtrans('storage_conversion.message_list_before_conversion', ['table' => $table->table_view_name])), $error);
        }
    }

    /** A process that used no table for a while after it started looks at once. */
    public function testTheFirstUseAfterALongStartLooks(): void
    {
        foreach (['lookedAt' => null, 'seen' => [], 'learned' => []] as $name => $value) {
            (new \ReflectionProperty(TableStorage::class, $name))->setValue(null, $value);
        }
        $began = $_SERVER['REQUEST_TIME_FLOAT'];
        $table = $this->small('json');
        try {
            foreach ([[30.0, 1], [0.2, 0], [-60.0, 1]] as [$ago, $expected]) {
                (new \ReflectionProperty(TableStorage::class, 'lookedAt'))->setValue(null, null);
                $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - $ago;
                $looks = TableStorage::looks();
                TableStorage::fromModel($table);
                TableStorage::fromModel($table);
                $this->assertSame($expected, TableStorage::looks() - $looks, "the process began $ago seconds ago");
            }
        } finally {
            $_SERVER['REQUEST_TIME_FLOAT'] = $began;
        }
    }

    /**
     * A transaction that began before the conversion with another table: it sees the state and the rows of then until it ends.
     * What it writes goes to the rows of now.
     */
    public function testAFirstWriteInAnOldTransaction(): void
    {
        $value = ['title' => 'title 2', 'qty' => '99', 'memo' => 'memo 2', 'tags' => ['a']];
        $new = fn (string $name): array => ['suuid' => "lpo$name", 'value' => json_encode(['title' => $name] + $value), 'created_at' => now(), 'updated_at' => now()];
        $ways = [
            'a model' => fn (CustomTable $table, string $db) => $table->getValueModel()->query()->findOrFail(2)->setValue('qty', '99')->save(),
            'update of value->x' => fn (CustomTable $table, string $db) => DB::table($db)->where('id', 2)->update(['value->qty' => '99']),
            'update of the whole value' => fn (CustomTable $table, string $db) => DB::table($db)->where('id', 2)->update(['value' => json_encode($value)]),
            'insert' => fn (CustomTable $table, string $db) => DB::table($db)->insert($new('insert')),
            'insertGetId' => fn (CustomTable $table, string $db) => DB::table($db)->insertGetId($new('insertGetId')),
            'insertOrIgnore' => fn (CustomTable $table, string $db) => DB::table($db)->insertOrIgnore([$new('insertOrIgnore')]),
            'upsert' => fn (CustomTable $table, string $db) => DB::table($db)->upsert([['id' => 2] + $new('upsert')], ['id'], ['value']),
        ];
        $done = [];
        $runs = [['json', 'only', 'repeatable read'], ['only', 'json', 'repeatable read'], ['json', 'only', 'read committed']];
        foreach ($runs as [$from, $to, $level]) {
            foreach ($ways as $way => $write) {
                if (!getenv('LONG_ALL') && !in_array("$level $way", ['repeatable read a model', 'repeatable read update of value->x', 'repeatable read insert', 'read committed upsert', 'read committed insert'], true)) {
                    continue;
                }
                $table = $this->small($from);
                $db = getDBTableName($table);
                $this->assertSame($from === 'json' ? 'json' : 'cleaned', TableStorage::fromModel($table)->state());
                DB::statement("set session transaction isolation level $level");
                DB::beginTransaction();
                $this->assertGreaterThan(0, DB::table('users')->count() + DB::table('custom_tables')->count());
                $error = null;
                try {
                    $this->convertElsewhere($table, $to);
                    $write($table, $db);
                    DB::commit();
                } catch (\Throwable $ex) {
                    DB::rollBack();
                    $error = get_class($ex) . ': ' . $ex->getMessage();
                } finally {
                    DB::statement('set session transaction isolation level repeatable read');
                }
                $label = "$level, $from to $to, $way";
                $rows = $this->fresh($table->table_name)->getValueModel()->query()->orderBy('id')->get();
                foreach ($rows as $row) {
                    /** @var CustomValue $row */
                    $shown = (array)$row->value;
                    $id = intval($row->id);
                    $title = $id > 3 ? $way : "title $id";
                    $this->assertSame([$title, $id > 3 ? 'memo 2' : "memo $id", ['a']], [$shown['title'] ?? null, $shown['memo'] ?? null, $shown['tags'] ?? null], "$label: row $id, $error");
                    $written = $error === null && ($id > 3 || ($id === 2 && !str_starts_with($way, 'insert')));
                    $this->assertSame($written ? '99' : (string)$id, strval($shown['qty'] ?? ''), "$label: row $id, $error");
                    $this->assertSame([], \Exceedone\Exment\Services\Storage\PublicValueResolver::shadowCopies($row), $label);
                }
                $this->assertCount($error === null && str_starts_with($way, 'insert') ? 4 : 3, $rows, "$label: $error");
                $done[$label] = $error === null ? 'written' : mb_substr($error, 0, 160);
            }
        }
        // written, or refused in words; an upsert of a whole value is refused on a table with typed columns
        foreach ($done as $label => $said) {
            $this->assertTrue($said === 'written' || str_contains($said, 'write refused') || str_contains($said, '1412'), "$label: $said");
            if (str_starts_with($label, 'read committed') && !str_ends_with($label, 'upsert')) {
                $this->assertSame('written', $said, $label); // its rows are the ones of now
            }
        }
    }

    /** A step waits for a process that writes in one long transaction, gives up in words, and goes on when it is started again. */
    public function testAStepThatIsGivenUpAndStartedAgain(): void
    {
        config(['database.connections.zz_other' => config('database.connections.' . DB::getDefaultConnection()), 'exment.storage_switch_wait_seconds' => 3]);
        $table = $this->small('copy');
        $attest = fn () => new DrainAttestation('test', new \DateTimeImmutable(), array_fill_keys(DrainAttestation::REQUIRED, true), 'test');
        $steps = app(StorageTransitions::class);
        $this->ran(app(StorageVerifier::class)->again()->run($table));
        $timeout = fn (): int => intval(DB::selectOne('select @@session.innodb_lock_wait_timeout as v')->v);
        $before = $timeout();
        $other = DB::connection('zz_other');
        $copy = fn (): ?string => json_decode(strval(DB::table(getDBTableName($table))->where('id', 1)->value('value')), true)['memo'] ?? null;
        try {
            foreach ([
                StorageState::PHYSICAL_READ => [fn () => $steps->startCleanup($table, $attest()), 'memo 1'],
                StorageState::CLEANING => [fn () => app(StorageCleanup::class)->run($table), 'memo 1'],
            ] as $state => [$step, $memo]) {
                $other->beginTransaction();
                $other->table('custom_tables')->where('id', $table->id)->sharedLock()->first(['id']); // as a save does
                $began = microtime(true);
                try {
                    $step();
                    $this->fail("$state: went on");
                } catch (\Exceedone\Exment\Exceptions\StorageStepWaitedException $ex) {
                    $this->assertSame(strval(exmtrans('storage_conversion.message_step_waited', ['table' => $table->table_view_name])), $ex->getMessage());
                }
                $this->assertGreaterThan(1.0, microtime(true) - $began);
                $this->assertLessThan(20.0, microtime(true) - $began);
                $this->assertSame([$state, $memo, $before], [TableStorage::fresh($table)->state(), $copy(), $timeout()]);
                $other->rollBack();
                $step();
            }
        } finally {
            while ($other->transactionLevel() > 0) {
                $other->rollBack();
            }
            DB::purge('zz_other');
        }
        $steps->finishCleanup($table);
        $this->assertSame([StorageState::CLEANED, null], [TableStorage::fresh($table)->state(), $copy()]);
        $this->assertSame(['title 1', 'memo 1', '1'], $this->three($table, 1));
    }

    /** A queued step that waits is put back into the queue, and fails in the end. */
    public function testAQueuedStepThatWaits(): void
    {
        $table = $this->small('copy');
        $steps = app(StorageTransitions::class);
        $this->ran(app(StorageVerifier::class)->again()->run($table));
        $steps->startCleanup($table, new DrainAttestation('test', new \DateTimeImmutable(), array_fill_keys(DrainAttestation::REQUIRED, true), 'test'));
        config(['database.connections.zz_other' => config('database.connections.' . DB::getDefaultConnection()), 'exment.storage_switch_wait_seconds' => 100]);
        $other = DB::connection('zz_other');
        $other->beginTransaction();
        $other->table('custom_tables')->where('id', $table->id)->sharedLock()->first(['id']);
        try {
            \Illuminate\Support\Facades\Queue::fake();
            $job = fn (?int $since) => new \Exceedone\Exment\Jobs\StorageConversionJob((int)$table->id, 'shadow_cleanup', TableStorage::fresh($table)->generation(), true, null, $since);
            $job(null)->handle();
            \Illuminate\Support\Facades\Queue::assertPushed(\Exceedone\Exment\Jobs\StorageConversionJob::class, fn ($pushed) => $pushed->waitingSince !== null && time() - $pushed->waitingSince < 60);
            $reason = fn (): string => strval(collect(\Exceedone\Exment\Services\Storage\StorageJobFailure::latest((int)$table->id))->get('reason'));
            $this->assertSame('', $reason());
            $job(time() - 200)->handle();
            \Illuminate\Support\Facades\Queue::assertPushed(\Exceedone\Exment\Jobs\StorageConversionJob::class, 1);
            $this->assertSame('refused', $reason());
        } finally {
            $other->rollBack();
            DB::purge('zz_other');
        }
        $this->assertSame(StorageState::CLEANING, TableStorage::fresh($table)->state());
    }

    /** One long insert of a process that knows the table as JSON: the change of the state waits for its end. */
    public function testAStatementThatTakesLongerThanTheWait(): void
    {
        $table = $this->small('json');
        app(PhysicalSchemaManager::class)->provision($table);
        $db = getDBTableName($table);
        $file = storage_path('app/zz_slow_' . $table->id . '.php');
        file_put_contents($file, '<?php namespace App\Plugins\ZzSlow; require getcwd() . "/vendor/autoload.php"; $app = require getcwd() . "/bootstrap/app.php"; $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
            . '$app->instance(\Exceedone\Exment\Services\Storage\ConversionAvailability::class, new class () implements \Exceedone\Exment\Services\Storage\ConversionAvailability { public function isAvailable(): bool { return true; } public function missing(): array { return []; } });'
            . 'echo "go\n"; $rows = \DB::table(\DB::raw("(select 1 n union all select 2 union all select 3 union all select 4 union all select 5 union all select 6) x"))'
            . '->selectRaw("concat(\'lpq\', n), json_object(\'title\', if(sleep(1) = 0, \'slow\', \'\'), \'memo\', \'m\', \'qty\', \'5\'), now(), now()");'
            . '\DB::table($argv[1])->insertUsing(["suuid", "value", "created_at", "updated_at"], $rows);');
        $process = proc_open([PHP_BINARY, $file, $db], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
        $this->assertIsResource($process);
        try {
            $this->assertSame("go\n", fgets($pipes[1]));
            usleep(500000);
            $began = microtime(true);
            app(StorageTransitions::class)->startDualWrite($this->fresh($table->table_name));
            $this->assertGreaterThan(3.0, microtime(true) - $began, 'waited for the insert');
            $this->convert($this->fresh($table->table_name), 'only');
        } finally {
            $error = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            proc_close($process);
            @unlink($file);
        }
        $rows = $this->fresh($table->table_name)->getValueModel()->query()->where('id', '>', 3)->get();
        $this->assertCount(6, $rows, $error);
        foreach ($rows as $row) {
            $this->assertSame(['slow', 'm', '5'], [$row->getValue('title'), $row->getValue('memo'), strval($row->getValue('qty'))]);
            $this->assertSame([], \Exceedone\Exment\Services\Storage\PublicValueResolver::shadowCopies($row));
        }
    }

    /** 50 writes in one transaction ask for the state once; outside of one each of them does. */
    public function testTheQueriesOfAWriteWithTheQueryBuilder(): void
    {
        $table = $this->small('json');
        $asked = 0;
        DB::listen(function ($query) use (&$asked) {
            $asked += preg_match('/from `custom_tables`.*(?:lock in share mode|for share)/', $query->sql) === 1 ? 1 : 0;
        });
        $write = function () use ($table) {
            foreach (range(1, 50) as $i) {
                DB::table(getDBTableName($table))->where('id', 1)->update(['value->qty' => (string)$i]);
            }
        };
        DB::transaction($write);
        $once = $asked;
        $write();
        $this->assertSame([1, 51], [$once, $asked]);
        $this->assertSame('50', $this->three($table, 1)[2]);
    }

    /**
     * An import in one transaction that looks for the parent of a record, while the parent's table is converted: the parent is
     * found, or it is refused; it is never "not there".
     */
    public function testATableThatIsOnlyReadInATransaction(): void
    {
        foreach (['json' => 'only', 'only' => 'copy'] as $from => $to) {
            $parent = $this->small($from);
            $child = $this->small('json');
            if ($from === 'json') {
                app(PhysicalSchemaManager::class)->provision($parent);
                $parent = $this->fresh($parent->table_name);
            }
            $child = $this->fresh($child->table_name);
            $find = [
                'a model' => fn (string $title) => $parent->getValueModel()->query()->where('value->title', $title)->first()?->id,
                'DB::table()' => fn (string $title) => DB::table(getDBTableName($parent))->where('value->title', $title)->value('id'),
            ];
            DB::beginTransaction();
            try {
                foreach ($find as $way => $of) {
                    $this->assertSame(1, intval($of('title 1')), "$from to $to, $way, before");
                }
                $this->convertElsewhere($parent, $to);
                TableStorage::look();
                foreach ([2, 3] as $n) {
                    foreach ($find as $way => $of) {
                        $this->assertSame($n, intval($of("title $n")), "$from to $to, $way, after");
                    }
                    $child->getValueModel()->setValue(['title' => "child $n", 'qty' => (string)intval($find['a model']("title $n"))])->save();
                    TableStorage::look();
                }
                DB::commit();
                $error = null;
            } catch (\Illuminate\Database\QueryException|\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                DB::rollBack();
                $error = $ex->getMessage();
            }
            $this->assertTrue($error === null || str_contains($error, '1412') || str_contains($error, 'refused'), strval($error));
            $this->assertSame($error === null ? 5 : 3, DB::table(getDBTableName($child))->count());
        }
    }

    /** A transaction that was refused stays so: the next writes and its commit too, and nothing of it is stored. */
    public function testARefusedTransactionIsRolledBackWhole(): void
    {
        foreach (['DB::transaction()' => true, 'DB::commit()' => false] as $label => $closure) {
            $table = $this->small('json');
            app(PhysicalSchemaManager::class)->provision($table);
            $table = $this->fresh($table->table_name);
            $other = $this->small('json');
            $other = $this->fresh($other->table_name);
            $refused = 0;
            $work = function () use ($table, $other, &$refused) {
                $this->assertGreaterThan(0, DB::table('users')->count() + DB::table('custom_tables')->count());
                $other->getValueModel()->setValue(['title' => 'before'])->save();
                $this->convertElsewhere($table, 'only');
                // an import that catches the error of one record and goes on
                foreach ([[$table, 1], [$table, 2], [$other, 1]] as [$t, $id]) {
                    try {
                        $t->getValueModel()->query()->findOrFail($id)->setValue('qty', '77')->save();
                    } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                        $this->assertStringContainsString(strval(exmtrans('storage_conversion.message_changed_in_transaction', ['table' => $table->table_view_name])), $ex->getMessage());
                        $refused++;
                    }
                }
                DB::table(getDBTableName($other))->where('id', 3)->update(['updated_user_id' => 77]);
            };
            $error = null;
            try {
                if ($closure) {
                    DB::transaction($work);
                } else {
                    DB::beginTransaction();
                    $work();
                    DB::commit();
                }
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                $error = $ex->getMessage();
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
            }
            $this->assertSame(3, $refused, $label);
            $this->assertStringContainsString('write refused', strval($error), $label);
            $this->assertSame([0, false], [DB::transactionLevel(), DB::connection()->getPdo()->inTransaction()], $label);
            $this->assertSame([3, 0], [DB::table(getDBTableName($other))->count(), DB::table(getDBTableName($other))->where('updated_user_id', 77)->count()], $label);
            foreach ([$table, $other] as $t) {
                $this->assertSame(['title 1', 'memo 1', '1'], $this->three($t, 1), $label);
            }
            // the next transaction is an ordinary one
            $this->fresh($table->table_name)->getValueModel()->query()->findOrFail(1)->setValue('qty', '8')->save();
            $this->assertSame(['title 1', 'memo 1', '8'], $this->three($table, 1), $label);
        }
    }

    /** INSERT ... SELECT and UPDATE ... JOIN: the table that is read is converted too, and this process does not know it. */
    public function testAWriteThatReadsAnotherTable(): void
    {
        config(['exment.storage_look_seconds' => 0]);
        foreach (['json' => 'only', 'only' => 'json'] as $from => $to) {
            $read = $this->small($from);
            $written = $this->fresh($this->small('json')->table_name);
            $read = $this->fresh($read->table_name);
            [$r, $w] = [getDBTableName($read), getDBTableName($written)];
            $this->assertSame('title 1', DB::table($r)->where('id', 1)->value('value->title'));
            $this->convertElsewhere($read, $to);
            $this->assertNotSame(TableStorage::fresh($read)->generation(), TableStorage::fromModel($read)->generation(), 'this process does not know');
            $rows = DB::table($r)->where('value->title', 'title 2')->selectRaw("concat('lpw', id), json_object('title', 'copied', 'memo', 'm', 'qty', '6'), now(), now()");
            DB::table($w)->insertUsing(['suuid', 'value', 'created_at', 'updated_at'], $rows);
            $this->assertSame(1, DB::table($w)->where('suuid', 'lpw2')->count(), "$from to $to: the condition on the table that is read");
            // the other way round: this process knows it now; the next one is converted back
            $this->assertSame(TableStorage::fresh($read)->generation(), TableStorage::fromModel($read)->generation());
            $this->convertElsewhere($read, $from === 'json' ? 'json' : 'only');
            $changed = DB::table("$w as w")->join("$r as r", 'r.id', '=', 'w.id')->where('r.value->title', 'title 3')->update(['w.value->memo' => 'joined']);
            $this->assertSame(1, $changed, "$from to $to: joined");
            $this->assertSame(['title 3', 'joined', '3'], $this->three($written, 3));
            // a delete by a value
            $this->assertSame(1, DB::table($w)->where('value->title', 'copied')->delete());
        }
    }

    /** No step of a conversion while a backup is restored. */
    public function testNoStepWhileABackupIsRestored(): void
    {
        $table = $this->small('json');
        app(PhysicalSchemaManager::class)->provision($table);
        $path = \Exceedone\Exment\Services\BackupRestore\BackupRuns::statusPath('00000000-0000-4000-8000-0000000000aa');
        \File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, json_encode(['active' => true, 'kind' => \Exceedone\Exment\Model\BackupRun::KIND_RESTORE, 'uuid' => '00000000-0000-4000-8000-0000000000aa']));
        try {
            app(StorageTransitions::class)->startDualWrite($table);
            $this->fail('started');
        } catch (\Exceedone\Exment\Exceptions\StorageStepWaitedException $ex) {
            $this->assertSame(strval(exmtrans('storage_conversion.message_restore_runs')), $ex->getMessage());
        } finally {
            @unlink($path);
        }
        app(StorageTransitions::class)->startDualWrite($table);
        $this->assertSame(StorageState::DUALWRITE, TableStorage::fresh($table)->state());
    }

    /** The definitions are thrown away in the middle of a transaction and loaded as they are now: its rows are the old ones. */
    public function testDefinitionsLoadedAgainInAnOldTransaction(): void
    {
        foreach (['a model', 'DB::table()'] as $way) {
            $table = $this->small('json');
            app(PhysicalSchemaManager::class)->provision($table);
            $table = $this->fresh($table->table_name);
            DB::beginTransaction();
            try {
                $this->assertSame(3, DB::table(getDBTableName($table))->count());
                $this->convertElsewhere($table, 'only');
                \Exceedone\Exment\Model\System::clearRequestSession();
                $now = CustomTable::getEloquent($table->table_name);
                $this->assertInstanceOf(CustomTable::class, $now);
                try {
                    $way === 'a model' ? $now->getValueModel()->setValue(['title' => 'new'])->save() : DB::table(getDBTableName($now))->insert(['suuid' => 'lpn1', 'value' => json_encode(['title' => 'new'])]);
                    $this->fail("$way: written");
                } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                    $this->assertStringContainsString('write refused', $ex->getMessage());
                }
            } finally {
                DB::rollBack();
            }
            $this->assertSame(3, DB::table(getDBTableName($table))->count());
        }
    }

    /** A record read before and saved in an afterCommit callback, when the table was converted in between. */
    public function testASaveAfterACommit(): void
    {
        foreach (['json' => 'only', 'only' => 'json'] as $from => $to) {
            foreach ([false, true] as $kept) {
                $table = $this->small($from);
                $other = $this->small('json');
                if ($from === 'json') {
                    app(PhysicalSchemaManager::class)->provision($table);
                    $table = $this->fresh($table->table_name);
                }
                $row = $table->getValueModel()->query()->findOrFail(2);
                $this->assertSame('title 2', $row->getValue('title'));
                $work = fn () => DB::transaction(function () use ($row, $table, $other, $to) {
                    $this->fresh($other->table_name)->getValueModel()->query()->findOrFail(1)->setValue('qty', '5')->save();
                    DB::afterCommit(function () use ($row, $table, $to) {
                        $this->convertElsewhere($table, $to);
                        $row->setValue('qty', '22')->save();
                    });
                });
                $kept ? \Exceedone\Exment\Services\Storage\StorageWriteGate::keepLocks($work) : $work();
                $this->assertSame(['title 2', 'memo 2', '22'], $this->three($table, 2), "$from to $to");
                $stored = $this->fresh($table->table_name)->getValueModel()->query()->findOrFail(2);
                $this->assertSame([], \Exceedone\Exment\Services\Storage\PublicValueResolver::shadowCopies($stored));
                $json = json_decode(strval(DB::table(getDBTableName($table))->where('id', 2)->value('value')), true);
                $this->assertSame($to === 'json', array_key_exists('memo', $json), "$from to $to: the form of now");
            }
        }
    }

    /** A record read in an afterCommit callback of a transaction that began before the conversion: read whole, and saved whole. */
    public function testARecordReadAfterTheCommitOfAnOldTransaction(): void
    {
        foreach (['json' => 'only', 'only' => 'copy'] as $from => $to) {
            foreach (['a model', 'DB::table()'] as $way) {
                $table = $this->small($from);
                if ($from === 'json') {
                    app(PhysicalSchemaManager::class)->provision($table);
                    $table = $this->fresh($table->table_name);
                }
                $db = getDBTableName($table);
                $seen = null;
                DB::transaction(function () use ($table, $db, $to, $way, &$seen) {
                    $this->assertSame('title 1', $table->getValueModel()->query()->findOrFail(1)->getValue('title'));
                    $this->convertElsewhere($table, $to);
                    TableStorage::look(); // a look in the transaction sees the state of its beginning
                    DB::afterCommit(function () use ($table, $db, $way, &$seen) {
                        if ($way === 'a model') {
                            $row = $table->getValueModel()->query()->findOrFail(2);
                            $seen = $row->getValue('title');
                            $row->setValue('qty', '22')->save();
                        } else {
                            $seen = DB::table($db)->where('id', 2)->value('value->title');
                            DB::table($db)->where('id', 2)->update(['value->qty' => '22']);
                        }
                    });
                });
                $this->assertSame('title 2', $seen, "$from to $to, $way");
                $this->assertSame(['title 2', 'memo 2', '22'], $this->three($table, 2), "$from to $to, $way");
            }
        }
    }

    /**
     * A conversion was cancelled, so the typed columns hold what they held then; a person emptied a record since. It stays
     * empty for a process that read it, whatever that process learns next, and an old value typed again is saved.
     */
    public function testAnEmptiedRecordAfterACancelledConversion(): void
    {
        $empty = ['title' => null, 'memo' => null, 'qty' => null, 'day' => null];
        foreach (['nothing', 'another table', 'copy', 'only'] as $news) {
            $table = $this->small('copy');
            app(StorageTransitions::class)->rollback($table, new DrainAttestation('test', new \DateTimeImmutable(), array_fill_keys(DrainAttestation::REQUIRED, true), 'test'), true);
            app(StorageTransitions::class)->cancel($this->fresh($table->table_name));
            $table = $this->fresh($table->table_name);
            foreach ([1, 2, 3] as $id) {
                $table->getValueModel()->query()->findOrFail($id)->setValue($empty)->save();
            }
            $rows = $table->getValueModel()->query()->orderBy('id')->get()->keyBy('id');
            $this->assertNull($rows[1]->getValue('qty'));
            if ($news === 'another table') {
                $other = $this->fresh($this->small('json')->table_name);
                $this->assertSame('title 1', $other->getValueModel()->query()->findOrFail(1)->getValue('title'));
                $this->convertElsewhere($other, 'copy');
            } elseif ($news !== 'nothing') {
                $this->convertElsewhere($table, $news);
            }
            TableStorage::look();
            foreach ([1, 2] as $id) { // the value was looked at before, and not
                $this->assertNull($rows[$id]->getValue('qty'), "$news: record $id");
                $this->assertNull($rows[$id]->getValue('title'), "$news: record $id");
                $rows[$id]->setValue('qty', (string)$id)->save();
                $this->assertSame(['', '', (string)$id], $this->three($table, $id), "$news: record $id, the old value again");
            }
            $rows[3]->setValue('memo', 'new')->save();
            $this->assertSame(['', 'new', ''], $this->three($table, 3), $news);
        }
    }

    /** A look that falls due while a query runs says nothing about the query: refused only when the state of its table changed. */
    public function testAQueryIsNotOldBecauseOfALook(): void
    {
        $table = $this->small('copy');
        app(StorageTransitions::class)->rollback($table, new DrainAttestation('test', new \DateTimeImmutable(), array_fill_keys(DrainAttestation::REQUIRED, true), 'test'), true);
        app(StorageTransitions::class)->cancel($this->fresh($table->table_name));
        $table = $this->fresh($table->table_name);
        $column = $table->custom_columns_cache->firstWhere('column_name', 'qty');
        $this->assertNotNull($column);
        $pcol = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn($column);
        TableStorage::look();
        TableStorage::fromModel($table);
        $query = DB::table(getDBTableName($table))->whereNotNull($pcol);
        $looks = TableStorage::looks();
        usleep(1200000);
        $this->assertTrue($query->exists());
        $this->assertSame(3, $query->count());
        $this->assertGreaterThan($looks, TableStorage::looks());
    }

    /**
     * The name of a column taken before the way back, and a query with it made and run at once after it: refused, by code of
     * Exment when this process learns of the change with this query, by the code of a site also later.
     */
    public function testANameOfAColumnTakenBefore(): void
    {
        $table = $this->small('only');
        $column = $table->custom_columns_cache->firstWhere('column_name', 'qty');
        $this->assertNotNull($column);
        $pcol = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn($column);
        $db = getDBTableName($table);
        $ask = fn () => DB::table($db)->where($pcol, '>', 0)->count();
        $this->assertSame(3, $ask());
        app(StorageTransitions::class)->startRehydrate($this->fresh($table->table_name));
        $this->ran(app(StorageRehydrate::class)->again()->run($this->fresh($table->table_name)));
        app(StorageTransitions::class)->finishRehydrate($this->fresh($table->table_name));
        $this->assertSame(3, $ask(), 'both forms are there');
        $table = $this->fresh($table->table_name);
        TableStorage::fromModel($table);
        // the rest of the way in another process, but the DROP: the columns are empty
        $this->convertElsewhere($table, 'provisioned and cleaned up');
        (new \ReflectionProperty(TableStorage::class, 'lookedAt'))->setValue(null, 0.0); // a look is due
        try {
            $this->fail('answered: ' . $ask());
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $this->assertStringContainsString('read refused', $ex->getMessage());
        }
        // known by now: refused for any code but Exment's
        $dir = storage_path('app/zz_long_name');
        \File::makeDirectory($dir, 0777, true, true);
        $codes = [
            'a plugin' => 'namespace App\Plugins\ZzLongName; class Asks { public static function run($db, $name) { return \DB::table($db)->where($name, ">", 0)->count(); } } return Asks::run($db, $name);',
            'a package' => 'namespace Vendor\ZzLongName; class Asks { public static function run($db, $name) { return \DB::table($db)->where($name, ">", 0)->count(); } } return Asks::run($db, $name);',
            'a script without a class' => 'return \DB::table($db)->where($name, ">", 0)->count();',
            'a closure in a transaction' => 'return \DB::transaction(function () use ($db, $name) { return tap(\DB::table($db)->where($name, ">", 0), fn ($q) => null)->count(); });',
            'a model in a script' => 'return $table->getValueModel()->query()->where($name, ">", 0)->count();',
        ];
        try {
            foreach (array_values($codes) as $n => $code) {
                file_put_contents("$dir/$n.php", "<?php $code");
                try {
                    $answer = (function (string $file, string $db, string $name, CustomTable $table) {
                        return include $file;
                    })("$dir/$n.php", $db, $pcol, $table);
                    $this->fail(array_keys($codes)[$n] . ' got ' . json_encode($answer));
                } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                    $this->assertStringContainsString('read refused', $ex->getMessage(), array_keys($codes)[$n]);
                }
            }
        } finally {
            \File::deleteDirectory($dir);
        }
        // Exment's own code is not asked about the past: the columns of now, by their keys (a list of the screens)
        $grid = new \ExmentAdminCore\Admin\Grid($table->getValueModel());
        /** @var \ExmentAdminCore\Admin\Grid\Model $model */
        $model = $grid->model();
        $model->usePaginate(false);
        /** @phpstan-ignore arguments.count (handed to the query by __call) */
        $model->where($column->getQueryKey(), '>', 1)->orderBy('id');
        $ids = [];
        foreach ($model->buildData(false) as $record) {
            $ids[] = intval(array_get($record, 'id'));
        }
        $this->assertSame([2, 3], $ids);
        $this->deprovision($this->fresh($table->table_name));
        $this->assertSame(1, DB::table($db)->where('value->title', 'title 2')->count());
    }

    /**
     * The way back ends without a new generation. A process that wrote with DB::table() meanwhile is refused only until then,
     * and an answer about the state that comes late does not take it back. In a transaction begun before the end, the rows
     * without their copy are still seen: refused there.
     */
    public function testAfterTheWayBackTheWritesGoOn(): void
    {
        foreach (['at once', 'known by a look', 'in a transaction of before'] as $case) {
            $table = $this->small('only');
            $db = getDBTableName($table);
            $steps = app(StorageTransitions::class);
            $write = fn (string $qty) => DB::table($db)->where('id', 2)->update(['value' => json_encode(['title' => 'title 2', 'qty' => $qty, 'memo' => 'memo 2', 'tags' => ['a']])]);
            $refused = function (string $qty) use ($write, $case, $table) {
                try {
                    $write($qty);
                    $this->fail("$case: written while the copy is written back");
                } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                    $this->assertSame('write refused: ' . strval(exmtrans('storage_conversion.message_being_converted', ['table' => strval($table->table_view_name)])), $ex->reason());
                }
            };
            $known = $this->fresh($table->table_name);
            $steps->startRehydrate($known);
            TableStorage::look();
            $this->assertSame(StorageState::REHYDRATING, TableStorage::fromModel(CustomTable::getEloquent($table->table_name) ?? $known)->state());
            $refused('5');
            $old = TableStorage::fresh($table);
            if ($case === 'in a transaction of before') {
                DB::beginTransaction();
                $this->assertSame(3, DB::table($db)->count());
            }
            $this->convertElsewhere($table, 'copy');
            if ($case === 'in a transaction of before') {
                $refused('5');
                DB::rollBack();
            } elseif ($case === 'known by a look') {
                TableStorage::look();
            }
            $this->assertSame(1, $write('6'), $case);
            $now = CustomTable::getEloquent($table->table_name);
            $this->assertNotNull($now);
            $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fromModel($now)->state(), $case);
            $this->assertSame($old->generation(), TableStorage::fromModel($now)->generation(), $case);
            // an answer of before, that comes only now
            $seen = new \ReflectionProperty(TableStorage::class, 'seen');
            $seen->setValue(null, [(int)$table->id => $old] + (array)$seen->getValue());
            $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fromModel($now)->state(), "$case: a late answer");
            $this->assertSame(1, $write('7'), "$case: a late answer");
            // in the typed column and in the copy
            $this->assertSame(['title 2', 'memo 2', '7'], $this->three($this->fresh($table->table_name), 2), $case);
            $copy = json_decode(strval(PhysicalSchemaManager::storedRows($db)->where('id', 2)->value('value')), true);
            $this->assertSame('7', strval(is_array($copy) ? ($copy['qty'] ?? '') : ''), $case);
        }
    }

    /** A query made after this process converted the table itself is not one of before; the name of a column is of now. */
    public function testAQueryAfterAConversionOfItsOwn(): void
    {
        $table = $this->small('copy');
        $table = $this->fresh($table->table_name);
        $column = $table->custom_columns_cache->firstWhere('column_name', 'qty');
        $this->assertNotNull($column);
        $pcol = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn($column);
        $before = DB::table(getDBTableName($table))->whereNotNull($pcol);
        app(StorageTransitions::class)->rollback($table, new DrainAttestation('test', new \DateTimeImmutable(), array_fill_keys(DrainAttestation::REQUIRED, true), 'test'), true);
        app(StorageTransitions::class)->cancel($table);
        $this->assertSame(3, DB::table(getDBTableName($table))->whereNotNull($pcol)->count());
        try {
            $this->fail('answered: ' . $before->count());
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $this->assertStringContainsString('read refused', $ex->getMessage());
        }
    }

    /** An index column of a number (column_<suuid>_n) is made of the JSON: an old search or sort by it is refused too. */
    public function testAnOldQueryOnTheIndexColumnOfANumber(): void
    {
        foreach (['search', 'sort'] as $what) {
            $table = $this->small('json');
            $db = getDBTableName($table);
            $column = $table->custom_columns_cache->firstWhere('column_name', 'qty');
            $this->assertNotNull($column);
            $name = \Exceedone\Exment\Services\Search\NumericIndexColumn::name($column);
            DB::statement("alter table `$db` add `$name` bigint generated always as (cast(json_unquote(json_extract(`value`, '$.\"qty\"')) as signed)) virtual");
            $query = $what === 'search' ? DB::table($db)->where($name, '>', 1) : DB::table($db)->orderByDesc($name)->orderBy('id');
            $this->assertSame($what === 'search' ? [2, 3] : [3, 2, 1], array_map(fn ($id) => intval($id), (clone $query)->pluck('id')->all()));
            $this->convertElsewhere($table, 'only');
            sleep(1);
            TableStorage::look();
            try {
                $this->fail("$what: " . json_encode((clone $query)->pluck('id')->all()));
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                $this->assertStringContainsString('read refused', $ex->getMessage(), $what);
            }
        }
    }

    /** @var (\Closure(): void)|null what another connection does right after the next look at the state (once) */
    private static $afterTheLook = null;

    /**
     * A column of the table is added or dropped between the lock of a save and its look at the row: the database refuses the
     * look (1412). Nothing of the save has run, so it begins again: one event, one revision. Not in a transaction of the
     * caller, whose rows stay the old ones: the error, and all of it rolled back.
     */
    public function testASaveWhileAColumnIsAdded(): void
    {
        config(['database.connections.zz_other' => config('database.connections.' . DB::getDefaultConnection())]);
        DB::listen(function ($query) {
            if (self::$afterTheLook !== null && preg_match('/from `custom_tables`.*(?:lock in share mode|for share)/', $query->sql) === 1) {
                [$then, self::$afterTheLook] = [self::$afterTheLook, null];
                $then();
            }
        });
        try {
            foreach (['alone', 'in a transaction'] as $where) {
                $table = $this->small('json');
                $db = getDBTableName($table);
                $row = $table->getValueModel()->query()->findOrFail(1);
                $this->convertElsewhere($table, 'only');
                $events = 0;
                $class = getModelName($table);
                $class::saving(function () use (&$events) {
                    $events++;
                });
                $revisions = fn (): int => DB::table('revisions')->where('revisionable_type', $table->table_name)->where('revisionable_id', 1)->count();
                $before = $revisions();
                self::$afterTheLook = function () use ($db) {
                    DB::table('users')->count(); // the transaction sees the tables as they are now from here on
                    DB::connection('zz_other')->statement("alter table `$db` add zz_more int null");
                };
                $save = fn () => $row->setValue('qty', '9')->save();
                $error = null;
                try {
                    $where === 'alone' ? $save() : DB::transaction($save);
                } catch (\Throwable $ex) {
                    $error = $ex->getMessage();
                }
                $this->assertNull(self::$afterTheLook, 'the column was added');
                $this->assertSame([0, false], [DB::transactionLevel(), DB::connection()->getPdo()->inTransaction()], $where);
                if ($error === null) {
                    // the database gave the row, or it was asked again
                    $this->assertSame([1, 1], [$events, $revisions() - $before], $where);
                } else {
                    $this->assertSame('in a transaction', $where, $error);
                    $this->assertStringContainsString('1412', $error);
                    $this->assertSame([0, 0], [$events, $revisions() - $before], $where);
                }
                $this->assertSame(['title 1', 'memo 1', $error === null ? '9' : '1'], $this->three($table, 1), $where);
            }
        } finally {
            self::$afterTheLook = null;
            DB::purge('zz_other');
        }
    }

    /** @var int|null which look at the state from now on fails with error 1412 */
    private static $failsAt = null;

    /**
     * An event of a save saves the same record again, and that one fails with 1412 before its own events: the outer save does
     * not begin again, as its events have run.
     */
    public function testASaveInItsOwnEventThatFails(): void
    {
        DB::listen(function ($query) {
            if (self::$failsAt !== null && preg_match('/from `custom_tables`.*(?:lock in share mode|for share)/', $query->sql) === 1 && --self::$failsAt === 0) {
                self::$failsAt = null;
                $error = new \PDOException('SQLSTATE[HY000]: General error: 1412 Table definition has changed, please retry transaction');
                $error->errorInfo = ['HY000', 1412, 'Table definition has changed, please retry transaction'];
                throw new \Illuminate\Database\QueryException('mysql', $query->sql, [], $error);
            }
        });
        $table = $this->small('only');
        $events = 0;
        $class = getModelName($table);
        $class::saving(function ($model) use (&$events) {
            $events++;
            if ($events === 1) {
                $model->save();
            }
        });
        $row = $table->getValueModel()->query()->findOrFail(1);
        self::$failsAt = 2;
        try {
            $row->setValue('qty', '9')->save();
            $this->fail('saved');
        } catch (\Illuminate\Database\QueryException $ex) {
            $this->assertStringContainsString('1412', $ex->getMessage());
        } finally {
            self::$failsAt = null;
        }
        $this->assertSame([1, 0], [$events, DB::transactionLevel()]);
        $this->assertSame(['title 1', 'memo 1', '1'], $this->three($table, 1));
        // the first look of a save that fails so: made again, with its events once
        $events = 1;
        self::$failsAt = 1;
        $row = $table->getValueModel()->query()->findOrFail(1);
        $row->setValue('qty', '9')->save();
        $this->assertSame(2, $events);
        $this->assertSame(['title 1', 'memo 1', '9'], $this->three($table, 1));
    }

    /** @var bool a look is due after every query */
    private static $dueAtOnce = false;

    /**
     * Every way back to JSON to its end, with a look that falls due between the making and the running of every single query of
     * the conversion: no question of its own is refused, no column that holds a value is dropped, every value is there.
     */
    public function testEveryWayBackWithALookBeforeEveryQuery(): void
    {
        $due = new \ReflectionProperty(TableStorage::class, 'lookedAt');
        self::$dueAtOnce = false;
        DB::listen(function () use ($due) {
            if (self::$dueAtOnce) {
                $due->setValue(null, 0.0);
            }
        });
        foreach (['only', 'copy', 'json'] as $from) {
            $table = $this->small($from);
            if ($from === 'json') {
                app(PhysicalSchemaManager::class)->provision($table);
                app(StorageTransitions::class)->startDualWrite($this->fresh($table->table_name));
                $table = $this->fresh($table->table_name);
            }
            $table->getValueModel()->query()->findOrFail(2)->setValue('memo', 'changed before')->save();
            $looks = TableStorage::looks();
            self::$dueAtOnce = true;
            try {
                $this->convert($table, 'json');
            } finally {
                self::$dueAtOnce = false;
            }
            $this->assertGreaterThan($looks + 10, TableStorage::looks(), "$from: looked again and again");
            $this->assertSame(['title 1', 'memo 1', '1'], $this->three($table, 1), $from);
            $this->assertSame(['title 2', 'changed before', '2'], $this->three($table, 2), $from);
            $this->assertSame(['title 3', 'memo 3', '3'], $this->three($table, 3), $from);
            $this->assertSame([], array_filter(\Illuminate\Support\Facades\Schema::getColumnListing(getDBTableName($table)), fn ($name) => str_starts_with($name, 'pcol_')), $from);
        }
        // a typed column that holds a value is not dropped, whatever was looked at
        $table = $this->small('copy');
        app(StorageTransitions::class)->rollback($table, new DrainAttestation('test', new \DateTimeImmutable(), array_fill_keys(DrainAttestation::REQUIRED, true), 'test'), true);
        app(StorageTransitions::class)->cancel($this->fresh($table->table_name));
        $table = $this->fresh($table->table_name);
        self::$dueAtOnce = true;
        try {
            app(PhysicalSchemaManager::class)->deprovision($table);
            $this->fail('dropped');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $this->assertStringContainsString('holds values; nothing dropped', $ex->getMessage());
        } finally {
            self::$dueAtOnce = false;
        }
        $this->assertSame(['title 1', 'memo 1', '1'], $this->three($table, 1));
    }

    /** A commit that is refused leaves nothing behind: no callback for later, no level. */
    public function testNothingIsLeftOfARefusedCommit(): void
    {
        $table = $this->small('json');
        foreach ([true, false] as $closure) {
            $called = 0;
            $work = function () use ($table, &$called) {
                DB::table('custom_tables')->where('id', $table->id)->first(['id']);
                DB::afterCommit(function () use (&$called) {
                    $called++;
                });
                \Exceedone\Exment\Services\Storage\StorageWriteGate::refuseTransaction($table);
            };
            try {
                if ($closure) {
                    DB::transaction($work);
                } else {
                    DB::beginTransaction();
                    $work();
                    DB::commit();
                }
                $this->fail('committed');
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                $this->assertStringContainsString('write refused', $ex->getMessage());
            }
            $this->assertSame([0, false], [DB::transactionLevel(), DB::connection()->getPdo()->inTransaction()]);
            $table->getValueModel()->query()->findOrFail(1)->setValue('qty', $closure ? '5' : '6')->save();
            DB::transaction(fn () => null);
            $this->assertSame(0, $called);
        }
        $this->assertSame('6', $this->three($table, 1)[2]);
    }

    /** A table this process sees for the first time in a transaction that began before its conversion: state and rows of then. */
    public function testATableSeenFirstInAnOldTransaction(): void
    {
        config(['database.connections.zz_other' => config('database.connections.' . DB::getDefaultConnection())]);
        foreach (['json' => 'only', 'only' => 'copy'] as $from => $to) {
            $table = $this->small($from);
            if ($from === 'json') {
                app(PhysicalSchemaManager::class)->provision($table);
            }
            $name = $table->table_name;
            DB::beginTransaction();
            try {
                // the rows of then (and no ALTER of the conversion until the end: the answer would be error 1412)
                $this->assertSame(3, DB::table(getDBTableName($table))->count());
                $this->convertElsewhere($table, $to);
                // loaded as it is now, from the cache another process has made (this one would read it in its transaction)
                $now = $this->fresh($name);
                $state = (array)DB::connection('zz_other')->table('custom_tables')->where('id', $table->id)->first(['storage_mode', 'storage_state', 'storage_generation']);
                $now->forceFill($state)->syncOriginal();
                $this->assertSame($now, CustomTable::getEloquent($name));
                foreach (['last' => [], 'loadsAgain' => false] as $property => $value) {
                    (new \ReflectionProperty(TableStorage::class, $property))->setValue(null, $value);
                }
                $error = null;
                try {
                    foreach ([1, 2] as $id) {
                        $this->assertSame($id, intval($now->getValueModel()->query()->where('value->title', "title $id")->first()?->id), "$from to $to: a model");
                        $this->assertSame($id, intval(DB::table(getDBTableName($now))->where('value->title', "title $id")->value('id')), "$from to $to: DB::table()");
                    }
                    $now->getValueModel()->setValue(['title' => 'new'])->save();
                } catch (\Illuminate\Database\QueryException|\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                    $error = $ex->getMessage();
                }
                $this->assertStringContainsString('write refused', strval($error), "$from to $to");
            } finally {
                DB::rollBack();
                DB::purge('zz_other');
            }
            $this->assertSame(3, DB::table(getDBTableName($table))->count());
        }
    }
}
