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
        System::clearCache();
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
        // read again after the post (phpstan takes base() as the same value as above)
        // @phpstan-ignore-next-line method.alreadyNarrowedType
        $this->assertSame(60, ApiRateRaises::base());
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
        // @phpstan-ignore method.alreadyNarrowedType (read again after the post)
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
