<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\CountryFilter\CountryData;
use Exceedone\Exment\Services\CountryFilter\CountryFilter;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The access by country (ISS00103, stage 1). The data is made here from lines written like the
 * tables of the registries, with the addresses of the documentation (203.0.113.0/24 as JP,
 * 198.51.100.0/24 as US, 2001:db8::/32 as DE): nothing is taken from outside.
 */
class CountryFilterTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->dir = sys_get_temp_dir() . '/exment-geoip-' . uniqid();
        config(['exment.features_locked' => '', 'exment.country_filter.data_path' => $this->dir, 'exment.country_filter.disabled' => false,
            'exment.country_filter.auto_update' => true]);
        Features::save([CountryFilter::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::country_filter([]);
        System::country_filter_failures(0);
        System::clearCache();
        Features::reset();
        Cache::flush();
        $this->assertTrue(CountryData::build([implode("\n", [
            '2|apnic|20310101|3|19830613|20310101|+1000',
            'apnic|*|ipv4|*|2|summary',
            'apnic|JP|ipv4|203.0.113.0|128|20100101|allocated|A1',
            'apnic|JP|ipv4|203.0.113.128|128|20100101|assigned|A1',
            'arin|US|ipv4|198.51.100.0|256|20100101|allocated|B1',
            'ripencc|DE|ipv6|2001:db8::|32|20100101|allocated|C1',
            'apnic||ipv4|192.0.2.0|256||available',
        ])]));
    }

    protected function tearDown(): void
    {
        Features::save([CountryFilter::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::country_filter([]);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function on(array $settings = []): void
    {
        CountryFilter::save($settings + ['on' => true, 'countries' => ['JP'], 'unknown' => false, 'ips' => '', 'scope' => 'all']);
        Cache::flush();
    }

    public function testTheCountriesOfTheAddresses(): void
    {
        $this->assertSame('JP', CountryData::country('203.0.113.7'));
        $this->assertSame('JP', CountryData::country('203.0.113.200'));
        $this->assertSame('US', CountryData::country('198.51.100.9'));
        $this->assertSame('DE', CountryData::country('2001:db8::1'));
        $this->assertSame('DE', CountryData::country('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'));
        $this->assertSame('JP', CountryData::country('::ffff:203.0.113.5'));
        $this->assertNull(CountryData::country('192.0.2.1'));
        $this->assertNull(CountryData::country('2001:db9::1'));
        $this->assertNull(CountryData::country('not an address'));
        // the two ranges of JP next to each other made one
        $meta = CountryData::meta();
        $this->assertSame(2, $meta['v4']);
        $this->assertSame(1, $meta['v6']);
        $this->assertSame(['DE', 'JP', 'US'], $meta['countries']);
    }

    public function testWhoPasses(): void
    {
        $settings = ['on' => true, 'countries' => ['JP'], 'unknown' => false, 'ips' => "198.51.100.200\n", 'scope' => 'all'];
        $this->assertTrue(CountryFilter::passes('203.0.113.7', $settings));
        $this->assertFalse(CountryFilter::passes('198.51.100.9', $settings));
        // always: listed
        $this->assertTrue(CountryFilter::passes('198.51.100.200', $settings));
        // the inside is not let through on its own (anyone could write it where every proxy is trusted)
        $this->assertFalse(CountryFilter::passes('10.1.2.3', $settings));
        $this->assertFalse(CountryFilter::passes('127.0.0.1', $settings));
        // it is only in the addresses that always pass at first, and may be taken away
        $first = CountryFilter::settings();
        $this->assertSame(CountryFilter::DEFAULT_IPS, $first['ips']);
        $this->assertTrue(CountryFilter::passes('10.1.2.3', ['countries' => ['JP'], 'unknown' => false] + $first));
        $this->assertTrue(CountryFilter::passes('::1', ['countries' => ['JP'], 'unknown' => false] + $first));
        // not known
        $this->assertFalse(CountryFilter::passes('192.0.2.1', $settings));
        $this->assertTrue(CountryFilter::passes('192.0.2.1', ['unknown' => true] + $settings));
        // the places
        $this->assertTrue(CountryFilter::covers('login', 'web'));
        $this->assertFalse(CountryFilter::covers('api', 'web'));
        $this->assertTrue(CountryFilter::covers('login', 'login'));
        $this->assertFalse(CountryFilter::covers('web', 'login'));
        $this->assertTrue(CountryFilter::covers('api', 'api'));
    }

    public function testRequestsAreStopped(): void
    {
        $this->on();
        // the login page
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get(admin_url('auth/login'))->assertStatus(403);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get(admin_url('auth/login'))->assertOk();
        $this->assertSame(1, CountryFilter::countToday());
        // X-Forwarded-For from one who is not a proxy trusted is not believed
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->withHeaders(['X-Forwarded-For' => '203.0.113.7'])
            ->get(admin_url('auth/login'))->assertStatus(403);
        // the API: 403 before the token is looked at (401 when let through)
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->getJson(exment_api_urls('api', 'data', 'information'))->assertStatus(403);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson(exment_api_urls('api', 'data', 'information'))->assertStatus(401);
        // the login only: the API is not stopped
        $this->on(['scope' => 'login']);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->getJson(exment_api_urls('api', 'data', 'information'))->assertStatus(401);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get(admin_url('auth/login'))->assertStatus(403);
    }

    public function testEveryProxyTrustedIsNotAWayThrough(): void
    {
        config(['exment.trust_proxy_ips' => '*']);
        try {
            $this->on();
            // an inside address written in X-Forwarded-For: not let through
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->withHeaders(['X-Forwarded-For' => '10.0.0.1'])
                ->get(admin_url('auth/login'))->assertStatus(403);
            // also with the inside networks in the addresses that always pass (as at first): the list is
            // matched against the connection itself
            $this->on(['ips' => CountryFilter::DEFAULT_IPS]);
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->withHeaders(['X-Forwarded-For' => '10.0.0.1'])
                ->get(admin_url('auth/login'))->assertStatus(403);
            // a proxy of the inside that connects: its own address is listed, the country is the one it says
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->withHeaders(['X-Forwarded-For' => '198.51.100.9'])
                ->get(admin_url('auth/login'))->assertOk();
            // the page says the filter cannot be relied on
            $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
            System::clearRequestSession();
            $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'X-Forwarded-For' => '203.0.113.7'])
                ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
                ->get(admin_url('country_filter'))->assertOk()->assertSee('data-trusts-every-proxy="1"', false);
        } finally {
            config(['exment.trust_proxy_ips' => null]);
        }
        // seen as an inside address (behind a proxy not trusted): told
        $this->on(['ips' => '10.0.0.0/8']);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->get(admin_url('country_filter'))->assertOk()->assertSee('data-inside="1"', false)->assertDontSee('data-trusts-every-proxy', false);
    }

    public function testTheTablesAreCheckedByTheirSums(): void
    {
        $table = "apnic|VN|ipv4|203.0.113.0|256|20100101|allocated
";
        /** @var bool $right changed below, read by the fake */
        $right = false;
        Http::fake(function ($request) use ($table, &$right) {
            if (!str_ends_with($request->url(), '.md5')) {
                return Http::response($table, 200);
            }
            // as the registries write it: "MD5 (file) = sum" or "sum  file"
            return Http::response($right ? md5($table) . '  delegated-latest' : 'MD5 (x) = ' . str_repeat('0', 32), 200);
        });
        // a sum that does not match: the last data stays
        $this->assertFalse(CountryData::update());
        $this->assertSame('JP', CountryData::country('203.0.113.7'));
        // the sums of the registries: taken
        $right = true;
        $this->assertTrue(CountryData::update());
        $this->assertSame('VN', CountryData::country('203.0.113.7'));
    }

    public function testTheDataIsMadeWithLittleMemory(): void
    {
        // about as many lines as the registries give (the real data: 143,737 IPv4 and 69,505 IPv6 ranges)
        $lines = function (): \Generator {
            yield '2|apnic|20310101|3|19830613|20310101|+1000';
            for ($i = 0; $i < 250000; $i++) {
                $cc = ['JP', 'US', 'VN', 'DE'][$i % 4];
                yield 'apnic|' . $cc . '|ipv4|' . long2ip(16777216 + $i * 256) . '|256|20100101|allocated|X';
            }
            for ($i = 0; $i < 100000; $i++) {
                yield 'ripencc|' . ['JP', 'US'][$i % 2] . '|ipv6|2001:' . dechex(intdiv($i, 65536) + 1) . ':' . dechex($i % 65536) . '::|48|20100101|allocated|Y';
            }
        };
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $this->assertTrue(CountryData::buildFromLines($lines()));
        $used = memory_get_peak_usage() - $base;
        // well under the 128 MB of a usual PHP (it took 257 MB)
        $this->assertLessThan(64 * 1024 * 1024, $used, 'peak ' . round($used / 1048576) . ' MB');
        $this->assertSame('VN', CountryData::country(strval(long2ip(16777216 + 2 * 256 + 9))));
        $this->assertSame(250000, CountryData::meta()['v4']);
    }

    public function testAFailureIsCountedBeforeItIsTried(): void
    {
        // while the tables are taken, the failure is counted already: a run stopped by PHP itself
        // (the memory, the time) is a failure too
        $during = null;
        Http::fake(function () use (&$during) {
            $during ??= intval(System::country_filter_failures());
            return Http::response('', 500);
        });
        System::country_filter_failures(1);
        $this->assertFalse(CountryFilter::update());
        $this->assertSame(2, $during);
        // three runs that could not say it (stopped): the next run tells the administrators first
        System::country_filter_failures(CountryFilter::FAILURES_TOLD);
        System::country_filter_told(false);
        $this->assertFalse(CountryFilter::update());
        $admin = intval(((array)System::system_admin_users())[0]);
        $bells = NotifyNavbar::withoutGlobalScopes()->where('target_user_id', $admin)->get()
            ->filter(fn ($bell) => strval($bell->notify_subject) === strval(exmtrans('country_filter.failed_subject')));
        $this->assertCount(1, $bells);
        $this->assertTrue((bool)System::country_filter_told());
    }

    public function testNothingIsStoppedWithoutDataOrWhenTurnedOff(): void
    {
        $this->on();
        $this->assertTrue(CountryFilter::active());
        // the server's way back
        config(['exment.country_filter.disabled' => true]);
        $this->assertFalse(CountryFilter::active());
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get(admin_url('auth/login'))->assertOk();
        config(['exment.country_filter.disabled' => false]);
        // the command
        $command = $this->artisan('exment:country-filter', ['--disable' => true]);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
        $command->assertExitCode(0)->run();
        System::clearCache();
        $this->assertFalse(CountryFilter::settings()['on']);
        $this->assertFalse(CountryFilter::active());
        // no data: nobody is shut out
        $this->on();
        @unlink(CountryData::file());
        $this->assertFalse(CountryFilter::active());
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get(admin_url('auth/login'))->assertOk();
        // the feature off
        $this->assertTrue(CountryData::build(["apnic|JP|ipv4|203.0.113.0|256|20100101|allocated"]));
        Features::save([CountryFilter::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        $this->assertFalse(CountryFilter::active());
    }

    public function testOneCannotShutOneselfOutWithoutSayingSo(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $post = ['on' => '1', 'countries' => ['JP'], 'scope' => 'all', 'ips' => ''];
        // from US: refused
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->post(admin_url('country_filter'), $post)->assertRedirect();
        System::clearCache();
        $this->assertFalse(CountryFilter::settings()['on']);
        // the address listed: saved
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->post(admin_url('country_filter'), ['ips' => '198.51.100.0/24'] + $post)->assertRedirect();
        System::clearCache();
        $this->assertTrue(CountryFilter::settings()['on']);
        // said in so many words: saved
        CountryFilter::save(['on' => false]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->post(admin_url('country_filter'), ['confirm_self' => '1'] + $post)->assertRedirect();
        System::clearCache();
        $this->assertTrue(CountryFilter::settings()['on']);
        $this->assertSame(['JP'], CountryFilter::settings()['countries']);
        // a wrong address is not saved
        CountryFilter::save(['ips' => '']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post(admin_url('country_filter'), ['ips' => 'not-an-ip'] + $post)->assertRedirect();
        System::clearCache();
        $this->assertSame('', CountryFilter::settings()['ips']);
        // the page, for the administrators
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get(admin_url('country_filter'))->assertOk()->assertSee('data-mine="JP"', false);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        System::clearRequestSession();
        $this->assertNotSame(200, $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get(admin_url('country_filter'))->getStatusCode());
    }

    public function testDataNotTakenLeavesTheLastAndIsToldAfterThreeDays(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        $before = CountryData::meta()['made_at'];
        for ($i = 1; $i <= CountryFilter::FAILURES_TOLD; $i++) {
            $this->assertFalse(CountryFilter::update());
        }
        $this->assertSame($before, CountryData::meta()['made_at']);
        $this->assertSame('JP', CountryData::country('203.0.113.7'));
        $this->assertSame(CountryFilter::FAILURES_TOLD, intval(System::country_filter_failures()));
        $admin = intval(((array)System::system_admin_users())[0]);
        $this->assertTrue(NotifyNavbar::withoutGlobalScopes()->where('target_user_id', $admin)->get()
            ->contains(fn ($bell) => strval($bell->notify_subject) === strval(exmtrans('country_filter.failed_subject'))));
        // a table too small is not used either (outside the tests: fewer than MIN_V4_RANGES)
        $this->assertGreaterThan(1000, CountryData::MIN_V4_RANGES);
        // not taken here (a SaaS takes it on the host), nor when the server may not go out
        $failures = intval(System::country_filter_failures());
        config(['exment.country_filter.auto_update' => false]);
        $this->assertFalse(CountryFilter::update());
        config(['exment.country_filter.auto_update' => true]);
        $outside = System::outside_api();
        System::outside_api(false);
        System::clearCache();
        $this->assertFalse(CountryFilter::update());
        System::outside_api($outside);
        System::clearCache();
        $this->assertSame($failures, intval(System::country_filter_failures()));
    }

    /**
     * The countries are shown by their names in the language of the page, as "日本（JP）", also
     * when PHP has no intl (the names kept in resources/lang/{locale}/countries.php); a code with
     * no name is shown as it is.
     */
    public function testTheCountriesAreShownByTheirNames(): void
    {
        $before = app()->getLocale();
        try {
            app()->setLocale('ja');
            $this->assertSame('日本', CountryFilter::name('JP', false));
            $this->assertSame('日本（JP）', CountryFilter::label('jp', false));
            $this->assertSame('ロシア（RU）', CountryFilter::label('RU', false));
            $this->assertSame('QQ', CountryFilter::label('QQ', false));
            if (class_exists(\Locale::class)) {
                $this->assertSame('日本（JP）', CountryFilter::label('JP'));
            }
            app()->setLocale('en');
            $this->assertSame('Japan (JP)', CountryFilter::label('JP', false));
            // sorted by the names; the codes kept as the keys
            $this->assertSame(['DE' => 'Germany (DE)', 'JP' => 'Japan (JP)', 'QQ' => 'QQ', 'US' => 'United States (US)'],
                CountryFilter::labels(['US', 'jp', 'DE', 'QQ', 'US'], false));
            app()->setLocale('vi');
            $this->assertSame('Nhật Bản (JP)', CountryFilter::label('JP', false));
        } finally {
            app()->setLocale($before);
        }
    }

    /**
     * The page: the countries by name to search (select2), "Japan only" and "remove all"; what is
     * saved are the codes.
     */
    public function testThePickerShowsNamesAndSavesCodes(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get(admin_url('country_filter'))->assertOk();
        // in the language the page was made in
        foreach (['JP', 'US', 'DE'] as $code) {
            $this->assertNotSame($code, CountryFilter::name($code));
            $response->assertSee('<option value="' . $code . '"', false)->assertSee('>' . e(CountryFilter::label($code)) . '</option>', false);
        }
        $response->assertSee('data-countries-only="JP"', false)->assertSee('data-countries-clear="1"', false)
            ->assertSee('data-placeholder="' . e(exmtrans('country_filter.fields.countries_placeholder')) . '"', false)
            ->assertSee(e(exmtrans('country_filter.fields.countries_only', ['name' => CountryFilter::name('JP')])), false)
            ->assertDontSee('JP (JP)', false);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post(admin_url('country_filter'), [
            'on' => '1', 'countries' => ['jp', 'DE'], 'scope' => 'all', 'ips' => '',
        ])->assertRedirect();
        System::clearCache();
        $this->assertTrue(CountryFilter::settings()['on']);
        $this->assertSame(['JP', 'DE'], CountryFilter::settings()['countries']);
        // chosen again on the page
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get(admin_url('country_filter'))->assertOk()
            ->assertSee('<option value="DE"  selected >', false)->assertDontSee('<option value="US"  selected >', false);
    }

    /**
     * No data of the ranges yet: all the countries known by name can be chosen (and saved as
     * codes), with a note near the field; with the data, the countries of the data.
     */
    public function testAllCountriesCanBeChosenBeforeTheData(): void
    {
        $known = CountryFilter::knownCodes();
        $this->assertGreaterThanOrEqual(249, count($known));
        foreach (['JP', 'RU', 'BR', 'US'] as $code) {
            $this->assertContains($code, $known);
        }

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        // with the data: its countries only, no note
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get(admin_url('country_filter'))->assertOk()
            ->assertSee('<option value="DE"', false)->assertDontSee('<option value="RU"', false)->assertDontSee('data-countries-no-data', false);

        // without it
        $empty = $this->dir . '-empty';
        config(['exment.country_filter.data_path' => $empty]);
        Cache::flush();
        try {
            $this->assertFalse(CountryData::exists());
            $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get(admin_url('country_filter'))->assertOk();
            foreach (['RU', 'BR', 'JP'] as $code) {
                $response->assertSee('<option value="' . $code . '"', false)->assertSee('>' . e(CountryFilter::label($code)) . '</option>', false);
            }
            $response->assertSee('data-countries-no-data="1"', false)
                ->assertSee(e(exmtrans('country_filter.fields.countries_no_data', ['button' => exmtrans('country_filter.update_now')])), false);
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post(admin_url('country_filter'), [
                'on' => '1', 'countries' => ['ru', 'BR'], 'scope' => 'all', 'ips' => '',
            ])->assertRedirect();
            System::clearCache();
            $this->assertSame(['RU', 'BR'], CountryFilter::settings()['countries']);
        } finally {
            foreach (glob($empty . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($empty);
        }
    }

    /**
     * The time the data was made is kept with its offset and shown in the time zone of the site,
     * whatever time zone the job that made it ran in.
     */
    public function testTheTimeOfTheDataIsShownInTheTimeZoneOfTheSite(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d([+-]\d\d:\d\d|Z)$/', strval(CountryData::meta()['made_at']));
        $before = config('app.timezone');
        try {
            config(['app.timezone' => 'Asia/Tokyo']);
            $this->assertSame('2026-12-14 11:40:47', CountryData::madeAtText('2026-12-14T02:40:47+00:00'));
            $this->assertSame('2026-12-14 11:40:47', CountryData::madeAtText('2026-12-14T11:40:47+09:00'));
            // kept before without an offset: read in the time zone of the site
            $this->assertSame('2026-12-14 11:40:47', CountryData::madeAtText('2026-12-14 11:40:47'));
            config(['app.timezone' => 'UTC']);
            $this->assertSame('2026-12-14 02:40:47', CountryData::madeAtText('2026-12-14T11:40:47+09:00'));
            $this->assertNull(CountryData::madeAtText(null));
            $this->assertSame('not a time', CountryData::madeAtText('not a time'));
        } finally {
            config(['app.timezone' => $before]);
        }

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $made = strval(CountryData::meta()['made_at']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get(admin_url('country_filter'))->assertOk()
            ->assertSee('data-made-at="' . $made . '">' . CountryData::madeAtText($made) . ' (', false);
    }
}
