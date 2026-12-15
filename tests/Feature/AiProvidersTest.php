<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\AiGuardController;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiCostLimits;
use Exceedone\Exment\Services\Ai\AiEndpoint;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiModels;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiRequest;
use Exceedone\Exment\Services\Ai\AiResponse;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\Ai\AnthropicProvider;
use Exceedone\Exment\Services\Ai\GeminiProvider;
use Exceedone\Exment\Services\Ai\OpenAiProvider;
use Exceedone\Exment\Services\AiFeatures\ByoAiChat;
use Exceedone\Exment\Services\AiFeatures\AiFeatureCall;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcr;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/**
 * The providers of BYO AI besides Anthropic (ISS03119): OpenAI-compatible (OpenAI, and a local LLM
 * as Ollama by its base URL, without a key) and Gemini, called with the HTTP client of Laravel. Only
 * fake answers (Http::fake): no key, nothing leaves the machine. The form of the requests (the
 * instructions, the turns before, the documents, the tools, the form of the answer), the answers
 * (the text, the data, the tool calls, the tokens used), the errors (401, 429, timeout, a fallback
 * model), the models and what each can do (AI-OCR, the chatbot, the AI workers), and the page.
 */
class AiProvidersTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    /** @var mixed */
    protected $keptGuard;

    /** @var array<string, array<int, string>> the addresses of the hosts of the tests (no DNS) */
    protected array $hosts = [
        'ollama.test' => ['192.168.1.10'],
        'localhost' => ['127.0.0.1', '::1'],
        'public.test' => ['93.184.216.34'],
        'meta.test' => ['169.254.169.254'],
        'rebind.test' => ['192.168.1.20'],
        'mixed.test' => ['192.168.1.30', '93.184.216.35'],
        'myres.openai.azure.com' => ['20.1.2.3'],
        'nat64meta.test' => ['64:ff9b::a9fe:a9fe'],
        'nat64private.test' => ['64:ff9b::a00:5'],
    ];

    /** @var array<int, mixed> the answers of the services, in their order (Http::response, or a callable of the request) */
    protected array $answers = [];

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
        config([
            'exment.features_locked' => '',
            'exment.ai_enable' => true,
            'exment.ai_agent.provider' => null,
            'exment.ai_agent.max_retries' => 0,
            'exment.ai_agent.retry_wait_ms' => 0,
            'exment.ai_agent.fallbacks' => '',
            'exment.ai_agent.openai.api_key' => null,
            'exment.ai_agent.openai.base_url' => null,
            'exment.ai_agent.openai.model' => null,
            'exment.ai_agent.gemini.api_key' => null,
            'exment.ai_agent.gemini.base_url' => null,
            'exment.ai_agent.gemini.model' => null,
        ]);
        System::ai_guard([]);
        System::ai_providers([]);
        System::ai_openai_api_key(null);
        System::ai_gemini_api_key(null);
        System::ai_agent_anthropic_api_key(null);
        AiEndpoint::$resolver = fn (string $host) => $this->hosts[$host] ?? [];
        System::clearCache();
        AiGuard::reset();
        AiProviders::reset();
        $this->features(true);
        // every call answered with the next answer of the test (nothing leaves the machine)
        $this->answers = [];
        Http::fake(function (HttpRequest $request) {
            $next = array_shift($this->answers);
            if (is_null($next)) {
                return Http::response('no answer in the test', 500);
            }
            return is_callable($next) && !($next instanceof \GuzzleHttp\Promise\PromiseInterface) ? $next($request) : $next;
        });
    }

    protected function tearDown(): void
    {
        AiEndpoint::$resolver = null;
        System::ai_providers([]);
        System::ai_guard($this->keptGuard ?? []);
        System::byo_ai_chat_model('');
        System::byo_ai_ocr_model('');
        System::clearCache();
        AiGuard::reset();
        config($this->kept);
        $this->features(false);
        AiProviders::reset();
        parent::tearDown();
    }

    protected function features(bool $on): void
    {
        System::features([
            Features::BYO_AI_CHAT => ['enabled' => $on, 'role_groups' => null],
            Features::AI_AGENT => ['enabled' => $on, 'role_groups' => null],
            Features::BYO_AI_OCR => ['enabled' => $on, 'role_groups' => null],
        ]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * The settings of the screen: the provider, and by provider its settings.
     *
     * @param array<string, mixed> $settings
     */
    protected function screen(array $settings): void
    {
        AiModels::save($settings);
        System::clearCache();
    }

    /**
     * A local LLM (Ollama) with three models: one reads images, one calls tools, one reads images and PDFs.
     */
    protected function ollama(): void
    {
        $this->screen([
            'provider' => OpenAiProvider::NAME,
            OpenAiProvider::NAME => [
                'base_url' => 'http://ollama.test:11434/v1',
                'models' => [
                    ['id' => 'llava', 'documents' => true, 'pdf' => false, 'tools' => false],
                    ['id' => 'llama3.2', 'documents' => false, 'pdf' => false, 'tools' => true],
                    ['id' => 'qwen2.5vl:7b', 'documents' => true, 'pdf' => true, 'tools' => true],
                ],
            ],
        ]);
    }

    /**
     * An answer of the Chat Completions API.
     *
     * @param array<int, array<string, mixed>> $toolCalls
     * @return array<string, mixed>
     */
    protected function completion(string $content, string $finish = 'stop', array $toolCalls = [], string $model = 'llava'): array
    {
        $message = ['role' => 'assistant', 'content' => $content];
        if (count($toolCalls) > 0) {
            $message['tool_calls'] = $toolCalls;
        }
        return [
            'id' => 'chatcmpl-' . bin2hex(random_bytes(4)),
            'model' => $model,
            'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $finish]],
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 30, 'prompt_tokens_details' => ['cached_tokens' => 20]],
        ];
    }

    /**
     * An answer of the Generative Language API.
     *
     * @param array<int, array<string, mixed>> $parts
     * @return array<string, mixed>
     */
    protected function generated(array $parts, string $finish = 'STOP'): array
    {
        return [
            'candidates' => [['content' => ['role' => 'model', 'parts' => $parts], 'finishReason' => $finish]],
            'usageMetadata' => ['promptTokenCount' => 200, 'cachedContentTokenCount' => 50, 'candidatesTokenCount' => 40, 'thoughtsTokenCount' => 10],
            'modelVersion' => 'gemini-3.8-flash',
            'responseId' => 'resp-' . bin2hex(random_bytes(4)),
        ];
    }

    protected function login(string $loginId = TestDefine::TESTDATA_USER_LOGINID_ADMIN): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        return $user;
    }

    // ---------------------------------------------------------------- OpenAI-compatible

    public function testALocalLlmWithoutAKeyTheRequestAndTheAnswer(): void
    {
        $this->ollama();
        $this->answers = [Http::response($this->completion('{"title":"Invoice","amount":1200}'))];

        $provider = AiProviders::make();
        $this->assertInstanceOf(OpenAiProvider::class, $provider);
        $this->assertFalse(AiProviders::needsKey(), 'another base URL than OpenAI: no key needed');
        $this->assertTrue(AiProviders::ready());
        $this->assertTrue(AiFeatureCall::ready());

        $request = AiProviders::request('system words', 'read it', [], ['type' => 'object'], ['model' => 'llava']);
        $request->history = [['role' => 'user', 'content' => 'q1'], ['role' => 'assistant', 'content' => 'a1']];
        $request->attachments = [['media_type' => 'image/png', 'data' => base64_encode('png-bytes')]];
        $response = $provider->run($request);

        $this->assertSame(AiResponse::STATUS_OK, $response->status);
        $this->assertSame(['title' => 'Invoice', 'amount' => 1200], $response->data);
        $this->assertSame('llava', $response->model);
        $this->assertSame(['input_tokens' => 100, 'output_tokens' => 30, 'cache_read_tokens' => 20, 'cache_write_tokens' => 0], $response->usage->toArray());
        $this->assertCount(1, $response->requestIds);

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $sent) {
            $body = $sent->data();
            $this->assertSame('http://ollama.test:11434/v1/chat/completions', $sent->url());
            $this->assertFalse($sent->hasHeader('Authorization'), 'no key: no header');
            $this->assertSame('llava', $body['model']);
            $this->assertSame(['role' => 'system', 'content' => 'system words'], $body['messages'][0]);
            $this->assertSame(['role' => 'user', 'content' => 'q1'], $body['messages'][1]);
            $this->assertSame(['role' => 'assistant', 'content' => 'a1'], $body['messages'][2]);
            $last = $body['messages'][3];
            $this->assertSame('user', $last['role']);
            $this->assertSame('image_url', $last['content'][0]['type']);
            $this->assertSame('data:image/png;base64,' . base64_encode('png-bytes'), $last['content'][0]['image_url']['url']);
            $this->assertSame(['type' => 'text', 'text' => 'read it'], $last['content'][1]);
            $this->assertSame('json_schema', $body['response_format']['type']);
            $this->assertSame(['type' => 'object'], $body['response_format']['json_schema']['schema']);
            // not OpenAI: max_tokens
            $this->assertArrayHasKey('max_tokens', $body);
            $this->assertArrayNotHasKey('tools', $body);
            return true;
        });
    }

    public function testOpenAiWithAKeyAndTheTools(): void
    {
        config(['exment.ai_agent.openai.api_key' => 'sk-test-openai-123456']);
        $this->screen(['provider' => OpenAiProvider::NAME]);
        $this->assertTrue(AiProviders::needsKey());
        $this->assertSame(AiProviders::KEY_SERVER, AiProviders::keySource());
        // the models of OpenAI of the settings until the screen saves a list
        $this->assertSame(array_keys((array)config('exment.ai_agent.openai.models')), AiModels::names());

        $this->answers = [
            Http::response($this->completion('', 'tool_calls', [
                ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'search_data', 'arguments' => '{"q":"refund"}']],
            ], 'gpt-6.2-sol')),
            Http::response($this->completion('{"values":{"text":"done"}}', 'stop', [], 'gpt-6.2-sol')),
        ];

        $tools = [['name' => 'search_data', 'description' => 'Search', 'input_schema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]]]];
        $request = AiProviders::request('s', 'u', $tools, ['type' => 'object'], ['model' => 'gpt-6.2-sol']);
        $calls = [];
        $response = AiProviders::make()->run($request, function (string $name, array $input) use (&$calls) {
            $calls[] = [$name, $input];
            return 'found 1';
        });

        $this->assertSame(AiResponse::STATUS_OK, $response->status);
        $this->assertSame(['values' => ['text' => 'done']], $response->data);
        $this->assertSame([['search_data', ['q' => 'refund']]], $calls);
        $this->assertSame(1, $response->toolCalls);
        $this->assertSame(200, $response->usage->inputTokens, 'the tokens of both turns');
        $this->assertCount(2, $response->requestIds);

        $sent = Http::recorded();
        $this->assertCount(2, $sent);
        /** @var HttpRequest $first */
        $first = $sent[0][0];
        $this->assertSame('https://api.openai.com/v1/chat/completions', $first->url());
        $this->assertSame('Bearer sk-test-openai-123456', $first->header('Authorization')[0]);
        $this->assertArrayHasKey('max_completion_tokens', $first->data(), 'OpenAI: max_completion_tokens');
        $this->assertSame([
            'type' => 'function',
            'function' => ['name' => 'search_data', 'description' => 'Search', 'parameters' => $tools[0]['input_schema']],
        ], $first->data()['tools'][0]);
        /** @var HttpRequest $second */
        $second = $sent[1][0];
        $messages = $second->data()['messages'];
        $this->assertSame('assistant', $messages[2]['role']);
        $this->assertSame('call_1', $messages[2]['tool_calls'][0]['id']);
        $this->assertSame(['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => 'found 1'], $messages[3]);
    }

    public function testOpenAiNeedsItsKeyALocalLlmDoesNot(): void
    {
        $this->screen(['provider' => OpenAiProvider::NAME]);
        $this->assertFalse(AiProviders::ready());
        $this->assertFalse(AiFeatureCall::ready());
        try {
            AiProviders::make()->run(AiProviders::request('s', 'u', [], null, ['model' => 'gpt-6.2-sol']));
            $this->fail('no key');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::NO_KEY, $e->reason);
        }
        Http::assertNothingSent();

        // the key saved on the screen (encrypted), for this provider only
        AiProviders::saveScreenKey('sk-screen-openai-999', OpenAiProvider::NAME);
        System::clearCache();
        $this->assertSame('sk-screen-openai-999', AiProviders::key(OpenAiProvider::NAME));
        $this->assertSame(AiProviders::KEY_SCREEN, AiProviders::keySource(OpenAiProvider::NAME));
        $this->assertNull(AiProviders::key(GeminiProvider::NAME));
        $this->assertTrue(AiProviders::ready());
        $this->assertNotSame('sk-screen-openai-999', strval(System::query()->where('system_name', 'ai_openai_api_key')->value('system_value')), 'kept encrypted');
        AiProviders::saveScreenKey(null, OpenAiProvider::NAME);
        System::clearCache();
        $this->assertNull(AiProviders::key(OpenAiProvider::NAME));
    }

    public function testAPdfOnlyToAModelThatReadsPdfs(): void
    {
        $this->ollama();
        $this->answers = [Http::response($this->completion('{"a":"b"}', 'stop', [], 'qwen2.5vl:7b'))];
        $request = AiProviders::request('s', 'u', [], ['type' => 'object'], ['model' => 'llava']);
        $request->attachments = [['media_type' => 'application/pdf', 'data' => base64_encode('%PDF')]];
        try {
            AiProviders::make()->run($request);
            $this->fail('llava does not read PDFs');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::API, $e->reason);
        }
        Http::assertNothingSent();

        $request->model = 'qwen2.5vl:7b';
        $this->assertSame(AiResponse::STATUS_OK, AiProviders::make()->run($request)->status);
        Http::assertSent(function (HttpRequest $sent) {
            $part = $sent->data()['messages'][1]['content'][0];
            // the name of the file is never sent
            return $part['type'] === 'file' && $part['file']['filename'] === 'document.pdf'
                && $part['file']['file_data'] === 'data:application/pdf;base64,' . base64_encode('%PDF');
        });
    }

    public function testTheErrorsOfTheService(): void
    {
        config(['exment.ai_agent.openai.api_key' => 'sk-test-secret-abcdef']);
        $this->screen(['provider' => OpenAiProvider::NAME]);
        $request = AiProviders::request('s', 'u', [], null, ['model' => 'gpt-6.2-sol']);
        $cases = [
            [Http::response(['error' => ['message' => 'Incorrect API key provided: sk-test-secret-abcdef']], 401), AiProviderException::AUTH],
            [Http::response(['error' => ['message' => 'Rate limit reached']], 429), AiProviderException::RATE_LIMIT],
            [Http::response('busy', 503), AiProviderException::UNAVAILABLE],
            [Http::response(['error' => ['message' => 'bad request']], 400), AiProviderException::API],
            [fn (HttpRequest $sent) => Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out after 1000 milliseconds', $sent->toPsrRequest())), AiProviderException::TIMEOUT],
            [fn (HttpRequest $sent) => Create::rejectionFor(new ConnectException('cURL error 7: Failed to connect', $sent->toPsrRequest())), AiProviderException::CONNECTION],
        ];
        foreach ($cases as [$answer, $reason]) {
            $this->answers = [$answer];
            try {
                AiProviders::make()->run($request);
                $this->fail('an error: ' . $reason);
            } catch (AiProviderException $e) {
                $this->assertSame($reason, $e->reason);
                $this->assertStringNotContainsString('sk-test-secret-abcdef', $e->getMessage(), 'never the key');
            }
        }
    }

    public function testAFallbackModelOnlyWhenTheServiceIsNotAvailable(): void
    {
        $this->ollama();
        $this->answers = [Http::response('overloaded', 503), Http::response($this->completion('fine', 'stop', [], 'llama3.2'))];
        $request = AiProviders::request('s', 'u', [], null, ['model' => 'qwen2.5vl:7b', 'fallbacks' => 'llama3.2,not-of-this-provider']);
        $this->assertSame(['llama3.2'], $request->fallbackModels, 'only the models of the provider');
        $response = AiProviders::make()->run($request);
        $this->assertSame(AiResponse::STATUS_OK, $response->status);
        $this->assertSame('fine', $response->text);
        $this->assertSame('llama3.2', Http::recorded()[1][0]->data()['model']);

        // a PDF: never to a fallback model that does not read PDFs
        $this->answers = [Http::response('overloaded', 503), Http::response($this->completion('wrong', 'stop', [], 'llava'))];
        $pdf = AiProviders::request('s', 'u', [], null, ['model' => 'qwen2.5vl:7b', 'fallbacks' => 'llava']);
        $pdf->attachments = [['media_type' => 'application/pdf', 'data' => base64_encode('%PDF')]];
        try {
            AiProviders::make()->run($pdf);
            $this->fail('no fallback that reads PDFs');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::UNAVAILABLE, $e->reason);
        }
        $this->assertCount(3, Http::recorded(), 'llava never asked');
        $this->answers = [];

        // refused: never another model
        $this->answers = [Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'refusal' => 'No.'], 'finish_reason' => 'stop']]])];
        $this->assertSame(AiResponse::STATUS_REFUSED, AiProviders::make()->run($request)->status);
        // cut at the most tokens
        $this->answers = [Http::response($this->completion('half', 'length'))];
        $this->assertSame(AiResponse::STATUS_MAX_TOKENS, AiProviders::make()->run($request)->status);
        // not of the form asked
        $this->answers = [Http::response($this->completion('not json'))];
        $this->assertSame(AiResponse::STATUS_INVALID, AiProviders::make()->run(AiProviders::request('s', 'u', [], ['type' => 'object'], ['model' => 'llama3.2']))->status);
        // JSON in a block of code (some local models)
        $this->answers = [Http::response($this->completion("```json\n{\"a\":1}\n```"))];
        $this->assertSame(['a' => 1], AiProviders::make()->run(AiProviders::request('s', 'u', [], ['type' => 'object'], ['model' => 'llama3.2']))->data);
    }

    // ---------------------------------------------------------------- Gemini

    public function testGeminiTheRequestAndTheAnswer(): void
    {
        config(['exment.ai_agent.gemini.api_key' => 'AIzaTestGeminiKey1234567']);
        $this->screen(['provider' => GeminiProvider::NAME]);
        $this->answers = [Http::response($this->generated([['text' => 'thinking...', 'thought' => true], ['text' => '{"total":"3,300"}']]))];

        $request = AiProviders::request('system words', 'read it', [], ['type' => 'object', 'properties' => ['total' => ['type' => 'string']]], ['model' => 'gemini-3.8-flash']);
        $request->history = [['role' => 'user', 'content' => 'q1'], ['role' => 'assistant', 'content' => 'a1']];
        $request->attachments = [['media_type' => 'application/pdf', 'data' => base64_encode('%PDF')]];
        $provider = AiProviders::make();
        $this->assertInstanceOf(GeminiProvider::class, $provider);
        $response = $provider->run($request);

        $this->assertSame(AiResponse::STATUS_OK, $response->status);
        $this->assertSame(['total' => '3,300'], $response->data);
        $this->assertSame('gemini-3.8-flash', $response->model);
        // the cached input apart, the thoughts as output
        $this->assertSame(['input_tokens' => 150, 'output_tokens' => 50, 'cache_read_tokens' => 50, 'cache_write_tokens' => 0], $response->usage->toArray());

        Http::assertSent(function (HttpRequest $sent) {
            $body = $sent->data();
            $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent', $sent->url());
            $this->assertStringNotContainsString('AIza', $sent->url(), 'the key never in the URL');
            $this->assertSame('AIzaTestGeminiKey1234567', $sent->header('x-goog-api-key')[0]);
            $this->assertSame(['parts' => [['text' => 'system words']]], $body['systemInstruction']);
            $this->assertSame(['role' => 'user', 'parts' => [['text' => 'q1']]], $body['contents'][0]);
            $this->assertSame(['role' => 'model', 'parts' => [['text' => 'a1']]], $body['contents'][1]);
            $this->assertSame(['inlineData' => ['mimeType' => 'application/pdf', 'data' => base64_encode('%PDF')]], $body['contents'][2]['parts'][0]);
            $this->assertSame(['text' => 'read it'], $body['contents'][2]['parts'][1]);
            $this->assertSame('application/json', $body['generationConfig']['responseMimeType']);
            $this->assertSame('object', $body['generationConfig']['responseJsonSchema']['type']);
            return true;
        });
    }

    public function testGeminiTheToolsAndARefusal(): void
    {
        config(['exment.ai_agent.gemini.api_key' => 'AIzaTestGeminiKey1234567']);
        $this->screen(['provider' => GeminiProvider::NAME]);
        $this->answers = [
            Http::response($this->generated([['functionCall' => ['name' => 'get_data', 'args' => ['id' => 3]], 'thoughtSignature' => 'sig-1']])),
            Http::response($this->generated([['text' => 'The row 3 is open.']])),
        ];
        $tools = [['name' => 'get_data', 'description' => 'Get', 'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]]];
        $response = AiProviders::make()->run(AiProviders::request('s', 'u', $tools, null, ['model' => 'gemini-3.8-flash']), fn (string $name, array $input) => 'row ' . $input['id']);
        $this->assertSame(AiResponse::STATUS_OK, $response->status);
        $this->assertSame('The row 3 is open.', $response->text);
        $this->assertSame(1, $response->toolCalls);

        $sent = Http::recorded();
        $this->assertSame('get_data', $sent[0][0]->data()['tools'][0]['functionDeclarations'][0]['name']);
        $this->assertSame($tools[0]['input_schema'], $sent[0][0]->data()['tools'][0]['functionDeclarations'][0]['parametersJsonSchema']);
        $contents = $sent[1][0]->data()['contents'];
        // the answer of the model as it came (its thought signature), then the result
        $this->assertSame('model', $contents[1]['role']);
        $this->assertSame('sig-1', $contents[1]['parts'][0]['thoughtSignature']);
        $this->assertSame(['functionResponse' => ['name' => 'get_data', 'response' => ['result' => 'row 3']]], $contents[2]['parts'][0]);

        // the request blocked: refused, never another model
        $this->answers = [Http::response(['promptFeedback' => ['blockReason' => 'SAFETY'], 'usageMetadata' => ['promptTokenCount' => 10]])];
        $response = AiProviders::make()->run(AiProviders::request('s', 'u', [], null, ['model' => 'gemini-3.8-flash']));
        $this->assertSame(AiResponse::STATUS_REFUSED, $response->status);
        $this->assertSame('SAFETY', $response->refusalCategory);

        // the key refused
        $this->answers = [Http::response(['error' => ['code' => 400, 'message' => 'API key not valid. key=AIzaTestGeminiKey1234567', 'status' => 'INVALID_ARGUMENT']], 403)];
        try {
            AiProviders::make()->run(AiProviders::request('s', 'u', [], null, ['model' => 'gemini-3.8-flash']));
            $this->fail('refused');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::AUTH, $e->reason);
            $this->assertStringNotContainsString('AIzaTestGeminiKey1234567', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------- the models and what they can do

    public function testTheEffortIsSentOnlyWhereTheServiceTakesIt(): void
    {
        $tools = [['name' => 'search_data', 'description' => 'Search', 'input_schema' => ['type' => 'object']]];
        $request = fn (string $model, string $effort, array $with = []) => AiProviders::request('s', 'u', $with, null, ['model' => $model, 'effort' => $effort]);

        // OpenAI itself: reasoning_effort for the models known to take the efforts of Exment
        config(['exment.ai_agent.openai.api_key' => 'sk-test-openai-123456']);
        $this->screen(['provider' => OpenAiProvider::NAME]);
        $openai = new OpenAiProvider();
        foreach (['low', 'medium', 'high', 'xhigh', 'max'] as $effort) {
            foreach (OpenAiProvider::EFFORT_MODELS as $model) {
                $this->assertSame($effort, $openai->payload($request($model, $effort), [], $model)['reasoning_effort'] ?? null, $model . ' ' . $effort);
            }
        }
        // a model whose page does not say so, a name not known, no effort: not sent
        $this->assertArrayNotHasKey('reasoning_effort', $openai->payload($request('gpt-6.2-sol', 'high'), [], 'gpt-6.2-sol'));
        $this->assertArrayNotHasKey('reasoning_effort', $openai->payload($request('gpt-6.3-astra-2026-10-01', 'high'), [], 'gpt-6.3-astra-2026-10-01'));
        $this->assertArrayNotHasKey('reasoning_effort', $openai->payload($request('gpt-6.3-astra', ''), [], 'gpt-6.3-astra'));
        // with tools: not for the models that limit the tool calls of Chat Completions
        $this->assertSame('high', $openai->payload($request('gpt-6.3-astra', 'high', $tools), [], 'gpt-6.3-astra')['reasoning_effort'] ?? null);
        foreach (OpenAiProvider::EFFORT_NOT_WITH_TOOLS as $model) {
            $this->assertArrayNotHasKey('reasoning_effort', $openai->payload($request($model, 'high', $tools), [], $model), $model);
        }
        // the call itself
        $this->answers = [Http::response($this->completion('ok', 'stop', [], 'gpt-6.3-astra'))];
        AiProviders::make()->run($request('gpt-6.3-astra', 'xhigh'));
        Http::assertSent(fn (HttpRequest $sent) => ($sent->data()['reasoning_effort'] ?? null) === 'xhigh');

        // another server of the same form (a local LLM, also with the name of a model of OpenAI): never
        $this->ollama();
        $this->assertArrayNotHasKey('reasoning_effort', $openai->payload($request('llava', 'high'), [], 'llava'));
        $this->assertArrayNotHasKey('reasoning_effort', $openai->payload($request('gpt-6.3-astra', 'high'), [], 'gpt-6.3-astra'));

        // Gemini: thinkingConfig.thinkingLevel, the level of the same name; above the highest level of the model: its highest
        $gemini = new GeminiProvider();
        $level = fn (string $model, string $effort) => $gemini->payload($request($model, $effort), [], $model)['generationConfig']['thinkingConfig'] ?? null;
        foreach (array_keys(GeminiProvider::THINKING_LEVELS) as $model) {
            $this->assertSame(['thinkingLevel' => 'LOW'], $level($model, 'low'), $model);
            $this->assertSame(['thinkingLevel' => 'MEDIUM'], $level($model, 'medium'), $model);
            $this->assertSame(['thinkingLevel' => 'HIGH'], $level($model, 'high'), $model);
            $this->assertSame(['thinkingLevel' => 'HIGH'], $level($model, 'xhigh'), $model);
            $this->assertSame(['thinkingLevel' => 'HIGH'], $level($model, 'max'), $model);
            $this->assertNull($level($model, ''), $model);
        }
        // a model whose levels are not known: not sent (a level it does not take is an error)
        $this->assertNull($level('gemini-2.5-flash-lite', 'high'));
        $this->assertNull($level('gemini-4-neon', 'xhigh'));
        $this->assertNull(GeminiProvider::thinkingLevelOf('high', 'another-model'));
        // every model of the settings has its levels
        $this->assertSame(array_keys((array)config('exment.ai_agent.gemini.models')), array_keys(GeminiProvider::THINKING_LEVELS));
    }

    public function testTheModelsOfEachFeatureByWhatTheyCanDo(): void
    {
        // a local LLM before its models are written: none
        $this->screen(['provider' => OpenAiProvider::NAME, OpenAiProvider::NAME => ['base_url' => 'http://ollama.test:11434/v1']]);
        $this->assertSame([], AiModels::names());
        $this->assertSame(AiGuard::MODEL_NO_TOOLS, AiGuard::serverRefusal());

        $this->ollama();
        // AI-OCR: only the models that read images
        $this->assertSame(['llava', 'qwen2.5vl:7b'], AiVision::selectableModels());
        // the chatbot: every model
        $this->assertSame(['llava', 'llama3.2', 'qwen2.5vl:7b'], ByoAiChat::models());
        // the AI workers: only the models with tools
        $this->assertSame(['', 'llama3.2', 'qwen2.5vl:7b'], array_keys(AiGuardController::agentModelOptions(OpenAiProvider::NAME)));
        $this->assertSame(AiGuard::MODEL_NO_TOOLS, AiGuard::serverRefusal(), 'no model of the AI workers chosen');
        $this->assertFalse(AiProviders::serverReady());

        $this->screen(array_merge(AiModels::settings(), [OpenAiProvider::NAME => array_merge(AiModels::screen(OpenAiProvider::NAME), ['model' => 'llava'])]));
        $this->assertSame(AiGuard::MODEL_NO_TOOLS, AiGuard::serverRefusal(), 'a model without tools');
        $this->screen(array_merge(AiModels::settings(), [OpenAiProvider::NAME => array_merge(AiModels::screen(OpenAiProvider::NAME), ['model' => 'llama3.2'])]));
        $this->assertNull(AiGuard::serverRefusal());
        $this->assertTrue(AiProviders::serverReady());
        $this->assertSame('llama3.2', AiProviders::request('s', 'u')->model);

        // a PDF to AI-OCR: only with a model that reads PDFs
        System::byo_ai_ocr_model('llava');
        System::clearCache();
        $this->assertFalse(ByoAiOcr::readsPdf());
        $this->assertFalse(ByoAiOcr::supports('a.pdf', 100));
        $this->assertTrue(ByoAiOcr::supports('a.png', 100));
        $this->assertNotContains('pdf', ByoAiOcr::extensions());
        System::byo_ai_ocr_model('qwen2.5vl:7b');
        System::clearCache();
        $this->assertTrue(ByoAiOcr::supports('a.pdf', 100));

        // Gemini: the models of the settings until the screen saves a list; every one reads and calls tools
        $this->screen(['provider' => GeminiProvider::NAME]);
        $this->assertSame(array_keys((array)config('exment.ai_agent.gemini.models')), AiModels::names());
        $this->assertSame(AiModels::names(), AiVision::selectableModels());

        // the guard of BYO AI limits them as before
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, [GeminiProvider::NAME], ['gemini-3.8-flash']);
        $this->assertSame(['gemini-3.8-flash'], AiVision::selectableModels());
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, [OpenAiProvider::NAME], ['gemini-3.8-flash']);
        $this->assertSame([], AiVision::selectableModels());
        $this->assertSame(AiGuard::PROVIDER_NOT_ALLOWED, AiGuard::serverRefusal());
    }

    public function testTheModelNames(): void
    {
        foreach (['gpt-6.2-sol', 'llama3.2:3b', 'Qwen/Qwen2.5-VL-7B-Instruct', 'gemini-3.1-pro-preview'] as $model) {
            $this->assertTrue(AiModels::validId($model), $model);
        }
        foreach (['', 'a b', '<script>', str_repeat('a', 101)] as $model) {
            $this->assertFalse(AiModels::validId($model), $model);
        }
        $this->assertSame([
            'llava' => ['documents' => true, 'pdf' => false, 'tools' => false],
            'x' => ['documents' => false, 'pdf' => false, 'tools' => true],
        ], AiModels::normalize([
            ['id' => ' llava ', 'documents' => '1'],
            ['id' => 'llava', 'tools' => '1'],
            ['id' => 'bad name', 'tools' => '1'],
            // PDFs only with images
            ['id' => 'x', 'pdf' => '1', 'tools' => '1'],
        ]));
        $this->assertSame('http://ollama.test:11434/v1', AiProviders::normalizeBaseUrl(' http://ollama.test:11434/v1/ '));
        foreach (['ftp://x.test', 'http://user:pw@x.test/v1', 'http://x.test/v1?key=1', 'not a url'] as $url) {
            $this->assertNull(AiProviders::normalizeBaseUrl($url), $url);
        }
    }

    // ---------------------------------------------------------------- the page

    public function testThePageSavesTheProviderTheKeyAndTheModels(): void
    {
        $this->login();
        $this->get(admin_url('ai_guard'))->assertOk()
            ->assertSee(exmtrans('ai_provider.description'))
            ->assertSee('ai_key_new_openai', false)
            ->assertSee('data-ai-models="openai"', false);

        $this->post(admin_url('ai_guard'), [
            'clients_unknown' => AiGuard::UNKNOWN_REFUSE,
            'ai_provider' => OpenAiProvider::NAME,
            'ai_base_url_openai' => 'http://ollama.test:11434/v1/',
            'ai_models_sent' => [OpenAiProvider::NAME => '1', GeminiProvider::NAME => '1'],
            'ai_models' => [
                OpenAiProvider::NAME => [
                    ['id' => 'llava', 'documents' => '1'],
                    ['id' => 'llama3.2', 'tools' => '1'],
                    ['id' => ''],
                ],
                GeminiProvider::NAME => [['id' => 'gemini-3.8-flash', 'documents' => '1', 'pdf' => '1', 'tools' => '1']],
            ],
            'ai_openai_model' => 'llava',
            'ai_key_new_gemini' => 'AIzaPageKey000000000000',
            'ai_gemini_paid' => '1',
            'byo_ai_ocr_model' => 'llava',
            'byo_ai_chat_model' => 'llama3.2',
        ])->assertRedirect();
        System::clearCache();

        $this->assertSame(OpenAiProvider::NAME, AiProviders::providerName());
        $this->assertSame('http://ollama.test:11434/v1', AiProviders::baseUrl(OpenAiProvider::NAME));
        $this->assertSame(['llava', 'llama3.2'], AiModels::names());
        $this->assertSame(['gemini-3.8-flash'], AiModels::names(GeminiProvider::NAME));
        $this->assertSame('', AiProviders::model(), 'a model without tools is not kept for the AI workers');
        $this->assertSame('AIzaPageKey000000000000', AiProviders::key(GeminiProvider::NAME));
        $this->assertNull(AiProviders::key(OpenAiProvider::NAME));
        $this->assertSame('llava', ByoAiOcr::model());
        $this->assertSame('llama3.2', ByoAiChat::model());

        // the page again: the key never shown
        $this->get(admin_url('ai_guard'))->assertOk()->assertDontSee('AIzaPageKey000000000000');

        // a base URL that is not one: nothing saved
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_base_url_openai' => 'ftp://x.test'])
            ->assertRedirect()->assertSessionHasErrors('ai_base_url_openai');
        System::clearCache();
        $this->assertSame('http://ollama.test:11434/v1', AiProviders::baseUrl(OpenAiProvider::NAME));

        // the key removed; the page without the fields of the providers keeps them
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_key_clear_gemini' => '1', 'ai_openai_model' => 'llama3.2'])->assertRedirect();
        System::clearCache();
        $this->assertNull(AiProviders::key(GeminiProvider::NAME));
        $this->assertSame('llama3.2', AiProviders::model());
        $this->assertSame(['llava', 'llama3.2'], AiModels::names());
        $this->assertSame(OpenAiProvider::NAME, AiProviders::providerName());
    }

    public function testTheScreenComesFirstThenTheServerThenTheDefault(): void
    {
        // the provider
        $this->assertSame([AnthropicProvider::NAME, AiProviders::SOURCE_DEFAULT], [AiProviders::providerName(), AiProviders::providerSource()]);
        config(['exment.ai_agent.provider' => GeminiProvider::NAME]);
        $this->assertSame([GeminiProvider::NAME, AiProviders::KEY_SERVER], [AiProviders::providerName(), AiProviders::providerSource()]);
        $this->screen(['provider' => OpenAiProvider::NAME]);
        $this->assertSame([OpenAiProvider::NAME, AiProviders::KEY_SCREEN], [AiProviders::providerName(), AiProviders::providerSource()]);

        // the base URL, of every provider (Anthropic too)
        foreach (AiProviders::PROVIDERS as $provider) {
            $this->assertSame(AiProviders::SOURCE_DEFAULT, AiProviders::baseUrlSource($provider), $provider);
            $this->assertSame(AiProviders::defaultBaseUrl($provider), AiProviders::baseUrl($provider), $provider);
            config(['exment.ai_agent.' . $provider . '.base_url' => 'https://public.test/' . $provider]);
            $this->assertSame(['https://public.test/' . $provider, AiProviders::KEY_SERVER], [AiProviders::baseUrl($provider), AiProviders::baseUrlSource($provider)]);
            $this->screen(array_merge(AiModels::settings(), [$provider => ['base_url' => 'http://ollama.test:11434/' . $provider]]));
            $this->assertSame(['http://ollama.test:11434/' . $provider, AiProviders::KEY_SCREEN], [AiProviders::baseUrl($provider), AiProviders::baseUrlSource($provider)]);
        }
        $this->assertSame('https://api.anthropic.com', AiProviders::defaultBaseUrl(AnthropicProvider::NAME));

        // the key, of every provider: the screen, else the server
        foreach (AiProviders::PROVIDERS as $provider) {
            config(['exment.ai_agent.' . $provider . '.api_key' => 'server-' . $provider]);
            $this->assertSame(['server-' . $provider, AiProviders::KEY_SERVER], [AiProviders::key($provider), AiProviders::keySource($provider)]);
            AiProviders::saveScreenKey('screen-' . $provider, $provider);
            System::clearCache();
            $this->assertSame(['screen-' . $provider, AiProviders::KEY_SCREEN], [AiProviders::key($provider), AiProviders::keySource($provider)]);
        }
        $this->assertSame('screen-anthropic', AiProviders::anthropicKey());
    }

    // ---------------------------------------------------------------- the guard of the addresses

    public function testTheAddressesThatMayBeUsed(): void
    {
        $cases = [
            // a local LLM: http to localhost and the private ranges
            'http://ollama.test:11434/v1' => null,
            'http://localhost:11434/v1' => null,
            'http://127.0.0.1:11434/v1' => null,
            'http://10.1.2.3/v1' => null,
            'http://[::1]:11434/v1' => null,
            'http://100.64.0.5/v1' => null,
            // https elsewhere
            'https://public.test/v1' => null,
            'http://public.test/v1' => AiEndpoint::HTTPS_REQUIRED,
            'http://8.8.8.8/v1' => AiEndpoint::HTTPS_REQUIRED,
            // a name with a public address among its private ones: https
            'http://mixed.test/v1' => AiEndpoint::HTTPS_REQUIRED,
            // never: the metadata of the clouds, link-local, this host
            'http://169.254.169.254/latest/meta-data' => AiEndpoint::BLOCKED,
            'https://169.254.169.254/' => AiEndpoint::BLOCKED,
            'http://[fd00:ec2::254]/' => AiEndpoint::BLOCKED,
            'http://[fe80::1]/' => AiEndpoint::BLOCKED,
            'http://[::ffff:169.254.169.254]/' => AiEndpoint::BLOCKED,
            // an IPv4 address inside an IPv6 one (NAT64, 64:ff9b::/96) is checked as that address
            'http://[64:ff9b::169.254.169.254]/' => AiEndpoint::BLOCKED,
            'https://[64:ff9b::a9fe:a9fe]/' => AiEndpoint::BLOCKED,
            'https://nat64meta.test/v1' => AiEndpoint::BLOCKED,
            'http://[64:ff9b::10.1.2.3]:11434/v1' => null,
            'http://[64:ff9b::8.8.8.8]/v1' => AiEndpoint::HTTPS_REQUIRED,
            'https://[64:ff9b::8.8.8.8]/v1' => null,
            'http://[64:ff9b::0.0.0.0]/v1' => AiEndpoint::UNSPECIFIED,
            // another prefix is an IPv6 address of its own
            'https://[64:ff9c::a9fe:a9fe]/v1' => null,
            'http://metadata.google.internal/computeMetadata/v1' => AiEndpoint::BLOCKED,
            'https://meta.test/v1' => AiEndpoint::BLOCKED,
            // "any address": never a destination, said apart (a local LLM is at localhost)
            'http://0.0.0.0:11434/v1' => AiEndpoint::UNSPECIFIED,
            'http://[::]:11434/v1' => AiEndpoint::UNSPECIFIED,
            'http://[::ffff:0.0.0.0]:11434/v1' => AiEndpoint::UNSPECIFIED,
            'http://100.100.100.200/' => AiEndpoint::BLOCKED,
            // not an address of a service
            'ftp://ollama.test/v1' => AiEndpoint::INVALID,
            'https://user:pw@public.test/v1' => AiEndpoint::INVALID,
            'https://public.test/v1?x=1' => AiEndpoint::INVALID,
            'https://unknown.test/v1' => AiEndpoint::UNRESOLVED,
            // the services themselves: known, not resolved
            'https://api.openai.com/v1' => null,
            'https://generativelanguage.googleapis.com/v1beta' => null,
            'https://api.anthropic.com' => null,
        ];
        foreach ($cases as $url => $reason) {
            $this->assertSame($reason, AiEndpoint::refusal($url), $url);
        }
        $this->assertSame('ollama.test:11434:192.168.1.10', AiEndpoint::resolveEntry(AiEndpoint::inspect('http://ollama.test:11434/v1')));
        $this->assertSame('localhost:80:127.0.0.1', AiEndpoint::resolveEntry(AiEndpoint::inspect('http://localhost/v1')), 'IPv4 first');
        $this->assertTrue(AiEndpoint::internal('http://ollama.test:11434/v1'));
        $this->assertFalse(AiEndpoint::internal('https://public.test/v1'));
        $this->assertFalse(AiEndpoint::internal('https://mixed.test/v1'), 'a public address among them: not inside');
        $this->assertTrue(AiEndpoint::internal('http://[64:ff9b::10.1.2.3]:11434/v1'));
        $this->assertSame('nat64private.test:443:[64:ff9b::a00:5]', AiEndpoint::resolveEntry(AiEndpoint::inspect('https://nat64private.test/v1')), 'the call is pinned to the address as it was resolved');

        // a server shared by many sites (a SaaS): no private address at all
        config(['exment.ai_agent.allow_private_base_url' => false]);
        $this->assertSame(AiEndpoint::PRIVATE_BLOCKED, AiEndpoint::refusal('http://ollama.test:11434/v1'));
        $this->assertSame(AiEndpoint::PRIVATE_BLOCKED, AiEndpoint::refusal('https://10.0.0.5/v1'));
        $this->assertSame(AiEndpoint::PRIVATE_BLOCKED, AiEndpoint::refusal('https://[64:ff9b::10.0.0.5]/v1'));
        $this->assertSame(AiEndpoint::PRIVATE_BLOCKED, AiEndpoint::refusal('https://nat64private.test/v1'));
        $this->assertNull(AiEndpoint::refusal('https://[64:ff9b::8.8.8.8]/v1'));
        $this->assertSame(AiEndpoint::PRIVATE_BLOCKED, AiEndpoint::refusal('https://mixed.test/v1'));
        $this->assertSame(AiEndpoint::BLOCKED, AiEndpoint::refusal('http://169.254.169.254/'));
        $this->assertNull(AiEndpoint::refusal('https://public.test/v1'));
        $this->assertNotSame('', strval(exmtrans('ai_provider.url_errors.' . AiEndpoint::PRIVATE_BLOCKED)));
        $this->assertSame(AiEndpoint::UNSPECIFIED, AiEndpoint::refusal('http://0.0.0.0:11434/v1'));
        $this->assertStringContainsString('0.0.0.0', strval(exmtrans('ai_provider.url_errors.' . AiEndpoint::UNSPECIFIED)));
    }

    public function testTheCapOfTheCostCountsAPriceOfTheScreen(): void
    {
        $this->ollama();
        AiCostLimits::reset();
        $request = fn () => AiProviders::request('s', 'u', [], null, ['model' => 'llama3.2', 'max_cost_per_run' => 0.0001]);
        $this->answers = [
            Http::response($this->completion('fine', 'stop', [], 'llama3.2')),
            Http::response($this->completion('fine', 'stop', [], 'llama3.2')),
        ];
        // no price: the cost is not known, the cap of the cost has nothing to count
        $response = AiProviders::make()->run($request());
        $this->assertSame(AiResponse::STATUS_OK, $response->status);
        $this->assertNull($response->cost);

        // a price on the screen: 120 in (20 of them from the cache) and 30 out
        AiCostLimits::save(['prices' => ['llama3.2' => ['input' => 1.0, 'output' => 2.0]]]);
        $response = AiProviders::make()->run($request());
        $this->assertSame(AiResponse::STATUS_LIMIT, $response->status);
        $this->assertSame('cost', $response->limit);
        $this->assertEqualsWithDelta(0.00018, floatval($response->cost), 0.0000001);
        AiCostLimits::reset();
    }

    public function testAModelWithoutAPriceIsSaidOnThePageButNotForAnAiInside(): void
    {
        config(['exment.ai_agent.monthly_cost_limit' => 10]);
        AiCostLimits::reset();
        $models = [['id' => 'llama3.2', 'documents' => false, 'pdf' => false, 'tools' => true]];
        // a local LLM (a private address): not paid by the token, nothing to say
        $this->screen(['provider' => OpenAiProvider::NAME, OpenAiProvider::NAME => ['base_url' => 'http://ollama.test:11434/v1', 'model' => 'llama3.2', 'models' => $models]]);
        $this->assertSame('llama3.2', AiProviders::model());
        $this->assertSame([], AiGuardController::costUnpricedModels());
        $this->assertStringNotContainsString('ai-cost-banner-no-price', AiGuardController::costBannerHtml());

        // the same model at a public address: its cost is counted as 0, the page says so
        $this->screen(['provider' => OpenAiProvider::NAME, OpenAiProvider::NAME => ['base_url' => 'https://public.test/v1', 'model' => 'llama3.2', 'models' => $models]]);
        $this->assertSame(['llama3.2'], AiGuardController::costUnpricedModels());
        $this->assertStringContainsString('ai-cost-banner-no-price', AiGuardController::costBannerHtml());

        // with its price: nothing to say
        AiCostLimits::save(['prices' => ['llama3.2' => ['input' => 0.5, 'output' => 1.5]]]);
        $this->assertSame([], AiGuardController::costUnpricedModels());
        AiCostLimits::reset();
    }

    public function testTheAddressIsCheckedAgainBeforeEachCall(): void
    {
        $this->screen([
            'provider' => OpenAiProvider::NAME,
            OpenAiProvider::NAME => ['base_url' => 'http://rebind.test/v1', 'models' => [['id' => 'llama3.2', 'tools' => true]]],
            AnthropicProvider::NAME => ['base_url' => 'http://rebind.test/anthropic'],
        ]);
        $this->answers = [Http::response($this->completion('fine', 'stop', [], 'llama3.2'))];
        $this->assertSame('fine', AiProviders::make()->run(AiProviders::request('s', 'u', [], null, ['model' => 'llama3.2']))->text);

        // the name now points to the metadata of the cloud (DNS rebinding): nothing sent
        $this->hosts['rebind.test'] = ['169.254.169.254'];
        foreach ([AiProviders::make(), new AnthropicProvider()] as $provider) {
            try {
                $provider->run(AiProviders::request('s', 'u', [], null, ['model' => 'llama3.2']));
                $this->fail('blocked: ' . $provider->name());
            } catch (AiProviderException $e) {
                $this->assertSame(AiProviderException::BLOCKED_URL, $e->reason, $provider->name());
            }
        }
        Http::assertSentCount(1);
        $this->assertSame(strval(exmtrans('byo_ai_feature.errors.blocked_url')), AiFeatureCall::failureText(AiProviderException::BLOCKED_URL));

        // a redirect is not followed
        $this->hosts['rebind.test'] = ['192.168.1.20'];
        $this->answers = [Http::response('', 302, ['Location' => 'http://169.254.169.254/latest'])];
        try {
            AiProviders::make()->run(AiProviders::request('s', 'u', [], null, ['model' => 'llama3.2']));
            $this->fail('a redirect');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::REDIRECT, $e->reason);
            $this->assertSame('HTTP 302: the service answered with a redirect, not followed.', $e->getMessage());
        }
        Http::assertSentCount(2);
        // the words of the person: a redirect refused, not "try again"
        $this->assertSame(strval(exmtrans('byo_ai_feature.errors.redirect')), AiFeatureCall::failureText(AiProviderException::REDIRECT));
        $this->assertNotSame(strval(exmtrans('byo_ai_feature.errors.api')), AiFeatureCall::failureText(AiProviderException::REDIRECT));
    }

    public function testThePageRefusesAnAddressAndKeepsTheChangesInTheLog(): void
    {
        $this->login();
        $this->get(admin_url('ai_guard'))->assertOk()
            ->assertSee(exmtrans('ai_provider.trust_note'))
            ->assertSee('ai_base_url_anthropic', false)
            ->assertSee('ai_base_url_gemini', false);

        foreach ([
            'http://169.254.169.254/v1' => AiEndpoint::BLOCKED,
            'http://metadata.google.internal/v1' => AiEndpoint::BLOCKED,
            'http://public.test/v1' => AiEndpoint::HTTPS_REQUIRED,
        ] as $url => $reason) {
            foreach (AiProviders::PROVIDERS as $provider) {
                $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_base_url_' . $provider => $url, 'ai_key_new_' . $provider => 'sk-never-saved-000000'])
                    ->assertRedirect()->assertSessionHasErrors(['ai_base_url_' . $provider => strval(exmtrans('ai_provider.url_errors.' . $reason))]);
                System::clearCache();
                $this->assertSame(AiProviders::SOURCE_DEFAULT, AiProviders::baseUrlSource($provider), $url);
                $this->assertNull(AiProviders::screenKey($provider), 'nothing saved');
            }
        }

        // Anthropic through a proxy of the site, with the key on the screen
        $this->post(admin_url('ai_guard'), [
            'clients_unknown' => AiGuard::UNKNOWN_REFUSE,
            'ai_base_url_anthropic' => 'https://public.test/anthropic',
            'ai_key_new_anthropic' => 'sk-ant-page-key-123456',
        ])->assertRedirect()->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame(['https://public.test/anthropic', AiProviders::KEY_SCREEN], [AiProviders::baseUrl(AnthropicProvider::NAME), AiProviders::baseUrlSource(AnthropicProvider::NAME)]);
        $this->assertSame('sk-ant-page-key-123456', AiProviders::anthropicKey());
        $this->get(admin_url('ai_guard'))->assertOk()->assertDontSee('sk-ant-page-key-123456')
            ->assertSee(exmtrans('ai_provider.sources.screen'));

        // the operation log: what changed, never the key
        LogWriter::flush();
        /** @var OperationLog|null $row */
        $row = OperationLog::query()->where('path', 'ai_guard/providers')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $input = json_decode(strval($row->input), true);
        $this->assertSame('set', $input['ai_providers']['anthropic_key']);
        $this->assertSame('https://public.test/anthropic', $input['ai_providers']['anthropic_base_url']['to']);
        $this->assertSame(0, OperationLog::query()->where('input', 'like', '%sk-ant-page-key-123456%')->count(), 'the key never in the log');
        $this->assertSame(0, OperationLog::query()->where('input', 'like', '%sk-never-saved%')->count());

        // only the system administrators
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        // (as an ajax request: the page of a denied permission ends the process)
        $this->post(admin_url('ai_guard'), ['ai_base_url_anthropic' => 'https://public.test/other'], ['X-Requested-With' => 'XMLHttpRequest']);
        System::clearCache();
        $this->assertSame('https://public.test/anthropic', AiProviders::baseUrl(AnthropicProvider::NAME));
    }

    /**
     * A server that does not allow the private addresses (EXMENT_AI_ALLOW_PRIVATE_BASE_URL=false):
     * the refusal is said for the URL that is private only; a URL saved before, or one of the server
     * (.env), is said refused on the page, and does not stop the other settings from being saved.
     */
    public function testAPrivateAddressIsRefusedOnlyWhereItIs(): void
    {
        $this->screen([OpenAiProvider::NAME => ['base_url' => 'http://ollama.test:11434/v1']]);
        config(['exment.ai_agent.allow_private_base_url' => false, 'exment.ai_agent.gemini.base_url' => 'http://10.0.0.5/gemini']);
        AiProviders::reset();
        $privateText = strval(exmtrans('ai_provider.url_errors.' . AiEndpoint::PRIVATE_BLOCKED));
        $this->login();

        // the page: the saved URL and the one of the server are said refused, Anthropic (the service) is not
        $refusedText = strval(exmtrans('ai_provider.base_url_refused', ['reason' => $privateText]));
        $this->assertStringContainsString(e($refusedText), AiGuardController::baseUrlRefusalHtml(OpenAiProvider::NAME));
        $this->assertStringContainsString(e($refusedText), AiGuardController::baseUrlRefusalHtml(GeminiProvider::NAME));
        $this->assertSame('', AiGuardController::baseUrlRefusalHtml(AnthropicProvider::NAME));
        $page = strval($this->get(admin_url('ai_guard'))->assertOk()->getContent());
        $this->assertSame(2, substr_count($page, e($refusedText)), 'said for OpenAI-compatible and Gemini only');

        // the saved private URL sent back as it is: another URL is saved, no error for any field
        $this->post(admin_url('ai_guard'), [
            'clients_unknown' => AiGuard::UNKNOWN_REFUSE,
            'ai_base_url_openai' => 'http://ollama.test:11434/v1',
            'ai_base_url_anthropic' => 'https://public.test/anthropic',
        ])->assertRedirect()->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame('https://public.test/anthropic', AiProviders::baseUrl(AnthropicProvider::NAME));

        // a private URL entered: the error is on its own field only
        $this->post(admin_url('ai_guard'), [
            'clients_unknown' => AiGuard::UNKNOWN_REFUSE,
            'ai_base_url_openai' => 'http://ollama.test:11434/v1',
            'ai_base_url_anthropic' => 'http://10.1.2.3/anthropic',
        ])->assertRedirect()
            ->assertSessionHasErrors(['ai_base_url_anthropic' => $privateText])
            ->assertSessionDoesntHaveErrors(['ai_base_url_openai', 'ai_base_url_gemini']);
        System::clearCache();
        $this->assertSame('https://public.test/anthropic', AiProviders::baseUrl(AnthropicProvider::NAME), 'nothing saved');

        // 0.0.0.0 entered: said as "any address", not as a private one
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_base_url_anthropic' => 'http://0.0.0.0:11434'])
            ->assertRedirect()->assertSessionHasErrors(['ai_base_url_anthropic' => strval(exmtrans('ai_provider.url_errors.' . AiEndpoint::UNSPECIFIED))]);

        // the URL kept is still refused when the AI is called (checked again before each call)
        $this->assertSame(AiEndpoint::PRIVATE_BLOCKED, AiEndpoint::refusal(AiProviders::baseUrl(OpenAiProvider::NAME)));
    }

    // ---------------------------------------------------------------- whether the data is used for training

    public function testWhetherWhatIsSentIsUsedForTraining(): void
    {
        $use = fn (string $provider) => AiProviders::dataUse($provider)[0];
        // the APIs of the services: not used for training by default; Gemini: paid keys only
        $this->assertSame([AiProviders::DATA_NOT_TRAINED, AiProviders::DATA_POLICIES[AnthropicProvider::NAME]], AiProviders::dataUse(AnthropicProvider::NAME));
        $this->assertSame([AiProviders::DATA_NOT_TRAINED, AiProviders::DATA_POLICIES[OpenAiProvider::NAME]], AiProviders::dataUse(OpenAiProvider::NAME));
        $this->assertSame([AiProviders::DATA_GEMINI_PAID_ONLY, AiProviders::DATA_POLICIES[GeminiProvider::NAME]], AiProviders::dataUse(GeminiProvider::NAME));

        $base = function (string $provider, string $url) {
            $this->screen(array_merge(AiModels::settings(), [$provider => ['base_url' => $url]]));
        };
        // OpenAI-compatible: Azure OpenAI, inside, elsewhere
        $base(OpenAiProvider::NAME, 'https://myres.openai.azure.com/openai/v1');
        $this->assertSame([AiProviders::DATA_AZURE, AiProviders::DATA_POLICIES[AiProviders::DATA_AZURE]], AiProviders::dataUse(OpenAiProvider::NAME));
        $base(OpenAiProvider::NAME, 'http://ollama.test:11434/v1');
        $this->assertSame([AiProviders::DATA_INTERNAL, null], AiProviders::dataUse(OpenAiProvider::NAME));
        // inside: only "the data does not leave", never "check the rules of this address" with it
        $html = AiGuardController::dataUseHtml(OpenAiProvider::NAME);
        $this->assertStringContainsString(e(strval(exmtrans('ai_provider.data_use.internal'))), $html);
        $this->assertStringNotContainsString('data-ai-data-use-check', $html);
        $this->assertStringNotContainsString(e(strval(exmtrans('ai_provider.data_use.check_terms'))), $html);
        $base(OpenAiProvider::NAME, 'https://public.test/v1');
        $this->assertSame(AiProviders::DATA_CHECK_TERMS, $use(OpenAiProvider::NAME));
        $this->assertSame(1, substr_count(AiGuardController::dataUseHtml(OpenAiProvider::NAME), e(strval(exmtrans('ai_provider.data_use.check_terms')))), 'said once');
        // Anthropic through another address
        $base(AnthropicProvider::NAME, 'http://ollama.test/anthropic');
        $this->assertSame(AiProviders::DATA_INTERNAL, $use(AnthropicProvider::NAME));
        $base(AnthropicProvider::NAME, 'https://public.test/anthropic');
        $this->assertSame(AiProviders::DATA_CHECK_TERMS, $use(AnthropicProvider::NAME));

        // another address than the service: the rules are checked by the administrator
        $this->screen([]);
        foreach (AiProviders::PROVIDERS as $provider) {
            $this->assertTrue(AiProviders::officialEndpoint($provider), $provider);
        }
        $base(GeminiProvider::NAME, 'https://public.test/gemini');
        $this->assertFalse(AiProviders::officialEndpoint(GeminiProvider::NAME));
        $this->assertSame(AiProviders::DATA_GEMINI_PAID_ONLY, $use(GeminiProvider::NAME));
        $this->assertStringContainsString('data-ai-data-use-check', AiGuardController::dataUseHtml(GeminiProvider::NAME));
        $this->assertStringNotContainsString('data-ai-data-use-check', AiGuardController::dataUseHtml(AnthropicProvider::NAME));
        $this->assertStringContainsString(AiProviders::DATA_POLICIES_CHECKED, AiGuardController::dataUseHtml(AnthropicProvider::NAME));

        // Azure OpenAI takes its key in the header api-key
        config(['exment.ai_agent.openai.api_key' => 'azure-key-0001']);
        $this->screen([
            'provider' => OpenAiProvider::NAME,
            OpenAiProvider::NAME => ['base_url' => 'https://myres.openai.azure.com/openai/v1', 'models' => [['id' => 'gpt-6.2-sol', 'tools' => true]]],
        ]);
        $this->answers = [Http::response($this->completion('ok', 'stop', [], 'gpt-6.2-sol'))];
        AiProviders::make()->run(AiProviders::request('s', 'u', [], null, ['model' => 'gpt-6.2-sol']));
        Http::assertSent(fn (HttpRequest $sent) => $sent->header('api-key') === ['azure-key-0001'] && !$sent->hasHeader('Authorization'));
    }

    public function testAKeyOfGeminiOnlyWhenItIsPaid(): void
    {
        $this->login();
        $this->get(admin_url('ai_guard'))->assertOk()
            ->assertSee(exmtrans('ai_provider.data_use.gemini_paid_only'))
            ->assertSee(exmtrans('ai_provider.data_use.not_trained'))
            ->assertSee(AiProviders::DATA_POLICIES[GeminiProvider::NAME], false)
            ->assertSee('ai_gemini_paid', false);

        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_key_new_gemini' => 'AIzaFreeTier0000000000'])
            ->assertRedirect()->assertSessionHasErrors(['ai_gemini_paid' => strval(exmtrans('ai_provider.gemini_paid_required'))]);
        System::clearCache();
        $this->assertNull(AiProviders::screenKey(GeminiProvider::NAME));

        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_key_new_gemini' => 'AIzaPaid00000000000000', 'ai_gemini_paid' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame('AIzaPaid00000000000000', AiProviders::screenKey(GeminiProvider::NAME));
        // "a paid API key" is kept: YES when the page is opened again
        $values = function (): array {
            $method = new \ReflectionMethod(AiGuardController::class, 'values');
            return $method->invoke(new AiGuardController());
        };
        $this->assertTrue(AiModels::screen(GeminiProvider::NAME)['paid'] ?? null);
        $this->assertSame('1', $values()['ai_gemini_paid']);
        // and NO when set to NO
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_gemini_paid' => '0'])->assertRedirect()->assertSessionHasNoErrors();
        System::clearCache();
        $this->assertSame('0', $values()['ai_gemini_paid']);
        $this->assertSame('AIzaPaid00000000000000', AiProviders::screenKey(GeminiProvider::NAME), 'the key kept');

        // a local LLM: the data does not leave
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_base_url_openai' => 'http://ollama.test:11434/v1'])->assertRedirect();
        System::clearCache();
        $this->get(admin_url('ai_guard'))->assertOk()->assertSee(exmtrans('ai_provider.data_use.internal'));
    }
}
