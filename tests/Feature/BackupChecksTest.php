<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Exceptions\BackupFailedException;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\BackupRestore\Backup;
use Exceedone\Exment\Services\BackupRestore\BackupLog;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A backup whose mysqldump fails, writes nothing, or stops before the end ("-- Dump completed") is a
 * failed backup: no zip is kept, the message says why, and the log of the run has the details. A
 * backup that works is as before. Each run has one log, with no password; the logs are downloaded by
 * the system administrators only, and only by their names.
 *
 * mysqldump is a fake of this test (exment.backup_info.mysql_dir): it calls the real one, or fails.
 */
class BackupChecksTest extends FeatureTestBase
{
    /** @var string|null the folder of the fake mysqldump and mysql */
    protected $fakeDir = null;

    /** @var array<int, string> the zips there were before the test */
    protected $zipsBefore = [];

    /** @var array<int, string> the logs there were before the test */
    protected $logsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (\DB::connection()->getDriverName() !== 'mysql' && \DB::connection()->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('mysqldump is for MySQL and MariaDB only');
        }
        $realDump = trim(strval(shell_exec('command -v mysqldump 2>/dev/null')));
        $realMysql = trim(strval(shell_exec('command -v mysql 2>/dev/null')));
        if ($realDump === '' || $realMysql === '') {
            $this->markTestSkipped('no mysqldump or mysql here');
        }

        $this->fakeDir = sys_get_temp_dir() . '/exment-fake-dump-' . bin2hex(random_bytes(4));
        mkdir($this->fakeDir, 0700);
        $dump = <<<SH
#!/bin/sh
if [ "\$1" = "--help" ] || [ "\$1" = "--version" ]; then exec "{$realDump}" "\$@"; fi
data=0
case " \$* " in *" -t "*) data=1;; esac
case "\$FAKE_DUMP_MODE" in
  fail-data) if [ \$data = 1 ]; then echo "mysqldump: Error 2013: Lost connection to MySQL server during query when dumping table" >&2; exit 3; fi; exec "{$realDump}" "\$@";;
  cut-data) if [ \$data = 1 ]; then "{$realDump}" "\$@" | grep -v -- '-- Dump completed'; exit 0; fi; exec "{$realDump}" "\$@";;
  fail) echo "mysqldump: Couldn't execute 'SHOW CREATE TABLE \`view_x\`': SHOW VIEW command denied to user 'exment'@'localhost' for table 'view_x' (1142)" >&2; exit 2;;
  empty) exit 0;;
  cut) "{$realDump}" "\$@" | grep -v -- '-- Dump completed'; exit 0;;
  *) exec "{$realDump}" "\$@";;
esac
SH;
        file_put_contents($this->fakeDir . '/mysqldump', $dump);
        file_put_contents($this->fakeDir . '/mysql', "#!/bin/sh\nexec \"{$realMysql}\" \"\$@\"\n");
        chmod($this->fakeDir . '/mysqldump', 0700);
        chmod($this->fakeDir . '/mysql', 0700);
        config(['exment.backup_info.mysql_dir' => $this->fakeDir]);

        $this->zipsBefore = $this->zips();
        $this->logsBefore = array_column(BackupLog::list(), 'name');
    }

    protected function tearDown(): void
    {
        putenv('FAKE_DUMP_MODE');
        if (isset($this->fakeDir)) {
            @unlink($this->fakeDir . '/mysqldump');
            @unlink($this->fakeDir . '/mysql');
            @rmdir($this->fakeDir);
            // the zips and the logs of this test
            $backup = new Backup();
            $backup->initBackupRestore();
            foreach (array_diff($this->zips(), $this->zipsBefore) as $zip) {
                $backup->disk()->delete($zip);
            }
            foreach (array_diff(array_column(BackupLog::list(), 'name'), $this->logsBefore) as $name) {
                @unlink(strval(BackupLog::path($name)));
            }
        }
        parent::tearDown();
    }

    public function testAFailedMysqldumpFailsTheBackup(): void
    {
        $e = $this->backupFails('fail');
        $this->assertStringContainsString('SHOW VIEW command denied', $e->getMessage());
        $this->assertStringContainsString('2', $e->getMessage());

        $log = $this->lastLog();
        $this->assertStringContainsString('"exit_code":2', $log);
        $this->assertStringContainsString('SHOW VIEW command denied', $log);
        $this->assertStringContainsString('"result":"failed"', $log);
        $this->assertNoSecret($log);
    }

    public function testAnEmptyDumpFailsTheBackup(): void
    {
        $e = $this->backupFails('empty');
        $this->assertSame(exmtrans('backup.message.dump_empty', ['file' => 'table_definition.sql']), $e->getMessage());
        $this->assertStringContainsString('"result":"failed"', $this->lastLog());
    }

    public function testADumpThatStoppedBeforeTheEndFailsTheBackup(): void
    {
        $e = $this->backupFails('cut');
        $this->assertSame(exmtrans('backup.message.dump_incomplete', ['file' => 'table_definition.sql']), $e->getMessage());
        $log = $this->lastLog();
        $this->assertStringContainsString('"dump_completed":false', $log);
        $this->assertStringContainsString('"result":"failed"', $log);
    }

    public function testABackupThatWorksIsAsBefore(): void
    {
        $backup = new Backup();
        $backup->initBackupRestore();
        $this->assertSame(0, $backup->setTrigger('command')->execute([BackupTarget::DATABASE]));

        // one zip more, with the definition written to the end and the data of the tables
        $new = array_values(array_diff($this->zips(), $this->zipsBefore));
        $this->assertCount(1, $new);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($backup->disk()->path($new[0])));
        $def = strval($zip->getFromName('table_definition.sql'));
        $this->assertStringContainsString('-- Dump completed', $def);
        $this->assertStringContainsString('CREATE TABLE `custom_tables`', $def);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = strval($zip->getNameIndex($i));
        }
        $zip->close();
        $this->assertContains('custom_tables.sql', $names);
        $this->assertNotEmpty(preg_grep('/^exm__.+\.tsv$/', $names), 'the data of the custom tables are tsv files');

        // the log: the versions, each mysqldump, the counts, the zip and the result; no password
        $log = $this->lastLog();
        foreach (['"trigger":"command"', '"php":"' . PHP_VERSION . '"', '"target":"(definition)"', '"dump_completed":true', '"in the definition":', '"rows":', '[INFO] zip', '"result":"succeeded"'] as $part) {
            $this->assertStringContainsString($part, $log);
        }
        $this->assertStringContainsString('--password=***', $log);
        $this->assertNoSecret($log);
        $this->assertNotNull($backup->log());
        $this->assertSame('storage/logs/' . $backup->log()->name(), $backup->log()->relativePath());
    }

    public function testTheScreenTellsTheFailureAndTheLog(): void
    {
        putenv('FAKE_DUMP_MODE=fail');
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $response = $this->post(admin_url('backup/save'), []);
        $json = $response->json();
        $this->assertFalse($json['result']);
        $this->assertStringContainsString('SHOW VIEW command denied', $json['message']);
        $this->assertMatchesRegularExpression('#storage/logs/backup-[0-9]{14}(-[0-9]+)?\.log#', $json['message']);
        $this->assertSame($this->zipsBefore, $this->zips(), 'no zip of a failed backup');

        // the list of the logs on the page has the failed one, with its button
        $name = BackupLog::list()[0]['name'];
        $this->get(admin_url('backup'))->assertOk()->assertSee($name)->assertSee(admin_urls('backup', 'log', $name), false);
    }

    public function testTheLogsAreForTheSystemAdministratorsAndOnlyByTheirNames(): void
    {
        putenv('FAKE_DUMP_MODE=fail');
        $this->backupFails('fail');
        $name = BackupLog::list()[0]['name'];

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $response = $this->get(admin_url('backup/log/' . $name));
        $response->assertOk();
        $file = $response->baseResponse;
        $this->assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $file);
        $this->assertStringContainsString('"result":"failed"', strval(file_get_contents($file->getFile()->getPathname())));

        // never a path from outside, nor a name that is not of a log
        foreach (['..%2F..%2F.env', 'laravel.log', 'backup-1.log', 'backup-20261202000000.log.php', rawurlencode('../logs/' . $name)] as $bad) {
            // not found (the admin pages show it as a page of the site): never a file
            $response = $this->get(admin_url('backup/log/' . $bad));
            $this->assertNotInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response->baseResponse, $bad);
            $this->assertStringNotContainsString('attachment', strval($response->headers->get('Content-Disposition')), $bad);
            $this->assertStringNotContainsString('APP_KEY=', strval($response->getContent()), $bad);
            $this->assertStringNotContainsString('[INFO] start', strval($response->getContent()), $bad);
        }
        $this->assertNull(BackupLog::path('../.env'));
        $this->assertNull(BackupLog::path('/etc/passwd'));
    }

    public function testATableAfterTheFirstThatFailsOrStopsFailsTheBackup(): void
    {
        // the definition is written, then the data of a table fails
        $e = $this->backupFails('fail-data');
        $this->assertStringContainsString('Lost connection', $e->getMessage());
        $this->assertMatchesRegularExpression('/\.sql/', $e->getMessage());
        $log = $this->lastLog();
        $this->assertStringContainsString('"target":"(definition)"', $log);
        $this->assertStringContainsString('"exit_code":3', $log);
        $this->assertStringContainsString('"result":"failed"', $log);

        // the data of a table stops before the end
        $e = $this->backupFails('cut-data');
        $this->assertStringContainsString('-- Dump completed', $e->getMessage());
    }

    public function testNothingOfAFailedBackupIsLeft(): void
    {
        $backup = new Backup();
        $backup->initBackupRestore();
        $tmp = $backup->diskService()->tmpDiskItem()->dirFullPath();
        putenv('FAKE_DUMP_MODE=fail-data');
        try {
            $backup->setTrigger('command')->execute([BackupTarget::DATABASE]);
            $this->fail('the backup failed');
        } catch (BackupFailedException $e) {
            // the folder of the run (with the .sql and the .err written so far) is gone, and no zip is kept
            $this->assertDirectoryDoesNotExist($tmp);
            $this->assertSame($this->zipsBefore, $this->zips());
        } finally {
            putenv('FAKE_DUMP_MODE');
        }
    }

    public function testAPasswordWithSpecialCharactersIsNeverWritten(): void
    {
        $password = 'p"a\\s\'s $w d';
        $original = config('database.connections.mysql.password');
        config(['database.connections.mysql.password' => $password]);
        try {
            // as it is, quoted in a command, after --password=, and as JSON writes it
            foreach ([
                'mysqldump -h db --password=' . escapeshellarg($password) . ' -P 3306',
                'error: ' . $password . ' was refused',
                'json: ' . json_encode($password),
            ] as $text) {
                $masked = BackupLog::mask($text);
                $this->assertStringNotContainsString($password, $masked);
                $this->assertStringNotContainsString(substr(strval(json_encode($password)), 1, -1), $masked);
                $this->assertStringNotContainsString('s $w d', $masked, $masked);
            }

            // and in the log file, in a message and in the context (before and after json_encode)
            $log = BackupLog::start('command');
            $log->error('stopped', ['message' => 'Access denied for ' . $password, 'nested' => ['command' => '--password=' . escapeshellarg($password)]]);
            $log->finish(false, 'refused: ' . $password);
            $text = strval(file_get_contents(strval(BackupLog::path($log->name()))));
            $this->assertStringNotContainsString($password, $text);
            $this->assertStringNotContainsString(substr(strval(json_encode($password)), 1, -1), $text);
            $this->assertStringNotContainsString('s $w d', $text);
            $this->assertStringContainsString('Access denied for ***', $text);
        } finally {
            config(['database.connections.mysql.password' => $original]);
        }
    }

    public function testTheCommandTellsTheResultAndTheLog(): void
    {
        putenv('FAKE_DUMP_MODE=fail');
        $code = \Artisan::call('exment:backup', ['--target' => 'database']);
        putenv('FAKE_DUMP_MODE');
        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('#storage/logs/backup-[0-9]{14}(-[0-9]+)?\.log#', \Artisan::output());
        $this->assertSame($this->zipsBefore, $this->zips());

        // the schedule (--schedule): succeeded, and the log is told too
        $code = \Artisan::call('exment:backup', ['--target' => 'database', '--schedule' => true]);
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('#storage/logs/backup-[0-9]{14}(-[0-9]+)?\.log#', \Artisan::output());
        $this->assertStringContainsString('"trigger":"schedule"', $this->lastLog());
        $this->assertStringContainsString('"result":"succeeded"', $this->lastLog());
    }

    public function testOnlyTheNewestLogsAreKept(): void
    {
        $dir = storage_path('logs');
        $made = [];
        for ($i = 0; $i < BackupLog::KEEP + 2; $i++) {
            $path = $dir . '/backup-200001010000' . sprintf('%02d', $i) . '.log';
            file_put_contents($path, "old\n");
            $made[] = $path;
        }
        try {
            $log = BackupLog::start('command');
            $log->finish(true);
            $this->assertLessThanOrEqual(BackupLog::KEEP, count(BackupLog::list()));
            $this->assertFileDoesNotExist($made[0], 'the oldest is removed');
            $this->assertNotNull(BackupLog::path($log->name()), 'the new one is kept');
        } finally {
            foreach ($made as $path) {
                @unlink($path);
            }
        }
    }

    public function testAUserWhoIsNotASystemAdministratorGetsNoLog(): void
    {
        $this->backupFails('fail');
        $name = BackupLog::list()[0]['name'];

        // its own test: the user of the request is kept for the whole test. Ajax: the page of
        // "no permission" ends the request (exit) otherwise
        // the user and the permissions kept for the request by the tests before are forgotten
        \Exceedone\Exment\Model\System::clearRequestSession();
        \Exceedone\Exment\Model\System::clearCache();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $response = $this->get(admin_url('backup/log/' . $name), ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertNotInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response->baseResponse);
        $this->assertStringNotContainsString('[INFO] start', strval($response->getContent()));
    }

    protected function backupFails(string $mode): BackupFailedException
    {
        putenv('FAKE_DUMP_MODE=' . $mode);
        $backup = new Backup();
        $backup->initBackupRestore();
        try {
            $backup->setTrigger('command')->execute([BackupTarget::DATABASE]);
            $this->fail('the backup failed');
        } catch (BackupFailedException $e) {
            $this->assertSame($this->zipsBefore, $this->zips(), 'no zip of a failed backup');
            return $e;
        } finally {
            putenv('FAKE_DUMP_MODE');
        }
    }

    /** @return array<int, string> the zips of the backups, by name */
    protected function zips(): array
    {
        $backup = new Backup();
        $backup->initBackupRestore();
        $zips = array_values(array_filter($backup->disk()->files('list'), function ($file) {
            return str_ends_with($file, '.zip');
        }));
        sort($zips);
        return $zips;
    }

    protected function lastLog(): string
    {
        $logs = BackupLog::list();
        $this->assertNotEmpty($logs);
        return strval(file_get_contents(strval(BackupLog::path($logs[0]['name']))));
    }

    protected function assertNoSecret(string $log): void
    {
        $password = strval(config('database.connections.' . config('database.default') . '.password'));
        if (strlen($password) >= 4) {
            $this->assertStringNotContainsString($password, $log, 'no password in the log');
        }
        $this->assertStringNotContainsString('APP_KEY', $log);
    }
}
