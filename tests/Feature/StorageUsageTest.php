<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BackupRestore\WorkFolders;
use Exceedone\Exment\Services\CoreExtensions;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\StorageUsage;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\KeepsRegistrations;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Auth\Database\OperationLog;
use Illuminate\Support\Facades\Storage;

/**
 * The page "Storage usage" (ISS03075): the breakdown (the folders on this server and a disk that
 * is listed), the tables, the cache; the deletion of the temporary files (only the known folders,
 * only the old files, never a backup that runs, never through a link); the feature and who may.
 */
class StorageUsageTest extends FeatureTestBase
{
    use DatabaseTransactions;
    use KeepsRegistrations;

    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    /** The storage/ of the test. */
    protected string $root = '';

    /** Outside the storage/ of the test. */
    protected string $outside = '';

    /** @var resource|null the marker of a backup that runs */
    protected $marker = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $base = str_replace('\\', '/', sys_get_temp_dir()) . '/exment-storage-usage-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->root = $base . '/storage';
        $this->outside = $base . '/outside';
        @mkdir($this->root, 0777, true);
        @mkdir($this->outside, 0777, true);
        // the disks of the site inside the storage/ of the test
        config([
            'exment.driver.exment' => 'local', 'exment.driver.backup' => 'local', 'exment.driver.plugin' => 'local', 'exment.driver.template' => 'local',
            'filesystems.disks.exment.root' => $this->root . '/app/admin',
            'filesystems.disks.backup.root' => $this->root . '/app/backup',
            'filesystems.disks.plugin.root' => $this->root . '/app/plugins',
            'filesystems.disks.template.root' => $this->root . '/app/templates',
            'exment.storage_usage.tmp_min_age_minutes' => 1440,
        ]);
        StorageUsage::reset();
        StorageUsage::$root = $this->root;
        StorageUsage::$temps = ['admin_tmp' => $this->root . '/app/admin_tmp', 'tmpupload' => $this->root . '/app/tmpupload'];
        StorageUsage::$tables = [
            ['name' => 'exm__small', 'label' => 'Small', 'rows' => 5, 'bytes' => 1000],
            ['name' => 'exm__big', 'label' => 'Big', 'rows' => 900, 'bytes' => 50000],
        ];
        StorageUsage::$busy = false;
        StorageUsage::$remoteDisks = [];
        StorageUsage::forget();
        // the sections this test adds are taken away after it; what the application built on
        // Exment registered (its system settings ...) stays
        $this->registrations = $this->rememberRegistrations([CoreExtensions::class => null]);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->marker)) {
            flock($this->marker, LOCK_UN);
            fclose($this->marker);
        }
        StorageUsage::forget();
        StorageUsage::reset();
        $this->putBackRegistrations($this->registrations);
        $this->turn(false);
        $this->removeTree(dirname($this->root));
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([StorageUsage::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * Remove the folder of the test (a fixed place under the temporary folder of the system).
     */
    protected function removeTree(string $dir): void
    {
        if (!str_contains($dir, '/exment-storage-usage-') || !is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /**
     * A file of $bytes bytes, last changed $daysAgo days ago.
     */
    protected function file(string $path, int $bytes, float $daysAgo = 0): string
    {
        $full = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) ? $path : $this->root . '/' . $path;
        @mkdir(dirname($full), 0777, true);
        file_put_contents($full, str_repeat('x', $bytes));
        $time = time() - intval($daysAgo * 86400);
        touch($full, $time);
        return $full;
    }

    protected function age(string $path, float $daysAgo): void
    {
        touch($this->root . '/' . $path, time() - intval($daysAgo * 86400));
    }

    public function testTheBreakdownGroupsTheFilesAndListsADisk(): void
    {
        $this->file('app/admin/exm__big/a.bin', 3000);
        $this->file('app/admin/exm__big/b.bin', 1000);
        $this->file('app/backup/list/backup.zip', 2000);
        $this->file('app/plugins/Some/plugin.php', 100);
        $this->file('app/templates/t/config.json', 20);
        $this->file('logs/laravel.log', 50);
        $this->file('app/admin_tmp/20260101000000/dump.sql', 400, 3);
        $this->file('app/tmpupload/abc', 30, 0);
        $this->file('framework/cache/data/x', 10);
        // the attachments on an object storage: listed (a fake disk)
        Storage::fake('storage_usage_test');
        Storage::disk('storage_usage_test')->put('exm__big/object.bin', str_repeat('y', 700));
        StorageUsage::$remoteDisks = ['files' => 'storage_usage_test'];

        $result = StorageUsage::breakdown(true);
        $this->assertFalse($result['partial']);
        $this->assertSame(51000, $result['groups']['db']);
        $this->assertSame(3000 + 1000 + 700, $result['groups']['files']);
        $this->assertSame(2000, $result['groups']['backup']);
        $this->assertSame(120, $result['groups']['plugins']);
        $this->assertSame(50, $result['groups']['logs']);
        $this->assertSame(430, $result['groups']['temp']);
        $this->assertSame(10, $result['groups']['other']);
        $this->assertTrue($result['remote']['files']);

        // the largest first
        $this->assertSame('exm__big', $result['tables'][0]['name']);
        $this->assertSame(['path' => 'app/admin/exm__big', 'bytes' => 4000], $result['folders'][0]);
        $this->assertContains(['path' => 'storage_usage_test:exm__big', 'bytes' => 700], $result['folders']);

        // the temporary files: the old ones can be deleted
        $this->assertSame(400, $result['temps']['admin_tmp']['bytes']);
        $this->assertSame(400, $result['temps']['admin_tmp']['deletable_bytes']);
        $this->assertSame('20260101000000', $result['temps']['admin_tmp']['entries'][0]['name']);
        $this->assertSame(30, $result['temps']['tmpupload']['bytes']);
        $this->assertSame(0, $result['temps']['tmpupload']['deletable_bytes']);

        // kept for a while: the disk is not read again, unless asked
        $this->file('app/admin/exm__big/c.bin', 5000);
        $this->assertSame(4700, StorageUsage::breakdown()['groups']['files']);
        $this->assertSame(9700, StorageUsage::breakdown(true)['groups']['files']);
    }

    public function testTheTablesThatCannotBeReadAreSaidSo(): void
    {
        StorageUsage::$tables = new \RuntimeException('SELECT command denied');
        $result = StorageUsage::measure();
        $this->assertNull($result['groups']['db']);
        $this->assertTrue($result['tables_error']);
        $this->assertSame([], $result['tables']);
    }

    public function testTheWalkStopsAtItsLimit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->file("logs/$i.log", 1);
        }
        $this->assertFalse(StorageUsage::measure()['partial']);
        // more entries than a measure may read: what was read, and said to be partial
        StorageUsage::$scanEntries = 3;
        $result = StorageUsage::measure();
        $this->assertSame(['partial' => true, 'logs' => 3], ['partial' => $result['partial'], 'logs' => $result['groups']['logs']]);
    }

    public function testOnlyTheOldTemporaryFilesAreDeleted(): void
    {
        $old = $this->file('app/admin_tmp/old.txt', 100, 3);
        $new = $this->file('app/admin_tmp/new.txt', 100, 0);
        $oldDir = $this->file('app/admin_tmp/export1/a.csv', 200, 3);
        $this->age('app/admin_tmp/export1', 3);
        $mixedOld = $this->file('app/admin_tmp/import1/old.csv', 50, 3);
        $mixedNew = $this->file('app/admin_tmp/import1/new.csv', 50, 0);
        $keep = $this->file('app/admin_tmp/.gitignore', 5, 30);
        $upload = $this->file('app/tmpupload/uuid1', 70, 2);
        // not a temporary folder: never touched, however old
        $attachment = $this->file('app/admin/exm__big/old.bin', 100, 300);
        $backup = $this->file('app/backup/list/old.zip', 100, 300);

        $result = StorageUsage::clean();

        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($oldDir);
        $this->assertDirectoryDoesNotExist(dirname($oldDir), 'the folder left empty');
        $this->assertFileDoesNotExist($mixedOld);
        $this->assertFileDoesNotExist($upload);
        $this->assertFileExists($new);
        $this->assertFileExists($mixedNew);
        $this->assertFileExists($keep);
        $this->assertFileExists($attachment);
        $this->assertFileExists($backup);
        $this->assertDirectoryExists($this->root . '/app/admin_tmp', 'the known folder itself stays');
        $this->assertDirectoryExists($this->root . '/app/tmpupload');
        $this->assertSame(4, $result['files']);
        $this->assertSame(100 + 200 + 50 + 70, $result['bytes']);
        $this->assertSame(['bytes' => 350, 'files' => 3], $result['locations']['admin_tmp']);
        $this->assertFalse($result['busy']);
    }

    public function testABackupThatRunsKeepsItsFiles(): void
    {
        // the working folder of a backup that runs: its marker is locked
        $dump = $this->file('app/admin_tmp/20260101000000/dump.sql', 100, 3);
        $this->file('app/admin_tmp/20260101000000/' . WorkFolders::MARKER, 1, 3);
        $marker = fopen($this->root . '/app/admin_tmp/20260101000000/' . WorkFolders::MARKER, 'c');
        $this->assertNotFalse($marker);
        $this->marker = $marker;
        $this->assertTrue(flock($marker, LOCK_EX | LOCK_NB));
        $other = $this->file('app/admin_tmp/other.txt', 10, 3);

        $result = StorageUsage::clean();
        $this->assertFileExists($dump);
        $this->assertFileDoesNotExist($other);
        $this->assertSame(1, $result['files']);
        $this->assertSame(0, StorageUsage::measure()['temps']['admin_tmp']['deletable_bytes']);

        // while a backup or a restore runs: nothing in admin_tmp, the other folders are cleaned
        flock($marker, LOCK_UN);
        $other = $this->file('app/admin_tmp/other.txt', 10, 3);
        $upload = $this->file('app/tmpupload/uuid', 10, 3);
        StorageUsage::$busy = true;
        $result = StorageUsage::clean();
        $this->assertTrue($result['busy']);
        $this->assertFileExists($dump);
        $this->assertFileExists($other);
        $this->assertFileDoesNotExist($upload);
    }

    public function testNothingOutsideTheKnownFoldersIsDeleted(): void
    {
        $outsideFile = $this->file($this->outside . '/old.txt', 10, 30);
        // a folder said to be temporary but outside storage/, and storage/ itself: refused
        StorageUsage::$temps = ['admin_tmp' => $this->outside, 'tmpupload' => $this->root];
        $rootFile = $this->file('old-in-root.txt', 10, 30);
        $result = StorageUsage::clean();
        $this->assertSame(0, $result['files']);
        $this->assertFileExists($outsideFile);
        $this->assertFileExists($rootFile);
        $this->assertNull(StorageUsage::safeRoot($this->outside));
        $this->assertNull(StorageUsage::safeRoot($this->root));
        @mkdir($this->root . '/app/admin_tmp', 0777, true);
        $this->assertNotNull(StorageUsage::safeRoot($this->root . '/app/admin_tmp'));

        // a link inside a temporary folder is neither followed nor deleted
        StorageUsage::$temps = ['admin_tmp' => $this->root . '/app/admin_tmp'];
        if (!@symlink($this->outside, $this->root . '/app/admin_tmp/link')) {
            $this->markTestSkipped('links cannot be made here');
        }
        @symlink($outsideFile, $this->root . '/app/admin_tmp/file-link');
        $result = StorageUsage::clean();
        $this->assertFileExists($outsideFile);
        $this->assertTrue(is_link($this->root . '/app/admin_tmp/link'));
        $this->assertSame(0, $result['files']);

        // a temporary folder that is a link: refused
        StorageUsage::$temps = ['admin_tmp' => $this->root . '/app/linked'];
        symlink($this->outside, $this->root . '/app/linked');
        StorageUsage::clean();
        $this->assertFileExists($outsideFile);
    }

    public function testTheAgeIsAtLeastAnHour(): void
    {
        config(['exment.storage_usage.tmp_min_age_minutes' => 5]);
        $this->assertSame(60, StorageUsage::minAgeMinutes());
        config(['exment.storage_usage.tmp_min_age_minutes' => 'x']);
        $this->assertSame(StorageUsage::DEFAULT_MIN_AGE_MINUTES, StorageUsage::minAgeMinutes());
    }

    public function testThePageIsOffAtFirst(): void
    {
        $this->assertFalse(Features::enabled(StorageUsage::FEATURE), 'off until it is turned on');
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $old = $this->file('app/admin_tmp/old.txt', 10, 3);
        $this->get(admin_url('storage_usage'))->assertNotFound();
        $this->post(admin_url('storage_usage/clean'))->assertNotFound();
        $this->assertFileExists($old);
    }

    public function testOnlyTheSystemAdministratorsUseThePage(): void
    {
        $this->turn(true);
        $old = $this->file('app/admin_tmp/old.txt', 10, 3);

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        System::clearRequestSession();
        $this->assertNotSame(200, $this->get(admin_url('storage_usage'), static::AJAX)->getStatusCode());
        $this->post(admin_url('storage_usage/clean'), [], static::AJAX);
        $this->assertFileExists($old, 'not deleted by a user without the permission');

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        CoreExtensions::addStorageUsageSection(function (array $breakdown) {
            return '<div id="storage-usage-quota-test">' . e(strval(count($breakdown['groups']))) . '</div>';
        });
        $this->get(admin_url('storage_usage'))->assertOk()
            ->assertSee('id="storage-usage-breakdown"', false)
            ->assertSee('id="storage-usage-quota-test"', false)
            ->assertSee('id="storage-usage-clean"', false)
            ->assertSee('exm__big', false);

        $this->post(admin_url('storage_usage/clean'))->assertRedirect(admin_url('storage_usage'));
        $this->assertFileDoesNotExist($old);
        // the operation log: what and how much, not the names of the files
        $log = OperationLog::query()->where('path', 'storage_usage/clean')->orderByDesc('id')->first();
        $this->assertNotNull($log);
        $input = json_decode(strval($log->input), true);
        $this->assertSame(1, $input['files']);
        $this->assertSame(10, $input['bytes']);
        $this->assertStringNotContainsString('old.txt', strval($log->input));
    }
}
