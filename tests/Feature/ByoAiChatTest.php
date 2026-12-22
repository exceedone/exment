<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Form\Navbar\ByoAiChatNav;
use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiAsyncProvider;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProvider;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiRequest;
use Exceedone\Exment\Services\Ai\AiResponse;
use Exceedone\Exment\Services\Ai\AnthropicProvider;
use Exceedone\Exment\Services\AiFeatures\AiFeatureCall;
use Exceedone\Exment\Services\AiFeatures\ByoAiChat;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The chatbot with BYO AI (ISS03119). Off by default (the feature, and no model chosen); the
 * question and the turns before it (the last 10) masked and given to the provider of the settings
 * (AiProviders: Anthropic, with a client of the package that answers what the test wrote) as user
 * and assistant turns; no data of Exment; the send log; the answer given once; a provider that
 * answers later works without a change of the feature.
 */
class ByoAiChatTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    /** @var mixed */
    protected $keptGuard;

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
        ];
        $this->keptGuard = System::ai_guard();
        $this->key = 'sk-ant-test-' . bin2hex(random_bytes(8));
        config([
            'exment.features_locked' => '',
            'exment.ai_enable' => true,
            'exment.ai_agent.provider' => 'anthropic',
            'exment.ai_agent.anthropic.api_key' => $this->key,
            'exment.ai_agent.anthropic.base_url' => null,
            'exment.ai_agent.fallbacks' => '',
        ]);
        System::ai_guard([]);
        AiGuard::reset();
        AiMasking::reset();
        AiProviders::reset();
        $this->features(true, true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        System::byo_ai_chat_model('');
        System::ai_guard($this->keptGuard ?? []);
        AiGuard::reset();
        config($this->kept);
        $this->features(false, false);
        AiMasking::reset();
        AiProviders::reset();
        parent::tearDown();
    }

    protected function features(bool $chat, bool $agents): void
    {
        System::features([
            Features::BYO_AI_CHAT => ['enabled' => $chat, 'role_groups' => null],
            Features::AI_AGENT => ['enabled' => $agents, 'role_groups' => null],
        ]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function model(string $model): void
    {
        System::byo_ai_chat_model($model);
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
        return admin_url('byo_ai_chat') . ($path !== '' ? '/' . $path : '');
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
        $client = $this->client([]);
        $this->login();
        // the feature on, no model: no chatbot
        $this->assertSame('', ByoAiChat::model());
        $this->assertFalse(ByoAiChat::enabled());
        $this->assertSame('', strval(new ByoAiChatNav()));
        $this->get($this->url())->assertNotFound();
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertNotFound();

        // a model chosen: the page and the button at the top
        $this->model('claude-sonnet-5-5');
        $this->assertTrue(ByoAiChat::enabled());
        $this->assertStringContainsString('data-byo-ai-chat-nav', strval(new ByoAiChatNav()));
        $this->get($this->url())->assertOk()->assertSee('data-byo-ai-chat-url', false);

        // the feature off (the default): none
        $this->assertFalse(Features::definitions()[Features::BYO_AI_CHAT]['default']);
        $this->features(false, true);
        $this->assertFalse(ByoAiChat::enabled());
        $this->assertSame('', strval(new ByoAiChatNav()));
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertNotFound();
        // the AI agents off (BYO AI on the server, which it needs): none
        $this->features(true, false);
        $this->assertFalse(ByoAiChat::enabled());
        $this->features(true, true);

        // no key, or the site stopped: none
        config(['exment.ai_agent.anthropic.api_key' => null]);
        $this->assertFalse(ByoAiChat::enabled());
        config(['exment.ai_agent.anthropic.api_key' => $this->key]);
        AiGuard::stopAll($this->login(), 'test');
        $this->assertFalse(ByoAiChat::enabled());
        AiGuard::resumeAll($this->login());
        $this->assertTrue(ByoAiChat::enabled());

        // a model the guard does not allow: none
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, ['anthropic'], ['claude-opus-5-5']);
        $this->assertFalse(ByoAiChat::enabled());
        $this->assertCount(0, $client->messages->calls);
    }

    public function testTheModelOnThePageOfTheGuard(): void
    {
        $this->login();
        $this->get(admin_url('ai_guard'))->assertOk()->assertSee('byo_ai_chat_model', false);
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'byo_ai_chat_model' => 'claude-haiku-5-5'])->assertRedirect();
        System::clearCache();
        $this->assertSame('claude-haiku-5-5', ByoAiChat::model());
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'byo_ai_chat_model' => 'not-a-model'])->assertRedirect();
        System::clearCache();
        $this->assertSame('', ByoAiChat::model());
    }

    public function testTheConversationInTheTabBelongsToTheUser(): void
    {
        $this->model('claude-sonnet-5-5');
        $this->client([]);
        $page = function (): string {
            return strval($this->get($this->url())->assertOk()->getContent());
        };
        $owner = function (string $html): string {
            $this->assertSame(1, preg_match('/data-byo-ai-chat-owner="([0-9a-f]{16})"/', $html, $m));
            return strval($m[1] ?? '');
        };
        $this->login();
        $html = $page();
        $admin = $owner($html);
        $this->assertSame($admin, $owner($page()));
        // the key of the tab is made from the owner, and the others are removed from the tab
        $this->assertStringContainsString("storePrefix + ':' + String(\$panel.data('byo-ai-chat-owner')", $html);
        $this->assertStringContainsString('window.sessionStorage.removeItem(k)', $html);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertNotSame($admin, $owner($page()));
    }

    /**
     * After the logout (a shared PC): the login page removes the conversations kept in the tab.
     */
    public function testTheConversationsInTheTabAreRemovedAfterTheLogout(): void
    {
        $this->model('claude-sonnet-5-5');
        $this->client([]);
        $this->login();
        $this->assertStringContainsString("var storePrefix = 'exment_byo_ai_chat';", strval($this->get($this->url())->assertOk()->getContent()));

        $this->get(admin_url('auth/logout'))->assertRedirect();
        $html = strval($this->get(admin_url('auth/login'))->assertOk()->getContent());
        $this->assertStringContainsString("key.indexOf('exment_byo_ai_chat') === 0", $html);
        $this->assertStringContainsString('sessionStorage.removeItem(key)', $html);
    }

    // ---------------------------------------------------------------- a question

    public function testAQuestionIsAnsweredAtOnceWithTheTurnsBefore(): void
    {
        $this->model('claude-sonnet-5-5');
        $client = $this->client([$this->message('end_turn', 'The plan is ready.')]);

        $this->login();
        $response = $this->post($this->url(), [
            'question' => 'Mail taro@example.com the plan',
            'history' => [['question' => 'Hello', 'answer' => 'Hi there']],
        ], static::AJAX);
        $response->assertOk()->assertJson(['result' => true, 'status' => AiFeatureRequest::COMPLETED]);
        $requestId = strval($response->json('request_id'));

        // one call of the package, as the AI agents make it: the model, the turns before, the question masked, no tools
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

        // the send log: the feature, the provider and the model, how many were masked; never the question
        /** @var AiFeatureRequest $row */
        $row = AiFeatureRequest::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame(ByoAiChat::LOG_FEATURE, $row->feature);
        $this->assertSame('anthropic', $row->provider);
        $this->assertSame('claude-sonnet-5-5', $row->model);
        $this->assertSame(1, $row->masked);
        $this->assertNull($row->target);

        // another person: not given
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get($this->url($requestId), static::AJAX)->assertNotFound();

        // the answer, once
        $this->login();
        $this->get($this->url($requestId), static::AJAX)->assertOk()
            ->assertJson(['status' => AiFeatureRequest::COMPLETED, 'answer' => 'The plan is ready.']);
        $row->refresh();
        $this->assertNull($row->output_data);
        $this->assertCount(1, $client->messages->calls);

        // listed on the page of the guard (never the question nor the answer)
        $this->get(admin_url('ai_guard'))->assertOk()
            ->assertSee('data-ai-feature-sent', false)
            ->assertSee(strval(exmtrans('byo_ai_feature.features.chat')), false)
            ->assertDontSee('The plan is ready.', false);
    }

    public function testTheLastTenTurnsAreSentMasked(): void
    {
        $this->model('claude-sonnet-5-5');
        $client = $this->client([$this->message('end_turn', 'ok')]);
        $history = [];
        for ($i = 0; $i < ByoAiChat::MAX_HISTORY + 3; $i++) {
            $history[] = ['question' => 'q' . $i . ' hanako@example.com', 'answer' => 'a' . $i];
        }
        // a turn without its answer, and one not a turn: left out
        $history[] = ['question' => 'no answer', 'answer' => ''];
        $history[] = 'not a turn';
        $this->login();
        $this->post($this->url(), ['question' => 'now', 'history' => $history], static::AJAX)->assertOk();

        $messages = $client->messages->calls[0]['messages'];
        $this->assertCount(ByoAiChat::MAX_HISTORY * 2 + 1, $messages);
        $this->assertSame('q3 ' . AiMasking::MASK, $messages[0]['content']);
        $this->assertSame('a12', $messages[ByoAiChat::MAX_HISTORY * 2 - 1]['content']);
        $this->assertSame(['role' => 'user', 'content' => 'now'], $messages[ByoAiChat::MAX_HISTORY * 2]);
        $this->assertStringNotContainsString('hanako@example.com', strval(json_encode($messages)));
        /** @var AiFeatureRequest $row */
        $row = AiFeatureRequest::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(ByoAiChat::MAX_HISTORY, $row->masked);
    }

    public function testALongTurnIsMaskedBeforeItIsCut(): void
    {
        $this->model('claude-sonnet-5-5');
        $client = $this->client([$this->message('end_turn', 'ok')]);
        $this->login();
        // the phone number is where the answer is cut
        $this->post($this->url(), ['question' => 'now', 'history' => [
            ['question' => 'q', 'answer' => str_repeat('あ', ByoAiChat::MAX_TURN_TEXT - 8) . '03-0000-0000' . str_repeat('い', 5000)],
        ]], static::AJAX)->assertOk();

        $answer = $client->messages->calls[0]['messages'][1]['content'];
        $this->assertSame(str_repeat('あ', ByoAiChat::MAX_TURN_TEXT - 8) . AiMasking::MASK . str_repeat('い', 5), $answer);
    }

    public function testTheErrors(): void
    {
        $this->model('claude-sonnet-5-5');
        $client = $this->client([]);
        $this->login();

        // an empty or too long question: nothing sent
        $this->post($this->url(), ['question' => ' '], static::AJAX)->assertStatus(422)->assertJson(['code' => 'question_invalid']);
        $this->post($this->url(), ['question' => str_repeat('x', ByoAiChat::MAX_QUESTION + 1)], static::AJAX)->assertStatus(422)->assertJson(['code' => 'question_invalid']);
        $this->assertCount(0, $client->messages->calls);

        // the key refused: the reason, kept in the send log as failed (never the key)
        $client->messages->throw = new AiProviderException(AiProviderException::AUTH, 'AuthenticationException: invalid x-api-key');
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)
            ->assertStatus(422)->assertJson(['result' => false, 'code' => 'auth', 'message' => strval(exmtrans('byo_ai_feature.errors.auth'))]);
        /** @var AiFeatureRequest $row */
        $row = AiFeatureRequest::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(AiFeatureRequest::FAILED, $row->status);
        $this->assertSame('auth', $row->error_code);
        $this->assertStringNotContainsString($this->key, strval($row->error_message));

        // declined, or no text: not answered
        $client->messages->throw = null;
        $client->messages->answers = [$this->message('refusal', ''), $this->message('end_turn', '')];
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertStatus(422)
            ->assertJson(['code' => AiFeatureCall::NOT_READ, 'message' => strval(exmtrans('byo_ai_feature.errors.not_read'))]);
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertStatus(422)->assertJson(['code' => AiFeatureCall::NOT_READ]);

        // the daily limit of the data given to AI: nothing more sent today
        $client->messages->answers = [$this->message('end_turn', 'a')];
        AiGuard::saveLimits(1, 0, 0);
        $calls = count($client->messages->calls);
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertStatus(422)->assertJson(['code' => AiFeatureCall::DAILY_LIMIT]);
        $this->assertCount($calls, $client->messages->calls);
        AiGuard::saveLimits(0, 0, 0);
    }

    /**
     * A provider that fails with an error of any kind (not an AiProviderException): failed with the
     * reason "api" (never "question_invalid"), and no request left processing.
     */
    public function testAnErrorOfAnyKindOfTheProviderFails(): void
    {
        $provider = new class () implements AiAsyncProvider {
            public bool $later = false;

            public function name(): string
            {
                return 'broken';
            }

            public function run(AiRequest $request, ?callable $runTool = null): AiResponse
            {
                if ($this->later) {
                    return new AiResponse(AiResponse::STATUS_PENDING, ticket: 'ticket-broken');
                }
                throw new \RuntimeException('the transporter was refused');
            }

            public function poll(string $ticket): AiResponse
            {
                throw new \TypeError('a value of the wrong type');
            }
        };
        AiProviders::fake($provider);
        $this->model('claude-sonnet-5-5');
        $this->login();

        $this->post($this->url(), ['question' => 'hi'], static::AJAX)
            ->assertStatus(422)
            ->assertJson(['result' => false, 'code' => AiProviderException::API, 'message' => strval(exmtrans('byo_ai_feature.errors.api'))]);
        /** @var AiFeatureRequest $row */
        $row = AiFeatureRequest::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(AiFeatureRequest::FAILED, $row->status);
        $this->assertSame(AiProviderException::API, $row->error_code);

        $provider->later = true;
        $requestId = strval($this->post($this->url(), ['question' => 'hi'], static::AJAX)
            ->assertOk()->assertJson(['status' => AiFeatureRequest::PROCESSING])->json('request_id'));
        $this->get($this->url($requestId), static::AJAX)->assertOk()
            ->assertJson(['result' => false, 'status' => AiFeatureRequest::FAILED, 'code' => AiProviderException::API]);
        $this->assertSame(0, AiFeatureRequest::query()->where('feature', ByoAiChat::LOG_FEATURE)->where('status', AiFeatureRequest::PROCESSING)->count());
    }

    public function testTheKeyIsLeftOutOfWhatIsKeptOfAnError(): void
    {
        // a key of another form than that of the service (a gateway of the same API at another base URL)
        $key = 'gw-key-0123456789abcdef';
        config(['exment.ai_agent.anthropic.api_key' => $key]);
        $this->model('claude-sonnet-5-5');
        $this->login();
        $last = function (): AiFeatureRequest {
            /** @var AiFeatureRequest $row */
            $row = AiFeatureRequest::query()->orderByDesc('id')->firstOrFail();
            return $row;
        };

        // an error of the package of Anthropic that repeats the key
        $client = $this->client([]);
        $client->messages->throw = new \RuntimeException('401 Incorrect API key provided: ' . $key);
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertStatus(422);
        $row = $last();
        $this->assertSame(AiFeatureRequest::FAILED, $row->status);
        $this->assertStringNotContainsString($key, strval($row->error_message));
        $this->assertStringContainsString('Incorrect API key provided: ***', strval($row->error_message));

        // any other error of a provider
        AiProviders::fake(new class ($key) implements AiProvider {
            public function __construct(protected string $key)
            {
            }

            public function name(): string
            {
                return 'broken';
            }

            public function run(AiRequest $request, ?callable $runTool = null): AiResponse
            {
                throw new \RuntimeException('the transporter was refused with ' . $this->key);
            }
        });
        $this->post($this->url(), ['question' => 'hi'], static::AJAX)->assertStatus(422);
        $row = $last();
        $this->assertSame(AiProviderException::API, $row->error_code);
        $this->assertStringNotContainsString($key, strval($row->error_message));
        $this->assertStringContainsString('the transporter was refused with ***', strval($row->error_message));
    }

    // ---------------------------------------------------------------- the seam: a provider that answers later

    public function testAProviderThatAnswersLaterNeedsNoChangeOfTheFeature(): void
    {
        $provider = new class () implements AiAsyncProvider {
            /** @var AiRequest[] */
            public array $requests = [];
            public ?string $answer = null;

            public function name(): string
            {
                return 'later';
            }

            public function run(AiRequest $request, ?callable $runTool = null): AiResponse
            {
                $this->requests[] = $request;
                return new AiResponse(AiResponse::STATUS_PENDING, ticket: 'ticket-chat');
            }

            public function poll(string $ticket): AiResponse
            {
                if (is_null($this->answer)) {
                    return new AiResponse(AiResponse::STATUS_PENDING, ticket: $ticket);
                }
                return new AiResponse(AiResponse::STATUS_OK, text: $this->answer, model: 'later-model');
            }
        };
        AiProviders::fake($provider);
        config(['exment.ai_agent.anthropic.api_key' => null]);
        $this->model('claude-sonnet-5-5');
        $this->login();

        $requestId = strval($this->post($this->url(), ['question' => 'hi', 'history' => [['question' => 'a', 'answer' => 'b']]], static::AJAX)
            ->assertOk()->assertJson(['status' => AiFeatureRequest::PROCESSING])->json('request_id'));
        $this->assertSame([['role' => 'user', 'content' => 'a'], ['role' => 'assistant', 'content' => 'b']], $provider->requests[0]->history);
        $this->get($this->url($requestId), static::AJAX)->assertOk()->assertJson(['status' => AiFeatureRequest::PROCESSING]);
        $provider->answer = 'Later.';
        $this->get($this->url($requestId), static::AJAX)->assertOk()
            ->assertJson(['status' => AiFeatureRequest::COMPLETED, 'answer' => 'Later.']);
    }

    // ---------------------------------------------------------------- the turns as the provider takes them

    public function testTheTurnsAsTheProviderTakesThem(): void
    {
        // user then assistant, a turn out of its place and a user turn without its answer left out
        $request = AiProviders::request('s', 'now');
        $request->history = [
            ['role' => 'assistant', 'content' => 'out of place'],
            ['role' => 'user', 'content' => 'a'],
            ['role' => 'assistant', 'content' => 'b'],
            ['role' => 'user', 'content' => 'no answer'],
        ];
        $this->assertSame([['role' => 'user', 'content' => 'a'], ['role' => 'assistant', 'content' => 'b']], AnthropicProvider::historyMessages($request));
        $this->assertSame([], AnthropicProvider::historyMessages(AiProviders::request('s', 'now')));

        // the turns the page gives: the last ones, each a question and its answer
        $this->assertSame([], ByoAiChat::history('not a list'));
        $this->assertSame([['question' => 'q', 'answer' => 'a']], ByoAiChat::history([['question' => ' q ', 'answer' => 'a'], ['question' => 'x']]));
    }
}
