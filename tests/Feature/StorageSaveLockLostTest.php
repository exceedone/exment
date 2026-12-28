<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Exceptions\TransactionRolledBackException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A plugin that ends the transaction of a save in an event of it (a column added: ALTER TABLE commits; a commit; a
 * deadlock it catches), while another process converts the table: the row is written in the form the table has then
 * (CustomValue::lockStorageAgain). Without it the row was written in the form of before, and its values were not shown.
 *
 * The deadlock is not as the others any more: until then the save took the lock again and succeeded. The database had
 * rolled back whatever was written before in that transaction (by the plugin too), and the save cannot know what that
 * was, so it cannot say "saved": an error, nothing written, and saved again the row is written once, in the form the
 * table has then. The others (ALTER TABLE, a commit) lose nothing: there the lock is taken again, as before.
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh.
 */
class StorageSaveLockLostTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    private const VALUE = ['code' => 'A-1', 'qty' => '7', 'day' => '2027-02-01', 'tags' => ['a', 'b']];

    /** @var array{0: string, 1: \Closure}|null the event, and what it does, once */
    private static $event = null;

    private bool $saveElsewhere = false;
    private static bool $listening = false;
    private static bool $fail = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        config(['queue.default' => 'sync']);
    }

    protected function tearDown(): void
    {
        self::$event = null;
        self::$listening = false;
        self::$fail = false;
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function newTable(string $kind): CustomTable
    {
        $table = $this->makeTable($kind, 'hyb_sll_', [
            ['code', ColumnType::TEXT, ['index_enabled' => '1']], ['qty', ColumnType::INTEGER, []], ['day', ColumnType::DATE, []],
            ['tags', ColumnType::SELECT, ['select_item' => "a\nb", 'multiple_enabled' => '1']],
        ]);
        $class = getModelName($table);
        foreach (['saving', 'creating', 'updating'] as $event) {
            $class::$event(function ($model) use ($event) {
                $run = self::$event;
                if ($run !== null && $run[0] === $event) {
                    self::$event = null;
                    $run[1]($model);
                }
            });
        }
        return $table;
    }

    private function other(): \PDO
    {
        $config = DB::connection()->getConfig();
        $pdo = new \PDO("mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}", $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('set innodb_lock_wait_timeout = 1');
        return $pdo;
    }

    /** @return array<int, mixed> */
    private function rowsOf(\PDO $pdo, string $sql, int $mode): array
    {
        $statement = $pdo->query($sql);
        $this->assertNotFalse($statement);
        return $statement->fetchAll($mode);
    }

    private function find(CustomTable $table, mixed $id): CustomValue
    {
        $model = $this->fresh($table->table_name)->getValueModel()->query()->find($id);
        $this->assertInstanceOf(CustomValue::class, $model);
        return $model;
    }

    /**
     * Another process converts the table: its own connection, and nothing this process knows is told. The typed columns are
     * made where the table has none.
     */
    private function convertElsewhere(CustomTable $table, string $to): void
    {
        [$mode, $state] = ['json' => ['json', 'json'], 'copy' => ['physical', 'physical_read'], 'only' => ['physical', 'cleaned']][$to];
        $pdo = $this->other();
        $db = getDBTableName($table);
        $columns = $this->rowsOf($pdo, "show columns from `$db`", \PDO::FETCH_COLUMN);
        $types = ['code' => 'mediumtext', 'qty' => 'bigint', 'day' => 'date'];
        $names = Projection::buildPlan(CustomColumn::hydrate($this->rowsOf($pdo, "select * from custom_columns where custom_table_id = {$table->id}", \PDO::FETCH_ASSOC)));
        // the state first: it waits for every save that holds the lock
        $pdo->beginTransaction();
        $pdo->exec("update custom_tables set storage_mode = '$mode', storage_state = '$state', storage_generation = storage_generation + 1 where id = {$table->id}");
        $pdo->commit();
        foreach ($names as [$pcol, $name, $type]) {
            if (!in_array($pcol, $columns, true)) {
                $pdo->exec("alter table `$db` add `$pcol` " . ($types[$name] ?? 'mediumtext') . ' null');
            }
        }
        if (!in_array(PhysicalNaming::VALUE_ORIGINAL, $columns, true)) {
            $pdo->exec("alter table `$db` add `" . PhysicalNaming::VALUE_ORIGINAL . '` json null');
        }
        // the rows there are, as the conversion writes them
        $typed = [];
        $json = [];
        foreach ($names as [$pcol, $name]) {
            $typed[] = "`$pcol` = json_unquote(json_extract(`value`, '$.$name'))";
            $json[] = "'$name', cast(`$pcol` as char)";
        }
        $from = TableStorage::fromModel($table)->state();
        if ($to === 'json' && $from === 'cleaned' || $to === 'copy' && $from === 'cleaned') {
            $pdo->exec("update `$db` set `value` = json_merge_patch(coalesce(`value`, '{}'), json_object(" . implode(', ', $json) . '))');
        } elseif ($from === 'json' && $to !== 'json') {
            $pdo->exec("update `$db` set " . implode(', ', $typed));
        }
        if ($to === 'only') {
            $pdo->exec("update `$db` set `value` = json_remove(`value`, " . implode(', ', array_map(fn ($name) => "'$.{$name[1]}'", $names)) . ')');
        }
        $pdo->exec("update systems set system_value = '" . bin2hex(random_bytes(6)) . "' where system_name = '" . Define::SYSTEM_KEY_SCHEMA_VERSION . "'");
    }

    /** @return array<string, \Closure> what ends the transaction */
    private function endings(): array
    {
        return [
            'a column of Exment' => function (CustomTable $table) {
                CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => 'added' . random_int(1000, 9999), 'column_view_name' => 'added', 'column_type' => ColumnType::TEXT, 'options' => ['index_enabled' => '1']]);
            },
            'an ALTER TABLE' => fn (CustomTable $table) => DB::statement('alter table `' . getDBTableName($table) . '` add zz' . random_int(1000, 999999) . ' int null'),
            'commit in SQL' => fn () => DB::statement('commit'),
            'DB::commit()' => fn () => DB::commit(),
            'commit and begin' => function () {
                DB::commit();
                DB::beginTransaction();
            },
            'PDO commit' => fn () => DB::connection()->getPdo()->commit(),
            'PDO commit, and another record saved' => function () {
                DB::connection()->getPdo()->exec('commit');
                $this->saveElsewhere = true;
            },
            'a deadlock it catches' => fn () => $this->deadlock(),
        ];
    }

    /** A deadlock in which this connection is the one rolled back; caught as a plugin would. */
    private function deadlock(): void
    {
        $config = DB::connection()->getConfig();
        $code = '$p = new PDO($argv[1], $argv[2], $argv[3], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $p->exec("set innodb_lock_wait_timeout = 30"); $p->beginTransaction();'
            . '$p->exec("update zz_deadlock set n = n + 1 where id between 2 and 100"); echo "r"; $p->exec("update zz_deadlock set n = n + 1 where id = 1"); $p->commit();';
        DB::table('zz_deadlock')->where('id', 1)->update(['n' => 5]);
        $process = proc_open([PHP_BINARY, '-r', $code, '--', "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}", $config['username'], $config['password']], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->assertSame('r', fread($pipes[1], 1));
        usleep(1000000);
        try {
            DB::table('zz_deadlock')->where('id', 2)->update(['n' => 5]);
            $this->fail('no deadlock: ' . stream_get_contents($pipes[1]));
        } catch (\Illuminate\Database\QueryException $ex) {
            $this->assertStringContainsString('Deadlock', $ex->getMessage());
        } finally {
            proc_close($process);
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function conversions(): array
    {
        $out = [];
        foreach (['json' => ['only', 'copy', 'json'], 'copy' => ['only', 'json'], 'only' => ['copy', 'json', 'only']] as $from => $all) {
            foreach ($all as $to) {
                $out["$from to $to"] = [$from, $to];
            }
        }
        return $out;
    }

    /**
     * What the row has in the database, whole on both sides where the table keeps both.
     *
     * @param array<string, mixed> $value
     */
    private function assertStored(CustomTable $table, int $id, array $value, string $to, string $label): void
    {
        System::clearCache();
        System::clearRequestSession();
        $fresh = $this->fresh($table->table_name);
        $row = (array)DB::table(getDBTableName($table))->where('id', $id)->first();
        $json = Projection::decode($row['value']) ?? [];
        $typed = [];
        foreach (Projection::plan($fresh) as [$pcol, $name]) {
            if (isset($value[$name])) {
                $typed[$name] = $row[$pcol] ?? null;
            }
        }
        if ($to !== 'json') {
            $this->assertEquals(['code' => $value['code'], 'qty' => 7, 'day' => $value['day']], $typed, "$label: the typed columns");
            $this->assertNull($row[PhysicalNaming::VALUE_ORIGINAL], $label);
        }
        $expected = $to === 'only' ? ['tags' => $value['tags']] : $value;
        ksort($json);
        ksort($expected);
        $this->assertSame($expected, $json, "$label: the JSON");
        $shown = (array)$fresh->getValueModel()->query()->find($id)->value;
        ksort($shown);
        $all = $value;
        ksort($all);
        $this->assertSame($all, array_filter($shown, fn ($v) => $v !== null), "$label: shown");
    }

    #[DataProvider('conversions')]
    public function testTheRowIsWrittenInTheFormTheTableHasThen(string $from, string $to): void
    {
        \Schema::dropIfExists('zz_deadlock');
        \Schema::create('zz_deadlock', function ($table) {
            $table->integer('id')->primary();
            $table->integer('n');
        });
        DB::table('zz_deadlock')->insert(array_map(fn ($i) => ['id' => $i, 'n' => 0], range(1, 200)));
        foreach (array_keys($this->endings()) as $i => $ending) {
            foreach (['saving' => [true, false], 'creating' => [true], 'updating' => [false]] as $event => $inserts) {
                // every ending with two of the conversions, two of them with the others; the other events with one
                if (($event !== 'saving' && $i > 0) || ($i > 0 && $ending !== 'DB::commit()' && !in_array("$from $to", ['json only', 'only json'], true))) {
                    continue;
                }
                foreach ($inserts as $insert) {
                    foreach ($i === 0 ? [false, true] : [false] as $inForm) {
                        $label = "$from to $to, $ending, $event, " . ($insert ? 'insert' : 'update') . ($inForm ? ', in a transaction' : '');
                        $table = $this->newTable($from);
                        /** @var CustomValue $model */
                        $model = $table->getValueModel();
                        if (!$insert) {
                            $model->setValue(['code' => 'old', 'qty' => '1', 'day' => '2026-01-01'])->save();
                            $model = $this->find($table, $model->id);
                        }
                        self::$event = [$event, function () use ($table, $ending, $to, $from) {
                            $this->endings()[$ending]($table);
                            if ($from !== $to) {
                                $this->convertElsewhere($table, $to);
                            }
                            if ($this->saveElsewhere) {
                                // its save begins a transaction again
                                $this->saveElsewhere = false;
                                CustomTable::getEloquent(\Exceedone\Exment\Tests\TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel()->setValue('text', 'by the plugin')->save();
                            }
                        }];
                        $save = function () use ($model) {
                            $model->setValue(self::VALUE)->save();
                        };
                        if ($ending === 'a deadlock it catches') {
                            // the database rolled back everything: an error, nothing is written, and it is saved again
                            $before = $insert ? null : DB::table(getDBTableName($table))->where('id', $model->id)->value('updated_at');
                            try {
                                $save();
                                $this->fail("$label: a transaction that was rolled back ended with success");
                            } catch (TransactionRolledBackException $ex) {
                                $this->assertSame(0, DB::transactionLevel(), $label);
                            }
                            $this->assertSame($insert ? 0 : 1, DB::table(getDBTableName($table))->count(), "$label: no row more");
                            if (!$insert) {
                                $this->assertSame($before, DB::table(getDBTableName($table))->where('id', $model->id)->value('updated_at'), "$label: the row as before");
                                $this->assertSame('old', $this->find($table, $model->id)->getValue('code'), "$label: the row as before");
                            }
                        }
                        try {
                            $inForm ? DB::transaction($save) : $save();
                        } catch (\Throwable $ex) {
                            $this->fail("$label: " . get_class($ex) . ': ' . $ex->getMessage());
                        }
                        $this->assertNull(self::$event, $label);
                        $this->assertSame(0, DB::transactionLevel(), $label);
                        $this->assertFalse(DB::connection()->getPdo()->inTransaction(), "$label: no transaction left open");
                        $this->assertStored($table, intval($model->id), self::VALUE, $to, $label);
                        $this->assertSame(1, DB::table(getDBTableName($table))->count(), "$label: once");
                        // the same instance and a new one are saved again
                        $model->setValue('code', 'again')->save();
                        $next = $this->find($table, $model->id);
                        $next->setValue('day', '2027-03-04')->save();
                        $this->assertStored($table, intval($model->id), ['code' => 'again', 'day' => '2027-03-04'] + self::VALUE, $to, "$label, again");
                    }
                }
            }
        }
        \Schema::dropIfExists('zz_deadlock');
    }

    /** The transaction begun again ends with the save, for whoever began the first one; what waits for the commit runs once. */
    public function testTheTransactionBegunAgainEndsAsTheFirstWould(): void
    {
        $alter = fn (CustomTable $table) => DB::statement('alter table `' . getDBTableName($table) . '` add zz' . random_int(1000, 999999) . ' int null');
        $seen = fn (CustomTable $table) => intval($this->rowsOf($this->other(), 'select count(*) from `' . getDBTableName($table) . '`', \PDO::FETCH_COLUMN)[0]);
        foreach (['save' => 1, 'transaction()' => 1, 'nested' => 1, 'begin, commit' => 1, 'begin, roll back' => 0] as $how => $rows) {
            $table = $this->newTable('json');
            $ran = [];
            self::$event = ['saving', function () use ($table, $alter, &$ran) {
                DB::afterCommit(function () use (&$ran) {
                    $ran[] = 'before';
                });
                $alter($table);
                $this->convertElsewhere($table, 'only');
                DB::afterCommit(function () use (&$ran) {
                    $ran[] = 'after';
                });
            }];
            $save = fn () => $this->fresh($table->table_name)->getValueModel()->setValue(self::VALUE)->save();
            if ($how === 'save') {
                $save();
            } elseif ($how === 'transaction()') {
                DB::transaction($save);
            } elseif ($how === 'nested') {
                DB::transaction(fn () => DB::transaction($save));
            } else {
                DB::beginTransaction();
                $save();
                $this->assertSame(1, DB::transactionLevel(), $how);
                $this->assertSame(0, $seen($table), "$how: not committed yet");
                $rows === 1 ? DB::commit() : DB::rollBack();
            }
            $this->assertSame([0, false], [DB::transactionLevel(), DB::connection()->getPdo()->inTransaction()], $how);
            $this->assertSame($rows, $seen($table), $how);
            $this->assertSame($rows === 1 ? ['before', 'after'] : [], $ran, $how);
            // the next job of a worker
            DB::transaction(fn () => $this->fresh($table->table_name)->getValueModel()->setValue(['code' => 'next'])->save());
            $this->assertSame([$rows + 1, 0, false], [$seen($table), DB::transactionLevel(), DB::connection()->getPdo()->inTransaction()], $how);
        }
    }

    /** The lock cannot be taken again, or the save fails after it was: an error, and nothing of this record is written. */
    public function testAnErrorAfterTheTransactionWasLost(): void
    {
        foreach (['the lock waits', 'an event fails'] as $what) {
            $table = $this->newTable('json');
            $class = getModelName($table);
            $holder = $this->other();
            self::$fail = false;
            $class::created(function () {
                if (self::$fail) {
                    throw new \RuntimeException('a plugin');
                }
            });
            DB::statement('set innodb_lock_wait_timeout = 1');
            try {
                DB::transaction(function () use ($table, $holder, $what) {
                    // written before the plugin commits: it stays, as on a site of 7.3
                    $this->fresh($table->table_name)->getValueModel()->setValue(['code' => 'first'])->save();
                    self::$event = ['saving', function () use ($table, $holder, $what) {
                        DB::statement('alter table `' . getDBTableName($table) . '` add zz' . random_int(1000, 999999) . ' int null');
                        if ($what === 'the lock waits') {
                            $holder->beginTransaction();
                            $holder->exec("update custom_tables set storage_generation = storage_generation + 1 where id = {$table->id}");
                        } else {
                            $this->convertElsewhere($table, 'only');
                            self::$fail = true;
                        }
                    }];
                    $this->fresh($table->table_name)->getValueModel()->setValue(self::VALUE)->save();
                });
                $this->fail($what);
            } catch (\PDOException $ex) {
                $this->assertStringContainsString('Lock wait timeout', $ex->getMessage(), $what);
                $this->assertSame('the lock waits', $what);
            } catch (\RuntimeException $ex) {
                $this->assertSame(['a plugin', 'an event fails'], [$ex->getMessage(), $what]);
            } finally {
                if ($holder->inTransaction()) {
                    $holder->rollBack();
                }
                DB::statement('set innodb_lock_wait_timeout = 50');
            }
            $this->assertSame([0, false], [DB::transactionLevel(), DB::connection()->getPdo()->inTransaction()], $what);
            self::$fail = false;
            $rows = $this->fresh($table->table_name)->getValueModel()->query()->get();
            $this->assertSame(['first'], $rows->map(fn ($row) => $row->value['code'] ?? null)->all(), $what);
        }
    }

    /** A save that does not change the values, while the table is converted: every value stays. */
    public function testAnUnchangedValueStaysWhole(): void
    {
        foreach (self::conversions() as [$from, $to]) {
            foreach (['nothing set', 'set as it is'] as $what) {
                $table = $this->newTable($from);
                /** @var CustomValue $model */
                $model = $table->getValueModel();
                $model->setValue(self::VALUE)->save();
                $model = $this->find($table, $model->id);
                self::$event = ['saving', function () use ($table, $from, $to) {
                    DB::statement('alter table `' . getDBTableName($table) . '` add zz' . random_int(1000, 999999) . ' int null');
                    if ($from !== $to) {
                        $this->convertElsewhere($table, $to);
                    }
                }];
                $model->parent_id = 77;
                if ($what === 'set as it is') {
                    $model->setValue(self::VALUE);
                }
                $model->save();
                $label = "$from to $to, $what";
                $this->assertNull(self::$event, $label);
                $this->assertEquals(77, DB::table(getDBTableName($table))->where('id', $model->id)->value('parent_id'), $label);
                $this->assertStored($table, intval($model->id), self::VALUE, $to, $label);
            }
        }
    }

    /** While the save holds the lock, another process waits; and nothing is asked of the database for it. */
    public function testASaveAsksNothingMoreAndHoldsItsLock(): void
    {
        $sql = [];
        self::$listening = false;
        DB::listen(function ($query) use (&$sql) {
            if (self::$listening) {
                $sql[] = $query->sql;
            }
        });
        foreach (['json' => 1, 'copy' => 1, 'only' => 1] as $kind => $locks) {
            $table = $this->newTable($kind);
            $table->getValueModel()->setValue(self::VALUE)->save();
            foreach (['insert', 'update'] as $what) {
                $model = $what === 'insert' ? $table->getValueModel() : $table->getValueModel()->query()->orderBy('id')->first();
                $waited = false;
                self::$event = ['saving', function () use ($table, &$waited) {
                    try {
                        $this->convertElsewhere($table, 'only');
                    } catch (\PDOException $ex) {
                        $waited = str_contains($ex->getMessage(), 'Lock wait timeout');
                    }
                }];
                $sql = [];
                self::$listening = true;
                $model->setValue(['code' => 'n'] + self::VALUE)->save();
                self::$listening = false;
                $this->assertTrue($waited, "$kind $what: the other process waits");
                $this->assertCount($locks, array_filter($sql, fn ($q) => str_contains($q, '`storage_mode`')), "$kind $what: " . implode("\n", $sql));
            }
        }
    }

    /** What may end a transaction is asked for once more, and an event that only reads and writes is not. */
    public function testTheLockIsAskedForAgainOnlyWhenItMayBeGone(): void
    {
        $table = $this->newTable('only');
        $asked = 0;
        self::$listening = false;
        DB::listen(function ($query) use (&$asked) {
            $asked += self::$listening && str_contains($query->sql, '`storage_mode`') ? 1 : 0;
        });
        foreach (['select 1' => 1, 'alter' => 2] as $what => $locks) {
            self::$event = ['saving', fn () => $what === 'alter' ? DB::statement('alter table `' . getDBTableName($table) . '` add zz' . random_int(1000, 999999) . ' int null') : DB::select($what)];
            $asked = 0;
            self::$listening = true;
            $table->getValueModel()->setValue(self::VALUE)->save();
            self::$listening = false;
            $this->assertSame($locks, $asked, $what);
        }
        $this->assertSame('cleaned', TableStorage::fresh($table)->state());
    }

    /**
     * The two together: a form keeps the locks of its transaction (StorageWriteGate::keepLocks), so many rows read the state
     * once; and the row whose event ended the transaction, and the rows after it, are written in the form the table has then.
     */
    public function testTheKeptLocksOfAFormAreForgottenWithItsTransaction(): void
    {
        $asked = 0;
        self::$listening = false;
        DB::listen(function ($query) use (&$asked) {
            $asked += self::$listening && str_contains($query->sql, '`storage_mode`') ? 1 : 0;
        });
        // the first row; the row whose lock was lost, once more; the first row in the transaction begun again
        foreach (['nothing' => 1, 'alter' => 3, 'commit' => 3] as $what => $locks) {
            $table = $this->newTable('json');
            $asked = 0;
            self::$listening = true;
            $ids = \Exceedone\Exment\Services\Storage\StorageWriteGate::keepLocks(fn () => DB::transaction(function () use ($table, $what) {
                $ids = [];
                foreach (range(1, 4) as $i) {
                    if ($i === 3 && $what !== 'nothing') {
                        self::$event = ['saving', function () use ($table, $what) {
                            $what === 'alter' ? DB::statement('alter table `' . getDBTableName($table) . '` add zz' . random_int(1000, 999999) . ' int null') : DB::statement('commit');
                            $this->convertElsewhere($table, 'only');
                        }];
                    }
                    /** @var CustomValue $row */
                    $row = CustomTable::getEloquent($table->table_name)->getValueModel();
                    $row->setValue(['code' => "row $i"] + self::VALUE)->save();
                    $ids[] = intval($row->id);
                }
                return $ids;
            }));
            self::$listening = false;
            $this->assertSame($locks, $asked, "$what: how often the state is read");
            $this->assertCount(4, $ids);
            $this->assertSame([0, false], [DB::transactionLevel(), DB::connection()->getPdo()->inTransaction()], $what);
            foreach ($ids as $i => $id) {
                $this->assertStored($table, $id, ['code' => 'row ' . ($i + 1)] + self::VALUE, $what === 'nothing' ? 'json' : 'only', "$what, row $id");
            }
        }
    }

    /** One forgetLocks() for both, called by every sign that a transaction ended. */
    public function testThereIsOneCountOfLostLocks(): void
    {
        $code = fn (string $file): string => (string)file_get_contents(dirname(__DIR__, 2) . "/src/$file.php");
        foreach (['Services/Storage/StorageWriteGate', 'Database/ConnectionTrait'] as $file) {
            $this->assertGreaterThan(0, preg_match_all('/function\s+(\w+)\s*\(/', $code($file), $m), $file);
            $this->assertSame(array_values(array_unique($m[1])), $m[1], $file);
        }
        $this->assertStringContainsString('StorageWriteGate::keepsLocks()', $code('Database/ConnectionTrait'));
        $this->assertStringContainsString('StorageWriteGate::forgetLocks()', $code('Database/ConnectionTrait'));
        $this->assertSame(1, substr_count($code('ExmentServiceProvider'), 'StorageWriteGate::forgetLocks()'));
        $gate = \Exceedone\Exment\Services\Storage\StorageWriteGate::class;
        $this->assertSame([false, true, true], [$gate::keepsLocks(), $gate::keepLocks(fn () => $gate::keepsLocks()), $gate::holding(fn () => $gate::keepsLocks())]);
        DB::transaction(function () use ($gate) {
            $gate::holding(function (int $count) use ($gate) {
                $this->assertTrue($gate::isHeld($count));
                $gate::forgetLocks();
                $this->assertFalse($gate::isHeld($count));
            });
        });
    }
}
