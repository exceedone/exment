<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Exceptions\SsoLoginErrorException;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Providers\RouteServiceProvider;
use Exceedone\Exment\Services\Login\Saml\SamlAuth;
use Exceedone\Exment\Services\Login\Saml\SamlLibrary;
use Exceedone\Exment\Services\Login\Saml\SamlService;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A site whose composer.json keeps onelogin/php-saml 3 (aacotroneo/laravel-saml2 or
 * onelogin/php-saml ^3.11): "composer update" brings the new Exment, and the SAML login is
 * stopped until the library is updated. The versions installed are fakes
 * (SamlLibrary::$versionsForTest); onelogin/php-saml itself is the one of the test site.
 */
class SamlOldLibraryTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const PROVIDER = 'claude-old-saml';

    private const OLD = [
        SamlLibrary::PACKAGE => '3.11.1',
        SamlLibrary::XMLSECLIBS => '3.1.5',
        SamlLibrary::LARAVEL_SAML2 => '2.1.0',
    ];

    private const NEW = [
        SamlLibrary::PACKAGE => '4.6.0',
        SamlLibrary::XMLSECLIBS => '4.0.2',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(\OneLogin\Saml2\Auth::class)) {
            $this->markTestSkipped('onelogin/php-saml is not installed.');
        }
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        SamlLibrary::$versionsForTest = null;
        System::clearCache();
        parent::tearDown();
    }

    /** A certificate of the IdP (PEM). */
    private static function cert(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = $key !== false ? openssl_csr_new(['commonName' => 'idp'], $key, ['digest_alg' => 'sha256']) : false;
        $x509 = $key !== false && $csr instanceof \OpenSSLCertificateSigningRequest ? openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']) : false;
        if ($x509 === false || !openssl_x509_export($x509, $cert)) {
            throw new \RuntimeException('The certificate of the test could not be made: ' . openssl_error_string());
        }
        return $cert;
    }

    private function createSamlSetting(): LoginSetting
    {
        $setting = LoginSetting::create([
            'login_view_name' => 'Claude old saml',
            'login_type' => LoginType::SAML,
            'active_flg' => 1,
            'options' => [
                'saml_name' => self::PROVIDER,
                'saml_idp_entityid' => 'https://idp.example.com/metadata',
                'saml_idp_sso_url' => 'https://idp.example.com/sso',
                'saml_idp_ssout_url' => 'https://idp.example.com/slo',
                'saml_idp_x509' => self::cert(),
                'saml_sp_entityid' => 'https://exment.example.com/claude-old-saml',
                'saml_sp_name_id_format' => 'NAMEID_EMAIL_ADDRESS',
                'mapping_user_column' => 'email',
            ],
        ]);
        System::clearCache();

        // the SAML routes are registered at boot only when a setting exists
        $map = new \ReflectionMethod(RouteServiceProvider::class, 'mapExmentAnonymousWebRotes');
        $map->invoke(new RouteServiceProvider($this->app));
        $routes = $this->app['router']->getRoutes();
        $routes->refreshNameLookups();
        $routes->refreshActionLookups();

        return $setting;
    }

    public function testTheSamlLoginIsStoppedWithOnePhpSaml3(): void
    {
        $setting = $this->createSamlSetting();
        SamlLibrary::$versionsForTest = self::OLD;

        try {
            LoginSetting::getSamlAuth($setting);
            $this->fail('the SAML login with onelogin/php-saml 3 is not stopped');
        } catch (SsoLoginErrorException $ex) {
            // the user: a general message; the log: the versions and the command
            $this->assertSame(strval(exmtrans('login.message.saml_library_stopped')), $ex->getSsoErrorMessage());
            $this->assertTrue($ex->hasAdminError());
            $this->assertStringContainsString('3.11.1', $ex->getSsoAdminErrorMessage());
            $this->assertStringContainsString('php artisan exment:upgrade --force', $ex->getSsoAdminErrorMessage());
            $this->assertStringContainsString(\Exceedone\Exment\Services\Update\UpgradeHint::FALLBACK, $ex->getSsoAdminErrorMessage());
        }

        // by its name too (the routes of the login, the logout)
        $this->expectException(SsoLoginErrorException::class);
        LoginSetting::getSamlAuth(self::PROVIDER);
    }

    public function testTheSamlLoginIsStoppedWithAnOldXmlseclibs(): void
    {
        $setting = $this->createSamlSetting();
        SamlLibrary::$versionsForTest = [SamlLibrary::PACKAGE => '4.6.0', SamlLibrary::XMLSECLIBS => '4.0.1'];

        $this->expectException(SsoLoginErrorException::class);
        LoginSetting::getSamlAuth($setting);
    }

    public function testTheSamlLoginWorksWithPhpSaml46(): void
    {
        $setting = $this->createSamlSetting();
        SamlLibrary::$versionsForTest = self::NEW;

        $this->assertInstanceOf(SamlAuth::class, LoginSetting::getSamlAuth($setting));
    }

    public function testTheResponseOfTheIdpIsNotProcessed(): void
    {
        $setting = $this->createSamlSetting();
        SamlLibrary::$versionsForTest = self::OLD;

        $result = SamlService::loginCallback(request(), $setting);
        $this->assertNotTrue($result[0]);
        $this->assertNull($result[3]);
    }

    public function testTheLoginButtonGoesBackWithAMessage(): void
    {
        $this->createSamlSetting();
        SamlLibrary::$versionsForTest = self::OLD;

        $this->get(route('exment.saml_login', ['provider' => self::PROVIDER]))
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHasErrors(['sso_error' => strval(exmtrans('login.message.saml_library_stopped'))]);
    }

    public function testTheLoginPageTellsTheAdministratorsHowToFixIt(): void
    {
        $this->createSamlSetting();
        SamlLibrary::$versionsForTest = self::OLD;
        $admin = esc_html(strval(exmtrans('login.message.saml_library_stopped_admin')));

        $this->get(route('exment.saml_login', ['provider' => self::PROVIDER]));
        $content = (string) $this->get(admin_url('auth/login'))->assertOk()->getContent();
        $this->assertStringContainsString(esc_html(strval(exmtrans('login.message.saml_library_stopped'))), $content);
        $this->assertStringContainsString($admin, $content);
        $this->assertStringContainsString('php artisan exment:upgrade --force', $content);

        // another error of a login: not shown
        $content = (string) $this->withSession(['errors' => (new \Illuminate\Support\ViewErrorBag())->put('default', new \Illuminate\Support\MessageBag(['sso_error' => 'another error']))])
            ->get(admin_url('auth/login'))->assertOk()->getContent();
        $this->assertStringContainsString('another error', $content);
        $this->assertStringNotContainsString($admin, $content);
    }

    public function testTheMetadataIsNotGiven(): void
    {
        $this->createSamlSetting();
        SamlLibrary::$versionsForTest = self::OLD;

        $this->get(route('exment.saml_login', ['provider' => self::PROVIDER]) . '/metadata')->assertStatus(503);

        SamlLibrary::$versionsForTest = self::NEW;
        $this->get(route('exment.saml_login', ['provider' => self::PROVIDER]) . '/metadata')->assertOk();
    }

    public function testTheDashboardTellsTheSystemAdministrators(): void
    {
        $this->createSamlSetting();
        SamlLibrary::$versionsForTest = self::OLD;
        $title = esc_html(strval(exmtrans('login.message.saml_library_stopped_title')));

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $content = (string) $this->get(admin_url(''))->assertOk()->getContent();
        $this->assertStringContainsString($title, $content);
        // php artisan exment:upgrade; the same with composer, folded
        $this->assertStringContainsString('<code>php artisan exment:upgrade --force</code>', $content);
        $this->assertStringContainsString(esc_html(\Exceedone\Exment\Services\Update\UpgradeHint::FALLBACK), $content);

        // the others: nothing
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $content = (string) $this->get(admin_url(''))->assertOk()->getContent();
        $this->assertStringNotContainsString($title, $content);
    }

    public function testNothingIsToldWithoutASamlSettingOrWithPhpSaml46(): void
    {
        $title = esc_html(strval(exmtrans('login.message.saml_library_stopped_title')));
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        // the old library, but no SAML login setting: nothing to do
        SamlLibrary::$versionsForTest = self::OLD;
        $this->assertFalse(SamlLibrary::stoppedForSettings());
        $content = (string) $this->get(admin_url(''))->assertOk()->getContent();
        $this->assertStringNotContainsString($title, $content);

        $this->createSamlSetting();
        $this->assertTrue(SamlLibrary::stoppedForSettings());
        SamlLibrary::$versionsForTest = self::NEW;
        $this->assertFalse(SamlLibrary::stoppedForSettings());
        $content = (string) $this->get(admin_url(''))->assertOk()->getContent();
        $this->assertStringNotContainsString($title, $content);
    }
}
