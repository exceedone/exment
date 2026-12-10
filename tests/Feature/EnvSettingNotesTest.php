<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Settings that .env decides (ISS03082): the page says so instead of a field whose value would
 * not be used.
 */
class EnvSettingNotesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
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

    public function testTheLanguageOfTheBrowserSetByEnvIsShownAndKept(): void
    {
        System::locale_from_browser(true);
        config(['exment.locale_from_browser' => '0']);
        $this->assertFalse(UserLocale::browserLanguageFromEnv());

        $page = $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $page->assertSee('EXMENT_LOCALE_FROM_BROWSER', false);
        $page->assertSee(exmtrans('system.locale_from_browser_env', exmtrans('common.no')), false);
        $page->assertDontSee('name="locale_from_browser"', false);

        // the page posts without it: the saved value stays
        $input = $this->advancedSystemInput();
        unset($input['locale_from_browser']);
        $this->post(admin_url('system'), $input)->assertRedirect(admin_url('system') . '?advanced=1')->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertTrue(boolval(System::locale_from_browser()));
    }

    public function testWithoutEnvTheSwitchIsShown(): void
    {
        config(['exment.locale_from_browser' => null]);
        $this->assertNull(UserLocale::browserLanguageFromEnv());
        $page = $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $page->assertSee('name="locale_from_browser"', false);
        $page->assertDontSee('EXMENT_LOCALE_FROM_BROWSER', false);
    }

    public function testTwoStepVerificationOffOnTheServerIsSaid(): void
    {
        config(['exment.login_use_2factor' => false, 'exment.login_2factor_required' => false]);
        $this->get(admin_url('login_setting'))->assertOk()
            ->assertSee(esc_html(exmtrans('2factor.env_off')), false)
            ->assertDontSee('name="login_use_2factor"', false);

        config(['exment.login_use_2factor' => true]);
        $this->get(admin_url('login_setting'))->assertOk()
            ->assertDontSee(esc_html(exmtrans('2factor.env_off')), false);
    }
}
