<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\Installer\ComposerJsonUpgrade;
use Illuminate\Testing\PendingCommand;

/**
 * exment:update makes the composer.json ready for 8.0 after the update from 7.3 (ComposerJsonUpgrade),
 * tells what it changed, and changes nothing the second time.
 */
class UpdateComposerJsonTest extends FeatureTestBase
{
    /** @var string */
    protected $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/exment-update-composer-' . uniqid();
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

    public function testExmentUpdateTakesOutTheHookOfARemovedClassOnce(): void
    {
        $path = strval(ComposerJsonUpgrade::$pathForTest);
        file_put_contents($path, <<<'JSON'
{
    "require": {
        "exceedone/exment": "^8.0"
    },
    "scripts": {
        "pre-package-uninstall": [
            "Exceedone\\Exment\\Removed\\ComposerHooks::prePackageUninstall"
        ]
    }
}

JSON);

        $pending = $this->artisan('exment:update', ['--force' => true]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsOutputToContain('scripts.pre-package-uninstall')->assertExitCode(0)->run();

        $json = (array) json_decode(strval(file_get_contents($path)), true);
        $this->assertArrayNotHasKey('pre-package-uninstall', (array) ($json['scripts'] ?? []));
        $this->assertCount(1, glob($path . '.before-8.0-*') ?: []);

        // again: nothing about composer.json
        $after = file_get_contents($path);
        $pending = $this->artisan('exment:update', ['--force' => true]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->doesntExpectOutputToContain('composer.json:')->assertExitCode(0)->run();
        $this->assertSame($after, file_get_contents($path));
        $this->assertCount(1, glob($path . '.before-8.0-*') ?: []);
    }
}
