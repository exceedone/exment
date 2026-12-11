<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BackupRestore\BackupRuns;
use Exceedone\Exment\Services\BackupRestore\Restore;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * Before a restore (ISS02943): what it replaces (read from the backup without extracting it), and
 * the backup of the data now, made first (the restore does not start when it fails).
 *
 * No restore replaces the database here: the restores below stop at a broken file.
 */
class BackupRestorePreviewTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<int, string> */
    private array $backupsBefore = [];

    private string $key = '';

    /** @var array<int, int> */
    private array $runsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Notification::fake();
        config(['exment.backup.save_interval' => 0]);
        $this->backupsBefore = Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list');
        $this->key = 'claudepreview' . substr(md5(uniqid('', true)), 0, 8);
        $this->runsBefore = BackupRun::query()->pluck('id')->all();
    }

    protected function tearDown(): void
    {
        $created = array_diff(Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list'), $this->backupsBefore);
        if (count($created) > 0) {
            Storage::disk(Define::DISKNAME_BACKUP_SYNC)->delete(array_values($created));
        }
        Storage::disk(Define::DISKNAME_ADMIN_TMP)->delete("{$this->key}.zip");
        // the files of the runs too (a status file of a restore left behind would answer the pages)
        /** @var \Illuminate\Support\Collection<int, BackupRun> $runs */
        $runs = BackupRun::query()->get();
        foreach ($runs as $run) {
            foreach ([BackupRuns::logFullPath($run), BackupRuns::statusPath($run->uuid), BackupRuns::consolePath($run), BackupRuns::tokenPath($run->uuid), storage_path(path_join(BackupRuns::LOG_DIR, $run->uuid . '.rate'))] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
        // and the rows of the runs (not in a transaction: a later test counting the runs would see them)
        BackupRun::query()->whereIn('id', $runs->pluck('id')->diff($this->runsBefore)->all())->delete();
        System::clearCache();
        parent::tearDown();
    }

    public function testThePreviewTellsWhatTheRestoreReplaces(): void
    {
        $this->storeBackup([
            'table_definition.sql' => 'CREATE TABLE a (id int);',
            'custom_tables.sql' => 'INSERT INTO a VALUES (1);',
            'exm__abc.tsv' => "id\n1\n",
            'storage/app/plugins/Sample/config.json' => '{}',
            'storage/app/plugins/Sample/Plugin.php' => '<?php',
            '.env' => 'APP_LOCALE=ja',
            Define::BACKUP_VERSION_FILE => strval(json_encode(['exment' => 'v7.0.0', 'laravel' => '11.0.0'])),
        ]);

        $preview = (new Restore())->preview($this->key);
        $this->assertIsArray($preview);
        $this->assertTrue($preview['database']);
        $this->assertSame(2, $preview['tables']);
        $this->assertSame(2, $preview['folders'][BackupTarget::PLUGIN]['files'] ?? null);
        $this->assertTrue($preview['env']);
        $this->assertSame('v7.0.0', $preview['exment']);
        $this->assertSame('11.0.0', $preview['laravel']);

        // shown in the dialog of the restore
        $modal = $this->get(admin_url("backup/importModal/{$this->key}"))->assertOk();
        $body = strval($modal->json('body'));
        $this->assertStringContainsString(e(exmtrans('backup.run.screen.preview_database', ['count' => 2])), $body);
        $this->assertStringContainsString('backup_first', $body);

        // a name that is not of a backup, a file that is not there
        $this->assertNull((new Restore())->preview('../etc'));
        $this->assertNull((new Restore())->preview('claudenotthere'));
    }

    /**
     * A backup of v6 (no file of the versions), put in the folder of the list by hand under a name
     * Exment does not give (as the list shows it): the preview reads it all the same (ISS03060).
     */
    public function testThePreviewReadsAnOldBackupPutInTheListByHand(): void
    {
        $fileKey = 'v6_backup-' . $this->key . ' (1)';
        $this->storeBackup([
            'table_definition.sql' => 'CREATE TABLE `custom_tables` (`id` int);',
            'custom_tables.tsv' => "id\n1\n",
            'exm__abc.tsv' => "id\n1\n",
            'storage/app/plugins/Sample/config.json' => '{}',
            '.env' => 'APP_LOCALE=ja',
        ], $fileKey);

        $preview = (new Restore())->preview($fileKey);
        $this->assertIsArray($preview);
        $this->assertTrue($preview['database']);
        $this->assertSame(2, $preview['tables']);
        $this->assertSame(1, $preview['folders'][BackupTarget::PLUGIN]['files'] ?? null);
        $this->assertTrue($preview['env']);
        $this->assertNull($preview['exment']);
        $this->assertTrue($preview['old_format']);
        $this->assertFalse($preview['partial']);

        // the dialog says what it has, and that the version is not recorded
        $modal = $this->get(admin_url('backup/importModal/' . rawurlencode($fileKey)))->assertOk();
        $body = strval($modal->json('body'));
        $this->assertStringContainsString(e(exmtrans('backup.run.screen.preview_database', ['count' => 2])), $body);
        $this->assertStringContainsString(e(exmtrans('backup.run.screen.preview_versions_unknown', ['current_exment' => \Exment::getExmentCurrentVersion() ?? '-', 'current_laravel' => app()->version()])), $body);
        $this->assertStringNotContainsString(e(exmtrans('backup.run.screen.preview_none')), $body);

        // a very large zip: counted up to the cap, and said so
        config(['exment.backup.preview_max_entries' => 2]);
        $preview = (new Restore())->preview($fileKey);
        $this->assertIsArray($preview);
        $this->assertTrue($preview['partial']);
        $body = strval($this->get(admin_url('backup/importModal/' . rawurlencode($fileKey)))->assertOk()->json('body'));
        $this->assertStringContainsString(e(exmtrans('backup.run.screen.preview_partial', ['count' => 2])), $body);
    }

    public function testTheNamesOfTheListAreNeverPaths(): void
    {
        $this->assertTrue(Restore::isListedFileKey('20261211120000'));
        $this->assertTrue(Restore::isListedFileKey('v6_backup (1)'));
        $this->assertTrue(Restore::isListedFileKey('バックアップ-2025'));
        foreach (['', '..', '../etc', '.env', 'a/b', 'a\b', "a\0b", "a\nb", str_repeat('a_', 101)] as $name) {
            $this->assertFalse(Restore::isListedFileKey($name), $name);
            $this->assertNull((new Restore())->preview($name), $name);
        }
    }

    public function testTheDataNowIsBackedUpFirstAndARestoreOfABrokenFileStops(): void
    {
        System::backup_target([BackupTarget::PLUGIN]);
        System::clearCache();
        Storage::disk(Define::DISKNAME_ADMIN_TMP)->put("{$this->key}.zip", 'this is not a zip');

        $run = BackupRuns::start(BackupRun::KIND_RESTORE, BackupRun::TRIGGER_COMMAND, ['file_name' => $this->key]);
        try {
            BackupRuns::runRestore($run, new Restore(), "{$this->key}.zip", true, null, true);
            $this->fail('a broken file was restored');
        } catch (InvalidZipEntryException $e) {
            // refused
        }
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is up again');

        $run->refresh();
        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertNotNull($run->stageRow('safety')['finished_at'] ?? null, 'the backup of the data now was made first');
        $safety = array_values(array_filter(
            array_diff(Storage::disk(Define::DISKNAME_BACKUP_SYNC)->files('list'), $this->backupsBefore),
            fn ($file) => str_starts_with(basename($file), BackupRuns::SAFETY_PREFIX)
        ));
        $this->assertCount(1, $safety);
        $this->assertStringContainsString('the backup before the restore', strval(BackupRuns::readLog($run)));
    }

    public function testARestoreWithValuesThatMayNotBeReadEndsAsAWarning(): void
    {
        // a restore whose data was encrypted with another APP_KEY (the restore itself stubbed)
        $restore = new class () extends Restore {
            /**
             * @param string|null $file
             * @return int
             */
            public function execute($file = null, ?bool $tmp = null)
            {
                $this->keyWarnings[] = strval(exmtrans('backup.message.restore_app_key_differs'));
                return 0;
            }
        };
        $run = BackupRuns::start(BackupRun::KIND_RESTORE, BackupRun::TRIGGER_COMMAND, ['file_name' => $this->key]);
        BackupRuns::runRestore($run, $restore, "{$this->key}.zip", true);
        $run->refresh();
        // never "succeeded": the end screen and the history say what it is
        $this->assertSame(BackupRun::STATUS_WARNING, $run->status);
        $this->assertStringContainsString(strval(exmtrans('backup.run.screen.key_warning')), strval($run->message));
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_app_key_differs')), strval($run->message));
        // the end of the state (read without a session): yes or no only, never the names
        $file = BackupRuns::readStatusFile($run->uuid);
        $this->assertNotNull($file);
        $state = BackupRuns::endedStateFields($file);
        $this->assertTrue($state['key_warning']);
        $this->assertSame(['status', 'progress', 'key_warning', 'updated'], array_keys($state));
        $this->assertFalse($state['updated'], 'the update after the restore was not run here');
        // another warning (a folder not copied): not this one, in any language
        $this->assertFalse(BackupRuns::endedStateFields(['status' => BackupRun::STATUS_WARNING, 'message' => strval(exmtrans('backup.run.screen.key_warning'))])['key_warning']);
        // the end screen shows it, and its script is valid JavaScript
        $html = view('exment::backup.restoring_run', [
            'progress' => 100, 'stageLabel' => '', 'loginUrl' => '#', 'uuid' => $run->uuid, 'stateUrl' => '#',
        ])->render();
        $this->assertStringContainsString('id="warning"', $html);
        $this->assertStringContainsString('id="title"', $html);
        $this->assertScriptsAreValid($html);
    }

    public function testTheEndScreenOfARestoreSaysTheUpdateAfterItWasDone(): void
    {
        // a restore whose update after it (exment:update) was done (the restore itself stubbed)
        $restore = new class () extends Restore {
            /**
             * @param string|null $file
             * @return int
             */
            public function execute($file = null, ?bool $tmp = null)
            {
                $this->updated = true;
                return 0;
            }
        };
        $run = BackupRuns::start(BackupRun::KIND_RESTORE, BackupRun::TRIGGER_COMMAND, ['file_name' => $this->key]);
        BackupRuns::runRestore($run, $restore, "{$this->key}.zip", true);
        $run->refresh();
        $this->assertSame(BackupRun::STATUS_SUCCEEDED, $run->status);

        // the end of the state (read without a session): yes or no only
        $file = BackupRuns::readStatusFile($run->uuid);
        $this->assertNotNull($file);
        $this->assertTrue($file['updated']);
        $state = BackupRuns::endedStateFields($file);
        $this->assertTrue($state['updated']);
        $this->assertFalse($state['key_warning']);
        // a failed run never says it
        $this->assertFalse(BackupRuns::endedStateFields(['status' => BackupRun::STATUS_FAILED, 'updated' => true])['updated']);

        // both end screens (the page of the maintenance, the progress of the screen) say it, in
        // the language of the site, and their scripts are valid JavaScript
        $text = strval(exmtrans('backup.message.restore_updated'));
        $html = view('exment::backup.restoring_run', [
            'progress' => 100, 'stageLabel' => '', 'loginUrl' => '#', 'uuid' => $run->uuid, 'stateUrl' => '#',
        ])->render();
        $this->assertStringContainsString('id="updated"', $html);
        $this->assertStringContainsString('run.updated', $html);
        $this->assertStringContainsString(substr(strval(json_encode($text, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)), 1, -1), $html);
        $this->assertScriptsAreValid($html);

        $html = view('exment::backup.progress', [
            'active' => null, 'statusUrl' => '#', 'pollMs' => 2000, 'loginUrl' => '#',
        ])->render();
        $this->assertStringContainsString('backup-progress-updated', $html);
        $this->assertStringContainsString(substr(strval(json_encode($text, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)), 1, -1), $html);
        $this->assertScriptsAreValid($html);
    }

    public function testTheLogOfARestoreSaysEachThingItConverted(): void
    {
        // what a restore of an older backup converts (the restore itself stubbed): its count on the
        // screen, then each one in the log, one line each, with the names
        $restore = new class () extends Restore {
            /**
             * @param string|null $file
             * @return int
             */
            public function execute($file = null, ?bool $tmp = null)
            {
                $progress = $this->progress();
                $this->converted('the database brought to this version (migrate)', ['migrations' => ['2026_01_01_000000_claude_add_column']]);
                $this->converted('index column made', ['table' => 'exm__claudeconv', 'column' => 'claude_code']);
                $this->logConversions($progress);
                return 0;
            }
        };
        $run = BackupRuns::start(BackupRun::KIND_RESTORE, BackupRun::TRIGGER_COMMAND, ['file_name' => $this->key]);
        BackupRuns::runRestore($run, $restore, "{$this->key}.zip", true);
        $run->refresh();

        $this->assertCount(2, $restore->conversions());
        $log = strval(BackupRuns::readLog($run));
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_converted', ['count' => 2])), $log);
        $this->assertStringContainsString('converted 1/2: the database brought to this version (migrate) {"migrations":["2026_01_01_000000_claude_add_column"]}', $log);
        $this->assertStringContainsString('converted 2/2: index column made {"table":"exm__claudeconv","column":"claude_code"}', $log);
        // in that order, after the count
        $this->assertLessThan(strpos($log, 'converted 1/2:'), strpos($log, strval(exmtrans('backup.message.restore_converted', ['count' => 2]))));
        $this->assertLessThan(strpos($log, 'converted 2/2:'), strpos($log, 'converted 1/2:'));
        // the count is the one warning (the lines of the list are not warnings)
        $this->assertSame(1, intval($run->warnings));
    }

    /**
     * Every inline script of a page: "node --check" when node is there; else at least no line break
     * inside a quoted string (the error that stops a whole script).
     */
    protected function assertScriptsAreValid(string $html): void
    {
        preg_match_all('#<script(?:\s[^>]*)?>(.*?)</script>#s', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $script) {
            $node = trim(strval(@shell_exec('command -v node 2>/dev/null')));
            if ($node !== '') {
                $file = tempnam(sys_get_temp_dir(), 'exm-js') . '.js';
                file_put_contents($file, $script);
                exec(escapeshellarg($node) . ' --check ' . escapeshellarg($file) . ' 2>&1', $out, $code);
                @unlink($file);
                $this->assertSame(0, $code, implode("\n", $out));
                continue;
            }
            $quote = null;
            $len = strlen($script);
            for ($i = 0; $i < $len; $i++) {
                $c = $script[$i];
                if ($quote === null) {
                    if ($c === '/' && ($script[$i + 1] ?? '') === '/') {
                        $i = strpos($script, "\n", $i) ?: $len;
                    } elseif ($c === '/' && ($script[$i + 1] ?? '') === '*') {
                        $i = (strpos($script, '*/', $i + 2) ?: $len) + 1;
                    } elseif ($c === "'" || $c === '"') {
                        $quote = $c;
                    }
                    continue;
                }
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                } elseif ($c === "\n") {
                    $this->fail('a line break inside a string of the script: ' . substr($script, max(0, $i - 60), 80));
                }
            }
        }
    }

    public function testAStageNotRunIsSkippedOnceTheRunEnded(): void
    {
        $run = BackupRuns::start(BackupRun::KIND_RESTORE, BackupRun::TRIGGER_COMMAND);
        $run->status = BackupRun::STATUS_FAILED;
        $run->stages = [['name' => 'verify', 'started_at' => '2026-01-01 00:00:00', 'finished_at' => null]];
        $run->save();

        $states = array_column($run->toStatusArray()['stages'], 'state', 'name');
        $this->assertSame('skipped', $states['safety']);
        $this->assertSame('stopped', $states['verify']);
        $this->assertSame('skipped', $states['load']);
    }

    /**
     * @param array<string, string> $entries
     */
    private function storeBackup(array $entries, ?string $fileKey = null): void
    {
        $fileKey = $fileKey ?? $this->key;
        $local = (string) tempnam(sys_get_temp_dir(), 'claude_preview');
        try {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($local, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
            foreach ($entries as $name => $content) {
                $zip->addFromString($name, strval($content));
            }
            $zip->close();
            Storage::disk(Define::DISKNAME_BACKUP_SYNC)->put("list/{$fileKey}.zip", strval(file_get_contents($local)));
        } finally {
            @unlink($local);
        }
    }
}
