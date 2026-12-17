<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Exceptions\SsoLoginErrorException;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Login\Saml\SamlAuthUser;
use Exceedone\Exment\Services\Login\Saml\SamlUser;
use Exceedone\Exment\Tests\DatabaseTransactions;

/**
 * SAML login checks the e-mail address as the OAuth login does: when the user is found by the
 * e-mail address and the assertion says the address is not confirmed, the login is refused.
 */
class SamlEmailVerifiedTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const PROVIDER = 'email-verified-saml';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    public function testAnAddressTheAssertionSaysIsNotConfirmedIsRefused(): void
    {
        $this->createSamlSetting('email');

        foreach ([
            ['email_verified' => ['false']],
            ['verified_email' => ['0']],
            ['email_verified' => 'false'],
            ['http://example.com/claims/email_verified' => ['false']],
            ['urn:example:email_verified' => ['FALSE']],
        ] as $flag) {
            try {
                SamlUser::with(self::PROVIDER, $this->samlUser($flag), true);
                $this->fail('The login was not refused: ' . json_encode($flag));
            } catch (SsoLoginErrorException $ex) {
                $this->assertSame(exmtrans('login.sso_email_unverified'), $ex->getSsoErrorMessage());
            }
        }
    }

    public function testAConfirmedAddressOrAnAssertionThatDoesNotTellIsTaken(): void
    {
        $this->createSamlSetting('email');

        foreach ([
            ['email_verified' => ['true']],
            ['verified_email' => ['1']],
            [],
        ] as $flag) {
            $user = SamlUser::with(self::PROVIDER, $this->samlUser($flag), true);
            $this->assertSame('user@example.com', $user->login_id);
        }
    }

    public function testTheCheckIsOnlyForTheMatchByEmailAddress(): void
    {
        // the same setting as the OAuth login: another mapping column is not checked
        $this->createSamlSetting('user_code');

        $user = SamlUser::with(self::PROVIDER, $this->samlUser(['email_verified' => ['false']]), true);
        $this->assertSame('user-code-1', $user->login_id);
    }

    /**
     * @param array<string, mixed> $flag
     */
    private function samlUser(array $flag): SamlAuthUser
    {
        $samlUser = $this->createStub(SamlAuthUser::class);
        $samlUser->method('getUserId')->willReturn('user@example.com');
        $samlUser->method('getAttributes')->willReturn(array_merge([
            'email' => ['user@example.com'],
            'user_code' => ['user-code-1'],
            'user_name' => ['User'],
        ], $flag));
        return $samlUser;
    }

    private function createSamlSetting(string $mappingUserColumn): LoginSetting
    {
        $setting = LoginSetting::create([
            'login_view_name' => 'Email verified saml',
            'login_type' => LoginType::SAML,
            'active_flg' => 1,
            'options' => [
                'saml_name' => self::PROVIDER,
                'saml_idp_entityid' => 'https://idp.example.com/metadata',
                'saml_idp_sso_url' => 'https://idp.example.com/sso',
                'saml_sp_entityid' => 'https://exment.example.com/' . self::PROVIDER,
                'saml_sp_name_id_format' => 'NAMEID_EMAIL_ADDRESS',
                'mapping_user_column' => $mappingUserColumn,
                'mapping_column_email' => 'email',
                'mapping_column_user_code' => 'user_code',
                'mapping_column_user_name' => 'user_name',
            ],
        ]);
        System::clearCache();

        return $setting;
    }
}
