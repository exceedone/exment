<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Providers\RouteServiceProvider;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ViewErrorBag;

/**
 * The ACS refuses a SAML response that does not pass the short check (SamlResponseCheck) before
 * onelogin/php-saml processes it, and shows the user a general message: the reason is in the log.
 */
class SamlAcsResponseCheckTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const PROVIDER = 'claude-check-saml';

    /** OneLogin refuses settings without an IdP certificate; no signature is verified with it here. */
    private const IDP_CERTIFICATE = "-----BEGIN CERTIFICATE-----\nMIIBszCCAVmgAwIBAgIUQ2xhdWRlQ292ZXJhZ2VUZXN0MAoGCCqGSM49BAMCMBkx\nFzAVBgNVBAMMDmlkcC5leGFtcGxlLmNvbTAeFw0yNjAxMDEwMDAwMDBaFw0zNjAx\n-----END CERTIFICATE-----";

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists('\\Aacotroneo\\Saml2\\Saml2Auth')) {
            $this->markTestSkipped('aacotroneo/laravel-saml2 is not installed.');
        }
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        // the login settings are cached for the request
        System::clearCache();
        parent::tearDown();
    }

    public function testAResponseWithADoctypeIsRefusedWithAGeneralMessage(): void
    {
        $this->assertRefused(
            '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY a "b">]><samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol">&a;</samlp:Response>',
            'doctype'
        );
    }

    public function testAResponseSignedWithHmacIsRefusedWithAGeneralMessage(): void
    {
        $this->assertRefused(
            '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol"><ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:SignedInfo>'
            . '<ds:SignatureMethod Algorithm="http://www.w3.org/2000/09/xmldsig#hmac-sha1"/></ds:SignedInfo></ds:Signature></samlp:Response>',
            'signature_method'
        );
    }

    /**
     * The user sees the general message, not the reason; the reason is logged.
     */
    private function assertRefused(string $xml, string $reason): void
    {
        $this->createSamlSetting();
        $this->mapSsoRoutes();
        $log = Log::spy();

        $response = $this->post(admin_url('saml/login/' . self::PROVIDER . '/acs'), ['SAMLResponse' => base64_encode($xml)]);

        $response->assertRedirect(admin_url('auth/login'))->assertSessionHasErrors('sso_error');
        $this->assertGuest('admin');

        $errors = session('errors');
        $this->assertInstanceOf(ViewErrorBag::class, $errors);
        $shown = implode("\n", $errors->getBag('default')->get('sso_error'));
        $this->assertStringContainsString(exmtrans('login.saml_login_failed'), $shown);
        $this->assertStringNotContainsString($reason, $shown);
        $this->assertStringNotContainsString('refused', $shown);

        $log->shouldHaveReceived('warning')->withArgs(fn ($message) => is_string($message) && str_contains($message, '(' . $reason . ')'));
    }

    private function createSamlSetting(): LoginSetting
    {
        $setting = LoginSetting::create([
            'login_view_name' => 'Claude check saml',
            'login_type' => LoginType::SAML,
            'active_flg' => 1,
            'options' => [
                'saml_name' => self::PROVIDER,
                'saml_idp_entityid' => 'https://idp.example.com/metadata',
                'saml_idp_sso_url' => 'https://idp.example.com/sso',
                'saml_idp_x509' => self::IDP_CERTIFICATE,
                'saml_sp_entityid' => 'https://exment.example.com/' . self::PROVIDER,
                'saml_sp_name_id_format' => 'NAMEID_EMAIL_ADDRESS',
                'mapping_user_column' => 'email',
            ],
        ]);
        System::clearCache();

        return $setting;
    }

    /**
     * RouteServiceProvider registers the SAML login routes at boot only when an active setting
     * exists (the test data has none): register them again as the application does.
     */
    private function mapSsoRoutes(): void
    {
        $map = new \ReflectionMethod(RouteServiceProvider::class, 'mapExmentAnonymousWebRotes');
        $map->invoke(new RouteServiceProvider($this->app));
        $routes = $this->app['router']->getRoutes();
        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
    }
}
