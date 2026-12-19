<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Exceptions\BulkLoadRejectedException;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BulkLoad\BulkLoadContext;
use Exceedone\Exment\Services\BulkLoad\BulkLoadPreflight;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\Support\DriverSql;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;

/**
 * Hybrid storage P1 W4: the preflight asked before exment:bulkinsert and restore write anything,
 * through every production entry point:
 *  - exment:bulkinsert (per file, before LOAD DATA);
 *  - exment:restore, admin/backup/import (stored or uploaded zip), admin/backup/restore - all
 *    through Restore::execute(), after the backup is unzipped and before the first table is
 *    replaced (the first statement of restoreDatabase() is SET FOREIGN_KEY_CHECKS=0).
 *
 * The backups here hold one tsv of a table that does not exist and no definition file, so even
 * an allowed restore replaces nothing (importTsv() skips a missing table). Needs local_infile on
 * the database server for the bulkinsert allow path, and the mysql client directory for the
 * backup check (XAMPP on the isolated host).
 */
class BulkLoadPreflightTest extends FeatureTestBase
{
    use DatabaseTransactions;
    use DriverSql;

    /** @var array<int, string> backup zips to delete */
    private array $zips = [];
    /** @var array<int, string> bulkinsert folders to delete */
    private array $dirs = [];
    /** @var string|null a folder with a fake mysql client, to delete */
    private ?string $fakeClientDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['exment.backup_info.mysql_dir' => $this->clientDir()]);
        // the restore of a screen starts in a process of its own where PHP can start one: the queries and the rejection of the
        // preflight would then be in that process, not in this one that watches them
        config(['exment.backup.detach_restore' => false]);
        if (!static::sqlServer() && !\Schema::hasTable($this->probeTable())) {
            \Schema::createValueTable($this->probeTable());
        }
    }

    /**
     * The folder of the mysql client the backup check runs ("--version", "--help"). W4_MYSQL_DIR names a real one (XAMPP on
     * the isolated host). Without it, and where a shell script can run (CI), a folder with a fake "mysql" and "mysqldump"
     * answers the check: these tests watch the preflight, which is asked after the check, and no dump is made.
     */
    private function clientDir(): string
    {
        $dir = env('W4_MYSQL_DIR');
        if (is_string($dir) && $dir !== '') {
            return $dir;
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            return 'C:\\xampp\\mysql\\bin';
        }
        $this->fakeClientDir = sys_get_temp_dir() . '/exment-w4-client-' . bin2hex(random_bytes(4));
        mkdir($this->fakeClientDir, 0700);
        foreach (['mysqldump', 'mysql'] as $name) {
            $script = "#!/bin/sh\ncase \"\$1\" in\n  --version) echo '{$name}  Ver 8.0.0 (fake)'; exit 0;;\n  --help) echo 'fake'; exit 0;;\nesac\nexit 0\n";
            file_put_contents("{$this->fakeClientDir}/{$name}", $script);
            chmod("{$this->fakeClientDir}/{$name}", 0700);
        }
        return $this->fakeClientDir;
    }

    /**
     * The table whose data the backups of these tests hold. A restore refuses the data of a table the database does not
     * have (or with other columns), so on MySQL and MariaDB it is a real, empty value table of the test; SQL Server has no
     * restore (the screens refuse before anything is read).
     */
    private function probeTable(): string
    {
        return static::sqlServer() ? 'w4_no_such_table' : 'exm__w4probe';
    }

    /** The tsv of the probe table as a backup writes it: the header of its columns (not the virtual ones), and no row. */
    private function probeTsv(): string
    {
        if (static::sqlServer()) {
            return "id\n";
        }
        $columns = [];
        foreach (\Schema::getColumnDefinitions($this->probeTable()) as $column) {
            if (!boolval($column['virtual'])) {
                $columns[] = strtolower($column['column_name']);
            }
        }
        return implode("\t", $columns) . "\n";
    }

    protected function tearDown(): void
    {
        if (!static::sqlServer()) {
            \Schema::dropIfExists($this->probeTable());
        }
        foreach ($this->zips as $zip) {
            Storage::disk(Define::DISKNAME_BACKUP_SYNC)->delete($zip);
            Storage::disk(Define::DISKNAME_ADMIN_TMP)->delete(basename($zip));
        }
        foreach ($this->dirs as $dir) {
            \File::deleteDirectory($dir);
        }
        if ($this->fakeClientDir !== null) {
            \File::deleteDirectory($this->fakeClientDir);
            $this->fakeClientDir = null;
        }
        if (app()->isDownForMaintenance()) {
            \Artisan::call('up');
        }
        System::clearCache();
        parent::tearDown();
    }

    /** A preflight that records each context, and refuses when $reject says so. */
    private function preflight(?callable $reject = null): object
    {
        $preflight = new class ($reject) implements BulkLoadPreflight {
            /** @var array<int, BulkLoadContext> */
            public array $contexts = [];
            /** @var callable|null */
            private $reject;

            public function __construct(?callable $reject)
            {
                $this->reject = $reject;
            }

            public function check(BulkLoadContext $context): void
            {
                $this->contexts[] = $context;
                if ($this->reject && ($this->reject)($context)) {
                    throw new BulkLoadRejectedException('w4 refused ' . $context->operation());
                }
            }
        };
        app()->instance(BulkLoadPreflight::class, $preflight);
        return $preflight;
    }

    /** A backup zip in the backup list holding one tsv of a missing table; returns its file name. */
    private function backupZip(): string
    {
        $name = 'w4_' . uniqid() . '.zip';
        $path = tempnam(sys_get_temp_dir(), 'w4zip');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString($this->probeTable() . '.tsv', $this->probeTsv());
        // a restore wants the definition of the tables; one that is cut short (no end of a dump) keeps every table of the site
        $zip->addFromString('table_definition.sql', "-- w4: no table is defined\n");
        $zip->close();
        Storage::disk(Define::DISKNAME_BACKUP_SYNC)->put('list/' . $name, file_get_contents($path));
        unlink($path);
        $this->zips[] = 'list/' . $name;
        return $name;
    }

    /**
     * Run $callback with the query log; returns [result, whether restoreDatabase() started].
     *
     * @return array{0: mixed, 1: bool}
     */
    private function watched(\Closure $callback): array
    {
        \DB::flushQueryLog();
        \DB::enableQueryLog();
        try {
            $result = $callback();
        } finally {
            $log = \DB::getQueryLog();
            \DB::disableQueryLog();
        }
        $replaced = collect($log)->contains(function ($q) {
            return stripos($q['query'], 'SET FOREIGN_KEY_CHECKS=0') !== false;
        });
        return [$result, $replaced];
    }

    /**
     * A screen request: its response, or the exception it let through (the screens do not catch
     * a failed backup check either - it goes to the exception handler).
     *
     * @return array{response: mixed, exception: \Throwable|null}
     */
    private function attempt(\Closure $request): array
    {
        try {
            return ['response' => $request(), 'exception' => null];
        } catch (\Throwable $e) {
            return ['response' => null, 'exception' => $e];
        }
    }

    /**
     * Refused: the rejection was thrown out of the screen (or answered as an error) - never the
     * success answer.
     *
     * @param array{response: mixed, exception: \Throwable|null} $outcome
     */
    private function assertRefusedScreen(array $outcome): void
    {
        $exception = $outcome['exception'] ?? $outcome['response']->exception ?? null;
        $this->assertInstanceOf(BulkLoadRejectedException::class, $exception, 'the rejection reached the handler');
        if (isset($outcome['response'])) {
            // Exment's handler answers with its error page (as for a failed backup check today)
            $content = (string)$outcome['response']->baseResponse->getContent();
            $decoded = json_decode($content, true);
            $this->assertNotSame(true, is_array($decoded) ? ($decoded['result'] ?? null) : null, 'not the success answer');
            $this->assertStringNotContainsString((string)exmtrans('backup.message.restore_file_success'), $content);
        }
    }

    private function assertRestoreContext(BulkLoadContext $context, string $file): void
    {
        $this->assertSame(BulkLoadContext::OPERATION_RESTORE, $context->operation());
        $this->assertSame(['scope' => BulkLoadContext::TARGET_DATABASE, 'connection' => \DB::getDefaultConnection()], $context->target());
        $this->assertSame($file, $context->source()['file']);
        $this->assertSame(['tables' => [$this->probeTable()], 'has_definition' => true], $context->backup(), 'backup metadata, apart from the target');
    }

    // ----------------------------------------------------------------- restore

    /**
     * SQL Server: Exment's backup/restore is not available there (SqlServerConnection::checkBackup refuses). The
     * refusal comes BEFORE the preflight, so on this engine every restore path - allowed or refused by the
     * preflight - is the same explicit rejection: the not-supported message, the preflight is not asked,
     * no table is replaced, the application is up and the user stays logged in.
     */
    private function assertSqlServerRestoreRejected(object $spy, bool $replaced): void
    {
        $this->assertFalse($replaced, 'no table replaced');
        $this->assertCount(0, $spy->contexts, 'the engine refuses before the preflight is asked');
        $this->assertFalse(app()->isDownForMaintenance(), 'up');
        $this->assertTrue(\Auth::guard('admin')->check(), 'still logged in');
    }

    private function sqlServerNotSupportedMessage(): string
    {
        return (string)exmtrans('backup.message.not_support_driver', 'SQL Server');
    }

    public function testRestoreCommandAllowedRunsAsBefore(): void
    {
        $file = $this->backupZip();
        if (static::sqlServer()) {
            $spy = $this->preflight();
            [, $replaced] = $this->watched(function () use ($file) {
                return $this->artisan('exment:restore', ['file' => $file, '--yes' => true])
                    ->expectsOutputToContain($this->sqlServerNotSupportedMessage())
                    ->assertExitCode(1)
                    ->run();
            });
            $this->assertSqlServerRestoreRejected($spy, $replaced);
            return;
        }
        [$code, $replaced] = $this->watched(function () use ($file) {
            return \Artisan::call('exment:restore', ['file' => $file, '--yes' => true]);
        });
        $this->assertSame(0, $code, \Artisan::output());
        $this->assertTrue($replaced, 'restoreDatabase ran');
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function testRestoreCommandAllowedAsksThePreflightOnce(): void
    {
        $spy = $this->preflight();
        $file = $this->backupZip();
        if (static::sqlServer()) {
            $this->artisan('exment:restore', ['file' => $file, '--yes' => true])
                ->expectsOutputToContain($this->sqlServerNotSupportedMessage())
                ->assertExitCode(1);
            $this->assertSqlServerRestoreRejected($spy, false);
            return;
        }
        $this->assertSame(0, \Artisan::call('exment:restore', ['file' => $file, '--yes' => true]));
        $this->assertCount(1, $spy->contexts);
        $this->assertRestoreContext($spy->contexts[0], $file);
    }

    public function testRestoreCommandRefusedReplacesNothing(): void
    {
        $spy = $this->preflight(function () {
            return true;
        });
        $file = $this->backupZip();
        if (static::sqlServer()) {
            [, $replaced] = $this->watched(function () use ($file) {
                return $this->artisan('exment:restore', ['file' => $file, '--yes' => true])
                    ->expectsOutputToContain($this->sqlServerNotSupportedMessage())
                    ->assertExitCode(1)
                    ->run();
            });
            $this->assertSqlServerRestoreRejected($spy, $replaced);
            return;
        }
        [, $replaced] = $this->watched(function () use ($file) {
            // refused like any backup check: the message, exit code 1
            return $this->artisan('exment:restore', ['file' => $file, '--yes' => true])
                ->expectsOutputToContain('w4 refused restore')
                ->assertExitCode(1)
                ->run();
        });
        $this->assertFalse($replaced, 'no table replaced');
        $this->assertFalse(app()->isDownForMaintenance(), 'up again');
        $this->assertCount(1, $spy->contexts);
        $this->assertRestoreContext($spy->contexts[0], $file);
    }

    public function testRestoreScreensRefusedReplaceNothingAndDoNotSucceed(): void
    {
        $spy = $this->preflight(function () {
            return true;
        });

        if (static::sqlServer()) {
            // the three screens: the engine's explicit rejection reaches the handler, nothing is replaced
            $upload = tempnam(sys_get_temp_dir(), 'w4up');
            $zip = new \ZipArchive();
            $zip->open($upload, \ZipArchive::OVERWRITE);
            $zip->addFromString($this->probeTable() . '.tsv', $this->probeTsv());
            $zip->addFromString('table_definition.sql', "-- w4: no table is defined\n");
            $zip->close();
            $uploadName = 'w4_up_' . uniqid() . '.zip';
            $this->zips[] = 'list/' . $uploadName;
            $file = $this->backupZip();
            $requests = [
                function () use ($file) {
                    return $this->post(admin_url('backup/import'), ['restore_zipfile' => pathinfo($file, PATHINFO_FILENAME), 'restore_keyword' => Define::RESTORE_CONFIRM_KEYWORD]);
                },
                function () use ($upload, $uploadName) {
                    return $this->post(admin_url('backup/import'), ['upload_zipfile' => new \Illuminate\Http\UploadedFile($upload, $uploadName, 'application/zip', null, true), 'restore_keyword' => Define::RESTORE_CONFIRM_KEYWORD]);
                },
                function () use ($file) {
                    return $this->post(admin_url('backup/restore'), ['file' => $file]);
                },
            ];
            foreach ($requests as $i => $request) {
                [$outcome, $replaced] = $this->watched(function () use ($request) {
                    return $this->attempt($request);
                });
                $exception = $outcome['exception'] ?? $outcome['response']->exception ?? null;
                $this->assertInstanceOf(\Exceedone\Exment\Exceptions\BackupRestoreNotSupportedException::class, $exception, "screen $i");
                $this->assertSqlServerRestoreRejected($spy, $replaced);
            }
            @unlink($upload);
            return;
        }

        // backup/import of a stored backup
        $file = $this->backupZip();
        [$outcome, $replaced] = $this->watched(function () use ($file) {
            return $this->attempt(function () use ($file) {
                return $this->post(admin_url('backup/import'), ['restore_zipfile' => pathinfo($file, PATHINFO_FILENAME), 'restore_keyword' => Define::RESTORE_CONFIRM_KEYWORD]);
            });
        });
        $this->assertRefusedScreen($outcome);
        $this->assertFalse($replaced);

        // backup/import of an uploaded zip
        $upload = tempnam(sys_get_temp_dir(), 'w4up');
        $zip = new \ZipArchive();
        $zip->open($upload, \ZipArchive::OVERWRITE);
        $zip->addFromString($this->probeTable() . '.tsv', $this->probeTsv());
        // a restore wants the definition of the tables; one that is cut short (no end of a dump) keeps every table of the site
        $zip->addFromString('table_definition.sql', "-- w4: no table is defined\n");
        $zip->close();
        $uploadName = 'w4_up_' . uniqid() . '.zip';
        $this->zips[] = 'list/' . $uploadName;
        [$outcome, $replaced] = $this->watched(function () use ($upload, $uploadName) {
            return $this->attempt(function () use ($upload, $uploadName) {
                return $this->post(admin_url('backup/import'), [
                    'upload_zipfile' => new \Illuminate\Http\UploadedFile($upload, $uploadName, 'application/zip', null, true),
                    'restore_keyword' => Define::RESTORE_CONFIRM_KEYWORD,
                ]);
            });
        });
        $this->assertRefusedScreen($outcome);
        $this->assertFalse($replaced);

        // backup/restore
        $file2 = $this->backupZip();
        [$outcome, $replaced] = $this->watched(function () use ($file2) {
            return $this->attempt(function () use ($file2) {
                return $this->post(admin_url('backup/restore'), ['file' => $file2]);
            });
        });
        $this->assertRefusedScreen($outcome);
        $this->assertFalse($replaced);

        $this->assertCount(3, $spy->contexts, 'every screen asked');
        $this->assertSame([pathinfo($file, PATHINFO_FILENAME), $uploadName, $file2], array_map(function ($c) {
            return $c->source()['file'];
        }, $spy->contexts));
        $this->assertTrue(\Auth::guard('admin')->check(), 'not logged out as after a restore');
        $this->assertFalse(app()->isDownForMaintenance());
        @unlink($upload);
    }

    public function testRestoreScreenAllowedSucceedsAsBefore(): void
    {
        $file = $this->backupZip();
        if (static::sqlServer()) {
            $spy = $this->preflight();
            [$outcome, $replaced] = $this->watched(function () use ($file) {
                return $this->attempt(function () use ($file) {
                    return $this->post(admin_url('backup/restore'), ['file' => $file]);
                });
            });
            $exception = $outcome['exception'] ?? $outcome['response']->exception ?? null;
            $this->assertInstanceOf(\Exceedone\Exment\Exceptions\BackupRestoreNotSupportedException::class, $exception);
            $this->assertSqlServerRestoreRejected($spy, $replaced);
            return;
        }
        [$response, $replaced] = $this->watched(function () use ($file) {
            return $this->post(admin_url('backup/restore'), ['file' => $file]);
        });
        $response->assertJson(['result' => true]);
        $this->assertTrue($replaced);
    }

    // -------------------------------------------------------------- bulkinsert

    /**
     * A bulkinsert folder with one csv per [table_name => rows]; returns its name.
     * @param array<mixed> $files
     */
    private function bulkDir(array $files): string
    {
        $name = 'w4_' . uniqid();
        $dir = storage_path(path_join('app', 'bulkinsert', $name));
        \File::makeDirectory($dir, 0755, true);
        $this->dirs[] = $dir;
        foreach ($files as $file => $rows) {
            $fp = fopen(path_join($dir, $file), 'w');
            fputcsv($fp, ['id', 'suuid', 'value.text', 'value.index_text']);
            foreach ($rows as $row) {
                fputcsv($fp, $row);
            }
            fclose($fp);
        }
        return $name;
    }

    /**
     * @return array<mixed>|null
     */
    private function bulkRow(string $table, int $id): ?array
    {
        $value = \DB::table(getDBTableName($table))->where('id', $id)->value('value');
        return isset($value) ? json_decode($value, true) : null;
    }

    public function testBulkInsertAllowedLoadsAsBefore(): void
    {
        // exment:bulkinsert loads JSON tables only (a physical table is refused): every table is physical only here
        if (\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('every table is physical only (EXMENT_TEST_FORCE_PHYSICAL_ONLY)');
        }
        $dir = $this->bulkDir(['no_permission.csv' => [[99001, '', 'w4 text', 'w4 index']]]);
        $code = \Artisan::call('exment:bulkinsert', ['dir' => $dir]);
        if (static::sqlServer()) {
            // LOAD DATA is a MySQL / MariaDB statement: explicit refusal, nothing loaded
            $this->assertSame(-1, $code);
            $this->assertStringContainsString('not supported on SQL Server', \Artisan::output());
            $this->assertNull($this->bulkRow('no_permission', 99001));
            return;
        }
        $this->assertSame(0, $code, \Artisan::output());
        $this->assertSame(['text' => 'w4 text', 'index_text' => 'w4 index'], $this->bulkRow('no_permission', 99001));
    }

    public function testBulkInsertAllowedAsksThePreflightPerFile(): void
    {
        // exment:bulkinsert loads JSON tables only (a physical table is refused): every table is physical only here
        if (\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('every table is physical only (EXMENT_TEST_FORCE_PHYSICAL_ONLY)');
        }
        $spy = $this->preflight();
        $dir = $this->bulkDir(['no_permission.csv' => [[99002, '', 'w4 b', 'w4 b']]]);
        $code = \Artisan::call('exment:bulkinsert', ['dir' => $dir]);
        if (static::sqlServer()) {
            // the preflight is asked first (below); the engine then refuses LOAD DATA and nothing is loaded
            $this->assertSame(-1, $code);
            $this->assertStringContainsString('not supported on SQL Server', \Artisan::output());
            $this->assertNull($this->bulkRow('no_permission', 99002));
        } else {
            $this->assertSame(0, $code);
        }
        $this->assertCount(1, $spy->contexts);
        $context = $spy->contexts[0];
        $this->assertSame(BulkLoadContext::OPERATION_BULK_INSERT, $context->operation());
        $this->assertSame(['table_name' => 'no_permission', 'db_table_name' => getDBTableName('no_permission')], $context->target());
        $this->assertSame([], $context->backup());
        $this->assertStringEndsWith('no_permission.csv', $context->source()['csv']);
        if (!static::sqlServer()) {
            $this->assertNotNull($this->bulkRow('no_permission', 99002));
        }
    }

    public function testBulkInsertRefusedLoadsNothingOfThatFile(): void
    {
        $spy = $this->preflight(function () {
            return true;
        });
        $dir = $this->bulkDir(['no_permission.csv' => [[99003, '', 'w4 c', 'w4 c']]]);
        $code = \Artisan::call('exment:bulkinsert', ['dir' => $dir]);
        $this->assertSame(-1, $code, 'refused like any error');
        $this->assertStringContainsString('w4 refused bulkinsert', \Artisan::output());
        $this->assertNull($this->bulkRow('no_permission', 99003));
        $this->assertCount(1, $spy->contexts);
    }

    public function testBulkInsertRefusingALaterFileKeepsTheEarlierOnes(): void
    {
        // exment:bulkinsert loads JSON tables only (a physical table is refused): every table is physical only here
        if (\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('every table is physical only (EXMENT_TEST_FORCE_PHYSICAL_ONLY)');
        }
        // the files are asked one by one: a refusal stops the loop, files before it are loaded
        $edit = TestDefine::TESTDATA_TABLE_NAME_EDIT;
        $spy = $this->preflight(function (BulkLoadContext $c) {
            return $c->target()['table_name'] === 'no_permission';
        });
        // files are taken in name order: custom_value_edit before no_permission
        $dir = $this->bulkDir([
            "$edit.1.csv" => [[99004, '', 'w4 d', 'w4 d']],
            'no_permission.2.csv' => [[99005, '', 'w4 e', 'w4 e']],
        ]);
        $this->assertSame(-1, \Artisan::call('exment:bulkinsert', ['dir' => $dir]));
        if (static::sqlServer()) {
            // the engine refuses the first file (LOAD DATA): the loop stops there, the second file is never asked
            $this->assertStringContainsString('not supported on SQL Server', \Artisan::output());
            $this->assertSame([$edit], array_map(function ($c) {
                return $c->target()['table_name'];
            }, $spy->contexts));
            $this->assertNull($this->bulkRow($edit, 99004));
            $this->assertNull($this->bulkRow('no_permission', 99005));
            return;
        }
        $this->assertSame([$edit, 'no_permission'], array_map(function ($c) {
            return $c->target()['table_name'];
        }, $spy->contexts));
        $this->assertNotNull($this->bulkRow($edit, 99004), 'the earlier file was loaded');
        $this->assertNull($this->bulkRow('no_permission', 99005), 'the refused file was not');
    }
}
