<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Exceptions\TransactionRolledBackException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\Support\RealDeadlock;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A deadlock rolls back the whole transaction. Caught inside of it, the transaction ended with success and what was written
 * before the deadlock was gone. ISOLATED test database only (real deadlocks: another process, rows really committed).
 */
class SwallowedRollbackTest extends ApiTestBase
{
    use RealDeadlock;

    private const TABLE = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->rememberDatabase();
        DB::table('plugins')->update(['active_flg' => 0]);
        // as on a site where the conversion can be used: every save is a transaction of its own
        $this->app->instance(\Exceedone\Exment\Services\Storage\ConversionAvailability::class, new \Exceedone\Exment\Services\Storage\EnabledConversion());
        $this->makeDeadlockTable();
    }

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->dropDeadlockTable();
        } finally {
            $this->restoreDatabase();
            parent::tearDown();
        }
    }

    private function onlyOnMySql(): void
    {
        if (DB::getDriverName() === 'sqlsrv') {
            $this->markTestSkipped('MySQL / MariaDB');
        }
    }

    private function make(string $text): int
    {
        $record = CustomTable::getEloquent(self::TABLE)->getValueModel();
        $record->setValue(['text' => $text]);
        $record->saved_notify(false);
        $record->save();
        return intval($record->id);
    }

    private function stored(string $text): int
    {
        $table = CustomTable::getEloquent(self::TABLE);
        return $table->getValueModel()->newQuery()->withoutGlobalScopes()->orderByDesc('id')->limit(20)->get()->filter(fn ($r) => $r->getValue('text') === $text)->count();
    }

    /** @return array{0: string, 1: \Throwable|null} what the caller is told */
    private function told(\Closure $work): array
    {
        try {
            $work();
            return ['success', null];
        } catch (\Throwable $e) {
            return [get_class($e), $e];
        }
    }

    private function swallowed(): void
    {
        try {
            $this->deadlock();
            $this->fail('no deadlock');
        } catch (\PDOException $e) {
            $this->assertStringContainsString(DB::getDriverName() === 'sqlsrv' ? 'Conversion failed' : 'Deadlock', $e->getMessage());
        }
    }

    /** The connection ends in the open transaction, and the error of it is caught. */
    private function loseTheConnection(): void
    {
        $id = intval(DB::selectOne('select connection_id() as id')->id);
        config(['database.connections.zz_killer' => config('database.connections.' . config('database.default'))]);
        DB::connection('zz_killer')->statement('kill ' . $id);
        DB::purge('zz_killer');
        usleep(200000);
        try {
            DB::table(self::$deadlockTable)->where('id', 1)->update(['n' => 1]);
            $this->fail('the connection is there');
        } catch (\PDOException $e) {
        }
    }

    public function testADeadlockCaughtInAListenerOfTheSavedEvent(): void
    {
        $k = uniqid('ev');
        $class = getModelName(CustomTable::getEloquent(self::TABLE));
        $once = false;
        $class::saved(function ($record) use ($k, &$once) {
            if (!$once && $record->getValue('text') === $k . 'b') {
                $once = true;
                $this->swallowed();
            }
        });
        // a form: a record, a row under it, another row
        [$told] = $this->told(fn () => DB::transaction(function () use ($k) {
            foreach (['a', 'b', 'c'] as $row) {
                $this->make($k . $row);
            }
        }));
        $left = [$this->stored($k . 'a'), $this->stored($k . 'b'), $this->stored($k . 'c')];
        $this->assertTrue($once);
        $this->assertSame([TransactionRolledBackException::class, [0, 0, 0]], [$told, $left]);
        $this->assertSame(0, DB::transactionLevel());
        $this->make($k . 'd');
        $this->assertSame(1, $this->stored($k . 'd'), 'the connection goes on');
    }

    public function testOneRecordSavedByItself(): void
    {
        $k = uniqid('one');
        $class = getModelName(CustomTable::getEloquent(self::TABLE));
        $class::created(function ($record) use ($k) {
            if ($record->getValue('text') === $k) {
                $this->swallowed();
            }
        });
        [$told] = $this->told(fn () => $this->make($k));
        $stored = $this->stored($k);
        // told "saved" and stored, or told an error and not stored
        $this->assertSame($told === 'success' ? 1 : 0, $stored, $told);
    }

    public function testNestedLevels(): void
    {
        $k = uniqid('ne');
        [$told] = $this->told(fn () => DB::transaction(function () use ($k) {
            $this->make($k . 'a');
            try {
                DB::transaction(fn () => $this->deadlock());
            } catch (\Throwable $e) {
            }
            $this->make($k . 'c');
        }));
        $this->assertSame([TransactionRolledBackException::class, 0, 0, 0], [$told, $this->stored($k . 'a'), $this->stored($k . 'c'), DB::transactionLevel()]);
    }

    public function testBeginAndCommitByHand(): void
    {
        $k = uniqid('ha');
        DB::beginTransaction();
        $this->make($k . 'a');
        $this->swallowed();
        [$told] = $this->told(function () use ($k) {
            $this->make($k . 'c');
            DB::commit();
        });
        DB::rollBack();
        $this->assertSame([TransactionRolledBackException::class, 0, 0, 0], [$told, $this->stored($k . 'a'), $this->stored($k . 'c'), DB::transactionLevel()]);
    }

    public function testATransactionWithAttemptsIsTriedAgain(): void
    {
        $this->onlyOnMySql();
        $k = uniqid('at');
        $try = 0;
        [$told] = $this->told(function () use ($k, &$try) {
            DB::transaction(function () use ($k, &$try) {
                $try++;
                $this->make($k . 'a');
                if ($try === 1) {
                    $this->swallowed();
                }
                $this->make($k . 'c');
            }, 3);
        });
        $this->assertSame(['success', 2, 1, 1], [$told, $try, $this->stored($k . 'a'), $this->stored($k . 'c')]);
    }

    public function testJobsAfterTheCommitDoNotRun(): void
    {
        $ran = 0;
        $work = function (bool $deadlock) use (&$ran) {
            DB::transaction(function () use (&$ran, $deadlock) {
                DB::afterCommit(function () use (&$ran) {
                    $ran++;
                });
                if ($deadlock) {
                    $this->swallowed();
                    $this->make(uniqid('jo'));
                }
            });
        };
        $committed = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, function () use (&$committed) {
            $committed++;
        });
        $this->told(fn () => $work(true));
        $this->assertSame([0, 0], [$ran, $committed], 'nothing was committed');
        $work(false);
        $this->assertSame([1, 1], [$ran, $committed], 'a commit still runs them');
    }

    /** What stays a success: an error of the statement only, and the commit of an ALTER TABLE. */
    public function testWhatIsNoRollbackOfTheWholeTransaction(): void
    {
        $k = uniqid('ok');
        $errors = [
            'a unique key' => fn () => DB::table(self::$deadlockTable)->insert(['id' => 1000, 'n' => 0, 'u' => 1]),
            'no such column' => fn () => DB::select('select no_such from ' . self::$deadlockTable),
            'a failed alter table' => fn () => DB::statement('alter table ' . self::$deadlockTable . ' drop column no_such'),
        ];
        foreach (array_keys($errors) as $i => $name) {
            [$told] = $this->told(fn () => DB::transaction(function () use ($k, $i, $errors, $name) {
                $this->make($k . $i . 'a');
                try {
                    $errors[$name]();
                    $this->fail('no error: ' . $name);
                } catch (\PDOException $e) {
                }
                $this->make($k . $i . 'c');
            }));
            // SQL Server rolls back everything at this one too
            $gone = $name === 'a failed alter table' && DB::getDriverName() === 'sqlsrv';
            $this->assertSame($gone ? [TransactionRolledBackException::class, 0, 0] : ['success', 1, 1], [$told, $this->stored($k . $i . 'a'), $this->stored($k . $i . 'c')], $name);
        }
        [$told] = $this->told(fn () => DB::transaction(function () use ($k) {
            $this->make($k . 'da');
            DB::statement('alter table ' . self::$deadlockTable . ' add more int null');
            $this->make($k . 'dc');
        }));
        $this->assertSame(['success', 1, 1], [$told, $this->stored($k . 'da'), $this->stored($k . 'dc')], 'an alter table');
    }

    /** A lock wait timeout ends the statement only (innodb_rollback_on_timeout off, the default). */
    public function testALockWaitTimeout(): void
    {
        $this->onlyOnMySql();
        $k = uniqid('wt');
        config(['database.connections.zz_other' => config('database.connections.' . config('database.default'))]);
        $other = DB::connection('zz_other');
        $other->beginTransaction();
        $other->table(self::$deadlockTable)->where('id', 9)->update(['n' => 1]);
        DB::statement('set innodb_lock_wait_timeout = 1');
        [$told] = $this->told(fn () => DB::transaction(function () use ($k) {
            $this->make($k . 'a');
            try {
                DB::table(self::$deadlockTable)->where('id', 9)->update(['n' => 2]);
                $this->fail('no timeout');
            } catch (\PDOException $e) {
                $this->assertStringContainsString('Lock wait timeout', $e->getMessage());
            }
            $this->make($k . 'c');
        }));
        $other->rollBack();
        DB::purge('zz_other');
        $this->assertSame(['success', 1, 1], [$told, $this->stored($k . 'a'), $this->stored($k . 'c')]);
    }

    /** Begun by hand and rolled back by nobody: the next answer, and the next job, write again. */
    public function testATransactionNobodyEnds(): void
    {
        $handler = app(\Illuminate\Contracts\Debug\ExceptionHandler::class);
        foreach (['page', 'job', 'commit'] as $way) {
            $k = uniqid('nb');
            DB::beginTransaction();
            $this->make($k . 'a');
            $this->swallowed();
            if ($way === 'page') {
                $handler->render(request(), new \RuntimeException('an error of the page'));
            } elseif ($way === 'job') {
                /** @phpstan-ignore argument.type, argument.type (stand-ins) */
                $job = new \Illuminate\Queue\Jobs\DatabaseJob(app(), \Mockery::mock(\Illuminate\Queue\DatabaseQueue::class), (object)['id' => 1, 'attempts' => 1, 'payload' => '{}', 'queue' => 'q'], 'database', 'q');
                event(new \Illuminate\Queue\Events\JobProcessing('database', $job));
            } else {
                [$told] = $this->told(fn () => DB::commit());
                $this->assertSame(TransactionRolledBackException::class, $told);
            }
            $this->assertSame(0, DB::transactionLevel(), $way);
            $this->make($k . 'd');
            $this->assertSame([0, 1], [$this->stored($k . 'a'), $this->stored($k . 'd')], $way);
        }
    }

    /** With the connection lost, the ROLLBACK fails too: there is a page all the same, and the next request writes. */
    public function testThePageOfAnErrorWithTheConnectionLost(): void
    {
        $this->onlyOnMySql();
        $k = uniqid('pl');
        DB::beginTransaction();
        $this->make($k . 'a');
        $this->loseTheConnection();
        $response = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render(request(), new \RuntimeException('an error of the page'));
        $this->assertNotSame('', strval($response->getContent()));
        $this->assertSame(0, DB::transactionLevel());
        $this->make($k . 'd');
        $this->assertSame([0, 1], [$this->stored($k . 'a'), $this->stored($k . 'd')]);
    }

    /** @return array<string, array{0: string}> */
    public static function deaths(): array
    {
        return ['a deadlock' => ['deadlock'], 'a lost connection' => ['lost']];
    }

    /** A queue in the database: fetching the next job is a transaction too, so the one left over ends before it (Looping). */
    #[\PHPUnit\Framework\Attributes\DataProvider('deaths')]
    public function testAWorkerOfTheDatabaseQueueGoesOn(string $death): void
    {
        if ($death === 'lost') {
            $this->onlyOnMySql();
        }
        $made = !\Illuminate\Support\Facades\Schema::hasTable('jobs');
        if ($made) {
            \Illuminate\Support\Facades\Schema::create('jobs', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'jobs', 'queue.connections.database.connection' => null]);
        $k = uniqid('wk');
        SwallowedRollbackTestJob::$works = [
            'dies' => function () use ($k, $death) {
                DB::beginTransaction();
                $this->make($k . 'a');
                $death === 'lost' ? $this->loseTheConnection() : $this->swallowed();
            },
            'next' => fn () => $this->make($k . 'b'),
        ];
        try {
            foreach (['dies', 'next'] as $name) {
                app(\Illuminate\Contracts\Queue\Factory::class)->connection('database')->push(new SwallowedRollbackTestJob($name), '', $k);
            }
            // one process, as a worker of a site
            \Illuminate\Support\Facades\Artisan::call('queue:work', ['connection' => 'database', '--queue' => $k, '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
            $this->assertSame([0, 1, 0], [$this->stored($k . 'a'), $this->stored($k . 'b'), DB::transactionLevel()]);
        } finally {
            SwallowedRollbackTestJob::$works = [];
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $made ? \Illuminate\Support\Facades\Schema::drop('jobs') : DB::table('jobs')->where('queue', $k)->delete();
        }
    }

    /** @return array<string, array{0: string, 1: int}> how the outer transaction is begun, and the rounds of the loop in it */
    public static function loops(): array
    {
        return ['a closure, 2 rounds' => ['closure', 2], 'a closure, 3 rounds' => ['closure', 3], 'with attempts' => ['attempts', 3], 'by hand' => ['hand', 3]];
    }

    /**
     * Begun by hand inside of the "try", in a loop: were the second begin an exception, the rollBack() of the "catch" would end
     * the outer transaction, the third round would be saved by itself, and the outer one would end with success.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('loops')]
    public function testALoopThatBeginsInsideOfItsTry(string $outer, int $rounds): void
    {
        $k = uniqid('lp');
        $deadlock = true;
        $work = function () use ($k, $rounds, &$deadlock) {
            $this->make($k . 'a');
            for ($i = 1; $i <= $rounds; $i++) {
                try {
                    DB::beginTransaction();
                    if ($i === 1 && $deadlock) {
                        $deadlock = false;
                        $this->deadlock();
                    }
                    $this->make($k . $i);
                    DB::commit();
                } catch (\Throwable $e) {
                    DB::rollBack();
                }
            }
        };
        $run = function () use ($outer, $work) {
            if ($outer !== 'hand') {
                DB::transaction($work, $outer === 'attempts' ? 2 : 1);
                return;
            }
            DB::beginTransaction();
            $work();
            DB::commit();
        };
        $stored = fn () => array_map(fn ($n) => $this->stored($k . $n), array_merge(['a'], range(1, $rounds)));
        [$told] = $this->told($run);
        if ($outer === 'attempts' && DB::getDriverName() !== 'sqlsrv') {
            $this->assertSame(['success', [1, 1, 1, 1]], [$told, $stored()], 'tried again: each once');
            return;
        }
        $this->assertSame([TransactionRolledBackException::class, array_fill(0, $rounds + 1, 0), 0], [$told, $stored(), DB::transactionLevel()]);
        [$told] = $this->told($run);
        $this->assertSame(['success', array_fill(0, $rounds + 1, 1)], [$told, $stored()], 'again: each once');
    }

    /** What is rolled back on purpose and goes on is right, and stays a success. */
    public function testRolledBackOnPurpose(): void
    {
        $k = uniqid('op');
        // a round that fails, by hand and by a closure: only its own level
        foreach (['hand', 'closure'] as $way) {
            [$told] = $this->told(fn () => DB::transaction(function () use ($k, $way) {
                $this->make($k . $way . 'a');
                foreach ([1, 2, 3] as $i) {
                    $round = function () use ($k, $way, $i) {
                        $this->make($k . $way . $i);
                        if ($i === 1) {
                            throw new \RuntimeException('not this one');
                        }
                    };
                    try {
                        if ($way === 'closure') {
                            DB::transaction($round);
                            continue;
                        }
                        DB::beginTransaction();
                        $round();
                        DB::commit();
                    } catch (\RuntimeException $e) {
                        $way === 'hand' ? DB::rollBack() : null;
                    }
                }
            }));
            $this->assertSame(['success', 1, 0, 1, 1], [$told, $this->stored($k . $way . 'a'), $this->stored($k . $way . 1), $this->stored($k . $way . 2), $this->stored($k . $way . 3)], $way);
        }
        // everything given up by its own code, and done once more: also after a deadlock
        foreach (['no deadlock' => false, 'a deadlock' => true] as $name => $deadlock) {
            [$told] = $this->told(fn () => DB::transaction(function () use ($k, $deadlock) {
                $this->make($k . 'x');
                if ($deadlock) {
                    $this->swallowed();
                }
                DB::rollBack();
                DB::beginTransaction();
                $this->make($k . 'y' . intval($deadlock));
            }));
            $this->assertSame(['success', 0, 1, 0], [$told, $this->stored($k . 'x'), $this->stored($k . 'y' . intval($deadlock)), DB::transactionLevel()], $name);
        }
    }

    /** A statement that begins with a comment (a hint, the name of its plugin) is one that reads or writes rows, too. */
    public function testADeadlockOfAStatementThatBeginsWithAComment(): void
    {
        foreach (['/* a plugin */ ', "-- a plugin\n", "# a plugin; select\n", '/* ' . str_repeat('long ', 60) . "*/\n"] as $n => $comment) {
            if (DB::getDriverName() === 'sqlsrv' && $comment[0] === '#') {
                continue;
            }
            $k = uniqid('cm');
            [$told] = $this->told(fn () => DB::transaction(function () use ($k, $comment) {
                $this->make($k . 'a');
                try {
                    $this->deadlock($comment);
                } catch (\PDOException $e) {
                }
            }));
            $this->assertSame([TransactionRolledBackException::class, 0], [$told, $this->stored($k . 'a')], "comment $n");
        }
    }

    /** A transaction somebody left open that the database did not roll back is left as it is, as before. */
    public function testAnOpenTransactionIsLeftOpen(): void
    {
        DB::beginTransaction();
        $this->make(uniqid('op'));
        app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render(request(), new \RuntimeException('an error of the page'));
        $this->assertSame(1, DB::transactionLevel());
    }

    /** After an ALTER TABLE the transaction is over for the database: an error after it is as before. */
    public function testAnErrorAfterAnAlterTable(): void
    {
        $k = uniqid('al');
        [$told] = $this->told(function () use ($k) {
            DB::transaction(function () use ($k) {
                $this->make($k . 'a');
                DB::statement('alter table ' . self::$deadlockTable . ' add more int null');
                $this->make($k . 'b');
                try {
                    DB::table(self::$deadlockTable)->insert(['id' => 1, 'n' => 0]);
                } catch (\PDOException $e) {
                }
                $this->make($k . 'c');
            });
        });
        $this->assertSame(['success', 1, 1, 1], [$told, $this->stored($k . 'a'), $this->stored($k . 'b'), $this->stored($k . 'c')]);
    }

    /** @return array<string, array{0: bool}> */
    public static function deadlockOrNot(): array
    {
        return ['a deadlock' => [true], 'another failure' => [false]];
    }

    private function fails(bool $deadlock): void
    {
        $deadlock ? $this->deadlock() : throw new \RuntimeException('cannot be sent');
    }

    /** An automation that runs in the save: its failure does not stop the save, a transaction rolled back does. */
    #[\PHPUnit\Framework\Attributes\DataProvider('deadlockOrNot')]
    public function testAnAutomation(bool $deadlock): void
    {
        if (!class_exists(\Exceedone\Exment\Model\AutomationFlow::class)) {
            $this->markTestSkipped('no automations');
        }
        $before = \Exceedone\Exment\Services\Features::settings();
        $reset = function (array $settings) {
            \Exceedone\Exment\Model\System::features($settings);
            \Exceedone\Exment\Model\System::clearRequestSession();
            \Exceedone\Exment\Services\Features::reset();
            \Exceedone\Exment\Services\Automation\RunLimits::reset();
            \Exceedone\Exment\Services\Automation\Triggers::reset();
        };
        $reset([\Exceedone\Exment\Services\Automation\Automations::FEATURE => ['enabled' => true, 'role_groups' => null, 'menu' => true]] + $before);
        $on = \Exceedone\Exment\Model\AutomationFlow::query()->where('enabled', true)->pluck('id')->all();
        \Exceedone\Exment\Model\AutomationFlow::query()->update(['enabled' => false]);
        $flow = new \Exceedone\Exment\Model\AutomationFlow(['enabled' => true, 'created_user_id' => intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN)]);
        $this->assertSame([], $flow->setFlow(['name' => uniqid('flow'), 'trigger' => ['type' => 'record_saved', 'table' => self::TABLE, 'events' => ['created']],
            'actions' => array_map(fn ($text) => ['type' => 'update_value', 'target' => 'trigger', 'values' => ['index_text' => $text], 'on_error' => 'continue'], ['Marked', 'Marked again'])]));
        $flow->save();
        $k = uniqid('au');
        $tried = 0;
        getModelName(CustomTable::getEloquent(self::TABLE))::updating(function ($record) use ($k, $deadlock, &$tried) {
            if ($record->getValue('text') === $k && ++$tried === 1) {
                $this->fails($deadlock);
            }
        });
        try {
            [$told] = $this->told(fn () => $this->make($k));
            // goes on after an error, but not in a transaction that is gone (a webhook of the next action would be sent for nothing)
            $this->assertSame([$deadlock ? TransactionRolledBackException::class : 'success', $deadlock ? 0 : 1, $deadlock ? 1 : 2], [$told, $this->stored($k), $tried]);
            // saved again: once
            \Exceedone\Exment\Services\Automation\RunLimits::reset();
            $this->make($k);
            $this->assertSame($deadlock ? 1 : 2, $this->stored($k));
        } finally {
            $flow->delete();
            \Exceedone\Exment\Model\AutomationFlow::query()->whereIn('id', $on)->update(['enabled' => true]);
            $reset($before);
        }
    }

    /** "Go on after an error": not in a transaction that is gone, or a webhook would tell of a record that is not there. */
    #[\PHPUnit\Framework\Attributes\DataProvider('deadlockOrNot')]
    public function testTheNextActionOfAnAutomation(bool $deadlock): void
    {
        $k = uniqid('ne');
        $sent = 0;
        \Exceedone\Exment\Services\Automation\RunLimits::reset();
        \Exceedone\Exment\Services\Automation\WebhookSender::$transport = function () use (&$sent) {
            $sent++;
            return ['ok' => true, 'status' => 200, 'error' => ''];
        };
        getModelName(CustomTable::getEloquent(self::TABLE))::updating(function ($record) use ($k, $deadlock) {
            if ($record->getValue('text') === $k) {
                $this->fails($deadlock);
            }
        });
        $flow = [
            'name' => 'next', 'trigger' => ['type' => 'button', 'table' => self::TABLE, 'label' => 'x'],
            'actions' => [
                ['type' => 'update_value', 'target' => 'trigger', 'values' => ['index_text' => 'Marked'], 'on_error' => 'continue'],
                ['type' => 'webhook', 'target' => 'hook', 'body' => ['text' => '${id}']],
            ],
        ];
        try {
            [$told] = $this->told(fn () => DB::transaction(function () use ($k, $flow) {
                $record = CustomTable::getEloquent(self::TABLE)->getValueModel($this->make($k));
                \Exceedone\Exment\Services\Automation\FlowRunner::run($flow, 'next', TestDefine::TESTDATA_USER_LOGINID_ADMIN, new \Exceedone\Exment\Services\Automation\RunContext($record, 'button'), ['hook' => ['url' => 'https://93.184.216.34/hook']]);
            }));
        } finally {
            \Exceedone\Exment\Services\Automation\WebhookSender::$transport = null;
            \Exceedone\Exment\Services\Automation\RunLimits::reset();
        }
        $this->assertSame([$deadlock ? TransactionRolledBackException::class : 'success', $deadlock ? 0 : 1, $deadlock ? 0 : 1], [$told, $this->stored($k), $sent]);
    }

    /** The bell of a person named in a comment. */
    #[\PHPUnit\Framework\Attributes\DataProvider('deadlockOrNot')]
    public function testAMentionInAComment(bool $deadlock): void
    {
        $record = CustomTable::getEloquent(self::TABLE)->getValueModel(1) ?? CustomTable::getEloquent(self::TABLE)->getValueModel($this->make(uniqid('me')));
        $tried = 0;
        \Exceedone\Exment\Model\NotifyNavbar::creating(function () use ($deadlock, &$tried) {
            if (++$tried === 1) {
                $this->fails($deadlock);
            }
        });
        $text = '@user1 ' . uniqid('mention');
        $count = fn () => DB::table(getDBTableName(CustomTable::getEloquent('comment')))->orderByDesc('id')->limit(10)->pluck('value')->filter(fn ($v) => str_contains(strval($v), substr($text, 7)))->count();
        [$told] = $this->told(fn () => $record->addComment($text));
        $this->assertSame([$deadlock ? TransactionRolledBackException::class : 'success', $deadlock ? 0 : 1], [$told, $count()]);
        $this->assertGreaterThan(0, $tried);
        $record->addComment($text);
        $this->assertSame($deadlock ? 1 : 2, $count());
    }

    /** An ordinary exception of an inner level after the deadlock: the savepoints are gone, and yet every level ends. */
    public function testAnExceptionInAnInnerLevelAfterTheDeadlock(): void
    {
        $k = uniqid('in');
        [$told] = $this->told(fn () => DB::transaction(function () use ($k) {
            $this->make($k . 'a');
            DB::transaction(function () {
                $this->swallowed();
                throw new \RuntimeException('of the inner level');
            });
        }));
        $this->assertSame([\RuntimeException::class, 0, 0], [$told, DB::transactionLevel(), $this->stored($k . 'a')]);
        $this->make($k . 'd');
        $this->assertSame(1, $this->stored($k . 'd'));
    }

    /** An inner level is not begun, nor tried again, in a transaction that is gone. */
    public function testAnInnerLevelIsNotTriedAgain(): void
    {
        $inner = 0;
        $run = function (bool $before) use (&$inner) {
            DB::transaction(function () use (&$inner, $before) {
                if ($before) {
                    $this->swallowed();
                }
                DB::transaction(function () use (&$inner, $before) {
                    $inner++;
                    $before ?: $this->swallowed();
                }, 3);
            });
        };
        [$told] = $this->told(fn () => $run(true));
        $this->assertSame([TransactionRolledBackException::class, 0, 0], [$told, $inner, DB::transactionLevel()]);
        [$told] = $this->told(fn () => $run(false));
        $this->assertSame([TransactionRolledBackException::class, 1, 0], [$told, $inner, DB::transactionLevel()]);
    }

    /** What the user reads has no SQL; the error itself is the previous exception; reading goes on until the end. */
    public function testTheMessage(): void
    {
        $k = uniqid('ms');
        $read = null;
        [, $e] = $this->told(fn () => DB::transaction(function () use ($k, &$read) {
            $this->make($k);
            $this->swallowed();
            $read = DB::table(self::$deadlockTable)->where('id', 3)->value('n');
            $this->make($k . 'c');
        }));
        $this->assertInstanceOf(TransactionRolledBackException::class, $e);
        $this->assertSame(exmtrans('error.transaction_rolled_back'), $e->getMessage());
        $this->assertNotSame('exment::exment.error.transaction_rolled_back', $e->getMessage());
        $this->assertSame(DB::getDriverName() === 'sqlsrv' ? 245 : 1213, $e->getPrevious()->errorInfo[1] ?? null);
    }

    /** The connection is lost in the transaction: an error, and the next transaction has a new connection, as before. */
    public function testALostConnection(): void
    {
        $this->onlyOnMySql();
        $k = uniqid('lo');
        [$told] = $this->told(fn () => DB::transaction(function () use ($k) {
            $this->make($k . 'a');
            $this->loseTheConnection();
        }));
        $this->assertNotSame('success', $told);
        $this->assertSame([0, 0], [DB::transactionLevel(), $this->stored($k . 'a')]);
        DB::transaction(fn () => $this->make($k . 'd'));
        $this->assertSame(1, $this->stored($k . 'd'));
    }

    /** Each way of the query builder and of the connection to write: refused, or it would be stored by itself. */
    public function testEveryWayToWriteIsRefused(): void
    {
        $t = self::$deadlockTable;
        $row = fn (int $id) => ['id' => $id, 'n' => 7, 'u' => $id];
        $ways = [
            'insert' => fn () => DB::table($t)->insert($row(2001)),
            'insertGetId' => fn () => DB::table($t)->insertGetId($row(2002)),
            'insertOrIgnore' => fn () => DB::table($t)->insertOrIgnore($row(2003)),
            'insertUsing' => fn () => DB::table($t)->insertUsing(['id', 'n', 'u'], DB::table($t)->selectRaw('id + 3000, 7, id + 3000')->where('id', 4)),
            'upsert' => fn () => DB::table($t)->upsert([$row(2004)], ['id'], ['n']),
            'updateOrInsert' => fn () => DB::table($t)->updateOrInsert(['id' => 2005], ['n' => 7, 'u' => 2005]),
            'update' => fn () => DB::table($t)->where('id', 5)->update(['n' => 7]),
            'increment' => fn () => DB::table($t)->where('id', 5)->increment('n', 7),
            'delete' => fn () => DB::table($t)->where('id', 6)->delete(),
            'truncate' => fn () => DB::table($t)->truncate(),
            'statement' => fn () => DB::statement("insert into $t values (2006, 7, 2006)"),
            /** @phpstan-ignore argument.type (the name of the table) */
            'unprepared' => fn () => DB::unprepared("insert into $t values (2007, 7, 2007)"),
            // insertOrIgnoreReturning() of Laravel 13, an id over ODBC
            'select that writes' => fn () => DB::selectFromWriteConnection("insert into $t values (2008, 7, 2008)"),
            'a record' => fn () => $this->make('refused'),
        ];
        if (DB::getDriverName() === 'sqlsrv') {
            unset($ways['insertOrIgnore']); // Laravel has none there
        }
        $told = [];
        [$all] = $this->told(function () use ($ways, &$told) {
            DB::transaction(function () use ($ways, &$told) {
                $this->swallowed();
                foreach ($ways as $name => $way) {
                    [$told[$name]] = $this->told($way);
                }
            });
        });
        $this->assertSame(array_fill_keys(array_keys($ways), TransactionRolledBackException::class), $told);
        $this->assertSame([TransactionRolledBackException::class, 300, 0], [$all, DB::table($t)->count(), DB::table($t)->where('n', 7)->count()]);
    }
}

class SwallowedRollbackTestJob implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Queue\InteractsWithQueue;

    /** @var array<string, \Closure> */
    public static $works = [];

    public function __construct(private string $name)
    {
    }

    public function handle(): void
    {
        (self::$works[$this->name])();
    }
}
