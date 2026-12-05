<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\LookupSettingController;
use Exceedone\Exment\Enums\BackupTarget;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BackupRestore\Backup;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Lookup\Lookup;
use Exceedone\Exment\Services\Lookup\LookupException;
use Exceedone\Exment\Services\Lookup\PostalImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * The postal code data and the backup (its rows are not in it, its table is; after a restore it
 * is imported again), and the button "Import now" of the settings (one import at a time, not
 * with the API). The backup runs a fake mysqldump; nothing is downloaded.
 */
class LookupBackupAndImportTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private ?string $fakeMysqlDir = null;

    /** @var array<int, string> */
    private array $createdBackups = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Http::preventStrayRequests();
        config(['exment.features_locked' => '', 'exment.lookup.postal_min_rows' => 1]);
        $this->setPostal(true);
        System::lookup_postal_source(Lookup::SOURCE_LOCAL);
        System::clearCache();
        Cache::forget(PostalImporter::RUNNING);
        LookupSettingController::$launcher = null;
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        LookupSettingController::$launcher = null;
        Cache::forget(PostalImporter::RUNNING);
        if (!is_null($this->fakeMysqlDir)) {
            foreach (glob($this->fakeMysqlDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->fakeMysqlDir);
        }
        if (count($this->createdBackups) > 0) {
            Storage::disk(Define::DISKNAME_BACKUP_SYNC)->delete($this->createdBackups);
        }
        $this->setPostal(false);
        System::clearCache();
        parent::tearDown();
    }

    protected function setPostal(bool $on): void
    {
        System::features([Lookup::POSTAL_FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
    }

    public function testThePostalCodesAreLeftOutOfTheBackupData(): void
    {
        $this->assertFalse(Backup::backsUpData('postal_codes'));
        $this->assertFalse(Backup::backsUpData('POSTAL_CODES'));
        $this->assertTrue(Backup::backsUpData('systems'));
        config(['exment.backup_info.exclude_data_tables' => 'work_a, work_b']);
        $this->assertFalse(Backup::backsUpData('work_b'));
        $this->assertTrue(Backup::backsUpData('systems'));
    }

    public function testTheBackupHasTheTableButNotItsRows(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || !in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('the fake mysqldump is a shell script, for MySQL and MariaDB');
        }
        // a fake mysqldump: it writes what it was asked
        $dir = sys_get_temp_dir() . '/exment-lookup-fake-mysql-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $log = $dir . '/calls.log';
        foreach (['mysqldump', 'mysql'] as $name) {
            $script = "#!/bin/sh\ncase \"\$1\" in\n  --version) echo '{$name}  Ver 8.0.0 (fake)'; exit 0;;\n  --help) echo 'fake'; exit 0;;\nesac\n"
                . "for a in \"\$@\"; do printf '[%s]' \"\$a\" >> '{$log}'; done\necho >> '{$log}'\necho '-- fake dump'\necho '-- Dump completed on 2026-12-02  9:00:00'\n";
            file_put_contents("{$dir}/{$name}", $script);
            chmod("{$dir}/{$name}", 0700);
        }
        $this->fakeMysqlDir = $dir;
        config(['exment.backup_info.mysql_dir' => $dir]);

        $disk = Storage::disk(Define::DISKNAME_BACKUP_SYNC);
        $before = $disk->files('list');
        $code = \Artisan::call('exment:backup', ['--target' => BackupTarget::DATABASE]);
        $this->createdBackups = array_values(array_diff($disk->files('list'), $before));
        $this->assertSame(0, $code, \Artisan::output());

        $calls = array_filter(explode("\n", strval(file_get_contents($log))));
        $tables = [];
        $definition = false;
        foreach ($calls as $call) {
            if (str_contains($call, '[-d]')) {
                $definition = true;
            }
            if (preg_match('/\[-t\]\[[^\]]*\]\[([^\]]+)\]/', $call, $match) === 1) {
                $tables[] = $match[1];
            }
        }
        $this->assertTrue($definition, 'the definition of all the tables (postal_codes too)');
        $this->assertContains('systems', $tables);
        $this->assertNotContains('postal_codes', $tables, 'the rows of the postal codes are not dumped');
    }

    public function testAfterARestoreTheDataIsImportedAgain(): void
    {
        (new PostalImporter())->importFiles([exment_package_path('tests/fixtures/lookup/KEN_ALL_SAMPLE.CSV')]);
        $importId = intval(System::lookup_postal_import_id());
        PostalImporter::afterRestore();
        $this->assertSame($importId, intval(System::lookup_postal_import_id()), 'the rows are there: kept');

        // as a restore leaves it: the settings of the import, no rows
        DB::table(PostalImporter::TABLE)->delete();
        PostalImporter::afterRestore();
        $this->assertSame(0, intval(System::lookup_postal_import_id()));
        $this->assertSame('', strval(System::lookup_postal_imported_at()));
        $this->get(admin_urls_query('webapi/postal_lookup/code', ['q' => '1000001']), static::AJAX)
            ->assertStatus(503)
            ->assertJsonPath('message', exmtrans('lookup.errors.no_data'));
    }

    public function testOneImportAtATime(): void
    {
        $lock = Cache::lock(PostalImporter::LOCK, 60);
        $this->assertTrue($lock->get());
        try {
            (new PostalImporter())->importFiles([exment_package_path('tests/fixtures/lookup/KEN_ALL_SAMPLE.CSV')]);
            $this->fail('imported');
        } catch (LookupException $ex) {
            $this->assertSame('running', $ex->reason);
        } finally {
            $lock->release();
        }
        (new PostalImporter())->importFiles([exment_package_path('tests/fixtures/lookup/KEN_ALL_SAMPLE.CSV')]);
        $this->assertNull(PostalImporter::runningSince(), 'not running after the end');
    }

    public function testTheButtonStartsTheImport(): void
    {
        $started = 0;
        LookupSettingController::$launcher = function () use (&$started): bool {
            $started++;
            return true;
        };
        $this->get(admin_url('lookup_setting'))->assertOk()->assertSee('lookup_postal_import_now', false);

        $this->post(admin_url('lookup_setting/import'), [], static::AJAX)
            ->assertOk()
            ->assertJson(['result' => true, 'message' => exmtrans('lookup.setting.import_started')]);
        $this->assertSame(1, $started);

        // not while one runs
        Cache::put(PostalImporter::RUNNING, '2026-11-29 10:00:00', 60);
        $this->post(admin_url('lookup_setting/import'), [], static::AJAX)->assertStatus(409)->assertJsonPath('result', false);
        $this->assertStringContainsString('2026-11-29 10:00:00', strval($this->get(admin_url('lookup_setting'))->getContent()));
        Cache::forget(PostalImporter::RUNNING);

        // not with the API of Japan Post
        System::lookup_postal_source(Lookup::SOURCE_JAPANPOST_API);
        System::clearCache();
        $this->post(admin_url('lookup_setting/import'), [], static::AJAX)
            ->assertStatus(409)
            ->assertJsonPath('message', exmtrans('lookup.setting.import_unavailable.api'));
        $this->assertSame(1, $started);

        // a start that failed is told
        System::lookup_postal_source(Lookup::SOURCE_LOCAL);
        System::clearCache();
        LookupSettingController::$launcher = function (): bool {
            return false;
        };
        $this->post(admin_url('lookup_setting/import'), [], static::AJAX)->assertStatus(500)->assertJsonPath('result', false);
        Http::assertNothingSent();
    }

    public function testTheButtonIsForTheSystemAdministratorsWhileTheFeatureIsUsed(): void
    {
        $started = 0;
        LookupSettingController::$launcher = function () use (&$started): bool {
            $started++;
            return true;
        };
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        System::clearRequestSession();
        $this->post(admin_url('lookup_setting/import'), [], static::AJAX);
        $this->assertSame(0, $started, 'a user without the permission');

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $this->setPostal(false);
        $this->post(admin_url('lookup_setting/import'), [], static::AJAX)->assertNotFound();
        $this->assertSame(0, $started);
    }
}
