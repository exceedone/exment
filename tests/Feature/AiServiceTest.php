<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Events\AiServiceRequestFinished;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AiService\AiService;
use Exceedone\Exment\Services\AiService\AiServiceClient;
use Exceedone\Exment\Services\AiService\AiServiceException;
use Exceedone\Exment\Services\AiService\AiServiceRequests;
use Exceedone\Exment\Services\AiService\CallbackSignature;
use Exceedone\Exment\Services\Encryption\ServerSecrets;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * The AI of exments.com, stage 1 (ISS03119): the settings (.env first, else the page, the token
 * kept encrypted and only its last 4 characters shown), the connection to a fake service (the
 * errors of the contract), the requests waiting for their result (the polling, the expiry, 429),
 * the callbacks (the signature, the age, the replays), and the feature off by default.
 */
class AiServiceTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->kept = [
            'exment.features_locked' => config('exment.features_locked'),
            'exment.ai_enable' => config('exment.ai_enable'),
            'exment.ai_service' => config('exment.ai_service'),
            'queue.default' => config('queue.default'),
        ];
        // a token of this test only (the site kept by the client is per token)
        $this->token = 'test-ai-token-' . bin2hex(random_bytes(8));
        config([
            'exment.features_locked' => '',
            'exment.ai_enable' => true,
            'exment.ai_service.host' => null,
            'exment.ai_service.key' => $this->token,
            'exment.ai_service.callback' => null,
            'exment.ai_service.callback_secret' => null,
            'exment.ai_service.rag' => null,
            'queue.default' => 'sync',
        ]);
        AiServiceRequests::$client = null;
        $this->feature(true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        AiServiceRequests::$client = null;
        config($this->kept);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function feature(bool $on): void
    {
        System::features([AiService::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function login(): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->be($user);
        return $user;
    }

    /**
     * The answer of GET /api/ai/site of the fake market.
     *
     * @return array<string, mixed>
     */
    protected function siteBody(int $credits = 1200): array
    {
        return [
            'site' => ['uuid' => 'site-uuid-1', 'name' => 'Test site', 'kind' => 'onprem', 'callback' => 'poll'],
            'subscription' => ['active' => true, 'plan' => 'standard', 'period_end' => '2027-12-31'],
            'features' => ['chatbot' => true, 'rag' => false, 'ocr' => true, 'assistant' => true],
            'credits' => ['available' => $credits, 'low' => $credits < 500, 'buy_url' => 'https://manage.exments.com/credits'],
            'token' => ['name' => 'site token', 'expires_at' => '2027-12-31', 'last4' => substr($this->token, -4)],
        ];
    }

    // ---------------------------------------------------------------- the feature

    public function testTheFeatureIsOffUntilTurnedOnAndItsUrlsAreNotFound(): void
    {
        $this->assertArrayHasKey(AiService::FEATURE, Features::core());
        $this->assertSame(Features::CATEGORY_AI, Features::category(AiService::FEATURE));
        $this->assertTrue(Features::isAi(AiService::FEATURE));
        // a feature of Exment that is not "on from the start": off on a new site and on a site updated
        $this->assertFalse(Features::core()[AiService::FEATURE]['default']);

        $this->feature(false);
        $this->assertFalse(AiService::enabled());
        $this->login();
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->get(admin_url('ai_service'), $headers)->assertNotFound();
        $this->post(admin_url('ai_service'), ['ai_service_key_new' => 'x'], $headers)->assertNotFound();
        $this->post(admin_url('ai_service/test'), [], $headers)->assertNotFound();

        // the callback too, even signed
        config(['exment.ai_service.callback' => 'push', 'exment.ai_service.callback_secret' => 'cb-secret']);
        $body = (string)json_encode(['request_id' => 'req-off', 'status' => 'completed']);
        $this->postCallback($body, CallbackSignature::sign($body, 'cb-secret', Carbon::now()->getTimestamp()))->assertNotFound();

        // the schedule does nothing
        $this->assertSame(0, AiServiceRequests::pollDue());
        $this->assertSame(\Exceedone\Exment\Services\AiService\AiService::FEATURE, ScheduledJobs::JOB_FEATURES['exment:ai-service-poll']);
        $this->assertArrayHasKey('exment:ai-service-poll', ScheduledJobs::JOBS);

        // on: the page is there
        $this->feature(true);
        $this->login();
        $this->get(admin_url('ai_service'))->assertOk();
    }

    public function testTurningItOnShowsWhatIsSent(): void
    {
        $this->feature(false);
        System::ai_policy_consents([]);
        System::clearCache();
        $this->login();
        $page = strval($this->get(admin_url('feature'))->assertOk()->getContent());
        $this->assertStringContainsString('name="features[' . AiService::FEATURE . '][ai_consent]"', $page);
        $this->assertStringContainsString(e(strval(exmtrans('ai_service.consent'))), $page);
        $this->assertStringContainsString('data-feature-ai-sends', $page);

        // not without the agreement
        $this->post(admin_url('feature'), ['features' => [AiService::FEATURE => ['present' => '1', 'enabled' => '1', 'all' => '1']], 'complete' => '1'])->assertRedirect();
        System::clearRequestSession();
        Features::reset();
        $this->assertFalse(Features::setting(AiService::FEATURE)['enabled']);
        $this->post(admin_url('feature'), ['features' => [AiService::FEATURE => ['present' => '1', 'enabled' => '1', 'all' => '1', 'ai_consent' => '1']], 'complete' => '1'])->assertRedirect();
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
        $this->assertTrue(AiService::enabled());
    }

    // ---------------------------------------------------------------- the settings

    public function testTheTokenOnTheScreenIsKeptEncryptedAndOnlyItsLast4Shown(): void
    {
        config(['exment.ai_service.key' => null]);
        $this->assertNull(AiService::key());
        $this->assertNull(AiService::keySource());
        $this->login();

        $screenKey = 'screen-ai-token-' . bin2hex(random_bytes(6)) . 'wxyz';
        $this->post(admin_url('ai_service'), ['ai_service_host' => '', 'ai_service_key_new' => $screenKey, 'ai_service_rag' => '1'])->assertRedirect(admin_url('ai_service'));
        System::clearCache();

        $stored = strval(\DB::table('systems')->where('system_name', AiService::SETTING_KEY)->value('system_value'));
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString($screenKey, $stored);
        $this->assertSame($screenKey, AiService::key());
        $this->assertSame(AiService::SOURCE_SCREEN, AiService::keySource());
        $this->assertSame('wxyz', AiService::keyLast4());
        $this->assertTrue(AiService::rag());
        $this->assertSame(AiService::DEFAULT_HOST, AiService::host());

        // the page shows the last 4 characters only
        $page = strval($this->get(admin_url('ai_service'))->assertOk()->getContent());
        $this->assertStringContainsString('wxyz', $page);
        $this->assertStringNotContainsString($screenKey, $page);

        // an empty box keeps the token; "remove" removes it
        $this->post(admin_url('ai_service'), ['ai_service_host' => '', 'ai_service_key_new' => ''])->assertRedirect();
        System::clearCache();
        $this->assertSame($screenKey, AiService::key());
        $this->post(admin_url('ai_service'), ['ai_service_host' => '', 'ai_service_key_new' => '', 'ai_service_key_clear' => '1'])->assertRedirect();
        System::clearCache();
        $this->assertNull(AiService::key());

        // .env comes first, and the secrets service of the server sets the same settings
        AiService::saveScreenKey('screen-key-0000');
        config(['exment.ai_service.key' => 'server-key-9999']);
        $this->assertSame('server-key-9999', AiService::key());
        $this->assertSame(AiService::SOURCE_SERVER, AiService::keySource());
        $this->assertSame('9999', AiService::keyLast4());
        $this->assertSame(['exment.ai_service.key'], ServerSecrets::map()['EXMENT_AI_SERVICE_KEY']);
        $this->assertSame(['exment.ai_service.callback_secret'], ServerSecrets::map()['EXMENT_AI_SERVICE_CALLBACK_SECRET']);
        $page = strval($this->get(admin_url('ai_service'))->assertOk()->getContent());
        $this->assertStringNotContainsString('server-key-9999', $page);
        $this->assertStringNotContainsString('name="ai_service_key_new"', $page);
    }

    public function testTheHostIsHttpsOnly(): void
    {
        $this->assertSame('https://api.exments.com', AiService::DEFAULT_HOST);
        $this->assertSame(AiService::DEFAULT_HOST, AiService::host());
        $this->assertSame('https://ai.example.com', AiService::normalizeHost('https://ai.example.com/'));
        $this->assertNull(AiService::normalizeHost('http://ai.example.com'));
        $this->assertNull(AiService::normalizeHost('https://user:pass@ai.example.com'));
        $this->assertNull(AiService::normalizeHost('ftp://ai.example.com'));
        $this->assertNull(AiService::normalizeHost('javascript:alert(1)'));

        $this->login();
        $this->post(admin_url('ai_service'), ['ai_service_host' => 'http://ai.example.com'])->assertSessionHasErrors('ai_service_host');
        System::clearCache();
        $this->assertSame(AiService::DEFAULT_HOST, AiService::host());
        $this->post(admin_url('ai_service'), ['ai_service_host' => 'https://ai.example.com/'])->assertRedirect(admin_url('ai_service'));
        System::clearCache();
        $this->assertSame('https://ai.example.com', AiService::host());

        // .env first; a host of .env that is not https is not used at all
        config(['exment.ai_service.host' => 'https://env.example.com']);
        $this->assertSame('https://env.example.com', AiService::host());
        config(['exment.ai_service.host' => 'http://env.example.com']);
        $this->assertSame('', AiService::host());
        $this->assertFalse(AiService::configured());
        try {
            AiServiceClient::make()->site(true);
            $this->fail('a host that is not https is not called');
        } catch (AiServiceException $e) {
            $this->assertSame(AiServiceException::NOT_CONFIGURED, $e->errorCode);
        }

        // poll only on a site on its own server; push only with the secret of the callbacks
        $modes = [AiService::callback()];
        config(['exment.ai_service.callback' => 'push']);
        $modes[] = AiService::callback();
        config(['exment.ai_service.callback_secret' => 'cb-secret']);
        $modes[] = AiService::callback();
        $this->assertSame([AiService::CALLBACK_POLL, AiService::CALLBACK_POLL, AiService::CALLBACK_PUSH], $modes);
    }

    // ---------------------------------------------------------------- the connection

    public function testTheConnectionTest(): void
    {
        Http::fake(['https://api.exments.com/api/ai/site' => Http::response($this->siteBody(300), 200)]);
        $this->login();

        $response = $this->postJson(admin_url('ai_service/test'));
        $response->assertOk()->assertJson(['ok' => true, 'site' => [
            'site' => ['name' => 'Test site', 'kind' => 'onprem'],
            'subscription' => ['active' => true, 'plan' => 'standard'],
            'credits' => ['available' => 300, 'low' => true, 'buy_url' => 'https://manage.exments.com/credits'],
        ]]);
        Http::assertSent(function (ClientRequest $request) {
            return $request->url() === 'https://api.exments.com/api/ai/site'
                && $request->hasHeader('Authorization', 'Bearer ' . $this->token)
                && $request->hasHeader('Accept', 'application/json');
        });

        // kept 5 minutes: the page and the client ask nothing more
        $site = AiServiceClient::make()->site();
        $this->assertSame(300, $site['credits']['available']);
        Http::assertSentCount(1);

        // the page: the plan, the credits low with the link to buy, the last 4 of the token
        $page = strval($this->get(admin_url('ai_service'))->assertOk()->getContent());
        $this->assertStringContainsString('data-ai-service-low-credits', $page);
        $this->assertStringContainsString('href="https://manage.exments.com/credits"', $page);
        $this->assertStringContainsString('standard', $page);
        $this->assertStringNotContainsString($this->token, $page);
        Http::assertSentCount(1);

        // low: fewer than 500, also when the service does not say it
        $normalized = AiServiceClient::normalizeSite(['credits' => ['available' => 499, 'buy_url' => 'javascript:alert(1)']]);
        $this->assertTrue($normalized['credits']['low']);
        $this->assertNull($normalized['credits']['buy_url'], 'only an https link');
        $this->assertFalse(AiServiceClient::normalizeSite(['credits' => ['available' => 500]])['credits']['low']);
    }

    public function testTheErrorsOfTheService(): void
    {
        /** @var mixed $answer the answer of the fake service, or what it throws */
        $answer = null;
        Http::fake(function () use (&$answer) {
            if ($answer instanceof \Throwable) {
                throw $answer;
            }
            return $answer;
        });
        $cases = [
            [401, ['message' => 'bad', 'error_code' => 'invalid_token'], [], AiServiceException::INVALID_TOKEN],
            [401, [], [], AiServiceException::INVALID_TOKEN],
            [403, ['message' => 'the token cannot call the AI', 'error_code' => 'missing_ability'], [], AiServiceException::MISSING_ABILITY],
            // an error_code of the contract in the body wins over the status
            [500, ['message' => 'x', 'error_code' => 'rate_limited'], [], AiServiceException::RATE_LIMITED],
            [403, ['message' => 'x', 'error_code' => 'no_subscription'], [], AiServiceException::NO_SUBSCRIPTION],
            [403, ['message' => 'x', 'error_code' => 'feature_not_in_plan'], [], AiServiceException::FEATURE_NOT_IN_PLAN],
            [403, ['message' => 'x', 'error_code' => 'site_inactive'], [], AiServiceException::SITE_INACTIVE],
            [429, ['message' => 'x', 'error_code' => 'insufficient_credits', 'buy_url' => 'https://manage.exments.com/credits'], [], AiServiceException::INSUFFICIENT_CREDITS],
            [429, ['message' => 'x', 'error_code' => 'rate_limited'], ['Retry-After' => '30'], AiServiceException::RATE_LIMITED],
            [404, ['message' => 'x', 'error_code' => 'expired'], [], AiServiceException::EXPIRED],
            [500, ['message' => 'x'], [], AiServiceException::UNREACHABLE],
            [503, [], [], AiServiceException::UNREACHABLE],
        ];
        $client = new AiServiceClient(AiService::DEFAULT_HOST, $this->token);
        foreach ($cases as [$status, $body, $headers, $code]) {
            $answer = Http::response($body, $status, $headers);
            try {
                $client->site(true);
                $this->fail("{$status} {$code}: no exception");
            } catch (AiServiceException $e) {
                $this->assertSame($code, $e->errorCode, "{$status} " . json_encode($body));
                $this->assertSame($status, $e->status);
                $this->assertSame(in_array($code, [AiServiceException::RATE_LIMITED, AiServiceException::UNREACHABLE], true), $e->retryable(), $code);
                $this->assertStringNotContainsString($this->token, $e->getMessage());
                if ($code === AiServiceException::INSUFFICIENT_CREDITS) {
                    $this->assertSame('https://manage.exments.com/credits', $e->buyUrl);
                }
            }
        }
        // the seconds of Retry-After
        $answer = Http::response(['message' => 'x', 'error_code' => 'rate_limited'], 429, ['Retry-After' => '30']);
        try {
            $client->site(true);
            $this->fail('no exception');
        } catch (AiServiceException $e) {
            $this->assertSame(30, $e->retryAfter);
        }
        // a 404 with not_found: a request the service does not know (or of another site)
        $answer = Http::response(['message' => 'x', 'error_code' => 'not_found'], 404);
        try {
            $client->request('req-other-site');
            $this->fail('no exception');
        } catch (AiServiceException $e) {
            $this->assertSame(AiServiceException::NOT_FOUND, $e->errorCode);
            $this->assertFalse($e->retryable());
            $this->assertNotSame(AiServiceException::textOf(AiServiceException::EXPIRED), $e->text());
        }
        // a 404 of a request: expired (kept 24 hours by the service); of the site: not the service
        $answer = Http::response(['message' => 'not found'], 404);
        try {
            $client->request('req-gone');
            $this->fail('no exception');
        } catch (AiServiceException $e) {
            $this->assertSame(AiServiceException::EXPIRED, $e->errorCode);
        }
        try {
            $client->site(true);
            $this->fail('no exception');
        } catch (AiServiceException $e) {
            $this->assertSame(AiServiceException::BAD_RESPONSE, $e->errorCode);
        }
        // not reached at all
        $answer = new ConnectionException('timed out');
        try {
            $client->site(true);
            $this->fail('no exception');
        } catch (AiServiceException $e) {
            $this->assertSame(AiServiceException::UNREACHABLE, $e->errorCode);
        }

        // each code has its text in the 7 languages
        foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $lang) {
            foreach (AiServiceException::CODES as $code) {
                $key = 'exment::exment.ai_service.errors.' . $code;
                $this->assertNotSame($key, trans($key, [], $lang), "{$lang} {$code}");
            }
        }

        // the page tells the error of the test
        $this->login();
        $answer = Http::response(['message' => 'x', 'error_code' => 'no_subscription'], 403);
        $this->postJson(admin_url('ai_service/test'))->assertStatus(422)->assertJson(['ok' => false, 'code' => 'no_subscription']);
        $this->post(admin_url('ai_service/test'))->assertRedirect(admin_url('ai_service'));
        $page = strval($this->get(admin_url('ai_service'))->assertOk()->getContent());
        $this->assertStringContainsString('data-ai-service-error="no_subscription"', $page);
    }

    // ---------------------------------------------------------------- the requests

    public function testThePollingOfARequest(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-01 10:00:00'));
        $finished = [];
        Event::listen(AiServiceRequestFinished::class, function (AiServiceRequestFinished $event) use (&$finished) {
            $finished[] = $event->request->request_id;
        });
        $answer = null;
        Http::fake(function (ClientRequest $request) use (&$answer) {
            return $answer;
        });

        $row = AiServiceRequests::track('req-poll-1', 'chatbot');
        $this->assertSame(AiServiceRequest::PENDING, $row->status);
        $this->assertSame('2027-04-01 10:00:05', $row->next_poll_at?->format('Y-m-d H:i:s'), 'the first poll after 5 seconds');
        $this->assertSame('2027-04-01 10:10:00', $row->expires_at?->format('Y-m-d H:i:s'), 'pending 10 minutes at most');
        $this->assertSame([5, 10, 20, 40, 60, 60], array_map(fn ($n) => AiServiceRequests::interval($n), [0, 1, 2, 3, 4, 9]));

        // not yet its time: the schedule leaves it
        $this->assertSame(0, AiServiceRequests::pollDue());
        Http::assertNothingSent();

        // 429 rate_limited: still pending, not asked before the Retry-After
        Carbon::setTestNow(Carbon::parse('2027-04-01 10:00:05'));
        $answer = Http::response(['message' => 'slow down', 'error_code' => 'rate_limited'], 429, ['Retry-After' => '45']);
        $this->assertSame(1, AiServiceRequests::pollDue());
        $row->refresh();
        $this->assertSame(AiServiceRequest::PENDING, $row->status);
        $this->assertSame(AiServiceException::RATE_LIMITED, $row->error_code);
        $this->assertSame('2027-04-01 10:00:50', $row->next_poll_at?->format('Y-m-d H:i:s'));
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://api.exments.com/api/ai/requests/req-poll-1');

        // 5xx: still pending too
        Carbon::setTestNow(Carbon::parse('2027-04-01 10:00:50'));
        $answer = Http::response([], 502);
        AiServiceRequests::poll($row);
        $row->refresh();
        $this->assertSame(AiServiceRequest::PENDING, $row->status);
        $this->assertSame(AiServiceException::UNREACHABLE, $row->error_code);

        // pending while the service works (as the market answers): still waiting, asked again later
        Carbon::setTestNow(Carbon::parse('2027-04-01 10:01:30'));
        $answer = Http::response(['request_id' => 'req-poll-1', 'status' => 'pending'], 200);
        AiServiceRequests::poll($row);
        $row->refresh();
        $this->assertSame(AiServiceRequest::PENDING, $row->status);
        $this->assertSame('2027-04-01 10:02:10', $row->next_poll_at?->format('Y-m-d H:i:s'), 'the back-off goes on');

        // 429 with Retry-After: 5 (as the market answers): the back-off is longer, it is kept
        Carbon::setTestNow(Carbon::parse('2027-04-01 10:01:40'));
        $answer = Http::response(['message' => 'slow down', 'error_code' => 'rate_limited'], 429, ['Retry-After' => '5']);
        AiServiceRequests::poll($row);
        $row->refresh();
        $this->assertSame(AiServiceRequest::PENDING, $row->status);
        $this->assertSame('2027-04-01 10:02:40', $row->next_poll_at?->format('Y-m-d H:i:s'));

        // processing
        Carbon::setTestNow(Carbon::parse('2027-04-01 10:02:00'));
        $answer = Http::response(['request_id' => 'req-poll-1', 'status' => 'processing'], 200);
        AiServiceRequests::poll($row);
        $row->refresh();
        $this->assertSame(AiServiceRequest::PROCESSING, $row->status);
        $this->assertNull($row->error_code);

        // completed: the answer kept encrypted, the event told
        $answer = Http::response(['request_id' => 'req-poll-1', 'status' => 'completed', 'action_type' => 'chatbot',
            'output_data' => ['answer' => 'secret answer 42'], 'usage' => ['credits' => 3]], 200);
        AiServiceRequests::poll($row);
        $row->refresh();
        $this->assertSame(AiServiceRequest::COMPLETED, $row->status);
        $this->assertSame(['answer' => 'secret answer 42'], $row->output());
        $this->assertStringNotContainsString('secret answer 42', strval($row->output_data));
        $this->assertSame(['credits' => 3], $row->usageArray());
        $this->assertNull($row->next_poll_at);
        $this->assertSame(['req-poll-1'], $finished);
        $this->assertFalse($row->isOpen());
        $this->assertFalse(AiServiceRequests::hasOpen());

        // 429 until the 10 minutes pass: expired
        Carbon::setTestNow(Carbon::parse('2027-04-01 11:00:00'));
        $late = AiServiceRequests::track('req-poll-2', 'ocr');
        $answer = Http::response(['message' => 'x', 'error_code' => 'rate_limited'], 429);
        Carbon::setTestNow(Carbon::parse('2027-04-01 11:05:00'));
        AiServiceRequests::poll($late);
        $this->assertSame(AiServiceRequest::PENDING, $late->refresh()->status);
        Carbon::setTestNow(Carbon::parse('2027-04-01 11:10:00'));
        $this->assertSame(1, AiServiceRequests::pollDue());
        $late->refresh();
        $this->assertSame(AiServiceRequest::FAILED, $late->status);
        $this->assertSame(AiServiceException::EXPIRED, $late->error_code);

        // the codes that end a request
        foreach ([
            [403, 'no_subscription'], [403, 'feature_not_in_plan'], [403, 'site_inactive'], [429, 'insufficient_credits'], [404, 'expired'], [404, 'not_found'],
        ] as $i => [$status, $code]) {
            $failed = AiServiceRequests::track('req-fatal-' . $i);
            $answer = Http::response(['message' => 'x', 'error_code' => $code], $status);
            AiServiceRequests::poll($failed);
            $failed->refresh();
            $this->assertSame(AiServiceRequest::FAILED, $failed->status, $code);
            $this->assertSame($code, $failed->error_code);
        }

        // failed by the service
        $byService = AiServiceRequests::track('req-failed');
        $answer = Http::response(['request_id' => 'req-failed', 'status' => 'failed', 'error' => 'the document cannot be read', 'error_code' => 'unreadable'], 200);
        AiServiceRequests::poll($byService);
        $byService->refresh();
        $this->assertSame(AiServiceRequest::FAILED, $byService->status);
        $this->assertSame('unreadable', $byService->error_code);
        $this->assertSame('the document cannot be read', $byService->error_message);
    }

    public function testAWrongTokenFailsAndTellsTheAdministratorsOnceADay(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-02 09:00:00'));
        System::ai_service_token_notice_at(null);
        System::clearCache();
        $answer = Http::response(['message' => 'bad token', 'error_code' => 'invalid_token'], 401);
        Http::fake(function () use (&$answer) {
            return $answer;
        });
        $subject = strval(exmtrans('ai_service.notice_subject'));
        $notices = fn () => \Exceedone\Exment\Model\NotifyNavbar::withoutGlobalScopes()->where('notify_subject', $subject)->count();
        $admins = count(\Exceedone\Exment\Services\PluginDistribution\AdminNotices::administrators());

        $first = AiServiceRequests::track('req-token-1');
        AiServiceRequests::poll($first);
        $first->refresh();
        $this->assertSame(AiServiceRequest::FAILED, $first->status);
        $this->assertSame(AiServiceException::INVALID_TOKEN, $first->error_code);
        $this->assertSame($admins, $notices());
        $this->assertNotNull(System::ai_service_token_notice_at());

        // 403 missing_ability: the same (the token without the ability), not told again the same day
        $answer = Http::response(['message' => 'no ability', 'error_code' => 'missing_ability'], 403);
        $ability = AiServiceRequests::track('req-token-ability');
        AiServiceRequests::poll($ability);
        $ability->refresh();
        $this->assertSame(AiServiceRequest::FAILED, $ability->status);
        $this->assertSame(AiServiceException::MISSING_ABILITY, $ability->error_code);
        $this->assertSame($admins, $notices());
        $answer = Http::response(['message' => 'bad token', 'error_code' => 'invalid_token'], 401);

        // the same day: not told again
        Carbon::setTestNow(Carbon::parse('2027-04-02 20:00:00'));
        $second = AiServiceRequests::track('req-token-2');
        AiServiceRequests::poll($second);
        $this->assertSame(AiServiceException::INVALID_TOKEN, $second->refresh()->error_code);
        $this->assertSame($admins, $notices());
        $this->assertFalse(AiServiceRequests::notifyInvalidToken());

        // a day later: told again
        Carbon::setTestNow(Carbon::parse('2027-04-03 09:00:01'));
        $this->assertTrue(AiServiceRequests::notifyInvalidToken());
        $this->assertSame($admins * 2, $notices());

        // a day later again: missing_ability tells them too
        Carbon::setTestNow(Carbon::parse('2027-04-04 09:00:02'));
        $answer = Http::response(['message' => 'no ability', 'error_code' => 'missing_ability'], 403);
        AiServiceRequests::poll(AiServiceRequests::track('req-token-ability-2'));
        $this->assertSame($admins * 3, $notices());
    }

    // ---------------------------------------------------------------- sending a request

    public function testSendingARequestWithTheTokenOfTheSite(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-05 09:00:00'));
        System::ai_service_token_notice_at(null);
        System::clearCache();
        /** @var mixed $answer */
        $answer = Http::response(['request_id' => 'req-submit-1', 'status' => 'pending'], 202);
        $sent = 0;
        Http::fake(function () use (&$answer, &$sent) {
            $sent++;
            if ($answer instanceof \Throwable) {
                throw $answer;
            }
            return $answer;
        });

        // accepted (202): kept to wait for its result; the token as a Bearer token, the body as JSON
        $row = AiServiceRequests::submit('ocr', 'ai/ocr', ['file_name' => 'a.pdf'], ['X-Idempotency-Key' => 'ocr:1:abc']);
        $this->assertSame('req-submit-1', $row->request_id);
        $this->assertSame('ocr', $row->action_type);
        $this->assertSame(AiServiceRequest::PENDING, $row->status);
        $this->assertTrue($row->isOpen());
        Http::assertSent(function (ClientRequest $request) {
            return $request->method() === 'POST'
                && $request->url() === AiService::DEFAULT_HOST . '/api/ai/ocr'
                && $request->hasHeader('Authorization', 'Bearer ' . $this->token)
                && $request->hasHeader('X-Idempotency-Key', 'ocr:1:abc')
                && $request['file_name'] === 'a.pdf';
        });

        // an answer already completed: kept as completed, its output encrypted
        Event::fake([AiServiceRequestFinished::class]);
        $answer = Http::response(['request_id' => 'req-submit-2', 'status' => 'completed', 'output_data' => ['text' => 'done']], 200);
        $done = AiServiceRequests::submit('chatbot', 'ai/chatbot', ['question' => 'q']);
        $this->assertSame(AiServiceRequest::COMPLETED, $done->status);
        $this->assertFalse($done->isOpen());
        Event::assertDispatched(AiServiceRequestFinished::class);

        // an answer without a request_id: bad_response, nothing kept
        $answer = Http::response(['status' => 'pending'], 202);
        $this->assertSubmitFails(AiServiceException::BAD_RESPONSE);
        // the errors of the service: thrown as they are, not tried again, nothing kept
        $answer = Http::response(['message' => 'x', 'error_code' => 'insufficient_credits', 'buy_url' => 'https://manage.exments.com/credits'], 429);
        $e = $this->assertSubmitFails(AiServiceException::INSUFFICIENT_CREDITS);
        $this->assertSame('https://manage.exments.com/credits', $e->buyUrl);
        $this->assertNotSame('', $e->text());
        $answer = Http::response(['message' => 'x', 'error_code' => 'rate_limited'], 429, ['Retry-After' => '20']);
        $e = $this->assertSubmitFails(AiServiceException::RATE_LIMITED);
        $this->assertSame(20, $e->retryAfter);
        $answer = Http::response([], 503);
        $this->assertSubmitFails(AiServiceException::UNREACHABLE);
        $answer = new ConnectionException('no answer');
        $this->assertSubmitFails(AiServiceException::UNREACHABLE);

        // a token not taken: the system administrators are told
        $answer = Http::response(['message' => 'bad', 'error_code' => 'invalid_token'], 401);
        $e = $this->assertSubmitFails(AiServiceException::INVALID_TOKEN);
        $this->assertStringNotContainsString($this->token, $e->getMessage());
        $this->assertNotNull(System::ai_service_token_notice_at());

        // a path that is not one of the service: nothing sent
        $before = $sent;
        foreach (['../ai/site', 'https://evil.example/ai', 'ai/ocr?x=1', ''] as $path) {
            try {
                AiServiceRequests::submit('ocr', $path, []);
                $this->fail("{$path}: no exception");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        // no token: not_configured, nothing sent
        config(['exment.ai_service.key' => null]);
        $this->assertSubmitFails(AiServiceException::NOT_CONFIGURED);
        config(['exment.ai_service.key' => $this->token]);

        // the feature off: disabled, nothing sent
        $this->feature(false);
        $e = $this->assertSubmitFails(AiServiceException::DISABLED);
        $this->assertNotSame('', $e->text());
        $this->assertSame($before, $sent, 'something was sent');
        $this->assertSame(1, AiServiceRequest::query()->where('request_id', 'like', 'req-submit-%')->where('status', AiServiceRequest::PENDING)->count());
    }

    protected function assertSubmitFails(string $code): AiServiceException
    {
        $before = AiServiceRequest::query()->count();
        try {
            AiServiceRequests::submit('ocr', 'ai/ocr', ['file_name' => 'a.pdf']);
        } catch (AiServiceException $e) {
            $this->assertSame($code, $e->errorCode);
            $this->assertSame($before, AiServiceRequest::query()->count(), "{$code}: a request was kept");
            return $e;
        }
        $this->fail("{$code}: no exception");
    }

    // ---------------------------------------------------------------- the callbacks

    /**
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function postCallback(string $body, ?string $signature)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (!is_null($signature)) {
            $server['HTTP_X_EXMENT_SIGNATURE'] = $signature;
        }
        return $this->call('POST', route('exment.ai_service_callback'), [], [], [], $server, $body);
    }

    public function testTheCallbacks(): void
    {
        $secret = 'cb-secret-' . bin2hex(random_bytes(6));
        $requestId = 'req-cb-' . bin2hex(random_bytes(4));
        AiServiceRequests::track($requestId, 'assistant');
        $body = (string)json_encode(['request_id' => $requestId, 'status' => 'completed', 'output_data' => ['text' => 'done'], 'usage' => ['credits' => 1]]);
        $now = Carbon::now()->getTimestamp();

        // a site that polls has no callback
        $this->postCallback($body, CallbackSignature::sign($body, $secret, $now))->assertNotFound();

        config(['exment.ai_service.callback' => 'push', 'exment.ai_service.callback_secret' => $secret]);
        // no signature, a wrong one, another secret, another body
        $this->postCallback($body, null)->assertStatus(401);
        $this->postCallback($body, 't=' . $now . ',v1=' . str_repeat('0', 64))->assertStatus(401)->assertJson(['message' => CallbackSignature::BAD]);
        $this->postCallback($body, CallbackSignature::sign($body, 'another-secret', $now))->assertStatus(401);
        $this->postCallback($body . ' ', CallbackSignature::sign($body, $secret, $now))->assertStatus(401);
        // older than 5 minutes
        $this->postCallback($body, CallbackSignature::sign($body, $secret, $now - 301))->assertStatus(401)->assertJson(['message' => CallbackSignature::EXPIRED]);
        $this->assertSame(AiServiceRequest::PENDING, AiServiceRequest::query()->where('request_id', $requestId)->value('status'));

        // good: the same handler as the polling
        $signature = CallbackSignature::sign($body, $secret, $now);
        $this->postCallback($body, $signature)->assertOk()->assertJson(['result' => true, 'status' => 'completed']);
        /** @var AiServiceRequest $row */
        $row = AiServiceRequest::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame(AiServiceRequest::COMPLETED, $row->status);
        $this->assertSame(['text' => 'done'], $row->output());

        // the same again within the 5 minutes: a replay
        $this->postCallback($body, $signature)->assertStatus(409)->assertJson(['message' => CallbackSignature::REPLAY]);

        // a request the site does not know
        $other = (string)json_encode(['request_id' => 'req-unknown', 'status' => 'completed']);
        $this->postCallback($other, CallbackSignature::sign($other, $secret, $now))->assertNotFound();

        // the signature itself
        $this->assertSame(CallbackSignature::OK, CallbackSignature::verify(CallbackSignature::sign('{}', 's', 1000), '{}', 's', 1100));
        $this->assertSame(CallbackSignature::EXPIRED, CallbackSignature::verify(CallbackSignature::sign('{}', 's', 1000), '{}', 's', 1301));
        $this->assertSame(CallbackSignature::BAD, CallbackSignature::verify('v1=' . str_repeat('a', 64), '{}', 's', 1000));
        $this->assertSame(CallbackSignature::BAD, CallbackSignature::verify(CallbackSignature::sign('{}', 's', 1000), '{}', '', 1000));
    }
}
