<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;

/**
 * The backup screen (admin/backup/*) and the exment:backup / exment:restore commands.
 *
 * The backups here hold the plugin folder only, or run a fake mysqldump: the database part runs mysqldump with table
 * locks (MySqlConnection::dumpDatabase()), which would wait on this test's open transaction.
 * A restore is never run: it would replace the shared test database; only its refusals are.
 */
class BackupCoverageTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /**
     * Backup files this test created, deleted again in tearDown()
     *
     * @var array<int, string>
     */
    private array $createdBackups = [];

    /** the folder of the fake mysqldump (fakeMysqlBin()) */
    private ?string $fakeMysqlDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        if (!is_null($this->fakeMysqlDir)) {
            foreach (['mysqldump', 'mysql'] as $name) {
                @unlink("{$this->fakeMysqlDir}/{$name}");
            }
            @rmdir($this->fakeMysqlDir);
            $this->fakeMysqlDir = null;
        }
        if (!empty($this->createdBackups)) {
            $this->backupDisk()->delete($this->createdBackups);
        }
        System::clearCache();
        parent::tearDown();
    }

    public function testBackupScreenSavesShowsRenamesDownloadsAndDeletesABackup(): void
    {
        // the save button backs up the targets of the backup settings
        System::backup_target([BackupTarget::PLUGIN]);
        System::clearCache();

        $before = $this->backupFiles();
        $this->post(admin_url('backup/save'))
            ->assertOk()
            ->assertJson(['result' => true, 'message' => trans('admin.save_succeeded')]);
        $file = $this->newBackup($before);
        $key = pathinfo($file, PATHINFO_FILENAME);
        $this->assertZipHoldsThePlugins($file);

        // the restore dialog of a listed backup names its file
        $modal = $this->get(admin_url("backup/importModal/{$key}"))
            ->assertOk()
            ->assertJson(['title' => exmtrans('backup.restore')]);
        $this->assertStringContainsString("{$key}.zip", (string) $modal->json('body'));

        // a restore needs the confirmation keyword: refused before anything is restored
        $this->post(admin_url('backup/import'), ['restore_zipfile' => $key, 'restore_keyword' => 'claude wrong keyword'])
            ->assertStatus(400)
            ->assertJson(['result' => false, 'toastr' => exmtrans('error.mistake_keyword')]);
        $this->assertFalse(app()->isDownForMaintenance(), 'a restore puts the application down first');

        $newKey = 'claudebackup' . substr(md5(uniqid('', true)), 0, 8);
        $this->post(admin_url('backup/editname'), ['file' => $key, 'filename' => $newKey])
            ->assertOk()
            ->assertJson(['result' => true, 'message' => trans('admin.update_succeeded')]);
        $this->createdBackups[] = "list/{$newKey}.zip";
        $this->assertTrue($this->backupDisk()->exists("list/{$newKey}.zip"));
        $this->assertFalse($this->backupDisk()->exists($file));

        // downloadFile() ends the current output buffer before it streams (ob_end_clean()):
        // give it one of ours, or it would close PHPUnit's
        $level = ob_get_level();
        ob_start();
        try {
            $download = $this->get(admin_url("backup/download/{$newKey}"));
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $download->assertOk();
        $this->assertSame("attachment; filename*=UTF-8''{$newKey}.zip", $download->headers->get('Content-disposition'));
        $this->assertStringStartsWith('PK', (string) $download->streamedContent());

        $this->delete(admin_url('backup/delete'), ['files' => $newKey])
            ->assertOk()
            ->assertJson(['result' => true, 'message' => trans('admin.delete_succeeded')]);
        $this->assertFalse($this->backupDisk()->exists("list/{$newKey}.zip"));
    }

    public function testImportWithoutAFileIsRefused(): void
    {
        $this->post(admin_url('backup/import'), ['restore_keyword' => Define::RESTORE_CONFIRM_KEYWORD])
            ->assertStatus(400)
            ->assertJson(['result' => false, 'toastr' => exmtrans('backup.message.restore_file_error')]);
        $this->assertFalse(app()->isDownForMaintenance(), 'a restore puts the application down first');
    }

    public function testBackupCommandWritesABackupOfTheTarget(): void
    {
        $before = $this->backupFiles();

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::PLUGIN])
            ->assertExitCode(0)
            ->run();

        $this->assertZipHoldsThePlugins($this->newBackup($before));
    }

    public function testBackupCommandFailsWhenTheDatabaseDumpFails(): void
    {
        // a mysqldump that cannot connect (as with a self-signed certificate of the server)
        $this->fakeMysqlBin("echo 'mysqldump: Got error: 2026: TLS/SSL error: self-signed certificate in certificate chain' >&2\nexit 2");
        $before = $this->backupFiles();

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            // one line: the error, and the reason mysqldump gave
            ->expectsOutputToContain(strval(exmtrans('backup.message.backup_error')) . ' ' . strval(exmtrans('backup.message.cmd_check_error', [
                'cmd' => 'mysqldump (exit code 2) mysqldump: Got error: 2026: TLS/SSL error: self-signed certificate in certificate chain',
            ])))
            ->assertExitCode(1)
            ->run();

        $this->assertSame($before, $this->backupFiles(), 'no backup file is written');
    }

    public function testBackupCommandFailsWhenTheDumpStopsAfterItsFirstLines(): void
    {
        // no LOCK TABLES privilege: the file has the first comments and settings, so it is not empty
        $this->fakeMysqlBin("echo '-- MySQL dump 10.13'\necho 'SET NAMES utf8mb4;'\necho \"mysqldump: Got error: 1044: Access denied for user when using LOCK TABLES\" >&2\nexit 2");
        $before = $this->backupFiles();

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain('when using LOCK TABLES')
            ->assertExitCode(1)
            ->run();

        $this->assertSame($before, $this->backupFiles(), 'no backup file is written');
    }

    public function testBackupCommandFailsWhenTheDumpOfOneTableFails(): void
    {
        // the definition (-d) is written, the data of a table (-t) are not
        $this->fakeMysqlBin("case \" \$* \" in *' -t '*) echo 'mysqldump: Error 2013: Lost connection' >&2; exit 3;; esac\necho '-- definition'");
        $before = $this->backupFiles();

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain('Error 2013: Lost connection')
            ->assertExitCode(1)
            ->run();

        $this->assertSame($before, $this->backupFiles(), 'no backup file is written');
    }

    public function testBackupCommandFailsWhenTheDumpWritesNothing(): void
    {
        // a mysqldump that ends with 0 but writes no data
        $this->fakeMysqlBin('exit 0');
        $before = $this->backupFiles();

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain(strval(exmtrans('backup.message.cmd_check_error', [
                'cmd' => 'mysqldump (' . config('exment.backup_info.def_file', 'table_definition.sql') . ': 0 byte)',
            ])))
            ->assertExitCode(1)
            ->run();

        $this->assertSame($before, $this->backupFiles(), 'no backup file is written');
    }

    public function testBackupCommandWritesABackupWhenTheDumpWorks(): void
    {
        // a warning of mysqldump alone is not a failure
        $this->fakeMysqlBin("echo 'mysqldump: [Warning] Using a password on the command line interface can be insecure.' >&2\necho '-- dump'");
        $before = $this->backupFiles();

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->assertExitCode(0)
            ->run();

        $this->assertStringStartsWith('PK', (string) $this->backupDisk()->get($this->newBackup($before)));
    }

    public function testTheBackupScreenShowsAnErrorWhenTheDumpFails(): void
    {
        // the reason holds characters of HTML: the dialog shows the message as HTML
        $reason = 'mysqldump: Got error: 2026: TLS/SSL error <b>self-signed</b> & more';
        $this->fakeMysqlBin("echo '{$reason}' >&2\nexit 2");
        System::backup_target([BackupTarget::DATABASE]);
        System::clearCache();
        $before = $this->backupFiles();

        $response = $this->post(admin_url('backup/save'))
            ->assertOk()
            ->assertJson(['result' => false]);
        $message = (string) $response->json('message');
        $this->assertStringStartsWith(esc_html(exmtrans('backup.message.backup_error')), $message);
        $this->assertStringContainsString(esc_html($reason), $message);
        $this->assertStringNotContainsString('<b>', $message);
        $this->assertSame($before, $this->backupFiles(), 'no backup file is written');
    }

    public function testAFailedAutomaticBackupIsNotRecordedAsDone(): void
    {
        $this->fakeMysqlBin("echo 'mysqldump: Got error: 2026: TLS/SSL error' >&2\nexit 2");
        System::backup_target([BackupTarget::DATABASE]);
        System::backup_enable_automatic(true);
        System::backup_automatic_hour(\Carbon\Carbon::now()->hour);
        System::backup_automatic_executed(null);
        System::clearCache();
        $before = $this->backupFiles();

        $command = app(\Exceedone\Exment\Console\ScheduleCommand::class);
        $backup = new \ReflectionMethod($command, 'backup');
        $backup->setAccessible(true);
        $backup->invoke($command);

        System::clearCache();
        $this->assertEmpty(System::backup_automatic_executed(), 'the next run tries it again');
        $this->assertSame($before, $this->backupFiles(), 'no backup file is written');
    }

    public function testTheDefinitionDumpLeavesOutTheViews(): void
    {
        // the fake mysqldump tells its --ignore-table arguments, then fails
        $this->fakeMysqlBin("for a in \"\$@\"; do case \"\$a\" in --ignore-table=*) printf '[%s] ' \"\$a\" >&2;; esac; done\nexit 2");
        $database = strval(config('database.connections.mysql.database'));

        // the table definition is dumped first: without the views, which need the SHOW VIEW privilege
        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain("[--ignore-table={$database}.view_workflow_start] [--ignore-table={$database}.view_workflow_value_unions]")
            ->assertExitCode(1)
            ->run();
    }

    public function testTheErrorOfTheDumpHasNoPassword(): void
    {
        $detail = \Exceedone\Exment\Database\MySqlConnection::dumpErrorDetail(
            "mysqldump: [Warning] Using a password on the command line interface can be insecure.\nmysqldump: Got error: 1045: Access denied (password s3cret-pw)\n",
            's3cret-pw'
        );
        $this->assertSame('mysqldump: Got error: 1045: Access denied (password ***)', $detail);
    }

    public function testRestoreCommandStopsWhenTheCautionIsNotConfirmed(): void
    {
        $caution = (string) preg_replace('/<br>/u', '', exmtrans('backup.message.restore_caution'));

        $this->runArtisan('exment:restore')
            ->expectsConfirmation($caution, 'no')
            ->assertExitCode(1)
            ->run();
        $this->assertFalse(app()->isDownForMaintenance(), 'a restore puts the application down first');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function runArtisan(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        // artisan() only answers an int when console output mocking is off
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    /**
     * A folder with a fake "mysqldump" and "mysql" (exment.backup_info.mysql_dir): they answer
     * "--version" and "--help", and run $body for a dump. Removed again in tearDown().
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
        $script = "#!/bin/sh\ncase \"\$1\" in\n  --version) echo 'mysqldump  Ver 8.0.0 (fake)'; exit 0;;\n  --help) echo 'fake'; exit 0;;\nesac\n{$body}\n";
        foreach (['mysqldump', 'mysql'] as $name) {
            file_put_contents("{$dir}/{$name}", $script);
            chmod("{$dir}/{$name}", 0700);
        }
        $this->fakeMysqlDir = $dir;
        config(['exment.backup_info.mysql_dir' => $dir]);
    }

    private function backupDisk(): Filesystem
    {
        return Storage::disk(Define::DISKNAME_BACKUP_SYNC);
    }

    /**
     * @return array<int, string>
     */
    private function backupFiles(): array
    {
        return $this->backupDisk()->files('list');
    }

    /**
     * The one backup file that appeared since $before; it is deleted again in tearDown().
     *
     * @param array<int, string> $before
     */
    private function newBackup(array $before): string
    {
        $created = array_values(array_diff($this->backupFiles(), $before));
        $this->createdBackups = array_merge($this->createdBackups, $created);
        $this->assertCount(1, $created, 'one backup file is written');

        return $created[0];
    }

    /**
     * The zip holds the plugin folder (storage/app/plugins), where the test data installed the
     * test plugins.
     */
    private function assertZipHoldsThePlugins(string $file): void
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'claude_backup');
        try {
            file_put_contents($local, (string) $this->backupDisk()->get($file));
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($local) === true, "{$file} is a zip archive");
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[] = (string) $zip->getNameIndex($i);
            }
            $zip->close();
        } finally {
            unlink($local);
        }

        $plugins = array_filter($names, fn (string $name) => str_starts_with($name, 'storage/app/plugins/'));
        $this->assertNotEmpty($plugins, 'the backup holds the plugin folder');
        $this->assertEmpty(array_filter($names, fn (string $name) => str_ends_with($name, '.sql')), 'no database dump was taken');
    }
}
