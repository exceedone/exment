<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AnthropicProvider;
use Exceedone\Exment\Services\AiFeatures\ByoAiChat;
use Exceedone\Exment\Services\AiFeatures\AiFeatureAccess;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcr;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcrConsent;
use Exceedone\Exment\Services\AiFeatures\AiRecords;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\UploadedFile;

/**
 * The security of BYO AI for the features of AI (ISS03119):
 *
 * - the data: the columns "Not given to AI" and the tables "Hidden from AI" never go to AI-OCR; the
 *   texts (emails, phone numbers, personal numbers, card numbers) are masked in AI-OCR and the
 *   chatbot (on by default); an image cannot be masked: the person agrees once, before anything is sent
 * - the administrators: the providers and models allowed by the guard, and who may use each feature
 *   (Feature management: all users, or role groups; none chosen: the system administrators)
 * - the records: who, when, which feature, the model, the tokens and the cost, with filters and as
 *   CSV; never what was sent or answered
 */
class ByoAiSecurityTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    /** @var mixed */
    protected $keptGuard;

    /** @var mixed */
    protected $keptMasking;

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
        $this->keptMasking = System::ai_masking();
        config([
            'exment.features_locked' => '',
            'exment.ai_enable' => true,
            'exment.ai_agent.provider' => 'anthropic',
            'exment.ai_agent.anthropic.api_key' => 'sk-ant-test-' . bin2hex(random_bytes(8)),
            'exment.ai_agent.anthropic.base_url' => null,
            'exment.ai_agent.fallbacks' => '',
        ]);
        System::ai_guard([]);
        System::ai_masking([]);
        AiGuard::reset();
        AiMasking::reset();
        AiProviders::reset();
        AiRecords::reset();
        $this->features(null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        System::byo_ai_ocr_model('');
        System::byo_ai_chat_model('');
        System::ai_guard($this->keptGuard ?? []);
        System::ai_masking($this->keptMasking ?? []);
        AiGuard::reset();
        config($this->kept);
        System::features([]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        AiMasking::reset();
        AiProviders::reset();
        AiRecords::reset();
        parent::tearDown();
    }

    /**
     * AI-OCR, the chatbot and the AI agents on (the chatbot and AI-OCR for the role groups given:
     * null all users, [] the system administrators only).
     *
     * @param array<int, int>|null $groups
     */
    protected function features(?array $groups): void
    {
        System::features([
            Features::BYO_AI_OCR => ['enabled' => true, 'role_groups' => $groups],
            Features::BYO_AI_CHAT => ['enabled' => true, 'role_groups' => $groups],
            Features::AI_AGENT => ['enabled' => true, 'role_groups' => null],
        ]);
        System::byo_ai_ocr_model('claude-sonnet-5-5');
        System::byo_ai_chat_model('claude-sonnet-5-5');
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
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

    protected function ocrUrl(string $path = ''): string
    {
        return admin_urls('data', $this->table()->table_name, 'byo_ai_ocr') . ($path !== '' ? '/' . $path : '');
    }

    protected function upload(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('a.png', "\x89PNG\r\n\x1a\nfake image");
    }

    /**
     * The client of the package for the provider of BYO AI: messages->create answers the text given
     * (a JSON object for AI-OCR), every time.
     */
    protected function client(string $text = '{}'): mixed
    {
        $messages = new class ($text) {
            /** @var array<int, array<int|string, mixed>> */
            public array $calls = [];

            public function __construct(public string $text)
            {
            }

            public function create(mixed ...$params): object
            {
                $this->calls[] = $params;
                return (object)[
                    'id' => 'msg_test_' . bin2hex(random_bytes(4)),
                    'model' => strval($params['model'] ?? 'claude-sonnet-5-5'),
                    'stopReason' => 'end_turn',
                    'stopDetails' => null,
                    'content' => [(object)['type' => 'text', 'text' => $this->text]],
                    'usage' => (object)['inputTokens' => 1200, 'outputTokens' => 30, 'cacheReadInputTokens' => 0, 'cacheCreationInputTokens' => 0],
                ];
            }
        };
        $client = (object)['messages' => $messages];
        AiProviders::fake(new AnthropicProvider($client));
        return $client;
    }

    protected function column(string $type): CustomColumn
    {
        foreach ($this->table()->custom_columns_cache as $column) {
            if ($column->column_type === $type) {
                return $column;
            }
        }
        $this->fail("no column $type");
    }

    /**
     * A personal number (12 digits) whose check digit is right.
     */
    protected function myNumber(): string
    {
        for ($i = 0; $i <= 9; $i++) {
            $digits = '12345678901' . $i;
            if (AiMasking::myNumberCheck($digits)) {
                return $digits;
            }
        }
        $this->fail('no check digit');
    }

    // ---------------------------------------------------------------- (b) the data

    public function testAiOcrAsksOnceBeforeAnImageIsSent(): void
    {
        $client = $this->client();
        $user = $this->login();
        ByoAiOcrConsent::withdraw($user);
        $this->assertFalse(ByoAiOcrConsent::given($user));

        // the form asks first (the text on the button)
        $this->get(admin_urls('data', $this->table()->table_name, 'create'))->assertOk()
            ->assertSee('data-byo-ai-ocr-consent="' . esc_html(ByoAiOcrConsent::text()) . '"', false);

        // not agreed: nothing sent
        $before = AiFeatureRequest::query()->count();
        $this->post($this->ocrUrl(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(428)->assertJson(['result' => false, 'code' => 'consent_required']);
        $this->assertCount(0, $client->messages->calls);
        $this->assertSame($before, AiFeatureRequest::query()->count());

        // agreed with a file that is not read: nothing sent, and the consent is not kept
        $bad = UploadedFile::fake()->createWithContent('a.txt', 'not an image');
        $this->post($this->ocrUrl(), ['file' => $bad, 'consent' => '1'], static::AJAX)
            ->assertStatus(422)->assertJson(['result' => false, 'code' => 'file_invalid']);
        $this->post($this->ocrUrl(), ['consent' => '1'], static::AJAX)
            ->assertStatus(422)->assertJson(['result' => false, 'code' => 'file_invalid']);
        $this->assertCount(0, $client->messages->calls);
        System::clearRequestSession();
        $this->assertFalse(ByoAiOcrConsent::given($user));
        $this->post($this->ocrUrl(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(428)->assertJson(['result' => false, 'code' => 'consent_required']);

        // agreed: sent, and kept for the person
        $this->post($this->ocrUrl(), ['file' => $this->upload(), 'consent' => '1'], static::AJAX)->assertOk();
        $this->assertCount(1, $client->messages->calls);
        System::clearRequestSession();
        $this->assertTrue(ByoAiOcrConsent::given($user));
        $saved = ByoAiOcrConsent::saved($user);
        $this->assertSame('anthropic', $saved['provider'] ?? null);

        // not asked again
        $this->post($this->ocrUrl(), ['file' => $this->upload()], static::AJAX)->assertOk();
        $this->assertCount(2, $client->messages->calls);
        $this->get(admin_urls('data', $this->table()->table_name, 'create'))->assertOk()
            ->assertSee('data-byo-ai-ocr-consent=""', false);

        // another person is asked
        $other = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertFalse(ByoAiOcrConsent::given($other));
    }

    public function testAiOcrAsksAgainWhenTheAiIsAnotherOne(): void
    {
        $client = $this->client();
        $user = $this->login();
        ByoAiOcrConsent::withdraw($user);
        $this->post($this->ocrUrl(), ['file' => $this->upload(), 'consent' => '1'], static::AJAX)->assertOk();
        System::clearRequestSession();
        $this->assertTrue(ByoAiOcrConsent::given($user));
        $saved = ByoAiOcrConsent::saved($user);
        $this->assertSame('anthropic', $saved['provider'] ?? null);
        $this->assertSame('api.anthropic.com', $saved['host'] ?? null);

        // the same provider at another address (as a gateway): asked again, nothing sent before
        config(['exment.ai_agent.anthropic.base_url' => 'https://ai-gateway.example.com/anthropic']);
        $this->assertSame(['provider' => 'anthropic', 'host' => 'ai-gateway.example.com'], ByoAiOcrConsent::destination());
        $this->assertFalse(ByoAiOcrConsent::given($user));
        $this->get(admin_urls('data', $this->table()->table_name, 'create'))->assertOk()
            ->assertSee('data-byo-ai-ocr-consent="' . esc_html(ByoAiOcrConsent::text()) . '"', false);
        $this->post($this->ocrUrl(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(428)->assertJson(['result' => false, 'code' => 'consent_required']);
        $this->assertCount(1, $client->messages->calls);
        // agreed for it: not asked again there
        $this->post($this->ocrUrl(), ['file' => $this->upload(), 'consent' => '1'], static::AJAX)->assertOk();
        $this->assertCount(2, $client->messages->calls);
        System::clearRequestSession();
        $this->assertTrue(ByoAiOcrConsent::given($user));
        $this->assertSame('ai-gateway.example.com', ByoAiOcrConsent::saved($user)['host'] ?? null);
        // another path of the same host is the same AI
        config(['exment.ai_agent.anthropic.base_url' => 'https://AI-Gateway.example.com/v2']);
        $this->assertTrue(ByoAiOcrConsent::given($user));

        // back at the first address: that consent was replaced, asked again
        config(['exment.ai_agent.anthropic.base_url' => null]);
        $this->assertFalse(ByoAiOcrConsent::given($user));

        // another provider: asked again
        ByoAiOcrConsent::give($user);
        $this->assertTrue(ByoAiOcrConsent::given($user));
        AiProviders::fake(new \Exceedone\Exment\Services\Ai\FakeAiProvider());
        $this->assertSame('fake', ByoAiOcrConsent::destination()['provider']);
        $this->assertFalse(ByoAiOcrConsent::given($user));

        // a consent kept without its host (before this was kept): asked again
        $this->client();
        $user->setSettingValue(ByoAiOcrConsent::SETTING_KEY, ['at' => '2026-12-01 10:00:00', 'provider' => 'anthropic']);
        $this->assertFalse(ByoAiOcrConsent::given($user));
    }

    public function testTheColumnsNotGivenToAiAndTheTablesHiddenFromAiAreNeverRead(): void
    {
        $client = $this->client();
        $user = $this->login();
        ByoAiOcrConsent::give($user);
        $text = $this->column(ColumnType::TEXT);
        $email = $this->column(ColumnType::EMAIL);
        $this->assertContains(strval($text->column_name), array_map(fn ($c) => strval($c->column_name), ByoAiOcr::columns($this->table())));

        // "Not given to AI": not asked of the AI, not taken from its answer
        $text->setOption(AiDataFilter::COLUMN_OPTION, '1');
        $text->save();
        System::clearCache();
        System::clearRequestSession();
        $names = array_map(fn ($c) => strval($c->column_name), ByoAiOcr::columns($this->table()));
        $this->assertNotContains(strval($text->column_name), $names);
        $this->assertContains(strval($email->column_name), $names);
        $this->post($this->ocrUrl(), ['file' => $this->upload()], static::AJAX)->assertOk();
        $params = $client->messages->calls[0];
        $this->assertArrayNotHasKey(strval($text->column_name), $params['outputConfig']['format']['schema']['properties']);
        $this->assertStringNotContainsString('"name":"' . $text->column_name . '"', strval(json_encode($params, JSON_UNESCAPED_UNICODE)));

        // "Hidden from AI": no button, its URL not found, nothing sent
        $table = $this->table();
        $table->setOption(AiDataFilter::TABLE_OPTION, '1');
        $table->save();
        System::clearCache();
        System::clearRequestSession();
        $this->assertFalse(ByoAiOcr::available($this->table()));
        $this->post($this->ocrUrl(), ['file' => $this->upload()], static::AJAX)->assertNotFound();
        $this->assertCount(1, $client->messages->calls);
    }

    public function testPersonalValuesAreMaskedInTheChatbotAndAiOcr(): void
    {
        $myNumber = $this->myNumber();
        $secrets = ['hanako@example.com', '03-1234-5678', '090-1234-5678', $myNumber, '4111 1111 1111 1111'];
        // on by default
        $this->assertTrue(AiMasking::enabled());
        foreach ($secrets as $secret) {
            $this->assertSame(AiMasking::MASK, AiMasking::mask($secret), $secret);
        }
        // not a card (the Luhn check), not a personal number (the check digit), a date: as they are
        $this->assertSame('4111 1111 1111 1112', AiMasking::mask('4111 1111 1111 1112'));
        $this->assertSame('2027-04-05', AiMasking::mask('2027-04-05'));

        // the chatbot: the question and the turns before it
        $client = $this->client('ok');
        $this->login();
        $question = 'Call ' . implode(' / ', $secrets);
        $this->post(admin_url('byo_ai_chat'), ['question' => $question, 'history' => [['question' => 'mail hanako@example.com', 'answer' => 'card 4111 1111 1111 1111']]], static::AJAX)->assertOk();
        $sent = strval(json_encode($client->messages->calls[0], JSON_UNESCAPED_UNICODE));
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $sent, $secret);
        }
        /** @var AiFeatureRequest $row */
        $row = AiFeatureRequest::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(count($secrets) + 2, $row->masked);

        // AI-OCR: the names of the columns
        $user = $this->login();
        ByoAiOcrConsent::give($user);
        $text = $this->column(ColumnType::TEXT);
        $text->column_view_name = 'Contact 090-1234-5678';
        $text->save();
        System::clearCache();
        System::clearRequestSession();
        $this->client();
        $this->assertStringNotContainsString('090-1234-5678', strval(json_encode(ByoAiOcr::fields($this->table()), JSON_UNESCAPED_UNICODE)));

        // the masking turned off by an administrator: as it is (an option)
        AiMasking::save(false, [], []);
        $client = $this->client('ok');
        $this->post(admin_url('byo_ai_chat'), ['question' => 'mail hanako@example.com'], static::AJAX)->assertOk();
        $this->assertStringContainsString('hanako@example.com', strval(json_encode($client->messages->calls[0])));
    }

    public function testTheConversationsOfTheChatbotAreClearedOnTheLoginPage(): void
    {
        // the chatbot keeps the conversation in the tab (sessionStorage) for one user; the login
        // page (after a logout, or when the session is over) removes it from the tab
        \Auth::guard('admin')->logout();
        $html = strval($this->get(admin_url('auth/login'))->assertOk()->getContent());
        $this->assertStringContainsString("key.indexOf('exment_byo_ai_chat') === 0", $html);
        $this->assertStringContainsString('sessionStorage.removeItem(key)', $html);
    }

    // ---------------------------------------------------------------- (c) the administrators

    public function testTheProvidersAndModelsAllowedByTheGuardApply(): void
    {
        $this->client();
        $this->login();
        $this->assertTrue(ByoAiOcr::enabled());
        $this->assertTrue(ByoAiChat::enabled());

        // the model not allowed: neither
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, ['anthropic'], ['claude-opus-5-5']);
        $this->assertFalse(ByoAiOcr::enabled());
        $this->assertFalse(ByoAiChat::enabled());
        $this->post(admin_url('byo_ai_chat'), ['question' => 'hi'], static::AJAX)->assertNotFound();
        $this->post($this->ocrUrl(), ['file' => $this->upload(), 'consent' => '1'], static::AJAX)->assertNotFound();

        // the model allowed, the provider not: neither
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, [], ['claude-sonnet-5-5']);
        $this->assertFalse(ByoAiOcr::enabled());
        $this->assertFalse(ByoAiChat::enabled());

        // both allowed
        AiGuard::saveAllowed(false, [], AiGuard::UNKNOWN_REFUSE, true, ['anthropic'], ['claude-sonnet-5-5']);
        $this->assertTrue(ByoAiOcr::enabled());
        $this->assertTrue(ByoAiChat::enabled());

        // the site stopped: neither
        AiGuard::stopAll($this->login(), 'test');
        $this->assertFalse(ByoAiOcr::enabled());
        $this->assertFalse(ByoAiChat::enabled());
    }

    public function testWhoMayUseEachFeature(): void
    {
        $this->client('ok');
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);

        // off by default (every feature that gives data to an AI)
        foreach ([Features::BYO_AI_OCR, Features::BYO_AI_CHAT, Features::AI_AGENT, Features::MCP] as $key) {
            $this->assertFalse(Features::definitions()[$key]['default'], $key);
        }

        // turned on: all the users of the site
        $this->assertTrue(Features::allowed(Features::BYO_AI_CHAT, $user1));
        $this->assertSame(AiFeatureAccess::ALL, AiFeatureAccess::of(Features::BYO_AI_CHAT)['who']);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_url('byo_ai_chat'))->assertOk();

        // no role group chosen: the system administrators only
        $this->features([]);
        $this->assertFalse(Features::allowed(Features::BYO_AI_CHAT, $user1));
        $this->assertFalse(Features::allowed(Features::BYO_AI_OCR, $user1));
        $this->assertTrue(Features::allowed(Features::BYO_AI_CHAT, $admin));
        $this->assertSame(AiFeatureAccess::ADMINS, AiFeatureAccess::of(Features::BYO_AI_OCR)['who']);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $before = AiFeatureRequest::query()->count();
        // asked as ajax: the page of a refusal ends the process
        $this->assertContains($this->get(admin_url('byo_ai_chat'), static::AJAX)->status(), [403, 404]);
        $this->assertContains($this->post(admin_url('byo_ai_chat'), ['question' => 'hi'], static::AJAX)->status(), [403, 404]);
        $this->assertContains($this->post($this->ocrUrl(), ['file' => $this->upload(), 'consent' => '1'], static::AJAX)->status(), [403, 404]);
        $this->assertSame($before, AiFeatureRequest::query()->count());
        $this->assertFalse(ByoAiOcrConsent::given(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1)));

        // the role groups of the person: allowed
        $groups = Features::roleGroupIds($user1);
        $this->assertNotEmpty($groups);
        $this->features($groups);
        $this->assertTrue(Features::allowed(Features::BYO_AI_CHAT, $user1));
        $state = AiFeatureAccess::of(Features::BYO_AI_CHAT);
        $this->assertSame(AiFeatureAccess::GROUPS, $state['who']);
        $this->assertNotEmpty($state['groups']);

        // the page of the guard says who
        $this->login();
        $this->get(admin_url('ai_guard'))->assertOk()
            ->assertSee('data-ai-feature-access', false)
            ->assertSee('data-ai-feature-access-key="' . Features::BYO_AI_OCR . '"', false)
            ->assertSee('data-ai-feature-access-key="' . Features::MCP . '"', false)
            ->assertSee(esc_html($state['groups'][0]), false)
            ->assertSee('data-ai-records-link', false);
    }

    // ---------------------------------------------------------------- (d) the records

    /**
     * @param array<string, mixed> $values
     */
    protected function request(array $values): AiFeatureRequest
    {
        $row = new AiFeatureRequest();
        $row->fill(array_merge([
            'request_id' => (string)\Illuminate\Support\Str::uuid(),
            'feature' => ByoAiOcr::LOG_FEATURE,
            'status' => AiFeatureRequest::COMPLETED,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-5-5',
        ], $values));
        $row->save();
        return $row;
    }

    public function testTheRecordsWithFiltersAndCsvNeverTheData(): void
    {
        $admin = $this->login();
        $adminId = intval($admin->base_user_id);
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $user1Id = intval($user1->base_user_id);

        Carbon::setTestNow(Carbon::create(2027, 4, 10, 9, 0, 0));
        $ocr = $this->request([
            'target' => $this->table()->table_name,
            'bytes_sent' => 2048,
            'masked' => 2,
            'created_user_id' => $adminId,
            'usage' => strval(json_encode(['model' => 'claude-sonnet-5-5', 'input_tokens' => 1500, 'output_tokens' => 60, 'cost' => 0.0123])),
        ]);
        $ocr->setOutput(['secret_value' => 'ACME confidential']);
        $ocr->save();
        Carbon::setTestNow(Carbon::create(2027, 4, 11, 9, 0, 0));
        $this->request([
            'feature' => ByoAiChat::LOG_FEATURE,
            'status' => AiFeatureRequest::FAILED,
            'error_code' => 'rate_limit',
            'model' => 'claude-haiku-5-5',
            'created_user_id' => $user1Id,
        ]);
        Carbon::setTestNow(Carbon::create(2027, 4, 12, 9, 0, 0));
        AiAgentRun::query()->create([
            'source' => AiAgentRun::SOURCE_WORKFLOW,
            'status' => AiAgentRun::DONE,
            'table_name' => $this->table()->table_name,
            'requested_user_id' => $adminId,
            'provider' => 'anthropic',
            'model' => 'claude-opus-5-5',
            'input_tokens' => 3000,
            'cache_read_tokens' => 500,
            'output_tokens' => 200,
            'cost' => 0.5,
            'sent_bytes' => 4096,
            'masked' => 'email:2,phone:1',
            'instruction' => 'Summarize the secret plan',
        ]);
        // out of the days asked
        Carbon::setTestNow(Carbon::create(2027, 2, 1, 9, 0, 0));
        $this->request(['model' => 'claude-old-model', 'created_user_id' => $adminId]);
        Carbon::setTestNow(Carbon::create(2027, 4, 15, 9, 0, 0));

        // the lines: the newest first; the tokens, the cost, the size, how many masked
        $all = AiRecords::find(AiRecords::filters(['from' => '2027-04-01', 'to' => '2027-04-30']), 10);
        $this->assertSame(3, $all['total']);
        $this->assertSame([AiRecords::AGENT, ByoAiChat::LOG_FEATURE, ByoAiOcr::LOG_FEATURE], array_column($all['rows'], 'feature'));
        $this->assertSame(3500, $all['rows'][0]['input_tokens']);
        $this->assertSame(3, $all['rows'][0]['masked']);
        $this->assertSame(1500, $all['rows'][2]['input_tokens']);
        $this->assertEqualsWithDelta(0.0123, $all['rows'][2]['cost'], 0.00001);
        $this->assertSame(AiFeatureRequest::FAILED, $all['rows'][1]['status']);

        // the filters: the feature, the person, the state, the days
        $this->assertSame(1, AiRecords::find(AiRecords::filters(['from' => '2027-04-01', 'to' => '2027-04-30', 'feature' => AiRecords::AGENT]), 10)['total']);
        $this->assertSame(1, AiRecords::find(AiRecords::filters(['from' => '2027-04-01', 'to' => '2027-04-30', 'user' => $user1Id]), 10)['total']);
        $this->assertSame(2, AiRecords::find(AiRecords::filters(['from' => '2027-04-01', 'to' => '2027-04-30', 'status' => AiFeatureRequest::COMPLETED]), 10)['total']);
        $this->assertSame(1, AiRecords::find(AiRecords::filters(['from' => '2027-02-01', 'to' => '2027-02-01']), 10)['total']);
        // the last 30 days by default
        $this->assertSame(3, AiRecords::find(AiRecords::filters([]), 10)['total']);
        // pages
        $page = AiRecords::find(AiRecords::filters([]), 1, 1);
        $this->assertSame(ByoAiChat::LOG_FEATURE, $page['rows'][0]['feature']);

        // the page: for the system administrators (and Audit), never the data
        $html = strval($this->get(admin_url('ai_usage/records') . '?from=2027-04-01&to=2027-04-30')->assertOk()->getContent());
        $this->assertStringContainsString('data-ai-records', $html);
        // the CSV is downloaded, not opened by pjax
        $this->assertSame(1, preg_match('/<a [^>]*data-ai-records-csv[^>]*>/', $html, $link));
        $tag = strval($link[0] ?? '');
        $this->assertStringContainsString('data-nopjax', $tag);
        $this->assertStringContainsString(' download', $tag);
        $this->assertStringContainsString('records.csv', $tag);
        $this->assertStringContainsString('claude-opus-5-5', $html);
        $this->assertStringContainsString('claude-haiku-5-5', $html);
        $this->assertStringContainsString('rate_limit', $html);
        $this->assertStringNotContainsString('claude-old-model', $html);
        $this->assertStringNotContainsString('ACME', $html);
        $this->assertStringNotContainsString('secret plan', $html);
        $html = strval($this->get(admin_url('ai_usage/records') . '?from=2027-04-01&to=2027-04-30&feature=chat')->assertOk()->getContent());
        $this->assertStringContainsString('claude-haiku-5-5', $html);
        $this->assertStringNotContainsString('claude-opus-5-5', $html);

        // the CSV
        $response = $this->get(admin_url('ai_usage/records.csv') . '?from=2027-04-01&to=2027-04-30');
        $response->assertOk();
        $this->assertStringStartsWith('text/csv', strval($response->headers->get('Content-Type')));
        $this->assertStringContainsString('no-store', strval($response->headers->get('Cache-Control')), 'not kept by a browser or a proxy');
        $csv = strval($response->streamedContent());
        $lines = array_values(array_filter(preg_split('/\r\n|\n/', $csv) ?: []));
        $this->assertCount(4, $lines);
        // the header: the labels of the columns of the page
        $labels = array_map(fn ($column) => strval(exmtrans('byo_ai_security.records.columns.' . $column)), AiRecords::COLUMNS);
        $this->assertSame($labels, str_getcsv(substr($lines[0], 3), ',', '"', ''));
        $this->assertStringContainsString('claude-opus-5-5', $lines[1]);
        $this->assertStringContainsString('0.5000', $lines[1]);
        $this->assertStringNotContainsString('ACME', $csv);
        $this->assertStringNotContainsString('secret plan', $csv);

        // the page of the guard links to it
        $this->get(admin_url('ai_guard'))->assertOk()->assertSee('data-ai-records-link', false);

        // another person: refused (asked as ajax: the page of a refusal ends the process)
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertNotSame(200, $this->get(admin_url('ai_usage/records'), static::AJAX)->getStatusCode());
        $this->assertNotSame(200, $this->get(admin_url('ai_usage/records.csv'), static::AJAX)->getStatusCode());
    }

    public function testTheCsvOfTheDataGivenToAiIsDownloaded(): void
    {
        $this->login();
        $html = strval($this->get(admin_url('ai_usage'))->assertOk()->getContent());
        $this->assertSame(1, preg_match('/<a [^>]*data-ai-usage-csv[^>]*>/', $html, $link));
        $tag = strval($link[0] ?? '');
        $this->assertStringContainsString('data-nopjax', $tag);
        $this->assertStringContainsString(' download', $tag);
        $this->assertSame(1, preg_match('/href="([^"]+)"/', $tag, $href));
        $response = $this->get(html_entity_decode(strval($href[1] ?? '')));
        $response->assertOk();
        $this->assertStringStartsWith('text/csv', strval($response->headers->get('Content-Type')));
    }

    public function testTheWordsOfTheScreens(): void
    {
        $ja = require exment_package_path('resources/lang/ja/exment.php');
        // the consent: what is masked, plainly
        $this->assertStringContainsString('いっしょに送る列の名前と選択肢だけを伏せ字にします', $ja['byo_ai_security']['consent']['text']);
        $this->assertStringNotContainsString('＝', $ja['byo_ai_security']['consent']['text']);
        // one name: the AI agents (as Feature management names them)
        foreach (['ai_agent', 'ai_guard', 'ai_usage', 'ai_masking', 'byo_ai_security', 'ai_provider', 'byo_ai_feature', 'byo_ai_ocr', 'byo_ai_chat'] as $key) {
            $this->assertStringNotContainsString('AI 作業者', strval(json_encode($ja[$key], JSON_UNESCAPED_UNICODE)), $key);
        }
        $this->assertSame('使った人', $ja['byo_ai_security']['records']['columns']['user']);

        // Feature management: "only the role groups chosen" with none chosen says who may use it then
        $this->login();
        $this->get(admin_url('feature'))->assertOk()
            ->assertSee(strval(json_encode(strval(exmtrans('feature.who_none_confirm')), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)), false);
    }

    public function testNoCellOfTheCsvIsAFormula(): void
    {
        $this->assertSame("'=HYPERLINK(\"http://x\")", AiRecords::csvCell('=HYPERLINK("http://x")'));
        $this->assertSame("'+cmd", AiRecords::csvCell('+cmd'));
        $this->assertSame("'@SUM(A1)", AiRecords::csvCell('@SUM(A1)'));
        $this->assertSame("' =1+1", AiRecords::csvCell(' =1+1'));
        $this->assertSame("'＝1+1", AiRecords::csvCell('＝1+1'));
        $this->assertSame("'\t=1", AiRecords::csvCell("\t=1"));
        $this->assertSame('-12.5', AiRecords::csvCell('-12.5'));
        $this->assertSame('claude-opus-5-5', AiRecords::csvCell('claude-opus-5-5'));
        $this->assertSame('', AiRecords::csvCell(''));
    }

    public function testTheMaskedCountsOfTheRuns(): void
    {
        $this->assertNull(AiRecords::maskedCount(null));
        $this->assertNull(AiRecords::maskedCount(''));
        $this->assertSame(3, AiRecords::maskedCount('email:2,phone:1'));
        $this->assertSame(4, AiRecords::maskedCount('my:pattern:4'));
    }
}
