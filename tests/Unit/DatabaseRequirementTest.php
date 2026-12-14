<?php

namespace Exceedone\Exment\Tests\Unit;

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
