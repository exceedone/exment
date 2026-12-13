<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BackupRestore\Backup;
use Exceedone\Exment\Services\BackupRestore\BackupRuns;
use Exceedone\Exment\Services\BackupRestore\WorkFolders;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The working folders of the backup (admin_tmp/<YmdHis>): removed when a backup fails, and when a
 * run stopped without removing its own (its process was killed) once no run goes on. The folder of
 * a backup that runs, the other folders of admin_tmp and the backup files are kept.
 *
 * The backups here hold the plugin folder only, as in BackupRunTest (no mysqldump).
 */
class BackupWorkFolderTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<int, string> */
    private array $backupsBefore = [];

    /** @var array<int, string> the folders made by a test */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['exment.backup.save_interval' => 0]);
        Notification::fake();
        $this->backupsBefore = Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list');
    }

    protected function tearDown(): void
    {
        $created = array_diff(Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list'), $this->backupsBefore);
        if (count($created) > 0) {
            Storage::disk(Define::DISKNAME_BACKUP_SYNC)->delete(array_values($created));
        }
        foreach ($this->made as $dir) {
            if (is_dir($dir)) {
                \File::deleteDirectory($dir);
            }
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

    public function testAFailedBackupRemovesItsWorkingFolder(): void
    {
        $backup = new class () extends Backup {
            public ?string $dir = null;
            public bool $markerLocked = false;

            /**
             * @param mixed $target
             * @return bool
             */
            protected function copyFiles($target)
            {
                $this->dir = $this->diskService->tmpDiskItem()->dirFullPath();
                file_put_contents(path_join($this->dir, 'copied.txt'), str_repeat('x', 1024));
                $this->markerLocked = WorkFolders::inUse($this->dir);
                throw new \RuntimeException('the copy failed');
            }
        };

        try {
            $backup->execute([BackupTarget::PLUGIN]);
            $this->fail('the backup should fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('the copy failed', $e->getMessage());
        }

        $this->assertNotNull($backup->dir);
        $this->assertTrue($backup->markerLocked, 'the folder is held while the backup runs');
        $this->assertDirectoryDoesNotExist(strval($backup->dir));
    }

    public function testTheFolderOfAStalledRunIsRemovedWhenANewRunStarts(): void
    {
        $old = Carbon::now()->subMinutes(BackupRuns::staleMinutes() + 10);
        $stalled = $this->makeRun(BackupRun::STATUS_RUNNING, $old);
        // a folder of this version (its marker, not locked: the process was killed) and one of
        // before (no marker: the definition of the tables)
        $marked = $this->makeFolder($old, [WorkFolders::MARKER => '{}', 'data/a.txt' => str_repeat('x', 2048)]);
        $legacy = $this->makeFolder($old->copy()->subSecond(), [strval(config('exment.backup_info.def_file')) => 'CREATE TABLE', 'storage/b.txt' => 'y']);

        $run = BackupRuns::start(BackupRun::KIND_BACKUP, BackupRun::TRIGGER_COMMAND);

        $this->assertSame(BackupRun::STATUS_STALLED, $stalled->refresh()->status);
        $this->assertSame(BackupRun::STATUS_RUNNING, $run->status);
        $this->assertDirectoryDoesNotExist($marked);
        $this->assertDirectoryDoesNotExist($legacy);
        // written to the log of the run that stopped
        $this->assertStringContainsString('removed the working folder left behind: ' . basename($marked), strval(BackupRuns::readLog($stalled)));
    }

    public function testTheFolderOfARunningBackupIsKept(): void
    {
        $old = Carbon::now()->subMinutes(BackupRuns::staleMinutes() + 10);

        // its marker is locked by the process of the backup
        $held = $this->makeFolder($old, ['data/a.txt' => 'x']);
        $lock = WorkFolders::claim($held);
        $this->assertNotNull($lock);
        touch($held, $old->getTimestamp());
        touch(path_join($held, WorkFolders::MARKER), $old->getTimestamp());
        try {
            $this->assertSame([], BackupRuns::removeWorkFolders());
            $this->assertDirectoryExists($held);
        } finally {
            WorkFolders::release($lock);
        }

        // a run goes on (on another server): no folder is removed
        $legacy = $this->makeFolder($old->copy()->subSecond(), [Define::BACKUP_VERSION_FILE => '{}']);
        $this->makeRun(BackupRun::STATUS_RUNNING, Carbon::now());
        $this->assertSame(0, BackupRuns::markStalled());
        $this->assertDirectoryExists($legacy);
        $this->assertDirectoryExists($held);

        // a folder that changed a short time ago is kept
        BackupRun::query()->update(['status' => BackupRun::STATUS_SUCCEEDED]);
        $recent = $this->makeFolder(Carbon::now()->subMinutes(1), [WorkFolders::MARKER => '{}']);
        $removed = BackupRuns::removeWorkFolders();
        $this->assertDirectoryExists($recent);
        $this->assertArrayNotHasKey(basename($recent), $removed);
        // when nothing runs any more, the ones left behind go
        $this->assertArrayHasKey(basename($held), $removed);
        $this->assertArrayHasKey(basename($legacy), $removed);
    }

    public function testTheBackupFilesAndTheOtherFoldersAreKept(): void
    {
        $old = Carbon::now()->subMinutes(BackupRuns::staleMinutes() + 10);
        // a folder of admin_tmp that is not a backup's (an import), and a backup file
        $other = $this->makeFolder($old, ['import/a.csv' => 'a,b']);
        $name = 'keep' . date('YmdHis') . Str::random(4);
        Storage::disk(Define::DISKNAME_BACKUP_SYNC)->put("list/{$name}.zip", 'zip');
        $work = $this->makeFolder($old->copy()->subSecond(), [WorkFolders::MARKER => '{}']);

        $removed = BackupRuns::removeWorkFolders();

        $this->assertArrayHasKey(basename($work), $removed);
        $this->assertDirectoryExists($other);
        $this->assertTrue(Storage::disk(Define::DISKNAME_BACKUP_SYNC)->exists("list/{$name}.zip"));
    }

    public function testABackupLeavesNoFolderAndNoMarkerInItsFile(): void
    {
        $pending = $this->artisan('exment:backup', ['--target' => BackupTarget::PLUGIN]);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $pending);
        $pending->assertExitCode(0)->run();

        /** @var BackupRun $run */
        $run = BackupRun::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(BackupRun::STATUS_SUCCEEDED, $run->status);
        $path = Storage::disk(Define::DISKNAME_BACKUP_SYNC)->path("list/{$run->file_name}.zip");
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $this->assertFalse($zip->locateName(WorkFolders::MARKER), 'the marker is not in the backup');
        $this->assertNotFalse($zip->locateName(Define::BACKUP_VERSION_FILE));
        $zip->close();

        // the working folder of the backup is gone
        $root = Storage::disk(Define::DISKNAME_ADMIN_TMP)->path('');
        foreach (scandir($root) ?: [] as $entry) {
            if (preg_match(WorkFolders::NAME_PATTERN, $entry) && is_dir(path_join($root, $entry))) {
                $this->assertFileDoesNotExist(path_join($root, $entry, WorkFolders::MARKER), $entry);
            }
        }
    }

    /**
     * A folder of admin_tmp named and last changed at $time.
     *
     * @param array<string, string> $files
     */
    private function makeFolder(Carbon $time, array $files): string
    {
        $root = Storage::disk(Define::DISKNAME_ADMIN_TMP)->path('');
        $dir = path_join($root, $time->format('YmdHis'));
        $this->assertDirectoryDoesNotExist($dir);
        \File::ensureDirectoryExists($dir);
        $this->made[] = $dir;
        foreach ($files as $file => $content) {
            $path = path_join($dir, $file);
            \File::ensureDirectoryExists(dirname($path));
            file_put_contents($path, $content);
            touch($path, $time->getTimestamp());
        }
        touch($dir, $time->getTimestamp());
        return $dir;
    }

    private function makeRun(string $status, Carbon $heartbeat): BackupRun
    {
        $run = new BackupRun();
        $run->uuid = (string) Str::uuid();
        $run->kind = BackupRun::KIND_BACKUP;
        $run->triggered_by = BackupRun::TRIGGER_COMMAND;
        $run->status = $status;
        $run->heartbeat_at = $heartbeat;
        $run->started_at = $heartbeat->copy()->subMinute();
        $run->finished_at = in_array($status, BackupRun::ACTIVE, true) ? null : $heartbeat;
        $run->save();

        return $run;
    }
}
