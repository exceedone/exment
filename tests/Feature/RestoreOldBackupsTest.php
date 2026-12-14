<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Exceptions\RestoreFailedException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BackupRestore\Backup;
use Exceedone\Exment\Services\BackupRestore\BackupCompatibility;
use Exceedone\Exment\Services\BackupRestore\Restore;
use Exceedone\Exment\Services\BackupRestore\SchemaCheck;
use Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\Unit\RestoreOldBackupFormatsTest;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A backup of Exment 6.2 and 7.x restored into this version, the whole way: the database of the
 * backup, then migrate and exment:update by the restore itself, then the site used (the users, a
 * setting, a page).
 *
 * The backup of each version is made here from the database of the test, as that version's
 * backup would have it (the fixtures of tests/fixtures/restore-old):
 * - the rows of "migrations" are those of that version (the migrations of its tag);
 * - the tables made by the later migrations are not in it (the restore drops them, migrate makes
 *   them again), nor, for 6.x, the tables of the Laravel 11 skeleton (sessions, cache, jobs...);
 * - the files are those its Backup writes: table_definition.sql (ending "-- Dump completed"),
 *   <table>.sql, exm__*.tsv; backup_version.json of 7.0 and later (with the fingerprint of APP_KEY
 *   from 7.3); .env when asked.
 * Limits: the columns the later migrations add are already in the tables (the migrations that add
 * a column check that it is not there); the data is the data of the tests, not of a real site of
 * that version. Real backups of each version are tried by hand (see the manual of the update).
 *
 * A restore replaces the whole database and runs the mysql client: ISOLATED test database only
 * (tests/Support/run-storage-tests.sh runs it on a database of its own). NOT transactional.
 */
class RestoreOldBackupsTest extends FeatureTestBase
{
    /** The tables of the skeleton of Laravel 11 (Exment 7.0 and later): not in a backup of 6.x. */
    protected const SKELETON_11_TABLES = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches'];

    /** @var array<int, string> */
    protected array $zips = [];

    protected ?string $env = null;

    protected string $appKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!IsolatedConversionExecutionProvider::guardsPass($this->app) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only: a restore replaces the whole database');
        }
        if (!in_array(config('database.default'), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('backup and restore need the mysql client');
        }
        $this->initAllTest();
        $this->env = is_file(base_path('.env')) ? strval(file_get_contents(base_path('.env'))) : null;
        $this->appKey = strval(config('app.key'));
        $this->clearTestRows();
    }

    protected function tearDown(): void
    {
        foreach ($this->zips as $zip) {
            Storage::disk(Define::DISKNAME_BACKUP_SYNC)->delete($zip);
        }
        // the .env and the APP_KEY of the tests again (a restore with .env writes its APP_KEY)
        if (isset($this->env)) {
            file_put_contents(base_path('.env'), $this->env);
        }
        if ($this->appKey !== '') {
            Restore::useAppKey($this->appKey);
        }
        if (app()->isDownForMaintenance()) {
            \Artisan::call('up');
        }
        try {
            $this->clearTestRows();
        } catch (\Throwable $e) {
        }
        System::clearCache();
        parent::tearDown();
    }

    /** The rows a test writes with another key: never left for the next one. */
    protected function clearTestRows(): void
    {
        DB::table(SystemTableName::SYSTEM)->where('system_name', 'system_mail_password')->delete();
        if (\Schema::hasTable('file_share_links')) {
            DB::table('file_share_links')->where('message', 'restore-old-test')->delete();
        }
        System::clearCache();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function versions(): array
    {
        return [
            'v6.2.22' => ['v6.2.22'],
            'v7.0.0' => ['v7.0.0'],
            'v7.0.8' => ['v7.0.8'],
            'v7.1.5' => ['v7.1.5'],
            'v7.2.14' => ['v7.2.14'],
            'v7.3.10' => ['v7.3.10'],
        ];
    }

    /**
     * A backup of each version: restored, brought to this version, and the site works. No warning
     * of the keys (the APP_KEY is the one of the site, the 7.3 backup says so by its fingerprint).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('versions')]
    public function testABackupOfAnOlderVersionIsRestoredAndBroughtToThisVersion(string $version): void
    {
        $before = $this->usersBefore();
        $name = $this->backupAsOf($version);

        $restore = $this->newRestore();
        $result = $restore->execute($name);

        $this->assertSame(0, $result, $version . ': the restore ended with errors' . $this->diagnosis());
        $this->assertSiteWorks($restore, $before, $version);
        $this->assertSame([], $restore->keyWarnings(), $version);
    }

    /**
     * The oldest 6.2: no file of the versions, no .env (the setting files were not chosen), and a
     * secret encrypted with the APP_KEY of the site it was taken on. Restored and brought to this
     * version; the values not read are told, with the steps.
     */
    public function testABackupOf620WithTheSecretsOfAnotherKeyTellsTheSteps(): void
    {
        $other = new Encrypter(random_bytes(32), strval(config('app.cipher', 'AES-256-CBC')));
        DB::table(SystemTableName::SYSTEM)->insert(['system_name' => 'system_mail_password', 'system_value' => $other->encrypt('secret-of-the-other-site')]);
        $before = $this->usersBefore();
        $name = $this->backupAsOf('v6.2.0');

        $restore = $this->newRestore();
        $result = $restore->execute($name);

        $this->assertSame(0, $result, 'the restore ended with errors' . $this->diagnosis());
        $this->assertSiteWorks($restore, $before, 'v6.2.0');
        $this->assertCount(1, $restore->keyWarnings());
        $this->assertStringContainsString('APP_PREVIOUS_KEYS', $restore->keyWarnings()[0]);
        $this->assertStringContainsString('system', $restore->keyWarnings()[0]);
        $this->assertNull(System::system_mail_password());
    }

    /**
     * A backup of 7.2.1 with its .env (another APP_KEY) and a shared link made before the tokens
     * were hashed: the migration after the restore encrypts the token with the APP_KEY of the
     * backup (the one of the restored site), not the one the process started with.
     */
    public function testABackupWithItsEnvUsesItsAppKeyForTheMigrations(): void
    {
        $key = random_bytes(32);
        $backupKey = 'base64:' . base64_encode($key);
        $encrypter = new Encrypter($key, strval(config('app.cipher', 'AES-256-CBC')));
        DB::table(SystemTableName::SYSTEM)->insert(['system_name' => 'system_mail_password', 'system_value' => $encrypter->encrypt('mail-secret')]);
        $token = 'restore-old-token-' . bin2hex(random_bytes(8));
        DB::table('file_share_links')->insert([
            'token' => $token, 'token_encrypted' => null, 'workspace_id' => 1, 'node_id' => 1, 'kind' => 'file',
            'allow_download' => 1, 'access_count' => 0, 'message' => 'restore-old-test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $before = $this->usersBefore();
        $name = $this->backupAsOf('v7.2.1', "APP_KEY={$backupKey}\n");

        $restore = $this->newRestore();
        $result = $restore->execute($name);

        $this->assertSame(0, $result, 'the restore ended with errors' . $this->diagnosis());
        // the .env of the backup and the key of this process
        $this->assertStringContainsString("APP_KEY={$backupKey}", strval(file_get_contents(base_path('.env'))));
        $this->assertSame($backupKey, config('app.key'));
        $link = DB::table('file_share_links')->where('message', 'restore-old-test')->first();
        $this->assertNotNull($link);
        $this->assertSame(hash('sha256', $token), $link->token);
        $this->assertSame($token, $encrypter->decryptString(strval($link->token_encrypted)), 'the token is encrypted with the APP_KEY of the restored site');
        System::clearCache();
        $this->assertSame('mail-secret', System::system_mail_password());
        $this->assertSiteWorks($restore, $before, 'v7.2.1');
        $this->assertSame([], $restore->keyWarnings());
    }

    /**
     * A backup of Exment 4: refused, and nothing changed (the database, the site up).
     */
    public function testABackupOfExment4IsRefusedAndNothingIsChanged(): void
    {
        $name = $this->backupAsOf('v4.4.3');
        $count = DB::table('migrations')->count();

        try {
            (new Restore())->execute($name);
            $this->fail('a backup of Exment 4 was restored');
        } catch (RestoreFailedException $e) {
            $this->assertFalse($e->databaseChanged());
            $this->assertStringContainsString('exment:update', $e->getMessage());
        }
        $this->assertSame($count, DB::table('migrations')->count());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    protected ?Restore $lastRestore = null;

    /** @var array<int, string> the lines the restore printed */
    protected array $printed = [];

    /** A restore whose lines are kept (told when it fails). */
    protected function newRestore(): Restore
    {
        $this->printed = [];
        $restore = new Restore();
        $this->lastRestore = $restore;
        $restore->setProgress(new \Exceedone\Exment\Services\BackupRestore\RunProgress(null, function (string $line) {
            $this->printed[] = $line;
        }));
        return $restore;
    }

    /** What the restore printed, and the end of the log of Laravel. */
    protected function diagnosis(): string
    {
        $log = '';
        $files = glob(storage_path('logs/*.log')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        if (isset($files[0])) {
            $lines = file($files[0]) ?: [];
            $log = implode('', array_slice(array_filter($lines, fn ($line) => str_contains($line, '.ERROR') || str_contains($line, 'Restore') || str_contains($line, 'estore')), -25));
        }
        $migrations = '';
        try {
            $rows = DB::table('migrations')->orderBy('id')->pluck('migration')->map(fn ($m) => strval($m))->all();
            $migrations = count($rows) . ' rows, create_table_define: ' . (in_array('2018_04_27_021034_create_table_define', $rows, true) ? 'yes' : 'no') . ', first: ' . implode(', ', array_slice($rows, 0, 6));
        } catch (\Throwable $e) {
            $migrations = get_class($e) . ': ' . $e->getMessage();
        }
        $conversions = isset($this->lastRestore) ? strval(json_encode($this->lastRestore->conversions(), JSON_UNESCAPED_UNICODE)) : '';
        return "\n--- conversions: " . mb_substr($conversions, 0, 3000) . "\n--- printed:\n" . implode("\n", $this->printed) . "\n--- migrations: " . $migrations . "\n--- log:\n" . mb_substr($log, 0, 6000);
    }

    /**
     * @return array{table: string, count: int, code: string|null}
     */
    protected function usersBefore(): array
    {
        $table = getDBTableName(SystemTableName::USER);
        $first = DB::table($table)->whereNull('deleted_at')->orderBy('id')->first();
        return [
            'table' => $table,
            'count' => DB::table($table)->count(),
            'code' => isset($first) ? (json_decode(strval($first->value), true)['user_code'] ?? null) : null,
        ];
    }

    /**
     * @param array{table: string, count: int, code: string|null} $before
     */
    protected function assertSiteWorks(Restore $restore, array $before, string $version): void
    {
        System::clearCache();
        System::clearRequestSession();
        $this->assertTrue($restore->isUpdated(), $version . ': exment:update after the restore');
        $this->assertFalse(app()->isDownForMaintenance(), $version);
        $this->assertSame([], SchemaCheck::missing(), $version);
        // every migration of this version is recorded as run
        $ran = DB::table('migrations')->pluck('migration')->map(fn ($m) => strval($m))->all();
        foreach (\File::glob(path_join(exment_package_path(), 'database', 'migrations', '*.php')) ?: [] as $file) {
            $this->assertContains(basename($file, '.php'), $ran, $version);
        }
        // the users, as in the backup, read through the models
        $this->assertSame($before['count'], DB::table($before['table'])->count(), $version);
        $user = CustomTable::getEloquent(SystemTableName::USER);
        $this->assertNotNull($user, $version);
        if (isset($before['code'])) {
            $id = DB::table($before['table'])->whereNull('deleted_at')->orderBy('id')->value('id');
            $this->assertSame($before['code'], $user->getValueModel()->query()->where('id', $id)->first()?->getValue('user_code'), $version);
        }
        // a setting, the login and a page
        $this->assertTrue(boolval(System::initialized()), $version);
        $admin = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->first();
        $this->assertNotNull($admin, $version);
        $this->be($admin);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(admin_url('data/user'))->assertOk();
    }

    /**
     * A backup of the database of the test as the version would have made it, in the list of the
     * backups. Returns its name (without .zip).
     */
    protected function backupAsOf(string $version, ?string $env = null): string
    {
        $migrationsSql = strval(file_get_contents(RestoreOldBackupFormatsTest::fixture($version, 'migrations.sql')));
        $kept = BackupCompatibility::migrationsIn($migrationsSql);
        // the migrations of the packages of the site that are not Exment's (exment-admin-core, ...):
        // a site of that version ran them too, and has their rows (not those of the skeleton of
        // Laravel 11 before 7.0)
        $exment = array_map(fn ($file) => basename($file, '.php'), \File::glob(path_join(exment_package_path(), 'database', 'migrations', '*.php')) ?: []);
        $others = DB::table('migrations')->orderBy('id')->pluck('migration')->map(fn ($m) => strval($m))
            ->filter(fn ($m) => !in_array($m, $exment, true) && !in_array($m, $kept, true)
                && !(str_starts_with($m, '0001_01_01_') && (str_starts_with($version, 'v6.') || str_starts_with($version, 'v4.'))))
            ->values()->all();
        $names = array_merge($kept, $others);
        $migrationsSql = "-- MySQL dump (test: the rows of the migrations of Exment {$version})\nLOCK TABLES `migrations` WRITE;\nINSERT INTO `migrations` VALUES "
            . implode(',', array_map(fn ($i, $name) => '(' . ($i + 1) . ",'" . $name . "',1)", array_keys($names), $names))
            . ";\nUNLOCK TABLES;\n-- Dump completed\n";
        $kept = $names;
        // the tables only the later migrations make
        $madeLater = [];
        $madeKept = [];
        foreach (SchemaCheck::migrationTables() as $migration => $tables) {
            if (in_array($migration, $kept, true)) {
                $madeKept = array_merge($madeKept, $tables);
            } else {
                $madeLater = array_merge($madeLater, $tables);
            }
        }
        $leftOut = array_diff($madeLater, $madeKept);
        if (str_starts_with($version, 'v6.') || str_starts_with($version, 'v4.')) {
            $leftOut = array_merge($leftOut, static::SKELETON_11_TABLES);
        }
        $leftOut = array_map('strtolower', $leftOut);

        $zipPath = tempnam(sys_get_temp_dir(), 'exment-restore-old');
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));

        $pdo = DB::connection()->getPdo();
        $definition = "-- MySQL dump (test: a backup of Exment {$version})\n/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;\n\n";
        $tables = array_map(fn ($row) => strval(array_values((array) $row)[0]), DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"));
        sort($tables);
        foreach ($tables as $table) {
            if (in_array(strtolower($table), $leftOut, true)) {
                continue;
            }
            $create = (array) DB::selectOne('SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`');
            $definition .= 'DROP TABLE IF EXISTS `' . $table . "`;\n" . strval(array_values($create)[1]) . ";\n\n";

            if ($table === 'migrations') {
                $zip->addFromString('migrations.sql', $migrationsSql);
            } elseif (stripos($table, 'exm__') === 0) {
                $zip->addFromString($table . '.tsv', $this->tsvOf($table));
            } else {
                $zip->addFromString($table . '.sql', $this->insertsOf($pdo, $table));
            }
        }
        $definition .= "/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;\n-- Dump completed on " . date('Y-m-d H:i:s') . "\n";
        $zip->addFromString(strval(config('exment.backup_info.def_file', 'table_definition.sql')), $definition);

        // the file of the versions: from 7.0; the fingerprint of APP_KEY from 7.3
        $versionFile = RestoreOldBackupFormatsTest::fixture($version, Define::BACKUP_VERSION_FILE);
        if (is_file($versionFile)) {
            $versions = json_decode(strval(file_get_contents($versionFile)), true);
            if (array_key_exists('app_key', $versions)) {
                $versions['app_key'] = Backup::appKeyFingerprint(strval(config('app.key')));
            }
            $zip->addFromString(Define::BACKUP_VERSION_FILE, strval(json_encode($versions)));
        }
        if (isset($env)) {
            $zip->addFromString('.env', $env);
        }
        $zip->close();

        $name = 'restore_old_' . str_replace('.', '_', $version) . '_' . bin2hex(random_bytes(3));
        Storage::disk(Define::DISKNAME_BACKUP_SYNC)->put("list/{$name}.zip", strval(file_get_contents($zipPath)));
        $this->zips[] = "list/{$name}.zip";
        @unlink($zipPath);
        return $name;
    }

    /** The rows of a table as mysqldump writes them (the generated columns left out). */
    protected function insertsOf(\PDO $pdo, string $table): string
    {
        $columns = array_map(fn ($row) => strval(array_values((array) $row)[0]), DB::select(
            "SELECT COLUMN_NAME AS column_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND EXTRA NOT LIKE '%GENERATED%' ORDER BY ORDINAL_POSITION",
            [$table]
        ));
        $sql = "-- MySQL dump (test)\n/*!40014 SET FOREIGN_KEY_CHECKS=0 */;\n-- Dumping data for table `{$table}`\n";
        $list = implode(',', array_map(fn ($c) => '`' . $c . '`', $columns));
        $values = [];
        foreach (DB::table($table)->select($columns)->cursor() as $row) {
            $values[] = '(' . implode(',', array_map(function ($value) use ($pdo) {
                if (is_null($value)) {
                    return 'NULL';
                }
                if (is_int($value) || is_float($value)) {
                    return strval($value);
                }
                $value = strval($value);
                return mb_check_encoding($value, 'UTF-8') ? $pdo->quote($value) : '0x' . bin2hex($value);
            }, array_values((array) $row))) . ')';
            if (count($values) >= 200) {
                $sql .= "INSERT INTO `{$table}` ({$list}) VALUES " . implode(',', $values) . ";\n";
                $values = [];
            }
        }
        if (count($values) > 0) {
            $sql .= "INSERT INTO `{$table}` ({$list}) VALUES " . implode(',', $values) . ";\n";
        }
        return $sql . "-- Dump completed\n";
    }

    /** A custom table's values as Backup writes them (MySqlConnection::backupTable). */
    protected function tsvOf(string $table): string
    {
        $dir = sys_get_temp_dir() . '/exment-restore-old-tsv-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        try {
            $connection = DB::connection();
            \Closure::bind(function ($dir, $table) {
                /** @phpstan-ignore-next-line */
                $this->backupTable($dir, $table);
            }, $connection, get_class($connection))($dir, $table);
            return strval(file_get_contents($dir . '/' . $table . '.tsv'));
        } finally {
            \File::deleteDirectory($dir);
        }
    }
}
