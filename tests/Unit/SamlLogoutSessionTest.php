<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Login\Saml\SamlAuthOnce;
use Illuminate\Http\Request;
use OneLogin\Saml2\Auth;

/**
 * The logout at the IdP names the session of the login: the NameID and the SessionIndex of the
 * response that was processed. They are kept by the object that processed the response; the
 * object that sends the logout is another one.
 */
class SamlLogoutSessionTest extends UnitTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(Auth::class) || !class_exists('\\Aacotroneo\\Saml2\\Saml2Auth')) {
            $this->markTestSkipped('aacotroneo/laravel-saml2 is not installed.');
        }
    }

    /**
     * An Auth of onelogin after a valid response of this user.
     */
    protected function processed(?string $nameId, ?string $sessionIndex, ?string $format): Auth
    {
        $auth = $this->createStub(Auth::class);
        $auth->method('getLastMessageId')->willReturn('_' . bin2hex(random_bytes(16)));
        $auth->method('getLastAssertionId')->willReturn('_' . bin2hex(random_bytes(16)));
        $auth->method('getLastAssertionNotOnOrAfter')->willReturn(time() + 300);
        $auth->method('getErrors')->willReturn([]);
        $auth->method('isAuthenticated')->willReturn(true);
        $auth->method('getNameId')->willReturn($nameId);
        $auth->method('getSessionIndex')->willReturn($sessionIndex);
        $auth->method('getNameIdFormat')->willReturn($format);
        return $auth;
    }

    public function testTheLogoutUsesTheNameIdAndTheSessionIndexOfTheProcessedResponse(): void
    {
        $request = Request::create('/admin/saml/login/test/callback', 'POST');
        $this->assertNull(SamlAuthOnce::keptSession($request), 'no response processed yet');

        // the login: the response is processed, and its session kept in the request
        $login = new SamlAuthOnce($this->processed('alice@example.com', '_session-1', 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress'));
        $this->assertNull($login->acs());
        $login->keepSession($request);
        $kept = SamlAuthOnce::keptSession($request);
        $this->assertSame(['sessionIndex' => '_session-1', 'nameId' => 'alice@example.com', 'nameIdFormat' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress'], $kept);

        // the logout, by another object: the LogoutRequest names that session
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('logout')
            ->with('https://sp.example/admin/saml/logout', [], 'alice@example.com', '_session-1', true, 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress', null)
            ->willReturn('https://idp.example/slo');
        $this->assertSame('https://idp.example/slo', (new SamlAuthOnce($auth))->logoutSession('https://sp.example/admin/saml/logout', $kept, 'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent', true));
    }

    public function testAnObjectThatProcessedNoResponseHasNoSession(): void
    {
        // what the controller read before: an Auth that has seen no response
        $session = (new SamlAuthOnce($this->processed(null, null, null)))->sessionOfResponse();
        $this->assertSame(['sessionIndex' => null, 'nameId' => null, 'nameIdFormat' => null], $session);
    }

    public function testTheFormatOfTheSettingWhenTheResponseGaveNone(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('logout')
            ->with('https://sp.example/admin/saml/logout', [], 'alice', '_session-2', true, 'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent', null)
            ->willReturn(null);
        (new SamlAuthOnce($auth))->logoutSession('https://sp.example/admin/saml/logout', ['sessionIndex' => '_session-2', 'nameId' => 'alice'], 'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent', true);
    }

    public function testASessionWithoutNameIdSendsNone(): void
    {
        // a session kept before this fix (null): as before, the logout names nobody
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('logout')
            ->with('https://sp.example/admin/saml/logout', [], null, null, true, 'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent', null)
            ->willReturn(null);
        (new SamlAuthOnce($auth))->logoutSession('https://sp.example/admin/saml/logout', null, 'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent', true);
    }
}
