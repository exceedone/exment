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
    /** @var string the folder of the fake mysqldump and mysql */
    protected $fakeDir;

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
case "\$FAKE_DUMP_MODE" in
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
        $this->assertStringContainsString('"result":"failed"', strval($response->streamedContent()));

        // never a path from outside, nor a name that is not of a log
        foreach (['..%2F..%2F.env', 'laravel.log', 'backup-1.log', 'backup-20261202000000.log.php', rawurlencode('../logs/' . $name)] as $bad) {
            $this->get(admin_url('backup/log/' . $bad))->assertNotFound();
        }
        $this->assertNull(BackupLog::path('../.env'));
        $this->assertNull(BackupLog::path('/etc/passwd'));

        // a user who is not a system administrator gets nothing
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $response = $this->get(admin_url('backup/log/' . $name));
        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('"result":"failed"', strval($response->getContent()));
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
