<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Database\ConnectTimeout;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;

/**
 * The short connect timeout of the database check (exment.db_connect_timeout): only the connection
 * that checks gets PDO::ATTR_TIMEOUT, the connection the site works with keeps its options, and 0
 * keeps the behaviour before. A host that drops the packets is not simulated: the options the
 * connection is made with are read, and a port nothing listens on stands for "cannot be reached".
 */
class DbConnectTimeoutTest extends UnitTestBase
{
    private const NAME = 'exment_connect_timeout_test';

    /** @var mixed */
    private $keptSeconds;

    /** @var string */
    private $keptDefault = '';

    /** @var array<int, array<mixed>> the options of each connection made for NAME */
    private $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->keptSeconds = config('exment.db_connect_timeout');
        $this->keptDefault = strval(config('database.default'));
        ConnectTimeout::forget();
    }

    protected function tearDown(): void
    {
        config(['exment.db_connect_timeout' => $this->keptSeconds, 'database.default' => $this->keptDefault]);
        \DB::purge(self::NAME);
        config(['database.connections.' . self::NAME => null]);
        System::clearRequestSession(Define::SYSTEM_KEY_SESSION_CAN_CONNECTION_DATABASE);
        ConnectTimeout::forget();
        parent::tearDown();
    }

    /**
     * A copy of the connection of the tests under NAME; each connection made for it is recorded
     * with its options.
     *
     * @param array<string, mixed> $change
     * @return array<string, mixed> the config of the copy
     */
    private function copyConnection(array $change = []): array
    {
        $config = (array) config('database.connections.' . $this->keptDefault);
        unset($config['url']);
        $config = array_merge($config, $change);
        config(['database.connections.' . self::NAME => $config]);
        \DB::purge(self::NAME);
        \DB::extend(self::NAME, function (array $config, string $name) {
            $this->made[] = (array) ($config['options'] ?? []);
            return app('db.factory')->make($config, $name);
        });
        return $config;
    }

    private function skipUnlessMysql(): void
    {
        $driver = strval(config('database.connections.' . $this->keptDefault . '.driver'));
        if (!in_array($driver, ConnectTimeout::DRIVERS, true)) {
            $this->markTestSkipped('the check is for MySQL and MariaDB: the tests run on ' . $driver);
        }
    }

    // ---------------------------------------------------------------- config -> PDO options

    public function testTheCheckingConfigGetsTheTimeout(): void
    {
        $config = ['driver' => 'mysql', 'host' => 'db', 'options' => [\PDO::ATTR_EMULATE_PREPARES => true]];
        $checking = ConnectTimeout::checkingConfig($config, 5);
        $this->assertSame(5, $checking['options'][\PDO::ATTR_TIMEOUT]);
        $this->assertTrue($checking['options'][\PDO::ATTR_EMULATE_PREPARES], 'the other options are kept');
        $this->assertSame('db', $checking['host']);

        $this->assertSame(3, ConnectTimeout::checkingConfig(['driver' => 'mariadb'], 3)['options'][\PDO::ATTR_TIMEOUT]);
    }

    public function testZeroAndOtherDriversKeepTheConfig(): void
    {
        $mysql = ['driver' => 'mysql', 'options' => [\PDO::ATTR_EMULATE_PREPARES => true]];
        $this->assertSame($mysql, ConnectTimeout::checkingConfig($mysql, 0));
        foreach (['sqlsrv', 'pgsql', 'sqlite'] as $driver) {
            $config = ['driver' => $driver, 'options' => []];
            $this->assertSame($config, ConnectTimeout::checkingConfig($config, 5), $driver);
        }
    }

    public function testATimeoutOfTheSiteIsKept(): void
    {
        $config = ['driver' => 'mysql', 'options' => [\PDO::ATTR_TIMEOUT => 30]];
        $this->assertSame($config, ConnectTimeout::checkingConfig($config, 5));
    }

    public function testTheSecondsOfTheConfig(): void
    {
        foreach ([[5, 5], ['7', 7], [0, 0], ['0', 0], ['', 0], [null, 0], ['abc', 0], [-3, 0]] as [$value, $seconds]) {
            config(['exment.db_connect_timeout' => $value]);
            $this->assertSame($seconds, ConnectTimeout::seconds(), var_export($value, true));
        }
    }

    // ---------------------------------------------------------------- the connections made

    public function testOnlyTheCheckingConnectionGetsTheTimeout(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 4]);
        $config = $this->copyConnection();

        $this->assertNull(ConnectTimeout::probe(self::NAME));
        $this->assertCount(1, $this->made);
        $this->assertSame(4, $this->made[0][\PDO::ATTR_TIMEOUT] ?? null, 'the check connects with the timeout');
        $this->assertSame($config, config('database.connections.' . self::NAME), 'the config is as before');

        // the connection the site works with: its own options, no timeout added
        \DB::connection(self::NAME)->getPdo();
        $this->assertCount(2, $this->made);
        $this->assertSame((array) ($config['options'] ?? []), $this->made[1]);
        $this->assertArrayNotHasKey(\PDO::ATTR_TIMEOUT, $this->made[1]);

        // connected: nothing to check again
        $this->assertNull(ConnectTimeout::probe(self::NAME));
        $this->assertCount(2, $this->made);
    }

    public function testZeroMakesNoCheckingConnection(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 0]);
        $config = $this->copyConnection();

        $this->assertNull(ConnectTimeout::probe(self::NAME));
        $this->assertCount(0, $this->made, 'no check: as before');

        \DB::connection(self::NAME)->getPdo();
        $this->assertSame([(array) ($config['options'] ?? [])], $this->made);
    }

    public function testTheDefaultConnectionKeepsItsOptions(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 5]);
        $before = (array) config('database.connections.' . $this->keptDefault);
        $this->copyConnection();
        ConnectTimeout::probe(self::NAME);
        $this->assertSame($before, config('database.connections.' . $this->keptDefault));
        $this->assertArrayNotHasKey(\PDO::ATTR_TIMEOUT, (array) ($before['options'] ?? []));
    }

    // ---------------------------------------------------------------- a database that cannot be reached

    public function testAnErrorIsGivenAndTheConfigRestored(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 5]);
        $config = $this->copyConnection(['host' => '127.0.0.1', 'port' => 1, 'unix_socket' => '']);
        unset($config['read'], $config['write']);
        config(['database.connections.' . self::NAME => $config]);

        $this->assertInstanceOf(\Throwable::class, ConnectTimeout::probe(self::NAME));
        $this->assertSame(5, $this->made[0][\PDO::ATTR_TIMEOUT] ?? null);
        $this->assertSame($config, config('database.connections.' . self::NAME));
        $this->assertArrayNotHasKey(self::NAME, \DB::getConnections(), 'nothing kept of the check');
    }

    public function testTheHelperOfCommandsSaysNotConnected(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 5]);
        $config = $this->copyConnection(['host' => '127.0.0.1', 'port' => 1, 'unix_socket' => '']);
        unset($config['read'], $config['write']);
        config(['database.connections.' . self::NAME => $config, 'database.default' => self::NAME]);
        System::clearRequestSession(Define::SYSTEM_KEY_SESSION_CAN_CONNECTION_DATABASE);

        $this->assertFalse(canConnection());
        $this->assertSame(5, $this->made[0][\PDO::ATTR_TIMEOUT] ?? null);
    }

    /** The default connection: a copy that cannot be reached (nothing listens on the port). */
    private function unreachableDefault(): void
    {
        $config = $this->copyConnection(['host' => '127.0.0.1', 'port' => 1, 'unix_socket' => '']);
        unset($config['read'], $config['write']);
        config(['database.connections.' . self::NAME => $config, 'database.default' => self::NAME]);
        System::clearRequestSession(Define::SYSTEM_KEY_SESSION_CAN_CONNECTION_DATABASE);
    }

    public function testTheCheckConnectsOnlyOnce(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 5]);
        $this->unreachableDefault();

        // Laravel's connector tries again after "Connection refused" / "Connection timed out"
        $before = ConnectTimeout::$attempts;
        $this->assertInstanceOf(\Throwable::class, ConnectTimeout::probe(self::NAME));
        $this->assertSame(1, ConnectTimeout::$attempts - $before, 'one try, not two');
        $this->assertFalse(app()->bound('db.connector.' . strval(config('database.connections.' . self::NAME . '.driver'))), 'the connector of the check is not kept');
    }

    public function testCanConnectionChecksOnceAfterAFailure(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 5]);
        $this->unreachableDefault();

        $before = ConnectTimeout::$attempts;
        $this->assertFalse(canConnection());
        $this->assertSame(1, ConnectTimeout::$attempts - $before);
        $made = count($this->made);

        // again, and after the request session was emptied (as a job or a command does)
        $this->assertFalse(canConnection());
        System::clearRequestSession(Define::SYSTEM_KEY_SESSION_CAN_CONNECTION_DATABASE);
        $this->assertFalse(canConnection());
        $this->assertSame(1, ConnectTimeout::$attempts - $before, 'not checked again');
        $this->assertCount($made, $this->made, 'no connection made');
    }

    public function testHasTableAnswersAtOnceAfterAFailure(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 5]);
        $this->unreachableDefault();

        $this->assertFalse(canConnection());
        $made = count($this->made);
        $before = ConnectTimeout::$attempts;

        $this->assertFalse(hasTable(SystemTableName::SYSTEM));
        $this->assertFalse(hasTable(SystemTableName::PLUGIN));
        $this->assertCount($made, $this->made, 'no connection made');
        $this->assertSame($before, ConnectTimeout::$attempts, 'not checked again');
    }

    public function testOtherSettingsAreCheckedAgain(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 5]);
        $this->unreachableDefault();
        $this->assertFalse(canConnection());
        $this->assertNotNull(ConnectTimeout::failed());

        // the settings changed: what failed is not used
        config(['database.connections.' . self::NAME . '.port' => 2]);
        $this->assertNull(ConnectTimeout::failed());

        // 0: no check, as before
        config(['database.connections.' . self::NAME . '.port' => 1]);
        ConnectTimeout::probe(self::NAME);
        $this->assertNotNull(ConnectTimeout::failed());
        config(['exment.db_connect_timeout' => 0]);
        $this->assertNull(ConnectTimeout::failed());
    }

    public function testAWorkingDatabaseAnswersTrue(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 5]);
        $this->copyConnection();
        config(['database.default' => self::NAME]);
        System::clearRequestSession(Define::SYSTEM_KEY_SESSION_CAN_CONNECTION_DATABASE);

        $this->assertTrue(canConnection());
        $this->assertNull(ConnectTimeout::failed());
        $this->assertTrue(hasTable(SystemTableName::SYSTEM));
        $this->assertTrue(canConnection());
    }

    public function testUpdateStopsWithTheMessageOfDbSettings(): void
    {
        $this->skipUnlessMysql();
        config(['exment.db_connect_timeout' => 5]);
        $config = $this->copyConnection(['host' => '127.0.0.1', 'port' => 1, 'unix_socket' => '']);
        unset($config['read'], $config['write']);
        config(['database.connections.' . self::NAME => $config, 'database.default' => self::NAME]);

        $pending = $this->artisan('exment:update');
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $pending);
        $pending->expectsOutputToContain('Check DB_* in .env')
            ->assertExitCode(1)
            ->run();
    }
}
