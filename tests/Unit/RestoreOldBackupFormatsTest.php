<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Exceptions\RestoreFailedException;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\BackupRestore\BackupCompatibility;
use Exceedone\Exment\Services\BackupRestore\Restore;

/**
 * The backups of the older lines of Exment restored into this version (v6.2 and v7.x): what the
 * restore reads from them before anything is changed. The fixtures (tests/fixtures/restore-old)
 * are the rows of the table "migrations" of each version, as mysqldump writes them (the names of
 * the migrations of the tag, after the migrations of the Laravel skeleton of that time), and the
 * file of the versions as that version writes it (none before 7.0).
 *
 * The whole restore of such backups (migrate and exment:update after it) is in
 * tests/Feature/RestoreOldBackupsTest.php (on an isolated database).
 */
class RestoreOldBackupFormatsTest extends UnitTestBase
{
    /** The versions restored into this one, and the newest migration of Exment each has. */
    public const RESTORED = [
        'v6.2.0' => '2024_06_27_123443_create_table_jan_code',
        'v6.2.22' => '2026_09_29_000001_patch_workflow_value_authorities',
        'v7.0.0' => '2026_10_06_000000_create_password_reset_tokens_table',
        'v7.0.8' => '2026_11_20_000000_move_safety_check_menu_under_admin',
        'v7.1.5' => '2026_11_22_000000_repair_login_api_setting_menus_of_japanese_install',
        // the first 7.2 with the shared links of the file server, before their tokens were hashed
        'v7.2.1' => '2026_11_29_000001_put_security_check_after_tuning',
        'v7.2.14' => '2026_12_11_000000_remove_old_notify_menu',
        'v7.3.10' => '2027_03_16_000001_admin_menu_distinct_icons_before_800',
    ];

    /**
     * The migrations of an older version that this version does not have, and why that is right:
     * the record of such a migration stays in the restored table "migrations" and does nothing.
     */
    public const REPLACED = [
        // 7.3.10 only: replaced in 8.0 by 2027_03_30_000001_admin_menu_distinct_icons and
        // 2027_03_31_000001_admin_menu_icons_guest_and_logs (the icons of the menu)
        '2027_03_16_000001_admin_menu_distinct_icons_before_800',
    ];

    /** @var array<int, string> */
    protected array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            \File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    public static function fixture(string $version, string $file): string
    {
        return path_join(__DIR__, '..', 'fixtures', 'restore-old', $version, $file);
    }

    public function testTheBackupsOfV6AndV7CanBeBroughtToThisVersion(): void
    {
        foreach (static::RESTORED as $version => $newest) {
            $version = strval($version);
            $sql = strval(\File::get(static::fixture($version, 'migrations.sql')));
            $this->assertNull(BackupCompatibility::problem(true, $sql), $version);
            $migrations = BackupCompatibility::migrationsIn($sql);
            $this->assertContains(BackupCompatibility::MINIMUM_MIGRATION, $migrations, $version);
            $this->assertSame($newest, BackupCompatibility::newest(array_values(array_filter($migrations, fn ($m) => !str_starts_with($m, '0001_')))), $version);
        }
    }

    /**
     * Every migration of Exment the older versions ran is still here (none squashed or renamed):
     * otherwise migrate would run it again on a restored database (its table already there).
     */
    public function testEveryMigrationOfTheOlderVersionsIsStillHere(): void
    {
        $here = array_map(fn ($file) => basename($file, '.php'), \File::glob(path_join(exment_package_path(), 'database', 'migrations', '*.php')) ?: []);
        $this->assertNotEmpty($here);
        foreach (array_map('strval', array_keys(static::RESTORED)) as $version) {
            $sql = strval(\File::get(static::fixture($version, 'migrations.sql')));
            $exment = array_filter(BackupCompatibility::migrationsIn($sql), fn ($m) => !preg_match('/^(0001_01_01|2014_10_12|2019_08_19|2019_12_14)_/', $m));
            $gone = array_values(array_diff($exment, $here, static::REPLACED));
            $this->assertSame([], $gone, $version . ': migrations of that version not in this one');
        }
    }

    public function testABackupOfExment4IsRefusedWithTheSteps(): void
    {
        $sql = strval(\File::get(static::fixture('v4.4.3', 'migrations.sql')));
        $problem = BackupCompatibility::problem(true, $sql);
        $this->assertSame(strval(exmtrans('backup.message.restore_too_old', [
            'minimum' => BackupCompatibility::MINIMUM_VERSION,
            'newest' => '2022_01_18_000000_patch_custom_column_editable_userinfo',
        ])), $problem);
        $this->assertStringContainsString('exment:update', strval($problem));
    }

    public function testABackupWithoutTheRowsOfTheMigrationsIsRefused(): void
    {
        $expected = strval(exmtrans('backup.message.restore_no_migrations', ['file' => BackupCompatibility::migrationsFile()]));
        $this->assertSame($expected, BackupCompatibility::problem(true, null));
        $this->assertSame($expected, BackupCompatibility::problem(true, "LOCK TABLES `migrations` WRITE;\nUNLOCK TABLES;\n"));
        // the definition is read only then: with the tables of Exment, refused; a part of a database
        // (no table of Exment), not told here
        $this->assertSame($expected, BackupCompatibility::problem(true, null, fn () => "DROP TABLE IF EXISTS `custom_tables`;\nCREATE TABLE `custom_tables` (\n  `id` int\n);\n"));
        $this->assertNull(BackupCompatibility::problem(true, null, fn () => "-- no table is defined\n"));
        // a backup of the files only: nothing to say
        $this->assertNull(BackupCompatibility::problem(false, null));
    }

    public function testTheZipIsCheckedBeforeTheRestoreStarts(): void
    {
        $cases = [
            'v6.2.0' => null,
            'v7.3.10' => null,
            'v4.4.3' => 'restore_too_old',
        ];
        foreach ($cases as $version => $expected) {
            $zipPath = $this->zipOf($version, true);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($zipPath, \ZipArchive::RDONLY));
            $problem = BackupCompatibility::problemOfZip($zip);
            $zip->close();
            if (is_null($expected)) {
                $this->assertNull($problem, $version);
            } else {
                $this->assertStringContainsString(strval(exmtrans('backup.message.' . $expected, ['minimum' => BackupCompatibility::MINIMUM_VERSION, 'newest' => '2022_01_18_000000_patch_custom_column_editable_userinfo'])), strval($problem));
            }
        }
        // the definition without the migrations
        $zipPath = $this->zipOf('v7.0.8', false);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath, \ZipArchive::RDONLY));
        $this->assertSame(strval(exmtrans('backup.message.restore_no_migrations', ['file' => BackupCompatibility::migrationsFile()])), BackupCompatibility::problemOfZip($zip));
        $zip->close();
    }

    /**
     * The extracted backup is checked again: refused before anything is changed (the database,
     * the files, .env).
     */
    public function testTheExtractedBackupIsRefusedBeforeAnythingIsChanged(): void
    {
        $restore = (new Restore())->initBackupRestore('restore_old_formats_test');
        $dir = $restore->diskService()->tmpDiskItem()->dirFullPath();
        \File::ensureDirectoryExists($dir);
        $this->dirs[] = $dir;
        \File::put(path_join($dir, strval(config('exment.backup_info.def_file', 'table_definition.sql'))), "-- Dump completed\n");
        \File::copy(static::fixture('v4.4.3', 'migrations.sql'), path_join($dir, BackupCompatibility::migrationsFile()));

        $refuse = new \ReflectionMethod($restore, 'refuseUnusableBackup');
        try {
            $refuse->invoke($restore);
            $this->fail('a backup of Exment 4 was restored');
        } catch (RestoreFailedException $e) {
            $this->assertFalse($e->databaseChanged());
            $this->assertStringContainsString(strval(exmtrans('backup.message.restore_nothing_restored', ['reason' => ''])), $e->getMessage() . ' ');
        }

        // a backup of 6.2.0: on
        \File::copy(static::fixture('v6.2.0', 'migrations.sql'), path_join($dir, BackupCompatibility::migrationsFile()));
        $refuse->invoke($restore);
        $this->addToAssertionCount(1);
    }

    /**
     * The file of the versions: none before 7.0 (the version is then told as of an older line);
     * 7.0 to 7.2 write the versions of Exment and Laravel; 7.3 adds the fingerprint of APP_KEY.
     */
    public function testTheFileOfTheVersionsOfEachLine(): void
    {
        foreach (array_map('strval', array_keys(static::RESTORED)) as $version) {
            $file = static::fixture($version, Define::BACKUP_VERSION_FILE);
            if (str_starts_with($version, 'v6.')) {
                $this->assertFileDoesNotExist($file, $version);
                continue;
            }
            $versions = json_decode(strval(\File::get($file)), true);
            $this->assertSame($version, $versions['exment'], $version);
            // never newer than this version: restored
            $this->assertNotTrue(Restore::isNewerExmentVersion($versions['exment'], \Exment::getExmentCurrentVersion()), $version);
            $this->assertFalse(Restore::isNewerExmentVersion($versions['exment'], 'v8.0.0'), $version);
            $this->assertSame($version === 'v7.3.10', array_key_exists('app_key', $versions), $version);
        }
        // the fingerprint of 7.3: another APP_KEY is told; none (before 7.3) says nothing
        $versions = json_decode(strval(\File::get(static::fixture('v7.3.10', Define::BACKUP_VERSION_FILE))), true);
        $this->assertTrue(Restore::appKeyDiffersFrom($versions, "APP_KEY=base64:another\n", ''));
        $this->assertFalse(Restore::appKeyDiffersFrom(json_decode(strval(\File::get(static::fixture('v7.0.8', Define::BACKUP_VERSION_FILE))), true), "APP_KEY=base64:another\n", ''));
    }

    /**
     * The messages with steps are in every language.
     */
    public function testTheMessagesAreInEveryLanguage(): void
    {
        $locale = app()->getLocale();
        try {
            foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $lang) {
                app()->setLocale($lang);
                foreach (['restore_no_migrations' => ':file', 'restore_too_old' => ':minimum', 'restore_values_unreadable' => ':count', 'restore_data_keys_missing' => ':ids'] as $key => $placeholder) {
                    $text = strval(exmtrans('backup.message.' . $key));
                    $this->assertNotSame('exment::exment.backup.message.' . $key, $text, $lang . ' ' . $key);
                    $this->assertStringContainsString($placeholder, $text, $lang . ' ' . $key);
                }
                $this->assertStringContainsString('exment:update', strval(exmtrans('backup.message.restore_too_old')), $lang);
                $this->assertStringContainsString('APP_PREVIOUS_KEYS', strval(exmtrans('backup.message.restore_values_unreadable')), $lang);
                $this->assertStringContainsString('DATA_ENCRYPTION_KEYS', strval(exmtrans('backup.message.restore_data_keys_missing')), $lang);
            }
        } finally {
            app()->setLocale($locale);
        }
    }

    /**
     * A zip like the backup of a version: the definition, the migrations (or not), the versions.
     */
    protected function zipOf(string $version, bool $withMigrations): string
    {
        $dir = sys_get_temp_dir() . '/exment-restore-old-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $this->dirs[] = $dir;
        $path = $dir . '/backup.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString(strval(config('exment.backup_info.def_file', 'table_definition.sql')), "CREATE TABLE `" . \DB::getTablePrefix() . "custom_tables` (\n  `id` int unsigned NOT NULL\n);\n-- Dump completed\n");
        if ($withMigrations) {
            $zip->addFile(static::fixture($version, 'migrations.sql'), BackupCompatibility::migrationsFile());
        }
        $versionFile = static::fixture($version, Define::BACKUP_VERSION_FILE);
        if (is_file($versionFile)) {
            $zip->addFile($versionFile, Define::BACKUP_VERSION_FILE);
        }
        $zip->close();
        return $path;
    }
}
