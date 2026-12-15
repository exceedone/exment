<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Meili\MeiliConnection;
use Exceedone\Exment\Services\Meili\MeiliStatus;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\Bus;

/**
 * Meilisearch Cloud on the settings page (ISS03032): the address is https unless it is this
 * server or the local network, the API key is never sent to the page (a new one replaces it, an
 * empty field keeps it), and the index gets a name of this site only. Meilisearch itself is not
 * run, and the SDK is not needed (MeiliStatus::$probe, MeiliConnection::$resolver).
 */
class MeiliCloudSettingTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['meilisearch.host' => 'http://127.0.0.1:7799', 'meilisearch.index' => 'exment_test']);
        System::clearRequestSession();
        System::clearCache();
        MeiliStatus::$probe = fn () => [false, new \RuntimeException('down')];
        // the names of the tests: a name on the internet, and one of a company network
        MeiliConnection::$resolver = fn (string $host) => match ($host) {
            'search.intra.example.com' => ['10.1.2.3'],
            'ms-0123abcd.meilisearch.io' => ['52.10.20.30'],
            default => [],
        };
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        MeiliStatus::$probe = null;
        MeiliConnection::$resolver = null;
        parent::tearDown();
    }

    /**
     * The fields of the page, as the browser sends them.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function form(array $overrides = []): array
    {
        return array_merge([
            'meili_host' => '',
            'meili_key_new' => '',
            'meili_key_clear' => '0',
            'meili_index' => 'exment_test',
            'meili_global_search' => '0',
            'meili_realtime_sync' => '0',
            'meili_file_text' => '0',
            'meili_batch_size' => '1000',
            'queue_by_cron' => '0',
            'meili_repair_enabled' => '0',
            'meili_repair_at' => '03:00',
            'meili_filter_mode' => 'override',
        ], $overrides);
    }

    protected function savedRaw(string $name): ?string
    {
        $value = \DB::table('systems')->where('system_name', $name)->value('system_value');
        return is_null($value) ? null : strval($value);
    }

    public function testTheAddresses(): void
    {
        // https: always (Meilisearch Cloud)
        $this->assertTrue(MeiliConnection::addressAllowed('https://ms-0123abcd.meilisearch.io'));
        // http: this server, the local network, a service of docker compose
        foreach (['http://127.0.0.1:7700', 'http://localhost:7700', 'http://[::1]:7700', 'http://192.168.10.5:7700', 'http://10.0.0.8:7700',
            'http://meilisearch:7700', 'http://meili.local:7700', 'http://search.intra.example.com:7700'] as $url) {
            $this->assertTrue(MeiliConnection::addressAllowed($url), $url);
        }
        // http over the internet, a name not found, not a web address
        foreach (['http://ms-0123abcd.meilisearch.io', 'http://52.10.20.30:7700', 'http://unknown.example.org', 'ftp://127.0.0.1', 'meilisearch', ''] as $url) {
            $this->assertFalse(MeiliConnection::addressAllowed($url), $url);
        }
    }

    public function testTheNameOfTheIndex(): void
    {
        $name = MeiliConnection::siteIndexName();
        $this->assertMatchesRegularExpression('/\Aexment_[0-9a-f]{12}\z/', $name);
        $this->assertSame($name, MeiliConnection::siteIndexName());
        $this->assertStringNotContainsString(strval(config('app.key')), $name);

        // empty: the name of this site
        $this->assertSame($name, MeiliConnection::indexToSave('', '', ''));
        // the default name going to Meilisearch Cloud: the name of this site
        $this->assertSame($name, MeiliConnection::indexToSave('exment_global', 'https://ms-0123abcd.meilisearch.io', ''));
        // kept: a name of its own, the same address, a server on this machine
        $this->assertSame('my_index', MeiliConnection::indexToSave('my_index', 'https://ms-0123abcd.meilisearch.io', ''));
        $this->assertSame('exment_global', MeiliConnection::indexToSave('exment_global', 'https://ms-0123abcd.meilisearch.io', 'https://ms-0123abcd.meilisearch.io'));
        $this->assertSame('exment_global', MeiliConnection::indexToSave('exment_global', 'http://127.0.0.1:7700', ''));
    }

    public function testTheKeyIsNeverShown(): void
    {
        System::meili_key('cloud-key-0123456789abcdef');
        System::clearCache();
        $this->assertNotSame('cloud-key-0123456789abcdef', $this->savedRaw('meili_key'));

        $this->get(admin_url('meili_setting'))->assertOk()
            ->assertDontSee('cloud-key-0123456789abcdef')
            ->assertSee('name="meili_key_new"', false)
            ->assertDontSee('name="meili_key"', false)
            ->assertSee(exmtrans('system.system_teams_workflow_set'))
            ->assertSee(MeiliConnection::siteIndexName());
    }

    public function testTheKeyIsReplacedKeptOrRemoved(): void
    {
        Bus::fake();
        System::meili_key('old-key');
        System::clearCache();

        // an empty field keeps the key
        $this->post(admin_url('meili_setting'), $this->form())->assertRedirect(admin_url('meili_setting'));
        System::clearCache();
        $this->assertSame('old-key', System::meili_key());

        // a new one replaces it, encrypted
        $this->post(admin_url('meili_setting'), $this->form(['meili_key_new' => 'new-key-for-cloud']))->assertRedirect(admin_url('meili_setting'));
        System::clearCache();
        $this->assertSame('new-key-for-cloud', System::meili_key());
        $this->assertNotSame('new-key-for-cloud', $this->savedRaw('meili_key'));

        // removed
        $this->post(admin_url('meili_setting'), $this->form(['meili_key_clear' => '1']))->assertRedirect(admin_url('meili_setting'));
        System::clearCache();
        $this->assertNull($this->savedRaw('meili_key'));
    }

    public function testMeilisearchCloudIsPasted(): void
    {
        Bus::fake();
        \DB::table('systems')->where('system_name', 'meili_host')->delete();
        System::clearCache();

        // http over the internet: refused, nothing saved
        $this->post(admin_url('meili_setting'), $this->form(['meili_host' => 'http://ms-0123abcd.meilisearch.io', 'meili_key_new' => 'cloud-key']))
            ->assertSessionHasErrors('meili_host');
        System::clearCache();
        $this->assertSame('', MeiliStatus::siteHost());
        $this->assertNotSame('cloud-key', System::meili_key());

        // https: the address, the key, and the index of this site in place of the default name
        $this->post(admin_url('meili_setting'), $this->form(['meili_host' => 'https://ms-0123abcd.meilisearch.io', 'meili_key_new' => 'cloud-key', 'meili_index' => 'exment_global']))
            ->assertRedirect(admin_url('meili_setting'));
        System::clearCache();
        $this->assertSame('https://ms-0123abcd.meilisearch.io', MeiliStatus::siteHost());
        $this->assertSame('cloud-key', System::meili_key());
        $this->assertSame(MeiliConnection::siteIndexName(), System::meili_index());

        // saved again as it is: kept, even with a name of its own
        $this->post(admin_url('meili_setting'), $this->form(['meili_host' => 'https://ms-0123abcd.meilisearch.io', 'meili_index' => 'my_index']))
            ->assertRedirect(admin_url('meili_setting'));
        System::clearCache();
        $this->assertSame('my_index', System::meili_index());
        $this->assertSame('cloud-key', System::meili_key());
    }

    /** A new server has no index yet: Meilisearch says "index_not_found", so the key was right. */
    public function testANewServerWithoutTheIndex(): void
    {
        if (!class_exists(\Meilisearch\Exceptions\ApiException::class) || !class_exists(\GuzzleHttp\Psr7\Response::class)) {
            $this->markTestSkipped('meilisearch/meilisearch-php is not installed');
        }
        $notFound = new \Meilisearch\Exceptions\ApiException(new \GuzzleHttp\Psr7\Response(404), ['message' => 'Index `exment_test` not found.', 'code' => 'index_not_found', 'type' => 'invalid_request']);
        $this->assertTrue(MeiliStatus::isIndexNotFound($notFound));
        $wrongKey = new \Meilisearch\Exceptions\ApiException(new \GuzzleHttp\Psr7\Response(403), ['message' => 'The provided API key is invalid.', 'code' => 'invalid_api_key', 'type' => 'auth']);
        $this->assertFalse(MeiliStatus::isIndexNotFound($wrongKey));
        $this->assertFalse(MeiliStatus::isIndexNotFound(new \RuntimeException('down')));
    }

    public function testOnlyTheSystemAdministrators(): void
    {
        Bus::fake();
        System::meili_key('old-key');
        System::clearCache();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->post(admin_url('meili_setting'), $this->form(['meili_key_new' => 'stolen']), ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();
        System::clearCache();
        $this->assertSame('old-key', System::meili_key());
    }
}
