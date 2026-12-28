<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Console\InstallCommand;
use Exceedone\Exment\Services\Installer\ShippedAppKey;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The install makes a key of the site when APP_KEY is empty or the one of a download zip
 * (key:generate --force, also when APP_ENV is production). An installed site is not changed.
 * The keys here are made by the test, never real ones; key:generate is not run (the .env of
 * the tests is kept).
 */
class InstallAppKeyTest extends UnitTestBase
{
    /** @var mixed */
    private $keyBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyBefore = config('app.key');
    }

    protected function tearDown(): void
    {
        config(['app.key' => $this->keyBefore]);
        ShippedAppKey::$hashes = null;
        parent::tearDown();
    }

    private function newKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    /**
     * A key taken as the one of a download zip.
     */
    private function zipKey(): string
    {
        $key = $this->newKey();
        ShippedAppKey::$hashes = [hash('sha256', $key) => true];
        config(['app.key' => $key]);
        return $key;
    }

    /**
     * @param bool|null $installed whether the site is installed (null: asked as the command does)
     * @param array<int, array{0: string, 1: array<string, mixed>}> $calls the commands called
     */
    private function command(?bool $installed, array &$calls): InstallCommand
    {
        $command = new class ($installed, $calls) extends InstallCommand {
            /** @var bool|null */
            public $siteInstalled;

            /** @var array<int, array{0: string, 1: array<string, mixed>}> */
            public $calls;

            /**
             * @param array<int, array{0: string, 1: array<string, mixed>}> $calls
             */
            public function __construct(?bool $installed, array &$calls)
            {
                parent::__construct();
                $this->siteInstalled = $installed;
                $this->calls = &$calls;
            }

            /**
             * @param mixed $command
             * @param array<string, mixed> $arguments
             */
            public function call($command, array $arguments = [])
            {
                $this->calls[] = [strval($command), $arguments];
                if ($command === 'key:generate') {
                    // as key:generate does in this process
                    config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
                }
                return 0;
            }

            protected function installedAlready(): bool
            {
                return $this->siteInstalled ?? parent::installedAlready();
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

    public function testTheListOfTheZipsIsRead(): void
    {
        ShippedAppKey::$hashes = null;
        $this->assertCount(414, ShippedAppKey::hashes());
        $this->assertFalse(ShippedAppKey::isShipped($this->newKey()));
        $this->assertTrue(ShippedAppKey::needsNew(''));
        $this->assertTrue(ShippedAppKey::needsNew(' '));
    }

    public function testTheKeyOfAZipIsReplaced(): void
    {
        $zipKey = $this->zipKey();
        $calls = [];
        $this->renew($this->command(false, $calls));
        $this->assertSame([['key:generate', ['--force' => true]]], $calls);
        $this->assertNotSame($zipKey, config('app.key'));
        $this->assertFalse(ShippedAppKey::needsNew(strval(config('app.key'))));
    }

    public function testTheKeyOfTheSiteIsKept(): void
    {
        $this->zipKey();
        $ownKey = $this->newKey();
        config(['app.key' => $ownKey]);
        $calls = [];
        $this->renew($this->command(false, $calls));
        $this->assertSame([], $calls);
        $this->assertSame($ownKey, config('app.key'));
    }

    public function testAMissingKeyIsMade(): void
    {
        config(['app.key' => '']);
        $calls = [];
        $this->renew($this->command(false, $calls));
        $this->assertSame([['key:generate', ['--force' => true]]], $calls);
        $this->assertNotSame('', strval(config('app.key')));
    }

    public function testAnInstalledSiteIsNotChanged(): void
    {
        $zipKey = $this->zipKey();
        $calls = [];
        $this->renew($this->command(true, $calls));
        $this->assertSame([], $calls);
        $this->assertSame($zipKey, config('app.key'));

        // the site of the tests: installed, the table "systems" is there
        $this->renew($this->command(null, $calls));
        $this->assertSame([], $calls);
        $this->assertSame($zipKey, config('app.key'));

        config(['app.key' => '']);
        $this->renew($this->command(true, $calls));
        $this->assertSame([], $calls);
    }

    public function testTheInstallScreenForcesTheKey(): void
    {
        $source = strval(file_get_contents(dirname(__DIR__, 2) . '/src/Services/Installer/InstallingForm.php'));
        $this->assertStringContainsString("\\Artisan::call('key:generate', ['--force' => true]);", $source);
        $this->assertStringNotContainsString("\\Artisan::call('key:generate');", $source);
    }
}
