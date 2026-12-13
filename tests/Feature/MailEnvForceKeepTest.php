<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * EXMENT_MAIL_SETTING_ENV_FORCE=true: the system settings have no mail server fields, and saving
 * the page keeps the mail server values saved before.
 */
class MailEnvForceKeepTest extends FeatureTestBase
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

    public function testSavingThePageKeepsTheMailServerValues(): void
    {
        System::system_mail_host('smtp.saved.example.com');
        System::system_mail_port(2525);
        config(['exment.mail_setting_env_force' => true]);

        $input = $this->advancedSystemInput();
        foreach (array_keys($input) as $key) {
            if (str_starts_with($key, 'system_mail_') && $key !== 'system_mail_body_type') {
                unset($input[$key]);
            }
        }
        $this->post(admin_url('system'), $input)->assertRedirect(admin_url('system') . '?advanced=1')->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame('smtp.saved.example.com', System::system_mail_host());
        $this->assertEquals(2525, System::system_mail_port());
    }
}
