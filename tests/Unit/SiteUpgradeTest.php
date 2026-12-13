<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Update\SiteUpgrade;
use Exceedone\Exment\Services\Update\UpgradeRunner;
use Illuminate\Testing\PendingCommand;

/**
 * php artisan exment:upgrade: composer.json made ready for the newest version of the line (only
 * what is needed, the rest of the file as it is), the checks before anything is changed, and the
 * order of the steps. composer is never run here: the runner of the tests records the calls.
 */
class SiteUpgradeTest extends UnitTestBase
{
    /** @var string */
    protected $dir;

    /** @var SiteUpgradeTestRunner */
    protected $runner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exment-upgrade-' . uniqid();
        mkdir($this->dir . DIRECTORY_SEPARATOR . 'vendor', 0700, true);
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.phar', '');
        SiteUpgrade::$basePathForTest = $this->dir;
        SiteUpgrade::$storagePathForTest = $this->dir . DIRECTORY_SEPARATOR . 'storage';
        config(['exment.upgrade_command' => true, 'exment.composer_path' => $this->dir . DIRECTORY_SEPARATOR . 'composer.phar']);

        $this->runner = new SiteUpgradeTestRunner();
        $this->app->instance(UpgradeRunner::class, $this->runner);
    }

    protected function tearDown(): void
    {
        SiteUpgrade::$basePathForTest = null;
        SiteUpgrade::$storagePathForTest = null;
        $this->removeDir($this->dir);
        parent::tearDown();
    }

    protected function removeDir(string $dir): void
    {
        if (!is_dir($dir) || !str_contains($dir, 'exment-upgrade-')) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /** the composer.json of exment-boilerplate 7.2 of 2026-12-10 (aacotroneo/laravel-saml2, onelogin/php-saml ^3.11, laravel/pint ^1.18, exceedone/exment ^7.0) */
    protected function boilerplate72(): string
    {
        return <<<'JSON'
{
    "name": "laravel/laravel",
    "type": "project",
    "keywords": ["framework", "laravel"],
    "require": {
        "onelogin/php-saml": "^3.11",
        "php": "^8.2",
        "aacotroneo/laravel-saml2": "2.1",
        "composer/composer": "^2.7",
        "exceedone/exment": "^7.0",
        "exceedone/exment-admin-core": "^1.0",
        "kylekatarnls/update-helper": "^1.2",
        "laravel/framework": "^12.0",
        "laravel/socialite": "^5.20",
        "phpseclib/phpseclib": "^3.0"
    },
    "require-dev": {
        "fakerphp/faker": "^1.23",
        "laravel/pint": "^1.18",
        "phpunit/phpunit": "^10.5"
    },
    "scripts": {
        "post-autoload-dump": [
            "Illuminate\\Foundation\\ComposerScripts::postAutoloadDump",
            "@php artisan package:discover --ansi"
        ]
    },
    "config": {
        "allow-plugins": {
            "kylekatarnls/update-helper": true,
            "php-http/discovery": true
        }
    }
}

JSON;
    }

    /** the composer.json of the zip of exment.net (laravel/pint ^1.24, config.platform.php 8.2.0, no allow-plugins) */
    protected function zip(): string
    {
        return <<<'JSON'
{
    "name": "laravel/laravel",
    "type": "project",
    "require": {
        "php": "^8.2",
        "exceedone/exment": "v7.2.14",
        "laravel/framework": "^12.0"
    },
    "require-dev": {
        "laravel/pint": "^1.24"
    },
    "config": {
        "optimize-autoloader": true,
        "platform": {
            "php": "8.2.0"
        },
        "audit": {
            "ignore": ["PKSA-aaaa-bbbb-cccc"]
        }
    }
}

JSON;
    }

    /** a composer.json of 7.2 with nothing that stops the update but the old version of Exment */
    protected function clean72(): string
    {
        return <<<'JSON'
{
    "require": {
        "php": "^8.2",
        "exceedone/exment": "^7.0",
        "exceedone/exment-admin-core": "^1.0",
        "onelogin/php-saml": "^4.6",
        "robrichards/xmlseclibs": "^4.0.2"
    },
    "config": {
        "audit": {
            "ignore": {
                "PKSA-2q83-1815-s24b": "tcpdf 6"
            }
        },
        "allow-plugins": {
            "kylekatarnls/update-helper": false
        }
    }
}

JSON;
    }

    /**
     * @return array<mixed>
     */
    protected function upgraded(string $contents): array
    {
        $new = SiteUpgrade::apply($contents, SiteUpgrade::changes(json_decode($contents, true)));
        $this->assertIsString($new);
        $json = json_decode($new, true);
        $this->assertIsArray($json);
        // run again: nothing more to change
        $this->assertSame([], SiteUpgrade::changes($json));
        $this->assertSame($new, SiteUpgrade::apply($new, []));
        return $json;
    }

    public function testTheBoilerplate72(): void
    {
        $json = $this->upgraded($this->boilerplate72());

        $this->assertArrayNotHasKey('aacotroneo/laravel-saml2', $json['require']);
        $this->assertArrayNotHasKey('laravel/pint', $json['require-dev']);
        $this->assertSame(SiteUpgrade::EXMENT, $json['require']['exceedone/exment']);
        $this->assertSame('^4.6', $json['require']['onelogin/php-saml']);
        $this->assertSame('^4.0.2', $json['require']['robrichards/xmlseclibs']);
        $this->assertArrayHasKey(SiteUpgrade::AUDIT_IGNORE, $json['config']['audit']['ignore']);
        // the choice of the site is kept
        $this->assertTrue($json['config']['allow-plugins']['kylekatarnls/update-helper']);
        $this->assertTrue($json['config']['allow-plugins']['php-http/discovery']);
        // the rest stays as it is
        $this->assertSame('^5.20', $json['require']['laravel/socialite']);
        $this->assertSame('^10.5', $json['require-dev']['phpunit/phpunit']);
        $new = SiteUpgrade::apply($this->boilerplate72(), SiteUpgrade::changes(json_decode($this->boilerplate72(), true)));
        $this->assertStringContainsString('"keywords": ["framework", "laravel"],', strval($new));
    }

    public function testTheZip(): void
    {
        $json = $this->upgraded($this->zip());

        $this->assertArrayNotHasKey('laravel/pint', $json['require-dev']);
        $this->assertSame(SiteUpgrade::EXMENT, $json['require']['exceedone/exment']);
        // a list stays a list, with the advisory the site had
        $this->assertSame(['PKSA-aaaa-bbbb-cccc', SiteUpgrade::AUDIT_IGNORE], $json['config']['audit']['ignore']);
        $this->assertFalse($json['config']['allow-plugins']['kylekatarnls/update-helper']);
        $this->assertTrue($json['config']['optimize-autoloader']);
    }

    public function testAClean72(): void
    {
        $changes = SiteUpgrade::changes(json_decode($this->clean72(), true));
        $this->assertCount(1, $changes);
        $this->assertSame('exceedone/exment', $changes[0]['name']);
        $this->upgraded($this->clean72());
    }

    public function testAnUpgradedOneIsNotChanged(): void
    {
        $once = SiteUpgrade::apply($this->boilerplate72(), SiteUpgrade::changes(json_decode($this->boilerplate72(), true)));
        $this->assertIsString($once);
        $this->assertSame([], SiteUpgrade::changes(json_decode($once, true)));
        $this->assertSame($once, SiteUpgrade::apply($once, SiteUpgrade::changes(json_decode($once, true))));
    }

    public function testTheConstraints(): void
    {
        // the 7.2 line: ~7.2.15 (>=7.2.15 <7.3.0)
        $this->assertSame('~7.2.15', SiteUpgrade::EXMENT);
        $this->assertTrue(SiteUpgrade::needsConstraint('v7.2.14', '~7.2.15'));
        $this->assertTrue(SiteUpgrade::needsConstraint('7.2.13', '~7.2.15'));
        $this->assertTrue(SiteUpgrade::needsConstraint('^7.0', '~7.2.15'));
        $this->assertTrue(SiteUpgrade::needsConstraint('^7.2', '~7.2.15'));
        $this->assertTrue(SiteUpgrade::needsConstraint('~7.2', '~7.2.15'));
        $this->assertTrue(SiteUpgrade::needsConstraint('~7.2.14', '~7.2.15'));
        $this->assertTrue(SiteUpgrade::needsConstraint('*', '~7.2.15'));
        $this->assertFalse(SiteUpgrade::needsConstraint('~7.2.15', '~7.2.15'));
        $this->assertFalse(SiteUpgrade::needsConstraint('~7.2.16', '~7.2.15'));
        $this->assertFalse(SiteUpgrade::needsConstraint('dev-develop/7.2.12', '~7.2.15'));
        // what is set never takes 7.3 (it needs the steps of its manual)
        $parser = new \Composer\Semver\VersionParser();
        $this->assertTrue($parser->parseConstraints(SiteUpgrade::EXMENT)->matches(new \Composer\Semver\Constraint\Constraint('==', $parser->normalize('7.2.99'))));
        $this->assertFalse($parser->parseConstraints(SiteUpgrade::EXMENT)->matches(new \Composer\Semver\Constraint\Constraint('==', $parser->normalize('7.3.0'))));
        $this->assertTrue(SiteUpgrade::needsConstraint('^3.11', '^4.6'));
        $this->assertFalse(SiteUpgrade::needsConstraint('^4.7', '^4.6'));
    }

    public function testTheDiff(): void
    {
        $diff = SiteUpgrade::diff("{\n    \"a\": 1,\n    \"b\": 2,\n    \"c\": 3\n}\n", "{\n    \"a\": 1,\n    \"c\": 3\n}\n");
        $this->assertSame(['      "a": 1,', '-     "b": 2,', '      "c": 3'], $diff);
    }

    public function testTheChecks(): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate72());
        $this->assertSame([], SiteUpgrade::checks($this->runner));

        $problems = SiteUpgrade::checks($this->runner, '8.1.0');
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('8.1.0', $problems[0][0]);

        $this->runner->versionCode = 1;
        $this->assertCount(1, SiteUpgrade::checks($this->runner));
    }

    public function testOffBySetting(): void
    {
        config(['exment.upgrade_command' => false]);
        $this->assertFalse(SiteUpgrade::enabled());

        // not set: off where the update button is off (a SaaS)
        config(['exment.upgrade_command' => null, 'exment.pending_update_button' => false]);
        $this->assertFalse(SiteUpgrade::enabled());
        config(['exment.pending_update_button' => true]);
        $this->assertTrue(SiteUpgrade::enabled());
    }

    public function testTheCommandRefusesWhenOff(): void
    {
        config(['exment.upgrade_command' => false]);
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate72());

        $this->pending(['--force' => true])->expectsOutputToContain('EXMENT_UPGRADE_COMMAND=false')->assertExitCode(1)->run();

        $this->assertSame([], $this->runner->calls);
        $this->assertSame($this->boilerplate72(), file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json'));
    }

    public function testTheDryRunChangesNothing(): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate72());

        $this->pending(['--dry-run' => true])
            ->expectsOutputToContain('-         "aacotroneo/laravel-saml2": "2.1",')
            ->expectsOutputToContain('composer update -W')
            ->assertExitCode(0)
            ->run();

        $this->assertSame([], $this->runner->calls);
        $this->assertSame($this->boilerplate72(), file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json'));
        $this->assertDirectoryDoesNotExist(SiteUpgrade::storagePath());
    }

    public function testFailedChecksChangeNothing(): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate72());
        $this->runner->versionCode = 1;

        $this->pending(['--force' => true])->expectsOutputToContain('composer could not be run')->assertExitCode(1)->run();

        $this->assertSame([], $this->runner->calls);
        $this->assertSame($this->boilerplate72(), file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json'));
        $this->assertDirectoryDoesNotExist(SiteUpgrade::storagePath());
    }

    public function testTheSteps(): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate72());
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.lock', '{"packages": [{"name": "exceedone/exment", "version": "v7.2.14"}]}');

        $this->pending(['--force' => true])->expectsOutputToContain('v7.2.14 -> v9.9.9')->assertExitCode(0)->run();

        $this->assertSame(['down', 'backup', 'composer', 'update', 'up'], $this->runner->calls);
        $json = json_decode(strval(file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json')), true);
        $this->assertSame(SiteUpgrade::EXMENT, $json['require']['exceedone/exment']);
        // the copies before
        $copies = glob(SiteUpgrade::storagePath() . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'composer.*') ?: [];
        $this->assertCount(2, $copies);
        foreach ($copies as $copy) {
            if (basename($copy) === 'composer.json') {
                $this->assertSame($this->boilerplate72(), file_get_contents($copy));
            }
        }
    }

    /**
     * A site that got the new Exment with a plain "composer update" (Exment has no "conflict" on the
     * SAML libraries): Exment is the newest of the line, composer.json still has
     * aacotroneo/laravel-saml2 and onelogin/php-saml ^3.11, so the SAML login is stopped. The
     * command takes aacotroneo out and requires onelogin/php-saml ^4.6 and robrichards/xmlseclibs ^4.0.2.
     */
    public function testExmentNewButTheSamlLibrariesOld(): void
    {
        $lock = '{"packages": [{"name": "exceedone/exment", "version": "v7.2.15"}, {"name": "onelogin/php-saml", "version": "3.11.1"}, {"name": "robrichards/xmlseclibs", "version": "3.1.5"}, {"name": "aacotroneo/laravel-saml2", "version": "2.1.0"}]}';
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate72());
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.lock', $lock);
        $this->runner->lockAfter = '{"packages": [{"name": "exceedone/exment", "version": "v7.2.15"}, {"name": "onelogin/php-saml", "version": "4.6.0"}, {"name": "robrichards/xmlseclibs", "version": "4.0.2"}]}';

        $this->pending(['--dry-run' => true])
            ->expectsOutputToContain('aacotroneo/laravel-saml2 taken out')
            ->expectsOutputToContain('onelogin/php-saml ^3.11 -> ^4.6')
            ->expectsOutputToContain('robrichards/xmlseclibs ^4.0.2')
            ->assertExitCode(0)
            ->run();
        $this->assertSame([], $this->runner->calls);

        $this->pending(['--force' => true])
            ->expectsOutputToContain('composer.json and the packages were updated')
            ->assertExitCode(0)
            ->run();

        $this->assertSame(['down', 'backup', 'composer', 'update', 'up'], $this->runner->calls);
        $json = json_decode(strval(file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json')), true);
        $this->assertArrayNotHasKey('aacotroneo/laravel-saml2', $json['require']);
        $this->assertSame('^4.6', $json['require']['onelogin/php-saml']);
        $this->assertSame('^4.0.2', $json['require']['robrichards/xmlseclibs']);
        $this->assertSame(SiteUpgrade::EXMENT, $json['require']['exceedone/exment']);
        // run again: nothing more to change in composer.json
        $this->assertSame([], SiteUpgrade::changes($json));
    }

    public function testWithoutATerminalItAsksForForce(): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate739());
        \Exceedone\Exment\Console\UpgradeCommand::$stdinIsTerminalForTest = false;
        try {
            $this->pending([])->expectsOutputToContain('Run again with --force to proceed without the question.')->assertExitCode(1)->run();
        } finally {
            \Exceedone\Exment\Console\UpgradeCommand::$stdinIsTerminalForTest = null;
        }
        $this->assertSame([], $this->runner->calls);
        $this->assertSame($this->boilerplate739(), file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json'));
    }

    public function testTheCommandShownHasForce(): void
    {
        $this->assertSame('php artisan exment:upgrade --force', \Exceedone\Exment\Services\Update\UpgradeHint::COMMAND);
        $this->assertStringContainsString('composer update && php artisan exment:update --force', \Exceedone\Exment\Services\Update\UpgradeHint::FALLBACK);
    }

    public function testNoBackup(): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate72());

        $this->pending(['--force' => true, '--no-backup' => true])->assertExitCode(0)->run();

        $this->assertSame(['down', 'composer', 'update', 'up'], $this->runner->calls);
    }

    public function testAFailedComposerPutsTheFilesBack(): void
    {
        $lock = '{"packages": [{"name": "exceedone/exment", "version": "v7.2.14"}]}';
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate72());
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.lock', $lock);
        $this->runner->composerCode = 2;

        $this->pending(['--force' => true])->expectsOutputToContain('composer install')->assertExitCode(1)->run();

        $this->assertSame(['down', 'backup', 'composer', 'up'], $this->runner->calls);
        $this->assertSame($this->boilerplate72(), file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json'));
        $this->assertSame($lock, file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.lock'));
    }

    public function testAFailedBackupStopsBeforeComposer(): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate72());
        $this->runner->backupFails = true;

        $this->pending(['--force' => true])->assertExitCode(1)->run();

        $this->assertSame(['down', 'backup', 'up'], $this->runner->calls);
        $this->assertSame($this->boilerplate72(), file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json'));
    }

    public function testAFailedUpdateIsTold(): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'composer.json', $this->boilerplate72());
        $this->runner->updateCode = 1;

        $this->pending(['--force' => true])->expectsOutputToContain('exment:update --force')->assertExitCode(1)->run();

        $this->assertSame(['down', 'backup', 'composer', 'update', 'up'], $this->runner->calls);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function pending(array $parameters): PendingCommand
    {
        $pending = $this->artisan('exment:upgrade', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        return $pending;
    }
}

/**
 * The runner of the tests: records the calls, runs nothing.
 */
class SiteUpgradeTestRunner extends UpgradeRunner
{
    /** @var string[] */
    public $calls = [];
    public int $versionCode = 0;
    public int $composerCode = 0;
    public int $updateCode = 0;
    public bool $backupFails = false;
    /** composer.lock after composer update (null: exceedone/exment v9.9.9) */
    public ?string $lockAfter = null;

    public function run(array $command, array $env = [], ?callable $output = null, ?int $timeout = 7200): int
    {
        if (in_array('--version', $command, true)) {
            return $this->versionCode;
        }
        if (in_array('exment:update', $command, true)) {
            $this->calls[] = 'update';
            return $this->updateCode;
        }
        if (in_array('update', $command, true)) {
            $this->calls[] = 'composer';
            // composer changes composer.lock (and may stop in the middle)
            file_put_contents(SiteUpgrade::basePath('composer.lock'), $this->lockAfter ?? '{"packages": [{"name": "exceedone/exment", "version": "v9.9.9"}]}');
            return $this->composerCode;
        }
        $this->calls[] = implode(' ', $command);
        return 0;
    }

    public function artisan(string $command): int
    {
        $this->calls[] = $command;
        return 0;
    }

    public function backup(): ?string
    {
        $this->calls[] = 'backup';
        if ($this->backupFails) {
            throw new \RuntimeException('the backup failed');
        }
        return null;
    }
}
