<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Providers\RouteServiceProvider;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\SamlTestKeys;
use Exceedone\Exment\Tests\TestDefine;

/**
 * admin/saml/logout (AuthSamlController::sls, the SAML single logout) exists only while a SAML
 * login setting is active, so the test creates one and maps the anonymous web routes again, as the
 * application does at boot. The IdP comes to it with the HTTP-Redirect binding (GET) or the
 * HTTP-POST binding.
 */
class SamlLogoutTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const IDP = 'https://idp.example/metadata';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();

        LoginSetting::create([
            'login_view_name' => 'saml logout test',
            'login_type' => LoginType::SAML,
            'active_flg' => 1,
            'options' => [
                'saml_name' => 'saml-logout-test',
                'saml_idp_entityid' => static::IDP,
                'saml_idp_sso_url' => 'https://idp.example/sso',
                'saml_idp_ssout_url' => 'https://idp.example/slo',
                // the certificate of the IdP (onelogin asks for one), kept encrypted as the form saves it
                'saml_idp_x509' => encrypt(SamlTestKeys::keyAndCert('idp')[1]),
                'saml_sp_entityid' => 'https://sp.example/metadata',
                'saml_sp_name_id_format' => 'NAMEID_PERSISTENT',
            ],
        ]);
        // the boot-time read of the login settings is cached for the request
        System::clearCache();

        $map = new \ReflectionMethod(RouteServiceProvider::class, 'mapExmentAnonymousWebRotes');
        $map->invoke(new RouteServiceProvider($this->app));
        $routes = $this->app['router']->getRoutes();
        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
    }

    public function testTheLogoutEndsTheSessionAndOpensTheLoginPage(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $this->get(admin_url('saml/logout'))->assertRedirect(admin_url('auth/login'));

        $this->assertGuest('admin');
    }

    /**
     * The LogoutResponse of the IdP, as the HTTP-POST binding sends it (base64, not deflated).
     */
    protected function postedResponse(string $inResponseTo, string $status = 'Success'): string
    {
        return base64_encode('<samlp:LogoutResponse xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            . ' ID="_' . bin2hex(random_bytes(16)) . '" Version="2.0" IssueInstant="' . gmdate('Y-m-d\TH:i:s\Z') . '" InResponseTo="' . $inResponseTo . '">'
            . '<saml:Issuer>' . static::IDP . '</saml:Issuer>'
            . '<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:' . $status . '"/></samlp:Status>'
            . '</samlp:LogoutResponse>');
    }

    /**
     * Sign out of Exment as a user of the SAML login setting: the browser is sent to the IdP.
     *
     * @return string the ID of the LogoutRequest
     */
    protected function logoutAtTheIdp(): string
    {
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user->login_type = LoginType::SAML;
        $user->login_provider = 'saml-logout-test';
        $this->be($user);

        $response = $this->get(admin_url('auth/logout'));
        $response->assertStatus(302);
        $location = (string)$response->headers->get('Location');
        $this->assertStringStartsWith('https://idp.example/slo?', $location);
        $this->assertGuest('admin');

        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(admin_url('saml/logout'), $query['RelayState'] ?? null);
        $document = new \DOMDocument();
        $document->loadXML((string)gzinflate((string)base64_decode(is_string($query['SAMLRequest'] ?? null) ? $query['SAMLRequest'] : '')));
        $requestId = $document->documentElement->getAttribute('ID');
        $this->assertNotSame('', $requestId);
        return $requestId;
    }

    public function testThePostOfTheIdpIsAccepted(): void
    {
        // (GET only before: 405)
        $this->post(admin_url('saml/logout'))->assertRedirect(admin_url('auth/login'))->assertSessionHasNoErrors();
    }

    public function testThePostedLogoutResponseOfTheIdpEndsTheLogout(): void
    {
        if (!class_exists(\OneLogin\Saml2\Auth::class)) {
            $this->markTestSkipped('onelogin/php-saml is not installed.');
        }
        $requestId = $this->logoutAtTheIdp();

        $this->post(admin_url('saml/logout'), ['SAMLResponse' => $this->postedResponse($requestId), 'RelayState' => admin_url('saml/logout')])
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHasNoErrors();

        // the same answer again is not one to a request that waits
        $this->post(admin_url('saml/logout'), ['SAMLResponse' => $this->postedResponse($requestId)])
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHasErrors('sso_error');
    }

    public function testAPostedLogoutResponseThatIsNotValidIsNotTakenAsALogoutAtTheIdp(): void
    {
        if (!class_exists(\OneLogin\Saml2\Auth::class)) {
            $this->markTestSkipped('onelogin/php-saml is not installed.');
        }

        // the logout failed at the IdP
        $requestId = $this->logoutAtTheIdp();
        $this->post(admin_url('saml/logout'), ['SAMLResponse' => $this->postedResponse($requestId, 'Requester')])
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHasErrors('sso_error');

        // not the answer to a request of this site
        $this->post(admin_url('saml/logout'), ['SAMLResponse' => $this->postedResponse('ONELOGIN_' . bin2hex(random_bytes(16)))])
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHasErrors('sso_error');

        // not a message
        $this->post(admin_url('saml/logout'), ['SAMLResponse' => 'not a message'])
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHasErrors('sso_error');
        $this->get(admin_url('saml/logout') . '?SAMLResponse=not-a-message')
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHasErrors('sso_error');

        $this->assertGuest('admin');
    }

    public function testAPostedLogoutRequestOfTheIdpIsAnswered(): void
    {
        if (!class_exists(\OneLogin\Saml2\Auth::class)) {
            $this->markTestSkipped('onelogin/php-saml is not installed.');
        }
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $request = fn (string $issuer) => base64_encode('<samlp:LogoutRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            . ' ID="_' . bin2hex(random_bytes(16)) . '" Version="2.0" IssueInstant="' . gmdate('Y-m-d\TH:i:s\Z') . '">'
            . '<saml:Issuer>' . $issuer . '</saml:Issuer>'
            . '<saml:NameID Format="urn:oasis:names:tc:SAML:2.0:nameid-format:persistent">alice</saml:NameID>'
            . '</samlp:LogoutRequest>');

        $response = $this->post(admin_url('saml/logout'), ['SAMLRequest' => $request(static::IDP)]);
        $response->assertStatus(302);
        $this->assertStringStartsWith('https://idp.example/slo?SAMLResponse=', (string)$response->headers->get('Location'));
        $this->assertGuest('admin');

        // an IdP no login setting has
        $this->post(admin_url('saml/logout'), ['SAMLRequest' => $request('https://other.example/metadata')])
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHasErrors('sso_error');
    }
}
