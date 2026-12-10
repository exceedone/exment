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

    /** Switch off: an action of the conversion page is refused and the message names the switch to turn on. */
    public function testConversionPageSaysWhichSwitchIsOff(): void
    {
        if (!TableStorage::installed()) {
            $this->markTestSkipped('the storage columns are not migrated');
        }
        app('auth')->forgetGuards();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);

        $this->post(admin_url("storage_conversion/{$table->id}/provision"))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        $message = strval(session('toastr')->get('message')[0] ?? '');
        $this->assertStringContainsString(exmtrans('storage_conversion.message_unavailable'), $message);
        $this->assertStringContainsString('EXMENT_STORAGE_CONVERSION_ENABLED', $message);
        $this->assertTrue(TableStorage::fresh($table)->isJson());

        $this->turnOn(true, false);
        $this->post(admin_url("storage_conversion/{$table->id}/provision"))->assertRedirect(admin_url('storage_conversion/' . $table->id));
        $message = strval(session('toastr')->get('message')[0] ?? '');
        $this->assertStringContainsString(exmtrans('storage_conversion.missing_feature_switch'), $message);
        $this->assertTrue(TableStorage::fresh($table)->isJson());
    }

    /** The message of the table screen tells what to turn on. */
    public function testUnavailableMessageNamesTheSwitches(): void
    {
        foreach (['ja', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->assertStringContainsString('EXMENT_STORAGE_CONVERSION_ENABLED', exmtrans('custom_table.storage_mode_unavailable'));
            $this->assertStringContainsString('EXMENT_STORAGE_CONVERSION_ENABLED', exmtrans('storage_conversion.missing_server_switch'));
        }
    }
}
