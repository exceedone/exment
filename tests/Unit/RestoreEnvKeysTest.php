<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\BackupRestore\Restore;
use Exceedone\Exment\Services\EnvService;

/**
 * A restore writes the settings of the .env of the backup into the .env of the site
 * (Restore::updateEnv()), except the settings of this server: the paths of the binaries
 * (EXMENT_COMPOSER_PATH, EXMENT_MYSQL_BIN_DIR) and the options of the mysqldump / mysql client
 * (EXMENT_DB_DUMP_OPTIONS, EXMENT_DB_RESTORE_OPTIONS). The site keeps its own values.
 */
class RestoreEnvKeysTest extends UnitTestBase
{
    /** the keys the site keeps */
    private const KEPT = ['EXMENT_DB_DUMP_OPTIONS', 'EXMENT_DB_RESTORE_OPTIONS', 'EXMENT_MYSQL_BIN_DIR', 'EXMENT_COMPOSER_PATH'];

    /** a key of the backup that is written (the restore of the .env ran) */
    private const MARKER = 'EXMENT_RESTORE_ENV_KEYS_TEST';

    private ?string $siteEnv = null;

    private bool $siteEnvExisted = false;

    private ?string $backupEnvFile = null;

    protected function setUp(): void
    {
        parent::setUp();

        $path = base_path('.env');
        $this->siteEnvExisted = is_file($path);
        $this->siteEnv = $this->siteEnvExisted ? strval(file_get_contents($path)) : null;
    }

    protected function tearDown(): void
    {
        $path = base_path('.env');
        if ($this->siteEnvExisted) {
            file_put_contents($path, strval($this->siteEnv));
        } elseif (is_file($path)) {
            unlink($path);
        }

        if (!is_null($this->backupEnvFile)) {
            @unlink($this->backupEnvFile);
            @rmdir(dirname($this->backupEnvFile));
            $this->backupEnvFile = null;
        }

        parent::tearDown();
    }

    public function testTheSiteKeepsItsOwnValues(): void
    {
        $this->writeSiteEnv([
            'EXMENT_DB_DUMP_OPTIONS' => '--site-dump-option',
            'EXMENT_DB_RESTORE_OPTIONS' => '--site-restore-option',
            'EXMENT_MYSQL_BIN_DIR' => '/site/mysql/bin',
            'EXMENT_COMPOSER_PATH' => '/site/composer',
        ]);

        $this->restoreEnv([
            'EXMENT_DB_DUMP_OPTIONS' => '--backup-dump-option',
            'EXMENT_DB_RESTORE_OPTIONS' => '--backup-restore-option',
            'EXMENT_MYSQL_BIN_DIR' => '/backup/mysql/bin',
            'EXMENT_COMPOSER_PATH' => '/backup/composer',
            self::MARKER => 'from-backup',
        ]);

        $this->assertSame('from-backup', $this->siteValue(self::MARKER), 'the other settings of the backup are written');
        $this->assertSame('--site-dump-option', $this->siteValue('EXMENT_DB_DUMP_OPTIONS'));
        $this->assertSame('--site-restore-option', $this->siteValue('EXMENT_DB_RESTORE_OPTIONS'));
        $this->assertSame('/site/mysql/bin', $this->siteValue('EXMENT_MYSQL_BIN_DIR'));
        $this->assertSame('/site/composer', $this->siteValue('EXMENT_COMPOSER_PATH'));
    }

    public function testTheValuesOfTheBackupAreNotAddedWhenTheSiteHasNone(): void
    {
        $this->writeSiteEnv([]);

        $this->restoreEnv([
            'EXMENT_DB_DUMP_OPTIONS' => '--backup-dump-option',
            'EXMENT_DB_RESTORE_OPTIONS' => '--backup-restore-option',
            'EXMENT_MYSQL_BIN_DIR' => '/backup/mysql/bin',
            'EXMENT_COMPOSER_PATH' => '/backup/composer',
            self::MARKER => 'from-backup',
        ]);

        $this->assertSame('from-backup', $this->siteValue(self::MARKER), 'the other settings of the backup are written');
        foreach (self::KEPT as $key) {
            $this->assertNull($this->siteValue($key), $key);
        }
    }

    /**
     * The .env of the site: the one of the tests without the keys of this test, then $values.
     *
     * @param array<string, string> $values
     */
    private function writeSiteEnv(array $values): void
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', strval($this->siteEnv)) ?: [] as $line) {
            $key = trim(explode('=', $line, 2)[0]);
            if (in_array($key, self::KEPT, true) || $key === self::MARKER) {
                continue;
            }
            $lines[] = $line;
        }
        foreach ($values as $key => $value) {
            $lines[] = "{$key}={$value}";
        }
        file_put_contents(base_path('.env'), implode("\n", $lines) . "\n");
    }

    /**
     * Runs Restore::updateEnv() with a backup whose .env has $values.
     *
     * @param array<string, string> $values
     */
    private function restoreEnv(array $values): void
    {
        $restore = new Restore();
        $restore->initBackupRestore('restore_env_keys_test');
        $dir = $restore->diskService()->tmpDiskItem()->dirFullPath();
        \File::ensureDirectoryExists($dir);

        $this->backupEnvFile = path_join($dir, '.env');
        $lines = [];
        foreach ($values as $key => $value) {
            $lines[] = "{$key}={$value}";
        }
        file_put_contents($this->backupEnvFile, implode("\n", $lines) . "\n");

        $method = new \ReflectionMethod(Restore::class, 'updateEnv');
        $method->invoke($restore);
    }

    private function siteValue(string $key): ?string
    {
        $lines = EnvService::getEnv($key, base_path('.env'));
        return is_null($lines) ? null : strval($lines[0][1] ?? '');
    }
}
