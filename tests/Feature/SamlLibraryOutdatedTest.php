<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Login\Saml\SamlAuth;
use Exceedone\Exment\Services\Login\Saml\SamlLibrary;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The login settings tell the administrator when the SAML libraries are old (onelogin/php-saml
 * lower than 4.6.0, or robrichards/xmlseclibs lower than 4.0.2), with the
 * command to update them. The SAML login keeps working.
 */
class SamlLibraryOutdatedTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        SamlAuth::$availableForTest = true;
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        SamlAuth::$availableForTest = null;
        SamlLibrary::$versionsForTest = null;
        parent::tearDown();
    }

    public function testPhpSaml3WithLaravelSaml2IsTold(): void
    {
        SamlLibrary::$versionsForTest = [
            SamlLibrary::PACKAGE => '3.11.1',
            SamlLibrary::XMLSECLIBS => '3.1.5',
            SamlLibrary::LARAVEL_SAML2 => '2.1.0',
        ];

        $html = $this->openCreate();
        $this->assertStringContainsString(SamlLibrary::outdatedMessage(), $html);
        $this->assertStringContainsString('composer remove --no-update aacotroneo/laravel-saml2 &amp;&amp; composer require -W onelogin/php-saml:^4.6 laravel/socialite:5.30.0', $html);
    }

    public function testAnOldPhpSamlIsTold(): void
    {
        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '3.8.0', SamlLibrary::XMLSECLIBS => '3.1.1'];

        $html = $this->openCreate();
        $this->assertStringContainsString(SamlLibrary::outdatedMessage(), $html);
        $this->assertStringContainsString('<code>composer require -W onelogin/php-saml:^4.6 laravel/socialite:5.30.0</code>', $html);
    }

    public function testAPhpSaml4BelowTheMinimumIsTold(): void
    {
        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '4.3.0', SamlLibrary::XMLSECLIBS => '3.1.3'];

        $html = $this->openCreate();
        $this->assertStringContainsString(SamlLibrary::outdatedMessage(), $html);
        $this->assertStringContainsString('<code>composer require -W onelogin/php-saml:^4.6 laravel/socialite:5.30.0</code>', $html);
    }

    public function testPhpSaml4IsNotTold(): void
    {
        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '4.6.0', SamlLibrary::XMLSECLIBS => '4.0.2'];

        $html = $this->openCreate();
        // the SAML part of the form is there, without the warning
        $this->assertStringContainsString('saml_idp_entityid', $html);
        $this->assertStringNotContainsString('composer require -W', $html);
    }

    private function openCreate(): string
    {
        System::clearRequestSession();
        $response = $this->get(admin_url('login_setting/create'), ['X-Requested-With' => 'XMLHttpRequest']);
        $response->assertOk();

        return (string) $response->getContent();
    }
}
