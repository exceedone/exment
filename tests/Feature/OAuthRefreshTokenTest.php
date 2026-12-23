<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;

/**
 * The way the integrations keep their access: POST {prefix}/oauth/token with grant_type=refresh_token, after a
 * token of the password or of the API key (the code of the authorization: OAuthAuthorizationCodeTest). The new
 * access token works and keeps the scopes; the refresh token works once; the access token before it no longer works.
 */
class OAuthRefreshTokenTest extends ApiTestBase
{
    /** @var array<int, string> the scopes asked for (fewer than all) */
    protected const SCOPES = [ApiScope::ME, ApiScope::VALUE_READ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    /**
     * The scopes in an access token (a JWT).
     *
     * @return array<int, string>
     */
    protected static function scopesOf(string $accessToken): array
    {
        $parts = explode('.', $accessToken);
        $payload = json_decode(strval(base64_decode(strtr($parts[1] ?? '', '-_', '+/'))), true);
        $scopes = is_array($payload) ? array_map('strval', (array) ($payload['scopes'] ?? [])) : [];
        sort($scopes);
        return $scopes;
    }

    /**
     * @param array<string, mixed> $tokens the answer of the first token
     */
    protected function assertRefreshWorksOnce(array $tokens, string $clientId, string $clientSecret): void
    {
        $this->assertNotEmpty($tokens['refresh_token'] ?? null, 'a refresh token is given');
        $expected = static::SCOPES;
        sort($expected);
        $this->assertSame($expected, static::scopesOf($tokens['access_token']));

        $refresh = fn (string $refreshToken) => $this->post(exment_api_urls('oauth', 'token'), [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
        ]);

        $new = $refresh($tokens['refresh_token'])->assertOk()->json();
        $this->assertNotSame($tokens['access_token'], $new['access_token']);
        $this->assertNotEmpty($new['refresh_token']);
        $this->assertSame($expected, static::scopesOf($new['access_token']), 'the scopes stay');

        // the new access token works (the guards forgotten before each call: a test keeps the user of the call before)
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $new['access_token']])->get(exment_api_urls('api', 'me'))->assertOk();
        // the refresh token works once
        $refresh($tokens['refresh_token'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        // the access token before it no longer works
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $tokens['access_token']])->get(exment_api_urls('api', 'me'))->assertStatus(401);
        // the new refresh token works
        $refresh($new['refresh_token'])->assertOk();
    }

    public function testAfterATokenOfThePassword(): void
    {
        [$clientId, $clientSecret] = $this->getClientIdAndSecret();
        $tokens = $this->getPasswordToken('admin', 'adminadmin', static::SCOPES)->assertOk()->json();
        $this->assertRefreshWorksOnce($tokens, strval($clientId), strval($clientSecret));
    }

    public function testAfterATokenOfTheApiKey(): void
    {
        [$clientId, $clientSecret] = $this->getClientIdAndSecretAndKey();
        $tokens = $this->getApiKey(static::SCOPES)->assertOk()->json();
        $this->assertRefreshWorksOnce($tokens, strval($clientId), strval($clientSecret));
    }
}
