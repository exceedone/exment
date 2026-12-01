<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Lookup\Lookup;
use Exceedone\Exment\Services\Lookup\LookupColumnOptions;
use Exceedone\Exment\Services\Lookup\PostalImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * The searches of the forms (webapi/postal_lookup/*, webapi/corporate_lookup/search) and the page
 * of the settings: not there while the features are off, for the users logged in only, the
 * application ID never in an answer nor on the page. HTTP fakes only (*.invalid).
 */
class LookupEndpointsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];
    protected const HOUJIN = 'https://houjin.example.invalid/4';
    protected const APP_ID = 'APPID-ENDPOINT-0001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Http::preventStrayRequests();
        config([
            'exment.features_locked' => '',
            'exment.lookup.houjin_api_url' => static::HOUJIN,
            'exment.lookup.postal_min_rows' => 1,
        ]);
        $this->setFeatures(false);
        System::lookup_nta_app_id(null);
        System::lookup_postal_source(Lookup::SOURCE_LOCAL);
        System::clearCache();
        Cache::flush();
        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    protected function tearDown(): void
    {
        $this->setFeatures(false);
        System::clearCache();
        parent::tearDown();
    }

    protected function setFeatures(bool $on): void
    {
        System::features([
            Lookup::POSTAL_FEATURE => ['enabled' => $on, 'role_groups' => null],
            Lookup::CORPORATE_FEATURE => ['enabled' => $on, 'role_groups' => null],
            Lookup::INVOICE_FEATURE => ['enabled' => $on, 'role_groups' => null],
        ]);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
    }

    /**
     * @param int|string $id
     */
    protected function loginAs($id): void
    {
        $this->be(LoginUser::findOrFail($id));
        System::clearRequestSession();
    }

    public function testNothingIsThereWhileTheFeaturesAreOff(): void
    {
        $this->get(admin_urls_query('webapi/postal_lookup/code', ['q' => '1000001']), static::AJAX)->assertNotFound();
        $this->get(admin_urls_query('webapi/postal_lookup/address', ['q' => '千代田']), static::AJAX)->assertNotFound();
        $this->get(admin_urls_query('webapi/corporate_lookup/search', ['q' => '国税商事']), static::AJAX)->assertNotFound();
        $this->get(admin_url('lookup_setting'))->assertNotFound();
        Http::assertNothingSent();
    }

    public function testThePostalCodeOfTheDataOnTheServer(): void
    {
        $this->setFeatures(true);
        $this->get(admin_urls_query('webapi/postal_lookup/code', ['q' => '1000001']), static::AJAX)
            ->assertStatus(503)
            ->assertJson(['result' => false, 'message' => exmtrans('lookup.errors.no_data')]);

        (new PostalImporter())->importFiles([exment_package_path('tests/fixtures/lookup/KEN_ALL_SAMPLE.CSV')]);
        System::clearCache();

        $this->get(admin_urls_query('webapi/postal_lookup/code', ['q' => '100-0001']), static::AJAX)
            ->assertOk()
            ->assertJsonPath('result', true)
            ->assertJsonPath('items.0.prefecture', '東京都')
            ->assertJsonPath('items.0.city', '千代田区')
            ->assertJsonPath('items.0.town', '千代田');
        $this->get(admin_urls_query('webapi/postal_lookup/address', ['q' => '千歳市 協和']), static::AJAX)
            ->assertOk()
            ->assertJsonPath('items.0.postal_code', '0660005');
        Http::assertNothingSent();
    }

    public function testTheCompanySearchKeepsTheApplicationIdOnTheServer(): void
    {
        $this->setFeatures(true);
        $this->get(admin_urls_query('webapi/corporate_lookup/search', ['q' => '国税商事']), static::AJAX)
            ->assertStatus(503)
            ->assertJsonPath('result', false);
        Http::assertNothingSent();

        System::lookup_nta_app_id(static::APP_ID);
        System::clearCache();
        Http::fake([static::HOUJIN . '/name*' => Http::response(strval(file_get_contents(exment_package_path('tests/fixtures/lookup/houjin_name.xml'))), 200)]);
        $response = $this->get(admin_urls_query('webapi/corporate_lookup/search', ['q' => '国税商事']), static::AJAX)
            ->assertOk()
            ->assertJsonPath('items.0.number', '2040001999902')
            ->assertJsonPath('items.1.closed', true);
        $this->assertStringNotContainsString(static::APP_ID, strval($response->getContent()));

        // nor on a page of the data
        $page = $this->get(admin_url('lookup_setting'))->assertOk();
        $this->assertStringNotContainsString(static::APP_ID, strval($page->getContent()));
    }

    /**
     * The terms of use of the two Web-APIs of the National Tax Agency (article 6) ask to show where
     * the information comes from: with the companies found, and on the settings page.
     */
    public function testTheSourceOfTheInformationOfTheNationalTaxAgencyIsShown(): void
    {
        $this->assertSame(
            'このサービスは、国税庁法人番号システムWeb-API 機能を利用して取得した情報をもとに作成しているが、サービスの内容は国税庁によって保証されたものではない',
            trans('exment::exment.lookup.notice.corporate', [], 'ja')
        );
        $this->assertSame(
            'このサービスは、適格請求書発行事業者公表システムWeb-API機能を利用して取得した情報をもとに作成しているが、サービスの内容は国税庁によって保証されたものではない',
            trans('exment::exment.lookup.notice.invoice', [], 'ja')
        );

        $corporate = strval(exmtrans('lookup.notice.corporate'));
        $invoice = strval(exmtrans('lookup.notice.invoice'));
        $this->assertStringNotContainsString('lookup.notice', $corporate . $invoice);
        $this->assertSame($corporate, Lookup::scriptConfig()['texts']['corporate_notice']);

        $this->setFeatures(true);
        $page = $this->get(admin_url('lookup_setting'))->assertOk();
        $page->assertSee($corporate)->assertSee($invoice);
    }

    /**
     * The hint of an address not overwritten (address_lookup.js): its texts, in every language.
     */
    public function testTheTextsOfTheHintOfAnAddressKept(): void
    {
        $texts = Lookup::scriptConfig()['texts'];
        foreach (['postal_kept', 'postal_candidate', 'postal_apply'] as $key) {
            $this->assertArrayHasKey($key, $texts);
            $this->assertStringNotContainsString('lookup.script', strval($texts[$key]));
            foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
                $this->assertTrue(\Lang::has('exment::exment.lookup.script.' . $key, $locale, false), $locale . ': ' . $key);
            }
        }
    }

    public function testTheSettingsKeepTheSecretsEncrypted(): void
    {
        $this->setFeatures(true);
        $input = [
            'lookup_postal_source' => Lookup::SOURCE_JAPANPOST_API,
            'lookup_postal_auto_update' => '1',
            'lookup_postal_office' => '0',
            'lookup_japanpost_client_id' => 'client-1',
            'lookup_japanpost_forwarded_for' => '203.0.113.10',
            'lookup_japanpost_secret_key_new' => 'secret-1',
            'lookup_nta_app_id_new' => static::APP_ID,
        ];
        $this->post(admin_url('lookup_setting'), $input)->assertRedirect(admin_url('lookup_setting'))->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame(Lookup::SOURCE_JAPANPOST_API, System::lookup_postal_source());
        $this->assertSame('secret-1', System::lookup_japanpost_secret_key());
        $this->assertSame(static::APP_ID, System::lookup_nta_app_id());
        $stored = strval(DB::table('systems')->where('system_name', 'lookup_nta_app_id')->value('system_value'));
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(static::APP_ID, $stored, 'kept encrypted');

        // shown as set, never the value; an empty box keeps it
        $page = strval($this->get(admin_url('lookup_setting'))->assertOk()->getContent());
        $this->assertStringNotContainsString(static::APP_ID, $page);
        $this->assertStringNotContainsString('secret-1', $page);
        $this->post(admin_url('lookup_setting'), array_merge($input, ['lookup_japanpost_secret_key_new' => '', 'lookup_nta_app_id_new' => '']))->assertRedirect();
        System::clearCache();
        $this->assertSame(static::APP_ID, System::lookup_nta_app_id());
        $this->assertSame('secret-1', System::lookup_japanpost_secret_key());

        // cleared
        $this->post(admin_url('lookup_setting'), array_merge($input, ['lookup_japanpost_secret_key_new' => '', 'lookup_nta_app_id_new' => '', 'lookup_nta_app_id_clear' => '1']))->assertRedirect();
        System::clearCache();
        $this->assertNull(System::lookup_nta_app_id());

        // not an IP address
        $this->post(admin_url('lookup_setting'), array_merge($input, ['lookup_japanpost_forwarded_for' => 'not an ip']))->assertSessionHasErrors('lookup_japanpost_forwarded_for');
    }

    public function testOnlyTheSystemAdministratorsOpenTheSettings(): void
    {
        $this->setFeatures(true);
        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_USER2);
        // "no permission", without the form (as ajax: the page of "no permission" ends the process)
        $response = $this->get(admin_url('lookup_setting'), static::AJAX);
        $this->assertStringNotContainsString('lookup_nta_app_id_new', strval($response->getContent()));
        $this->post(admin_url('lookup_setting'), ['lookup_nta_app_id_new' => 'by-a-user'], static::AJAX);
        System::clearCache();
        $this->assertNull(System::lookup_nta_app_id());
    }

    public function testTheBoxOfAColumnGetsWhatToFill(): void
    {
        $column = new CustomColumn(['column_name' => 'zip', 'column_type' => 'text', 'options' => [
            'postal_lookup' => '1',
            'postal_target_pref' => 'pref',
            'postal_target_city' => 'city',
            'postal_target_town' => 'town" onmouseover="x',
        ]]);
        $off = LookupColumnOptions::fieldAttributes($column);
        $this->assertSame([], $off, 'the feature is off');

        $this->setFeatures(true);
        $attributes = LookupColumnOptions::fieldAttributes($column);
        $this->assertSame(['prefecture' => 'pref', 'city' => 'city'], json_decode($attributes['data-exment-postal'], true), 'a name that is not one of a column is left out');
        $this->assertArrayNotHasKey('data-exment-corporate', $attributes);

        // the company search: only with the application ID
        $column->setOption('corporate_lookup', '1');
        $this->assertArrayNotHasKey('data-exment-corporate', LookupColumnOptions::fieldAttributes($column));
        System::lookup_nta_app_id(static::APP_ID);
        System::clearCache();
        $attributes = LookupColumnOptions::fieldAttributes($column);
        $this->assertArrayHasKey('data-exment-corporate', $attributes);
        $this->assertStringNotContainsString(static::APP_ID, implode(' ', $attributes));
    }
}
