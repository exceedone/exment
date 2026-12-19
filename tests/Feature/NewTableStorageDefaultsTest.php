<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\ConversionSwitch;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * From 8.0, a new site creates its tables with typed columns (ISS00064, StorageDefaults): it gets, once, the feature
 * on and the system setting "column" in the database, on MySQL / MariaDB only, never with
 * EXMENT_STORAGE_CONVERSION_ENABLED=false (a SaaS). A site updated to 8.0 gets nothing: its new tables stay JSON until
 * a system administrator chooses. .env (EXMENT_STORAGE_NEW_TABLE_MODE) wins.
 * No DDL here (the tables of the test data are only read): the creation of a table is in
 * StorageNewTableMixedRelationTest (isolated database).
 */
class NewTableStorageDefaultsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        if (!TableStorage::installed()) {
            $this->markTestSkipped('the storage columns are not migrated');
        }
        // the real binding (a test host may bind its own)
        $this->app->forgetInstance(ConversionAvailability::class);
        config(['exment.storage_conversion_enabled' => null, 'exment.storage_new_table_mode' => null]);
        StorageDefaults::$driverForTest = 'mysql';
        // a site where nothing was decided yet (exment:inittest removed what the install wrote)
        StorageDefaults::forgetForTests();
        Features::reset();
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        StorageDefaults::$driverForTest = null;
        Features::reset();
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    private function reload(): void
    {
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    private function assertNothingWritten(): void
    {
        $this->reload();
        $this->assertNull(System::storedValue(StorageDefaults::MARKER));
        $this->assertNull(System::storedValue(NewTableStorage::SETTING));
        $this->assertTrue(Features::isNew(ConversionSwitch::FEATURE), 'the feature is still undecided');
        $this->assertFalse(StorageDefaults::noticePending());
        $this->assertSame(NewTableStorage::MODE_JSON, NewTableStorage::configuredMode());
        $this->assertSame(StorageMode::JSON, NewTableStorage::defaultMode());
    }

    public function testAnUpdatedSiteWithoutTheDefaultsStaysJson(): void
    {
        // before 8.0 (or where nothing is written): no env, the feature undecided (off) - as before
        $this->assertNull(ConversionSwitch::serverSetting());
        $this->assertTrue(ConversionSwitch::serverEnabled(), 'not set: Feature management decides on MySQL');
        $this->assertFalse(ConversionSwitch::featureEnabled(), 'a new feature is off');
        $this->assertFalse(app(ConversionAvailability::class)->isAvailable());
        $this->assertNothingWritten();
    }

    public function testANewInstallOnMysqlWritesTheDefaults(): void
    {
        $this->assertTrue(StorageDefaults::apply(false));
        $this->reload();
        $this->assertTrue(Features::enabled(ConversionSwitch::FEATURE), 'the feature is on');
        $this->assertSame(NewTableStorage::MODE_COLUMN, System::storedValue(NewTableStorage::SETTING));
        $this->assertNotNull(System::storedValue(StorageDefaults::MARKER));
        $this->assertSame(NewTableStorage::MODE_COLUMN, NewTableStorage::configuredMode());
        $this->assertTrue(app(ConversionAvailability::class)->isAvailable());
        $this->assertSame(StorageMode::PHYSICAL, NewTableStorage::defaultMode(), 'a table created now is physical');
        $this->assertFalse(StorageDefaults::noticePending(), 'a new site is not told');
    }

    public function testMariadbIsSupported(): void
    {
        StorageDefaults::$driverForTest = 'mariadb';
        $this->assertTrue(StorageDefaults::apply(false));
        $this->reload();
        $this->assertSame(NewTableStorage::MODE_COLUMN, NewTableStorage::configuredMode());
    }

    public function testAnUpdatedSiteWritesNothingAndKeepsJsonForNewTables(): void
    {
        $existing = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $this->assertTrue(TableStorage::fresh($existing)->isJson());

        // exment:update (the migration of 8.0) on a site that has its menu: nothing is written, the site stays as it was
        $this->assertTrue(StorageDefaults::siteUpdated(), 'the test site has its menu: an update');
        $migration = require __DIR__ . '/../../database/migrations/2027_04_04_000001_storage_new_tables_columns.php';
        $migration->up();
        $this->assertNothingWritten();
        $this->assertFalse(StorageDefaults::apply(true));
        $this->assertNothingWritten();
        $this->assertFalse(StorageDefaults::noticePending(), 'nothing to tell');
        // a table created afterwards is JSON (the table screen, a template, ...: no DDL here)
        $this->assertSame(StorageMode::JSON, NewTableStorage::resolve(null));
        $method = new \ReflectionMethod(TemplateImporter::class, 'storageModeOfImport');
        $this->assertSame(StorageMode::JSON, strval($method->invoke(new TemplateImporter())));
        // the tables of the site do not change
        $this->assertTrue(TableStorage::fresh(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT))->isJson());
        $this->assertTrue(TableStorage::fresh(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE))->isJson());
        // the feature is still offered: listed in Feature management (off until turned on)
        $this->assertArrayHasKey(ConversionSwitch::FEATURE, Features::definitions());
        $this->assertTrue(ConversionSwitch::serverEnabled());
    }

    public function testAnAdministratorOfAnUpdatedSiteChoosesColumns(): void
    {
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->assertFalse(StorageDefaults::apply(true));
        $this->reload();

        // System settings: the select is there, JSON, and says the feature is off
        $off = strval(exmtrans('system.help.storage_new_table_mode_feature_off'));
        $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertSee('name="storage_new_table_mode"', false)->assertSee($off);

        // the administrator turns the feature on and chooses column
        Features::save([ConversionSwitch::FEATURE => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        $this->reload();
        $this->post(admin_url('system'), $this->advancedSystemInput(['storage_new_table_mode' => 'column']))
            ->assertRedirect(admin_url('system') . '?advanced=1')->assertSessionHasNoErrors();
        $this->reload();
        $this->assertSame(NewTableStorage::MODE_COLUMN, System::storedValue(NewTableStorage::SETTING));
        $this->assertTrue(app(ConversionAvailability::class)->isAvailable());
        $this->assertSame(StorageMode::PHYSICAL, NewTableStorage::defaultMode(), 'a table created now is physical');
        $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertDontSee($off);
        // the existing tables do not change
        $this->assertTrue(TableStorage::fresh(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT))->isJson());
    }

    public function testTheCloseOfTheNoticeForgetsIt(): void
    {
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        // a site updated by an earlier 8.0 build (it got the notice then)
        System::storage_new_table_notice(true);
        $this->reload();
        $this->assertTrue(StorageDefaults::noticePending());

        // the x of the notice of the dashboard (the same as the notice of new features)
        $this->post(admin_url('feature/notices_known'), [], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->reload();
        $this->assertFalse(StorageDefaults::noticePending());
    }

    public function testSqlServerAndOtherDatabasesGetNothing(): void
    {
        foreach (['sqlsrv', 'sqlite', 'pgsql'] as $driver) {
            StorageDefaults::$driverForTest = $driver;
            $this->assertFalse(StorageDefaults::apply(false), $driver);
            $this->assertNothingWritten();
            // not set: the feature is not even offered there (as before 8.0)
            $this->assertFalse(ConversionSwitch::serverEnabled(), $driver);
        }
    }

    public function testTheServerStopsIt(): void
    {
        // a SaaS: EXMENT_STORAGE_CONVERSION_ENABLED=false
        foreach ([false, 'false', '0'] as $value) {
            config(['exment.storage_conversion_enabled' => $value]);
            $this->assertTrue(ConversionSwitch::serverStopped(), var_export($value, true));
            $this->assertFalse(ConversionSwitch::serverEnabled());
            $this->assertFalse(StorageDefaults::apply(false));
            $this->assertNothingWritten();
            $this->assertArrayNotHasKey(ConversionSwitch::FEATURE, Features::definitions(), 'not listed in Feature management');
        }
    }

    public function testItRunsOnceAndKeepsTheChoiceOfTheAdministrator(): void
    {
        $this->assertTrue(StorageDefaults::apply(false));
        // a system administrator chooses JSON and turns the feature off afterwards
        System::storage_new_table_mode(NewTableStorage::MODE_JSON);
        Features::save([ConversionSwitch::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        $this->reload();

        // run again (the migration runs once; the marker keeps it so anyway)
        $this->assertFalse(StorageDefaults::apply(false));
        $this->reload();
        $this->assertSame(NewTableStorage::MODE_JSON, NewTableStorage::configuredMode());
        $this->assertFalse(Features::enabled(ConversionSwitch::FEATURE));
    }

    public function testWhatWasDecidedBeforeIsKept(): void
    {
        // the feature turned off and JSON chosen before the update: not changed
        Features::save([ConversionSwitch::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::storage_new_table_mode(NewTableStorage::MODE_JSON);
        $this->reload();
        StorageDefaults::apply(false);
        $this->reload();
        $this->assertFalse(Features::enabled(ConversionSwitch::FEATURE));
        $this->assertSame(NewTableStorage::MODE_JSON, NewTableStorage::configuredMode());
    }

    public function testTheModeOfEnvWins(): void
    {
        StorageDefaults::apply(false);
        $this->reload();
        config(['exment.storage_new_table_mode' => 'json']);
        $this->assertSame(NewTableStorage::MODE_JSON, NewTableStorage::envMode());
        $this->assertSame(NewTableStorage::MODE_JSON, NewTableStorage::configuredMode(), 'env json over the setting column');
        $this->assertSame(StorageMode::JSON, NewTableStorage::defaultMode());

        System::storage_new_table_mode(NewTableStorage::MODE_JSON);
        $this->reload();
        config(['exment.storage_new_table_mode' => 'column']);
        $this->assertSame(NewTableStorage::MODE_COLUMN, NewTableStorage::configuredMode(), 'env column over the setting json');
    }

    public function testTheFormOfANewTableSaysTheDefaultOfTheSite(): void
    {
        $this->assertSame('JSON', strval(exmtrans('custom_table.storage_mode_json')), 'no "(standard)": it may not be the default');
        StorageDefaults::apply(false);
        $this->reload();
        $physical = strval(exmtrans('custom_table.storage_mode_site_default', ['mode' => exmtrans('custom_table.storage_mode_physical')]));
        $this->assertStringContainsString($physical, NewTableStorage::formHelp());

        System::storage_new_table_mode(NewTableStorage::MODE_JSON);
        $this->reload();
        $json = strval(exmtrans('custom_table.storage_mode_site_default', ['mode' => exmtrans('custom_table.storage_mode_json')]));
        $this->assertStringContainsString($json, NewTableStorage::formHelp());

        config(['exment.storage_new_table_mode' => 'column']);
        $env = strval(exmtrans('custom_table.storage_mode_site_default_env', ['mode' => exmtrans('custom_table.storage_mode_physical')]));
        $this->assertStringContainsString($env, NewTableStorage::formHelp());
    }

    public function testAPluginIsToldApart(): void
    {
        require_once __DIR__ . '/../fixtures/StoragePluginProbe.php';
        $this->assertFalse(NewTableStorage::calledFromPlugin(), 'the core');
        $this->assertTrue(\App\Plugins\ExmentStorageProbe\StoragePluginProbe::calledFromPlugin(), 'a class of a plugin');
        $this->assertNull(NewTableStorage::callingPluginNamespace(), 'the core: no plugin');
        $this->assertSame('ExmentStorageProbe', \App\Plugins\ExmentStorageProbe\StoragePluginProbe::callingPluginNamespace(), 'the plugin is named');
        // the templates in the zip of a plugin: JSON unless its config.json asks
        $this->assertSame(StorageMode::JSON, NewTableStorage::forPluginTemplates(null));
        $this->assertSame(StorageMode::JSON, NewTableStorage::forPluginTemplates('json'));
        $this->assertSame(NewTableStorage::SITE_DEFAULT, NewTableStorage::forPluginTemplates('column'));
        $this->assertSame(NewTableStorage::SITE_DEFAULT, NewTableStorage::forPluginTemplates('site_default'));
        // "storage_column_ready": the plugin writes its tables only through Exment
        $this->assertSame(StorageMode::JSON, NewTableStorage::forPluginConfig([]), 'nothing said: JSON');
        $this->assertSame(StorageMode::JSON, NewTableStorage::forPluginConfig(['storage_column_ready' => false]));
        $this->assertSame(StorageMode::JSON, NewTableStorage::forPluginConfig(['storage_column_ready' => null]), 'a key an update took away');
        $this->assertSame(NewTableStorage::SITE_DEFAULT, NewTableStorage::forPluginConfig(['storage_column_ready' => true]), 'ready: the site');
        $this->assertSame(NewTableStorage::SITE_DEFAULT, NewTableStorage::forPluginConfig(['storage_column_ready' => 'true']));
        $this->assertSame(StorageMode::JSON, NewTableStorage::forPluginConfig(['storage_column_ready' => true, 'storage_mode' => 'json']), 'ready but asks for JSON: JSON');
        $this->assertSame(NewTableStorage::SITE_DEFAULT, NewTableStorage::forPluginConfig(['storage_mode' => 'column']), 'storage_mode column: the site');
    }

    public function testTheSystemSettingsPage(): void
    {
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        StorageDefaults::apply(false);
        $this->reload();

        // no env: a select, saved in the database
        $page = $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $page->assertSee('name="storage_new_table_mode"', false);
        $this->post(admin_url('system'), $this->advancedSystemInput(['storage_new_table_mode' => 'json']))
            ->assertRedirect(admin_url('system') . '?advanced=1')->assertSessionHasNoErrors();
        $this->reload();
        $this->assertSame(NewTableStorage::MODE_JSON, System::storedValue(NewTableStorage::SETTING));

        // .env decides: shown, not a field, and a post does not change what is saved
        config(['exment.storage_new_table_mode' => 'column']);
        $page = $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $page->assertSee('EXMENT_STORAGE_NEW_TABLE_MODE', false);
        $page->assertDontSee('name="storage_new_table_mode"', false);
        $this->post(admin_url('system'), $this->advancedSystemInput(['storage_new_table_mode' => 'column']))
            ->assertRedirect(admin_url('system') . '?advanced=1')->assertSessionHasNoErrors();
        $this->reload();
        $this->assertSame(NewTableStorage::MODE_JSON, System::storedValue(NewTableStorage::SETTING));

        // the feature turned off afterwards: the page says new tables are JSON (not silent), with .env and without
        $off = strval(exmtrans('system.help.storage_new_table_mode_feature_off'));
        $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertDontSee($off);
        Features::save([ConversionSwitch::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        $this->reload();
        $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertSee($off);
        config(['exment.storage_new_table_mode' => null]);
        $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertSee($off);

        // the server stops the typed columns: not on the page
        config(['exment.storage_conversion_enabled' => false, 'exment.storage_new_table_mode' => null]);
        $page = $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $page->assertDontSee('name="storage_new_table_mode"', false);
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    protected function advancedSystemInput(array $changes = []): array
    {
        $input = [];
        foreach (System::get_system_values(['advanced', 'notify']) as $key => $value) {
            $input[$key] = is_bool($value) ? ($value ? '1' : '0') : $value;
        }
        $input['advanced'] = '1';
        $input['filter_search_type'] = $input['filter_search_type'] ?? 'forward';
        return array_merge($input, $changes);
    }
}
