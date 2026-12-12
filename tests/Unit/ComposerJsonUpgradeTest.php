<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Installer\ComposerJsonUpgrade;

/**
 * exment:update makes the site's composer.json ready for 8.0 after the update from 7.3 (what
 * exment:prepare-74 of 7.3 did), only when it is not ready: once, with a copy; run again, nothing.
 */
class ComposerJsonUpgradeTest extends UnitTestBase
{
    /** @var string */
    protected $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/exment-composer-upgrade-' . uniqid();
        mkdir($this->dir);
        ComposerJsonUpgrade::$pathForTest = $this->dir . '/composer.json';
    }

    protected function tearDown(): void
    {
        ComposerJsonUpgrade::$pathForTest = null;
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * A site of 7.3 whose composer.json got only what stops "composer update -W" for 8.0 (Laravel 13
     * and the rest), with what composer lets stay.
     */
    protected function updatedFrom73(): string
    {
        return <<<'JSON'
{
    "name": "laravel/laravel",
    "type": "project",
    "require": {
        "php": "^8.3",
        "aacotroneo/laravel-saml2": "2.1",
        "dms/phpunit-arraysubset-asserts": "^0.5.0",
        "exceedone/exment": "^8.0",
        "exceedone/exment-admin-core": "^3.0",
        "laravel/framework": "^13.0",
        "onelogin/php-saml": "^3.11"
    },
    "require-dev": {
        "phpunit/phpunit": "^12.5"
    },
    "repositories": {},
    "scripts": {
        "post-autoload-dump": [
            "Illuminate\\Foundation\\ComposerScripts::postAutoloadDump",
            "@php artisan package:discover --ansi"
        ],
        "pre-package-uninstall": [
            "Illuminate\\Foundation\\ComposerScripts::prePackageUninstall",
            "Exceedone\\Exment\\Removed\\ComposerHooks::prePackageUninstall"
        ]
    },
    "config": {
        "optimize-autoloader": true,
        "platform": {
            "php": "8.2.0"
        }
    }
}

JSON;
    }

    /** the composer.json of exment-boilerplate 8.0 (the parts read here) */
    protected function boilerplate80(): string
    {
        return <<<'JSON'
{
    "name": "laravel/laravel",
    "require": {
        "php": "^8.3",
        "exceedone/exment": "^8.0",
        "laravel/framework": "^13.0",
        "onelogin/php-saml": "^4.6"
    },
    "require-dev": {
        "phpunit/phpunit": "^12.5"
    },
    "scripts": {
        "post-update-cmd": [
            "@php artisan vendor:publish --tag=laravel-assets --ansi --force"
        ]
    },
    "config": {
        "platform": {
            "php": "8.3.0"
        }
    }
}

JSON;
    }

    public function testThePlan(): void
    {
        $plan = ComposerJsonUpgrade::plan((array) json_decode($this->updatedFrom73(), true));
        $short = array_map(fn ($c) => [$c['kind'], $c['section'], $c['name'], $c['from'], $c['to']], $plan);
        $this->assertSame([
            ['script', 'scripts', 'pre-package-uninstall', 'Exceedone\\Exment\\Removed\\ComposerHooks::prePackageUninstall', null],
            ['remove', 'require', 'aacotroneo/laravel-saml2', '2.1', null],
            ['remove', 'require', 'dms/phpunit-arraysubset-asserts', '^0.5.0', null],
            ['require', 'require', 'onelogin/php-saml', '^3.11', '^4.6'],
            ['platform', 'config', 'platform.php', '8.2.0', '8.3.0'],
        ], $short);
    }

    public function testApplyChangesOnlyThoseParts(): void
    {
        $before = $this->updatedFrom73();
        $after = ComposerJsonUpgrade::apply($before, ComposerJsonUpgrade::plan((array) json_decode($before, true)));
        $this->assertNotNull($after);
        $json = (array) json_decode($after, true);

        $this->assertArrayNotHasKey('aacotroneo/laravel-saml2', $json['require']);
        $this->assertArrayNotHasKey('dms/phpunit-arraysubset-asserts', $json['require']);
        $this->assertSame('^4.6', $json['require']['onelogin/php-saml']);
        $this->assertSame('8.3.0', $json['config']['platform']['php']);
        $this->assertTrue($json['config']['optimize-autoloader']);
        // the hook of Laravel (its class is there) stays, the one of a class that is gone does not
        $this->assertSame(['Illuminate\\Foundation\\ComposerScripts::prePackageUninstall'], $json['scripts']['pre-package-uninstall']);
        $this->assertSame(['Illuminate\\Foundation\\ComposerScripts::postAutoloadDump', '@php artisan package:discover --ansi'], $json['scripts']['post-autoload-dump']);
        $this->assertSame('^8.0', $json['require']['exceedone/exment']);
        // the rest of the file as it was: an empty object stays an object
        $this->assertStringContainsString('"repositories": {}', $after);

        $this->assertSame([], ComposerJsonUpgrade::plan($json), 'nothing more to change');
    }

    public function testTheHookThatStaysIsWrittenOneItemALine(): void
    {
        $before = $this->updatedFrom73();
        $after = ComposerJsonUpgrade::apply($before, ComposerJsonUpgrade::plan((array) json_decode($before, true)));
        $this->assertNotNull($after);
        // as composer itself writes composer.json, not ["..."] on one line
        $this->assertStringContainsString(
            "        \"pre-package-uninstall\": [\n"
            . "            \"Illuminate\\\\Foundation\\\\ComposerScripts::prePackageUninstall\"\n"
            . "        ]\n",
            $after
        );
        $this->assertStringNotContainsString('": ["', $after);
        // the lists that were not changed stay as they were
        $this->assertStringContainsString(
            "        \"post-autoload-dump\": [\n"
            . "            \"Illuminate\\\\Foundation\\\\ComposerScripts::postAutoloadDump\",\n"
            . "            \"@php artisan package:discover --ansi\"\n"
            . "        ],\n",
            $after
        );
    }

    public function testMultilineKeepsTheIndentAndTheNewlineOfTheFile(): void
    {
        $contents = "{\r\n  \"scripts\": {\r\n    \"pre-package-uninstall\": [\"A\\\\B::c\", \"x [y], \\\"z\\\"\"],\r\n    \"other\": [\"d\"]\r\n  }\r\n}\r\n";
        $result = ComposerJsonUpgrade::multiline($contents, 'pre-package-uninstall');
        $this->assertSame(
            "{\r\n  \"scripts\": {\r\n    \"pre-package-uninstall\": [\r\n      \"A\\\\B::c\",\r\n      \"x [y], \\\"z\\\"\"\r\n    ],\r\n    \"other\": [\"d\"]\r\n  }\r\n}\r\n",
            $result
        );
        $this->assertSame(json_decode($contents, true), json_decode($result, true));
        // already one item a line: nothing to do
        $this->assertSame($result, ComposerJsonUpgrade::multiline($result, 'pre-package-uninstall'));
    }

    public function testAHookWithOnlyMissingClassesIsTakenOut(): void
    {
        $contents = <<<'JSON'
{
    "require": {
        "exceedone/exment": "^8.0"
    },
    "scripts": {
        "pre-package-uninstall": "Exceedone\\Exment\\Removed\\ComposerHooks::prePackageUninstall",
        "post-update-cmd": [
            "@php artisan vendor:publish --tag=laravel-assets --ansi --force"
        ]
    }
}

JSON;
        $plan = ComposerJsonUpgrade::plan((array) json_decode($contents, true));
        $this->assertCount(1, $plan);
        $after = ComposerJsonUpgrade::apply($contents, $plan);
        $this->assertNotNull($after);
        $json = (array) json_decode($after, true);
        $this->assertArrayNotHasKey('pre-package-uninstall', $json['scripts']);
        $this->assertArrayHasKey('post-update-cmd', $json['scripts']);
    }

    public function testWhatIsAMissingCallback(): void
    {
        $this->assertTrue(ComposerJsonUpgrade::isMissingCallback('Exceedone\\Exment\\Removed\\ComposerHooks::prePackageUninstall'));
        $this->assertTrue(ComposerJsonUpgrade::isMissingCallback('Illuminate\\Foundation\\ComposerScripts::noSuchMethod'));
        $this->assertFalse(ComposerJsonUpgrade::isMissingCallback('Illuminate\\Foundation\\ComposerScripts::prePackageUninstall'));
        $this->assertFalse(ComposerJsonUpgrade::isMissingCallback('@php artisan package:discover --ansi'));
        $this->assertFalse(ComposerJsonUpgrade::isMissingCallback('php -r "echo 1;"'));
        $this->assertFalse(ComposerJsonUpgrade::isMissingCallback('@clear-compiled'));
    }

    public function testPhpSamlAndPlatform(): void
    {
        $this->assertFalse(ComposerJsonUpgrade::allowsPhpSaml4('^3.11'));
        $this->assertFalse(ComposerJsonUpgrade::allowsPhpSaml4('3.*'));
        $this->assertFalse(ComposerJsonUpgrade::allowsPhpSaml4('~4.3.0'));
        $this->assertFalse(ComposerJsonUpgrade::allowsPhpSaml4('4.5.*'));
        $this->assertTrue(ComposerJsonUpgrade::allowsPhpSaml4('^4.3'));
        $this->assertTrue(ComposerJsonUpgrade::allowsPhpSaml4('^4.6'));
        $this->assertTrue(ComposerJsonUpgrade::allowsPhpSaml4('^3.11|^4.3'));
        $this->assertTrue(ComposerJsonUpgrade::allowsPhpSaml4('*'));

        $this->assertTrue(ComposerJsonUpgrade::platformPhpTooOld('8.2.0'));
        $this->assertTrue(ComposerJsonUpgrade::platformPhpTooOld('8.2'));
        $this->assertFalse(ComposerJsonUpgrade::platformPhpTooOld('8.3'));
        $this->assertFalse(ComposerJsonUpgrade::platformPhpTooOld('8.4.1'));

        // aacotroneo/laravel-saml2 without onelogin/php-saml in composer.json: php-saml 4.6 is added
        $plan = ComposerJsonUpgrade::plan(['require' => ['aacotroneo/laravel-saml2' => '2.1']]);
        $this->assertContains(['kind' => 'require', 'section' => 'require', 'name' => 'onelogin/php-saml', 'from' => '', 'to' => '^4.6'], $plan);
        // no SAML: nothing about it
        $this->assertSame([], ComposerJsonUpgrade::plan(['require' => ['exceedone/exment' => '^8.0']]));
    }

    public function testRunOnceThenNothing(): void
    {
        $path = strval(ComposerJsonUpgrade::$pathForTest);
        $before = $this->updatedFrom73();
        file_put_contents($path, $before);

        $lines = ComposerJsonUpgrade::run();
        $texts = implode("\n", array_column($lines, 1));
        $this->assertSame([], array_filter($lines, fn ($l) => $l[0] === 'warn'), $texts);
        $this->assertStringContainsString('ComposerHooks::prePackageUninstall" taken out', $texts);
        $this->assertStringContainsString('aacotroneo/laravel-saml2 taken out', $texts);
        $this->assertStringContainsString('the copy before', $texts);
        $this->assertStringContainsString('composer update -W', $texts);

        $copies = glob($path . '.before-8.0-*') ?: [];
        $this->assertCount(1, $copies);
        $this->assertSame($before, file_get_contents($copies[0]), 'the copy is the composer.json before');
        $after = strval(file_get_contents($path));
        $this->assertNotSame($before, $after);

        // again: nothing to do, nothing written, no other copy
        $this->assertSame([], ComposerJsonUpgrade::run());
        $this->assertSame($after, file_get_contents($path));
        $this->assertCount(1, glob($path . '.before-8.0-*') ?: []);
    }

    public function testAReadySiteIsNotTouched(): void
    {
        $path = strval(ComposerJsonUpgrade::$pathForTest);
        file_put_contents($path, $this->boilerplate80());

        $this->assertSame([], ComposerJsonUpgrade::run());
        $this->assertSame($this->boilerplate80(), file_get_contents($path));
        $this->assertSame([$path], glob($this->dir . '/*'), 'no copy made');
    }

    public function testNoComposerJson(): void
    {
        $this->assertSame([], ComposerJsonUpgrade::run(), 'no composer.json: nothing');
    }

    public function testNotJsonIsToldAndNotChanged(): void
    {
        file_put_contents(strval(ComposerJsonUpgrade::$pathForTest), '{ not json');
        $this->assertSame(['warn'], array_column(ComposerJsonUpgrade::run(), 0), 'not JSON: told, not changed');
        $this->assertSame('{ not json', file_get_contents(strval(ComposerJsonUpgrade::$pathForTest)));
    }

    public function testTheTestsDoNotTouchTheComposerJsonOfTheSite(): void
    {
        ComposerJsonUpgrade::$pathForTest = null;
        $this->assertNull(ComposerJsonUpgrade::path());
        $this->assertSame([], ComposerJsonUpgrade::run());
    }
}
