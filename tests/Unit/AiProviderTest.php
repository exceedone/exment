<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiEndpoint;
use Exceedone\Exment\Services\Ai\AiNoRedirectClient;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiRequest;
use Exceedone\Exment\Services\Ai\AiResponse;
use Exceedone\Exment\Services\Ai\AiUsage;
use Exceedone\Exment\Services\Ai\AnthropicProvider;
use Exceedone\Exment\Services\Ai\FakeAiProvider;
use Exceedone\Exment\Services\Encryption\ServerSecrets;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;

/**
 * The provider of the AI agents (ISS03067, stage 1): the feature (off until it is turned on, an AI
 * feature), the settings, the key (the server first, then the screen, encrypted), the cost, the
 * calls of the Messages API (with a client that answers what the test wrote: nothing leaves the
 * machine) and the fake for the tests.
 */
class AiProviderTest extends UnitTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected int $messageId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kept = ['exment.ai_agent' => config('exment.ai_agent'), 'exment.ai_enable' => config('exment.ai_enable'),
            'exment.features_locked' => config('exment.features_locked')];
        config(['exment.ai_agent.anthropic.api_key' => null, 'exment.ai_enable' => true, 'exment.features_locked' => '']);
        AiProviders::reset();
        Features::reset();
        System::clearCache();
    }

    protected function tearDown(): void
    {
        AiEndpoint::$resolver = null;
        config($this->kept);
        AiProviders::reset();
        Features::reset();
        System::clearCache();
        parent::tearDown();
    }

    public function testTheFeatureIsOffUntilItIsTurnedOn(): void
    {
        $this->assertTrue(Features::exists(Features::AI_AGENT));
        $this->assertSame(Features::CATEGORY_AI, Features::category(Features::AI_AGENT));
        $this->assertTrue(Features::isAi(Features::AI_AGENT), 'the AI data policy is agreed to first');
        $this->assertFalse(Features::enabled(Features::AI_AGENT), 'off on a site that did not turn it on');
        // its pages answer "not found" while it is off
        $this->assertSame(Features::AI_AGENT, Features::forPath('ai_agents/1/edit'));

        Features::save([Features::AI_AGENT => ['enabled' => true]]);
        $this->assertTrue(Features::enabled(Features::AI_AGENT));
        // a site without the AI, or a server that locks it
        config(['exment.ai_enable' => false]);
        $this->assertFalse(Features::enabled(Features::AI_AGENT));
        config(['exment.ai_enable' => true, 'exment.features_locked' => 'ai_agent']);
        $this->assertFalse(Features::enabled(Features::AI_AGENT));
    }

    public function testTheSettingsAndTheRequest(): void
    {
        $this->assertSame('claude-opus-5-5', config('exment.ai_agent.model'), 'the model of the owner\'s decision');
        $request = AiProviders::request('system', 'user');
        $this->assertSame('claude-opus-5-5', $request->model);
        $this->assertSame('medium', $request->effort);
        $this->assertSame(50000, $request->maxInputTokens);
        $this->assertSame(10, $request->maxToolCalls);

        config(['exment.ai_agent.model' => 'claude-sonnet-5-5', 'exment.ai_agent.effort' => 'nonsense']);
        $request = AiProviders::request('system', 'user', [], null, ['max_tool_calls' => 3, 'effort' => 'high']);
        $this->assertSame('claude-sonnet-5-5', $request->model);
        $this->assertSame('high', $request->effort);
        $this->assertSame(3, $request->maxToolCalls);
        $this->assertSame('', AiProviders::request('s', 'u')->effort, 'an effort not known is not sent');
    }

    public function testTheKeyOfTheScreenComesFirst(): void
    {
        $this->assertNull(AiProviders::anthropicKey());
        $this->assertNull(AiProviders::keySource());

        // the key saved on the screen: kept encrypted
        AiProviders::saveScreenKey('screen-key-123');
        System::clearCache();
        $stored = strval(\DB::table('systems')->where('system_name', AiProviders::SCREEN_KEY_SETTING)->value('system_value'));
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('screen-key-123', $stored);
        $this->assertSame('screen-key-123', AiProviders::anthropicKey());
        $this->assertSame(AiProviders::KEY_SCREEN, AiProviders::keySource());

        // the screen first (ISS03119, the owner's decision): the server only without a key of the screen
        config(['exment.ai_agent.anthropic.api_key' => 'server-key-456']);
        $this->assertSame('screen-key-123', AiProviders::anthropicKey());
        $this->assertSame(AiProviders::KEY_SCREEN, AiProviders::keySource());
        AiProviders::saveScreenKey('');
        System::clearCache();
        $this->assertSame('server-key-456', AiProviders::anthropicKey());
        $this->assertSame(AiProviders::KEY_SERVER, AiProviders::keySource());

        // the secrets service of the server sets the same setting
        $this->assertSame(['exment.ai_agent.anthropic.api_key'], ServerSecrets::map()['EXMENT_AI_ANTHROPIC_API_KEY']);

        config(['exment.ai_agent.anthropic.api_key' => null]);
        AiProviders::saveScreenKey('');
        System::clearCache();
        $this->assertNull(AiProviders::anthropicKey());
    }

    public function testTheCost(): void
    {
        // 30,000 input and 3,000 output tokens with the default model: 0.12 + 0.06
        $this->assertEqualsWithDelta(0.18, AiProviders::cost('claude-opus-5-5', new AiUsage(30000, 3000)), 0.000001);
        // the prompt read from its cache
        $this->assertEqualsWithDelta(0.002, AiProviders::cost('claude-opus-5-5', new AiUsage(0, 0, 10000)), 0.000001);
        // a price not given: as the service counts it (a tenth of the input)
        $this->assertEqualsWithDelta(0.0001, AiProviders::cost('claude-haiku-5-5', new AiUsage(0, 0, 10000)), 0.0000001);
        $this->assertNull(AiProviders::cost('a-model-not-known', new AiUsage(1000, 1000)));
    }

    public function testTheProviderOfTheSettings(): void
    {
        $this->assertInstanceOf(AnthropicProvider::class, AiProviders::make());
        $fake = new FakeAiProvider();
        AiProviders::fake($fake);
        $this->assertSame($fake, AiProviders::make());
        AiProviders::reset();
        $this->expectException(AiProviderException::class);
        AiProviders::make('another');
    }

    public function testNoKeyNoCall(): void
    {
        if (!AnthropicProvider::available()) {
            try {
                (new AnthropicProvider())->run(AiProviders::request('s', 'u'));
                $this->fail('ran without the package');
            } catch (AiProviderException $e) {
                $this->assertSame(AiProviderException::NOT_INSTALLED, $e->reason);
            }
            return;
        }
        try {
            (new AnthropicProvider())->run(AiProviders::request('s', 'u'));
            $this->fail('ran without a key');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::NO_KEY, $e->reason);
        }
    }

    public function testTheParametersOfACall(): void
    {
        $schema = ['type' => 'object', 'properties' => ['reply' => ['type' => 'string']], 'required' => ['reply'], 'additionalProperties' => false];
        $tools = [['name' => 'get_data', 'description' => 'Read a row', 'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]]];
        $request = AiProviders::request('instructions', 'the request', $tools, $schema);
        $params = (new AnthropicProvider(new \stdClass()))->params($request, [['role' => 'user', 'content' => 'the request']]);

        $this->assertSame('claude-opus-5-5', $params['model']);
        $this->assertSame(16000, $params['maxTokens']);
        // the instructions in the cache of the prompt
        $this->assertSame([['type' => 'text', 'text' => 'instructions', 'cacheControl' => ['type' => 'ephemeral']]], $params['system']);
        $this->assertSame(['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => $schema]], $params['outputConfig']);
        $this->assertSame('get_data', $params['tools'][0]['name']);
        $this->assertArrayHasKey('inputSchema', $params['tools'][0]);
        // thinking is not sent: adaptive, the default of the model
        $this->assertArrayNotHasKey('thinking', $params);
        // no fallback of the service (it would answer a refusal with another model)
        $this->assertArrayNotHasKey('fallbacks', $params);
        $this->assertArrayNotHasKey('betas', $params);

        // the fallback models of the settings: a list, without the model itself
        $this->assertSame([], AiProviders::request('s', 'u')->fallbackModels, 'none by default');
        config(['exment.ai_agent.fallbacks' => 'claude-sonnet-5-5, claude-opus-5-5,,bad name']);
        $request = AiProviders::request('s', 'u');
        $this->assertSame(['claude-sonnet-5-5'], $request->fallbackModels);
        $params = (new AnthropicProvider(new \stdClass()))->params($request, []);
        $this->assertArrayNotHasKey('fallbacks', $params);
        $this->assertSame('claude-sonnet-5-5', (new AnthropicProvider(new \stdClass()))->params($request, [], 'claude-sonnet-5-5')['model']);
    }

    public function testTheDocumentsGoBeforeTheText(): void
    {
        // AI-OCR (ISS03119): an image and a PDF as the package takes them, then the text
        $request = AiProviders::request('s', 'read this', [], ['type' => 'object']);
        $request->attachments = [
            ['media_type' => 'image/png', 'data' => base64_encode('png')],
            ['media_type' => 'application/pdf', 'data' => base64_encode('pdf')],
        ];
        $client = $this->client([$this->message('end_turn', [(object)['type' => 'text', 'text' => '{"a":"x"}']])]);
        $response = (new AnthropicProvider($client))->run($request);
        $this->assertSame(['a' => 'x'], $response->data);
        $this->assertFalse($response->pending());
        $this->assertSame([
            ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/png', 'data' => base64_encode('png')]],
            ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode('pdf')]],
            ['type' => 'text', 'text' => 'read this'],
        ], $client->messages->calls[0]['messages'][0]['content']);
        // without documents: the text as it was
        $this->assertSame('u', AnthropicProvider::userContent(AiProviders::request('s', 'u')));
        // the models that read documents (the flag of the settings)
        $this->assertTrue((new AnthropicProvider(new \stdClass()))->readsDocuments('claude-haiku-5-5'));
        $this->assertFalse((new AnthropicProvider(new \stdClass()))->readsDocuments('claude-not-a-model'));
    }

    public function testARefusalIsNeverAskedOfAnotherModel(): void
    {
        config(['exment.ai_agent.fallbacks' => 'claude-sonnet-5-5']);
        $refused = (object)['type' => 'refusal', 'category' => 'cyber', 'explanation' => null];
        $client = $this->client([$this->message('refusal', [], $refused), $this->message('end_turn', [(object)['type' => 'text', 'text' => 'x']])]);
        $response = (new AnthropicProvider($client))->run(AiProviders::request('s', 'u'));
        $this->assertSame(AiResponse::STATUS_REFUSED, $response->status);
        $this->assertSame('refusal', $response->stopReason);
        $this->assertCount(1, $client->messages->calls, 'no second call');
        $this->assertSame('claude-opus-5-5', $client->messages->calls[0]['model']);
    }

    public function testAnotherModelOnlyWhenTheServiceIsNotAvailable(): void
    {
        config(['exment.ai_agent.fallbacks' => 'claude-sonnet-5-5']);
        $status = fn (int $code) => new class ($code) extends \RuntimeException {
            public ?int $status;

            public function __construct(int $code)
            {
                parent::__construct('status ' . $code);
                $this->status = $code;
            }
        };
        $cases = [
            'overloaded' => [$status(529), AiProviderException::UNAVAILABLE],
            'server error' => [$status(500), AiProviderException::UNAVAILABLE],
            'too many requests' => [$status(429), AiProviderException::RATE_LIMIT],
            'timeout' => [new AiProviderException(AiProviderException::TIMEOUT), AiProviderException::TIMEOUT],
        ];
        foreach ($cases as $label => [$error, $reason]) {
            $this->assertSame($reason, $error instanceof AiProviderException ? $error->reason : AnthropicProvider::exceptionOf($error)->reason, $label);
            $client = $this->client([$this->message('end_turn', [(object)['type' => 'text', 'text' => 'from the fallback']], null, 'claude-sonnet-5-5')]);
            $client->messages->throwFor = ['claude-opus-5-5' => $error];
            $response = (new AnthropicProvider($client))->run(AiProviders::request('s', 'u'));
            $this->assertSame(AiResponse::STATUS_OK, $response->status, $label);
            $this->assertSame('from the fallback', $response->text, $label);
            $this->assertSame('claude-sonnet-5-5', $response->model, $label);
            $this->assertSame(['claude-opus-5-5', 'claude-sonnet-5-5'], array_column($client->messages->calls, 'model'), $label);
        }

        // not for an error of the request (as a key refused)
        $client = $this->client([$this->message('end_turn', [(object)['type' => 'text', 'text' => 'x']])]);
        $client->messages->throwFor = ['claude-opus-5-5' => $status(400)];
        try {
            (new AnthropicProvider($client))->run(AiProviders::request('s', 'u'));
            $this->fail('another model for a bad request');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::API, $e->reason);
            $this->assertCount(1, $client->messages->calls);
        }

        // the fallbacks not available either: the reason of the last
        $client = $this->client([]);
        $client->messages->throwFor = ['claude-opus-5-5' => $status(529), 'claude-sonnet-5-5' => $status(503)];
        try {
            (new AnthropicProvider($client))->run(AiProviders::request('s', 'u'));
            $this->fail('no error');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::UNAVAILABLE, $e->reason);
            $this->assertCount(2, $client->messages->calls);
        }
    }

    public function testATurnWithATool(): void
    {
        $client = $this->client([
            $this->message('tool_use', [(object)['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_data', 'input' => ['id' => 5]]]),
            $this->message('end_turn', [(object)['type' => 'thinking', 'thinking' => ''], (object)['type' => 'text', 'text' => '{"reply":"Hello"}']]),
        ]);
        $schema = ['type' => 'object', 'properties' => ['reply' => ['type' => 'string']]];
        $request = AiProviders::request('s', 'u', [['name' => 'get_data', 'description' => '', 'input_schema' => ['type' => 'object']]], $schema);
        $asked = [];
        $response = (new AnthropicProvider($client))->run($request, function (string $name, array $input) use (&$asked) {
            $asked[] = [$name, $input];
            return '{"id":5,"title":"Refunds"}';
        });

        $this->assertSame(AiResponse::STATUS_OK, $response->status);
        $this->assertSame(['reply' => 'Hello'], $response->data);
        $this->assertSame([['get_data', ['id' => 5]]], $asked);
        $this->assertSame(1, $response->toolCalls);
        $this->assertSame(2000, $response->usage->inputTokens);
        $this->assertSame(['msg_1', 'msg_2'], $response->requestIds);
        $this->assertNotNull($response->cost);

        // the second call: the answer as it came, then the results in one message
        $second = $client->messages->calls[1];
        $this->assertCount(3, $second['messages']);
        $this->assertSame('assistant', $second['messages'][1]['role']);
        $this->assertSame('tool_result', $second['messages'][2]['content'][0]['type']);
        $this->assertSame('toolu_1', $second['messages'][2]['content'][0]['toolUseID']);
    }

    public function testTheEndsThatGiveTheWorkBack(): void
    {
        // refused
        $refused = (object)['type' => 'refusal', 'category' => 'cyber', 'explanation' => null];
        $response = (new AnthropicProvider($this->client([$this->message('refusal', [], $refused)])))->run(AiProviders::request('s', 'u'));
        $this->assertSame(AiResponse::STATUS_REFUSED, $response->status);
        $this->assertSame('cyber', $response->refusalCategory);

        // the input tokens of the whole run
        $request = AiProviders::request('s', 'u', [], null, ['max_input_tokens' => 1500]);
        $client = $this->client([
            $this->message('tool_use', [(object)['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'x', 'input' => []]]),
            $this->message('end_turn', [(object)['type' => 'text', 'text' => 'done']]),
        ]);
        $response = (new AnthropicProvider($client))->run($request, fn () => 'r');
        $this->assertSame(AiResponse::STATUS_LIMIT, $response->status);
        $this->assertSame('input_tokens', $response->limit);

        // the tool calls
        $request = AiProviders::request('s', 'u', [], null, ['max_tool_calls' => 1]);
        $client = $this->client([
            $this->message('tool_use', [(object)['type' => 'tool_use', 'id' => 'a', 'name' => 'x', 'input' => []], (object)['type' => 'tool_use', 'id' => 'b', 'name' => 'x', 'input' => []]]),
        ]);
        $response = (new AnthropicProvider($client))->run($request, fn () => 'r');
        $this->assertSame('tool_calls', $response->limit);

        // cut at the most output tokens; not the form asked
        $response = (new AnthropicProvider($this->client([$this->message('max_tokens', [])])))->run(AiProviders::request('s', 'u'));
        $this->assertSame(AiResponse::STATUS_MAX_TOKENS, $response->status);
        $response = (new AnthropicProvider($this->client([$this->message('end_turn', [(object)['type' => 'text', 'text' => 'not json']])])))
            ->run(AiProviders::request('s', 'u', [], ['type' => 'object']));
        $this->assertSame(AiResponse::STATUS_INVALID, $response->status);
    }

    public function testWhatTheTurnsBeforeAFailureUsedGoesWithTheError(): void
    {
        // Anthropic: a turn with a tool call answered, then the package fails
        $client = $this->client([
            $this->message('tool_use', [(object)['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_data', 'input' => ['id' => 5]]]),
        ]);
        $tools = [['name' => 'get_data', 'description' => 'Get', 'input_schema' => ['type' => 'object']]];
        try {
            (new AnthropicProvider($client))->run(AiProviders::request('s', 'u', $tools), fn (string $name, array $input) => 'row');
            $this->fail('no failure');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::API, $e->reason);
            $this->assertTrue($e->sent);
            $this->assertNotNull($e->usage);
            $this->assertSame(1000, $e->usage->inputTokens, 'the tokens of the turn answered');
            $this->assertSame(100, $e->usage->outputTokens);
            $this->assertSame(1, $e->toolCalls);
            $this->assertCount(1, $e->requestIds);
        }
        // the first turn fails: nothing used before
        try {
            (new AnthropicProvider($this->client([])))->run(AiProviders::request('s', 'u', $tools), fn (string $name, array $input) => 'row');
            $this->fail('no failure');
        } catch (AiProviderException $e) {
            $this->assertNull($e->usage);
        }

        // the fake, as the real providers
        $fake = new FakeAiProvider([FakeAiProvider::tool('get_data'), FakeAiProvider::fail(AiProviderException::TIMEOUT)]);
        try {
            $fake->run(AiProviders::request('s', 'u', $tools), fn (string $name, array $input) => 'row');
            $this->fail('no failure');
        } catch (AiProviderException $e) {
            $this->assertTrue($e->sent, 'a turn was answered before');
            $this->assertSame(1000, $e->usage?->inputTokens);
            $this->assertSame(1, $e->toolCalls);
        }
    }

    public function testTheErrorsOfThePackageNeverHaveTheKey(): void
    {
        $error = new class ('401 invalid x-api-key sk-ant-api03-SECRETSECRET') extends \RuntimeException {
        };
        $e = AnthropicProvider::exceptionOf($error);
        $this->assertSame(AiProviderException::API, $e->reason);
        $this->assertTrue($e->sent, 'an error the service answered: the request had left');
        $this->assertStringNotContainsString('SECRETSECRET', $e->getMessage());

        // a key of another form (a gateway of the same API at another base URL) is left out too
        config(['exment.ai_agent.anthropic.api_key' => 'gw-key-0123456789abcdef']);
        $this->assertSame('gw-key-0123456789abcdef', AiProviders::anthropicKey());
        $e = AnthropicProvider::exceptionOf(new \RuntimeException('401 Incorrect API key provided: gw-key-0123456789abcdef.'));
        $this->assertStringNotContainsString('gw-key-0123456789abcdef', $e->getMessage());
        $this->assertStringContainsString('Incorrect API key provided: ***.', $e->getMessage());
        // the keys of the other providers, and the forms of the keys of the services
        config(['exment.ai_agent.openai.api_key' => 'other-key-0123456789', 'exment.ai_agent.gemini.api_key' => 'short']);
        $this->assertSame('a *** b *** c *** d short', AiProviders::withoutKeys('a other-key-0123456789 b sk-proj-abcdef123456 c AIzaSyA1234567890abc d short'));
        $this->assertSame('nothing to hide', AiProviders::withoutKeys('nothing to hide'));

        $client = $this->client([]);
        $client->messages->throw = new \RuntimeException('down');
        try {
            (new AnthropicProvider($client))->run(AiProviders::request('s', 'u'));
            $this->fail('no exception');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::API, $e->reason);
        }
    }

    public function testTheFake(): void
    {
        $fake = new FakeAiProvider([
            FakeAiProvider::tool('search_data', ['q' => 'refund']),
            FakeAiProvider::answer(['reply' => 'Draft']),
            FakeAiProvider::refuse('cyber'),
            FakeAiProvider::fail(AiProviderException::TIMEOUT),
            FakeAiProvider::fail(AiProviderException::TIMEOUT, true),
        ]);
        AiProviders::fake($fake);
        $response = AiProviders::make()->run(AiProviders::request('s', 'u', [], ['type' => 'object']), fn (string $name, array $input) => 'found: ' . $input['q']);
        $this->assertTrue($response->ok());
        $this->assertSame(['reply' => 'Draft'], $response->data);
        $this->assertSame([['name' => 'search_data', 'input' => ['q' => 'refund'], 'result' => 'found: refund']], $fake->toolCalls);
        $this->assertSame(2000, $response->usage->inputTokens);

        $this->assertSame(AiResponse::STATUS_REFUSED, AiProviders::make()->run(AiProviders::request('s', 'u'))->status);
        try {
            AiProviders::make()->run(AiProviders::request('s', 'u'));
            $this->fail('no failure');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::TIMEOUT, $e->reason);
            $this->assertFalse($e->sent);
        }
        try {
            AiProviders::make()->run(AiProviders::request('s', 'u'));
            $this->fail('no failure');
        } catch (AiProviderException $e) {
            $this->assertTrue($e->sent, 'said as sent');
        }
        $this->assertCount(4, $fake->requests);
        $this->assertSame(0, $fake->remaining());
    }

    /**
     * An answer of the Messages API as the package gives it (the properties read).
     *
     * @param array<int, object> $content
     */
    protected function message(string $stopReason, array $content, ?object $stopDetails = null, string $model = 'claude-opus-5-5'): object
    {
        $this->messageId++;
        return (object)[
            'id' => 'msg_' . $this->messageId,
            'model' => $model,
            'stopReason' => $stopReason,
            'stopDetails' => $stopDetails,
            'content' => $content,
            'usage' => (object)['inputTokens' => 1000, 'outputTokens' => 100, 'cacheReadInputTokens' => 0, 'cacheCreationInputTokens' => 0],
        ];
    }

    /**
     * A client with messages->create that answers the messages in their order (or throws the error of a model).
     *
     * @param array<int, object> $answers
     */
    protected function client(array $answers): mixed
    {
        $messages = new class ($answers) {
            /** @var array<int, array<int|string, mixed>> */
            public array $calls = [];
            public ?\Throwable $throw = null;
            /** @var array<string, \Throwable> the error of each model */
            public array $throwFor = [];

            /** @param array<int, object> $answers */
            public function __construct(public array $answers)
            {
            }

            public function create(mixed ...$params): object
            {
                if (isset($this->throw)) {
                    throw $this->throw;
                }
                $this->calls[] = $params;
                if (isset($this->throwFor[strval($params['model'] ?? '')])) {
                    throw $this->throwFor[strval($params['model'] ?? '')];
                }
                return array_shift($this->answers) ?? throw new \RuntimeException('no answer left');
            }
        };
        return (object)['messages' => $messages];
    }

    /**
     * The package refuses a timeout together with a client given ("Set the timeout on your
     * transporter instead"): the timeout is on the client given, and only then.
     */
    public function testTheTimeoutIsOnTheClientGivenNotBoth(): void
    {
        $request = new AiRequest(system: 's', user: 'u', model: 'claude-sonnet-5-5', timeout: 45);
        $options = AnthropicProvider::clientOptions($request);
        $this->assertTrue(class_exists('\\GuzzleHttp\\Client'));
        $this->assertArrayHasKey('transporter', $options);
        $this->assertInstanceOf(AiNoRedirectClient::class, $options['transporter'], 'a redirect is never followed');
        $this->assertArrayNotHasKey('timeout', $options);
        $this->assertArrayNotHasKey('streamIdleTimeout', $options);
        $this->assertArrayHasKey('maxRetries', $options);
    }

    /**
     * With the package installed: its client is made with these options (no request is sent).
     */
    public function testThePackageTakesTheOptions(): void
    {
        if (!class_exists('\\Anthropic\\Client')) {
            $this->markTestSkipped('anthropic-ai/sdk is not installed.');
        }
        $request = new AiRequest(system: 's', user: 'u', model: 'claude-sonnet-5-5', timeout: 30);
        $class = '\\Anthropic\\Client';
        $client = new $class(apiKey: 'test-key', baseUrl: 'http://127.0.0.1:9', requestOptions: AnthropicProvider::clientOptions($request));
        $this->assertIsObject($client);
    }

    /**
     * With the package installed: a run through the real client of the package, made by the
     * provider as on a site (the key and the base URL of the settings, the options of
     * clientOptions), its HTTP client answering what the test wrote (nothing leaves the machine).
     * The fake clients of the other tests cannot catch what only the package does: the options it
     * refuses, the request it sends, the answer it reads.
     */
    public function testARunThroughThePackage(): void
    {
        $sent = $this->skipWithoutThePackage();
        $provider = $this->providerOverThePackage($sent, [
            $this->answerOfThePackage('msg_01', 'end_turn', [['type' => 'text', 'text' => 'Hello', 'citations' => null]], [
                'input_tokens' => 12, 'output_tokens' => 5, 'cache_read_input_tokens' => 3, 'cache_creation_input_tokens' => 7,
            ]),
        ]);

        $response = $provider->run(new AiRequest(system: 'You help.', user: 'Say hello', model: 'claude-sonnet-5-5', maxOutputTokens: 256, timeout: 30));

        $this->assertSame(AiResponse::STATUS_OK, $response->status);
        $this->assertSame('Hello', $response->text);
        $this->assertSame('claude-sonnet-5-5', $response->model);
        $this->assertSame('end_turn', $response->stopReason);
        $this->assertSame(['msg_01'], $response->requestIds);
        $this->assertSame([12, 5, 3, 7], [$response->usage->inputTokens, $response->usage->outputTokens, $response->usage->cacheReadTokens, $response->usage->cacheWriteTokens]);

        $this->assertCount(1, $sent);
        $request = $sent[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('ai.example.invalid', $request->getUri()->getHost());
        $this->assertStringEndsWith('/v1/messages', $request->getUri()->getPath());
        $this->assertSame('test-key-not-real', $this->keyOf($request), 'the key of the settings is sent');
        $this->assertNotSame('', $request->getHeaderLine('anthropic-version'));
        $body = json_decode((string)$request->getBody(), true);
        $this->assertSame('claude-sonnet-5-5', $body['model']);
        $this->assertSame(256, $body['max_tokens']);
        $this->assertSame([['role' => 'user', 'content' => 'Say hello']], $body['messages']);
        $this->assertSame('You help.', $body['system'][0]['text']);
        $this->assertSame('ephemeral', $body['system'][0]['cache_control']['type'], 'the instructions kept in the cache of the prompt');
    }

    /**
     * With the package installed: a turn with a tool through the real client. The answer of the
     * model goes back as the package read it, the result of the tool with its id.
     */
    public function testATurnWithAToolThroughThePackage(): void
    {
        $sent = $this->skipWithoutThePackage();
        $provider = $this->providerOverThePackage($sent, [
            $this->answerOfThePackage('msg_01', 'tool_use', [
                ['type' => 'text', 'text' => 'Looking.', 'citations' => null],
                ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'lookup', 'input' => ['q' => 'apple'], 'caller' => ['type' => 'direct']],
            ], ['input_tokens' => 20, 'output_tokens' => 8]),
            $this->answerOfThePackage('msg_02', 'end_turn', [['type' => 'text', 'text' => 'Found it.', 'citations' => null]], ['input_tokens' => 30, 'output_tokens' => 4]),
        ]);
        $request = new AiRequest(system: 's', user: 'Find apple', model: 'claude-sonnet-5-5', timeout: 30, tools: [[
            'name' => 'lookup', 'description' => 'Looks a word up.',
            'input_schema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']], 'required' => ['q']],
        ]]);
        $asked = [];

        $response = $provider->run($request, function (string $name, array $input) use (&$asked) {
            $asked[] = [$name, $input];
            return 'apple: a fruit';
        });

        $this->assertSame(AiResponse::STATUS_OK, $response->status);
        $this->assertSame('Found it.', $response->text);
        $this->assertSame(1, $response->toolCalls);
        $this->assertSame([['lookup', ['q' => 'apple']]], $asked);
        $this->assertSame(['msg_01', 'msg_02'], $response->requestIds);
        $this->assertSame([50, 12], [$response->usage->inputTokens, $response->usage->outputTokens]);

        $this->assertCount(2, $sent);
        $first = json_decode((string)$sent[0]['request']->getBody(), true);
        $this->assertSame('lookup', $first['tools'][0]['name']);
        $this->assertSame('object', $first['tools'][0]['input_schema']['type']);
        $second = json_decode((string)$sent[1]['request']->getBody(), true);
        $this->assertCount(3, $second['messages']);
        $this->assertSame('assistant', $second['messages'][1]['role']);
        $uses = array_values(array_filter($second['messages'][1]['content'], fn ($block) => ($block['type'] ?? null) === 'tool_use'));
        $this->assertSame('toolu_01', $uses[0]['id'] ?? null, 'the answer of the model goes back as it came');
        $this->assertSame(['q' => 'apple'], $uses[0]['input'] ?? null);
        $this->assertSame('user', $second['messages'][2]['role']);
        $this->assertSame('tool_result', $second['messages'][2]['content'][0]['type']);
        $this->assertSame('toolu_01', $second['messages'][2]['content'][0]['tool_use_id']);
        $this->assertSame('apple: a fruit', $second['messages'][2]['content'][0]['content']);
    }

    /**
     * A redirect is never followed, as with OpenAI-compatible and Gemini (AiHttpProvider): the
     * client given to the package answers a 3xx as the same error, and the address it points to
     * (here this host) is never called. The package itself follows a 3xx, whatever Guzzle says.
     */
    public function testTheClientOfThePackageNeverFollowsARedirect(): void
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            $mock = new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response($status, ['Location' => 'http://127.0.0.1:9/v1/messages']),
                new \GuzzleHttp\Psr7\Response(200, [], 'reached'),
            ]);
            $sent = new \ArrayObject();
            // the same object, given by reference (the type of $sent is kept for the assertions)
            $history = $sent;
            $stack = \GuzzleHttp\HandlerStack::create($mock);
            $stack->push(\GuzzleHttp\Middleware::history($history));
            $client = new AiNoRedirectClient(new \GuzzleHttp\Client(['handler' => $stack, 'allow_redirects' => false]));
            try {
                $client->sendRequest(new \GuzzleHttp\Psr7\Request('POST', 'https://ai.example.invalid/v1/messages', [], '{}'));
                $this->fail('a redirect ' . $status);
            } catch (AiProviderException $e) {
                $this->assertSame(AiProviderException::REDIRECT, $e->reason, strval($status));
                $this->assertSame('HTTP ' . $status . ': the service answered with a redirect, not followed.', $e->getMessage());
            }
            $this->assertCount(1, $sent, 'one request only: ' . $status);
            $this->assertSame(1, $mock->count(), 'the redirect target is never reached: ' . $status);
        }

        // any other answer goes back as it came
        $mock = new \GuzzleHttp\Handler\MockHandler([new \GuzzleHttp\Psr7\Response(200, [], 'ok'), new \GuzzleHttp\Psr7\Response(404, [], 'nf')]);
        $client = new AiNoRedirectClient(new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($mock), 'allow_redirects' => false, 'http_errors' => false]));
        $this->assertSame('ok', (string)$client->sendRequest(new \GuzzleHttp\Psr7\Request('GET', 'https://ai.example.invalid/'))->getBody());
        $this->assertSame(404, $client->sendRequest(new \GuzzleHttp\Psr7\Request('GET', 'https://ai.example.invalid/'))->getStatusCode());
    }

    /**
     * With the package installed: a 302 or a 307 of the service is not followed by the package
     * either. One request only, nothing sent to the address of the redirect, the same reason and
     * message as OpenAI-compatible and Gemini, and no other model tried.
     */
    public function testARedirectIsNeverFollowedThroughThePackage(): void
    {
        foreach ([302, 307] as $status) {
            $sent = $this->skipWithoutThePackage();
            $provider = $this->providerOverThePackage($sent, [
                new \GuzzleHttp\Psr7\Response($status, ['Location' => 'http://127.0.0.1:9/v1/messages']),
                $this->answerOfThePackage('msg_01', 'end_turn', [['type' => 'text', 'text' => 'reached', 'citations' => null]], ['input_tokens' => 1, 'output_tokens' => 1]),
            ]);
            try {
                $provider->run(new AiRequest(system: 's', user: 'u', model: 'claude-sonnet-5-5', timeout: 30));
                $this->fail('a redirect ' . $status);
            } catch (AiProviderException $e) {
                $this->assertSame(AiProviderException::REDIRECT, $e->reason, strval($status));
                $this->assertSame('HTTP ' . $status . ': the service answered with a redirect, not followed.', $e->getMessage());
            }
            $this->assertCount(1, $sent, 'one request only: ' . $status);
            $this->assertSame('ai.example.invalid', $sent[0]['request']->getUri()->getHost());
        }
        // the words of the person: the same as for OpenAI-compatible and Gemini
        $this->assertSame(strval(exmtrans('byo_ai_feature.errors.redirect')), \Exceedone\Exment\Services\AiFeatures\AiFeatureCall::failureText(AiProviderException::REDIRECT));
    }

    /**
     * Skips without the package (a site or a machine that did not install it; CI installs it).
     *
     * @return \ArrayObject<int, array<mixed, mixed>> the requests sent, as Guzzle keeps them
     */
    protected function skipWithoutThePackage(): \ArrayObject
    {
        if (!class_exists('\\Anthropic\\Client') || !class_exists('\\GuzzleHttp\\Handler\\MockHandler')) {
            $this->markTestSkipped('anthropic-ai/sdk is not installed.');
        }
        config(['exment.ai_agent.anthropic.api_key' => 'test-key-not-real', 'exment.ai_agent.anthropic.base_url' => 'https://ai.example.invalid']);
        // the base URL is checked before each run (AiEndpoint): the name of the test resolved to a public address, no DNS
        AiEndpoint::$resolver = fn (string $host) => $host === 'ai.example.invalid' ? ['93.184.216.34'] : [];
        AiProviders::reset();
        return new \ArrayObject();
    }

    /**
     * The provider that makes its client as on a site, the handler of its HTTP client answering
     * the answers given (Guzzle's MockHandler) and keeping the requests in $sent.
     *
     * @param \ArrayObject<int, array<mixed, mixed>> $sent
     * @param array<int, \GuzzleHttp\Psr7\Response> $answers
     */
    protected function providerOverThePackage(\ArrayObject $sent, array $answers): AnthropicProvider
    {
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler($answers));
        $stack->push(\GuzzleHttp\Middleware::history($sent));
        $provider = new class () extends AnthropicProvider {
            public static ?\GuzzleHttp\HandlerStack $stack = null;

            public static function clientOptions(AiRequest $request, ?array $endpoint = null): array
            {
                $options = parent::clientOptions($request, $endpoint);
                // the HTTP client of the provider, with the handler of the test (the other options as made)
                \PHPUnit\Framework\Assert::assertInstanceOf(AiNoRedirectClient::class, $options['transporter'] ?? null);
                $options['transporter'] = new AiNoRedirectClient(new \GuzzleHttp\Client(['handler' => static::$stack, 'timeout' => $request->timeout, 'allow_redirects' => false]));
                return $options;
            }
        };
        $provider::$stack = $stack;
        return $provider;
    }

    /**
     * An answer of the Messages API, as the service sends it.
     *
     * @param array<int, array<string, mixed>> $content
     * @param array<string, int> $usage
     */
    protected function answerOfThePackage(string $id, string $stopReason, array $content, array $usage): \GuzzleHttp\Psr7\Response
    {
        return new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json', 'request-id' => 'req_' . $id], strval(json_encode([
            'id' => $id,
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-5-5',
            'content' => $content,
            'container' => null,
            'diagnostics' => null,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'stop_details' => null,
            'usage' => $usage + [
                'input_tokens' => 0, 'output_tokens' => 0, 'cache_creation' => null, 'cache_creation_input_tokens' => 0,
                'cache_read_input_tokens' => 0, 'inference_geo' => null, 'output_tokens_details' => null,
                'server_tool_use' => null, 'service_tier' => 'standard', 'speed' => null,
            ],
        ])));
    }

    /**
     * The key in the request (x-api-key, or "Authorization: Bearer" as newer versions of the package send it).
     */
    protected function keyOf(\Psr\Http\Message\RequestInterface $request): string
    {
        $key = $request->getHeaderLine('x-api-key');
        return $key !== '' ? $key : (string)preg_replace('/^Bearer\s+/', '', $request->getHeaderLine('Authorization'));
    }

    /**
     * The name of an exception without a namespace is kept whole in the message (JsonException).
     */
    public function testTheNameOfAnExceptionWithoutANamespace(): void
    {
        $e = AnthropicProvider::exceptionOf(new \JsonException('Syntax error'));
        $this->assertSame(AiProviderException::API, $e->reason);
        $this->assertStringStartsWith('JsonException: Syntax error', $e->getMessage());
        $e = AnthropicProvider::exceptionOf(new \RuntimeException('x'));
        $this->assertStringStartsWith('RuntimeException: x', $e->getMessage());
    }
}
