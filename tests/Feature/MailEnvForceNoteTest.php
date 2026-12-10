<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * EXMENT_MAIL_SETTING_ENV_FORCE=true (ISS03082): the mail settings say that .env decides the mail
 * server and show what is used; saving the page keeps the values saved before.
 */
class MailEnvForceNoteTest extends FeatureTestBase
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
     * @return array<string, mixed>
     */
    protected function advancedSystemInput(): array
    {
        $input = [];
        foreach (System::get_system_values(['advanced', 'notify']) as $key => $value) {
            $input[$key] = is_bool($value) ? ($value ? '1' : '0') : $value;
        }
        $input['advanced'] = '1';
        $input['filter_search_type'] = $input['filter_search_type'] ?? 'forward';
        return $input;
    }

    public function testTheMailServerOfEnvIsShownAndTheSavedValuesStay(): void
    {
        System::system_mail_host('smtp.saved.example.com');
        config([
            'exment.mail_setting_env_force' => true,
            'mail.mailers.smtp.host' => 'smtp.env.example.com',
            'mail.mailers.smtp.port' => 2525,
        ]);

        $page = $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $page->assertSee(esc_html(exmtrans('system.system_mail_env_force')), false);
        $page->assertSee('smtp.env.example.com', false);
        $page->assertSee('2525', false);
        $page->assertDontSee('name="system_mail_host"', false);

        // the page posts without the fields of the mail server
        $input = $this->advancedSystemInput();
        foreach (array_keys($input) as $key) {
            if (str_starts_with($key, 'system_mail_') && $key !== 'system_mail_body_type') {
                unset($input[$key]);
            }
        }
        $this->post(admin_url('system'), $input)->assertRedirect(admin_url('system') . '?advanced=1')->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame('smtp.saved.example.com', System::system_mail_host());
    }

    public function testWithoutItTheFieldsAreShown(): void
    {
        config(['exment.mail_setting_env_force' => false]);
        $this->get(admin_url('system') . '?advanced=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertSee('name="system_mail_host"', false)
            ->assertDontSee(esc_html(exmtrans('system.system_mail_env_force')), false);
    }
}
