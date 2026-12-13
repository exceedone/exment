<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Exceptions\BackupRunLockedException;
use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BackupRestore\BackupRuns;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;

/**
 * A backup that did not complete is not told as a success: the folder of the backups that cannot
 * be written, a dump that cannot log in, a database that cannot be reached.
 *
 * The backups here hold the plugin folder only (as in BackupCoverageTest).
 */
class BackupFailureTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** a folder made for a test, removed in tearDown() */
    private ?string $dir = null;

    /** the folder of the fake mysqldump */
    private ?string $fakeMysqlDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['exment.backup.save_interval' => 0]);
    }

    protected function tearDown(): void
    {
        // the disk of the backups as it was
        Storage::forgetDisk(Define::DISKNAME_BACKUP_SYNC);
        if (!is_null($this->dir)) {
            @chmod("{$this->dir}/list", 0700);
            foreach (glob("{$this->dir}/list/*") ?: [] as $file) {
                @unlink($file);
            }
            @rmdir("{$this->dir}/list");
            @rmdir($this->dir);
            $this->dir = null;
        }
        if (!is_null($this->fakeMysqlDir)) {
            foreach (['mysqldump', 'mysql'] as $name) {
                @unlink("{$this->fakeMysqlDir}/{$name}");
            }
            @rmdir($this->fakeMysqlDir);
            $this->fakeMysqlDir = null;
        }
        /** @var \Illuminate\Support\Collection<int, BackupRun> $runs */
        $runs = BackupRun::query()->get();
        foreach ($runs as $run) {
            foreach ([BackupRuns::logFullPath($run), BackupRuns::statusPath($run->uuid), BackupRuns::consolePath($run), BackupRuns::tokenPath($run->uuid)] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
        System::clearCache();
        parent::tearDown();
    }

    public function testABackupWhoseFileIsNotSavedFails(): void
    {
        // a disk that does not take the file and does not throw (as Laravel answers a failed write)
        $real = $this->localBackupDisk();
        Storage::set(Define::DISKNAME_BACKUP_SYNC, new class ($real->getDriver(), $real->getAdapter(), $real->getConfig()) extends FilesystemAdapter {
            // @phpstan-ignore-next-line
            public function writeStream($path, $resource, array $options = [])
            {
                return false;
            }
        });

        $this->assertBackupFailsWithoutAFile();
    }

    public function testABackupToAReadOnlyFolderFails(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('the permissions of a folder do not stop this user');
        }
        $disk = $this->localBackupDisk();
        chmod("{$this->dir}/list", 0555);
        Storage::set(Define::DISKNAME_BACKUP_SYNC, $disk);

        $this->assertBackupFailsWithoutAFile();
    }

    public function testABackupWhoseDumpCannotLogInFails(): void
    {
        $this->fakeMysqlBin("echo \"mysqldump: Got error: 1045: Access denied for user 'exment'@'localhost' (using password: YES) when trying to connect\" >&2\nexit 2");
        $before = Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list');

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain(strval(exmtrans('backup.message.backup_error')))
            ->expectsOutputToContain('Access denied')
            ->assertExitCode(1)
            ->run();

        $this->assertSame($before, Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list'), 'no backup file is written');
        $run = BackupRun::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
    }

    public function testARunTellsThatTheDatabaseCannotBeReachedNotThatTheTableIsMissing(): void
    {
        // the runs on a site whose database cannot be reached
        $runs = get_class(new class () extends BackupRuns {
            public const ERROR = "SQLSTATE[HY000] [1045] Access denied for user 'exment'@'localhost' (using password: YES)";

            public static function tableReady(): bool
            {
                return false;
            }

            public static function connectionError(?string $connection = null): ?string
            {
                return static::ERROR;
            }
        });
        try {
            $runs::ensureTable();
            $this->fail('a run does not start without the database');
        } catch (BackupRunLockedException $e) {
            $this->assertStringContainsString("Access denied for user 'exment'@'localhost'", $e->getMessage());
            $this->assertSame(strval(exmtrans('backup.run.message.no_connection', ['detail' => $runs::ERROR])), $e->getMessage());
            $this->assertStringNotContainsString('backup_runs', $e->getMessage());
            $this->assertStringNotContainsString('exment:update', $e->getMessage());
        }
    }

    public function testTheErrorOfTheConnectionIsTheOneOfTheDatabase(): void
    {
        $this->assertNull(BackupRuns::connectionError());

        $default = strval(config('database.default'));
        $name = 'exment_wrong_password';
        config(["database.connections.{$name}" => array_merge((array) config("database.connections.{$default}"), ['password' => 'wrong-' . Str::random(12)])]);
        try {
            $error = BackupRuns::connectionError($name);
        } finally {
            \DB::purge($name);
        }
        $this->assertNotNull($error);
        if (in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->assertStringContainsString('Access denied', strval($error));
        }
    }

    /**
     * exment:backup ends with 1 and tells why, no file is in the folder, and the run is "failed".
     */
    private function assertBackupFailsWithoutAFile(): void
    {
        $this->runArtisan('exment:backup', ['--target' => BackupTarget::PLUGIN])
            ->expectsOutputToContain(strval(exmtrans('backup.message.backup_error')))
            ->expectsOutputToContain(Str::before(strval(exmtrans('backup.message.upload_failed', ['path' => '@'])), '@'))
            ->doesntExpectOutputToContain(strval(exmtrans('backup.run.statuses.succeeded')))
            ->assertExitCode(1)
            ->run();

        $this->assertSame([], glob("{$this->dir}/list/*.zip") ?: [], 'no backup file');
        $run = BackupRun::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(BackupRun::KIND_BACKUP, $run->kind);
        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertSame(0, BackupRun::query()->where('status', BackupRun::STATUS_SUCCEEDED)->where('id', '>=', $run->id)->count());
    }

    /**
     * A local disk of the backups in a folder of this test, with its "list" folder.
     */
    private function localBackupDisk(): FilesystemAdapter
    {
        $this->dir = sys_get_temp_dir() . '/exment-backup-fail-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/list", 0700, true);
        /** @var FilesystemAdapter $disk */
        $disk = Storage::build(['driver' => 'local', 'root' => $this->dir]);
        return $disk;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function runArtisan(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    /**
     * A fake "mysqldump" and "mysql" that answer "--version" and "--help", and run $body for a dump.
     */
    private function fakeMysqlBin(string $body): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('the fake mysqldump is a shell script');
        }
        if (!in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('the dump of mysqldump is for MySQL and MariaDB');
        }
        $dir = sys_get_temp_dir() . '/exment-fake-mysql-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        foreach (['mysqldump', 'mysql'] as $name) {
            $script = "#!/bin/sh\ncase \"\$1\" in\n  --version) echo '{$name}  Ver 8.0.0 (fake)'; exit 0;;\n  --help) echo 'fake'; exit 0;;\nesac\n{$body}\n";
            file_put_contents("{$dir}/{$name}", $script);
            chmod("{$dir}/{$name}", 0700);
        }
        $this->fakeMysqlDir = $dir;
        config(['exment.backup_info.mysql_dir' => $dir]);
    }
}

