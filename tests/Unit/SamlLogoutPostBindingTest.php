<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Middleware\VerifyCsrfToken;
use Exceedone\Exment\Services\Login\Saml\SamlLogout;
use Exceedone\Exment\Tests\SamlTestKeys;
use Illuminate\Http\Request;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Utils;

/**
 * The single logout of the IdP with the HTTP-POST binding (admin/saml/logout): the fields of the
 * body are handed to onelogin, which reads only $_GET, and the signature inside the XML is
 * checked. A message that is not valid is not taken as a finished logout.
 */
class SamlLogoutPostBindingTest extends UnitTestBase
{
    protected const IDP = 'https://idp.example/metadata';
    protected const SP = 'https://sp.example/admin/saml/metadata';
    protected const SLS = 'https://sp.example/admin/saml/logout';

    /** @var array<string, mixed> */
    protected $server = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(Auth::class)) {
            $this->markTestSkipped('onelogin/php-saml is not installed.');
        }
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        parent::tearDown();
    }

    /**
     * A private key and its certificate.
     *
     * @return array{0: string, 1: string}
     */
    protected static function keyAndCert(string $name): array
    {
        return SamlTestKeys::keyAndCert($name);
    }

    /**
     * The onelogin Auth of a login setting, as LoginSetting::getSamlAuth makes it.
     */
    protected function auth(): Auth
    {
        return new Auth([
            'strict' => true,
            'debug' => false,
            'idp' => [
                'entityId' => static::IDP,
                'singleSignOnService' => ['url' => 'https://idp.example/sso'],
                'singleLogoutService' => ['url' => 'https://idp.example/slo'],
                'x509cert' => static::keyAndCert('idp')[1],
            ],
            'sp' => [
                'entityId' => static::SP,
                'assertionConsumerService' => ['url' => 'https://sp.example/admin/saml/login/test/acs'],
                'singleLogoutService' => ['url' => static::SLS],
                'NameIDFormat' => 'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent',
            ],
            'security' => ['requestedAuthnContext' => false],
        ]);
    }

    /**
     * @param array<string, string> $with what differs from a valid response
     */
    protected function logoutResponse(string $inResponseTo, array $with = []): string
    {
        $issuer = $with['issuer'] ?? static::IDP;
        $status = $with['status'] ?? 'urn:oasis:names:tc:SAML:2.0:status:Success';
        $destination = isset($with['destination']) ? ' Destination="' . $with['destination'] . '"' : '';
        return '<samlp:LogoutResponse xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            . ' ID="_' . bin2hex(random_bytes(16)) . '" Version="2.0" IssueInstant="' . gmdate('Y-m-d\TH:i:s\Z') . '"' . $destination
            . ' InResponseTo="' . $inResponseTo . '">'
            . '<saml:Issuer>' . $issuer . '</saml:Issuer>'
            . '<samlp:Status><samlp:StatusCode Value="' . $status . '"/></samlp:Status>'
            . '</samlp:LogoutResponse>';
    }

    protected function logoutRequest(): string
    {
        return '<samlp:LogoutRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            . ' ID="_' . bin2hex(random_bytes(16)) . '" Version="2.0" IssueInstant="' . gmdate('Y-m-d\TH:i:s\Z') . '">'
            . '<saml:Issuer>' . static::IDP . '</saml:Issuer>'
            . '<saml:NameID Format="urn:oasis:names:tc:SAML:2.0:nameid-format:persistent">alice</saml:NameID>'
            . '<samlp:SessionIndex>_session-1</samlp:SessionIndex>'
            . '</samlp:LogoutRequest>';
    }

    protected function signed(string $xml, string $by = 'idp'): string
    {
        [$key, $cert] = static::keyAndCert($by);
        return Utils::addSign($xml, $key, $cert);
    }

    /**
     * The request of the IdP with the HTTP-POST binding: base64, not deflated.
     */
    protected function posted(string $field, string $xml): Request
    {
        return Request::create('/admin/saml/logout', 'POST', [$field => base64_encode($xml), 'RelayState' => static::SLS]);
    }

    protected function id(): string
    {
        return 'ONELOGIN_' . bin2hex(random_bytes(16));
    }

    /**
     * @return array{type: string|null, valid: bool, reason: string|null, redirect: string|null}
     */
    protected function processResponse(string $xml, string $requestId): array
    {
        $message = SamlLogout::read($this->posted('SAMLResponse', $xml));
        $this->assertNotNull($message);
        return SamlLogout::process($this->auth(), $message, $requestId);
    }

    public function testThePostOfTheIdpIsNotStoppedForItsToken(): void
    {
        $middleware = new VerifyCsrfToken($this->app, $this->app->make(\Illuminate\Contracts\Encryption\Encrypter::class));
        $except = new \ReflectionProperty($middleware, 'except');
        $except->setAccessible(true);

        $this->assertContains(admin_base_path('saml/logout'), $except->getValue($middleware));
        $this->assertTrue(Request::create(admin_base_path('saml/logout'), 'POST')->is(trim(admin_base_path('saml/logout'), '/')));
    }

    public function testThePostedFieldsAreHandedToOnelogin(): void
    {
        $requestId = $this->id();
        $request = $this->posted('SAMLResponse', $this->logoutResponse($requestId));
        $posted = $request->request->all();

        $seen = null;
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processSLO')
            // the session is ended by the caller, the ID of the request is checked, nothing is
            // read from the query string, the redirect is returned
            ->with(true, $requestId, false, null, true)
            ->willReturnCallback(function () use (&$seen) {
                $seen = $_GET;
                return null;
            });
        $auth->method('getErrors')->willReturn([]);

        $before = $_GET;
        $message = SamlLogout::read($request);
        $this->assertNotNull($message);
        $this->assertSame(SamlLogout::TYPE_RESPONSE, $message['type']);
        $this->assertTrue($message['post']);
        $this->assertSame($requestId, $message['inResponseTo']);
        $this->assertSame(static::IDP, $message['issuer']);

        $result = SamlLogout::process($auth, $message, $requestId);

        $this->assertSame(['SAMLResponse' => $posted['SAMLResponse'], 'RelayState' => static::SLS], $seen, 'onelogin reads the fields of the body');
        $this->assertSame($before, $_GET, '$_GET is put back');
        $this->assertTrue($result['valid']);
        $this->assertNull($result['redirect']);
    }

    public function testAResponseOnelogInRefusesIsNotValid(): void
    {
        $requestId = $this->id();
        $auth = $this->createStub(Auth::class);
        $auth->method('getErrors')->willReturn(['invalid_logout_response']);
        $auth->method('getLastErrorReason')->willReturn('Invalid issuer in the Logout Response');

        $message = SamlLogout::read($this->posted('SAMLResponse', $this->logoutResponse($requestId)));
        $this->assertNotNull($message);
        $result = SamlLogout::process($auth, $message, $requestId);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('Invalid issuer', (string)$result['reason']);
    }

    public function testAValidPostedResponseIsAccepted(): void
    {
        $requestId = $this->id();
        $result = $this->processResponse($this->logoutResponse($requestId), $requestId);
        $this->assertTrue($result['valid'], (string)$result['reason']);
    }

    public function testAPostedResponseOfAnotherRequestIssuerOrStatusIsNotValid(): void
    {
        $requestId = $this->id();

        $result = $this->processResponse($this->logoutResponse($this->id()), $requestId);
        $this->assertFalse($result['valid'], 'the answer to another request');
        $this->assertStringContainsString('InResponseTo', (string)$result['reason']);

        $result = $this->processResponse($this->logoutResponse($requestId, ['issuer' => 'https://other.example/metadata']), $requestId);
        $this->assertFalse($result['valid'], 'another issuer');

        $result = $this->processResponse($this->logoutResponse($requestId, ['status' => 'urn:oasis:names:tc:SAML:2.0:status:Requester']), $requestId);
        $this->assertFalse($result['valid'], 'the logout failed at the IdP');
        $this->assertStringContainsString('logout_not_success', (string)$result['reason']);
    }

    public function testThePostedResponseHasToBeSentToThisSite(): void
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'sp.example';
        $_SERVER['SERVER_PORT'] = '443';
        $_SERVER['REQUEST_URI'] = '/admin/saml/logout';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        unset($_SERVER['PATH_INFO']);
        $requestId = $this->id();

        $result = $this->processResponse($this->logoutResponse($requestId, ['destination' => static::SLS]), $requestId);
        $this->assertTrue($result['valid'], (string)$result['reason']);

        $result = $this->processResponse($this->logoutResponse($requestId, ['destination' => 'https://other.example/admin/saml/logout']), $requestId);
        $this->assertFalse($result['valid']);
    }

    public function testTheSignatureInsideAPostedResponseIsChecked(): void
    {
        $requestId = $this->id();

        // signed by the IdP
        $signed = $this->signed($this->logoutResponse($requestId));
        $this->assertStringContainsString('SignatureValue', $signed);
        $result = $this->processResponse($signed, $requestId);
        $this->assertTrue($result['valid'], (string)$result['reason']);

        // changed after it was signed
        $changed = str_replace('status:Requester', 'status:Success', $this->signed($this->logoutResponse($requestId, ['status' => 'urn:oasis:names:tc:SAML:2.0:status:Requester'])));
        $result = $this->processResponse($changed, $requestId);
        $this->assertFalse($result['valid'], 'a changed message');

        // signed with another key
        $result = $this->processResponse($this->signed($this->logoutResponse($requestId), 'someone'), $requestId);
        $this->assertFalse($result['valid'], 'the key of someone else');
        $this->assertStringContainsString('Signature', (string)$result['reason']);

        // a signature that is not the one of the message: a signed message put inside another
        $inner = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $signed);
        $wrapped = str_replace('</samlp:LogoutResponse>', '<samlp:Extensions>' . $inner . '</samlp:Extensions></samlp:LogoutResponse>', $this->logoutResponse($requestId));
        $result = $this->processResponse($wrapped, $requestId);
        $this->assertFalse($result['valid'], 'a signature of another element');
    }

    public function testAResponseIsTheAnswerToARequestOfThisSiteOnce(): void
    {
        $called = 0;
        $resolver = function (string $provider_name) use (&$called) {
            $called++;
            $this->assertSame('saml-post-test', $provider_name);
            return $this->auth();
        };

        // no request of this site has this ID: onelogin is not asked
        $unknown = $this->id();
        $result = SamlLogout::receive($this->posted('SAMLResponse', $this->logoutResponse($unknown)), $resolver);
        $this->assertSame(SamlLogout::TYPE_RESPONSE, $result['type']);
        $this->assertFalse($result['valid']);
        $this->assertSame(0, $called);

        // the request this site sent
        $requestId = $this->id();
        SamlLogout::sent($requestId, 'saml-post-test');
        $result = SamlLogout::receive($this->posted('SAMLResponse', $this->logoutResponse($requestId)), $resolver);
        $this->assertTrue($result['valid'], (string)$result['reason']);
        $this->assertSame(1, $called);

        // the same answer again
        $result = SamlLogout::receive($this->posted('SAMLResponse', $this->logoutResponse($requestId)), $resolver);
        $this->assertFalse($result['valid']);
        $this->assertSame(1, $called);
    }

    public function testWhatIsNotALogoutResponseIsNotValid(): void
    {
        $resolver = fn () => $this->auth();

        $result = SamlLogout::receive(Request::create('/admin/saml/logout', 'POST', ['SAMLResponse' => 'not a message']), $resolver);
        $this->assertSame(SamlLogout::TYPE_RESPONSE, $result['type']);
        $this->assertFalse($result['valid']);

        // a request in the field of the response
        $result = SamlLogout::receive($this->posted('SAMLResponse', $this->logoutRequest()), $resolver);
        $this->assertFalse($result['valid']);

        // a POST reads the body, not the query string
        $request = Request::create('/admin/saml/logout?SAMLResponse=' . urlencode(base64_encode($this->logoutResponse($this->id()))), 'POST');
        $result = SamlLogout::receive($request, $resolver);
        $this->assertNull($result['type']);
    }

    public function testARequestWithoutAMessageHasNoType(): void
    {
        $result = SamlLogout::receive(Request::create('/admin/saml/logout', 'GET'));
        $this->assertNull($result['type']);
        $this->assertTrue($result['valid']);
        $this->assertNull($result['redirect']);
    }

    public function testAPostedLogoutRequestIsAnsweredToTheIdp(): void
    {
        $message = SamlLogout::read($this->posted('SAMLRequest', $this->signed($this->logoutRequest())));
        $this->assertNotNull($message);
        $this->assertSame(SamlLogout::TYPE_REQUEST, $message['type']);
        $this->assertSame(static::IDP, $message['issuer']);

        $result = SamlLogout::process($this->auth(), $message);
        $this->assertTrue($result['valid'], (string)$result['reason']);
        $this->assertStringStartsWith('https://idp.example/slo?', (string)$result['redirect']);
        $this->assertStringContainsString('SAMLResponse=', (string)$result['redirect']);

        // signed with another key: no answer
        $message = SamlLogout::read($this->posted('SAMLRequest', $this->signed($this->logoutRequest(), 'someone')));
        $this->assertNotNull($message);
        $result = SamlLogout::process($this->auth(), $message);
        $this->assertFalse($result['valid']);
        $this->assertNull($result['redirect']);
    }

    public function testARedirectMessageKeepsItsQuerySignatureCheck(): void
    {
        $requestId = $this->id();
        $query = [
            'SAMLResponse' => base64_encode((string)gzdeflate($this->logoutResponse($requestId))),
            'RelayState' => static::SLS,
            'SigAlg' => 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256',
        ];
        $signedQuery = 'SAMLResponse=' . urlencode($query['SAMLResponse']) . '&RelayState=' . urlencode($query['RelayState']) . '&SigAlg=' . urlencode($query['SigAlg']);
        openssl_sign($signedQuery, $signature, static::keyAndCert('idp')[0], OPENSSL_ALGO_SHA256);

        // signed by the IdP: the query string as it was sent
        $_SERVER['QUERY_STRING'] = $signedQuery . '&Signature=' . urlencode(base64_encode($signature));
        $message = SamlLogout::read(Request::create('/admin/saml/logout', 'GET', $query + ['Signature' => base64_encode($signature)]));
        $this->assertNotNull($message);
        $this->assertFalse($message['post']);
        $result = SamlLogout::process($this->auth(), $message, $requestId);
        $this->assertTrue($result['valid'], (string)$result['reason']);

        // another signature
        openssl_sign($signedQuery, $other, static::keyAndCert('someone')[0], OPENSSL_ALGO_SHA256);
        $_SERVER['QUERY_STRING'] = $signedQuery . '&Signature=' . urlencode(base64_encode($other));
        $message = SamlLogout::read(Request::create('/admin/saml/logout', 'GET', $query + ['Signature' => base64_encode($other)]));
        $this->assertNotNull($message);
        $result = SamlLogout::process($this->auth(), $message, $requestId);
        $this->assertFalse($result['valid']);
    }
}
