<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Console\InstallCommand;
use Illuminate\Support\Facades\DB;

/**
 * exment:install and exment:update when the database refuses the login (a wrong DB_PASSWORD):
 * one clear message and exit code 1, no stack trace, nothing changed.
 */
class InstallDatabaseLoginTest extends UnitTestBase
{
    /** @var array{0: string, 1: mixed}|null the connection and its password, put back after */
    private $saved = null;

    protected function tearDown(): void
    {
        if ($this->saved !== null) {
            [$default, $password] = $this->saved;
            config(["database.connections.{$default}.password" => $password]);
            DB::purge($default);
            $this->saved = null;
        }
        parent::tearDown();
    }

    /**
     * The password of the default connection made wrong (the connection made again with it).
     */
    private function wrongPassword(): void
    {
        $default = strval(config('database.default'));
        if (strval(config("database.connections.{$default}.driver")) === 'sqlite') {
            $this->markTestSkipped('SQLite has no login.');
        }
        $this->saved = [$default, config("database.connections.{$default}.password")];
        config(["database.connections.{$default}.password" => 'wrong-' . bin2hex(random_bytes(8))]);
        DB::purge($default);

        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            return;
        }
        $this->markTestSkipped('This database server takes any password.');
    }

    private function assertClearMessage(string $command, int $exitCode, string $output): void
    {
        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString($command . ': the database cannot be reached: SQLSTATE', $output);
        $this->assertStringContainsString('Check DB_* in .env', $output);
        $this->assertStringContainsString('Nothing was changed.', $output);
        $this->assertStringNotContainsString('Stack trace', $output);
        $this->assertStringNotContainsString('#0 ', $output);
        $this->assertStringNotContainsString('(Connection: ', $output);
    }

    public function testInstallStopsWithAClearMessage(): void
    {
        $this->wrongPassword();

        $exitCode = \Artisan::call('exment:install');

        $this->assertClearMessage('exment:install', $exitCode, \Artisan::output());
    }

    public function testUpdateStopsWithAClearMessage(): void
    {
        $this->wrongPassword();

        $exitCode = \Artisan::call('exment:update', ['--no-composer' => true]);

        $this->assertClearMessage('exment:update', $exitCode, \Artisan::output());
    }

    public function testTheReasonIsTheLineOfTheDatabase(): void
    {
        $pdo = new \PDOException("SQLSTATE[HY000] [1045] Access denied for user 'exment'@'%' (using password: YES)", 1045);
        $wrapped = new \RuntimeException("SQLSTATE[HY000] [1045] Access denied (Connection: mysql, SQL: select 1)\n#0 /var/www/vendor/x.php(10)", 0, $pdo);

        $this->assertSame(
            "SQLSTATE[HY000] [1045] Access denied for user 'exment'@'%' (using password: YES)",
            InstallCommand::databaseErrorReason($wrapped)
        );

        $only = new \RuntimeException("Connection refused (Connection: mysql, SQL: select 1)\nmore");
        $this->assertSame('Connection refused', InstallCommand::databaseErrorReason($only));
    }

    public function testAMissingDatabaseIsNotStoppedForTheInstall(): void
    {
        // MySQL's "Unknown database": migrate makes it, so the install goes on
        $pdo = new \PDOException("SQLSTATE[HY000] [1049] Unknown database 'exment_new'", 1049);
        $this->assertTrue(InstallCommand::databaseMissing($pdo, 'mysql', 'exment_new'));

        $denied = new \PDOException("SQLSTATE[HY000] [1045] Access denied for user 'exment'@'%' (using password: YES)", 1045);
        $this->assertFalse(InstallCommand::databaseMissing($denied, 'mysql', 'exment_new'));
    }
}
