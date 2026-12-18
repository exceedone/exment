<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Providers\RouteServiceProvider;
use Exceedone\Exment\Services\Login\Saml\SamlAuth;
use Exceedone\Exment\Tests\DatabaseTransactions;
use OneLogin\Saml2\Utils;

/**
 * The SAML login on the onelogin/php-saml installed (4.6 or later with robrichards/xmlseclibs 4; the
 * composer.json of Exment does not take older ones): the settings of a login setting are taken, and a
 * response signed by the IdP is accepted; a changed one, or one signed by another key or not signed,
 * is not, and the same response is accepted once. From 7.3.10 (the same SamlAuth).
 */
class SamlSignedResponseTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const PROVIDER = 'claude-signed-saml';
    private const IDP = 'https://idp.example.com/metadata';
    private const SP = 'https://exment.example.com/claude-signed-saml';

    /** @var array<string, array{0: string, 1: string}> */
    private static $keys = [];

    /** @var array<string, mixed> */
    private $post = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(\OneLogin\Saml2\Auth::class)) {
            $this->markTestSkipped('onelogin/php-saml is not installed.');
        }
        $this->initAllTest();
        $this->post = $_POST;
    }

    protected function tearDown(): void
    {
        $_POST = $this->post;
        // the login settings are cached for the request
        System::clearCache();
        parent::tearDown();
    }

    /**
     * A private key and its certificate (PEM), made once for a name.
     *
     * @return array{0: string, 1: string}
     */
    private static function keyAndCert(string $name): array
    {
        if (!isset(self::$keys[$name])) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $csr = $key !== false ? openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']) : false;
            $x509 = $key !== false && $csr instanceof \OpenSSLCertificateSigningRequest ? openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']) : false;
            if ($key === false || $x509 === false || !openssl_pkey_export($key, $pem) || !openssl_x509_export($x509, $cert)) {
                throw new \RuntimeException('The key of the test could not be made: ' . openssl_error_string());
            }
            self::$keys[$name] = [$pem, $cert];
        }
        return self::$keys[$name];
    }

    private function createSamlSetting(): LoginSetting
    {
        $setting = LoginSetting::create([
            'login_view_name' => 'Claude signed saml',
            'login_type' => LoginType::SAML,
            'active_flg' => 1,
            'options' => [
                'saml_name' => self::PROVIDER,
                'saml_idp_entityid' => self::IDP,
                'saml_idp_sso_url' => 'https://idp.example.com/sso',
                'saml_idp_x509' => self::keyAndCert('idp')[1],
                'saml_sp_entityid' => self::SP,
                'saml_sp_name_id_format' => 'NAMEID_EMAIL_ADDRESS',
                'mapping_user_column' => 'email',
            ],
        ]);
        System::clearCache();

        return $setting;
    }

    /**
     * RouteServiceProvider registers the SAML login routes at boot only when an active setting
     * exists: register them again as the application does.
     */
    private function mapSsoRoutes(): void
    {
        $map = new \ReflectionMethod(RouteServiceProvider::class, 'mapExmentAnonymousWebRotes');
        $map->invoke(new RouteServiceProvider($this->app));
        $routes = $this->app['router']->getRoutes();
        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
    }

    private function samlAuth(): SamlAuth
    {
        $setting = $this->createSamlSetting();
        $this->mapSsoRoutes();
        $auth = LoginSetting::getSamlAuth($setting);
        $this->assertInstanceOf(SamlAuth::class, $auth);
        return $auth;
    }

    private function id(): string
    {
        return '_' . bin2hex(random_bytes(16));
    }

    /**
     * A response of the IdP for alice (not signed).
     */
    private function response(): string
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $before = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
        $after = gmdate('Y-m-d\TH:i:s\Z', time() + 300);
        return '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            . ' ID="' . $this->id() . '" Version="2.0" IssueInstant="' . $now . '">'
            . '<saml:Issuer>' . self::IDP . '</saml:Issuer>'
            . '<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status>'
            . '<saml:Assertion ID="' . $this->id() . '" Version="2.0" IssueInstant="' . $now . '">'
            . '<saml:Issuer>' . self::IDP . '</saml:Issuer>'
            . '<saml:Subject>'
            . '<saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress">alice@example.com</saml:NameID>'
            . '<saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer"><saml:SubjectConfirmationData NotOnOrAfter="' . $after . '"/></saml:SubjectConfirmation>'
            . '</saml:Subject>'
            . '<saml:Conditions NotBefore="' . $before . '" NotOnOrAfter="' . $after . '">'
            . '<saml:AudienceRestriction><saml:Audience>' . self::SP . '</saml:Audience></saml:AudienceRestriction>'
            . '</saml:Conditions>'
            . '<saml:AuthnStatement AuthnInstant="' . $now . '" SessionIndex="_session-1">'
            . '<saml:AuthnContext><saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:Password</saml:AuthnContextClassRef></saml:AuthnContext>'
            . '</saml:AuthnStatement>'
            . '<saml:AttributeStatement>'
            . '<saml:Attribute Name="email"><saml:AttributeValue>alice@example.com</saml:AttributeValue></saml:Attribute>'
            . '</saml:AttributeStatement>'
            . '</saml:Assertion>'
            . '</samlp:Response>';
    }

    private function signed(string $xml, string $by = 'idp'): string
    {
        [$key, $cert] = self::keyAndCert($by);
        return Utils::addSign($xml, $key, $cert);
    }

    /**
     * The assertion consumer service for the response.
     *
     * @return array<string, mixed>|null
     */
    private function acs(SamlAuth $auth, string $xml): ?array
    {
        $_POST['SAMLResponse'] = base64_encode($xml);
        return $auth->acs();
    }

    public function testTheSettingsOfALoginSettingAreTaken(): void
    {
        $auth = $this->samlAuth();
        $metadata = $auth->getMetadata();
        $this->assertStringContainsString('entityID="' . self::SP . '"', $metadata);
        $this->assertStringContainsString('urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress', $metadata);

        $settings = $auth->oneLogin()->getSettings();
        $this->assertTrue($settings->isStrict());
        $this->assertSame(self::IDP, $settings->getIdPData()['entityId']);
    }

    public function testAResponseSignedByTheIdpIsAccepted(): void
    {
        $auth = $this->samlAuth();
        $signed = $this->signed($this->response());
        $this->assertStringContainsString('SignatureValue', $signed);

        $errors = $this->acs($auth, $signed);
        $this->assertNull($errors, json_encode($errors) ?: '');
        $this->assertTrue($auth->isAuthenticated());

        $user = $auth->getSaml2User();
        $this->assertSame('alice@example.com', $user->getUserId());
        $this->assertSame('alice@example.com', $user->getNameId());
        $this->assertSame('_session-1', $user->getSessionIndex());
        $this->assertSame(['alice@example.com'], $user->getAttributes()['email'] ?? null);
        $this->assertSame('_session-1', $auth->sessionOfResponse()['sessionIndex']);
    }

    public function testAChangedResponseIsRefused(): void
    {
        $auth = $this->samlAuth();
        $changed = str_replace('>alice@example.com<', '>mallory@example.com<', $this->signed($this->response()));
        $this->assertStringContainsString('mallory@example.com', $changed);

        $errors = $this->acs($auth, $changed);
        $this->assertIsArray($errors);
        $this->assertFalse($auth->isAuthenticated());
    }

    public function testAResponseSignedByAnotherKeyIsRefused(): void
    {
        $auth = $this->samlAuth();
        $errors = $this->acs($auth, $this->signed($this->response(), 'someone'));
        $this->assertIsArray($errors);
        $this->assertFalse($auth->isAuthenticated());
    }

    public function testAResponseNotSignedIsRefused(): void
    {
        $auth = $this->samlAuth();
        $errors = $this->acs($auth, $this->response());
        $this->assertIsArray($errors);
        $this->assertFalse($auth->isAuthenticated());
        $this->assertStringContainsString('Signature', (string)($errors['last_error_reason'] ?? ''));
    }

    public function testTheSameResponseIsAcceptedOnce(): void
    {
        $signed = $this->signed($this->response());
        $this->assertNull($this->acs($this->samlAuth(), $signed));

        $auth = LoginSetting::getSamlAuth(self::PROVIDER);
        $this->assertInstanceOf(SamlAuth::class, $auth);
        $errors = $this->acs($auth, $signed);
        $this->assertIsArray($errors);
    }
}
