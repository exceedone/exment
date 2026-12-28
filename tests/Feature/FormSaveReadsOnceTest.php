<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Revisionable\Revision;
use Exceedone\Exment\Services\Storage\StorageWriteGate;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A save of a form with many rows reads what is the same for all of them once: the state of the table
 * under its shared lock (StorageWriteGate::keepLocks), the rows it sends, and the number of the last
 * revision of a row together with the number of its revisions.
 */
class FormSaveReadsOnceTest extends FeatureTestBase
{
    /** @var array<int, CustomValue> */
    protected $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->made) as $value) {
            Revision::where('revisionable_type', $value->custom_table->table_name)->where('revisionable_id', $value->id)->delete();
            $value->forceDelete();
        }
        parent::tearDown();
    }

    /**
     * How many queries have this text while $work runs.
     */
    protected function queries(string $text, \Closure $work): int
    {
        /** @var string[] $queries */
        $queries = [];
        \DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $work();
        return count(array_filter($queries, function (string $sql) use ($text) {
            return strpos($sql, $text) !== false;
        }));
    }

    public function testTheLockOfATableIsReadOnceInATransaction(): void
    {
        if (!TableStorage::installed()) {
            $this->markTestSkipped('without the storage columns');
        }
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $other = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $twice = function () use ($table, $other): void {
            foreach ([$table, $other, $table, $other] as $each) {
                $storage = StorageWriteGate::lock($each);
                $this->assertNotNull($storage);
                $this->assertSame(TableStorage::fresh($each)->toArray(), $storage->toArray());
            }
        };
        $count = function (\Closure $work): int {
            return $this->queries('storage_generation', $work) - 4;
        };

        $this->assertSame(4, $count(function () use ($twice) {
            \DB::transaction($twice);
        }), 'as before outside of a form');
        $this->assertSame(2, $count(function () use ($twice) {
            StorageWriteGate::keepLocks(function () use ($twice) {
                \DB::transaction($twice);
            });
        }));
        // not longer than the transaction that holds the lock
        $this->assertSame(4, $count(function () use ($table) {
            StorageWriteGate::keepLocks(function () use ($table) {
                foreach (range(1, 4) as $ignored) {
                    \DB::transaction(function () use ($table) {
                        StorageWriteGate::lock($table);
                        TableStorage::fresh($table);
                    });
                }
            });
        }));
        // a change of the state, a rollback
        $this->assertSame(3, $this->queries('storage_generation', function () use ($table) {
            StorageWriteGate::keepLocks(function () use ($table) {
                \DB::transaction(function () use ($table) {
                    StorageWriteGate::lock($table);
                    StorageWriteGate::forgetLocks();
                    StorageWriteGate::lock($table);
                    \DB::beginTransaction();
                    \DB::rollBack();
                    StorageWriteGate::lock($table);
                    StorageWriteGate::lock($table);
                });
            });
        }));
        // an error does not leave the locks for what comes next
        try {
            StorageWriteGate::keepLocks(function () {
                throw new \RuntimeException('no');
            });
        } catch (\RuntimeException $ex) {
            $this->assertSame('no', $ex->getMessage());
        }
        $this->expectException(\LogicException::class);
        StorageWriteGate::lock($table);
    }

    /**
     * Another process changes the state of the table: its generation, which nothing else looks at here.
     */
    protected function changedByAnother(CustomTable $table): int
    {
        $name = strval(config('database.default'));
        config(['database.connections.another_process' => config('database.connections.' . $name)]);
        $another = \DB::connection('another_process');
        $another->table('custom_tables')->where('id', $table->id)->increment('storage_generation');
        $generation = intval($another->table('custom_tables')->where('id', $table->id)->value('storage_generation'));
        \DB::purge('another_process');
        return $generation;
    }

    /**
     * What runs after the commit comes before the event of its end: the lock is gone already.
     */
    public function testTheLockIsNotKeptAfterTheCommit(): void
    {
        if (!TableStorage::installed()) {
            $this->markTestSkipped('without the storage columns');
        }
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $was = TableStorage::fresh($table)->generation();
        $read = [];
        $refused = false;
        try {
            StorageWriteGate::keepLocks(function () use ($table, &$read, &$refused) {
                \DB::transaction(function () use ($table, &$read, &$refused) {
                    StorageWriteGate::lock($table);
                    \DB::afterCommit(function () use ($table, &$read, &$refused) {
                        // without a transaction of its own: refused, as outside of a form
                        try {
                            StorageWriteGate::lock($table);
                        } catch (\LogicException $ex) {
                            $refused = true;
                        }
                        $now = $this->changedByAnother($table);
                        \DB::transaction(function () use ($table, $now, &$read) {
                            $storage = StorageWriteGate::lock($table);
                            $read[] = [$now, isset($storage) ? $storage->generation() : null];
                        });
                    });
                });
            });
        } finally {
            \DB::table('custom_tables')->where('id', $table->id)->update(['storage_generation' => $was]);
        }
        $this->assertCount(1, $read);
        $this->assertSame($read[0][0], $read[0][1], 'the state of now, not the one of the transaction before');
        $this->assertTrue($refused);
    }

    /**
     * MySQL and MariaDB end the transaction at an ALTER TABLE, and Laravel does not notice.
     */
    public function testTheLockIsNotKeptWhenTheDatabaseEndedTheTransaction(): void
    {
        if (!TableStorage::installed() || !in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL / MariaDB with the storage columns');
        }
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $was = TableStorage::fresh($table)->generation();
        \Schema::dropIfExists('zz_form_save_reads_once');
        try {
            [$now, $read] = StorageWriteGate::keepLocks(function () use ($table) {
                \DB::beginTransaction();
                try {
                    StorageWriteGate::lock($table);
                    \Schema::create('zz_form_save_reads_once', function ($blueprint) {
                        $blueprint->integer('id');
                    });
                    $now = $this->changedByAnother($table);
                    $storage = StorageWriteGate::lock($table);
                    return [$now, isset($storage) ? $storage->generation() : null];
                } finally {
                    \DB::rollBack();
                }
            });
        } finally {
            \Schema::dropIfExists('zz_form_save_reads_once');
            \DB::table('custom_tables')->where('id', $table->id)->update(['storage_generation' => $was]);
        }
        $this->assertSame($now, $read);
    }

    /**
     * A deadlock of a nested transaction that somebody catches: the database rolled back all of it and
     * its locks are gone, Laravel has no event of that, and the connection may have a transaction again.
     */
    public function testTheLockIsNotKeptAfterADeadlockThatIsCaught(): void
    {
        $this->assertTheStateIsReadAgain(function () {
            $pdo = \DB::connection()->getPdo();
            try {
                \DB::transaction(function () use ($pdo) {
                    $pdo->rollBack();
                    \DB::unprepared("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock found when trying to get lock; try restarting transaction'");
                });
                $this->fail('no deadlock');
            } catch (\Illuminate\Database\DeadlockException $ex) {
                $pdo->beginTransaction();
                \DB::table('custom_tables')->count();
            }
        });
    }

    /**
     * A plugin changes a table and begins a transaction in SQL: the connection has one again, without the locks.
     */
    public function testTheLockIsNotKeptAfterATransactionBegunInSql(): void
    {
        try {
            $this->assertTheStateIsReadAgain(function () {
                \Schema::create('zz_form_save_reads_once', function ($blueprint) {
                    $blueprint->integer('id');
                });
                \DB::unprepared('START TRANSACTION');
            });
        } finally {
            \Schema::dropIfExists('zz_form_save_reads_once');
        }
    }

    /**
     * Several statements in one call: the first word does not tell what the others do.
     */
    public function testTheLockIsNotKeptAfterStatementsInOneCall(): void
    {
        \DB::statement('create table if not exists zz_form_save_reads_once (id int)');
        try {
            $this->assertTheStateIsReadAgain(function () {
                \DB::unprepared('insert into zz_form_save_reads_once values (1); commit; start transaction');
            });
        } finally {
            \Schema::dropIfExists('zz_form_save_reads_once');
        }
    }

    /**
     * A lock asked for in DB::pretend() has no answer, which is not a state of the table.
     */
    public function testNoAnswerIsNotKept(): void
    {
        if (!TableStorage::installed()) {
            $this->markTestSkipped('without the storage columns');
        }
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        StorageWriteGate::keepLocks(function () use ($table) {
            \DB::transaction(function () use ($table) {
                \DB::pretend(function () use ($table) {
                    $this->assertNull(StorageWriteGate::lock($table));
                });
                $this->assertInstanceOf(TableStorage::class, StorageWriteGate::lock($table));
            });
        });
    }

    /**
     * Only a statement that reads or writes rows leaves the locks kept.
     */
    public function testTheStatementsThatKeepTheLock(): void
    {
        if (!TableStorage::installed() || !in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL / MariaDB with the storage columns');
        }
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        foreach ([
            'select 1' => 1, " \n(SELECT 1) union (select 2)" => 1, 'with a as (select 1) select * from a' => 1,
            'show tables' => 2, '/* a remark */ select 1' => 1, '/*!40000 set @zz = 1 */' => 2, 'set @zz = 1' => 2, "select ';'" => 2,
        ] as $sql => $times) {
            $this->assertSame($times, $this->queries('storage_generation', function () use ($table, $sql) {
                StorageWriteGate::keepLocks(function () use ($table, $sql) {
                    \DB::transaction(function () use ($table, $sql) {
                        StorageWriteGate::lock($table);
                        \DB::select($sql);
                        StorageWriteGate::lock($table);
                    });
                });
            }), $sql);
        }
    }

    /**
     * A connection for the reads and one for the writes, savepoints, and a connection made again.
     */
    public function testTheLockWithTwoConnectionsSavepointsAndAReconnect(): void
    {
        if (!TableStorage::installed() || !in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL / MariaDB with the storage columns');
        }
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $was = TableStorage::fresh($table)->generation();
        $name = strval(config('database.default'));
        $config = (array)config('database.connections.' . $name);
        config(['database.connections.read_and_write' => ['read' => ['host' => $config['host']], 'write' => ['host' => $config['host']]] + $config]);
        foreach ([$name, 'read_and_write'] as $connection) {
            config(['database.default' => $connection]);
            \DB::setDefaultConnection($connection);
            try {
                $lock = function () use ($table): ?int {
                    $storage = StorageWriteGate::lock($table);
                    return isset($storage) ? $storage->generation() : null;
                };
                StorageWriteGate::keepLocks(function () use ($table, $lock) {
                    $this->assertSame(1, $this->queries('storage_generation', function () use ($lock) {
                        \DB::transaction(function () use ($lock) {
                            $first = $lock();
                            \DB::transaction(function () use ($first, $lock) {
                                $this->assertSame($first, $lock());
                            });
                            $this->assertSame($first, $lock());
                        });
                    }));
                    // back to the savepoint: the lock may be of after it
                    $this->assertSame(2, $this->queries('storage_generation', function () use ($lock) {
                        \DB::transaction(function () use ($lock) {
                            \DB::beginTransaction();
                            $lock();
                            \DB::rollBack();
                            $lock();
                        });
                    }));
                    \DB::beginTransaction();
                    $lock();
                    \DB::reconnect();
                    $now = $this->changedByAnother($table);
                    $this->assertSame($now, \DB::transaction($lock));
                });
            } finally {
                \DB::table('custom_tables')->where('id', $table->id)->update(['storage_generation' => $was]);
                config(['database.default' => $name]);
                \DB::setDefaultConnection($name);
            }
        }
        \DB::purge('read_and_write');
    }

    /**
     * The transaction of a save ended in $work, and another one is open: the state of now is read.
     */
    protected function assertTheStateIsReadAgain(\Closure $work): void
    {
        if (!TableStorage::installed() || !in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL / MariaDB with the storage columns');
        }
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $was = TableStorage::fresh($table)->generation();
        try {
            StorageWriteGate::keepLocks(function () use ($table, $work) {
                \DB::transaction(function () use ($table, $work) {
                    StorageWriteGate::lock($table);
                    $work();
                    $this->assertTrue(\DB::connection()->getPdo()->inTransaction());
                    $now = $this->changedByAnother($table);
                    $storage = StorageWriteGate::lock($table);
                    $this->assertSame($now, isset($storage) ? $storage->generation() : null);
                });
            });
        } finally {
            \DB::table('custom_tables')->where('id', $table->id)->update(['storage_generation' => $was]);
        }
    }

    /**
     * Inside of another form: what was forgotten stays forgotten.
     */
    public function testWhatAnInnerSaveForgotIsNotKeptByTheOuterOne(): void
    {
        if (!TableStorage::installed()) {
            $this->markTestSkipped('without the storage columns');
        }
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $this->assertSame(2, $this->queries('storage_generation', function () use ($table) {
            StorageWriteGate::keepLocks(function () use ($table) {
                \DB::transaction(function () use ($table) {
                    StorageWriteGate::lock($table);
                    StorageWriteGate::keepLocks(function () {
                        StorageWriteGate::forgetLocks();
                    });
                    StorageWriteGate::lock($table);
                    StorageWriteGate::keepLocks(function () use ($table) {
                        StorageWriteGate::lock($table);
                    });
                    StorageWriteGate::lock($table);
                });
            });
        }));
    }

    /**
     * Show the rows of the child table in the form of the parent.
     *
     * @return \Closure puts the form back
     */
    protected function showTheRows(CustomTable $parent, CustomTable $child): \Closure
    {
        $form = $parent->getPriorityForm();
        $values = ['custom_form_id' => $form->id, 'form_block_type' => FormBlockType::ONE_TO_MANY, 'form_block_target_table_id' => $child->id];
        $block = CustomFormBlock::where($values)->first();
        $isNew = !isset($block);
        $block = $block ?? CustomFormBlock::create($values + ['form_block_view_name' => 'rows', 'available' => 1]);
        $was = $isNew ? null : \DB::table('custom_form_blocks')->where('id', $block->id)->value('available');
        \DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        $made = [];
        foreach (['text', 'integer'] as $order => $name) {
            $column = CustomColumn::getEloquent($name, $child);
            $this->assertNotNull($column);
            if (!CustomFormColumn::where('custom_form_block_id', $block->id)->where('form_column_target_id', $column->id)->exists()) {
                $made[] = CustomFormColumn::create(['custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN, 'form_column_target_id' => $column->id, 'row_no' => 1, 'column_no' => 1, 'width' => 4, 'order' => 100 + $order]);
            }
        }
        System::clearCache();
        System::clearRequestSession();
        return function () use ($block, $isNew, $was, $made): void {
            foreach ($made as $form_column) {
                $form_column->delete();
            }
            $isNew ? $block->delete() : \DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => $was]);
            System::clearCache();
            System::clearRequestSession();
        };
    }

    public function testTheRowsOfAFormAreReadOnceAndSavedWithTheirRevisions(): void
    {
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $relation = CustomRelation::getRelationByParentChild($parent, $child, RelationType::ONE_TO_MANY, true);
        $this->assertNotNull($relation);
        $record = $parent->getValueModel();
        $record->setValue(['text' => 'reads once', 'integer' => 1])->save();
        $this->made[] = $record;
        $rows = [];
        foreach (range(1, 5) as $number) {
            $row = $child->getValueModel();
            $row->parent_id = $record->id;
            $row->parent_type = $parent->table_name;
            $row->setValue(['text' => 'row ' . $number, 'integer' => $number])->save();
            $this->made[] = $row;
            $rows[$row->id] = $row;
        }
        $numbers = function () use ($rows, $child): array {
            return array_map(function ($row) use ($child) {
                return Revision::where('revisionable_type', $child->table_name)->where('revisionable_id', $row->id)->orderBy('id')->pluck('revision_no')->map(function ($number) {
                    return intval($number);
                })->all();
            }, $rows);
        };
        $before = $numbers();
        $available = $this->showTheRows($parent, $child);
        foreach ([10, 20] as $round => $add) {
            $input = [];
            foreach ($rows as $id => $row) {
                $input[$id] = ['id' => $id, 'value' => ['text' => 'row changed ' . $add, 'integer' => strval($add + $id)], '_remove_' => 0];
            }
            $locks = $this->queries('storage_generation', function () use ($parent, $record, $relation, $input) {
                $this->put(admin_url('data/' . $parent->table_name . '/' . $record->id), [
                    'value' => ['text' => 'reads once', 'integer' => '1'],
                    $relation->getRelationName() => $input,
                ])->assertStatus(302);
            });
            $this->assertLessThan(count($rows), $locks, 'not once for each row');
        }
        $available();
        foreach ($rows as $id => $row) {
            $saved = $child->getValueModel()->query()->find($id);
            $this->assertInstanceOf(CustomValue::class, $saved);
            $this->assertEquals(['row changed 20', 20 + $id], [$saved->getValue('text'), $saved->getValue('integer')]);
        }
        foreach ($numbers() as $id => $now) {
            $last = count($before[$id]) > 0 ? max($before[$id]) : 0;
            $this->assertSame(array_merge($before[$id], count($now) > count($before[$id]) ? range($last + 1, $last + count($now) - count($before[$id])) : []), $now, 'the numbers follow each other');
        }
    }
}
