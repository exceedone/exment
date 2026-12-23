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
    protected function setUp(): void
    {
        parent::setUp();
        // a site whose .env has no key yet (the .env of the tests has one)
        AppKey::$fileKeyReader = fn () => '';
    }

    protected function tearDown(): void
    {
        AppKey::$envWriter = null;
        AppKey::$installed = null;
        AppKey::$fileKeyReader = null;
        // made again with the key of the test
        app()->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Crypt::clearResolvedInstance('encrypter');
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
            AppKey::$installed = fn () => false;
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
    /**
     * The key read empty on an installed site: a request that did not read .env (a server with
     * threads shares the environment between requests, or .env was being written). Never a new key:
     * what is encrypted with the key of the site would not be read again.
     */
    public function testAnEmptyKeyOnAnInstalledSiteIsNotReplaced(): void
    {
        $written = [];
        AppKey::$envWriter = function (array $values) use (&$written) {
            $written[] = $values;
        };
        $before = config('app.key');
        try {
            config(['app.key' => '']);
            AppKey::$installed = fn () => true;
            $this->assertFalse(AppKey::ensure());
            $this->assertSame([], $written);
            $this->assertSame('', config('app.key'));
        } finally {
            config(['app.key' => $before]);
        }
    }

    /**
     * The key read empty, while the .env file has a key of its own (the marker of the install not
     * there): kept.
     */
    public function testAnEmptyKeyIsNotReplacedWhenTheFileHasOne(): void
    {
        $written = [];
        AppKey::$envWriter = function (array $values) use (&$written) {
            $written[] = $values;
        };
        $before = config('app.key');
        try {
            config(['app.key' => '']);
            AppKey::$installed = fn () => false;
            AppKey::$fileKeyReader = fn () => 'base64:' . base64_encode(random_bytes(32));
            $this->assertFalse(AppKey::ensure());
            $this->assertSame([], $written);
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
     * An install command whose site is as given: marked installed (the marker file, EXMENT_INITIALIZE)
     * or not, and its database: true (the table "systems" is there), false (empty), or the error
     * reaching it gives.
     *
     * @param bool|\Throwable $database
     * @param int $asked how many times the database was asked
     */
    private function installCommand(bool $marked, $database, int &$asked = 0): InstallCommand
    {
        $command = new class ($marked, $database, $asked) extends InstallCommand {
            /** @var bool */
            public $marked;

            /** @var bool|\Throwable */
            public $database;

            /** @var int */
            public $asked;

            /**
             * @param bool|\Throwable $database
             */
            public function __construct(bool $marked, $database, int &$asked)
            {
                parent::__construct();
                $this->marked = $marked;
                $this->database = $database;
                $this->asked = &$asked;
            }

            protected function installedMarked(): bool
            {
                return $this->marked;
            }

            /**
             * @return array{0: string, 1: string}
             */
            protected function databaseConfig(): array
            {
                return ['mysql', 'exment_new'];
            }

            protected function hasSystemsTable(): bool
            {
                $this->asked++;
                if ($this->database instanceof \Throwable) {
                    throw $this->database;
                }
                return $this->database;
            }
        };
        $command->setLaravel(app());
        $command->setOutput(new OutputStyle(new ArrayInput([]), $this->commandOutput = new BufferedOutput()));
        return $command;
    }

    /** @var BufferedOutput|null what the last command wrote */
    private $commandOutput;

    private function renew(InstallCommand $command): bool
    {
        $renew = new \ReflectionMethod($command, 'renewAppKey');
        return boolval($renew->invoke($command));
    }

    /**
     * The error PDO gives when MySQL has no such database (the install makes it: migrate).
     */
    private function unknownDatabase(): \Throwable
    {
        $pdo = new \PDOException("SQLSTATE[HY000] [1049] Unknown database 'exment_new'", 1049);
        // as Laravel gives it: a QueryException (or another) with the PDOException inside
        return new \RuntimeException('SQLSTATE[HY000] [1049] Unknown database', 0, $pdo);
    }

    /**
     * The error when the server is there but refuses (or is down, or the password is wrong).
     */
    private function refused(): \Throwable
    {
        $pdo = new \PDOException('SQLSTATE[HY000] [2002] Connection refused', 2002);
        return new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused', 0, $pdo);
    }

    /**
     * @param \Closure $test fn(array &$written): void, with the key of a zip as APP_KEY
     */
    private function withZipKey(\Closure $test): void
    {
        $before = [config('app.key'), config('exment.shipped_app_key_sha256')];
        try {
            $written = [];
            $this->zipKey($written);
            $test($written);
        } finally {
            config(['app.key' => $before[0], 'exment.shipped_app_key_sha256' => $before[1]]);
        }
    }

    public function testTheInstallCommandReplacesTheKeyOfAZipOnAnEmptyDatabase(): void
    {
        $this->withZipKey(function (array &$written) {
            $zipKey = config('app.key');
            $this->assertTrue($this->renew($this->installCommand(false, false)));
            $this->assertCount(1, $written);
            $this->assertNotSame($zipKey, config('app.key'));
            $this->assertSame($written[0]['APP_KEY'], config('app.key'));
        });
    }

    /**
     * The usual way (the tester's report): .env of the zip, no database yet, exment:install, and
     * migrate makes the database. Before, the error of the database was taken as "installed" and
     * the key of the zip stayed.
     */
    public function testTheInstallCommandReplacesTheKeyOfAZipWhenTheDatabaseIsMadeByTheInstall(): void
    {
        $this->withZipKey(function (array &$written) {
            $zipKey = config('app.key');
            $this->assertTrue($this->renew($this->installCommand(false, $this->unknownDatabase())));
            $this->assertCount(1, $written);
            $this->assertNotSame($zipKey, config('app.key'));
        });
    }

    public function testTheKeyOfAnInstalledSiteIsKept(): void
    {
        $this->withZipKey(function (array &$written) {
            $zipKey = config('app.key');
            // the table "systems" is there
            $this->assertTrue($this->renew($this->installCommand(false, true)));
            // marked installed, with its database down: not asked, not changed, told
            $asked = 0;
            $this->assertTrue($this->renew($this->installCommand(true, $this->refused(), $asked)));
            $this->assertSame(0, $asked);
            // 7.2 has no exment:app-key: told not to run key:generate, and the way through 7.3
            $told = $this->commandOutput->fetch();
            $this->assertStringContainsString('Do not run key:generate', $told);
            $this->assertStringContainsString('exment:app-key rotate', $told);
            $this->assertSame([], $written);
            $this->assertSame($zipKey, config('app.key'));
        });
    }

    /**
     * Not marked, and the database cannot be reached for another reason: it may be an installed
     * site with its database down. Not guessed: the command stops, nothing changed.
     */
    public function testTheInstallStopsWhenTheDatabaseCannotTell(): void
    {
        $this->withZipKey(function (array &$written) {
            $zipKey = config('app.key');
            $command = $this->installCommand(false, $this->refused());
            $this->assertFalse($this->renew($command));
            $this->assertSame([], $written);
            $this->assertSame($zipKey, config('app.key'));
            $this->assertStringContainsString('Nothing was changed', $this->commandOutput->fetch());

            // the command itself: the exit code 1, before anything is made
            $command = $this->installCommand(false, $this->refused());
            $this->assertSame(1, $command->handle());
            $this->assertSame([], $written);
        });
    }

    public function testTheKeyOfTheSiteIsNeverReplaced(): void
    {
        $before = config('app.key');
        try {
            $own = 'base64:' . base64_encode(random_bytes(32));
            config(['app.key' => $own]);
            $written = [];
            AppKey::$envWriter = function (array $values) use (&$written) {
                $written[] = $values;
            };
            foreach ([false, true, $this->unknownDatabase(), $this->refused()] as $database) {
                $asked = 0;
                $this->assertTrue($this->renew($this->installCommand(false, $database, $asked)));
                $this->assertSame(0, $asked, 'the database is not even asked');
            }
            $this->assertSame([], $written);
            $this->assertSame($own, config('app.key'));
        } finally {
            config(['app.key' => $before]);
        }
    }

    public function testWhatIsADatabaseNotMadeYet(): void
    {
        $this->assertTrue(InstallCommand::databaseMissing($this->unknownDatabase(), 'mysql', 'exment_new'));
        $this->assertTrue(InstallCommand::databaseMissing($this->unknownDatabase(), 'mariadb', 'exment_new'));
        $this->assertTrue(InstallCommand::databaseMissing(new \PDOException('SQLSTATE[HY000] [1049] Unknown database', 1049), 'mysql', 'x'));
        $this->assertFalse(InstallCommand::databaseMissing($this->refused(), 'mysql', 'exment_new'));
        // access denied (1045), the server gone (2006): not "missing"
        $this->assertFalse(InstallCommand::databaseMissing(new \PDOException('SQLSTATE[HY000] [1045] Access denied', 1045), 'mysql', 'x'));
        $this->assertFalse(InstallCommand::databaseMissing(new \RuntimeException('timeout'), 'mysql', 'x'));
        // 1049 of another driver: not taken
        $this->assertFalse(InstallCommand::databaseMissing($this->unknownDatabase(), 'sqlsrv', 'exment_new'));

        $pg = new \PDOException('SQLSTATE[08006] [7] connection to server failed: FATAL:  database "exment_new" does not exist');
        $pg->errorInfo = ['08006', 7, 'database "exment_new" does not exist'];
        $this->assertTrue(InstallCommand::databaseMissing($pg, 'pgsql', 'exment_new'));
        $this->assertFalse(InstallCommand::databaseMissing($pg, 'pgsql', 'other'));

        $sqlite = new \Illuminate\Database\SQLiteDatabaseDoesNotExistException('/tmp/none.sqlite');
        $this->assertTrue(InstallCommand::databaseMissing($sqlite, 'sqlite', '/tmp/none.sqlite'));
    }

    public function testTheInstallCommandMakesAMissingKeyWhenTheDatabaseIsMadeByTheInstall(): void
    {
        $this->withZipKey(function (array &$written) {
            config(['app.key' => '']);
            $this->assertTrue($this->renew($this->installCommand(false, $this->unknownDatabase())));
            $this->assertCount(1, $written);
            $this->assertMatchesRegularExpression('/^base64:[A-Za-z0-9+\/=]{40,}$/', $written[0]['APP_KEY']);
            $this->assertSame($written[0]['APP_KEY'], config('app.key'));
        });
    }
}
