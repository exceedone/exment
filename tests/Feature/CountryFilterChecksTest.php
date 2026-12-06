<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\CountryFilter\CountryData;
use Exceedone\Exment\Services\CountryFilter\CountryFilter;
use Exceedone\Exment\Services\CountryFilter\CountryFilterChecks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The daily checks of the access by country (ISS00103, stage 3): each daily run is kept and shown;
 * an address that always passes is followed (once a day), and when it has not been used for
 * UNSEEN_DAYS days the system administrators are asked about it, once. The networks of the
 * inside, there at first, are not followed.
 */
class CountryFilterChecksTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->dir = sys_get_temp_dir() . '/exment-geoip-' . uniqid();
        config(['exment.features_locked' => '', 'exment.country_filter.data_path' => $this->dir, 'exment.country_filter.disabled' => false,
            'exment.country_filter.auto_update' => false]);
        Features::save([CountryFilter::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::country_filter([]);
        System::country_filter_failures(0);
        System::country_filter_checks([]);
        System::country_filter_seen([]);
        System::clearCache();
        Features::reset();
        Cache::flush();
        $this->assertTrue(CountryData::build([implode("\n", [
            '2|apnic|20310101|2|19830613|20310101|+1000',
            'apnic|*|ipv4|*|2|summary',
            'apnic|JP|ipv4|203.0.113.0|256|20100101|allocated|A1',
            'arin|US|ipv4|198.51.100.0|256|20100101|allocated|B1',
        ])]));
    }

    protected function tearDown(): void
    {
        Features::save([CountryFilter::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::country_filter([]);
        System::country_filter_checks([]);
        System::country_filter_seen([]);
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

    protected function bells(): int
    {
        $admin = intval(((array) System::system_admin_users())[0]);
        return NotifyNavbar::withoutGlobalScopes()->where('target_user_id', $admin)->get()
            ->filter(fn ($bell) => strval($bell->notify_subject) === strval(exmtrans('country_filter.unseen_subject')))->count();
    }

    public function testTheDailyRunsAreKept(): void
    {
        $this->on();
        // not taken on this server
        CountryFilter::daily();
        $last = CountryFilterChecks::history()[0];
        $this->assertSame(['skipped', null], [$last['data'], $last['htaccess']]);
        // taken, and it fails
        config(['exment.country_filter.auto_update' => true]);
        Http::fake(['*' => Http::response('', 500)]);
        CountryFilter::daily();
        $this->assertSame('failed', CountryFilterChecks::history()[0]['data']);
        $this->assertSame('skipped', CountryFilterChecks::history()[1]['data'], 'the last first');
        // only the last ones
        for ($i = 0; $i < CountryFilterChecks::KEPT + 5; $i++) {
            CountryFilterChecks::record('same', null);
        }
        $this->assertCount(CountryFilterChecks::KEPT, CountryFilterChecks::history());
    }

    public function testAnAddressThatAlwaysPassesIsFollowed(): void
    {
        $this->on(['ips' => "198.51.100.10\n10.0.0.0/8\n198.51.100.20"]);
        $settings = CountryFilter::settings();
        $this->assertSame(['198.51.100.10', '198.51.100.20'], CountryFilterChecks::ownRules($settings), 'not the networks of the inside');
        // a US address that always passes
        $this->assertTrue(CountryFilter::passes('198.51.100.10', $settings));
        $this->assertTrue(CountryFilter::passes('10.1.2.3', $settings));
        $seen = CountryFilterChecks::seenMap();
        $this->assertSame(Carbon::today()->toDateString(), $seen['198.51.100.10']['last']);
        $this->assertArrayNotHasKey('10.0.0.0/8', $seen);
        $this->assertArrayNotHasKey('198.51.100.20', $seen, 'not used yet');
        // once a day: a second request does not write again
        System::country_filter_seen([]);
        System::clearCache();
        $this->assertTrue(CountryFilter::passes('198.51.100.10', $settings));
        $this->assertSame([], CountryFilterChecks::seenMap());
    }

    public function testAnAddressNotUsedIsAskedAboutOnce(): void
    {
        $this->on(['ips' => "198.51.100.10\n198.51.100.20"]);
        $settings = CountryFilter::settings();
        $start = Carbon::parse('2027-01-01 03:00');
        $this->assertSame([], CountryFilterChecks::checkSeen($settings, $start));
        $this->assertSame('2027-01-01', CountryFilterChecks::seenMap()['198.51.100.20']['first']);
        CountryFilterChecks::seen('198.51.100.10', ['198.51.100.10', '198.51.100.20'], Carbon::parse('2027-02-01'));

        // 60 days after the first day: the one never used is asked about, to the administrators
        $this->assertSame(['198.51.100.20'], CountryFilterChecks::checkSeen($settings, $start->copy()->addDays(CountryFilterChecks::UNSEEN_DAYS)));
        $this->assertSame(1, $this->bells());
        // not every day
        $this->assertSame([], CountryFilterChecks::checkSeen($settings, $start->copy()->addDays(CountryFilterChecks::UNSEEN_DAYS + 1)));
        $this->assertSame(1, $this->bells());
        // again after as many days, with the one not used since 2027-02-01
        $this->assertSame(['198.51.100.10', '198.51.100.20'], CountryFilterChecks::checkSeen($settings, $start->copy()->addDays(2 * CountryFilterChecks::UNSEEN_DAYS)));

        // an address taken away is forgotten
        $this->on(['ips' => '198.51.100.10']);
        CountryFilterChecks::checkSeen(CountryFilter::settings(), $start);
        $this->assertSame(['198.51.100.10'], array_keys(CountryFilterChecks::seenMap()));

        // the filter not turned on: nobody is asked
        $this->on(['on' => false, 'ips' => '198.51.100.30']);
        CountryFilterChecks::checkSeen(CountryFilter::settings(), $start);
        $this->assertSame([], CountryFilterChecks::checkSeen(CountryFilter::settings(), $start->copy()->addDays(365)));
    }

    public function testThePageShowsTheChecks(): void
    {
        $this->be(LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail());
        // the address of the tests (the inside) passes too
        $this->on(['ips' => "198.51.100.10
127.0.0.0/8"]);
        CountryFilterChecks::record('updated', 'written');
        CountryFilterChecks::checkSeen(CountryFilter::settings());
        $this->get(admin_url('country_filter'))->assertOk()
            ->assertSee('id="country-filter-checks"', false)
            ->assertSee('data-check-data="updated"', false)
            ->assertSee(strval(exmtrans('country_filter.checks.htaccess_written')))
            ->assertSee('data-seen-rule="198.51.100.10"', false);
    }
}
