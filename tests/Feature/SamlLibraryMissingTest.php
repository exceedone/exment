<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Login\Saml\SamlAuth;
use Exceedone\Exment\Services\SystemRequire\Security\SamlLibrarySecurity;
use Exceedone\Exment\Tests\DatabaseTransactions;

/**
 * onelogin/php-saml is only suggested by Exment 8.0: a site with a SAML login setting and without
 * the library is told what to install (the error of the login, exment:update, the security check).
 */
class SamlLibraryMissingTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        SamlAuth::$availableForTest = false;
    }

    protected function tearDown(): void
    {
        SamlAuth::$availableForTest = null;
        parent::tearDown();
    }

    protected function addSamlSetting(): void
    {
        LoginSetting::create([
            'login_view_name' => 'saml library test',
            'login_type' => LoginType::SAML,
            'active_flg' => 1,
            'options' => [
                'saml_name' => 'saml-library-test',
                'saml_idp_entityid' => 'https://idp.example/metadata',
                'saml_idp_sso_url' => 'https://idp.example/sso',
                'saml_sp_entityid' => 'https://sp.example/metadata',
            ],
        ]);
        System::clearCache();
    }

    public function testNothingToldWithoutASamlSetting(): void
    {
        \DB::table('login_settings')->where('login_type', LoginType::SAML)->delete();
        System::clearCache();

        $this->assertFalse(SamlAuth::missingForSettings());
        $item = new SamlLibrarySecurity();
        $this->assertSame(SystemRequireResult::OK, $item->checkResult());
        $this->assertNull($item->getFixText());
    }

    public function testToldWithASamlSetting(): void
    {
        $this->addSamlSetting();

        $this->assertTrue(SamlAuth::missingForSettings());
        $item = new SamlLibrarySecurity();
        $this->assertSame(SystemRequireResult::WARNING, $item->checkResult());
        $this->assertSame('composer require -W onelogin/php-saml:^4.6 laravel/socialite:5.30.0', $item->getFixText());
        $this->assertStringContainsString('onelogin/php-saml', strval($item->getMessage()));

        // installed: nothing to tell
        SamlAuth::$availableForTest = true;
        $this->assertFalse(SamlAuth::missingForSettings());
        $this->assertSame(SystemRequireResult::OK, (new SamlLibrarySecurity())->checkResult());
    }

    public function testTheLoginSaysWhatToInstall(): void
    {
        $this->addSamlSetting();

        try {
            LoginSetting::getSamlAuth('saml-library-test');
            $this->fail('no exception');
        } catch (\Exception $e) {
            $this->assertStringContainsString('composer require -W onelogin/php-saml:^4.6 laravel/socialite:5.30.0', $e->getMessage());
        }
    }
}
