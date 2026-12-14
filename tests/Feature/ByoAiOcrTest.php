<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiAsyncProvider;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiReadsDocuments;
use Exceedone\Exment\Services\Ai\AiRequest;
use Exceedone\Exment\Services\Ai\AiResponse;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\Ai\AnthropicProvider;
use Exceedone\Exment\Services\Ai\FakeAiProvider;
use Exceedone\Exment\Services\AiFeatures\AiFeatureCall;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcr;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcrConsent;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcrPrompt;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;

/**
 * AI-OCR with BYO AI (ISS03119). Off by default (the feature, and no model chosen); only the models
 * that read documents can be chosen (the capability of the provider, the flag
 * exment.ai_agent.vision_models, and the guard of BYO AI); the document given to the provider of the
 * settings (AiProviders: Anthropic, with a client of the package that answers what the test wrote,
 * as Unit\AiProviderTest); the names of the columns and the choices masked, the name of the file
 * never sent; the send log; the values fill the form as the fields take them (the dates of the
 * Japanese eras, the numbers, the choices); a provider that answers later works without a change of
 * the feature.
 */
class ByoAiOcrTest extends FeatureTestBase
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
        System::byo_ai_ocr_model('');
        System::ai_guard($this->keptGuard ?? []);
        AiGuard::reset();
        config($this->kept);
        $this->features(false, false);
        AiMasking::reset();
        AiProviders::reset();
        parent::tearDown();
    }

    protected function features(bool $ocr, bool $agents): void
    {
        System::features([
            Features::BYO_AI_OCR => ['enabled' => $ocr, 'role_groups' => null],
            Features::AI_AGENT => ['enabled' => $agents, 'role_groups' => null],
        ]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function model(string $model): void
    {
        System::byo_ai_ocr_model($model);
        System::clearCache();
        System::clearRequestSession();
    }

    protected function login(string $loginId = TestDefine::TESTDATA_USER_LOGINID_ADMIN): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        // agreed that the image goes to the AI as it is (asked the first time: ByoAiSecurityTest)
        if (!ByoAiOcrConsent::given($user)) {
            ByoAiOcrConsent::give($user);
        }
        return $user;
    }

    protected function table(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS);
    }

    protected function column(string $type): CustomColumn
    {
        foreach (ByoAiOcr::columns($this->table()) as $column) {
            if ($column->column_type === $type) {
                return $column;
            }
        }
        $this->fail("no column $type read by the AI-OCR");
    }

    protected function url(string $path = ''): string
    {
        return admin_urls('data', $this->table()->table_name, 'byo_ai_ocr') . ($path !== '' ? '/' . $path : '');
    }

    protected function upload(string $name = 'invoice-of-Hanako-Yamada.png', string $contents = "\x89PNG\r\n\x1a\nfake image"): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }

    /**
     * An answer of the Messages API as the package gives it (the properties read).
     *
     * @param array<int, object> $content
     */
    protected function message(string $stopReason, array $content, string $model = 'claude-sonnet-5-5'): object
    {
        return (object)[
            'id' => 'msg_test_' . bin2hex(random_bytes(4)),
            'model' => $model,
            'stopReason' => $stopReason,
            'stopDetails' => null,
            'content' => $content,
            'usage' => (object)['inputTokens' => 1500, 'outputTokens' => 60, 'cacheReadInputTokens' => 0, 'cacheCreationInputTokens' => 0],
        ];
    }

    /**
     * An answer with the JSON object read.
     *
     * @param array<string, mixed> $data
     */
    protected function answer(array $data, string $model = 'claude-sonnet-5-5'): object
    {
        return $this->message('end_turn', [(object)['type' => 'text', 'text' => strval(json_encode($data))]], $model);
    }

    /**
     * The client of the package for the provider of BYO AI (AiProviders::fake(new AnthropicProvider($client))):
     * messages->create answers in their order, or throws.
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

    /**
     * An error of the package with the status of the answer (as APIStatusException).
     */
    protected function statusError(int $code): \RuntimeException
    {
        return new class ($code) extends \RuntimeException {
            public ?int $status;

            public function __construct(int $code)
            {
                parent::__construct('status ' . $code);
                $this->status = $code;
            }
        };
    }

    // ---------------------------------------------------------------- off by default, the choice

    public function testOffUntilTurnedOnAndAModelThatReadsImagesIsChosen(): void
    {
        $client = $this->client([]);
        // the feature on, no model: no AI-OCR
        $this->assertSame('', ByoAiOcr::model());
        $this->assertFalse(ByoAiOcr::enabled());
        $this->assertFalse(ByoAiOcr::available($this->table()));
        $this->login();
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertNotFound();
        $this->get(admin_urls('data', $this->table()->table_name, 'create'))->assertOk()->assertDontSee('data-byo-ai-ocr-url', false);

        // a model chosen: the button
        $this->model('claude-sonnet-5-5');
        $this->assertTrue(ByoAiOcr::enabled());
        $this->assertTrue(ByoAiOcr::available($this->table()));
        $page = $this->get(admin_urls('data', $this->table()->table_name, 'create'))->assertOk()->assertSee('data-byo-ai-ocr-url', false);
        // the notice "reading" is cleared even with the mouse on it (the hover of toastr keeps a notice shown)
        $page->assertSee("reading.off('mouseenter mouseleave')", false);
        $page->assertSee('toastr.clear(reading, {force: true})', false);
        // and removed at once on any answer (a refusal too: the limits, the consent, the guard)
        $page->assertSee("toastClass: 'toast byo-ai-ocr-reading'", false);
        $page->assertSee("$('.byo-ai-ocr-reading').stop(true, true).remove()", false);

        // the feature off (the default): none, and its URL is refused
        $this->assertFalse(Features::definitions()[Features::BYO_AI_OCR]['default']);
        $this->features(false, true);
        $this->assertFalse(ByoAiOcr::enabled());
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertNotFound();
        // the AI agents off (BYO AI on the server, which it needs): none
        $this->features(true, false);
        $this->assertFalse(ByoAiOcr::enabled());
        $this->features(true, true);

        // no key: none
        config(['exment.ai_agent.anthropic.api_key' => null]);
        $this->assertFalse(ByoAiOcr::enabled());
        config(['exment.ai_agent.anthropic.api_key' => $this->key]);

        // the site stopped by the guard: none
        AiGuard::stopAll($this->login(), 'test');
        $this->assertFalse(ByoAiOcr::enabled());
        AiGuard::resumeAll($this->login());
        $this->assertTrue(ByoAiOcr::enabled());
        $this->assertCount(0, $client->messages->calls);
    }

    public function testOnlyTheModelsThatReadImagesCanBeChosen(): void
    {
        // the capability of the provider, and the flag of the models
        $this->assertTrue(AiVision::canRead(new AnthropicProvider(), 'claude-opus-5-5'));
        $this->assertFalse(AiVision::canRead(new AnthropicProvider(), 'claude-not-a-model'));
        // a provider without the capability is never given a document
        $this->assertFalse(AiVision::canRead(new FakeAiProvider(), 'claude-opus-5-5'));
        $this->assertContains('claude-haiku-5-5', AiVision::selectableModels());

        // not a model that reads images: not kept
        ByoAiOcr::saveModel('claude-not-a-model');
        System::clearCache();
        $this->assertSame('', ByoAiOcr::model());

        // a model taken out of the flag: not used any more
        $this->model('claude-sonnet-5-5');
        config(['exment.ai_agent.vision_models' => ['claude-opus-5-5']]);
        $this->assertSame(['claude-opus-5-5'], AiVision::selectableModels());
        $this->assertFalse(ByoAiOcr::enabled());

        // the guard of BYO AI: only the models allowed
        config(['exment.ai_agent.vision_models' => ['claude-opus-5-5', 'claude-sonnet-5-5']]);
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, ['anthropic'], ['claude-opus-5-5']);
        $this->assertSame(['claude-opus-5-5'], AiVision::selectableModels());
        $this->assertFalse(ByoAiOcr::enabled());
        // the provider not allowed: none
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, [], ['claude-opus-5-5']);
        $this->assertCount(0, AiVision::selectableModels());
        // a provider not known: none
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, false, [], []);
        config(['exment.ai_agent.provider' => 'other']);
        $this->assertCount(0, AiVision::selectableModels());
        config(['exment.ai_agent.provider' => 'anthropic']);

        // the page of the guard: the models that read images only, saved
        $this->login();
        $this->get(admin_url('ai_guard'))->assertOk()
            ->assertSee('byo_ai_ocr_model', false)
            ->assertSee('claude-sonnet-5-5', false)
            ->assertSee(strval(exmtrans('byo_ai_feature.sent.header')), false);
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'byo_ai_ocr_model' => 'claude-sonnet-5-5'])->assertRedirect();
        System::clearCache();
        $this->assertSame('claude-sonnet-5-5', ByoAiOcr::model());
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'byo_ai_ocr_model' => 'claude-not-a-model'])->assertRedirect();
        System::clearCache();
        $this->assertSame('', ByoAiOcr::model());
    }

    // ---------------------------------------------------------------- the request (Anthropic)

    public function testAnImageIsReadAndFillsTheFormOnce(): void
    {
        $this->model('claude-sonnet-5-5');
        $text = $this->column(ColumnType::TEXT);
        $valtext = $this->column(ColumnType::SELECT_VALTEXT);
        $date = $this->column(ColumnType::DATE);
        $client = $this->client([$this->answer([
            $text->column_name => 'ACME Inc.',
            $valtext->column_name => 'BAR',
            $date->column_name => '令和9年4月5日',
            'not_asked' => 'x',
        ])]);
        $contents = "\x89PNG\r\n\x1a\nfake image";

        $this->login();
        $response = $this->post($this->url(), ['file' => $this->upload('invoice-of-Hanako-Yamada.png', $contents)], static::AJAX);
        // read at once
        $response->assertOk()->assertJson(['result' => true, 'status' => AiFeatureRequest::COMPLETED]);
        $requestId = strval($response->json('request_id'));

        // one call of the package, as the AI agents make it: the model, the image then the text, the form of the answer
        $this->assertCount(1, $client->messages->calls);
        $params = $client->messages->calls[0];
        $this->assertSame('claude-sonnet-5-5', $params['model']);
        $content = $params['messages'][0]['content'];
        $this->assertSame(['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/png', 'data' => base64_encode($contents)]], $content[0]);
        $this->assertSame('text', $content[1]['type']);
        $this->assertStringContainsString(strval($text->column_name), $content[1]['text']);
        $schema = $params['outputConfig']['format']['schema'];
        $this->assertContains($text->column_name, $schema['required']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertArrayNotHasKey('tools', $params);
        // the name of the file is never sent
        $this->assertStringNotContainsString('Hanako', strval(json_encode($params)));

        // the send log: the feature, the table, the size, the provider and the model; the values kept until taken
        /** @var AiFeatureRequest $row */
        $row = AiFeatureRequest::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame(ByoAiOcr::LOG_FEATURE, $row->feature);
        $this->assertSame($this->table()->table_name, $row->target);
        $this->assertSame('anthropic', $row->provider);
        $this->assertSame('claude-sonnet-5-5', $row->model);
        $this->assertGreaterThan(strlen($contents), intval($row->bytes_sent));
        $this->assertSame(1500, $row->usageArray()['input_tokens'] ?? null);
        $this->assertNotNull($row->output_data);
        $this->assertStringNotContainsString('ACME', strval($row->output_data));

        // another person: not given
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertContains($this->get($this->url($requestId), static::AJAX)->status(), [403, 404]);

        // the form takes the values (a choice from its text, a date of an era; what was not asked left out), once
        $this->login();
        $values = (array)$this->get($this->url($requestId), static::AJAX)->assertOk()
            ->assertJson(['status' => AiFeatureRequest::COMPLETED])->json('values');
        $this->assertSame('ACME Inc.', $values[$text->column_name]);
        $this->assertSame('bar', $values[$valtext->column_name]);
        $this->assertSame('2027-04-05', $values[$date->column_name]);
        $this->assertArrayNotHasKey('not_asked', $values);
        $row->refresh();
        $this->assertNull($row->output_data);
        $this->assertCount(1, $client->messages->calls);

        // listed on the page of the guard (never the data)
        $this->get(admin_url('ai_guard'))->assertOk()
            ->assertSee('data-ai-feature-sent', false)
            ->assertSee(strval($this->table()->table_view_name), false)
            ->assertDontSee($requestId, false)
            ->assertDontSee('ACME', false);
    }

    public function testAPdfIsSentAsADocument(): void
    {
        $this->model('claude-opus-5-5');
        $client = $this->client([$this->answer([], 'claude-opus-5-5')]);
        $this->login();
        $this->post($this->url(), ['file' => $this->upload('a.pdf', '%PDF-1.7 fake')], static::AJAX)->assertOk();
        $params = $client->messages->calls[0];
        $this->assertSame('claude-opus-5-5', $params['model']);
        $this->assertSame(['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode('%PDF-1.7 fake')]], $params['messages'][0]['content'][0]);
    }

    public function testTheNamesOfTheColumnsAreMaskedBeforeTheyAreSent(): void
    {
        $this->model('claude-sonnet-5-5');
        $table = $this->table();
        $text = $this->column(ColumnType::TEXT);
        $kept = $text->column_view_name;
        $text->column_view_name = 'Contact taro@example.com';
        $client = $this->client([$this->answer([])]);
        $this->login();

        $row = ByoAiOcr::submit($table, 'fake image', 'scan.jpg');
        $this->assertSame(AiFeatureRequest::COMPLETED, $row->status);
        $this->assertGreaterThanOrEqual(1, intval($row->masked));
        $params = $client->messages->calls[0];
        $this->assertStringNotContainsString('taro@example.com', strval(json_encode($params)));
        $this->assertStringContainsString('Contact ' . AiMasking::MASK, $params['messages'][0]['content'][1]['text']);
        $this->assertSame('image/jpeg', $params['messages'][0]['content'][0]['source']['mediaType']);
        $text->column_view_name = $kept;
    }

    public function testTheErrors(): void
    {
        $this->model('claude-sonnet-5-5');
        $client = $this->client([]);
        $this->login();

        // a file not read (tif), or too large: nothing sent
        $this->post($this->url(), ['file' => $this->upload('a.tif', 'II*')], static::AJAX)
            ->assertStatus(422)->assertJson(['result' => false, 'code' => 'file_invalid']);
        $this->post($this->url(), ['file' => $this->upload('big.png', str_repeat('x', AiVision::MAX_IMAGE_BYTES + 1))], static::AJAX)
            ->assertStatus(422)->assertJson(['code' => 'file_invalid']);
        $this->assertCount(0, $client->messages->calls);
        $this->assertTrue(ByoAiOcr::supports('a.gif', 10));
        $this->assertTrue(ByoAiOcr::supports('a.PDF', AiVision::MAX_IMAGE_BYTES + 1));
        $this->assertFalse(ByoAiOcr::supports('a.png', 0));

        // the key refused: the reason, kept in the send log as failed (never the key)
        $client->messages->throw = new AiProviderException(AiProviderException::AUTH, 'AuthenticationException: invalid x-api-key');
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)->assertJson(['result' => false, 'code' => 'auth', 'message' => strval(exmtrans('byo_ai_feature.errors.auth'))]);
        /** @var AiFeatureRequest $row */
        $row = AiFeatureRequest::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(AiFeatureRequest::FAILED, $row->status);
        $this->assertSame('auth', $row->error_code);
        $this->assertStringNotContainsString($this->key, strval($row->error_message));

        // the package not installed: told as the AI agents tell it
        $client->messages->throw = new AiProviderException(AiProviderException::NOT_INSTALLED);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)->assertJson(['code' => 'not_installed', 'message' => strval(exmtrans('byo_ai_feature.errors.not_installed'))]);

        // busy, too many requests (the errors of the package, as the AI agents read them)
        $client->messages->throw = $this->statusError(529);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => 'unavailable']);
        $client->messages->throw = $this->statusError(429);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => 'rate_limit']);

        // declined by the model, or an answer not of the form asked
        $client->messages->throw = null;
        $client->messages->answers = [
            $this->message('refusal', []),
            $this->message('end_turn', [(object)['type' => 'text', 'text' => 'not json']]),
        ];
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => AiFeatureCall::NOT_READ]);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => AiFeatureCall::NOT_READ]);

        // the daily limit of the data given to AI: nothing more sent today
        $client->messages->answers = [$this->answer([]), $this->answer([])];
        AiGuard::saveLimits(1, 0, 0);
        $calls = count($client->messages->calls);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => AiFeatureCall::DAILY_LIMIT]);
        $this->assertCount($calls, $client->messages->calls);
        AiGuard::saveLimits(0, 0, 0);
    }

    // ---------------------------------------------------------------- the seam: a provider that answers later

    public function testAProviderThatAnswersLaterNeedsNoChangeOfTheFeature(): void
    {
        $provider = new class () implements AiAsyncProvider, AiReadsDocuments {
            /** @var AiRequest[] */
            public array $requests = [];
            /** @var string[] */
            public array $polls = [];
            /** @var array<string, mixed>|null */
            public ?array $answer = null;

            public function name(): string
            {
                return 'later';
            }

            public function readsDocuments(string $model): bool
            {
                return true;
            }

            public function run(AiRequest $request, ?callable $runTool = null): AiResponse
            {
                $this->requests[] = $request;
                return new AiResponse(AiResponse::STATUS_PENDING, ticket: 'ticket-1');
            }

            public function poll(string $ticket): AiResponse
            {
                $this->polls[] = $ticket;
                if (is_null($this->answer)) {
                    return new AiResponse(AiResponse::STATUS_PENDING, ticket: $ticket);
                }
                return new AiResponse(AiResponse::STATUS_OK, text: strval(json_encode($this->answer)), data: $this->answer, model: 'later-model');
            }
        };
        AiProviders::fake($provider);
        $this->model('claude-sonnet-5-5');
        $text = $this->column(ColumnType::TEXT);
        $this->login();

        // taken: processing, with its ticket (no key of Anthropic needed for another provider)
        config(['exment.ai_agent.anthropic.api_key' => null]);
        $requestId = strval($this->post($this->url(), ['file' => $this->upload('a.pdf', '%PDF-1.7 fake')], static::AJAX)
            ->assertOk()->assertJson(['status' => AiFeatureRequest::PROCESSING])->json('request_id'));
        $this->assertCount(1, $provider->requests);
        $this->assertSame('application/pdf', $provider->requests[0]->attachments[0]['media_type']);
        /** @var AiFeatureRequest $row */
        $row = AiFeatureRequest::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame('later', $row->provider);
        $this->assertSame('ticket-1', $row->ticket);

        // asked again while it works
        $this->get($this->url($requestId), static::AJAX)->assertOk()->assertJson(['status' => AiFeatureRequest::PROCESSING]);
        $this->assertSame(['ticket-1'], $provider->polls);

        // answered: the values, as from a provider that answers at once
        $provider->answer = [$text->column_name => 'Later Inc.'];
        $values = (array)$this->get($this->url($requestId), static::AJAX)->assertOk()
            ->assertJson(['status' => AiFeatureRequest::COMPLETED])->json('values');
        $this->assertSame('Later Inc.', $values[$text->column_name]);
        $row->refresh();
        $this->assertNull($row->ticket);
        $this->assertNull($row->output_data);

        // one that waits too long fails
        $provider->answer = null;
        $requestId = strval($this->post($this->url(), ['file' => $this->upload('a.pdf', '%PDF-1.7 fake')], static::AJAX)->json('request_id'));
        Carbon::setTestNow(Carbon::now()->addMinutes(AiFeatureCall::EXPIRES_MINUTES + 1));
        $this->get($this->url($requestId), static::AJAX)->assertOk()
            ->assertJson(['result' => false, 'status' => AiFeatureRequest::FAILED, 'code' => AiFeatureCall::EXPIRED]);
    }

    public function testARequestCutOffFails(): void
    {
        $this->model('claude-sonnet-5-5');
        $this->client([]);
        $this->login();
        $row = new AiFeatureRequest();
        $row->fill([
            'request_id' => 'cut-off-1',
            'feature' => ByoAiOcr::LOG_FEATURE,
            'status' => AiFeatureRequest::PROCESSING,
            'provider' => 'anthropic',
            'target' => $this->table()->table_name,
            'created_user_id' => intval(\Exment::getUserId()),
            'expires_at' => Carbon::now()->addMinutes(5),
        ]);
        $row->save();
        $this->get($this->url('cut-off-1'), static::AJAX)->assertOk()
            ->assertJson(['result' => false, 'status' => AiFeatureRequest::FAILED, 'code' => AiProviderException::API]);
    }

    /**
     * A provider that fails with an error of any kind (not an AiProviderException): failed with the
     * reason "api", the answer of a failure (never "no columns"), and no request left processing.
     */
    public function testAnErrorOfAnyKindOfTheProviderFails(): void
    {
        $provider = new class () implements AiAsyncProvider, AiReadsDocuments {
            public bool $later = false;

            public function name(): string
            {
                return 'broken';
            }

            public function readsDocuments(string $model): bool
            {
                return true;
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

        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)
            ->assertJson(['result' => false, 'code' => AiProviderException::API, 'message' => strval(exmtrans('byo_ai_feature.errors.api'))]);
        /** @var AiFeatureRequest $row */
        $row = AiFeatureRequest::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(AiFeatureRequest::FAILED, $row->status);
        $this->assertSame(AiProviderException::API, $row->error_code);
        $this->assertStringContainsString('RuntimeException', strval($row->error_message));

        // the error when the answer is asked again: failed too
        $provider->later = true;
        $requestId = strval($this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertOk()->assertJson(['status' => AiFeatureRequest::PROCESSING])->json('request_id'));
        $this->get($this->url($requestId), static::AJAX)->assertOk()
            ->assertJson(['result' => false, 'status' => AiFeatureRequest::FAILED, 'code' => AiProviderException::API]);
        $this->assertSame(0, AiFeatureRequest::query()->where('feature', ByoAiOcr::LOG_FEATURE)->where('status', AiFeatureRequest::PROCESSING)->count());
    }

    /**
     * An answer never taken (the browser closed) is not kept past its time: removed at the next
     * request and by exment:schedule (AiFeatureCall::purgeExpired); one still processing fails.
     */
    public function testAnAnswerNeverTakenIsRemovedPastItsTime(): void
    {
        $this->model('claude-sonnet-5-5');
        $text = $this->column(ColumnType::TEXT);
        $this->client([
            $this->answer([$text->column_name => 'ACME Inc.']),
            $this->answer([$text->column_name => 'Other Inc.']),
        ]);
        $this->login();

        // read, never taken: the answer kept (encrypted) until its time
        $requestId = strval($this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertOk()->assertJson(['status' => AiFeatureRequest::COMPLETED])->json('request_id'));
        /** @var AiFeatureRequest $row */
        $row = AiFeatureRequest::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertNotNull($row->output_data);
        $this->assertSame(0, AiFeatureCall::purgeExpired());
        $row->refresh();
        $this->assertNotNull($row->output_data);

        // one still processing (its process stopped)
        $open = new AiFeatureRequest();
        $open->fill([
            'request_id' => 'never-answered-1',
            'feature' => ByoAiOcr::LOG_FEATURE,
            'status' => AiFeatureRequest::PROCESSING,
            'provider' => 'anthropic',
            'ticket' => 'ticket-x',
            'target' => $this->table()->table_name,
            'created_user_id' => intval(\Exment::getUserId()),
            'expires_at' => Carbon::now()->addMinutes(AiFeatureCall::EXPIRES_MINUTES),
        ]);
        $open->save();

        // past its time: removed by the schedule
        Carbon::setTestNow(Carbon::now()->addMinutes(AiFeatureCall::EXPIRES_MINUTES + 1));
        $this->assertGreaterThanOrEqual(2, AiFeatureCall::purgeExpired());
        $row->refresh();
        $this->assertNull($row->output_data);
        $this->assertSame(AiFeatureRequest::COMPLETED, $row->status);
        $open->refresh();
        $this->assertSame(AiFeatureRequest::FAILED, $open->status);
        $this->assertSame(AiFeatureCall::EXPIRED, $open->error_code);
        $this->assertNull($open->ticket);

        // the next request removes the others past their time too
        $second = strval($this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertOk()->json('request_id'));
        /** @var AiFeatureRequest $kept */
        $kept = AiFeatureRequest::query()->where('request_id', $second)->firstOrFail();
        $this->assertNotNull($kept->output_data);
        Carbon::setTestNow(Carbon::now()->addMinutes(AiFeatureCall::EXPIRES_MINUTES + 1));
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX);
        $kept->refresh();
        $this->assertNull($kept->output_data);
    }

    // ---------------------------------------------------------------- the values as the fields take them

    public function testTheValuesAreReadAsTheFieldsTakeThem(): void
    {
        $date = $this->column(ColumnType::DATE);
        $this->assertSame('2027-04-05', ByoAiOcr::normalize($date, '2027年4月5日'));
        $this->assertSame('2027-04-05', ByoAiOcr::normalize($date, '2027/4/5 (月)'));
        $this->assertSame('2027-04-05', ByoAiOcr::normalize($date, '２０２７－０４－０５'));
        $this->assertSame('2027-04-05', ByoAiOcr::normalize($date, '2027-04-05 10:00'));
        $this->assertNull(ByoAiOcr::normalize($date, '2027-02-30'));
        $this->assertNull(ByoAiOcr::normalize($date, 'April 5'));
        // the years of the Japanese eras
        $this->assertSame('2025-11-03', ByoAiOcr::normalize($date, '令和7年11月3日'));
        $this->assertSame('2019-05-01', ByoAiOcr::normalize($date, '令和元年5月1日'));
        $this->assertSame('1989-01-08', ByoAiOcr::normalize($date, '平成元年1月8日'));
        $this->assertSame('2019-04-30', ByoAiOcr::normalize($date, '平成31年4月30日'));
        $this->assertSame('1988-12-31', ByoAiOcr::normalize($date, '昭和 63 年 12 月 31 日'));
        $this->assertSame('2025-11-03', ByoAiOcr::normalize($date, '令和７年１１月３日'));
        // the letters of the eras
        $this->assertSame('2025-11-03', ByoAiOcr::normalize($date, 'R7.11.3'));
        $this->assertSame('2019-04-30', ByoAiOcr::normalize($date, 'H31/4/30'));
        $this->assertSame('1988-12-31', ByoAiOcr::normalize($date, 'S63-12-31'));
        $this->assertSame('1926-12-24', ByoAiOcr::normalize($date, 'T15.12.24'));
        $this->assertSame('1912-07-29', ByoAiOcr::normalize($date, 'M45.7.29'));
        $this->assertSame('2025-11-03', ByoAiOcr::normalize($date, 'Ｒ７．１１．３'));
        // within its era only (the first and the last days)
        $this->assertSame('2019-04-30', ByoAiOcr::normalize($date, 'H31.4.30'));
        $this->assertNull(ByoAiOcr::normalize($date, 'R1.4.1'));
        $this->assertNull(ByoAiOcr::normalize($date, '令和元年4月30日'));
        $this->assertSame('2019-05-01', ByoAiOcr::normalize($date, 'R1.5.1'));
        $this->assertNull(ByoAiOcr::normalize($date, 'H32.1.1'));
        $this->assertNull(ByoAiOcr::normalize($date, '平成32年1月1日'));
        $this->assertSame('1989-01-07', ByoAiOcr::normalize($date, 'S64.1.7'));
        $this->assertNull(ByoAiOcr::normalize($date, 'S64.1.8'));
        $this->assertNull(ByoAiOcr::normalize($date, '昭和64年1月8日'));
        $this->assertNull(ByoAiOcr::normalize($date, '大正15年12月25日'));
        $this->assertNull(ByoAiOcr::normalize($date, 'M45.7.30'));
        // a year without its era is not guessed
        $this->assertNull(ByoAiOcr::normalize($date, '7年11月3日'));
        $this->assertNull(ByoAiOcr::normalize($date, '7.11.3'));

        $datetime = $this->column(ColumnType::DATETIME);
        $this->assertSame('2027-04-05 09:30:00', ByoAiOcr::normalize($datetime, '2027/04/05 9:30'));
        $this->assertSame('2027-04-05 09:30:15', ByoAiOcr::normalize($datetime, '2027-04-05T09:30:15+09:00'));
        $this->assertSame('2027-04-05 15:05:00', ByoAiOcr::normalize($datetime, '2027年4月5日 午後3時5分'));
        $this->assertSame('2027-04-05 15:05:00', ByoAiOcr::normalize($datetime, '2027年4月5日午後3時5分'));
        $this->assertSame('2027-04-05 00:00:00', ByoAiOcr::normalize($datetime, '2027-04-05'));
        $this->assertSame('2025-11-03 10:00:00', ByoAiOcr::normalize($datetime, '令和7年11月3日 10:00'));
        $this->assertSame('2019-05-01 15:30:00', ByoAiOcr::normalize($datetime, '令和元年5月1日午後3時30分'));
        $this->assertSame('2025-11-03 10:00:00', ByoAiOcr::normalize($datetime, 'R7.11.3 10:00'));
        $this->assertNull(ByoAiOcr::normalize($datetime, '7年11月3日 10:00'));
        $this->assertNull(ByoAiOcr::normalize($datetime, 'R1.4.1 10:00'));
        $this->assertNull(ByoAiOcr::normalize($datetime, '2027-04-05 25:00'));

        $time = $this->column(ColumnType::TIME);
        $this->assertSame('09:30:00', ByoAiOcr::normalize($time, '9:30'));
        $this->assertSame('15:05:00', ByoAiOcr::normalize($time, '3:05 PM'));
        $this->assertSame('00:00:00', ByoAiOcr::normalize($time, '12:00 AM'));
        $this->assertSame('10:20:30', ByoAiOcr::normalize($time, '10時20分30秒'));
        $this->assertNull(ByoAiOcr::normalize($time, 'noon'));

        $integer = $this->column(ColumnType::INTEGER);
        $this->assertSame('1234', ByoAiOcr::normalize($integer, '1,234円'));
        $this->assertSame('1200', ByoAiOcr::normalize($integer, '¥1,200'));
        $this->assertNull(ByoAiOcr::normalize($integer, '12.5'));
        $decimal = $this->column(ColumnType::DECIMAL);
        $this->assertSame('1234.50', ByoAiOcr::normalize($decimal, '1,234.50'));
        $this->assertSame('ACME', ByoAiOcr::normalize($this->column(ColumnType::TEXT), 'ACME'));
    }

    public function testAMaskedChoiceIsReadBackAsItsValue(): void
    {
        $column = $this->column(ColumnType::SELECT_VALTEXT);
        $kept = $column->getOption('select_item_valtext');
        $column->setOption('select_item_valtext', "a,Mail taro@example.com\nb,Plain");
        // the text of the choice as it was sent, masked
        $this->assertSame('a', ByoAiOcr::normalize($column, 'Mail ' . AiMasking::MASK));
        $this->assertSame('b', ByoAiOcr::normalize($column, 'Plain'));
        $this->assertSame('a', ByoAiOcr::normalize($column, 'Mail taro@example.com'));
        $this->assertNull(ByoAiOcr::normalize($column, 'Other'));
        // two choices masked the same: left for the person
        $column->setOption('select_item_valtext', "a,Mail taro@example.com\nb,Mail hanako@example.com");
        $this->assertNull(ByoAiOcr::normalize($column, 'Mail ' . AiMasking::MASK));
        // the counts of what is sent are not changed by it
        $this->assertSame(0, AiMasking::takeTotal());
        $column->setOption('select_item_valtext', $kept);
    }

    public function testThePrompt(): void
    {
        $fields = [
            ByoAiOcrPrompt::field('a', 'text', ['A']),
            ByoAiOcrPrompt::field('b', 'select', ['B'], ['X', 'Y']),
        ];
        $this->assertArrayNotHasKey('options', $fields[0]);
        $schema = ByoAiOcrPrompt::schema($fields);
        $this->assertSame(['a', 'b'], $schema['required']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertStringContainsString('"options":["X","Y"]', ByoAiOcrPrompt::text($fields));
        $this->assertSame([], ByoAiOcrPrompt::values(null, ['a']));
        $this->assertSame(
            ['a' => 'x', 'c' => '12'],
            ByoAiOcrPrompt::values(['a' => ' x ', 'b' => '', 'c' => 12, 'd' => 'y'], ['a', 'b', 'c'])
        );
        $this->assertSame(['a' => 'x'], ByoAiOcrPrompt::values(['a' => ['value' => 'x']], ['a']));
    }
}
