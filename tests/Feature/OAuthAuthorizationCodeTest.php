<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Middleware\VerifyCsrfToken;
use Exceedone\Exment\Model\ApiClientRepository;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;

/**
 * The authorization-code flow of the API (API設定 → 画面ログイン形式): the consent screen
 * admin/oauth/authorize, its approval and denial, and the token the code is exchanged for.
 *
 * Passport's AuthorizationController takes the approving user from Auth::guard(config('passport.guard')),
 * "web" by default, while Exment logs users in on the "admin" guard: the logged-in user was a guest
 * there and the consent screen only answered "Unauthenticated.".
 */
class OAuthAuthorizationCodeTest extends ApiTestBase
{
    use DatabaseTransactions;

    private const REDIRECT_URI = 'http://127.0.0.1:9/claude-oauth-callback';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();

        // the client of 画面ログイン形式 (ApiSettingController: authorization code)
        $this->client = (new ApiClientRepository())->createClientCredentials(
            $this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->getAuthIdentifier(),
            'Claude authorization code client',
            self::REDIRECT_URI
        );
        // the approve and deny forms carry the CSRF token of the page; the tests post them directly
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    // the consent screen ------------------------------------------------------------------

    public function testTheConsentScreenIsShownToTheLoggedInUser(): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $this->authorize()
            ->assertOk()
            ->assertSeeText(exmtrans('api.oauth.authorization_request'))
            ->assertSeeText($this->client->name)
            ->assertSeeText(exmtrans('api.scopes.' . ApiScope::ME))
            ->assertSeeText(exmtrans('api.scopes.' . ApiScope::VALUE_READ))
            ->assertSee('btn-approve', false)
            ->assertDontSeeText('Unauthenticated')
            ->assertSessionHas('authToken')
            ->assertSessionHas('authRequest');
    }

    public function testAGuestIsSentToTheLoginScreenAndBackToTheConsentScreen(): void
    {
        $authorizeUrl = $this->authorizeUrl();

        // the login middleware of the admin pages answers before Passport: no error page
        $this->get($authorizeUrl)
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHas('url.intended', $authorizeUrl);

        $this->post(admin_url('auth/login'), ['username' => 'admin', 'password' => 'adminadmin'])
            ->assertRedirect($authorizeUrl);

        $this->get($authorizeUrl)->assertOk()->assertSee('btn-approve', false);
    }

    // approve / deny ----------------------------------------------------------------------

    public function testApprovingGivesTheCodeThatIsExchangedForTokensOfTheUser(): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $code = $this->approve('claude-state-approve');
        $tokens = $this->exchange($code)->assertOk()->json();

        $this->assertSame('Bearer', $tokens['token_type']);
        $this->assertNotEmpty($tokens['refresh_token']);
        $this->assertMe($tokens['access_token'], 'admin');

        // the code is used once
        $this->exchange($code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // the refresh token of this token gives a new one
        $refreshed = $this->post(exment_api_urls('oauth', 'token'), [
            'grant_type' => 'refresh_token',
            'client_id' => $this->client->getKey(),
            'client_secret' => $this->client->plainSecret,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertOk()->json();
        $this->assertNotSame($tokens['access_token'], $refreshed['access_token']);
        $this->assertMe($refreshed['access_token'], 'admin');
    }

    public function testTheTokenIsForTheUserWhoApprovedNotTheOwnerOfTheClient(): void
    {
        // user1: not an administrator, and not the owner of the client
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_USER1));

        $tokens = $this->exchange($this->approve('claude-state-user1'))->assertOk()->json();

        $this->assertMe($tokens['access_token'], 'user1');
    }

    public function testDenyingSendsTheUserBackToTheClientWithAccessDenied(): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->authorize(['state' => 'claude-state-deny'])->assertOk();

        $response = $this->delete(admin_urls('oauth', 'authorize'), ['auth_token' => session('authToken')]);

        $query = $this->redirectQuery($response);
        $this->assertSame('access_denied', $query['error'] ?? null);
        $this->assertSame('claude-state-deny', $query['state'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
        $response->assertSessionMissing('authRequest');
    }

    public function testTheCodeIsRefusedWithAnotherSecretOrRedirectUri(): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $code = $this->approve('claude-state-secret');

        // a wrong client secret: 401, as for the other grants (kept from v7)
        $this->exchange($code, ['client_secret' => 'claude-wrong-secret'])->assertStatus(401);
        $this->exchange($code, ['redirect_uri' => 'http://127.0.0.1:9/claude-other'])->assertStatus(400);
    }

    public function testPkceIsCheckedWhenTheClientSendsACodeChallenge(): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $code = $this->approve('claude-state-pkce', ['code_challenge' => $challenge, 'code_challenge_method' => 'S256']);

        $this->exchange($code, ['code_verifier' => Str::random(64)])->assertStatus(400);
        $code = $this->approve('claude-state-pkce', ['code_challenge' => $challenge, 'code_challenge_method' => 'S256']);
        $this->exchange($code, ['code_verifier' => $verifier])->assertOk();
    }

    // refusals ----------------------------------------------------------------------------

    /**
     * @return array<string, array{0: callable(Client): array<string, string>}>
     */
    public static function refusedRequestProvider(): array
    {
        return [
            'revoked client' => [function (Client $client): array {
                $client->forceFill(['revoked' => true])->save();
                return [];
            }],
            'unknown client' => [fn (): array => ['client_id' => (string) Str::uuid()]],
            'redirect uri of another site' => [fn (): array => ['redirect_uri' => 'http://claude-evil.example/callback']],
        ];
    }

    /**
     * The client cannot be trusted: the error is not sent to the redirect uri, and no consent screen.
     *
     * @param callable(Client): array<string, string> $prepare
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedRequestProvider')]
    public function testAnUntrustedClientIsRefusedWithoutARedirect(callable $prepare): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $response = $this->authorize($prepare($this->client));

        $response->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $this->assertNull($response->headers->get('Location'));
        $response->assertSessionMissing('authRequest');
    }

    public function testAnUnknownScopeIsSentBackToTheClient(): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $query = $this->redirectQuery($this->authorize(['scope' => 'claude_unknown_scope', 'state' => 'claude-state-scope']));

        $this->assertSame('invalid_scope', $query['error'] ?? null);
        $this->assertSame('claude-state-scope', $query['state'] ?? null);
    }

    // Passport's own routes ---------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function passportRootRouteProvider(): array
    {
        return [
            'consent screen' => ['GET', 'oauth/authorize'],
            'approve' => ['POST', 'oauth/authorize'],
            'deny' => ['DELETE', 'oauth/authorize'],
            // POST oauth/token is there again on a site with a prefix (v7's URL), with the middleware
            // of Exment: OAuthLegacyTokenUrlTest
            'transient token' => ['POST', 'oauth/token/refresh'],
            'device user code' => ['GET', 'oauth/device'],
            'device code' => ['POST', 'oauth/device/code'],
            'device consent screen' => ['GET', 'oauth/device/authorize'],
        ];
    }

    /**
     * Exment mounts the routes of Passport under admin/oauth with its own middleware (IP filter,
     * login, two-factor login, maintenance, ...): the routes Passport registers itself under /oauth
     * would be a way around them, so they are not there.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('passportRootRouteProvider')]
    public function testPassportDoesNotRegisterItsOwnRoutes(string $method, string $path): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $uri = $path === 'oauth/authorize' ? str_replace(admin_urls('oauth', 'authorize'), url($path), $this->authorizeUrl()) : url($path);

        $this->call($method, $uri)->assertNotFound();
    }

    // prompt / consent given before -------------------------------------------------------

    public function testAClientTheUserApprovedBeforeGetsACodeWithoutTheConsentScreen(): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->exchange($this->approve('claude-state-first'))->assertOk();

        // same scopes again: Passport approves it (hasGrantedScopes)
        $query = $this->redirectQuery($this->authorize(['state' => 'claude-state-again']));
        $this->assertNotEmpty($query['code'] ?? null);
        $this->assertSame('claude-state-again', $query['state'] ?? null);

        // prompt=consent asks again
        $this->authorize(['prompt' => 'consent'])->assertOk()->assertSee('btn-approve', false);
    }

    public function testPromptNoneWithoutConsentGivenBeforeIsSentBackWithConsentRequired(): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $query = $this->redirectQuery($this->authorize(['prompt' => 'none', 'state' => 'claude-state-none']));

        $this->assertSame('consent_required', $query['error'] ?? null);
        $this->assertSame('claude-state-none', $query['state'] ?? null);
    }

    public function testPromptLoginLogsTheUserOutAndSendsThemToTheLoginScreen(): void
    {
        $this->be($this->user(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $authorizeUrl = $this->authorizeUrl(['prompt' => 'login']);

        $this->get($authorizeUrl)
            ->assertRedirect(admin_url('auth/login'))
            ->assertSessionHas('url.intended', $authorizeUrl);
        $this->assertGuest('admin');

        // logged in again: the consent screen, not the login screen once more
        $this->post(admin_url('auth/login'), ['username' => 'admin', 'password' => 'adminadmin'])
            ->assertRedirect($authorizeUrl);
        $this->get($authorizeUrl)->assertOk()->assertSee('btn-approve', false);
    }

    // helpers -----------------------------------------------------------------------------

    private function user(string $id): LoginUser
    {
        return LoginUser::findOrFail($id);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function authorizeUrl(array $parameters = []): string
    {
        $parameters += [
            'client_id' => $this->client->getKey(),
            'redirect_uri' => self::REDIRECT_URI,
            'response_type' => 'code',
            'scope' => ApiScope::ME . ' ' . ApiScope::VALUE_READ,
            'state' => 'claude-state',
        ];
        // as Request::fullUrl() writes it (the url the login screen sends the user back to)
        ksort($parameters);

        return admin_urls('oauth', 'authorize') . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<string, string> $parameters
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function authorize(array $parameters = []): TestResponse
    {
        return $this->get($this->authorizeUrl($parameters));
    }

    /**
     * Open the consent screen and approve it: the code given to the client.
     *
     * @param array<string, string> $parameters
     */
    private function approve(string $state, array $parameters = []): string
    {
        $this->authorize(['state' => $state] + $parameters)->assertOk()->assertSee('btn-approve', false);

        $response = $this->post(admin_urls('oauth', 'authorize'), ['auth_token' => session('authToken')]);

        $query = $this->redirectQuery($response);
        $this->assertSame($state, $query['state'] ?? null);
        $this->assertIsString($query['code'] ?? null);

        return $query['code'];
    }

    /**
     * @param array<string, string> $parameters
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function exchange(string $code, array $parameters = []): TestResponse
    {
        return $this->post(exment_api_urls('oauth', 'token'), $parameters + [
            'grant_type' => 'authorization_code',
            'client_id' => $this->client->getKey(),
            'client_secret' => $this->client->plainSecret,
            'redirect_uri' => self::REDIRECT_URI,
            'code' => $code,
        ]);
    }

    /**
     * The query of the redirect to the client's redirect uri.
     *
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     * @return array<string, string>
     */
    private function redirectQuery(TestResponse $response): array
    {
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT_URI . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    private function assertMe(string $accessToken, string $userCode): void
    {
        $this->withHeaders(['Authorization' => "Bearer {$accessToken}"])
            ->get(exment_api_urls('api', 'me'))
            ->assertOk()
            ->assertJsonPath('value.user_code', $userCode);
        // the next request of the test is not the API user's
        $this->flushHeaders();
        Auth::forgetGuards();
    }
}
