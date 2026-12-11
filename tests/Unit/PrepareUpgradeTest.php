<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Console\PrepareUpgradeCommand;
use Exceedone\Exment\Services\PrepareUpgrade;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * exment:prepare-upgrade (and its old, hidden name exment:prepare-74): the composer.json of a site
 * of 7.3 (Laravel 12 fixed in it) changed for the next major version 8.0 (Laravel 13), only with
 * --write, a copy of it kept; nothing changed on an old PHP.
 */
class PrepareUpgradeTest extends UnitTestBase
{
    /** @var string */
    protected $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/exment-prepare-upgrade-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @return array<string, mixed> the composer.json of exment-boilerplate 7.3 (its packages that change) */
    protected function boilerplate73(): array
    {
        return [
            'name' => 'exceedone/exment-boilerplate',
            'require' => [
                'php' => '^8.2',
                'dms/phpunit-arraysubset-asserts' => '^0.5.0',
                'elibyy/tcpdf-laravel' => '^11.4',
                'exceedone/exment' => '^7.3',
                'exceedone/exment-admin-core' => '^2.1.1',
                'illuminate/support' => '^12.0',
                'laravel/framework' => '^12.0',
                'laravel/passport' => '^12.4',
                'laravel/sanctum' => '^4.0',
                'laravel/tinker' => '^2.10',
                'phpoffice/phpspreadsheet' => '^1.29',
                'symfony/css-selector' => '^7.0',
                'symfony/dom-crawler' => '^7.0',
                'directorytree/ldaprecord-laravel' => '^3.0',
                'ext-ldap' => '*',
            ],
            'require-dev' => [
                'phpunit/phpunit' => '^10.5',
                'mockery/mockery' => '^1.6',
            ],
        ];
    }

    public function testThePlanIsTheRequiresOfTheNextMajorVersion(): void
    {
        $plan = PrepareUpgrade::plan($this->boilerplate73());
        $to = [];
        foreach ($plan['changes'] as $change) {
            $to[$change['section'] . ' ' . $change['package']] = $change['to'];
        }
        $this->assertSame([
            'require php' => '^8.3',
            'require elibyy/tcpdf-laravel' => '^13.0',
            'require exceedone/exment' => '^8.0',
            'require exceedone/exment-admin-core' => '^3.0',
            'require illuminate/support' => '^13.0',
            'require laravel/framework' => '^13.0',
            'require laravel/passport' => '^13.0',
            'require laravel/sanctum' => '^4.3.1',
            'require laravel/tinker' => '^3.0',
            'require phpoffice/phpspreadsheet' => '^2.4.10',
            'require symfony/css-selector' => '^7.0|^8.0',
            'require symfony/dom-crawler' => '^7.0|^8.0',
            'require-dev phpunit/phpunit' => '^12.5',
        ], $to);
        $this->assertSame([['section' => 'require', 'package' => 'dms/phpunit-arraysubset-asserts']], $plan['removes']);
        // a package the site added is told (it may not support Laravel 13); ext-* and the ones of the boilerplate not
        $this->assertSame(['directorytree/ldaprecord-laravel'], $plan['added']);

        $json = PrepareUpgrade::apply($this->boilerplate73(), $plan);
        $this->assertSame('^13.0', $json['require']['laravel/framework']);
        $this->assertArrayNotHasKey('dms/phpunit-arraysubset-asserts', $json['require']);
        $this->assertSame('^1.6', $json['require-dev']['mockery/mockery'], 'what is not about the upgrade stays');
        $this->assertSame('^3.0', $json['require']['directorytree/ldaprecord-laravel']);
        $this->assertSame([], PrepareUpgrade::plan($json)['changes'], 'run again: nothing more to change');
    }

    public function testTheLinesOfComposer(): void
    {
        $lines = PrepareUpgrade::commands(PrepareUpgrade::plan($this->boilerplate73()));
        $this->assertSame('composer remove --no-update dms/phpunit-arraysubset-asserts', $lines[0]);
        $this->assertStringStartsWith('composer require --no-update "elibyy/tcpdf-laravel:^13.0" "exceedone/exment:^8.0" "exceedone/exment-admin-core:^3.0"', $lines[1]);
        $this->assertStringContainsString('"symfony/dom-crawler:^7.0|^8.0"', $lines[1]);
        $this->assertSame('composer require --dev --no-update "phpunit/phpunit:^12.5"', $lines[2]);
        $this->assertSame(['composer update -W', 'php artisan exment:update'], array_slice($lines, -2));
    }

    public function testThePlatformPhpOfTheZip(): void
    {
        // the zip of exment.net: "config": {"platform": {"php": "8.2.0"}}
        $before = $this->boilerplate73();
        $before['config'] = ['optimize-autoloader' => true, 'platform' => ['php' => '8.2.0']];
        $plan = PrepareUpgrade::plan($before);
        $platform = array_values(array_filter($plan['changes'], fn ($c) => $c['section'] === 'config.platform'));
        $this->assertSame([['section' => 'config.platform', 'package' => 'php', 'from' => '8.2.0', 'to' => '8.3.0']], $platform);

        $json = PrepareUpgrade::apply($before, $plan);
        $this->assertSame('8.3.0', $json['config']['platform']['php']);
        $this->assertTrue($json['config']['optimize-autoloader'], 'the rest of config stays');
        $this->assertSame('^8.3', $json['require']['php']);
        $this->assertArrayNotHasKey('config.platform', $json);
        $this->assertSame([], PrepareUpgrade::plan($json)['changes'], 'run again: nothing more to change');

        $lines = PrepareUpgrade::commands($plan);
        $this->assertContains('composer config platform.php 8.3.0', $lines);
        $this->assertLessThan(array_search('composer update -W', $lines), array_search('composer config platform.php 8.3.0', $lines));

        // "8.2" too; one of 8.3 or later, or no platform, is left as it is
        $this->assertTrue(PrepareUpgrade::platformPhpTooOld('8.2'));
        $this->assertFalse(PrepareUpgrade::platformPhpTooOld('8.3.0'));
        $this->assertFalse(PrepareUpgrade::platformPhpTooOld('8.3'));
        $this->assertFalse(PrepareUpgrade::platformPhpTooOld('8.4.1'));
        foreach (['8.3.0', '8.4.1'] as $php) {
            $json = $this->boilerplate73();
            $json['config'] = ['platform' => ['php' => $php]];
            $this->assertSame([], array_filter(PrepareUpgrade::plan($json)['changes'], fn ($c) => $c['section'] === 'config.platform'));
        }
        $this->assertNull(PrepareUpgrade::platformPhp($this->boilerplate73()));
        $this->assertNotContains('composer config platform.php 8.3.0', PrepareUpgrade::commands(PrepareUpgrade::plan($this->boilerplate73())));
    }

    #[DataProvider('commandNames')]
    public function testTheCommandSetsThePlatformPhp(string $command): void
    {
        if (!PrepareUpgrade::phpOk()) {
            $this->markTestSkipped('this PHP is older than 8.3');
        }
        $path = $this->dir . '/composer.json';
        $json = $this->boilerplate73();
        $json['config'] = ['platform' => ['php' => '8.2.0']];
        $before = PrepareUpgrade::encode($json);
        file_put_contents($path, $before);

        $this->pending($command, ['--path' => $path])
            ->expectsOutputToContain('composer config platform.php 8.3.0')
            ->assertExitCode(0)
            ->run();
        $this->assertSame($before, file_get_contents($path), 'the dry run changes nothing');

        $this->pending($command, ['--path' => $path, '--write' => true])
            ->assertExitCode(0)
            ->run();
        $written = json_decode(strval(file_get_contents($path)), true);
        $this->assertSame('8.3.0', $written['config']['platform']['php']);
        $this->assertSame('^8.3', $written['require']['php']);
    }

    public function testThePhp(): void
    {
        $this->assertFalse(PrepareUpgrade::phpOk('8.2.30'));
        $this->assertTrue(PrepareUpgrade::phpOk('8.3.0'));
        $this->assertTrue(PrepareUpgrade::phpOk('8.5.1'));
    }

    public function testTheDatabase(): void
    {
        $this->assertNull(PrepareUpgrade::databaseTooOld(null), 'not known: not stopped here');
        $this->assertNull(PrepareUpgrade::databaseTooOld(['type' => 'mysql', 'version' => '8.0.36']));
        $this->assertNull(PrepareUpgrade::databaseTooOld(['type' => 'mysql', 'version' => '8.4.3']));
        $this->assertNull(PrepareUpgrade::databaseTooOld(['type' => 'mariadb', 'version' => '10.11.6-MariaDB-ubu2204']));
        $this->assertNull(PrepareUpgrade::databaseTooOld(['type' => 'mariadb', 'version' => '11.4.2-MariaDB']));
        $this->assertNull(PrepareUpgrade::databaseTooOld(['type' => 'sqlsrv', 'version' => '15.00.2000']));

        $message = PrepareUpgrade::databaseTooOld(['type' => 'mysql', 'version' => '5.7.44-log']);
        $this->assertNotNull($message);
        $this->assertStringContainsString('MySQL 5.7.44-log', $message);
        $this->assertStringContainsString('MySQL 8.0 or later', $message);
        $this->assertStringContainsString('Nothing was changed', $message);
        $this->assertNotNull(PrepareUpgrade::databaseTooOld(['type' => 'mariadb', 'version' => '10.6.21-MariaDB-ubu2204']));
        $this->assertNotNull(PrepareUpgrade::databaseTooOld(['type' => 'mariadb', 'version' => '10.5.9-MariaDB']));
        $this->assertNotNull(PrepareUpgrade::databaseTooOld(['type' => 'sqlsrv', 'version' => '12.00.6024']));
    }

    #[DataProvider('commandNames')]
    public function testTheCommandChangesNothingWithoutWrite(string $command): void
    {
        if (!PrepareUpgrade::phpOk()) {
            $this->markTestSkipped('this PHP is older than 8.3');
        }
        $path = $this->dir . '/composer.json';
        $before = PrepareUpgrade::encode($this->boilerplate73());
        file_put_contents($path, $before);

        $this->pending($command, ['--path' => $path])
            ->expectsOutputToContain('php artisan exment:prepare-upgrade --write')
            ->expectsOutputToContain('directorytree/ldaprecord-laravel')
            ->assertExitCode(0)
            ->run();
        $this->assertSame($before, file_get_contents($path));
        $this->assertSame([$path], glob($this->dir . '/*'), 'no copy made');
    }

    #[DataProvider('commandNames')]
    public function testTheCommandWritesWithACopy(string $command): void
    {
        if (!PrepareUpgrade::phpOk()) {
            $this->markTestSkipped('this PHP is older than 8.3');
        }
        $path = $this->dir . '/composer.json';
        $before = PrepareUpgrade::encode($this->boilerplate73());
        file_put_contents($path, $before);

        $this->pending($command, ['--path' => $path, '--write' => true])
            ->expectsOutputToContain('composer update -W')
            ->assertExitCode(0)
            ->run();
        $json = json_decode(strval(file_get_contents($path)), true);
        $this->assertSame('^13.0', $json['require']['laravel/framework']);
        $this->assertSame('^8.0', $json['require']['exceedone/exment']);
        // the copy: composer.json.before-upgrade-<date and time>, no version in the name
        $copies = glob($path . '.before-upgrade-*') ?: [];
        $this->assertCount(1, $copies);
        $this->assertSame($before, file_get_contents($copies[0]), 'the copy is the composer.json before');

        // again: nothing to change, nothing written
        $this->pending($command, ['--path' => $path, '--write' => true])
            ->expectsOutputToContain('nothing to change')
            ->assertExitCode(0)
            ->run();
        $this->assertCount(1, glob($path . '.before-upgrade-*') ?: []);
        $this->assertSame([$path, $copies[0]], glob($this->dir . '/*'), 'no other copy');
        $this->assertMatchesRegularExpression('/composer\.json\.before-upgrade-\d{14}$/', $copies[0]);
    }

    public function testSamlGetsPhpSaml4(): void
    {
        // exment-boilerplate 7.3 has aacotroneo/laravel-saml2 (php-saml 3); 8.0 has onelogin/php-saml ^4.3
        $json73 = $this->boilerplate73();
        $json73['require']['aacotroneo/laravel-saml2'] = '2.1';
        $plan = PrepareUpgrade::plan($json73);
        $this->assertContains(['section' => 'require', 'package' => 'aacotroneo/laravel-saml2'], $plan['removes']);
        $this->assertContains(['section' => 'require', 'package' => 'onelogin/php-saml', 'from' => '', 'to' => '^4.3'], $plan['changes']);
        $this->assertNotContains('aacotroneo/laravel-saml2', $plan['added']);

        $json = PrepareUpgrade::apply($json73, $plan);
        $this->assertArrayNotHasKey('aacotroneo/laravel-saml2', $json['require']);
        $this->assertSame('^4.3', $json['require']['onelogin/php-saml']);
        $this->assertSame(['changes' => [], 'removes' => []], array_intersect_key(PrepareUpgrade::plan($json), ['changes' => 1, 'removes' => 1]), 'run again: nothing more to change');

        $lines = PrepareUpgrade::commands($plan);
        $this->assertSame('composer remove --no-update dms/phpunit-arraysubset-asserts aacotroneo/laravel-saml2', $lines[0]);
        $this->assertStringContainsString('"onelogin/php-saml:^4.3"', $lines[1]);

        // an older php-saml written by the site: set to ^4.3
        $json73 = $this->boilerplate73();
        $json73['require']['onelogin/php-saml'] = '^3.4';
        $this->assertContains(['section' => 'require', 'package' => 'onelogin/php-saml', 'from' => '^3.4', 'to' => '^4.3'], PrepareUpgrade::plan($json73)['changes']);

        // no SAML: nothing about it
        $plan = PrepareUpgrade::plan($this->boilerplate73());
        $this->assertNotContains('onelogin/php-saml', array_column($plan['changes'], 'package'));
    }

    #[DataProvider('commandNames')]
    public function testTheCommandWritesSaml(string $command): void
    {
        if (!PrepareUpgrade::phpOk()) {
            $this->markTestSkipped('this PHP is older than 8.3');
        }
        $path = $this->dir . '/composer.json';
        $json73 = $this->boilerplate73();
        $json73['require']['aacotroneo/laravel-saml2'] = '2.1';
        file_put_contents($path, PrepareUpgrade::encode($json73));

        $this->pending($command, ['--path' => $path, '--write' => true])
            ->expectsOutputToContain('SAML: aacotroneo/laravel-saml2 is taken out and onelogin/php-saml ^4.3 is used')
            ->assertExitCode(0)
            ->run();
        $json = json_decode(strval(file_get_contents($path)), true);
        $this->assertArrayNotHasKey('aacotroneo/laravel-saml2', $json['require']);
        $this->assertSame('^4.3', $json['require']['onelogin/php-saml']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function commandNames(): array
    {
        return [
            'exment:prepare-upgrade' => ['exment:prepare-upgrade'],
            'exment:prepare-74 (the old name)' => ['exment:prepare-74'],
        ];
    }

    public function testTheTargetIsTheNextMajorVersion(): void
    {
        $this->assertSame('8.0', PrepareUpgrade::TARGET);
        $this->assertSame('^8.0', PrepareUpgrade::EXMENT);
        $this->assertSame('https://exment.net/docs/ja/update/v8_0_0.html', PrepareUpgrade::manualUrl());
        $this->assertSame('.before-upgrade-', PrepareUpgrade::BACKUP_SUFFIX);
        $this->assertDoesNotMatchRegularExpression('/\d/', PrepareUpgrade::BACKUP_SUFFIX, 'no version in the name of the copy');
    }

    public function testTheOldNameIsHiddenAndDoesTheSame(): void
    {
        $commands = \Artisan::all();
        $this->assertArrayHasKey('exment:prepare-upgrade', $commands);
        $this->assertArrayHasKey('exment:prepare-74', $commands);
        $this->assertFalse($commands['exment:prepare-upgrade']->isHidden());
        $this->assertTrue($commands['exment:prepare-74']->isHidden(), 'the old name is not in "php artisan list"');
        $this->assertInstanceOf(PrepareUpgradeCommand::class, $commands['exment:prepare-74']);
        $this->assertEquals(
            $commands['exment:prepare-upgrade']->getDefinition()->getOptions(),
            $commands['exment:prepare-74']->getDefinition()->getOptions()
        );

        \Artisan::call('list');
        $list = \Artisan::output();
        $this->assertStringContainsString('exment:prepare-upgrade', $list);
        $this->assertStringNotContainsString('exment:prepare-74', $list);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function pending(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        return $pending;
    }
}
