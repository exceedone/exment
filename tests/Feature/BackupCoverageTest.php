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
 * The backups here hold the plugin folder only: the database part runs mysqldump with table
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

    /** @var array<int, string> the folders of restoreFolder() */
    private array $restoreFolders = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        \Exceedone\Exment\Database\MySqlConnection::localInfileUsing(null);
        foreach ($this->restoreFolders as $dir) {
            foreach (glob("{$dir}/*") ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        $this->restoreFolders = [];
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
            ->expectsOutputToContain(strval(exmtrans('backup.message.backup_error')))
            // the hint about TLS
            ->expectsOutputToContain(strval(exmtrans('backup.message.tls_hint')))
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
            ->expectsOutputToContain(strval(exmtrans('backup.message.dump_empty', ['file' => config('exment.backup_info.def_file', 'table_definition.sql')])))
            ->assertExitCode(1)
            ->run();

        $this->assertSame($before, $this->backupFiles(), 'no backup file is written');
    }

    public function testTheBackupScreenShowsAnErrorWhenTheDumpFails(): void
    {
        // the reason holds characters of HTML: toastr shows the message as HTML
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

        // the run is recorded as failed, not as a success
        $run = \Exceedone\Exment\Model\BackupRun::where('uuid', $response->json('run'))->first();
        $this->assertNotNull($run);
        $this->assertSame(\Exceedone\Exment\Model\BackupRun::STATUS_FAILED, $run->status);
        $this->assertSame($before, $this->backupFiles(), 'no backup file is written');
        // the message tells where the log of the run is
        $this->assertStringContainsString(esc_html(\Exceedone\Exment\Services\BackupRestore\BackupRuns::logRelativePath($run)), $message);
    }

    public function testBackupCommandFailsWhenTheDefinitionDumpStopsPartWay(): void
    {
        // a mysqldump that ends with 0 but stops part way: no "-- Dump completed" at the end
        $this->fakeMysqlBin("echo '-- MySQL dump'
echo 'CREATE TABLE `a` (`id` int);'
exit 0");
        $before = $this->backupFiles();

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain(strval(exmtrans('backup.message.dump_incomplete', ['file' => config('exment.backup_info.def_file', 'table_definition.sql')])))
            ->assertExitCode(1)
            ->run();

        $this->assertSame($before, $this->backupFiles(), 'no backup file is written');
    }

    public function testBackupCommandFailsWhenTheDumpOfATableStopsPartWay(): void
    {
        // the definition (-d) is written to the end, the data of a table (-t) is not
        $this->fakeMysqlBin(implode("
", [
            "case \" $* \" in",
            "  *' -d '*) echo '-- MySQL dump'; echo 'CREATE TABLE `a` (`id` int);'; echo '-- Dump completed on 2026-12-02  9:00:00';;",
            "  *) echo '-- MySQL dump'; echo 'INSERT INTO `a` VALUES (1);';;",
            "esac",
            "exit 0",
        ]));
        $before = $this->backupFiles();

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain(strval(exmtrans('backup.message.backup_error')))
            ->assertExitCode(1)
            ->run();

        $this->assertSame($before, $this->backupFiles(), 'no backup file is written');
    }

    public function testTheDumpAsksForTheLineAtTheEnd(): void
    {
        // the fake mysqldump tells its arguments, then fails: --comments comes after the options of .env
        config(['exment.backup_info.dump_options' => '--skip-comments']);
        $this->fakeMysqlBin("echo \"ARGS: \$*\" >&2
exit 2");

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain('--comments -d')
            ->assertExitCode(1)
            ->run();
    }

    public function testTheLogOfAFailedBackupHasNoPassword(): void
    {
        // a password with the characters of a shell and of JSON
        $password = "p'a\"ss \w$(rd)";
        config(['database.connections.mysql.password' => $password]);
        $this->fakeMysqlBin("echo \"mysqldump: Got error: 1045: Access denied (\$*)\" >&2
exit 2");

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->assertExitCode(1)
            ->run();

        $run = \Exceedone\Exment\Model\BackupRun::query()->orderByDesc('id')->first();
        $this->assertNotNull($run);
        $log = strval(@file_get_contents(\Exceedone\Exment\Services\BackupRestore\BackupRuns::logFullPath($run)));
        $this->assertNotSame('', $log);
        foreach ([$password, escapeshellarg($password), substr(strval(json_encode($password)), 1, -1)] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }
    }

    public function testTheErrorOfTheDumpHasNoPassword(): void
    {
        $detail = \Exceedone\Exment\Database\MySqlConnection::dumpErrorDetail(
            "mysqldump: [Warning] Using a password on the command line interface can be insecure.\nmysqldump: Got error: 1045: Access denied (password s3cret-pw)\n",
            's3cret-pw'
        );
        $this->assertSame('mysqldump: Got error: 1045: Access denied (password ***)', $detail);
    }

    public function testTotalUpdateStopsWhenTheBackupFails(): void
    {
        $this->fakeMysqlBin("echo 'mysqldump: Got error: 2026: TLS/SSL error' >&2\nexit 2");
        $log = \Log::spy();

        // the update is not run after a failed backup; the site is up again
        $this->runArtisan('exment:total-update', ['--publish' => 0])
            ->expectsOutputToContain('TLS/SSL error')
            ->assertExitCode(1)
            ->run();
        $this->assertFalse(app()->isDownForMaintenance(), 'the maintenance mode is ended');
        // and kept in the log
        $log->shouldHaveReceived('error')->withArgs(function ($message) {
            return is_string($message) && str_contains($message, 'total-update stopped') && str_contains($message, 'TLS/SSL error');
        });
    }

    public function testAShortPasswordIsMaskedOnlyInItsArgument(): void
    {
        // a password of a few letters is not replaced in the words: only the argument is masked
        $detail = \Exceedone\Exment\Database\MySqlConnection::dumpErrorDetail(
            "mysqldump: Got error: 2026: TLS/SSL error in mysqldump --password='ab' --host=db\n",
            'ab'
        );
        $this->assertSame('mysqldump: Got error: 2026: TLS/SSL error in mysqldump --password=*** --host=db', $detail);
    }

    public function testTheOptionsOfEnvGoToMysqldump(): void
    {
        // the fake mysqldump tells its arguments, then fails
        $this->fakeMysqlBin("echo \"args: \$*\" >&2\nexit 2");
        config(['exment.backup_info.dump_options' => '--ssl-mode=DISABLED  --skip-ssl-verify-server-cert']);

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain('--ssl-mode=DISABLED --skip-ssl-verify-server-cert')
            ->assertExitCode(1)
            ->run();
    }

    public function testTheOptionsOfEnvAreEscaped(): void
    {
        config(['exment.backup_info.restore_options' => "--ssl-mode=DISABLED ;rm\t--x=\$(id)"]);
        $this->assertSame(
            implode(' ', [escapeshellarg('--ssl-mode=DISABLED'), escapeshellarg(';rm'), escapeshellarg('--x=$(id)')]),
            \Exceedone\Exment\Database\MySqlConnection::clientOptions('restore_options')
        );
        config(['exment.backup_info.restore_options' => null]);
        $this->assertSame('', \Exceedone\Exment\Database\MySqlConnection::clientOptions('restore_options'));
    }

    public function testTheSslCaOfPdoGoesToMysqldump(): void
    {
        // the fake mysqldump tells each of its arguments, then fails
        $this->fakeMysqlBin("for a in \"\$@\"; do printf '[%s] ' \"\$a\" >&2; done\nexit 2");
        $ca = "/tmp/exment ca/it's-ca.pem";
        $this->setPdoOptions(['SSL_CA' => $ca]);
        config(['exment.backup_info.dump_options' => null]);

        $this->assertSame(escapeshellarg('--ssl-ca=' . $ca), \Exceedone\Exment\Database\MySqlConnection::sslOptions());
        $this->assertSame(escapeshellarg('--ssl-ca=' . $ca), \Exceedone\Exment\Database\MySqlConnection::clientArguments('dump_options'));

        // the path is one argument of mysqldump
        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain("[--ssl-ca={$ca}]")
            ->assertExitCode(1)
            ->run();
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

    public function testWithoutTheSslCaOfPdoNoTlsOptionIsGiven(): void
    {
        $this->fakeMysqlBin("for a in \"\$@\"; do printf '[%s] ' \"\$a\" >&2; done\nexit 2");
        $this->setPdoOptions([]);
        config(['exment.backup_info.dump_options' => null, 'exment.backup_info.restore_options' => null]);

        $connection = \Exceedone\Exment\Database\MySqlConnection::class;
        $this->assertSame('', $connection::sslOptions());
        $this->assertSame('', $connection::clientArguments('dump_options'));
        $this->assertSame('', $connection::clientArguments('restore_options'));

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain('[--no-tablespaces]')
            ->doesntExpectOutputToContain('--ssl-')
            ->assertExitCode(1)
            ->run();
    }

    public function testTheTlsFilesOfPdoAreMapped(): void
    {
        $this->setPdoOptions([
            'SSL_KEY' => '/etc/exment/client-key.pem',
            'SSL_CERT' => '/etc/exment/client-cert.pem',
            'SSL_CAPATH' => '/etc/ssl/certs',
            'SSL_CA' => '/etc/exment/ca.pem',
        ]);
        $this->assertSame(implode(' ', [
            escapeshellarg('--ssl-ca=/etc/exment/ca.pem'),
            escapeshellarg('--ssl-capath=/etc/ssl/certs'),
            escapeshellarg('--ssl-cert=/etc/exment/client-cert.pem'),
            escapeshellarg('--ssl-key=/etc/exment/client-key.pem'),
        ]), \Exceedone\Exment\Database\MySqlConnection::sslOptions());

        // an empty value is not given
        $this->setPdoOptions(['SSL_CA' => '', 'SSL_CERT' => '/etc/exment/client-cert.pem']);
        $this->assertSame(escapeshellarg('--ssl-cert=/etc/exment/client-cert.pem'), \Exceedone\Exment\Database\MySqlConnection::sslOptions());
    }

    public function testTheCipherAndTheServerCheckOfPdoGoToTheMysqlClient(): void
    {
        // the client of MySQL (8.0 or later) has no --ssl-verify-server-cert: --ssl-mode
        $this->fakeMysqlBin("for a in \"\$@\"; do printf '[%s] ' \"\$a\" >&2; done\nexit 2");
        $connection = \Exceedone\Exment\Database\MySqlConnection::class;
        config(['exment.backup_info.dump_options' => null, 'exment.backup_info.restore_options' => null]);

        $this->setPdoOptions(['SSL_CA' => '/etc/exment/ca.pem', 'SSL_CIPHER' => 'TLS_AES_256_GCM_SHA384', 'SSL_VERIFY_SERVER_CERT' => true]);
        $expected = implode(' ', [
            escapeshellarg('--ssl-ca=/etc/exment/ca.pem'),
            escapeshellarg('--ssl-cipher=TLS_AES_256_GCM_SHA384'),
            escapeshellarg('--ssl-mode=VERIFY_IDENTITY'),
        ]);
        $this->assertSame($expected, $connection::sslOptions('dump_options'));
        $this->assertSame($expected, $connection::clientArguments('restore_options'));

        // false is set: PDO does not check the server certificate, the client neither. The client
        // would check the chain of the certificate with --ssl-ca even with --ssl-mode=REQUIRED: no CA
        $this->setPdoOptions(['SSL_CA' => '/etc/exment/ca.pem', 'SSL_VERIFY_SERVER_CERT' => false]);
        $this->assertSame(escapeshellarg('--ssl-mode=REQUIRED'), $connection::sslOptions('dump_options'));
        $this->setPdoOptions(['SSL_CAPATH' => '/etc/ssl/certs', 'SSL_CERT' => '/etc/exment/client-cert.pem', 'SSL_VERIFY_SERVER_CERT' => false]);
        $this->assertSame(implode(' ', [
            escapeshellarg('--ssl-cert=/etc/exment/client-cert.pem'),
            escapeshellarg('--ssl-mode=REQUIRED'),
        ]), $connection::sslOptions('dump_options'));

        // the check of the name of the server needs a CA on the client of MySQL
        $this->setPdoOptions(['SSL_CERT' => '/etc/exment/client-cert.pem', 'SSL_VERIFY_SERVER_CERT' => true]);
        $this->assertSame(escapeshellarg('--ssl-cert=/etc/exment/client-cert.pem'), $connection::sslOptions('dump_options'));

        // without another TLS option, no --ssl-mode
        $this->setPdoOptions(['SSL_VERIFY_SERVER_CERT' => false]);
        $this->assertSame('', $connection::sslOptions('dump_options'));
    }

    public function testTheServerCheckOfPdoGoesToTheMariaDBClient(): void
    {
        $this->fakeMysqlBin("for a in \"\$@\"; do printf '[%s] ' \"\$a\" >&2; done\nexit 2", null, 'Ver 10.19 Distrib 10.11.6-MariaDB, for debian-linux-gnu (x86_64)');
        $connection = \Exceedone\Exment\Database\MySqlConnection::class;
        config(['exment.backup_info.dump_options' => null, 'exment.backup_info.restore_options' => null]);

        $this->setPdoOptions(['SSL_CA' => '/etc/exment/ca.pem', 'SSL_KEY' => '/etc/exment/client-key.pem', 'SSL_CERT' => '/etc/exment/client-cert.pem', 'SSL_VERIFY_SERVER_CERT' => true]);
        $this->assertSame(implode(' ', [
            escapeshellarg('--ssl-ca=/etc/exment/ca.pem'),
            escapeshellarg('--ssl-cert=/etc/exment/client-cert.pem'),
            escapeshellarg('--ssl-key=/etc/exment/client-key.pem'),
            escapeshellarg('--ssl-verify-server-cert'),
        ]), $connection::clientArguments('restore_options'));

        // false is set: PDO does not check the server certificate, even with a wrong CA. The client
        // checks the chain with --ssl-ca even with --skip-ssl-verify-server-cert: TLS, without the CA
        $this->setPdoOptions(['SSL_CA' => '/etc/exment/ca.pem', 'SSL_VERIFY_SERVER_CERT' => false]);
        $this->assertSame(implode(' ', [
            escapeshellarg('--ssl'),
            escapeshellarg('--skip-ssl-verify-server-cert'),
        ]), $connection::sslOptions('dump_options'));

        // the key and the certificate of the client are kept
        $this->setPdoOptions(['SSL_CA' => '/etc/exment/ca.pem', 'SSL_KEY' => '/etc/exment/client-key.pem', 'SSL_CERT' => '/etc/exment/client-cert.pem', 'SSL_CIPHER' => 'TLS_AES_256_GCM_SHA384', 'SSL_VERIFY_SERVER_CERT' => false]);
        $this->assertSame(implode(' ', [
            escapeshellarg('--ssl-cert=/etc/exment/client-cert.pem'),
            escapeshellarg('--ssl-key=/etc/exment/client-key.pem'),
            escapeshellarg('--ssl-cipher=TLS_AES_256_GCM_SHA384'),
            escapeshellarg('--ssl'),
            escapeshellarg('--skip-ssl-verify-server-cert'),
        ]), $connection::sslOptions('dump_options'));

        // each one is one argument of mysqldump
        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain('[--ssl-key=/etc/exment/client-key.pem] [--ssl-cipher=TLS_AES_256_GCM_SHA384] [--ssl] [--skip-ssl-verify-server-cert]')
            ->doesntExpectOutputToContain('--ssl-ca')
            ->assertExitCode(1)
            ->run();

        // with only "false", PDO connects without TLS: the client of MariaDB before 11.4 too
        $this->setPdoOptions(['SSL_VERIFY_SERVER_CERT' => false]);
        $this->assertSame(escapeshellarg('--skip-ssl-verify-server-cert'), $connection::sslOptions('dump_options'));
    }

    public function testTheMariaDBClient114WithoutTlsIsGivenSkipSsl(): void
    {
        // the client of MariaDB 11.4 or later uses TLS by default; PDO without a TLS option does not
        $this->fakeMysqlBin("for a in \"\$@\"; do printf '[%s] ' \"\$a\" >&2; done\nexit 2", null, 'from 11.8.9-MariaDB, client 10.19 for debian-linux-gnu (x86_64)');
        $connection = \Exceedone\Exment\Database\MySqlConnection::class;
        $this->setPdoOptions([]);
        config(['exment.backup_info.dump_options' => null, 'exment.backup_info.restore_options' => null]);

        $this->assertSame('11.8.9', $connection::mariaDBClientVersion('dump_options'));
        $this->assertTrue($connection::clientUsesTlsByDefault('restore_options'));
        $this->assertSame(escapeshellarg('--skip-ssl'), $connection::sslOptions('dump_options'));
        $this->assertSame(escapeshellarg('--skip-ssl'), $connection::clientArguments('restore_options'));

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain('[--skip-ssl]')
            ->assertExitCode(1)
            ->run();

        // the options of .env come after it (and can turn TLS on again)
        config(['exment.backup_info.dump_options' => '--defaults-extra-file=/etc/exment/my.cnf --quick']);
        $this->assertSame(implode(' ', [
            escapeshellarg('--defaults-extra-file=/etc/exment/my.cnf'),
            escapeshellarg('--skip-ssl'),
            escapeshellarg('--quick'),
        ]), $connection::clientArguments('dump_options'));

        // an option of TLS in .env: the client is left as it is set there
        foreach (['--ssl', '--ssl-mode=REQUIRED', '--skip-ssl', '--ssl-ca=/etc/exment/ca.pem', '--tls-version=TLSv1.3'] as $option) {
            config(['exment.backup_info.restore_options' => $option]);
            $this->assertSame('', $connection::sslOptions('restore_options'), $option);
            $this->assertSame(escapeshellarg($option), $connection::clientArguments('restore_options'), $option);
        }

        // with a TLS option of PDO, no --skip-ssl
        config(['exment.backup_info.restore_options' => null]);
        $this->setPdoOptions(['SSL_CA' => '/etc/exment/ca.pem']);
        $this->assertSame(escapeshellarg('--ssl-ca=/etc/exment/ca.pem'), $connection::sslOptions('restore_options'));
    }

    public function testTheMariaDBClientBefore114IsNotGivenSkipSsl(): void
    {
        $connection = \Exceedone\Exment\Database\MySqlConnection::class;
        foreach (['from 11.3.2-MariaDB, client 10.19 for debian-linux-gnu (x86_64)' => '11.3.2', 'Ver 10.19 Distrib 10.11.6-MariaDB, for debian-linux-gnu (x86_64)' => '10.11.6'] as $version => $expected) {
            $this->fakeMysqlBin('exit 2', null, $version);
            $this->setPdoOptions([]);
            config(['exment.backup_info.dump_options' => null]);

            $this->assertSame($expected, $connection::mariaDBClientVersion('dump_options'));
            $this->assertFalse($connection::clientUsesTlsByDefault('dump_options'));
            $this->assertSame('', $connection::sslOptions('dump_options'));
        }

        // the client of MySQL
        $this->fakeMysqlBin('exit 2', null, 'Ver 8.4.3 for Linux on x86_64 (MySQL Community Server - GPL)');
        $this->assertNull($connection::mariaDBClientVersion('dump_options'));
        $this->assertSame('', $connection::sslOptions('dump_options'));
    }

    public function testAnEmptyCipherOfPdoIsNotGiven(): void
    {
        $this->setPdoOptions(['SSL_CA' => '/etc/exment/ca.pem', 'SSL_CIPHER' => '']);
        $this->assertSame(escapeshellarg('--ssl-ca=/etc/exment/ca.pem'), \Exceedone\Exment\Database\MySqlConnection::sslOptions('restore_options'));
    }

    public function testTheOptionsOfEnvComeAfterTheTlsOptionsOfPdo(): void
    {
        $this->fakeMysqlBin("for a in \"\$@\"; do printf '[%s] ' \"\$a\" >&2; done\nexit 2");
        $this->setPdoOptions(['SSL_CA' => '/etc/exment/ca.pem']);
        config(['exment.backup_info.dump_options' => '--defaults-extra-file=/etc/exment/my.cnf --ssl-ca=/etc/exment/other-ca.pem --ssl-mode=DISABLED']);

        // --defaults-extra-file stays first (mysqldump takes it only there)
        $this->assertSame(implode(' ', [
            escapeshellarg('--defaults-extra-file=/etc/exment/my.cnf'),
            escapeshellarg('--ssl-ca=/etc/exment/ca.pem'),
            escapeshellarg('--ssl-ca=/etc/exment/other-ca.pem'),
            escapeshellarg('--ssl-mode=DISABLED'),
        ]), \Exceedone\Exment\Database\MySqlConnection::clientArguments('dump_options'));

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain('[--defaults-extra-file=/etc/exment/my.cnf] [--ssl-ca=/etc/exment/ca.pem] [--ssl-ca=/etc/exment/other-ca.pem] [--ssl-mode=DISABLED]')
            ->assertExitCode(1)
            ->run();
    }

    public function testTheLoginPathOfEnvStaysFirst(): void
    {
        $this->fakeMysqlBin("for a in \"\$@\"; do printf '[%s] ' \"\$a\" >&2; done\nexit 2");
        $this->setPdoOptions(['SSL_CA' => '/etc/exment/ca.pem']);
        $connection = \Exceedone\Exment\Database\MySqlConnection::class;

        // mysql and mysqldump take --login-path and --no-login-paths only as the first options
        config(['exment.backup_info.dump_options' => '--login-path=exment --ssl-mode=VERIFY_CA']);
        $this->assertSame(implode(' ', [
            escapeshellarg('--login-path=exment'),
            escapeshellarg('--ssl-ca=/etc/exment/ca.pem'),
            escapeshellarg('--ssl-mode=VERIFY_CA'),
        ]), $connection::clientArguments('dump_options'));

        config(['exment.backup_info.restore_options' => '--no-defaults --no-login-paths']);
        $this->assertSame(implode(' ', [
            escapeshellarg('--no-defaults'),
            escapeshellarg('--no-login-paths'),
            escapeshellarg('--ssl-ca=/etc/exment/ca.pem'),
        ]), $connection::clientArguments('restore_options'));

        $this->runArtisan('exment:backup', ['--target' => BackupTarget::DATABASE])
            ->expectsOutputToContain('[--login-path=exment] [--ssl-ca=/etc/exment/ca.pem] [--ssl-mode=VERIFY_CA]')
            ->assertExitCode(1)
            ->run();
    }

    public function testTheCheckOfARestoreUsesTheSslCaOfPdo(): void
    {
        // the fake mysql tells its arguments and does not connect
        $this->fakeMysqlBin('exit 0', "for a in \"\$@\"; do printf '[%s] ' \"\$a\" >&2; done\nexit 1");
        $this->setPdoOptions(['SSL_CA' => '/etc/exment/ca.pem']);
        config(['exment.backup_info.restore_options' => '--ssl-mode=REQUIRED']);
        $dir = $this->restoreFolder(['table_definition.sql' => '-- definition', 'custom_tables.sql' => 'INSERT INTO x VALUES (1);']);

        $e = $this->restoreFailure(function () use ($dir) {
            \ExmentDB::checkRestore($dir);
        });
        $this->assertFalse($e->databaseChanged());
        $this->assertStringContainsString('[--ssl-ca=/etc/exment/ca.pem] [--ssl-mode=REQUIRED] [--default-character-set=', $e->getMessage());
        $this->assertStringContainsString('[-e] [SELECT 1]', $e->getMessage());
    }

    public function testTheTlsErrorsAreKnown(): void
    {
        $connection = \Exceedone\Exment\Database\MySqlConnection::class;
        $this->assertTrue($connection::isTlsError('ERROR 2026 (HY000): TLS/SSL error: self-signed certificate in certificate chain'));
        $this->assertTrue($connection::isTlsError('mysqldump: Got error: 2026: TLS/SSL error: SSL is required, but the server does not support it'));
        $this->assertFalse($connection::isTlsError('mysqldump: Got error: 1045: Access denied for user'));
    }

    public function testARestoreWithAnEmptyFileChangesNothing(): void
    {
        $this->fakeMysqlBin('exit 0');
        $dir = $this->restoreFolder(['table_definition.sql' => '', 'custom_tables.sql' => 'INSERT INTO x VALUES (1);']);

        $e = $this->restoreFailure(function () use ($dir) {
            \ExmentDB::checkRestore($dir);
        });
        $this->assertFalse($e->databaseChanged());
        $this->assertSame(strval(exmtrans('backup.message.restore_nothing_restored', [
            'reason' => exmtrans('backup.message.restore_empty_file', ['file' => 'table_definition.sql']),
        ])), $e->getMessage());
    }

    public function testARestoreWithTheDataOfATableCutShortChangesNothing(): void
    {
        $this->fakeMysqlBin('exit 0');
        // mysqldump of a user without LOCK TABLES: the first lines only, one table among good ones
        $head = "-- MySQL dump 10.13  Distrib 8.4.10, for Linux (aarch64)\n--\n/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n";
        $mariadb = "/*M!999999\\- enable the sandbox mode */ \n-- MariaDB dump 10.19-11.8.9-MariaDB, for debian-linux-gnu (aarch64)\n--\n";
        $foot = "/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n\n-- Dump completed on 2026-12-24 10:00:00\n";
        $good = [
            'table_definition.sql' => $head . $foot,
            // a table without a row, mariadb-dump, and dumps without comments (skip-comments, compact)
            'roles.sql' => "{$head}LOCK TABLES `roles` WRITE;\nUNLOCK TABLES;\n{$foot}",
            'custom_forms.sql' => "{$mariadb}INSERT INTO `custom_forms` VALUES (1);\n{$foot}",
            'custom_tables.sql' => "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE */;\nINSERT INTO `custom_tables` VALUES (1);\n/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n",
            'custom_views.sql' => "INSERT INTO `custom_views` VALUES (1);\n",
        ];
        \ExmentDB::checkRestore($this->restoreFolder($good));

        foreach ([$head, $mariadb, "{$head}INSERT INTO `custom_columns` VALUES (1),(2"] as $data) {
            $dir = $this->restoreFolder(array_merge($good, ['custom_columns.sql' => $data]));
            $count = \DB::table('custom_columns')->count();
            $e = $this->restoreFailure(function () use ($dir) {
                \ExmentDB::restoreDatabase($dir);
            });
            $this->assertFalse($e->databaseChanged());
            $this->assertSame(strval(exmtrans('backup.message.restore_nothing_restored', [
                'reason' => exmtrans('backup.message.dump_incomplete', ['file' => 'custom_columns.sql']),
            ])), $e->getMessage());
            $this->assertSame($count, \DB::table('custom_columns')->count());
        }
    }

    public function testARestoreWhoseClientCannotConnectChangesNothing(): void
    {
        $this->fakeMysqlBin('exit 0', "echo 'ERROR 2026 (HY000): TLS/SSL error: self-signed certificate in certificate chain' >&2\nexit 1");
        $dir = $this->restoreFolder(['table_definition.sql' => '-- definition', 'custom_tables.sql' => 'INSERT INTO x VALUES (1);']);
        $count = \DB::table('custom_tables')->count();

        $e = $this->restoreFailure(function () use ($dir) {
            \ExmentDB::restoreDatabase($dir);
        });
        $this->assertFalse($e->databaseChanged());
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_nothing_restored', ['reason' => ''])), $e->getMessage());
        $this->assertStringContainsString('self-signed certificate', $e->getMessage());
        $this->assertStringContainsString(strval(exmtrans('backup.message.tls_hint')), $e->getMessage());
        // nothing was truncated
        $this->assertSame($count, \DB::table('custom_tables')->count());
    }

    public function testARestoreWhoseImportFailsSaysItStoppedMidway(): void
    {
        // SELECT 1 is answered; the import of a file fails
        $this->fakeMysqlBin('exit 0', "for a in \"\$@\"; do [ \"\$a\" = '-e' ] && exit 0; done\necho 'ERROR 1064 (42000): syntax error' >&2\nexit 1");
        $dir = $this->restoreFolder(['table_definition.sql' => '-- definition']);

        $e = $this->restoreFailure(function () use ($dir) {
            \ExmentDB::restoreDatabase($dir);
        });
        $this->assertTrue($e->databaseChanged());
        $this->assertSame(strval(exmtrans('backup.message.restore_stopped_midway', [
            'reason' => exmtrans('backup.message.restore_import_failed', ['file' => 'table_definition.sql', 'code' => 1, 'detail' => 'ERROR 1064 (42000): syntax error']),
        ])), $e->getMessage());
    }

    public function testRestoreCommandSaysNothingWasRestored(): void
    {
        $this->fakeMysqlBin('exit 0', "echo 'ERROR 2026 (HY000): SSL is required, but the server does not support it' >&2\nexit 1");

        // a backup of the plugin folder, and a definition in it (zip made here)
        $name = 'claudenothing' . substr(md5(uniqid('', true)), 0, 8);
        $zipPath = tempnam(sys_get_temp_dir(), 'exment-zip-');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $zip->addFromString('table_definition.sql', '-- definition');
        $zip->close();
        $this->backupDisk()->put("list/{$name}.zip", (string) file_get_contents($zipPath));
        @unlink($zipPath);
        $this->createdBackups[] = "list/{$name}.zip";
        $count = \DB::table('custom_tables')->count();

        $this->runArtisan('exment:restore', ['file' => $name, '--yes' => true])
            ->expectsOutputToContain(strval(exmtrans('backup.message.restore_nothing_restored', ['reason' => ''])))
            ->assertExitCode(1)
            ->run();

        $this->assertSame($count, \DB::table('custom_tables')->count());
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is up again');
    }

    /**
     * The failure of a restore that $call makes (the test fails when it does not fail).
     */
    private function restoreFailure(callable $call): \Exceedone\Exment\Exceptions\RestoreFailedException
    {
        try {
            $call();
        } catch (\Throwable $e) {
            if ($e instanceof \Exceedone\Exment\Exceptions\RestoreFailedException) {
                return $e;
            }
            throw $e;
        }
        $this->fail('the restore did not stop');
    }

    /**
     * A folder of an unzipped backup with the files given; removed again in tearDown().
     *
     * @param array<string, string> $files name => contents
     */
    private function restoreFolder(array $files): string
    {
        $dir = sys_get_temp_dir() . '/exment-restore-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        foreach ($files as $name => $contents) {
            file_put_contents("{$dir}/{$name}", $contents);
        }
        $this->restoreFolders[] = $dir;
        return $dir;
    }

    public function testAFailedAutomaticBackupIsLoggedAndTriedAgain(): void
    {
        $this->fakeMysqlBin("echo 'mysqldump: Got error: 2026: TLS/SSL error: self-signed certificate' >&2\nexit 2");
        System::backup_enable_automatic(true);
        System::backup_automatic_hour(\Carbon\Carbon::now()->hour);
        System::backup_target([BackupTarget::DATABASE]);
        System::backup_automatic_executed(null);
        System::clearCache();
        $log = \Log::spy();

        // the backup of the schedule (exment:schedule), called as it does
        $command = app(\Exceedone\Exment\Console\ScheduleCommand::class);
        $method = new \ReflectionMethod($command, 'backup');
        $method->setAccessible(true);
        $method->invoke($command);

        // not recorded as done: the next run tries it again
        System::clearCache();
        $this->assertTrue(is_nullorempty(System::backup_automatic_executed()), 'a failed backup is not recorded as done');
        // the reason is in the log, and that the automatic backup failed
        $log->shouldHaveReceived('error')->withArgs(function ($message) {
            return is_string($message) && str_contains($message, 'backup failed') && str_contains($message, 'TLS/SSL error');
        });
        $log->shouldHaveReceived('error')->withArgs(function ($message) {
            return is_string($message) && str_contains($message, 'the automatic backup failed');
        });
    }

    public function testTheLogOfTheMaskerKeepsTheErrorOfTheClient(): void
    {
        // the name of a client before a colon is not a connection string
        $text = 'mysql: ERROR 2026 (HY000): TLS/SSL error: SSL is required, but the server does not support it';
        $this->assertSame($text, \Exceedone\Exment\Services\BackupRestore\SecretMasker::mask($text));
        $this->assertStringNotContainsString('dbname=exment', \Exceedone\Exment\Services\BackupRestore\SecretMasker::mask('mysql:host=db;dbname=exment'));
    }

    public function testARestoreWhoseBackupFirstFailsSaysNothingWasRestored(): void
    {
        $this->fakeMysqlBin("echo 'mysqldump: Got error: 2026: TLS/SSL error: self-signed certificate in certificate chain' >&2\nexit 2", 'exit 0');
        System::backup_target([BackupTarget::DATABASE]);
        System::clearCache();

        $name = 'claudefirst' . substr(md5(uniqid('', true)), 0, 8);
        $zipPath = tempnam(sys_get_temp_dir(), 'exment-zip-');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $zip->addFromString('table_definition.sql', '-- definition');
        $zip->close();
        $this->backupDisk()->put("list/{$name}.zip", (string) file_get_contents($zipPath));
        @unlink($zipPath);
        $this->createdBackups[] = "list/{$name}.zip";
        $count = \DB::table('custom_tables')->count();

        // the normal message and exit 1, not a trace of an exception
        $this->runArtisan('exment:restore', ['file' => $name, '--yes' => true, '--backup-first' => true])
            ->expectsOutputToContain(strval(exmtrans('backup.message.restore_safety_backup_failed', ['reason' => ''])))
            ->assertExitCode(1)
            ->run();

        $this->assertSame($count, \DB::table('custom_tables')->count());
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is up again');

        // the run says why, once, with the hint about TLS
        $run = \Exceedone\Exment\Model\BackupRun::where('kind', \Exceedone\Exment\Model\BackupRun::KIND_RESTORE)->orderByDesc('id')->first();
        $this->assertNotNull($run);
        $this->assertSame(\Exceedone\Exment\Model\BackupRun::STATUS_FAILED, $run->status);
        $message = strval($run->message);
        $this->assertStringNotContainsString('RuntimeException', $message);
        $this->assertStringContainsString('TLS/SSL error', $message);
        $this->assertStringContainsString(strval(exmtrans('backup.message.tls_hint')), $message);
    }

    public function testAnEmptyZipIsNotRestored(): void
    {
        $this->fakeMysqlBin('exit 0');
        // a file of 0 bytes: ZipArchive opens it as an archive without entries
        $name = 'claudeempty' . substr(md5(uniqid('', true)), 0, 8);
        $this->backupDisk()->put("list/{$name}.zip", '');
        $this->createdBackups[] = "list/{$name}.zip";

        $this->runArtisan('exment:restore', ['file' => $name, '--yes' => true])
            ->expectsOutputToContain(strval(exmtrans('backup.message.restore_zip_empty')))
            ->assertExitCode(1)
            ->run();
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is up again');
    }

    public function testABackupWithNothingOrWithoutTheDefinitionIsNotRestored(): void
    {
        $this->fakeMysqlBin('exit 0');

        // only the file of the versions
        $e = $this->restoreFailure(function () {
            \ExmentDB::checkRestore($this->restoreFolder([Define::BACKUP_VERSION_FILE => '{}']));
        });
        $this->assertFalse($e->databaseChanged());
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_backup_empty')), $e->getMessage());

        // data of the database without the definition of the tables
        $e = $this->restoreFailure(function () {
            \ExmentDB::checkRestore($this->restoreFolder(['custom_tables.sql' => 'INSERT INTO x VALUES (1);', 'exm__abc.tsv' => "id\n1\n"]));
        });
        $this->assertFalse($e->databaseChanged());
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_no_definition', ['file' => 'table_definition.sql'])), $e->getMessage());
    }

    public function testABackupOfTheFilesOnlyIsNotRefused(): void
    {
        // the client is not asked: the database is not changed
        $this->fakeMysqlBin('exit 0', "echo 'not to be called' >&2\nexit 1");
        \ExmentDB::checkRestore($this->restoreFolder(['plugin.txt' => 'a file of a folder']));
        $this->addToAssertionCount(1);
    }

    public function testARestoreWithoutLocalInfileChangesNothing(): void
    {
        $this->fakeMysqlBin('exit 0', 'exit 0');
        $dir = $this->restoreFolder(['table_definition.sql' => "-- definition\n-- Dump completed on 2026-11-29  7:05:41\n", 'exm__abc.tsv' => "id\n1\n"]);

        // the server does not allow it (local_infile=OFF, the default of MySQL 8)
        \Exceedone\Exment\Database\MySqlConnection::localInfileUsing(function () {
            return [false, true];
        });
        $e = $this->restoreFailure(function () use ($dir) {
            \ExmentDB::checkRestore($dir);
        });
        $this->assertFalse($e->databaseChanged());
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_local_infile_off')), $e->getMessage());
        $this->assertStringContainsString(strval(exmtrans('backup.message.local_infile_hint')), $e->getMessage());

        // the client (the option of PDO) does not allow it
        \Exceedone\Exment\Database\MySqlConnection::localInfileUsing(function () {
            return [true, false];
        });
        $e = $this->restoreFailure(function () use ($dir) {
            \ExmentDB::checkRestore($dir);
        });
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_local_infile_client')), $e->getMessage());

        // both allow it: no refusal
        \Exceedone\Exment\Database\MySqlConnection::localInfileUsing(function () {
            return [true, true];
        });
        \ExmentDB::checkRestore($dir);
    }

    public function testAFailedLoadOfTheDataSaysItStoppedMidway(): void
    {
        $this->fakeMysqlBin('exit 0');
        $connection = \DB::connection();
        $method = new \ReflectionMethod($connection, 'loadTsvFile');
        $method->setAccessible(true);

        // a query the database refuses, as LOAD DATA when local_infile is off
        $e = $this->restoreFailure(function () use ($method, $connection) {
            $method->invoke($connection, 'SELECT * FROM claude_no_such_table_x', '/tmp/exm__abc.tsv');
        });
        $this->assertTrue($e->databaseChanged());
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_load_failed', ['file' => 'exm__abc.tsv', 'detail' => ''])), $e->getMessage());
        $this->assertStringContainsString('php artisan exment:restore', $e->getMessage());

        // the error of local_infile is told with its hint
        $connectionClass = \Exceedone\Exment\Database\MySqlConnection::class;
        $error = 'SQLSTATE[HY000]: General error: 3948 Loading local data is disabled; this must be enabled on both the client and server sides';
        $this->assertTrue($connectionClass::isLocalInfileError($error));
        $this->assertStringContainsString(strval(exmtrans('backup.message.local_infile_hint')), $connectionClass::withLocalInfileHint('x', $error));
        $this->assertSame('x', $connectionClass::withLocalInfileHint('x', 'SQLSTATE[42S02]: Base table or view not found'));
    }

    public function testRestoreCommandSaysWhenTheFileIsNotThere(): void
    {
        $before = \Exceedone\Exment\Model\BackupRun::query()->count();
        $this->runArtisan('exment:restore', ['file' => '20991231000000', '--yes' => true])
            ->expectsOutputToContain(strval(exmtrans('backup.message.restore_file_not_found', ['name' => '20991231000000'])))
            ->assertExitCode(1)
            ->run();
        $this->assertFalse(app()->isDownForMaintenance(), 'nothing was started');
        $this->assertSame($before, \Exceedone\Exment\Model\BackupRun::query()->count(), 'no run is recorded');
    }

    /**
     * No backup at all (an empty backup folder): a message and exit 1, not the exception of a
     * choice of no item ("Choice question must have at least 1 choice available"). With the name of
     * a file, the file that is not there is said.
     */
    public function testRestoreCommandSaysWhenThereIsNoBackup(): void
    {
        \Storage::fake(\Exceedone\Exment\Model\Define::DISKNAME_BACKUP_SYNC);
        $restore = new \Exceedone\Exment\Services\BackupRestore\Restore();
        $restore->initBackupRestore();
        $this->assertSame([], $restore->list(), 'the backup folder is empty');
        $before = \Exceedone\Exment\Model\BackupRun::query()->count();

        $this->runArtisan('exment:restore', ['--yes' => true])
            ->expectsOutputToContain(strval(exmtrans('backup.message.restore_no_backup')))
            ->assertExitCode(1)
            ->run();

        // asked to confirm first, as before: then the same message
        $caution = (string) preg_replace('/<br>/u', '', exmtrans('backup.message.restore_caution'));
        $this->runArtisan('exment:restore')
            ->expectsConfirmation($caution, 'yes')
            ->expectsOutputToContain(strval(exmtrans('backup.message.restore_no_backup')))
            ->assertExitCode(1)
            ->run();

        $this->runArtisan('exment:restore', ['file' => '20991231000000', '--yes' => true])
            ->expectsOutputToContain(strval(exmtrans('backup.message.restore_file_not_found', ['name' => '20991231000000'])))
            ->assertExitCode(1)
            ->run();

        $this->assertFalse(app()->isDownForMaintenance(), 'nothing was started');
        $this->assertSame($before, \Exceedone\Exment\Model\BackupRun::query()->count(), 'no run is recorded');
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
    private function fakeMysqlBin(string $body, ?string $mysqlBody = null, string $version = 'Ver 8.0.0 (fake)'): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('the fake mysqldump is a shell script');
        }
        if (!in_array(\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('the dump of mysqldump is for MySQL and MariaDB');
        }

        // a fake made before in the same test
        if (!is_null($this->fakeMysqlDir)) {
            foreach (['mysqldump', 'mysql'] as $name) {
                @unlink("{$this->fakeMysqlDir}/{$name}");
            }
            @rmdir($this->fakeMysqlDir);
        }

        $dir = sys_get_temp_dir() . '/exment-fake-mysql-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        foreach (['mysqldump' => $body, 'mysql' => $mysqlBody ?? $body] as $name => $run) {
            $script = "#!/bin/sh\ncase \"\$1\" in\n  --version) echo '{$name}  {$version}'; exit 0;;\n  --help) echo 'fake'; exit 0;;\nesac\n{$run}\n";
            file_put_contents("{$dir}/{$name}", $script);
            chmod("{$dir}/{$name}", 0700);
        }
        $this->fakeMysqlDir = $dir;
        config(['exment.backup_info.mysql_dir' => $dir]);
    }

    /**
     * The TLS options of PDO of the connection (e.g. "SSL_CA" => path), in place of the TLS options
     * it has. The connection that is open already is not changed.
     *
     * The options of "mysql" and of the default connection (e.g. "mariadb") are set.
     *
     * @param array<string, mixed> $files
     */
    private function setPdoOptions(array $files): void
    {
        $connection = \Exceedone\Exment\Database\MySqlConnection::class;
        if (is_null($connection::pdoMysqlAttribute('SSL_CA'))) {
            $this->markTestSkipped('pdo_mysql is not loaded');
        }
        foreach (array_unique(['mysql', strval(config('database.default'))]) as $name) {
            $options = config("database.connections.{$name}.options");
            $options = is_array($options) ? $options : [];
            foreach ($connection::PDO_MYSQL_TLS_ATTRIBUTES as $attribute) {
                if (!is_null($connection::pdoMysqlAttribute($attribute))) {
                    unset($options[intval($connection::pdoMysqlAttribute($attribute))]);
                }
            }
            foreach ($files as $attribute => $value) {
                if (is_null($connection::pdoMysqlAttribute($attribute))) {
                    $this->markTestSkipped("pdo_mysql has no {$attribute}");
                }
                $options[intval($connection::pdoMysqlAttribute($attribute))] = $value;
            }
            config(["database.connections.{$name}.options" => $options]);
        }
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
