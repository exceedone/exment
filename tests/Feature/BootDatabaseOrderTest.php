<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Database\ConnectionInterface;
use Exceedone\Exment\ExmentServiceProvider;
use Exceedone\Exment\Services\Site\RoutePrefixes;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Exment's database connections are registered before anything can open one (rc24 on the test machine: with
 * CACHE_STORE=database and a wrong prefix, RoutePrefixes::warnIfWrong() read the cache in boot() before Exment's
 * connections were registered; the connection stayed Illuminate's class, and every page and command failed with
 * "Method ...MySqlConnection::canConnection does not exist").
 *
 *  - a connection opened before Exment's classes (another provider, a plugin) is dropped at the boot, so the next use
 *    opens Exment's one;
 *  - warnIfWrong() never stops the boot: the cache in the database, a file or an array, the prefixes right or wrong,
 *    the database not reachable;
 *  - artisan in a new process (the boot as a page has it): the cache store database / file / array with the prefixes
 *    right and wrong, a database that does not exist (before the install: no table, no cache table), a database
 *    that cannot be reached, a cached config, and a queue worker.
 *
 * MySQL / MariaDB only (the connections Exment replaces there; SQL Server has its own class too, not on the CI).
 */
class BootDatabaseOrderTest extends FeatureTestBase
{
    private const NAME = 'exment_boot_order_test';

    /** @var array<string, mixed> */
    private $base = [];

    protected function setUp(): void
    {
        parent::setUp();
        $default = (string)config('database.default');
        $base = config("database.connections.$default");
        if (!is_array($base) || !in_array($base['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        $this->base = $base;
    }

    protected function tearDown(): void
    {
        DB::purge(self::NAME);
        $this->registerExmentConnections();
        parent::tearDown();
    }

    /**
     * A connection opened with Illuminate's class (as one opened before Exment's provider registered its classes) is
     * dropped at the boot: the next use is Exment's class and answers canConnection().
     */
    public function testAConnectionOpenedBeforeExmentIsDroppedAtTheBoot(): void
    {
        // the driver "mysql" (MariaDB too: "mariadb" is made by Exment's own factory, not by the resolver)
        config(['database.connections.' . self::NAME => ['driver' => 'mysql'] + $this->base]);
        // what an early connection is: Illuminate's own class
        Connection::resolverFor('mysql', function (...$parameters) {
            return new \Illuminate\Database\MySqlConnection(...$parameters);
        });
        DB::purge(self::NAME);
        $early = DB::connection(self::NAME);
        $this->assertNotInstanceOf(ConnectionInterface::class, $early, 'the test opens a connection of Illuminate\'s class');
        $this->assertFalse(method_exists($early, 'canConnection'), 'the class the error of rc24 came from');

        // the boot of Exment: its classes again, and the early connection dropped
        $this->registerExmentConnections();
        $connection = DB::connection(self::NAME);
        $this->assertInstanceOf(ConnectionInterface::class, $connection, 'Exment\'s class after the boot');
        $this->assertNotSame($early, $connection);
        $this->assertTrue(method_exists($connection, 'canConnection') && boolval($connection->canConnection()), 'canConnection() answers');
    }

    /**
     * A connection in a transaction is not dropped (its work would be lost): it is kept, and the log says so.
     */
    public function testAConnectionInATransactionIsKept(): void
    {
        config(['database.connections.' . self::NAME => ['driver' => 'mysql'] + $this->base]);
        Connection::resolverFor('mysql', function (...$parameters) {
            return new \Illuminate\Database\MySqlConnection(...$parameters);
        });
        DB::purge(self::NAME);
        $early = DB::connection(self::NAME);
        $early->beginTransaction();
        try {
            $this->registerExmentConnections();
            $this->assertSame($early, DB::connection(self::NAME), 'kept while its transaction runs');
        } finally {
            $early->rollBack();
        }
        ExmentServiceProvider::dropForeignConnections($this->app);
        $this->assertInstanceOf(ConnectionInterface::class, DB::connection(self::NAME), 'dropped once it is out of it');
    }

    /**
     * warnIfWrong() never stops the boot: the prefixes right and wrong, the cache in the database (a store whose
     * table may be missing), a file or an array, and a database that cannot be reached.
     */
    public function testWarnIfWrongNeverStopsTheBoot(): void
    {
        $unreachable = ['host' => '127.0.0.1', 'port' => 1, 'database' => 'exment_no_such_db'] + $this->base;
        foreach (['database', 'database_unreachable', 'file', 'array'] as $store) {
            foreach (['right' => ['app', 'admin'], 'wrong' => ['admin', 'admin']] as $label => [$app, $manage]) {
                config(['database.connections.' . self::NAME => $store === 'database_unreachable' ? $unreachable : $this->base]);
                DB::purge(self::NAME);
                config([
                    'cache.stores.exment_boot_db' => ['driver' => 'database', 'connection' => self::NAME, 'table' => 'cache', 'lock_connection' => self::NAME],
                    'cache.default' => str_starts_with($store, 'database') ? 'exment_boot_db' : $store,
                    'admin.route.prefix' => $app,
                    'exment.manage_route_prefix' => $manage,
                ]);
                app('cache')->forgetDriver('exment_boot_db');
                if ($label === 'wrong') {
                    $this->assertNotEmpty(RoutePrefixes::problems(), "$store: the prefixes are wrong");
                }
                RoutePrefixes::warnIfWrong();
                // the connection the cache opened is Exment's: what the boot asks next works
                if ($store === 'database' && isset(app('db')->getConnections()[self::NAME])) {
                    $this->assertInstanceOf(ConnectionInterface::class, DB::connection(self::NAME), "$store / $label");
                }
            }
        }
        $this->addToAssertionCount(1);
    }

    /**
     * artisan in a new process: the whole boot, as a page has it. Never "canConnection does not exist", always exit
     * 0, for every cache store with the prefixes right and wrong, before the install (no such database), with a
     * database that cannot be reached, with a cached config, and a queue worker.
     */
    public function testArtisanBootsWithEveryCacheStoreAndPrefix(): void
    {
        $artisan = base_path('artisan');
        if (!is_file($artisan)) {
            $this->markTestSkipped('no artisan in ' . base_path());
        }
        $db = [
            'DB_CONNECTION' => (string)config('database.default'),
            'DB_HOST' => (string)($this->base['host'] ?? '127.0.0.1'),
            'DB_PORT' => (string)($this->base['port'] ?? '3306'),
            'DB_DATABASE' => (string)($this->base['database'] ?? ''),
            'DB_USERNAME' => (string)($this->base['username'] ?? ''),
            'DB_PASSWORD' => (string)($this->base['password'] ?? ''),
        ];
        $wrong = ['ADMIN_ROUTE_PREFIX' => 'admin', 'EXMENT_MANAGE_ROUTE_PREFIX' => 'admin'];
        $right = ['ADMIN_ROUTE_PREFIX' => 'app', 'EXMENT_MANAGE_ROUTE_PREFIX' => 'admin'];
        $cases = [];
        foreach (['database', 'file', 'array'] as $store) {
            $cases["$store / right"] = [['list'], $db + $right + ['CACHE_STORE' => $store]];
            $cases["$store / wrong"] = [['list'], $db + $wrong + ['CACHE_STORE' => $store]];
        }
        $cases['before the install (no such database) / wrong'] = [['list'], ['DB_DATABASE' => 'exment_boot_no_such_db'] + $db + $wrong + ['CACHE_STORE' => 'database']];
        $cases['database not reachable / wrong'] = [['list'], ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1'] + $db + $wrong + ['CACHE_STORE' => 'database']];
        $cases['queue worker / wrong'] = [['queue:work', 'sync', '--once', '--stop-when-empty'], $db + $wrong + ['CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'sync']];

        foreach ($cases as $label => [$command, $env]) {
            $this->assertArtisanBoots($label, $command, $env);
        }

        // a cached config (its own file, not the site's): made and read with the cache in the database and the
        // prefixes wrong
        $cached = storage_path('framework/exment_boot_order_config_' . substr(md5((string)microtime(true)), 0, 6) . '.php');
        $env = $db + $wrong + ['CACHE_STORE' => 'database', 'APP_CONFIG_CACHE' => $cached];
        try {
            $this->assertArtisanBoots('config:cache', ['config:cache'], $env);
            $this->assertFileExists($cached, 'the config was cached into its own file');
            $this->assertArtisanBoots('cached config / wrong', ['list'], $env);
        } finally {
            if (is_file($cached)) {
                unlink($cached);
            }
        }
    }

    /**
     * @param array<int, string> $command
     * @param array<string, string> $env
     */
    private function assertArtisanBoots(string $label, array $command, array $env): void
    {
        // the store by both names of the setting (CACHE_STORE since Laravel 11, CACHE_DRIVER in an older config/cache.php)
        if (isset($env['CACHE_STORE'])) {
            $env += ['CACHE_DRIVER' => $env['CACHE_STORE']];
        }
        // the config of the environment given here, never a config the site has cached (it would not read it)
        $env += ['APP_CONFIG_CACHE' => storage_path('framework/exment_boot_order_none.php'), 'APP_ENV' => 'testing'];
        $process = new Process(array_merge([PHP_BINARY, base_path('artisan')], $command, ['--no-interaction']), base_path(), $env, null, 120);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertStringNotContainsString('canConnection does not exist', $output, "$label: " . substr($output, 0, 2000));
        $this->assertStringNotContainsString('BadMethodCallException', $output, "$label: " . substr($output, 0, 2000));
        $this->assertSame(0, $process->getExitCode(), "$label: exit code; " . substr($output, 0, 2000));
    }

    /** The registration of Exment's connections, as its provider does at the boot. */
    private function registerExmentConnections(): void
    {
        $provider = $this->app->getProvider(ExmentServiceProvider::class);
        $this->assertInstanceOf(ExmentServiceProvider::class, $provider);
        $method = new \ReflectionMethod($provider, 'bootDatabase');
        $method->setAccessible(true);
        $method->invoke($provider);
    }
}
