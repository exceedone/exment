<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\SyncConnection;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Sync\ChangesPage;
use Exceedone\Exment\Services\Sync\RemoteItem;
use Exceedone\Exment\Services\Sync\SyncConnector;
use Exceedone\Exment\Services\Sync\SyncConnectors;
use Exceedone\Exment\Services\Sync\SyncEngine;
use Exceedone\Exment\Services\Sync\SyncOAuth;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A connector with OAuth 2.0, for the test: its service is https://oauth.invalid (nothing is sent:
 * the exchange of the code is answered here).
 */
class FakeOAuthConnector implements SyncConnector, SyncOAuth
{
    /** @var array<int, array<string, mixed>> what oauthExchange was given */
    public static $exchanged = [];

    /** @var string|null what oauthExchange answers (null: it worked) */
    public static $answer = null;

    public function key(): string
    {
        return 'fakeoauth';
    }

    public function label(): string
    {
        return 'Fake OAuth';
    }

    public function settingFields(): array
    {
        return [];
    }

    public function secretFields(): array
    {
        return ['client_id' => 'Client ID', 'client_secret' => 'Client secret'];
    }

    public function test(SyncConnection $connection): ?string
    {
        return null;
    }

    public function objects(SyncConnection $connection): array
    {
        return [];
    }

    public function fields(SyncConnection $connection, string $object): array
    {
        return [];
    }

    public function changes(SyncConnection $connection, string $object, ?string $cursor, int $limit): ChangesPage
    {
        return new ChangesPage([], null, true);
    }

    public function allIds(SyncConnection $connection, string $object): ?array
    {
        return [];
    }

    public function attachments(SyncConnection $connection, string $object, RemoteItem $item): array
    {
        return [];
    }

    public function capabilities(string $object): array
    {
        return [];
    }

    public function callsPerMinute(): int
    {
        return 60;
    }

    public function oauthScopes(SyncConnection $connection): array
    {
        return ['read' => 'Read', 'write' => 'Read and write'];
    }

    public function oauthAuthorizeUrl(SyncConnection $connection, string $redirectUri, string $state, array $scopes): string
    {
        return 'https://oauth.invalid/authorize?' . http_build_query([
            'client_id' => $connection->secret('client_id'), 'redirect_uri' => $redirectUri, 'state' => $state, 'scope' => implode(' ', $scopes),
        ]);
    }

    public function oauthExchange(SyncConnection $connection, string $code, string $redirectUri): ?string
    {
        static::$exchanged[] = ['code' => $code, 'redirect' => $redirectUri, 'connection' => $connection->id];
        if (isset(static::$answer)) {
            return static::$answer;
        }
        $connection->setSecret('access_token', 'token-of-' . $code);
        return null;
    }
}

class FakePkceConnector extends FakeOAuthConnector implements \Exceedone\Exment\Services\Sync\SyncOAuthPkce
{
    /** @var array<int, string> */
    public static array $verifiers = [];

    public function key(): string
    {
        return 'fakepkce';
    }

    public function oauthExchangePkce(SyncConnection $connection, string $code, string $redirectUri, string $codeVerifier): ?string
    {
        static::$verifiers[] = $codeVerifier;
        // a connector that puts a token in the settings by mistake: it is not kept there
        $settings = (array) $connection->settings;
        $settings['oauth_access_token'] = 'leaked';
        $settings['access_token'] = 'leaked';
        $connection->settings = $settings;
        return $this->oauthExchange($connection, $code, $redirectUri);
    }
}

/**
 * OAuth 2.0 of the data sync, one way for every connector (SyncController::oauthStart,
 * oauthCallback): the state, the callback of the connector, the tokens kept as secrets, the
 * system administrators only, nothing while the data sync is off.
 */
class SyncOAuthTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        Features::save([SyncEngine::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        SyncConnectors::register(new FakeOAuthConnector());
        FakeOAuthConnector::$exchanged = [];
        FakeOAuthConnector::$answer = null;
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        SyncConnectors::forget('fakeoauth');
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function connection(): SyncConnection
    {
        $connection = new SyncConnection(['name' => 'oauth test', 'connector' => 'fakeoauth', 'settings' => [], 'enabled' => true]);
        $connection->setSecret('client_id', 'the-client');
        $connection->setSecret('client_secret', 'the-secret');
        $connection->save();
        return $connection;
    }

    /**
     * @param array<int, string> $scopes
     * @return array<string, string> the query of the address the start sent the person to
     */
    protected function start(SyncConnection $connection, array $scopes = []): array
    {
        $res = $this->post(admin_urls('sync', 'connections', $connection->id, 'oauth'), $scopes ? ['scopes' => $scopes] : []);
        $res->assertStatus(302);
        $to = strval($res->headers->get('Location'));
        $this->assertStringStartsWith('https://oauth.invalid/authorize?', $to);
        parse_str(strval(parse_url($to, PHP_URL_QUERY)), $query);
        $out = [];
        foreach ($query as $key => $value) {
            $out[strval($key)] = is_string($value) ? $value : '';
        }
        return $out;
    }

    public function testTheWholeWay(): void
    {
        $connection = $this->connection();
        // the screen of the connection shows the callback of the connector and the button
        $page = (string) $this->get(admin_urls('sync', 'connections', $connection->id, 'edit'))->assertOk()->getContent();
        $callback = admin_urls('sync', 'oauth', 'callback', 'fakeoauth');
        $this->assertStringContainsString(e($callback), $page);
        $this->assertStringContainsString('sync-oauth-start', $page);

        $query = $this->start($connection, ['write']);
        $this->assertSame('the-client', $query['client_id']);
        $this->assertSame($callback, $query['redirect_uri']);
        $this->assertSame('write', $query['scope']);
        $this->assertSame(40, strlen($query['state']));

        $this->get($callback . '?' . http_build_query(['code' => 'abc', 'state' => $query['state']]))
            ->assertRedirect(admin_urls('sync', 'connections', $connection->id, 'edit'));
        $this->assertCount(1, FakeOAuthConnector::$exchanged);
        $this->assertSame($callback, FakeOAuthConnector::$exchanged[0]['redirect']);
        /** @var SyncConnection $fresh */
        $fresh = SyncConnection::query()->findOrFail($connection->id);
        $this->assertSame('token-of-abc', $fresh->secret('access_token'));
        $this->assertNotEmpty($fresh->setting('oauth_connected_at'));
        $this->assertSame('write', $fresh->setting('oauth_scopes'));
        // the token is a secret: not in the settings
        $this->assertStringNotContainsString('token-of-abc', json_encode($fresh->settings) ?: '');

        // the state is used once
        $this->get($callback . '?' . http_build_query(['code' => 'again', 'state' => $query['state']]))->assertRedirect(admin_url('sync'));
        $this->assertCount(1, FakeOAuthConnector::$exchanged);

        // saving the connection keeps what the flow wrote
        $this->post(admin_urls('sync', 'connections', $connection->id), ['name' => 'oauth test', 'connector' => 'fakeoauth', 'enabled' => '1'])->assertRedirect(admin_url('sync'));
        $this->assertSame('write', SyncConnection::query()->findOrFail($connection->id)->setting('oauth_scopes'));
    }

    public function testAWrongStateAnotherConnectorOrADenialChangesNothing(): void
    {
        $connection = $this->connection();
        $callback = admin_urls('sync', 'oauth', 'callback', 'fakeoauth');

        // no state, a wrong state
        $this->get($callback . '?code=abc')->assertRedirect(admin_url('sync'));
        $query = $this->start($connection);
        $this->assertSame('read', $query['scope']);
        $this->get($callback . '?' . http_build_query(['code' => 'abc', 'state' => str_repeat('0', 40)]))->assertRedirect(admin_url('sync'));
        // the right state, but the callback of another connector
        $query = $this->start($connection);
        $this->get(admin_urls('sync', 'oauth', 'callback', 'other') . '?' . http_build_query(['code' => 'abc', 'state' => $query['state']]))->assertRedirect(admin_url('sync'));
        // the person said no on the service
        $query = $this->start($connection);
        $this->get($callback . '?' . http_build_query(['error' => 'access_denied', 'state' => $query['state']]))
            ->assertRedirect(admin_urls('sync', 'connections', $connection->id, 'edit'));
        // the service refused the code
        FakeOAuthConnector::$answer = 'the code was refused';
        $query = $this->start($connection);
        $this->get($callback . '?' . http_build_query(['code' => 'bad', 'state' => $query['state']]))
            ->assertRedirect(admin_urls('sync', 'connections', $connection->id, 'edit'));

        $this->assertCount(1, FakeOAuthConnector::$exchanged);
        $fresh = SyncConnection::query()->findOrFail($connection->id);
        $this->assertFalse($fresh->hasSecret('access_token'));
        $this->assertNull($fresh->setting('oauth_connected_at'));
    }

    public function testOnlyTheSystemAdministratorsWhileTheDataSyncIsOn(): void
    {
        $connection = $this->connection();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        // as ajax: a page of a refusal ends the process otherwise (the test would stop unseen)
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->post(admin_urls('sync', 'connections', $connection->id, 'oauth'))->assertStatus(403);
        $this->get(admin_urls('sync', 'oauth', 'callback', 'fakeoauth') . '?code=a&state=b')->assertStatus(403);

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        Features::save([SyncEngine::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        $status = $this->post(admin_urls('sync', 'connections', $connection->id, 'oauth'))->getStatusCode();
        $this->assertContains($status, [403, 404]);
        $this->assertSame([], FakeOAuthConnector::$exchanged);
    }

    public function testPkceAndNoTokenInTheSettings(): void
    {
        SyncConnectors::register(new FakePkceConnector());
        FakePkceConnector::$verifiers = [];
        try {
            $connection = new SyncConnection(['name' => 'pkce test', 'connector' => 'fakepkce', 'settings' => ['oauth_refresh_token' => 'old', 'company' => 'c1'], 'enabled' => true]);
            $connection->save();
            $res = $this->post(admin_urls('sync', 'connections', $connection->id, 'oauth'));
            $res->assertStatus(302);
            parse_str(strval(parse_url(strval($res->headers->get('Location')), PHP_URL_QUERY)), $query);
            $challenge = is_string($query['code_challenge'] ?? null) ? $query['code_challenge'] : '';
            $state = is_string($query['state'] ?? null) ? $query['state'] : '';
            // the challenge of S256 in the address
            $this->assertSame('S256', $query['code_challenge_method'] ?? null);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $challenge);
            $this->get(admin_urls('sync', 'oauth', 'callback', 'fakepkce') . '?' . http_build_query(['code' => 'abc', 'state' => $state]));
            // the verifier given back is the one of the challenge
            /** @var array<int, string> $verifiers */
            $verifiers = FakePkceConnector::$verifiers;
            $this->assertCount(1, $verifiers);
            $this->assertSame($challenge, \Exceedone\Exment\Controllers\SyncController::pkceChallenge(strval($verifiers[0] ?? '')));
            // no token in the settings (in clear): only what the flow keeps, and the fields of the connector
            $settings = (array) $connection->refresh()->settings;
            $this->assertArrayNotHasKey('oauth_access_token', $settings);
            $this->assertArrayNotHasKey('oauth_refresh_token', $settings);
            $this->assertArrayNotHasKey('access_token', $settings);
            $this->assertArrayHasKey('oauth_connected_at', $settings);
            $this->assertSame('c1', $settings['company'] ?? null);
            $this->assertSame('token-of-abc', $connection->secret('access_token'));
        } finally {
            SyncConnectors::forget('fakepkce');
        }
    }

    public function testALinkOfTheServiceIsHttpOnly(): void
    {
        $this->assertSame('https://service.invalid/items/1', \Exceedone\Exment\Services\Sync\SyncUrls::safe('https://service.invalid/items/1'));
        $this->assertSame('http://service.invalid/x', \Exceedone\Exment\Services\Sync\SyncUrls::safe(' http://service.invalid/x '));
        foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,<script>1</script>', 'vbscript:x', '//service.invalid/x', "https://service.invalid/\nx", 'ftp://service.invalid/', ''] as $bad) {
            $this->assertNull(\Exceedone\Exment\Services\Sync\SyncUrls::safe($bad), $bad);
        }
        $this->assertNull(\Exceedone\Exment\Services\Sync\SyncUrls::safe(null));
    }
}
