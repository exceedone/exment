<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\ConversionSwitch;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\PhysicalTableInitializer;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\UnavailableConversion;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The switches of the typed columns (ConversionSwitch): the server (EXMENT_STORAGE_CONVERSION_ENABLED)
 * and the feature in Feature management. Both are off by default; while one is off the conversion and
 * the creation with typed columns are refused, with a message that says which switch to turn on.
 * Nothing here runs DDL: it runs on every database.
 */
class StorageConversionSwitchTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // EXMENT_TEST_FORCE_PHYSICAL_ONLY makes every table physical only and the conversion available: this file tests
        // the switches of the conversion (off by default)
        if (\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('every table is physical only (EXMENT_TEST_FORCE_PHYSICAL_ONLY)');
        }
        $this->initAllTest();
        // a test host may bind execution (IsolatedConversionExecutionProvider): these tests are about the real binding
        $this->app->forgetInstance(ConversionAvailability::class);
        config(['exment.storage_conversion_enabled' => false]);
        Features::reset();
    }

    protected function tearDown(): void
    {
        Features::reset();
        parent::tearDown();
    }

    private function turnOn(bool $server, bool $feature): void
    {
        config(['exment.storage_conversion_enabled' => $server]);
        Features::reset();
        if ($server) {
            Features::save([ConversionSwitch::FEATURE => ['enabled' => $feature, 'role_groups' => null]]);
            Features::reset();
        }
        System::clearRequestSession();
    }

    public function testOffByDefault(): void
    {
        $this->assertFalse(boolval(config('exment.storage_conversion_enabled')));
        $availability = app(ConversionAvailability::class);
        $this->assertInstanceOf(UnavailableConversion::class, $availability);
        $this->assertFalse($availability->isAvailable());
        $this->assertSame([ConversionSwitch::MISSING_SERVER], $availability->missing(), 'only the switch: nothing of the development is shown');
        // the feature is not listed while the server does not allow it
        $this->assertArrayNotHasKey(ConversionSwitch::FEATURE, Features::definitions());
        $this->assertFalse(app(PhysicalTableInitializer::class)->isOffered());
    }

    public function testServerOnFeatureOff(): void
    {
        $this->turnOn(true, false);
        $this->assertArrayHasKey(ConversionSwitch::FEATURE, Features::definitions());
        // a new feature is off until a system administrator turns it on
        $this->assertFalse(Features::enabled(ConversionSwitch::FEATURE));
        $availability = app(ConversionAvailability::class);
        $this->assertFalse($availability->isAvailable());
        $this->assertSame([ConversionSwitch::MISSING_FEATURE], $availability->missing());
    }

    public function testFeatureOnWithoutServerStaysOff(): void
    {
        $this->turnOn(true, true);
        // the server switch is turned off again: the setting of the site is kept, but nothing is offered
        config(['exment.storage_conversion_enabled' => false]);
        Features::reset();
        $this->assertFalse(app(ConversionAvailability::class)->isAvailable());
        $this->assertSame(ConversionSwitch::MISSING_SERVER, app(ConversionAvailability::class)->missing()[0]);
    }

    public function testBothOnMakesConversionAvailable(): void
    {
        $this->turnOn(true, true);
        $availability = app(ConversionAvailability::class);
        $this->assertInstanceOf(EnabledConversion::class, $availability);
        $this->assertTrue($availability->isAvailable());
        $this->assertSame([], $availability->missing());
        $this->assertSame(TableStorage::installed(), app(PhysicalTableInitializer::class)->isOffered());
    }

    /** Switch off: creating a table with typed columns is refused before anything is changed. */
    public function testInitializeIsRefusedWhileOff(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        try {
            app(PhysicalTableInitializer::class)->initialize($table);
            $this->fail('initialize must be refused while the switch is off');
        } catch (StorageConversionException $ex) {
            $this->assertStringContainsString('not available', $ex->getMessage());
        }
        $this->assertTrue(TableStorage::fresh($table)->isJson());
    }

    /**
     * The site as one that never used the conversion (rolled back with the test): no history, every table JSON.
     * A test before (DDL commits) may have left a converted table or a history.
     */
    private function neverUsed(): void
    {
        \DB::table('custom_table_storage_transitions')->delete();
        \DB::table('custom_table_storage_runs')->delete();
        \DB::table('custom_tables')->update(['storage_state' => 'json', 'storage_mode' => 'json']);
    }

    /** Something of the conversion in the history of the site (rolled back with the test). */
    private function usedOnce(int $tableId): void
    {
        \DB::table('custom_table_storage_transitions')->insert(['custom_table_id' => $tableId, 'from_state' => 'json', 'to_state' => 'json', 'from_generation' => 0, 'to_generation' => 0, 'created_at' => now()]);
    }

    /**
     * Off by default, also by the address: on a site that never used the conversion, its page and its actions
     * answer 404 (as a feature that is off) and say which switch is off; with both switches on the page opens.
     */
    public function testThePageIsBlockedWhileOffOnASiteThatNeverUsedIt(): void
    {
        if (!TableStorage::installed()) {
            $this->markTestSkipped('the storage columns are not migrated');
        }
        app('auth')->forgetGuards();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $this->neverUsed();
        $this->assertFalse(ConversionSwitch::pageReachable(app(ConversionAvailability::class)));

        foreach ([admin_url('storage_conversion'), admin_url('storage_conversion/' . $table->id)] as $url) {
            $this->get($url)->assertStatus(404)
                ->assertHeader(Features::DENIED_HEADER, ConversionSwitch::FEATURE)
                ->assertSee(exmtrans('storage_conversion.missing_server_switch'))
                ->assertDontSee('EXMENT_STORAGE_CONVERSION_ENABLED');
        }
        foreach (['provision', 'initialize', 'rollback', 'retry'] as $action) {
            $this->post(admin_url("storage_conversion/{$table->id}/$action"))->assertStatus(404);
        }
        $this->assertTrue(TableStorage::fresh($table)->isJson());
        $this->assertSame(0, \DB::table('custom_table_storage_transitions')->count());

        // the server allows it, the feature is off: still 404, with the way to Feature management
        $this->turnOn(true, false);
        $this->get(admin_url('storage_conversion'))->assertStatus(404)
            ->assertSee(exmtrans('storage_conversion.missing_feature_switch'))
            ->assertSee(admin_url('feature'), false);

        // both on: the page opens
        $this->turnOn(true, true);
        $this->assertTrue(ConversionSwitch::pageReachable(app(ConversionAvailability::class)));
        $this->get(admin_url('storage_conversion'))->assertStatus(200);
    }

    /**
     * Switch off on a site that used the conversion: the page stays (the steps back to JSON), an action forward is
     * refused and the message names the switch to turn on.
     */
    public function testConversionPageSaysWhichSwitchIsOff(): void
    {
        if (!TableStorage::installed()) {
            $this->markTestSkipped('the storage columns are not migrated');
        }
        app('auth')->forgetGuards();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $this->usedOnce((int)$table->id);
        $this->assertTrue(ConversionSwitch::pageReachable(app(ConversionAvailability::class)));

        $this->post(admin_url("storage_conversion/{$table->id}/provision"))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        $message = strval(session('toastr')->get('message')[0] ?? '');
        $this->assertStringContainsString(exmtrans('storage_conversion.message_unavailable'), $message);
        $this->assertStringContainsString(exmtrans('storage_conversion.missing_server_switch'), $message);
        $this->assertStringNotContainsString('EXMENT_STORAGE_CONVERSION_ENABLED', $message);
        $this->assertTrue(TableStorage::fresh($table)->isJson());

        $this->turnOn(true, false);
        $this->post(admin_url("storage_conversion/{$table->id}/provision"))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        $message = strval(session('toastr')->get('message')[0] ?? '');
        $this->assertStringContainsString(exmtrans('storage_conversion.missing_feature_switch'), $message);
        $this->assertTrue(TableStorage::fresh($table)->isJson());
    }

    /**
     * The menu of the conversion (storage_conversion, in "Admin Setting") is the menu of the feature: Feature
     * management shows "show" for it (not "no menu"), and the menu is hidden while the feature is off.
     */
    public function testFeatureManagementShowsTheMenuOfTheConversion(): void
    {
        $this->turnOn(true, false);
        $this->assertSame(['storage_conversion'], Features::menusOf(Features::definitions()[ConversionSwitch::FEATURE]));
        $this->assertSame(ConversionSwitch::FEATURE, Features::forSystemMenu('storage_conversion'));
        $this->assertTrue(Features::hidesSystemMenu('storage_conversion'), 'off: its menu is hidden');

        app('auth')->forgetGuards();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $page = strval($this->get(admin_url('feature'))->assertOk()->getContent());
        $this->assertStringContainsString('<input type="checkbox" name="features[' . ConversionSwitch::FEATURE . '][menu]"', $page);
        $this->assertStringNotContainsString('<input type="hidden" name="features[' . ConversionSwitch::FEATURE . '][menu]"', $page);

        $this->turnOn(true, true);
        $this->assertFalse(Features::hidesSystemMenu('storage_conversion'), 'on: its menu is shown');
    }

    /**
     * The messages say which switch is off, in every language: the feature off -> turn it on in Feature management
     * (Admin Setting > Feature management); the server stopped (EXMENT_STORAGE_CONVERSION_ENABLED=false, a SaaS) ->
     * the server administrator stopped it, with nothing to set in the .env (a tenant cannot).
     */
    public function testUnavailableMessageNamesTheSwitches(): void
    {
        $locale = app()->getLocale();
        try {
            foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $lang) {
                app()->setLocale($lang);
                foreach (['custom_table.storage_mode_unavailable', 'tuning.advice.conversion_off'] as $key) {
                    // the server stopped it
                    $this->turnOn(false, false);
                    $this->assertTrue(ConversionSwitch::serverStopped());
                    $this->assertSame(strval(exmtrans('storage_conversion.missing_server_switch')), ConversionSwitch::unavailableReason(), $lang);
                    $message = ConversionSwitch::unavailableMessage($key);
                    $this->assertStringContainsString(ConversionSwitch::unavailableReason(), $message, "$lang $key");
                    $this->assertStringNotContainsString('EXMENT_STORAGE_CONVERSION_ENABLED', $message, "$lang $key");
                    $this->assertStringNotContainsString('.env', $message, "$lang $key");
                    $this->assertStringNotContainsString(':reason', $message, "$lang $key");

                    // the server allows it, the feature is off: the way to Feature management
                    $this->turnOn(true, false);
                    $this->assertSame(strval(exmtrans('storage_conversion.missing_feature_switch')), ConversionSwitch::unavailableReason(), $lang);
                    $message = ConversionSwitch::unavailableMessage($key);
                    $this->assertStringContainsString(strval(exmtrans('menu.system_definitions.feature')), $message, "$lang $key");
                    // the group of the menu: "Admin: Settings" on a new 8.0 site, "Admin Setting" on a site from before
                    $this->assertStringContainsString(strval(exmtrans('menu.admin_groups.settings')), $message, "$lang $key");
                    $this->assertStringContainsString(strval(exmtrans('menu.system_definitions.admin')), $message, "$lang $key");
                    $this->assertStringNotContainsString('EXMENT_STORAGE_CONVERSION_ENABLED', $message, "$lang $key");
                    $this->assertStringNotContainsString('.env', $message, "$lang $key");

                    // both on: nothing to tell
                    $this->turnOn(true, true);
                    $this->assertSame('', ConversionSwitch::unavailableReason());
                }
                $this->assertStringNotContainsString('EXMENT_STORAGE_CONVERSION_ENABLED', strval(exmtrans('feature.features.storage_conversion_help')), $lang);
            }
        } finally {
            app()->setLocale($locale);
        }
    }
}
