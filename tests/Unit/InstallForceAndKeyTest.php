<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Console\InstallCommand;
use Exceedone\Exment\Services\Installer\AppKey;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The install on a production site (migrate and db:seed with --force, a failure is an exit
 * code), and a site whose .env has no APP_KEY.
 */
class InstallForceAndKeyTest extends UnitTestBase
{
    protected function tearDown(): void
    {
        AppKey::$envWriter = null;
        AppKey::$installed = null;
        parent::tearDown();
    }

    /**
     * The key of a download zip: named by the line its .env has (EXMENT_SHIPPED_APP_KEY_SHA256).
     * A key made here, never a real one.
     *
     * @param array<int, array<string, string>> $written what is written to .env
     */
    private function zipKey(array &$written): string
    {
        $zipKey = 'base64:' . base64_encode(random_bytes(32));
        config(['app.key' => $zipKey, 'exment.shipped_app_key_sha256' => hash('sha256', $zipKey)]);
        AppKey::$envWriter = function (array $values) use (&$written) {
            $written[] = $values;
        };
        return $zipKey;
    }

    /**
     * @param array<string, int> $codes the exit code of each command
     * @param array<int, array{0: string, 1: array<string, mixed>}> $calls
     */
    private function command(array $codes, array &$calls): InstallCommand
    {
        $command = new class ($codes, $calls) extends InstallCommand {
            /** @var array<string, int> */
            public $codes;

            /** @var array<int, array{0: string, 1: array<string, mixed>}> */
            public $calls;

            /**
             * @param array<string, int> $codes
             * @param array<int, array{0: string, 1: array<string, mixed>}> $calls
             */
            public function __construct(array $codes, array &$calls)
            {
                parent::__construct();
                $this->codes = $codes;
                $this->calls = &$calls;
            }

            /**
             * @param mixed $command
             * @param array<string, mixed> $arguments
             */
            public function call($command, array $arguments = [])
            {
                $this->calls[] = [strval($command), $arguments];
                return $this->codes[strval($command)] ?? 0;
            }
        };
        $command->setLaravel(app());
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput()));
        return $command;
    }

    public function testMigrateAndSeedAreForced(): void
    {
        $calls = [];
        $this->assertSame(0, $this->command([], $calls)->initDatabase());
        $this->assertSame(['migrate', 'db:seed'], array_column($calls, 0));
        $this->assertTrue($calls[0][1]['--force']);
        $this->assertTrue($calls[1][1]['--force']);
    }

    public function testAFailedMigrateStopsWithItsCode(): void
    {
        $calls = [];
        $this->assertSame(1, $this->command(['migrate' => 1], $calls)->initDatabase());
        $this->assertSame(['migrate'], array_column($calls, 0), 'no seed without the tables');

        $calls = [];
        $this->assertSame(2, $this->command(['db:seed' => 2], $calls)->initDatabase());
    }

    public function testTheInstallScreenForcesTheKey(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Services/Installer/InstallingForm.php');
        $this->assertStringContainsString("\\Artisan::call('key:generate', ['--force' => true]);", $source);
    }

    public function testAMissingKeyIsMadeBeforeTheInstall(): void
    {
        $written = [];
        AppKey::$envWriter = function (array $values) use (&$written) {
            $written[] = $values;
        };
        $before = config('app.key');
        try {
            config(['app.key' => '']);
            $this->assertTrue(AppKey::ensure());
            $this->assertCount(1, $written);
            $this->assertMatchesRegularExpression('/^base64:[A-Za-z0-9+\/=]{40,}$/', $written[0]['APP_KEY']);
            $this->assertSame($written[0]['APP_KEY'], config('app.key'), 'this request too');

            // a key there: nothing
            $this->assertFalse(AppKey::ensure());
            $this->assertCount(1, $written);
        } finally {
            config(['app.key' => $before]);
        }
    }

    public function testTheKeyOfAZipIsReplacedBeforeTheInstall(): void
    {
        $before = [config('app.key'), config('exment.shipped_app_key_sha256')];
        try {
            $written = [];
            $zipKey = $this->zipKey($written);
            AppKey::$installed = fn () => false;
            $this->assertTrue(AppKey::needsNew());
            $this->assertTrue(AppKey::ensure());
            $this->assertCount(1, $written);
            $this->assertNotSame($zipKey, $written[0]['APP_KEY']);
            $this->assertSame($written[0]['APP_KEY'], config('app.key'), 'this request too');

            // the new key is the site's own: nothing more
            $this->assertFalse(AppKey::needsNew());
            $this->assertFalse(AppKey::ensure());
            $this->assertCount(1, $written);
        } finally {
            config(['app.key' => $before[0], 'exment.shipped_app_key_sha256' => $before[1]]);
        }
    }

    public function testTheKeyOfAZipIsKeptOnAnInstalledSite(): void
    {
        $before = [config('app.key'), config('exment.shipped_app_key_sha256')];
        try {
            $written = [];
            $zipKey = $this->zipKey($written);
            AppKey::$installed = fn () => true;
            // what is encrypted with it would not be read again: the security check tells (exment:app-key rotate)
            $this->assertFalse(AppKey::ensure());
            $this->assertSame([], $written);
            $this->assertSame($zipKey, config('app.key'));
        } finally {
            config(['app.key' => $before[0], 'exment.shipped_app_key_sha256' => $before[1]]);
        }
    }

    /**
     * @param bool $installed whether the site is installed
     */
    private function installCommand(bool $installed): InstallCommand
    {
        $command = new class ($installed) extends InstallCommand {
            /** @var bool */
            public $siteInstalled;

            public function __construct(bool $installed)
            {
                parent::__construct();
                $this->siteInstalled = $installed;
            }

            protected function installedAlready(): bool
            {
                return $this->siteInstalled;
            }
        };
        $command->setLaravel(app());
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput()));
        return $command;
    }

    private function renew(InstallCommand $command): void
    {
        $renew = new \ReflectionMethod($command, 'renewAppKey');
        $renew->invoke($command);
    }

    public function testTheInstallCommandReplacesTheKeyOfAZip(): void
    {
        $before = [config('app.key'), config('exment.shipped_app_key_sha256')];
        try {
            $written = [];
            $zipKey = $this->zipKey($written);
            $this->renew($this->installCommand(false));
            $this->assertCount(1, $written);
            $this->assertNotSame($zipKey, config('app.key'));

            // a site of its own key, or installed already: not changed
            $written = [];
            $this->renew($this->installCommand(false));
            $this->assertSame([], $written);

            $zipKey = $this->zipKey($written);
            $this->renew($this->installCommand(true));
            $this->assertSame([], $written);
            $this->assertSame($zipKey, config('app.key'));
        } finally {
            config(['app.key' => $before[0], 'exment.shipped_app_key_sha256' => $before[1]]);
        }
    }

    public function testTheInstallCommandKeepsTheKeyOfTheSite(): void
    {
        $before = [config('app.key'), config('exment.shipped_app_key_sha256')];
        try {
            $written = [];
            $this->zipKey($written);
            // another key, the site's own: not one of a zip
            $ownKey = 'base64:' . base64_encode(random_bytes(32));
            config(['app.key' => $ownKey]);
            $this->renew($this->installCommand(false));
            $this->assertSame([], $written);
            $this->assertSame($ownKey, config('app.key'));
        } finally {
            config(['app.key' => $before[0], 'exment.shipped_app_key_sha256' => $before[1]]);
        }
    }

    public function testTheInstallCommandMakesAMissingKey(): void
    {
        $before = [config('app.key'), config('exment.shipped_app_key_sha256')];
        try {
            $written = [];
            $this->zipKey($written);
            config(['app.key' => '']);
            $this->renew($this->installCommand(false));
            $this->assertCount(1, $written);
            $this->assertMatchesRegularExpression('/^base64:[A-Za-z0-9+\/=]{40,}$/', $written[0]['APP_KEY']);
            $this->assertSame($written[0]['APP_KEY'], config('app.key'));
        } finally {
            config(['app.key' => $before[0], 'exment.shipped_app_key_sha256' => $before[1]]);
        }
    }
}
