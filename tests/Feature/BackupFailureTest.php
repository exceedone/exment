<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;

/**
 * A backup whose file is not saved in the folder of the backups is not told as a success.
 *
 * The backups here hold the plugin folder only (as in BackupCoverageTest).
 */
class BackupFailureTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** a folder made for a test, removed in tearDown() */
    private ?string $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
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

    public function testABackupThatIsSavedSucceeds(): void
    {
        Storage::set(Define::DISKNAME_BACKUP_SYNC, $this->localBackupDisk());

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::PLUGIN])
            ->doesntExpectOutputToContain(strval(exmtrans('backup.message.backup_error')))
            ->assertExitCode(0)
            ->run();

        $this->assertCount(1, glob("{$this->dir}/list/*.zip") ?: []);
    }

    /**
     * exment:backup ends with 1 and tells why, and no file is in the folder.
     */
    private function assertBackupFailsWithoutAFile(): void
    {
        $this->runArtisan('exment:backup', ['--target' => BackupTarget::PLUGIN])
            // one line: the error of the backup, then why (an expectation is met once per line)
            ->expectsOutputToContain(strval(exmtrans('backup.message.backup_error')) . ' ' . Str::before(strval(exmtrans('backup.message.upload_failed', ['path' => '@'])), '@'))
            ->assertExitCode(1)
            ->run();

        $this->assertSame([], glob("{$this->dir}/list/*.zip") ?: [], 'no backup file');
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
}
