<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\Ai\AnthropicProvider;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiService\AiService;
use Exceedone\Exment\Services\AiService\AiServiceFeatures;
use Exceedone\Exment\Services\AiService\AiServiceOcr;
use Exceedone\Exment\Services\AiService\Ocr\OcrByoShape;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;

/**
 * The AI of exments.com, stage 2b (ISS03119): AI-OCR with BYO AI (the AI of the site's own key).
 * Off by default (no model chosen); only the models that read images can be chosen (the capability
 * flag exment.ai_agent.vision_models, and the guard of BYO AI); the vision request of each provider
 * that reads documents (Anthropic: the Messages API through the provider of the AI workers, with a
 * client of the package that answers what the test wrote, as Unit\AiProviderTest); the names of the columns
 * and the choices masked, the name of the file never sent; the same send log; the values fill the
 * form the same way as with the AI of exments.com.
 */
class AiServiceOcrByoTest extends FeatureTestBase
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
            'exment.ai_service' => config('exment.ai_service'),
        ];
        $this->keptGuard = System::ai_guard();
        $this->key = 'sk-ant-test-' . bin2hex(random_bytes(8));
        config([
            'exment.features_locked' => '',
            'exment.ai_enable' => true,
            'exment.ai_agent.provider' => 'anthropic',
            'exment.ai_agent.anthropic.api_key' => $this->key,
            'exment.ai_agent.anthropic.base_url' => null,
            'exment.ai_service.key' => null,
        ]);
        System::ai_guard([]);
        AiGuard::reset();
        AiMasking::reset();
        AiProviders::reset();
        $this->features(false, true);
    }

    protected function tearDown(): void
    {
        System::ai_ocr_byo_model('');
        System::ai_service_ocr(null);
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

    protected function model(string $model): void
    {
        System::ai_ocr_byo_model($model);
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

    protected function table(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS);
    }

    protected function column(string $type): CustomColumn
    {
        foreach (AiServiceOcr::columns($this->table()) as $column) {
            if ($column->column_type === $type) {
                return $column;
            }
        }
        $this->fail("no column $type read by the AI-OCR");
    }

    protected function url(string $path = ''): string
    {
        return admin_urls('data', $this->table()->table_name, 'ai_ocr') . ($path !== '' ? '/' . $path : '');
    }

    protected function upload(string $name = 'invoice-of-Hanako-Yamada.png', string $contents = "\x89PNG\r\n\x1a\nfake image"): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }

    /**
     * An answer of the Messages API as the package gives it (the properties read), as in the tests of
     * the AI workers (Unit\AiProviderTest).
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
     * The client of the package for the provider of BYO AI (AiProviders::fake(new AnthropicProvider($client))),
     * as in the tests of the AI workers: messages->create answers in their order, or throws.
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

    public function testOffUntilAModelThatReadsImagesIsChosen(): void
    {
        $client = $this->client([]);
        // the AI workers on, no model: no AI-OCR
        $this->assertSame('', AiServiceFeatures::byoOcrModel());
        $this->assertNull(AiServiceFeatures::via(AiServiceFeatures::OCR));
        $this->assertFalse(AiServiceOcr::available($this->table()));
        $this->login();
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertNotFound();
        $this->get(admin_urls('data', $this->table()->table_name, 'create'))->assertOk()->assertDontSee('data-ai-ocr-url', false);

        // a model chosen: the button
        $this->model('claude-sonnet-5-5');
        $this->assertSame(AiServiceFeatures::BYO, AiServiceFeatures::via(AiServiceFeatures::OCR));
        $this->assertTrue(AiServiceOcr::available($this->table()));
        $this->get(admin_urls('data', $this->table()->table_name, 'create'))->assertOk()->assertSee('data-ai-ocr-url', false);

        // a site exments.com calls back (needs poll): only for the AI of exments.com, not BYO AI
        System::ai_service_site_callback(AiService::CALLBACK_PUSH);
        System::clearCache();
        $this->assertTrue(AiServiceOcr::available($this->table()));
        System::ai_service_site_callback(null);
        System::clearCache();

        // the AI workers off: none
        $this->features(false, false);
        $this->assertNull(AiServiceFeatures::via(AiServiceFeatures::OCR));
        $this->features(false, true);

        // no key: none
        config(['exment.ai_agent.anthropic.api_key' => null]);
        $this->assertNull(AiServiceFeatures::via(AiServiceFeatures::OCR));
        config(['exment.ai_agent.anthropic.api_key' => $this->key]);

        // the site stopped by the guard: none
        AiGuard::stopAll($this->login(), 'test');
        $this->assertNull(AiServiceFeatures::via(AiServiceFeatures::OCR));
        AiGuard::resumeAll($this->login());
        $this->assertSame(AiServiceFeatures::BYO, AiServiceFeatures::via(AiServiceFeatures::OCR));

        // exments.com chosen and its connection on: exments.com is used
        AiServiceFeatures::save(AiServiceFeatures::OCR, AiServiceFeatures::SERVICE);
        $this->features(true, true);
        $this->assertSame(AiServiceFeatures::SERVICE, AiServiceFeatures::via(AiServiceFeatures::OCR));
        // chosen but its connection off: nothing (not BYO AI behind the back of the administrator)
        $this->features(false, true);
        $this->assertNull(AiServiceFeatures::via(AiServiceFeatures::OCR));
        $this->assertCount(0, $client->messages->calls);
    }

    public function testOnlyTheModelsThatReadImagesCanBeChosen(): void
    {
        // the capability flag
        $this->assertTrue(AiVision::canRead('anthropic', 'claude-opus-5-5'));
        $this->assertFalse(AiVision::canRead('anthropic', 'claude-not-a-model'));
        $this->assertFalse(AiVision::canRead('openai', 'claude-opus-5-5'));
        $this->assertContains('claude-haiku-5-5', AiVision::selectableModels());

        // not a model that reads images: not kept
        AiServiceFeatures::saveByoOcrModel('claude-not-a-model');
        System::clearCache();
        $this->assertSame('', AiServiceFeatures::byoOcrModel());

        // a model taken out of the capability flag: not used any more
        $this->model('claude-sonnet-5-5');
        config(['exment.ai_agent.vision_models' => ['claude-opus-5-5']]);
        $this->assertSame(['claude-opus-5-5'], AiVision::selectableModels());
        $this->assertNull(AiServiceFeatures::via(AiServiceFeatures::OCR));

        // the guard of BYO AI: only the models allowed
        config(['exment.ai_agent.vision_models' => ['claude-opus-5-5', 'claude-sonnet-5-5']]);
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, ['anthropic'], ['claude-opus-5-5']);
        $this->assertSame(['claude-opus-5-5'], AiVision::selectableModels());
        $this->assertNull(AiServiceFeatures::via(AiServiceFeatures::OCR));
        // the provider not allowed: none
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, [], ['claude-opus-5-5']);
        $this->assertCount(0, AiVision::selectableModels());
        // a provider that does not read documents: none
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, false, [], []);
        config(['exment.ai_agent.provider' => 'other']);
        $this->assertCount(0, AiVision::selectableModels());
        config(['exment.ai_agent.provider' => 'anthropic']);

        // the page of the guard: the models that read images only, saved
        $this->login();
        $this->get(admin_url('ai_guard'))->assertOk()
            ->assertSee('ai_ocr_byo_model', false)
            ->assertSee('claude-sonnet-5-5', false)
            ->assertSee(strval(exmtrans('ai_guard.ocr.sent_header')), false);
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_ocr_byo_model' => 'claude-sonnet-5-5'])->assertRedirect();
        System::clearCache();
        $this->assertSame('claude-sonnet-5-5', AiServiceFeatures::byoOcrModel());
        $this->post(admin_url('ai_guard'), ['clients_unknown' => AiGuard::UNKNOWN_REFUSE, 'ai_ocr_byo_model' => 'claude-not-a-model'])->assertRedirect();
        System::clearCache();
        $this->assertSame('', AiServiceFeatures::byoOcrModel());
    }

    // ---------------------------------------------------------------- the vision request (Anthropic)

    public function testAnImageIsReadByTheMessagesApiAndFillsTheForm(): void
    {
        $this->model('claude-sonnet-5-5');
        $text = $this->column(ColumnType::TEXT);
        $valtext = $this->column(ColumnType::SELECT_VALTEXT);
        $date = $this->column(ColumnType::DATE);
        $client = $this->client([$this->answer([
            $text->column_name => 'ACME Inc.',
            $valtext->column_name => 'BAR',
            $date->column_name => '令和9年4月5日',
        ])]);
        $contents = "\x89PNG\r\n\x1a\nfake image";

        $this->login();
        $response = $this->post($this->url(), ['file' => $this->upload('invoice-of-Hanako-Yamada.png', $contents)], static::AJAX);
        // read at once
        $response->assertOk()->assertJson(['result' => true, 'status' => AiServiceRequest::COMPLETED]);
        $requestId = strval($response->json('request_id'));

        // one call of the package, as the AI workers make it: the model, the image then the text, the form of the answer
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

        // the send log: via byo, the table, the size, the usage; the values kept until taken
        /** @var AiServiceRequest $row */
        $row = AiServiceRequest::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame(AiServiceRequest::VIA_BYO, $row->via);
        $this->assertSame(AiServiceOcr::ACTION_TYPE, $row->action_type);
        $this->assertSame($this->table()->table_name, $row->target);
        $this->assertGreaterThan(strlen($contents), intval($row->bytes_sent));
        $this->assertSame('claude-sonnet-5-5', $row->usageArray()['model'] ?? null);
        $this->assertSame(1500, $row->usageArray()['input_tokens'] ?? null);
        $this->assertNull($row->creditsUsed());

        // the form takes the values as with exments.com (a choice from its text, a date of an era), once
        $values = (array)$this->get($this->url($requestId), static::AJAX)->assertOk()
            ->assertJson(['status' => AiServiceRequest::COMPLETED])->json('values');
        $this->assertSame('ACME Inc.', $values[$text->column_name]);
        $this->assertSame('bar', $values[$valtext->column_name]);
        $this->assertSame('2027-04-05', $values[$date->column_name]);
        $row->refresh();
        $this->assertNull($row->output_data);
        $this->assertCount(1, $client->messages->calls);

        // listed on the page of the guard (never the data)
        $this->get(admin_url('ai_guard'))->assertOk()
            ->assertSee('data-ai-service-sent', false)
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

        $row = AiServiceOcr::submit($table, 'fake image', 'scan.jpg');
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

        // a file BYO AI does not read (tif), or too large: nothing sent
        $this->post($this->url(), ['file' => $this->upload('a.tif', 'II*')], static::AJAX)
            ->assertStatus(422)->assertJson(['result' => false, 'code' => 'file_invalid']);
        $this->post($this->url(), ['file' => $this->upload('big.png', str_repeat('x', AiVision::MAX_IMAGE_BYTES + 1))], static::AJAX)
            ->assertStatus(422)->assertJson(['code' => 'file_invalid']);
        $this->assertCount(0, $client->messages->calls);
        $this->assertTrue(AiServiceOcr::supports('a.gif', 10, AiServiceFeatures::BYO));
        $this->assertTrue(AiServiceOcr::supports('a.pdf', AiVision::MAX_IMAGE_BYTES + 1, AiServiceFeatures::BYO));

        // the key refused: the reason, kept in the send log as failed (never the key)
        $client->messages->throw = new AiProviderException(AiProviderException::AUTH, 'AuthenticationException: invalid x-api-key');
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)->assertJson(['result' => false, 'code' => 'byo_auth', 'message' => strval(exmtrans('ai_service.ocr.byo_errors.auth'))]);
        /** @var AiServiceRequest $row */
        $row = AiServiceRequest::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(AiServiceRequest::FAILED, $row->status);
        $this->assertSame('byo_auth', $row->error_code);
        $this->assertSame(AiServiceRequest::VIA_BYO, $row->via);
        $this->assertStringNotContainsString($this->key, strval($row->error_message));

        // the package not installed: told as the AI workers tell it
        $client->messages->throw = new AiProviderException(AiProviderException::NOT_INSTALLED);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)->assertJson(['code' => 'byo_not_installed', 'message' => strval(exmtrans('ai_service.ocr.byo_errors.not_installed'))]);

        // busy, too many requests (the errors of the package, as the AI workers read them)
        $client->messages->throw = $this->statusError(529);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => 'byo_unavailable']);
        $client->messages->throw = $this->statusError(429);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => 'byo_rate_limit']);

        // declined by the model, or an answer not of the form asked
        $client->messages->throw = null;
        $client->messages->answers = [
            $this->message('refusal', []),
            $this->message('end_turn', [(object)['type' => 'text', 'text' => 'not json']]),
        ];
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => 'byo_api']);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => 'byo_api']);

        // the daily limit of the data given to AI: nothing more sent today
        $client->messages->answers = [$this->answer([]), $this->answer([])];
        AiGuard::saveLimits(1, 0, 0);
        $calls = count($client->messages->calls);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => 'byo_daily_limit']);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => 'byo_daily_limit']);
        $this->assertCount($calls, $client->messages->calls);
    }

    public function testTheShapeOfTheAnswer(): void
    {
        $fields = [
            ['column_name' => 'a', 'value_type' => 'text', 'keywords' => ['A'], 'default_value' => null],
            ['column_name' => 'b', 'value_type' => 'select', 'keywords' => ['B'], 'default_value' => null, 'options' => ['X', 'Y']],
        ];
        $schema = OcrByoShape::schema($fields);
        $this->assertSame(['a', 'b'], $schema['required']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertStringContainsString('"options":["X","Y"]', OcrByoShape::text($fields));
        $this->assertSame(
            ['a' => ['value' => 'x', 'value_type' => 'text'], 'b' => ['value' => null, 'value_type' => 'select']],
            OcrByoShape::output(['a' => 'x', 'b' => null, 'c' => 'not asked'], $fields)
        );
    }
}
