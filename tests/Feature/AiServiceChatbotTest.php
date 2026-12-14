<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Form\Navbar\AiChatNav;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AnthropicProvider;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiService\AiService;
use Exceedone\Exment\Services\AiService\AiServiceChatbot;
use Exceedone\Exment\Services\AiService\AiServiceFeatures;
use Exceedone\Exment\Services\AiService\AiServiceRequests;
use Exceedone\Exment\Services\AiService\Chatbot\ChatbotMarketShape;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

/**
 * The AI of exments.com, stage 3 (ISS03119): the chatbot (no search of the files), with the AI of
 * exments.com (AiServiceRequests::submit() and the polling, against a fake market: Http::fake) or with
 * BYO AI (the provider of the AI workers, with a client of the package that answers what the test wrote,
 * as Unit\AiProviderTest). Off by default; the question and the turns before it masked; the same send
 * log as AI-OCR (never the question nor the answer); the answer given once to the person who asked.
 */
class AiServiceChatbotTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    /** @var mixed */
    protected $keptGuard;

    protected string $token = '';

    protected string $key = '';

    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->kept = [
            'exment.features_locked' => config('exment.features_locked'),
            'exment.ai_enable' => config('exment.ai_enable'),
            'exment.ai_agent' => config('exment.ai_agent'),
            'exment.ai_service' => config('exment.ai_service'),
            'queue.default' => config('queue.default'),
        ];
        $this->keptGuard = System::ai_guard();
        $this->token = 'test-chat-token-' . bin2hex(random_bytes(8));
        $this->key = 'sk-ant-test-' . bin2hex(random_bytes(8));
        config([
            'exment.features_locked' => '',
            'exment.ai_enable' => true,
            'exment.ai_agent.provider' => 'anthropic',
            'exment.ai_agent.anthropic.api_key' => $this->key,
            'exment.ai_agent.anthropic.base_url' => null,
            'exment.ai_agent.fallbacks' => '',
            'exment.ai_service.host' => null,
            'exment.ai_service.key' => $this->token,
            'exment.ai_service.callback' => null,
            'exment.ai_service.callback_secret' => null,
            'exment.ai_service.rag' => null,
            'queue.default' => 'sync',
        ]);
        System::ai_guard([]);
        AiGuard::reset();
        AiMasking::reset();
        AiProviders::reset();
        AiServiceRequests::$client = null;
        $this->features(false, false);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        AiServiceRequests::$client = null;
        System::ai_service_chatbot(null);
        System::ai_chatbot_byo_model('');
        System::ai_service_site_callback(null);
        System::ai_guard($this->keptGuard ?? []);
        AiGuard::reset();
        config($this->kept);
        $this->features(false, false);
        AiMasking::reset();
        AiProviders::reset();
        parent::tearDown();
    }

    protected function features(bool $service, bool $agents): void
    {
        System::features([
            AiService::FEATURE => ['enabled' => $service, 'role_groups' => null],
            AiAgents::FEATURE => ['enabled' => $agents, 'role_groups' => null],
        ]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function choose(string $choice): void
    {
        AiServiceFeatures::save(AiServiceFeatures::CHATBOT, $choice);
        System::clearCache();
        System::clearRequestSession();
    }

    protected function model(string $model): void
    {
        System::ai_chatbot_byo_model($model);
        System::clearCache();
        System::clearRequestSession();
    }

    protected function login(string $loginId = TestDefine::TESTDATA_USER_LOGINID_ADMIN): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        return $user;
    }

    protected function url(string $path = ''): string
    {
        return admin_url('ai_chat') . ($path !== '' ? '/' . $path : '');
    }

    /**
     * An answer of the Messages API as the package gives it (the properties read).
     */
    protected function message(string $stopReason, string $text, string $model = 'claude-sonnet-5-5'): object
    {
        return (object)[
            'id' => 'msg_test_' . bin2hex(random_bytes(4)),
            'model' => $model,
            'stopReason' => $stopReason,
            'stopDetails' => null,
            'content' => $text === '' ? [] : [(object)['type' => 'text', 'text' => $text]],
            'usage' => (object)['inputTokens' => 800, 'outputTokens' => 40, 'cacheReadInputTokens' => 0, 'cacheCreationInputTokens' => 0],
        ];
    }

    /**
     * The client of the package for the provider of BYO AI: messages->create answers in their order, or throws.
     *
     * @param array<int, object> $answers
     */
    protected function client(array $answers): mixed
    {
        $messages = new class ($answers) {
            /** @var array<int, array<int|string, mixed>> */
            public array $calls = [];
            public ?\Throwable $throw = null;

            /** @param array<int, object> $answers */
            public function __construct(public array $answers)
            {
            }

            public function create(mixed ...$params): object
            {
                $this->calls[] = $params;
                if (isset($this->throw)) {
                    throw $this->throw;
                }
                return array_shift($this->answers) ?? throw new \RuntimeException('no answer left');
            }
        };
        $client = (object)['messages' => $messages];
        AiProviders::fake(new AnthropicProvider($client));
        return $client;
    }

    // ---------------------------------------------------------------- off by default

    public function testOffByDefaultAndNothingIsSent(): void
    {
        Http::fake();
        $client = $this->client([]);
        $this->assertSame(AiServiceFeatures::BYO, AiServiceFeatures::choice(AiServiceFeatures::CHATBOT));
        $this->assertSame('', AiServiceFeatures::byoModel(AiServiceFeatures::CHATBOT));
        $this->assertFalse(AiServiceChatbot::available());
        $this->assertSame('', (string)new AiChatNav());

        $this->login();
        $this->get($this->url(), static::AJAX)->assertNotFound();
        $this->post($this->url(), ['question' => 'hello'], static::AJAX)->assertNotFound();
        $this->get($this->url('00000000-0000-0000-0000-000000000000'), static::AJAX)->assertNotFound();

        // the connection on, the chatbot still on BYO AI without a model: off
        $this->features(true, true);
        $this->assertFalse(AiServiceChatbot::available());
        // BYO AI chosen with a model, the AI workers off: off
        $this->model('claude-sonnet-5-5');
        $this->features(true, false);
        $this->assertFalse(AiServiceChatbot::available());
        // exments.com chosen, the connection off: off (not BYO AI behind the back of the administrator)
        $this->choose(AiServiceFeatures::SERVICE);
        $this->features(false, true);
        $this->assertFalse(AiServiceChatbot::available());

        Http::assertNothingSent();
        $this->assertCount(0, $client->messages->calls);
    }

    public function testTheChoiceOnThePages(): void
    {
        $this->features(true, true);
        $this->login();
        $this->get(admin_url('ai_service'))->assertOk()->assertSee('ai_service_chatbot', false);
        $this->post(admin_url('ai_service'), ['ai_service_chatbot' => AiServiceFeatures::SERVICE])->assertRedirect();
        System::clearCache();
        $this->assertSame(AiServiceFeatures::SERVICE, AiServiceFeatures::choice(AiServiceFeatures::CHATBOT));
        // the choice of AI-OCR is not changed by it
        $this->assertSame(AiServiceFeatures::BYO, AiServiceFeatures::choice(AiServiceFeatures::OCR));
        $this->post(admin_url('ai_service'), ['ai_service_chatbot' => 'other'])->assertRedirect();
        System::clearCache();
        $this->assertSame(AiServiceFeatures::BYO, AiServiceFeatures::choice(AiServiceFeatures::CHATBOT));

        // the guard of BYO AI: a model allowed is kept, another is not
        $this->get(admin_url('ai_guard'))->assertOk()->assertSee('ai_chatbot_byo_model', false);
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_chatbot_byo_model' => 'claude-haiku-5-5'])->assertRedirect();
        System::clearCache();
        $this->assertSame('claude-haiku-5-5', AiServiceFeatures::byoModel(AiServiceFeatures::CHATBOT));
        $this->assertSame('', AiServiceFeatures::byoOcrModel());
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_chatbot_byo_model' => 'claude-not-a-model'])->assertRedirect();
        System::clearCache();
        $this->assertSame('', AiServiceFeatures::byoModel(AiServiceFeatures::CHATBOT));

        // a model the guard does not allow any more: not used
        $this->model('claude-sonnet-5-5');
        $this->assertTrue(AiServiceChatbot::available());
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, ['anthropic'], ['claude-opus-5-5']);
        $this->assertFalse(AiServiceChatbot::available());
    }

    // ---------------------------------------------------------------- the AI of exments.com

    public function testAQuestionIsSentAsTheMarketTakesItAndAnsweredOnce(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-05 09:00:00'));
        $this->features(true, false);
        $this->choose(AiServiceFeatures::SERVICE);
        $requestId = '';
        /** @var array<string, mixed> $state */
        $state = ['status' => 'processing'];
        Http::fake(function (ClientRequest $request) use (&$requestId, &$state) {
            if ($request->method() === 'POST') {
                $requestId = strval($request['request_id']);
                return Http::response(['status' => 'accepted', 'request_id' => $requestId, 'queue' => 'high', 'message' => 'queued'], 202);
            }
            return Http::response(['request_id' => $requestId, 'action_type' => 'chatbot_ask'] + $state, 200);
        });

        $this->assertTrue(AiServiceChatbot::available());
        $this->assertStringContainsString('data-ai-chat-nav', (string)new AiChatNav());
        $this->login();
        $this->get($this->url())->assertOk()->assertSee('data-ai-chat-url', false);

        $response = $this->post($this->url(), [
            'question' => 'Write to taro@example.com about the plan',
            'history' => [
                ['question' => 'Hello', 'answer' => 'Hi, how can I help?'],
                ['question' => 'no answer'],
                'not a turn',
            ],
        ], static::AJAX);
        $response->assertOk()->assertJson(['result' => true, 'status' => AiServiceRequest::PENDING]);
        $this->assertSame($requestId, $response->json('request_id'));
        $this->assertMatchesRegularExpression('/^[0-9a-f\-]{36}$/', $requestId);

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request) {
            $data = $request->data();
            return $request->method() === 'POST'
                && $request->url() === AiService::DEFAULT_HOST . '/api/' . ChatbotMarketShape::PATH
                && $request->hasHeader('Authorization', 'Bearer ' . $this->token)
                && !$request->isMultipart()
                && $data['user_id'] === intval(\Exment::getUserId())
                && $data['mode'] === 'extended'
                && $data['version'] === ChatbotMarketShape::VERSION
                // masked before it is sent
                && $data['input_data']['question'] === 'Write to ' . AiMasking::MASK . ' about the plan'
                // only the turns with a question and its answer
                && $data['input_data']['history'] === [['question' => 'Hello', 'answer' => 'Hi, how can I help?']]
                && $data['input_data']['answer_choices'] === [];
        });

        // the send log: the feature, the size, the masked count; never the question
        /** @var AiServiceRequest $row */
        $row = AiServiceRequest::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame(AiServiceChatbot::ACTION_TYPE, $row->action_type);
        $this->assertSame(AiServiceRequest::VIA_SERVICE, $row->via);
        $this->assertSame(1, $row->masked);
        $this->assertGreaterThan(0, intval($row->bytes_sent));
        $this->assertNull($row->target);

        // before its time: pending, exments.com not asked
        $this->get($this->url($requestId), static::AJAX)->assertOk()->assertJson(['status' => AiServiceRequest::PENDING]);
        Http::assertSentCount(1);
        // its time: asked, still processing
        Carbon::setTestNow(Carbon::now()->addSeconds(AiServiceRequests::FIRST_POLL_SECONDS));
        $this->get($this->url($requestId), static::AJAX)->assertOk()->assertJson(['status' => AiServiceRequest::PENDING]);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === AiService::DEFAULT_HOST . '/api/ai/requests/' . $requestId);

        // completed: the answer, once
        $state = ['status' => 'completed', 'output_data' => ['question' => 'x', 'ai_response' => 'The plan is ready.', 'answer' => 'The plan is ready.'], 'error' => null];
        Carbon::setTestNow(Carbon::now()->addMinutes(1));
        $this->get($this->url($requestId), static::AJAX)->assertOk()
            ->assertJson(['result' => true, 'status' => AiServiceRequest::COMPLETED, 'answer' => 'The plan is ready.']);
        $row->refresh();
        $this->assertSame(AiServiceRequest::COMPLETED, $row->status);
        $this->assertNull($row->output_data);

        // listed on the page of the connection (never the question nor the answer)
        $this->get(admin_url('ai_service'))->assertOk()
            ->assertSee('data-ai-service-sent', false)
            ->assertSee(strval(exmtrans('ai_service.features.chatbot')), false)
            ->assertDontSee('The plan is ready', false)
            ->assertDontSee('taro@example.com', false);

        // another person: not given
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get($this->url($requestId), static::AJAX)->assertNotFound();
    }

    public function testTheErrorsOfTheMarket(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-05 09:00:00'));
        $this->features(true, false);
        $this->choose(AiServiceFeatures::SERVICE);
        /** @var mixed $answer */
        $answer = Http::response(['message' => 'x', 'error_code' => 'insufficient_credits', 'buy_url' => 'https://manage.exments.com/credits'], 429);
        Http::fake(function () use (&$answer) {
            return $answer;
        });
        $this->login();

        // an empty or too long question: nothing sent
        $this->post($this->url(), ['question' => '  '], static::AJAX)->assertStatus(422)->assertJson(['code' => 'question_invalid']);
        $this->post($this->url(), ['question' => str_repeat('a', ChatbotMarketShape::MAX_QUESTION + 1)], static::AJAX)->assertStatus(422);
        Http::assertNothingSent();

        // no credits: the text of the code, and the page to buy them for an administrator; nothing kept
        $before = AiServiceRequest::query()->count();
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertStatus(422)
            ->assertJson(['result' => false, 'code' => 'insufficient_credits', 'buy_url' => 'https://manage.exments.com/credits']);
        $this->assertSame($before, AiServiceRequest::query()->count());

        // the market answers at once (its asynchronous chatbot off): a bad answer
        $answer = Http::response(['question' => 'hi', 'ai_response' => 'hello'], 200);
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertStatus(422)->assertJson(['code' => 'bad_response']);

        // a failure of the AI of the market given as an answer: failed, its text never shown
        $answer = Http::response(['status' => 'accepted', 'request_id' => 'req-chat-1'], 202);
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertOk();
        $answer = Http::response(['request_id' => 'req-chat-1', 'status' => 'completed', 'output_data' => ['ai_response' => 'AI chat failed: provider key sk-secret', 'answer' => 'AI chat failed: provider key sk-secret']], 200);
        Carbon::setTestNow(Carbon::now()->addSeconds(AiServiceRequests::FIRST_POLL_SECONDS));
        $response = $this->get($this->url('req-chat-1'), static::AJAX)->assertOk()
            ->assertJson(['result' => false, 'status' => AiServiceRequest::FAILED, 'code' => ChatbotMarketShape::FAILED_CODE]);
        $this->assertStringNotContainsString('sk-secret', strval($response->getContent()));
        $this->assertSame(AiServiceRequest::FAILED, AiServiceRequest::query()->where('request_id', 'req-chat-1')->value('status'));

        // failed by the market, credits out while it worked
        $answer = Http::response(['status' => 'accepted', 'request_id' => 'req-chat-2'], 202);
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertOk();
        $answer = Http::response(['request_id' => 'req-chat-2', 'status' => 'failed', 'output_data' => null, 'error' => 'Chatbot processing failed.', 'error_code' => 'insufficient_credits'], 200);
        Carbon::setTestNow(Carbon::now()->addSeconds(AiServiceRequests::FIRST_POLL_SECONDS));
        $this->get($this->url('req-chat-2'), static::AJAX)->assertOk()
            ->assertJson(['status' => AiServiceRequest::FAILED, 'code' => 'insufficient_credits', 'message' => strval(exmtrans('ai_service.errors.insufficient_credits'))]);

        // waited too long: expired
        $answer = Http::response(['status' => 'accepted', 'request_id' => 'req-chat-3'], 202);
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertOk();
        $answer = Http::response(['request_id' => 'req-chat-3', 'status' => 'processing'], 200);
        Carbon::setTestNow(Carbon::now()->addMinutes(AiServiceRequests::PENDING_MINUTES + 1));
        $this->get($this->url('req-chat-3'), static::AJAX)->assertOk()->assertJson(['status' => AiServiceRequest::FAILED, 'code' => 'expired']);
    }

    public function testASiteTheServiceCallsBackCannotUseIt(): void
    {
        Http::fake();
        $this->features(true, true);
        $this->choose(AiServiceFeatures::SERVICE);
        $this->assertTrue(AiServiceChatbot::available());
        System::ai_service_site_callback(AiService::CALLBACK_PUSH);
        System::clearCache();
        $this->assertFalse(AiServiceChatbot::available());
        $this->login();
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertNotFound();
        Http::assertNothingSent();

        // BYO AI is not concerned
        $this->choose(AiServiceFeatures::BYO);
        $this->model('claude-sonnet-5-5');
        $this->assertTrue(AiServiceChatbot::available());
    }

    // ---------------------------------------------------------------- BYO AI

    public function testBYOAiAnswersAtOnceWithTheTurnsBefore(): void
    {
        $this->features(false, true);
        $this->model('claude-sonnet-5-5');
        $client = $this->client([$this->message('end_turn', 'The plan is ready.')]);
        $this->assertSame(AiServiceFeatures::BYO, AiServiceFeatures::via(AiServiceFeatures::CHATBOT));

        $this->login();
        $this->get($this->url())->assertOk()->assertSee('data-ai-chat-url', false);
        $response = $this->post($this->url(), [
            'question' => 'Mail taro@example.com the plan',
            'history' => [['question' => 'Hello', 'answer' => 'Hi there']],
        ], static::AJAX);
        $response->assertOk()->assertJson(['result' => true, 'status' => AiServiceRequest::COMPLETED]);
        $requestId = strval($response->json('request_id'));

        // one call of the package, as the AI workers make it: the model, the turns before, the question masked, no tools
        $this->assertCount(1, $client->messages->calls);
        $params = $client->messages->calls[0];
        $this->assertSame('claude-sonnet-5-5', $params['model']);
        $this->assertSame([
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => 'Hi there'],
            ['role' => 'user', 'content' => 'Mail ' . AiMasking::MASK . ' the plan'],
        ], $params['messages']);
        $this->assertArrayNotHasKey('tools', $params);
        $this->assertStringNotContainsString('taro@example.com', strval(json_encode($params)));

        // the send log: via byo, the usage; the answer kept until taken
        /** @var AiServiceRequest $row */
        $row = AiServiceRequest::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame(AiServiceRequest::VIA_BYO, $row->via);
        $this->assertSame(AiServiceChatbot::ACTION_TYPE, $row->action_type);
        $this->assertSame(1, $row->masked);
        $this->assertSame('claude-sonnet-5-5', $row->usageArray()['model'] ?? null);

        $this->get($this->url($requestId), static::AJAX)->assertOk()
            ->assertJson(['status' => AiServiceRequest::COMPLETED, 'answer' => 'The plan is ready.']);
        $row->refresh();
        $this->assertNull($row->output_data);
        // never asked of exments.com
        $this->assertCount(1, $client->messages->calls);
    }

    public function testTheErrorsOfBYOAi(): void
    {
        $this->features(false, true);
        $this->model('claude-sonnet-5-5');
        $client = $this->client([]);
        $this->login();

        // the key refused: the reason, kept in the send log as failed (never the key)
        $client->messages->throw = new AiProviderException(AiProviderException::AUTH, 'AuthenticationException: invalid x-api-key');
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)
            ->assertStatus(422)->assertJson(['result' => false, 'code' => 'byo_auth', 'message' => strval(exmtrans('ai_service.ocr.byo_errors.auth'))]);
        /** @var AiServiceRequest $row */
        $row = AiServiceRequest::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(AiServiceRequest::FAILED, $row->status);
        $this->assertSame('byo_auth', $row->error_code);
        $this->assertStringNotContainsString($this->key, strval($row->error_message));

        // declined, or no text: could not answer
        $client->messages->throw = null;
        $client->messages->answers = [$this->message('refusal', ''), $this->message('end_turn', '')];
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertStatus(422)
            ->assertJson(['code' => 'byo_api', 'message' => strval(exmtrans('ai_service.chatbot.byo_failed'))]);
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertStatus(422)->assertJson(['code' => 'byo_api']);

        // the daily limit of the data given to AI: nothing more sent today
        $client->messages->answers = [$this->message('end_turn', 'a'), $this->message('end_turn', 'b')];
        AiGuard::saveLimits(1, 0, 0);
        $calls = count($client->messages->calls);
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertStatus(422)->assertJson(['code' => 'byo_daily_limit']);
        $this->assertCount($calls, $client->messages->calls);
    }

    // ---------------------------------------------------------------- the shapes

    public function testTheShapes(): void
    {
        $body = ChatbotMarketShape::body('r-1', 7, 'q', [['question' => 'a', 'answer' => 'b']]);
        $this->assertSame(['request_id' => 'r-1', 'user_id' => 7, 'mode' => 'extended', 'input_data' => [
            'question' => 'q', 'history' => [['question' => 'a', 'answer' => 'b']], 'answer_choices' => [],
        ], 'version' => 1], $body);
        $this->assertSame('x', ChatbotMarketShape::answer(['answer' => 'x']));
        $this->assertSame('y', ChatbotMarketShape::answer(['answer' => '', 'ai_response' => 'y']));
        $this->assertNull(ChatbotMarketShape::answer(['ai_response' => 'AI chat failed: x']));
        $this->assertNull(ChatbotMarketShape::answer(null));
        $this->assertTrue(ChatbotMarketShape::versionSupported(['version' => '1.2']));
        $this->assertFalse(ChatbotMarketShape::versionSupported(['version' => 2]));

        // the turns the page gives: the last ones, each a question and its answer
        $history = [];
        for ($i = 0; $i < ChatbotMarketShape::MAX_HISTORY + 3; $i++) {
            $history[] = ['question' => 'q' . $i, 'answer' => 'a' . $i];
        }
        $turns = AiServiceChatbot::history($history);
        $this->assertCount(ChatbotMarketShape::MAX_HISTORY, $turns);
        $this->assertSame('q3', $turns[0]['question']);
        $this->assertSame([], AiServiceChatbot::history('not a list'));

        // the turns as the provider takes them: user then assistant, a user turn without its answer left out
        $request = AiProviders::request('s', 'now');
        $request->history = [
            ['role' => 'assistant', 'content' => 'out of place'],
            ['role' => 'user', 'content' => 'a'],
            ['role' => 'assistant', 'content' => 'b'],
            ['role' => 'user', 'content' => 'no answer'],
        ];
        $this->assertSame([['role' => 'user', 'content' => 'a'], ['role' => 'assistant', 'content' => 'b']], AnthropicProvider::historyMessages($request));
    }
}
