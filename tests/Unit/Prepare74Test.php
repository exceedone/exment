<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Prepare74;
use Illuminate\Testing\PendingCommand;

/**
 * exment:prepare-74: the composer.json of a site of 7.3 (Laravel 12 fixed in it) changed for
 * 8.0 (Laravel 13; first called 7.4), only with --write, a copy of it kept; nothing changed on an old PHP.
 */
class Prepare74Test extends UnitTestBase
{
    /** @var string */
    protected $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/exment-prepare74-' . uniqid();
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

    public function testThePlanIsTheRequiresOfExment80(): void
    {
        $plan = Prepare74::plan($this->boilerplate73());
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
            'config.audit.ignore PKSA-2q83-1815-s24b' => Prepare74::AUDIT_IGNORE_REASON,
        ], $to);
        $this->assertSame([['section' => 'require', 'package' => 'dms/phpunit-arraysubset-asserts']], $plan['removes']);
        // a package the site added is told (it may not support Laravel 13); ext-* and the ones of the boilerplate not
        $this->assertSame(['directorytree/ldaprecord-laravel'], $plan['added']);

        $json = Prepare74::apply($this->boilerplate73(), $plan);
        $this->assertSame('^13.0', $json['require']['laravel/framework']);
        $this->assertArrayNotHasKey('dms/phpunit-arraysubset-asserts', $json['require']);
        $this->assertSame('^1.6', $json['require-dev']['mockery/mockery'], 'what is not about 8.0 stays');
        $this->assertSame('^3.0', $json['require']['directorytree/ldaprecord-laravel']);
        $this->assertSame([], Prepare74::plan($json)['changes'], 'run again: nothing more to change');
    }

    public function testTheLinesOfComposer(): void
    {
        $lines = Prepare74::commands(Prepare74::plan($this->boilerplate73()));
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
        $plan = Prepare74::plan($before);
        $platform = array_values(array_filter($plan['changes'], fn ($c) => $c['section'] === 'config.platform'));
        $this->assertSame([['section' => 'config.platform', 'package' => 'php', 'from' => '8.2.0', 'to' => '8.3.0']], $platform);

        $json = Prepare74::apply($before, $plan);
        $this->assertSame('8.3.0', $json['config']['platform']['php']);
        $this->assertTrue($json['config']['optimize-autoloader'], 'the rest of config stays');
        $this->assertSame('^8.3', $json['require']['php']);
        $this->assertArrayNotHasKey('config.platform', $json);
        $this->assertSame([], Prepare74::plan($json)['changes'], 'run again: nothing more to change');

        $lines = Prepare74::commands($plan);
        $this->assertContains('composer config platform.php 8.3.0', $lines);
        $this->assertLessThan(array_search('composer update -W', $lines), array_search('composer config platform.php 8.3.0', $lines));

        // "8.2" too; one of 8.3 or later, or no platform, is left as it is
        $this->assertTrue(Prepare74::platformPhpTooOld('8.2'));
        $this->assertFalse(Prepare74::platformPhpTooOld('8.3.0'));
        $this->assertFalse(Prepare74::platformPhpTooOld('8.3'));
        $this->assertFalse(Prepare74::platformPhpTooOld('8.4.1'));
        foreach (['8.3.0', '8.4.1'] as $php) {
            $json = $this->boilerplate73();
            $json['config'] = ['platform' => ['php' => $php]];
            $this->assertSame([], array_filter(Prepare74::plan($json)['changes'], fn ($c) => $c['section'] === 'config.platform'));
        }
        $this->assertNull(Prepare74::platformPhp($this->boilerplate73()));
        $this->assertNotContains('composer config platform.php 8.3.0', Prepare74::commands(Prepare74::plan($this->boilerplate73())));
    }

    public function testTheCommandSetsThePlatformPhp(): void
    {
        if (!Prepare74::phpOk()) {
            $this->markTestSkipped('this PHP is older than 8.3');
        }
        $path = $this->dir . '/composer.json';
        $json = $this->boilerplate73();
        $json['config'] = ['platform' => ['php' => '8.2.0']];
        $before = Prepare74::encode($json);
        file_put_contents($path, $before);

        $this->pending('exment:prepare-74', ['--path' => $path])
            ->expectsOutputToContain('composer config platform.php 8.3.0')
            ->assertExitCode(0)
            ->run();
        $this->assertSame($before, file_get_contents($path), 'the dry run changes nothing');

        $this->pending('exment:prepare-74', ['--path' => $path, '--write' => true])
            ->assertExitCode(0)
            ->run();
        $written = json_decode(strval(file_get_contents($path)), true);
        $this->assertSame('8.3.0', $written['config']['platform']['php']);
        $this->assertSame('^8.3', $written['require']['php']);
    }

    public function testTheAuditIgnoreOfTcpdf(): void
    {
        // none: added as id => reason (the way of exment-boilerplate), the rest of config stays
        $before = $this->boilerplate73();
        $before['config'] = ['optimize-autoloader' => true];
        $plan = Prepare74::plan($before);
        $audit = array_values(array_filter($plan['changes'], fn ($c) => $c['section'] === 'config.audit.ignore'));
        $this->assertSame([['section' => 'config.audit.ignore', 'package' => 'PKSA-2q83-1815-s24b', 'from' => '', 'to' => Prepare74::AUDIT_IGNORE_REASON]], $audit);
        $json = Prepare74::apply($before, $plan);
        $this->assertSame(['PKSA-2q83-1815-s24b' => Prepare74::AUDIT_IGNORE_REASON], $json['config']['audit']['ignore']);
        $this->assertTrue($json['config']['optimize-autoloader']);
        $this->assertArrayNotHasKey('config.audit.ignore', $json);
        $this->assertSame([], Prepare74::plan($json)['changes'], 'run again: nothing more to change');
        $lines = Prepare74::commands($plan);
        $this->assertContains('composer config audit.ignore PKSA-2q83-1815-s24b', $lines);
        $this->assertLessThan(array_search('composer update -W', $lines), array_search('composer config audit.ignore PKSA-2q83-1815-s24b', $lines));

        // a list of the site: the id is added to it, the line keeps the ones there
        $before = $this->boilerplate73();
        $before['config'] = ['audit' => ['ignore' => ['PKSA-aaaa-bbbb-cccc'], 'abandoned' => 'report']];
        $plan = Prepare74::plan($before);
        $json = Prepare74::apply($before, $plan);
        $this->assertSame(['PKSA-aaaa-bbbb-cccc', 'PKSA-2q83-1815-s24b'], $json['config']['audit']['ignore']);
        $this->assertSame('report', $json['config']['audit']['abandoned']);
        $this->assertContains('composer config audit.ignore PKSA-aaaa-bbbb-cccc PKSA-2q83-1815-s24b', Prepare74::commands($plan));
        $this->assertSame([], Prepare74::plan($json)['changes']);

        // an object of the site: added to it
        $before = $this->boilerplate73();
        $before['config'] = ['audit' => ['ignore' => ['CVE-2099-0001' => 'not used']]];
        $json = Prepare74::apply($before, Prepare74::plan($before));
        $this->assertSame(['CVE-2099-0001' => 'not used', 'PKSA-2q83-1815-s24b' => Prepare74::AUDIT_IGNORE_REASON], $json['config']['audit']['ignore']);

        // there already (exment-boilerplate since the fix, a list or an object): nothing about it
        foreach ([['PKSA-2q83-1815-s24b'], ['PKSA-2q83-1815-s24b' => 'x']] as $ignore) {
            $before = $this->boilerplate73();
            $before['config'] = ['audit' => ['ignore' => $ignore]];
            $plan = Prepare74::plan($before);
            $this->assertNotContains('config.audit.ignore', array_column($plan['changes'], 'section'));
            $this->assertSame($ignore, Prepare74::apply($before, $plan)['config']['audit']['ignore']);
        }
    }

    public function testTheCommandWritesTheAuditIgnore(): void
    {
        if (!Prepare74::phpOk()) {
            $this->markTestSkipped('this PHP is older than 8.3');
        }
        $path = $this->dir . '/composer.json';
        $before = Prepare74::encode($this->boilerplate73());
        file_put_contents($path, $before);

        $this->pending('exment:prepare-80', ['--path' => $path])
            ->expectsOutputToContain('composer config audit.ignore PKSA-2q83-1815-s24b')
            ->assertExitCode(0)
            ->run();
        $this->assertSame($before, file_get_contents($path), 'the dry run changes nothing');

        $this->pending('exment:prepare-80', ['--path' => $path, '--write' => true])
            ->assertExitCode(0)
            ->run();
        $json = json_decode(strval(file_get_contents($path)), true);
        $this->assertSame(Prepare74::AUDIT_IGNORE_REASON, $json['config']['audit']['ignore']['PKSA-2q83-1815-s24b']);
        $copies = glob($path . '.before-8.0-*') ?: [];
        $this->assertCount(1, $copies);
        $this->assertSame($before, file_get_contents($copies[0]), 'the copy is the composer.json before');
    }

    public function testThePhp(): void
    {
        $this->assertFalse(Prepare74::phpOk('8.2.30'));
        $this->assertTrue(Prepare74::phpOk('8.3.0'));
        $this->assertTrue(Prepare74::phpOk('8.5.1'));
    }

    public function testTheDatabase(): void
    {
        $this->assertNull(Prepare74::databaseTooOld(null), 'not known: not stopped here');
        $this->assertNull(Prepare74::databaseTooOld(['type' => 'mysql', 'version' => '8.0.36']));
        $this->assertNull(Prepare74::databaseTooOld(['type' => 'mysql', 'version' => '8.4.3']));
        $this->assertNull(Prepare74::databaseTooOld(['type' => 'mariadb', 'version' => '10.11.6-MariaDB-ubu2204']));
        $this->assertNull(Prepare74::databaseTooOld(['type' => 'mariadb', 'version' => '11.4.2-MariaDB']));
        $this->assertNull(Prepare74::databaseTooOld(['type' => 'sqlsrv', 'version' => '15.00.2000']));

        $message = Prepare74::databaseTooOld(['type' => 'mysql', 'version' => '5.7.44-log']);
        $this->assertNotNull($message);
        $this->assertStringContainsString('MySQL 5.7.44-log', $message);
        $this->assertStringContainsString('MySQL 8.0 or later', $message);
        $this->assertStringContainsString('Nothing was changed', $message);
        $this->assertNotNull(Prepare74::databaseTooOld(['type' => 'mariadb', 'version' => '10.6.21-MariaDB-ubu2204']));
        $this->assertNotNull(Prepare74::databaseTooOld(['type' => 'mariadb', 'version' => '10.5.9-MariaDB']));
        $this->assertNotNull(Prepare74::databaseTooOld(['type' => 'sqlsrv', 'version' => '12.00.6024']));
    }

    public function testTheCommandChangesNothingWithoutWrite(): void
    {
        if (!Prepare74::phpOk()) {
            $this->markTestSkipped('this PHP is older than 8.3');
        }
        $path = $this->dir . '/composer.json';
        $before = Prepare74::encode($this->boilerplate73());
        file_put_contents($path, $before);

        $this->pending('exment:prepare-74', ['--path' => $path])
            ->expectsOutputToContain('php artisan exment:prepare-74 --write')
            ->expectsOutputToContain('directorytree/ldaprecord-laravel')
            ->assertExitCode(0)
            ->run();
        $this->assertSame($before, file_get_contents($path));
        $this->assertSame([$path], glob($this->dir . '/*'), 'no copy made');
    }

    public function testTheCommandWritesWithACopy(): void
    {
        if (!Prepare74::phpOk()) {
            $this->markTestSkipped('this PHP is older than 8.3');
        }
        $path = $this->dir . '/composer.json';
        $before = Prepare74::encode($this->boilerplate73());
        file_put_contents($path, $before);

        $this->pending('exment:prepare-74', ['--path' => $path, '--write' => true])
            ->expectsOutputToContain('composer update -W')
            ->assertExitCode(0)
            ->run();
        $json = json_decode(strval(file_get_contents($path)), true);
        $this->assertSame('^13.0', $json['require']['laravel/framework']);
        $this->assertSame('^8.0', $json['require']['exceedone/exment']);
        $copies = glob($path . '.before-8.0-*') ?: [];
        $this->assertCount(1, $copies);
        $this->assertSame($before, file_get_contents($copies[0]), 'the copy is the composer.json before');

        // again: nothing to change, nothing written
        $this->pending('exment:prepare-74', ['--path' => $path, '--write' => true])
            ->expectsOutputToContain('nothing to change')
            ->assertExitCode(0)
            ->run();
        $this->assertCount(1, glob($path . '.before-8.0-*') ?: []);
    }

    public function testTheNameOf80WorksToo(): void
    {
        $commands = \Illuminate\Support\Facades\Artisan::all();
        $this->assertArrayHasKey('exment:prepare-74', $commands);
        $this->assertArrayHasKey('exment:prepare-80', $commands);
        $this->assertSame(get_class($commands['exment:prepare-74']), get_class($commands['exment:prepare-80']));
    }

    public function testAComposerJsonWrittenFor74GetsTo80(): void
    {
        // 7.3.9 wrote "^7.4" (the next major version is released as 8.0): set to "^8.0" again
        $json = Prepare74::apply($this->boilerplate73(), Prepare74::plan($this->boilerplate73()));
        $json['require']['exceedone/exment'] = '^7.4';
        $plan = Prepare74::plan($json);
        $this->assertSame([['section' => 'require', 'package' => 'exceedone/exment', 'from' => '^7.4', 'to' => '^8.0']], $plan['changes']);
        $this->assertSame([], $plan['removes']);
        $this->assertSame('^8.0', Prepare74::apply($json, $plan)['require']['exceedone/exment']);
    }

    public function testSamlGetsPhpSaml4(): void
    {
        // exment-boilerplate 7.3 has aacotroneo/laravel-saml2 (php-saml 3); 8.0 has onelogin/php-saml ^4.6
        $json73 = $this->boilerplate73();
        $json73['require']['aacotroneo/laravel-saml2'] = '2.1';
        $plan = Prepare74::plan($json73);
        $this->assertContains(['section' => 'require', 'package' => 'aacotroneo/laravel-saml2'], $plan['removes']);
        $this->assertContains(['section' => 'require', 'package' => 'onelogin/php-saml', 'from' => '', 'to' => '^4.6'], $plan['changes']);
        $this->assertNotContains('aacotroneo/laravel-saml2', $plan['added']);

        $json = Prepare74::apply($json73, $plan);
        $this->assertArrayNotHasKey('aacotroneo/laravel-saml2', $json['require']);
        $this->assertSame('^4.6', $json['require']['onelogin/php-saml']);
        $this->assertSame(['changes' => [], 'removes' => []], array_intersect_key(Prepare74::plan($json), ['changes' => 1, 'removes' => 1]), 'run again: nothing more to change');

        $lines = Prepare74::commands($plan);
        $this->assertSame('composer remove --no-update dms/phpunit-arraysubset-asserts aacotroneo/laravel-saml2', $lines[0]);
        $this->assertStringContainsString('"onelogin/php-saml:^4.6"', $lines[1]);

        // an older php-saml written by the site: set to ^4.6
        $json73 = $this->boilerplate73();
        $json73['require']['onelogin/php-saml'] = '^3.4';
        $this->assertContains(['section' => 'require', 'package' => 'onelogin/php-saml', 'from' => '^3.4', 'to' => '^4.6'], Prepare74::plan($json73)['changes']);

        // no SAML: nothing about it
        $plan = Prepare74::plan($this->boilerplate73());
        $this->assertNotContains('onelogin/php-saml', array_column($plan['changes'], 'package'));
    }

    public function testTheCommandWritesSaml(): void
    {
        if (!Prepare74::phpOk()) {
            $this->markTestSkipped('this PHP is older than 8.3');
        }
        $path = $this->dir . '/composer.json';
        $json73 = $this->boilerplate73();
        $json73['require']['aacotroneo/laravel-saml2'] = '2.1';
        file_put_contents($path, Prepare74::encode($json73));

        $this->pending('exment:prepare-74', ['--path' => $path, '--write' => true])
            ->expectsOutputToContain('SAML: aacotroneo/laravel-saml2 is taken out and onelogin/php-saml ^4.6 is used')
            ->assertExitCode(0)
            ->run();
        $json = json_decode(strval(file_get_contents($path)), true);
        $this->assertArrayNotHasKey('aacotroneo/laravel-saml2', $json['require']);
        $this->assertSame('^4.6', $json['require']['onelogin/php-saml']);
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
