<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\Installer\DatabaseRequirement;
use Exceedone\Exment\Services\SystemRequire\Security\SupportedVersionSecurity;

/**
 * 7.4: MySQL 8.0, MariaDB 10.11 and SQL Server 2016 at least. exment:update and exment:install stop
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

    public function testPhpEightFiveIsAccepted(): void
    {
        // [min (inclusive), max (exclusive)]: 8.3 and 8.5 in, 8.2 and 8.6 out
        $this->assertTrue(version_compare('8.5.1', Define::PHP_VERSION[0]) >= 0 && version_compare('8.5.1', Define::PHP_VERSION[1]) < 0);
        $this->assertTrue(version_compare('8.3.0', Define::PHP_VERSION[0]) >= 0);
        $this->assertTrue(version_compare('8.2.30', Define::PHP_VERSION[0]) < 0);
        $this->assertTrue(version_compare('8.6.0', Define::PHP_VERSION[1]) >= 0);
    }
}
