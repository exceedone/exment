<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\ApiRateRaise;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Providers\RouteServiceProvider;
use Exceedone\Exment\Services\ApiRateRaises;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\UserApiKeys;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Token;
use Laravel\Passport\TransientToken;

/**
 * The fixed limit and the temporary raise of an API client (ISS00441, ISS00442) apply to the
 * requests made with a token of that client. Passport 13 gives the user an AccessToken (the claims
 * of the bearer token), not the Token model of Passport 12: the client was never found, and the
 * limit of the client was not applied.
 */
class ApiRateClientTokenTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config([
            'exment.features_locked' => '',
            'exment.api_max_rate_limit' => 10,
            'exment.api_max_rate_limit_ceiling' => null,
            'exment.api_site_rate_limit_ceiling' => null,
            'exment.api_max_rate_limit_setting' => true,
        ]);
        System::api_rate_fixed([]);
        System::api_write_rate_limit(null);
        System::api_site_rate_limit(null);
        System::clearCache();
        ApiRateRaise::query()->delete();
        $settings = Features::settings();
        $settings[ApiRateRaises::FEATURE] = ['enabled' => true, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
        ApiRateRaises::forget();
        $this->clearCounts();
    }

    protected function tearDown(): void
    {
        $this->clearCounts();
        System::api_rate_fixed([]);
        System::clearCache();
        ApiRateRaises::forget();
        Features::reset();
        parent::tearDown();
    }

    protected function clearCounts(): void
    {
        $id = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id;
        RateLimiter::clear(md5('api' . UserApiKeys::siteHash() . ':' . $id));
    }

    protected function clientId(): string
    {
        return strval($this->getClientIdAndSecret()[0]);
    }

    /**
     * The limit of the calls of the user of the request, as the "api" limiter gives it.
     */
    protected function userLimit(): Limit
    {
        $limits = RateLimiter::limiter('api')(Request::create(exment_api_urls('api', 'version'), 'GET'));
        $limits = is_array($limits) ? $limits : [$limits];
        $id = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id;
        foreach ($limits as $limit) {
            if ($limit->key === UserApiKeys::siteHash() . ':' . $id) {
                return $limit;
            }
        }
        $this->fail('no limit of the user');
    }

    protected function actingWithToken(\Laravel\Passport\Contracts\ScopeAuthorizable $token): void
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user->withAccessToken($token);
        $this->be($user);
    }

    public function testTheClientOfEachKindOfToken(): void
    {
        $access = new AccessToken(['oauth_access_token_id' => 'no-such-token', 'oauth_client_id' => 'client-13', 'oauth_user_id' => '1', 'oauth_scopes' => ['*']]);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $this->assertSame('client-13', RouteServiceProvider::clientIdOfToken($access), 'Passport 13: from the claims');
        $this->assertSame([], $queries, 'the token row is not read');

        $model = (new Token())->forceFill(['id' => 'token-12', 'client_id' => 'client-12']);
        $this->assertSame('client-12', RouteServiceProvider::clientIdOfToken($model), 'Passport 12: the Token model');

        $this->assertNull(RouteServiceProvider::clientIdOfToken(new TransientToken()));
        $this->assertNull(RouteServiceProvider::clientIdOfToken(new AccessToken(['oauth_access_token_id' => 'x', 'oauth_client_id' => '', 'oauth_scopes' => []])));
        $this->assertNull(RouteServiceProvider::clientIdOfToken(null));
    }

    public function testAFixedLimitOfTheClientOfAPassport13Token(): void
    {
        $client = $this->clientId();
        $this->assertNull(ApiRateRaises::setFixed(['target_type' => 'client', 'target_id' => $client, 'per_minute' => 3], null));

        // a token of the client: its fixed limit, in place of the limit of the site
        $this->actingWithToken(new AccessToken(['oauth_access_token_id' => 'no-such-token', 'oauth_client_id' => $client, 'oauth_user_id' => '1', 'oauth_scopes' => ['*']]));
        $this->assertSame(3, $this->userLimit()->maxAttempts);

        // a token of another client: the limit of the site
        $this->actingWithToken(new AccessToken(['oauth_access_token_id' => 'no-such-token', 'oauth_client_id' => 'another-client', 'oauth_user_id' => '1', 'oauth_scopes' => ['*']]));
        $this->assertSame(10, $this->userLimit()->maxAttempts);

        // a temporary raise of the client goes above it
        ApiRateRaises::add(['target_type' => ApiRateRaise::TARGET_CLIENT, 'target_id' => $client, 'per_minute' => 20, 'hours' => 1, 'reason' => 'test'], null);
        $this->actingWithToken(new AccessToken(['oauth_access_token_id' => 'no-such-token', 'oauth_client_id' => $client, 'oauth_user_id' => '1', 'oauth_scopes' => ['*']]));
        $this->assertSame(20, $this->userLimit()->maxAttempts);
    }

    /**
     * Through the API with a real bearer token (the password grant of the test client): the
     * fixed limit of the client refuses the third call.
     */
    public function testARealTokenOfTheClient(): void
    {
        $token = $this->getAdminAccessToken();
        $this->assertNull(ApiRateRaises::setFixed(['target_type' => 'client', 'target_id' => $this->clientId(), 'per_minute' => 2], null));
        $this->clearCounts();

        // with the rate limit (ApiTestBase puts a pass-through in place of ThrottleRequests)
        $this->app->offsetUnset(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $url = exment_api_urls('api', 'version');
        $statuses = [];
        for ($i = 0; $i < 4; $i++) {
            System::clearRequestSession();
            \Auth::forgetGuards();
            $statuses[] = $this->withHeaders(['Authorization' => "Bearer $token"])->get($url)->getStatusCode();
        }
        $this->assertSame([200, 200, 429, 429], $statuses, 'the fixed limit of the client (2 a minute), not the limit of the site (10)');
    }
}
