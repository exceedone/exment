<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Exceptions\RestoreFailedException;
use Exceedone\Exment\Exment;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\BackupRestore\Restore;
use Exceedone\Exment\Services\BackupRestore\RunProgress;

/**
 * A backup made by a newer Exment than the one running is not restored
 * (Restore::refuseNewerBackup()): its tables have the migrations and columns of that version.
 * A backup that does not say its version is restored all the same: with a note when it is of an
 * older line of Exment (7.3 or before), with a warning otherwise.
 */
class RestoreNewerVersionTest extends UnitTestBase
{
    /**
     * @var Restore
     */
    protected $restore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restore = (new Restore())->initBackupRestore('restore_newer_version_test');
        \File::ensureDirectoryExists($this->restore->diskService()->tmpDiskItem()->dirFullPath());
    }

    protected function tearDown(): void
    {
        $this->restore->diskService()->deleteTmpDirectory();
        Exment::resolveVersionUsing(null);

        parent::tearDown();
    }

    public function testANewerVersionIsNewer(): void
    {
        $this->assertTrue(Restore::isNewerExmentVersion('v7.3.1', 'v7.3.0'));
        $this->assertTrue(Restore::isNewerExmentVersion('7.4.0', 'v7.3.9'));
        $this->assertTrue(Restore::isNewerExmentVersion('v8.0.0', '7.10.0'));
        $this->assertTrue(Restore::isNewerExmentVersion('v7.3.10', 'v7.3.9'));
    }

    public function testTheSameOrAnOlderVersionIsNotNewer(): void
    {
        $this->assertFalse(Restore::isNewerExmentVersion('v7.3.0', 'v7.3.0'));
        $this->assertFalse(Restore::isNewerExmentVersion('7.3.0', 'v7.3.0'));
        $this->assertFalse(Restore::isNewerExmentVersion('v7.2.9', 'v7.3.0'));
        $this->assertFalse(Restore::isNewerExmentVersion('v6.2.11', 'v7.3.0'));
    }

    public function testAPreReleaseIsOlderThanItsRelease(): void
    {
        // a backup of 7.3.0 on 7.3.0-rc2: newer, refused
        $this->assertTrue(Restore::isNewerExmentVersion('v7.3.0', 'v7.3.0-rc2'));
        $this->assertTrue(Restore::isNewerExmentVersion('v7.3.0-rc3', 'v7.3.0-rc2'));
        // a backup of 7.3.0-rc2 on 7.3.0: older, restored
        $this->assertFalse(Restore::isNewerExmentVersion('v7.3.0-rc2', 'v7.3.0'));
        $this->assertFalse(Restore::isNewerExmentVersion('v7.3.0-RC2', 'v7.3.0'));
        $this->assertFalse(Restore::isNewerExmentVersion('v7.3.0-rc2', 'v7.3.0-rc2'));
        // a pre-release of the next version is newer than this release
        $this->assertTrue(Restore::isNewerExmentVersion('v7.3.1-rc1', 'v7.3.0'));
    }

    public function testVersionsThatCannotBeComparedAreNotRefused(): void
    {
        $this->assertNull(Restore::isNewerExmentVersion(null, 'v7.3.0'));
        $this->assertNull(Restore::isNewerExmentVersion('', 'v7.3.0'));
        $this->assertNull(Restore::isNewerExmentVersion('v7.3.1', null));
        $this->assertNull(Restore::isNewerExmentVersion('dev-develop/7.3.1', 'v7.3.0'));
        $this->assertNull(Restore::isNewerExmentVersion('not a version', 'v7.3.0'));
        // a development build whose line is not in its name
        $this->assertNull(Restore::isNewerExmentVersion('v7.3.9', 'dev-master'));
        $this->assertNull(Restore::isNewerExmentVersion('v7.3.9', 'dev-fix/restore'));
        $this->assertNull(Restore::isNewerExmentVersion('dev-master', 'v7.3.9'));
        // development builds of the same line, and a release branch of the same line
        $this->assertNull(Restore::isNewerExmentVersion('dev-develop/7.3.3', 'dev-develop/7.3.3'));
        $this->assertNull(Restore::isNewerExmentVersion('v7.3.10', 'dev-release/7.3.10'));
    }

    public function testADevelopmentBuildIsComparedByItsLine(): void
    {
        // a release of the line on the development branch of the line: not newer
        $this->assertFalse(Restore::isNewerExmentVersion('v7.3.9', 'dev-develop/7.3.3'));
        $this->assertFalse(Restore::isNewerExmentVersion('v7.3.9', '7.3.x-dev'));
        $this->assertFalse(Restore::isNewerExmentVersion('v7.3.1', '7.3.x'));
        $this->assertFalse(Restore::isNewerExmentVersion('v7.3.9', '7.3.9999999.9999999-dev'));
        $this->assertFalse(Restore::isNewerExmentVersion('v8.0.0', 'dev-develop/8.0.0'));
        // an older line
        $this->assertFalse(Restore::isNewerExmentVersion('v7.3.9', 'dev-develop/8.0.0'));
        $this->assertFalse(Restore::isNewerExmentVersion('v7.3.9', 'dev-develop/8.1.0'));
        $this->assertFalse(Restore::isNewerExmentVersion('dev-develop/7.3.3', 'v8.0.0'));
        $this->assertFalse(Restore::isNewerExmentVersion('dev-develop/7.3.3', 'dev-develop/8.0.0'));
        // a newer line: refused
        $this->assertTrue(Restore::isNewerExmentVersion('v8.0.0', 'dev-develop/7.3.3'));
        $this->assertTrue(Restore::isNewerExmentVersion('v7.4.0', '7.3.x-dev'));
        $this->assertTrue(Restore::isNewerExmentVersion('dev-develop/8.0.0', 'v7.3.10'));
        $this->assertTrue(Restore::isNewerExmentVersion('v8.1.0', 'dev-develop/8.0.0'));
    }

    public function testABackupOf739IsRestoredWithoutAWordOnTheNextVersions(): void
    {
        // the version file a backup of 7.3.9 writes (Backup: \Exment::getExmentCurrentVersion()
        // of composer.lock, app()->version(), the fingerprint of APP_KEY)
        $log = \Log::spy();
        foreach (['v7.3.10', 'v8.0.0', 'dev-develop/7.3.3', 'dev-develop/8.0.0', 'dev-develop/8.1.0'] as $running) {
            $this->runningVersion($running);
            $this->writeVersionFile(['exment' => 'v7.3.9', 'laravel' => '12.40.2', 'app_key' => 'base64:0123456789ab']);
            $lines = $this->printedLines();

            $this->refuseNewerBackup();

            $this->assertCount(0, $lines->getArrayCopy(), $running);
        }
        $log->shouldNotHaveReceived('warning');
    }

    public function testANewerBackupIsRefused(): void
    {
        $this->runningVersion('v7.3.0');
        $this->writeVersionFile(['exment' => 'v7.3.1', 'laravel' => app()->version()]);

        try {
            $this->refuseNewerBackup();
            $this->fail('a backup of a newer Exment was restored');
        } catch (RestoreFailedException $e) {
            $this->assertFalse($e->databaseChanged());
            $this->assertStringContainsString(strval(exmtrans('backup.message.restore_newer_version', [
                'backup' => 'v7.3.1',
                'current' => 'v7.3.0',
            ])), $e->getMessage());
        }
    }

    public function testTheSameOrAnOlderBackupIsRestored(): void
    {
        $this->runningVersion('v7.3.0');
        $log = \Log::spy();

        foreach (['v7.3.0', 'v7.2.9', 'v7.3.0-rc2'] as $version) {
            $this->writeVersionFile(['exment' => $version, 'laravel' => app()->version()]);
            $this->refuseNewerBackup();
        }

        $log->shouldNotHaveReceived('warning');
    }

    public function testABackupWithoutTheVersionIsRestoredWithAWarning(): void
    {
        $this->runningVersion('v7.3.0');
        $log = \Log::spy();
        $lines = $this->printedLines();

        // a version file without the version of Exment, of the same Laravel: it cannot be told
        $this->writeVersionFile(['laravel' => app()->version()]);
        $this->refuseNewerBackup();

        $log->shouldHaveReceived('warning')->withArgs(function ($message) {
            return is_string($message) && str_contains($message, 'could not be compared');
        })->once();
        // in the language of the user, not the English of the log
        $this->assertCount(1, $lines->getArrayCopy());
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_version_not_compared', [
            'backup' => '-',
            'current' => 'v7.3.0',
        ])), $lines[0]);
        $this->assertStringContainsString(strval(exmtrans('backup.run.warning')), $lines[0]);
    }

    public function testABackupOfAnOlderLineIsRestoredWithANoteNotAWarning(): void
    {
        $older = strval(intval(app()->version()) - 1) . '.0.0';
        // a development build whose line is not in its name: the versions cannot be compared
        $this->runningVersion('dev-master');
        // one spy for the test (a second \Log::spy() returns nothing)
        $log = \Log::spy();
        foreach ([
            // no version file: a backup made before it was recorded (before 7.3.2)
            [],
            // the version of Exment not there, the Laravel of an older line (7.3 on Laravel 12)
            ['laravel' => $older],
            // a backup of 7.3.9 recorded with the Laravel of an older line, on a development build
            // whose line is not known
            ['exment' => 'v7.3.9', 'laravel' => $older],
        ] as $versions) {
            \File::delete(path_join($this->restore->diskService()->tmpDiskItem()->dirFullPath(), Define::BACKUP_VERSION_FILE));
            if (count($versions) > 0) {
                $this->writeVersionFile($versions);
            }
            $lines = $this->printedLines();

            $this->refuseNewerBackup();

            $this->assertCount(1, $lines->getArrayCopy(), strval(json_encode($versions)));
            $this->assertStringContainsString(strval(exmtrans('backup.message.restore_version_older')), $lines[0]);
            $this->assertStringNotContainsString(strval(exmtrans('backup.run.warning')), $lines[0]);
        }

        $log->shouldNotHaveReceived('warning');
        $log->shouldHaveReceived('info')->withArgs(function ($message) {
            return is_string($message) && str_contains($message, 'older line');
        })->times(3);
    }

    /**
     * The lines the restore prints (the output of the command).
     *
     * @return \ArrayObject<int, string>
     */
    private function printedLines(): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $lines */
        $lines = new \ArrayObject();
        $this->restore->setProgress(new RunProgress(null, function ($line) use ($lines) {
            $lines[] = strval($line);
        }));
        return $lines;
    }

    public function testAZipOfANewerVersionIsRefusedBeforeItIsExtracted(): void
    {
        $this->runningVersion('v7.3.0');
        $name = 'restore_newer_version_test_' . substr(md5(uniqid('', true)), 0, 8) . '.zip';
        $disk = \Storage::disk(Define::DISKNAME_ADMIN_TMP);
        try {
            $this->putZip($name, [Define::BACKUP_VERSION_FILE => strval(json_encode(['exment' => 'v7.4.0']))]);
            try {
                Restore::refuseNewerBackupFile($name, true);
                $this->fail('a zip of a newer Exment was restored');
            } catch (RestoreFailedException $e) {
                $this->assertStringContainsString('v7.4.0', $e->getMessage());
            }

            // the same version, no version file, and a file that is not a zip: let through
            $this->putZip($name, [Define::BACKUP_VERSION_FILE => strval(json_encode(['exment' => 'v7.3.0']))]);
            Restore::refuseNewerBackupFile($name, true);
            $this->putZip($name, ['table_definition.sql' => '-- definition']);
            Restore::refuseNewerBackupFile($name, true);
            $disk->put($name, 'this is not a zip');
            Restore::refuseNewerBackupFile($name, true);
            Restore::refuseNewerBackupFile(null, true);
            Restore::refuseNewerBackupFile('restore_newer_version_not_there.zip', true);
            // a file of 0 bytes is kept (the restore then says it is empty)
            $disk->put($name, '');
            Restore::refuseNewerBackupFile($name, true);
            $this->assertTrue($disk->exists($name), 'the check does not delete an empty file');
        } finally {
            $disk->delete($name);
        }
    }

    private function runningVersion(string $version): void
    {
        Exment::resolveVersionUsing(function () use ($version) {
            return [null, $version];
        });
    }

    /**
     * @param array<string, string> $versions
     */
    private function writeVersionFile(array $versions): void
    {
        \File::put(path_join($this->restore->diskService()->tmpDiskItem()->dirFullPath(), Define::BACKUP_VERSION_FILE), json_encode($versions, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, string> $entries
     */
    private function putZip(string $name, array $entries): void
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'exment-zip-');
        try {
            $zip = new \ZipArchive();
            $zip->open($local, \ZipArchive::OVERWRITE);
            foreach ($entries as $entry => $content) {
                $zip->addFromString($entry, $content);
            }
            $zip->close();
            \Storage::disk(Define::DISKNAME_ADMIN_TMP)->put($name, strval(file_get_contents($local)));
        } finally {
            @unlink($local);
        }
    }

    private function refuseNewerBackup(): void
    {
        $reflection = new \ReflectionMethod(Restore::class, 'refuseNewerBackup');
        $reflection->setAccessible(true);
        $reflection->invoke($this->restore);
    }
}
