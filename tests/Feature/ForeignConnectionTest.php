<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * A connection that is not one of Exment's classes (sqlite: the .env of a new Laravel project, as the README had
 * the database set after "composer require exceedone/exment"). canConnection() said "Method
 * Illuminate\Database\SQLiteConnection::canConnection does not exist" at the boot, and package:discover (the end of
 * composer require) failed. It is false now: the boot goes on, a command that needs the database says what to set.
 * A connection of Exment's class under a name of its own is still connected.
 */
class ForeignConnectionTest extends FeatureTestBase
{
    private const NAME = 'exment_foreign_connection_test';

    /** @var string|null */
    private $defaultBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->defaultBefore = config('database.default');
        if (!in_array(\Exceedone\Exment\Facades\ExmentDBFacade::configuredDriver(), \Exceedone\Exment\Facades\ExmentDBFacade::DRIVERS, true)) {
            $this->markTestSkipped('the database of the tests is not one of Exment\'s drivers');
        }
    }

    protected function tearDown(): void
    {
        config(['database.default' => $this->defaultBefore]);
        DB::purge(self::NAME);
        System::clearRequestSession();
        parent::tearDown();
    }

    public function testASqliteConnectionIsNotConnectedWithoutAnError(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not loaded');
        }
        config(['database.connections.' . self::NAME => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => self::NAME]);
        DB::purge(self::NAME);
        System::clearRequestSession();

        $this->assertFalse(\ExmentDB::isExmentConnection());
        $this->assertFalse(\ExmentDB::canConnection(), 'not one Exment can use: false, no error');
        $this->assertFalse(canConnection(), 'the helper the boot reads');
        $this->assertSame('sqlite', \ExmentDB::configuredDriver());
    }

    /** An installed site whose connection has a name of its own (not "mysql"): its class is Exment's, still connected. */
    public function testAConnectionOfExmentsClassUnderItsOwnNameIsConnected(): void
    {
        config(['database.connections.' . self::NAME => config('database.connections.' . $this->defaultBefore), 'database.default' => self::NAME]);
        DB::purge(self::NAME);
        System::clearRequestSession();

        $this->assertTrue(\ExmentDB::isExmentConnection());
        $this->assertTrue(\ExmentDB::canConnection());
        $this->assertTrue(canConnection());
    }

    /**
     * A new process with sqlite as the default connection (the .env of a new Laravel project): package:discover (the
     * end of "composer require") ends well, and exment:check-connection says what to set.
     */
    public function testArtisanWithSqliteAsTheDefaultConnection(): void
    {
        $artisan = base_path('artisan');
        if (!is_file($artisan) || !extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('no artisan or no pdo_sqlite');
        }
        $env = [
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => storage_path('framework/exment_foreign_connection_test.sqlite'),
            'APP_ENV' => 'testing',
            // the config of the environment given here, never a config the site has cached
            'APP_CONFIG_CACHE' => storage_path('framework/exment_foreign_connection_none.php'),
        ];
        $discover = $this->artisan2(['package:discover'], $env);
        $this->assertStringNotContainsString('canConnection does not exist', $discover[1], $discover[1]);
        $this->assertSame(0, $discover[0], 'package:discover: ' . substr($discover[1], 0, 2000));

        $check = $this->artisan2(['exment:check-connection'], $env);
        $this->assertSame(1, $check[0], $check[1]);
        $this->assertStringContainsString('Not Connected', $check[1]);
        $this->assertStringContainsString('(driver sqlite) is not one Exment uses', $check[1]);
        $this->assertStringContainsString('DB_CONNECTION', $check[1]);
    }

    /**
     * @param array<int, string> $command
     * @param array<string, string> $env
     * @return array{0: int|null, 1: string}
     */
    private function artisan2(array $command, array $env): array
    {
        $process = new Process(array_merge([PHP_BINARY, base_path('artisan')], $command, ['--no-interaction']), base_path(), $env, null, 120);
        $process->run();
        return [$process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }
}
