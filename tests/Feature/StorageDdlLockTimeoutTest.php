<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\Storage\DdlLockTimeout;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A schema change of a converted table waits a short time for the metadata lock of its table, not for the server's
 * value (1 day to 1 year): while a long transaction holds the table, an ALTER that waits stops every query behind it
 * (measured on the staging RDS: 13 s for a transaction of 15 s). ISOLATED test database only; NOT transactional.
 * MySQL and MariaDB (a second connection holds the lock; SQL Server's LOCK_TIMEOUT is not tested here).
 */
class StorageDdlLockTimeoutTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    private const PROBE = 'hyb_ddl_probe';

    /** @var \PDO|null the connection that holds the metadata lock */
    private $holder = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!in_array(config('database.default'), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('the metadata lock is held through a second MySQL / MariaDB connection');
        }
        Schema::dropIfExists(self::PROBE);
        Schema::create(self::PROBE, function ($table) {
            $table->increments('id');
        });
        DB::table(self::PROBE)->insert(['id' => 1]);
    }

    protected function tearDown(): void
    {
        if ($this->holder !== null) {
            try {
                $this->holder->rollBack();
            } catch (\Throwable $e) {
            }
            $this->holder = null;
        }
        Schema::dropIfExists(self::PROBE);
        parent::tearDown();
    }

    /** Open a transaction on another connection that has read the probe table: it holds the table's metadata lock until it ends. */
    private function holdTheTable(): void
    {
        $c = config('database.connections.' . config('database.default'));
        $dsn = 'mysql:host=' . $c['host'] . ';port=' . $c['port'] . ';dbname=' . $c['database'];
        $this->holder = new \PDO($dsn, $c['username'], $c['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->holder->beginTransaction();
        $statement = $this->holder->query('SELECT * FROM `' . self::PROBE . '`');
        $this->assertNotFalse($statement);
        $statement->fetchAll();
    }

    private function addColumn(string $name): void
    {
        Schema::table(self::PROBE, function ($table) use ($name) {
            $table->string($name, 20)->nullable();
        });
    }

    private function sessionLockWait(): int
    {
        return intval(DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v);
    }

    public function testAnAlterThatWaitsForTheLockEndsAtTheShortTimeoutAndIsRefused(): void
    {
        config(['exment.storage_ddl_lock_wait_seconds' => 1, 'exment.storage_ddl_lock_attempts' => 2]);
        $before = $this->sessionLockWait();
        $this->holdTheTable();

        $start = microtime(true);
        try {
            DdlLockTimeout::run(function () {
                $this->addColumn('late');
            });
            $this->fail('the table is held: the change must be refused');
        } catch (QueryException $ex) {
            $this->assertTrue(DdlLockTimeout::isLockWait($ex), 'a lock wait that ended (1205), not another error: ' . $ex->getMessage());
        }
        $elapsed = microtime(true) - $start;

        // two tries of 1 s and a pause of 1 s between them; the server's own wait is a day or a year
        $this->assertGreaterThan(2.0, $elapsed, 'it tried twice');
        $this->assertLessThan(10.0, $elapsed, 'it did not wait for the server\'s lock wait');
        $this->assertSame($before, $this->sessionLockWait(), 'the session\'s lock wait is put back');
        $this->assertFalse(Schema::hasColumn(self::PROBE, 'late'));
    }

    public function testTheChangeRunsAtOnceWhenNothingHoldsTheTable(): void
    {
        config(['exment.storage_ddl_lock_wait_seconds' => 1, 'exment.storage_ddl_lock_attempts' => 2]);
        $before = $this->sessionLockWait();

        $start = microtime(true);
        DdlLockTimeout::run(function () {
            $this->addColumn('quick');
        });

        $this->assertLessThan(2.0, microtime(true) - $start);
        $this->assertTrue(Schema::hasColumn(self::PROBE, 'quick'));
        $this->assertSame($before, $this->sessionLockWait());
    }

    /** The defaults: short tries (1 s), more of them (8), a fixed pause (1 s) - about 15 s in all. */
    public function testTheDefaultsAreShortTriesWithAFixedPause(): void
    {
        $this->assertSame(1, intval(config('exment.storage_ddl_lock_wait_seconds')));
        $this->assertSame(8, intval(config('exment.storage_ddl_lock_attempts')));
        $this->assertSame(1000, intval(config('exment.storage_ddl_lock_pause_ms')));

        config(['exment.storage_ddl_lock_wait_seconds' => 1, 'exment.storage_ddl_lock_attempts' => 4, 'exment.storage_ddl_lock_pause_ms' => 500]);
        $this->holdTheTable();
        $at = [];
        $waits = [];
        try {
            DdlLockTimeout::run(function () use (&$at, &$waits) {
                $at[] = microtime(true);
                $waits[] = $this->sessionLockWait();
                $this->addColumn('never');
            });
            $this->fail('the table is held: the change must be refused');
        } catch (QueryException $ex) {
            $this->assertTrue(DdlLockTimeout::isLockWait($ex));
        }
        $this->assertCount(4, $at, 'every try ran');
        $this->assertSame([1, 1, 1, 1], $waits, 'each try waits 1 s for the lock');
        for ($i = 1; $i < count($at); $i++) {
            // 1 s wait + 0.5 s pause: the pause does not grow
            $this->assertLessThan(2.5, $at[$i] - $at[$i - 1], "gap before try " . ($i + 1));
        }
    }

    /**
     * What the other users feel: a read of the table queued behind a waiting ALTER waits only as long as the ALTER's
     * lock wait (1 s), not the holder's transaction. The ALTER runs on a second connection (mysqli, asynchronous).
     */
    public function testAReadBehindAWaitingAlterWaitsOnlyAsLongAsItsTry(): void
    {
        if (!function_exists('mysqli_connect') || !defined('MYSQLI_ASYNC')) {
            $this->markTestSkipped('mysqli is needed to run the ALTER asynchronously');
        }
        $this->holdTheTable();
        $c = config('database.connections.' . config('database.default'));
        $alter = mysqli_connect($c['host'], $c['username'], $c['password'], $c['database'], intval($c['port']));
        if (!($alter instanceof \mysqli)) {
            $this->fail('no second connection');
        }
        mysqli_query($alter, 'SET SESSION lock_wait_timeout = 1');
        mysqli_query($alter, 'ALTER TABLE `' . self::PROBE . '` ADD COLUMN `behind` VARCHAR(20) NULL', MYSQLI_ASYNC);
        usleep(200000); // the ALTER is waiting for the lock now

        $start = microtime(true);
        DB::table(self::PROBE)->count();
        $waited = microtime(true) - $start;

        $links = $errors = $rejects = [$alter];
        mysqli_poll($links, $errors, $rejects, 5);
        @mysqli_reap_async_query($alter);
        mysqli_close($alter);
        $this->assertLessThan(2.0, $waited, 'the read waited behind the ALTER for at most its 1 s try');
        $this->assertFalse(Schema::hasColumn(self::PROBE, 'behind'));
    }

    public function testAnotherTryRunsWhenTheHolderEndsBetweenTheTries(): void
    {
        config(['exment.storage_ddl_lock_wait_seconds' => 1, 'exment.storage_ddl_lock_attempts' => 3]);
        $this->holdTheTable();

        $tries = 0;
        DdlLockTimeout::run(function () use (&$tries) {
            $tries++;
            if ($tries === 2) {
                // the long transaction ends while the change waits for its second try
                $this->holder->rollBack();
                $this->holder = null;
            }
            $this->addColumn('second');
        });

        $this->assertGreaterThanOrEqual(2, $tries);
        $this->assertTrue(Schema::hasColumn(self::PROBE, 'second'), 'the change ran on a later try');
    }

    public function testAnErrorThatIsNotALockWaitIsNotRetried(): void
    {
        config(['exment.storage_ddl_lock_wait_seconds' => 1, 'exment.storage_ddl_lock_attempts' => 3]);
        $tries = 0;
        try {
            DdlLockTimeout::run(function () use (&$tries) {
                $tries++;
                $this->addColumn('id'); // duplicate column
            });
            $this->fail('a duplicate column is an error');
        } catch (QueryException $ex) {
            $this->assertFalse(DdlLockTimeout::isLockWait($ex));
        }
        $this->assertSame(1, $tries);
    }

    public function testZeroLeavesTheServersValue(): void
    {
        config(['exment.storage_ddl_lock_wait_seconds' => 0, 'exment.storage_ddl_lock_attempts' => 1]);
        $before = $this->sessionLockWait();
        $seen = null;
        DdlLockTimeout::run(function () use (&$seen) {
            $seen = $this->sessionLockWait();
        });
        $this->assertSame($before, $seen);
    }
}
