<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\ApiRateRaises;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The API rate limit per minute on the page of the system settings: .env
 * (EXMENT_API_MAX_RATE_LIMIT) first, then the page, then 60; a SaaS can hide it, and its
 * ceiling caps the value of the page.
 */
class ApiRateLimitSettingTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config([
            'exment.api_max_rate_limit' => null,
            'exment.api_max_rate_limit_setting' => true,
            'exment.api_max_rate_limit_ceiling' => null,
        ]);
        System::api_max_rate_limit(null);
        System::api_max_rate_limit_write(null);
        System::clearCache();
    }

    public function testTheWholeSiteHasALimitOnASaas(): void
    {
        $this->setSiteEnv(null);
        try {
            // on premises: no limit of the whole site (as before)
            $this->assertNull(ApiRateRaises::siteLimit());
            $limits = \Illuminate\Support\Facades\RateLimiter::limiter('api')(\Illuminate\Http\Request::create('/admin/api/data/test', 'GET'));
            $this->assertFalse(is_array($limits), 'one limit: the user\'s');

            // a SaaS (a ceiling is set): 600 per minute for the whole site
            config(['exment.api_max_rate_limit_ceiling' => 300]);
            $this->assertSame(ApiRateRaises::DEFAULT_SITE_LIMIT_SAAS, ApiRateRaises::siteLimit());
            $limits = \Illuminate\Support\Facades\RateLimiter::limiter('api')(\Illuminate\Http\Request::create('/admin/api/data/test', 'GET'));
            $this->assertIsArray($limits);
            $this->assertSame(600, $limits[0]->maxAttempts);
            $this->assertStringStartsWith('api-site:', strval($limits[0]->key));
            $this->assertSame(60, $limits[1]->maxAttempts, 'the user\'s own limit is still there');

            // .env sets it; 0 turns it off; a config value is over .env
            $this->setSiteEnv('900');
            $this->assertSame(900, ApiRateRaises::siteLimit());
            $this->setSiteEnv('0');
            $this->assertNull(ApiRateRaises::siteLimit());
            config(['exment.api_site_rate_limit' => 1200]);
            $this->assertSame(1200, ApiRateRaises::siteLimit());

            // on premises with .env: a limit of the site too
            config(['exment.api_site_rate_limit' => null, 'exment.api_max_rate_limit_ceiling' => null]);
            $this->setSiteEnv('500');
            $this->assertSame(500, ApiRateRaises::siteLimit());
        } finally {
            $this->setSiteEnv(null);
            config(['exment.api_site_rate_limit' => null, 'exment.api_max_rate_limit_ceiling' => null]);
        }
    }

    private function setSiteEnv(?string $value): void
    {
        if (is_null($value)) {
            putenv('EXMENT_API_SITE_LIMIT');
            unset($_ENV['EXMENT_API_SITE_LIMIT'], $_SERVER['EXMENT_API_SITE_LIMIT']);
            return;
        }
        putenv('EXMENT_API_SITE_LIMIT=' . $value);
        $_ENV['EXMENT_API_SITE_LIMIT'] = $value;
        $_SERVER['EXMENT_API_SITE_LIMIT'] = $value;
    }

    public function testAWriteLimitIsCountedApart(): void
    {
        $get = \Illuminate\Http\Request::create('/admin/api/data/test', 'GET');
        $post = \Illuminate\Http\Request::create('/admin/api/data/test', 'POST');
        $this->assertFalse(ApiRateRaises::writes($get));
        $this->assertTrue(ApiRateRaises::writes($post));
        $this->assertTrue(ApiRateRaises::writes(\Illuminate\Http\Request::create('/x', 'DELETE')));

        // not set: one count for reads and writes, as before
        System::api_max_rate_limit(300);
        System::clearCache();
        $this->assertNull(ApiRateRaises::writeBase());
        $this->assertSame([300, ''], ApiRateRaises::baseFor($post));

        // set: the writes have their own limit and their own count; the reads stay
        System::api_max_rate_limit_write(30);
        System::clearCache();
        $this->assertSame([30, ':write'], ApiRateRaises::baseFor($post));
        $this->assertSame([300, ''], ApiRateRaises::baseFor($get));

        // the limiter of the API: the limit and the key of a write
        $limits = \Illuminate\Support\Facades\RateLimiter::limiter('api')($post);
        $limit = is_array($limits) ? $limits[0] : $limits;
        $this->assertSame(30, $limit->maxAttempts);
        $this->assertStringEndsWith(':write', strval($limit->key));
        $limits = \Illuminate\Support\Facades\RateLimiter::limiter('api')($get);
        $limit = is_array($limits) ? $limits[0] : $limits;
        $this->assertSame(300, $limit->maxAttempts);
        $this->assertStringEndsNotWith(':write', strval($limit->key));

        // the ceiling of a SaaS caps it; .env decides both (as before)
        config(['exment.api_max_rate_limit_ceiling' => 20]);
        $this->assertSame([20, ':write'], ApiRateRaises::baseFor($post));
        config(['exment.api_max_rate_limit_ceiling' => null, 'exment.api_max_rate_limit' => 1000]);
        $this->assertNull(ApiRateRaises::writeBase());
        $this->assertSame([1000, ''], ApiRateRaises::baseFor($post));
    }

    public function testTheLimitIsEnvThenThePageThenSixty(): void
    {
        $this->assertSame(60, ApiRateRaises::base(), 'nothing set: 60 (as before)');

        System::api_max_rate_limit(500);
        System::clearCache();
        $this->assertSame(500, ApiRateRaises::base(), 'the page');

        config(['exment.api_max_rate_limit' => 1000]);
        $this->assertSame(1000, ApiRateRaises::base(), '.env wins over the page (sites set up before keep theirs)');

        config(['exment.api_max_rate_limit' => '']);
        $this->assertSame(500, ApiRateRaises::base(), 'an empty .env value is not set');
    }

    public function testASaasHidesItAndItsCeilingCapsIt(): void
    {
        System::api_max_rate_limit(500);
        System::clearCache();

        config(['exment.api_max_rate_limit_ceiling' => 200]);
        $this->assertSame(200, ApiRateRaises::base(), 'the ceiling caps the page');

        config(['exment.api_max_rate_limit_setting' => false]);
        $this->assertSame(60, ApiRateRaises::base(), 'turned off: the page is not used');
    }

    public function testThePageShowsAndSavesIt(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);

        $this->get(admin_url('system'))->assertOk()->assertSee('name="api_max_rate_limit"', false);

        $this->post(admin_url('system'), $this->basicSystemInput(['api_max_rate_limit' => '300']))
            ->assertRedirect(admin_url('system'))->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame(300, intval(System::api_max_rate_limit()));
        $this->assertSame(300, ApiRateRaises::base());

        // not a number, or over the ceiling: refused, the value stays
        $this->post(admin_url('system'), $this->basicSystemInput(['api_max_rate_limit' => 'abc']))
            ->assertSessionHasErrors('api_max_rate_limit');
        config(['exment.api_max_rate_limit_ceiling' => 100]);
        $this->post(admin_url('system'), $this->basicSystemInput(['api_max_rate_limit' => '101']))
            ->assertSessionHasErrors('api_max_rate_limit');
        System::clearCache();
        $this->assertSame(300, intval(System::api_max_rate_limit()));

        // 0 (what the number field shows when nothing is set): the default, not refused
        config(['exment.api_max_rate_limit_ceiling' => null]);
        $this->post(admin_url('system'), $this->basicSystemInput(['api_max_rate_limit' => '0']))
            ->assertRedirect(admin_url('system'))->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertNull(System::api_max_rate_limit());
        $this->assertSame(60, ApiRateRaises::base());
        System::api_max_rate_limit(300);
        System::clearCache();

        // empty: back to the default
        config(['exment.api_max_rate_limit_ceiling' => null]);
        $this->post(admin_url('system'), $this->basicSystemInput(['api_max_rate_limit' => '']))
            ->assertRedirect(admin_url('system'))->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame(60, ApiRateRaises::base());

        // the limit of the writes: shown, saved, checked as the other; empty is "counted together"
        $this->get(admin_url('system'))->assertOk()->assertSee('name="api_max_rate_limit_write"', false);
        $this->post(admin_url('system'), $this->basicSystemInput(['api_max_rate_limit_write' => '20']))
            ->assertRedirect(admin_url('system'))->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame(20, ApiRateRaises::writeBase());
        $this->post(admin_url('system'), $this->basicSystemInput(['api_max_rate_limit_write' => '-1']))
            ->assertSessionHasErrors('api_max_rate_limit_write');
        $this->post(admin_url('system'), $this->basicSystemInput(['api_max_rate_limit_write' => '']))
            ->assertRedirect(admin_url('system'))->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertNull(ApiRateRaises::writeBase());
    }

    public function testWithEnvOrTurnedOffThePageDoesNotChangeIt(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        System::api_max_rate_limit(400);
        System::clearCache();

        // .env decides: shown as text, a posted value is not saved
        config(['exment.api_max_rate_limit' => 1000]);
        $this->get(admin_url('system'))->assertOk()
            ->assertDontSee('name="api_max_rate_limit"', false)
            ->assertSee(exmtrans('system.api_max_rate_limit_env', 1000));
        $this->post(admin_url('system'), $this->basicSystemInput(['api_max_rate_limit' => '5']))->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame(400, intval(System::api_max_rate_limit()));

        // turned off (a SaaS): not on the page, not saved
        config(['exment.api_max_rate_limit' => null, 'exment.api_max_rate_limit_setting' => false]);
        $this->get(admin_url('system'))->assertOk()->assertDontSee('name="api_max_rate_limit"', false);
        $this->post(admin_url('system'), $this->basicSystemInput(['api_max_rate_limit' => '5']))->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame(400, intval(System::api_max_rate_limit()));
    }

    /**
     * The values of the basic page of the system settings, with changes.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function basicSystemInput(array $changes): array
    {
        $input = [];
        foreach (System::get_system_values(['initialize']) as $key => $value) {
            if (in_array($key, ['site_logo', 'site_logo_mini', 'site_favicon'], true)) {
                continue;
            }
            $input[$key] = is_bool($value) ? ($value ? '1' : '0') : $value;
        }
        // required on the page
        $input['system_admin_users'] = array_map('strval', (array) System::system_admin_users());

        return array_merge($input, $changes);
    }
}
