<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Console\InstallCommand;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\Installer\DatabaseRequirement;
use Exceedone\Exment\Services\SystemRequire\Security\SupportedVersionSecurity;

/**
 * Exment 8.0: MySQL 8.0, MariaDB 10.11 and SQL Server 2016 at least. exment:update and exment:install stop
 * before they change anything on an older database; the web installer checks it on its form.
 * The database is faked through the cache of SupportedVersionSecurity (what the commands read).
 */
class DatabaseRequirementTest extends UnitTestBase
{
    protected function tearDown(): void
    {
        SupportedVersionSecurity::$database = null;
        parent::tearDown();
    }

    protected function fake(string $type, string $version): void
    {
        SupportedVersionSecurity::$database = ['type' => $type, 'version' => $version];
    }

    public function testOlderDatabasesAreTold(): void
    {
        foreach ([['mysql', '5.7.44'], ['mariadb', '10.6.21-MariaDB-ubu2204'], ['mariadb', '10.4.32-MariaDB'], ['sqlsrv', '12.0.2000.8']] as [$type, $version]) {
            $this->fake($type, $version);
            $message = DatabaseRequirement::tooOld();
            $this->assertNotNull($message, "$type $version");
            $this->assertStringContainsString(Define::DATABASE_VERSION[$type]['min'], $message);
            $this->assertStringContainsString($version, $message);
        }
    }

    public function testSupportedDatabasesPass(): void
    {
        foreach ([['mysql', '8.0.36'], ['mysql', '8.4.3'], ['mariadb', '10.11.10-MariaDB'], ['mariadb', '11.4.4-MariaDB-ubu2404'], ['sqlsrv', '16.0.1000.6']] as [$type, $version]) {
            $this->fake($type, $version);
            $this->assertNull(DatabaseRequirement::tooOld(), "$type $version");
        }
        // no database known: not told here (the command fails on its own)
        SupportedVersionSecurity::$database = false;
        $this->assertNull(DatabaseRequirement::tooOld());
    }

    public function testAPrefixOfTheTablesIsRefusedOnANewSiteOnly(): void
    {
        $this->assertNull(DatabaseRequirement::prefixRefused());
        $connection = strval(config('database.default'));
        // the connection of MariaDB is a copy of the one of MySQL (Initialize), made again with each command
        config(["database.connections.{$connection}.prefix" => 'ex_', 'database.connections.mysql.prefix' => 'ex_']);
        $message = DatabaseRequirement::prefixRefused($connection);
        $this->assertNotNull($message);
        $this->assertStringContainsString('ex_', $message);
        $this->assertStringContainsString('DB_PREFIX', $message);

        // the command: a new site is stopped before anything is made, an installed one goes on as before
        foreach ([InstallCommand::SITE_NEW => 1, InstallCommand::SITE_INSTALLED => 7] as $site => $code) {
            $command = new class ($site) extends InstallCommand {
                /** @var array<int, string> */
                public array $said = [];

                public function __construct(private string $site)
                {
                    parent::__construct();
                }

                protected function databaseReachable(bool $missingIsNew = false): bool
                {
                    return true;
                }

                protected function siteState(): string
                {
                    return $this->site;
                }

                protected function renewAppKey(): bool
                {
                    throw new \RuntimeException('it goes on', 7);
                }

                public function error($string, $verbosity = null)
                {
                    $this->said[] = strval($string);
                }
            };
            try {
                $exit = $command->handle();
            } catch (\RuntimeException $ex) {
                $exit = $ex->getCode();
            }
            $this->assertSame($code, $exit, $site);
            $this->assertSame($code === 1 ? [$message] : [], $command->said);
        }
    }

    public function testTheUpdateStopsBeforeAnything(): void
    {
        $this->fake('mysql', '5.7.44');
        $code = \Artisan::call('exment:update', ['--force' => true]);
        $output = \Artisan::output();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('8.0', $output);
        $this->assertStringContainsString('5.7.44', $output);
    }
}
