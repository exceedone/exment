<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Exment;
use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BackupRestore\BackupRuns;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;

/**
 * A backup made by a newer Exment than the one running is refused by the three restores: the
 * command (exment:restore), the screen (a stored backup) and the upload. Nothing is restored: the
 * refusal comes before the backup of the data now and before the maintenance.
 */
class RestoreNewerVersionTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private string $key = '';

    /** @var array<int, string> */
    private array $backupsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Notification::fake();
        $this->backupsBefore = Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list');
        $this->key = 'claudenewer' . substr(md5(uniqid('', true)), 0, 8);
        Exment::resolveVersionUsing(function () {
            return [null, 'v7.3.0'];
        });
    }

    protected function tearDown(): void
    {
        Exment::resolveVersionUsing(null);
        $created = array_diff(Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list'), $this->backupsBefore);
        if (count($created) > 0) {
            Storage::disk(Define::DISKNAME_BACKUP_SYNC)->delete(array_values($created));
        }
        Storage::disk(Define::DISKNAME_ADMIN_TMP)->delete("{$this->key}.zip");
        /** @var \Illuminate\Support\Collection<int, BackupRun> $runs */
        $runs = BackupRun::query()->get();
        foreach ($runs as $run) {
            foreach ([BackupRuns::logFullPath($run), BackupRuns::statusPath($run->uuid), BackupRuns::consolePath($run), BackupRuns::tokenPath($run->uuid), storage_path(path_join(BackupRuns::LOG_DIR, $run->uuid . '.rate'))] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
        System::clearCache();
        parent::tearDown();
    }

    public function testTheCommandRefusesANewerBackup(): void
    {
        $this->storeBackup('v7.3.1');
        $count = \DB::table('custom_tables')->count();

        $pending = $this->artisan('exment:restore', ['file' => $this->key, '--yes' => true, '--backup-first' => true]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsOutputToContain($this->refusal())
            ->assertExitCode(1)
            ->run();

        $this->assertSame($count, \DB::table('custom_tables')->count());
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is not put down');

        // the run is failed with the reason, and no backup of the data now was made
        $run = BackupRun::where('kind', BackupRun::KIND_RESTORE)->orderByDesc('id')->first();
        $this->assertNotNull($run);
        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString($this->refusal(), strval($run->message));
        $created = array_diff(Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list'), $this->backupsBefore);
        $this->assertSame(["list/{$this->key}.zip"], array_values($created));
    }

    public function testTheScreenRefusesANewerStoredBackup(): void
    {
        $this->storeBackup('v7.4.0', 'v7.3.0');
        $runs = BackupRun::query()->count();

        $response = $this->post(admin_url('backup/restore'), ['file' => $this->key]);
        $response->assertJson(['result' => false]);
        $this->assertStringContainsString(esc_html($this->refusal('v7.4.0')), strval($response->json('toastr')));

        // told at once: no run was started
        $this->assertSame($runs, BackupRun::query()->count());
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is not put down');
    }

    public function testTheUploadRefusesANewerBackup(): void
    {
        $runs = BackupRun::query()->count();
        $file = UploadedFile::fake()->createWithContent("{$this->key}.zip", $this->zipContent('v7.3.1'));

        $response = $this->post(admin_url('backup/import'), [
            'upload_zipfile' => $file,
            'restore_keyword' => Define::RESTORE_CONFIRM_KEYWORD,
            'backup_first' => '1',
        ]);
        $response->assertJson(['result' => false]);
        $this->assertStringContainsString(esc_html($this->refusal()), strval($response->json('toastr')));

        $this->assertSame($runs, BackupRun::query()->count());
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is not put down');
    }

    private function refusal(string $backup = 'v7.3.1', string $current = 'v7.3.0'): string
    {
        return strval(exmtrans('backup.message.restore_newer_version', ['backup' => $backup, 'current' => $current]));
    }

    private function storeBackup(string $version, ?string $laravel = null): void
    {
        Storage::disk(Define::DISKNAME_BACKUP_SYNC)->put("list/{$this->key}.zip", $this->zipContent($version, $laravel));
    }

    private function zipContent(string $version, ?string $laravel = null): string
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'exment-zip-');
        try {
            $zip = new \ZipArchive();
            $zip->open($local, \ZipArchive::OVERWRITE);
            $zip->addFromString('table_definition.sql', '-- definition');
            $zip->addFromString(Define::BACKUP_VERSION_FILE, strval(json_encode(['exment' => $version, 'laravel' => $laravel ?? app()->version()])));
            $zip->close();
            return strval(file_get_contents($local));
        } finally {
            @unlink($local);
        }
    }
}
