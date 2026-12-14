<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\AiService\AiService;
use Exceedone\Exment\Services\AiService\AiServiceException;
use Exceedone\Exment\Services\AiService\AiServiceFeatures;
use Exceedone\Exment\Services\AiService\AiServiceOcr;
use Exceedone\Exment\Services\AiService\AiServiceRequests;
use Exceedone\Exment\Services\AiService\Ocr\OcrMarketShape;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * The AI of exments.com, stage 2 (ISS03119): AI-OCR through AiServiceRequests::submit() against a
 * fake market. The choice of the AI for AI-OCR ("byo" by default: nothing sent), the request as the
 * market takes it (multipart, the token of the site, the names of the columns masked, not the name
 * of the file), the send log (never the data), the polling of the result and the values given once
 * to the person who asked, the errors, and the feature off.
 */
class AiServiceOcrTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    protected string $token = '';

    protected const AJAX = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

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
        $this->token = 'test-ocr-token-' . bin2hex(random_bytes(8));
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
        AiMasking::reset();
        $this->feature(true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        AiServiceRequests::$client = null;
        System::ai_service_ocr(null);
        System::ai_service_site_callback(null);
        config($this->kept);
        System::clearCache();
        AiMasking::reset();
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

    protected function choose(string $choice): void
    {
        AiServiceFeatures::save(AiServiceFeatures::OCR, $choice);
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

    /**
     * A part of a multipart request sent (the parts as a list, or by name).
     */
    protected function part(ClientRequest $request, string $name): string
    {
        $data = $request->data();
        if (array_key_exists($name, $data) && is_scalar($data[$name])) {
            return strval($data[$name]);
        }
        foreach ($data as $part) {
            if (is_array($part) && ($part['name'] ?? null) === $name && is_scalar($part['contents'] ?? null)) {
                return strval($part['contents']);
            }
        }
        return '';
    }

    /**
     * A field of the request sent (null: not asked).
     *
     * @return array<mixed>|null
     */
    protected function fieldOf(ClientRequest $request, string $columnName): ?array
    {
        $fields = json_decode(strval($this->part($request, 'fields')), true);
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (is_array($field) && ($field['column_name'] ?? null) === $columnName) {
                return $field;
            }
        }
        return null;
    }

    protected function upload(string $name = 'receipt of Taro.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "\x89PNG\r\n\x1a\nfake image");
    }

    protected function url(string $path = ''): string
    {
        return admin_urls('data', $this->table()->table_name, 'ai_ocr') . ($path !== '' ? '/' . $path : '');
    }

    // ---------------------------------------------------------------- the choice

    public function testTheOwnAiIsTheDefaultAndNothingIsSent(): void
    {
        Http::fake();
        $this->assertSame(AiServiceFeatures::BYO, AiServiceFeatures::choice(AiServiceFeatures::OCR));
        $this->assertFalse(AiServiceFeatures::usesService(AiServiceFeatures::OCR));
        $this->assertFalse(AiServiceOcr::available($this->table()));
        // a feature not wired: the own AI
        $this->assertSame(AiServiceFeatures::BYO, AiServiceFeatures::choice('chatbot'));

        $this->login();
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertNotFound();
        $this->get($this->url('00000000-0000-0000-0000-000000000000'), static::AJAX)->assertNotFound();
        // no button on the form of a new row
        $this->get(admin_urls('data', $this->table()->table_name, 'create'))->assertOk()->assertDontSee('data-ai-ocr-url', false);
        Http::assertNothingSent();

        // the connection off: not found even when chosen
        $this->choose(AiServiceFeatures::SERVICE);
        $this->feature(false);
        $this->assertFalse(AiServiceFeatures::usesService(AiServiceFeatures::OCR));
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertNotFound();
        Http::assertNothingSent();

        // on and chosen: the button is there
        $this->feature(true);
        $this->login();
        $this->assertTrue(AiServiceOcr::available($this->table()));
        $this->get(admin_urls('data', $this->table()->table_name, 'create'))->assertOk()->assertSee('data-ai-ocr-url', false);
    }

    public function testTheChoiceOnThePageAndTheSendLog(): void
    {
        $this->login();
        $this->get(admin_url('ai_service'))->assertOk()
            ->assertSee('ai_service_ocr', false)
            ->assertSee(strval(exmtrans('ai_service.sent.empty')), false);

        $this->post(admin_url('ai_service'), ['ai_service_ocr' => AiServiceFeatures::SERVICE])->assertRedirect();
        System::clearCache();
        $this->assertSame(AiServiceFeatures::SERVICE, AiServiceFeatures::choice(AiServiceFeatures::OCR));
        // not a choice: the own AI
        $this->post(admin_url('ai_service'), ['ai_service_ocr' => 'other'])->assertRedirect();
        System::clearCache();
        $this->assertSame(AiServiceFeatures::BYO, AiServiceFeatures::choice(AiServiceFeatures::OCR));

        // a request sent is listed: the feature, the table, the size, the masked count; never the data
        $row = AiServiceRequests::track('req-log-1', AiServiceOcr::ACTION_TYPE);
        $row->target = $this->table()->table_name;
        $row->bytes_sent = 2048;
        $row->masked = 3;
        $row->save();
        $this->get(admin_url('ai_service'))->assertOk()
            ->assertSee('data-ai-service-sent', false)
            ->assertSee(strval($this->table()->table_view_name), false)
            ->assertSee('2 KB', false)
            ->assertDontSee('req-log-1', false);
    }

    // ---------------------------------------------------------------- the request

    public function testADocumentIsSentAsTheMarketTakesIt(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-05 09:00:00'));
        $this->choose(AiServiceFeatures::SERVICE);
        $text = $this->column(ColumnType::TEXT);
        Http::fake(function (ClientRequest $request) {
            return Http::response(['request_id' => $this->part($request, 'request_id'), 'session_id' => null, 'action_type' => 'ocr_parse', 'status' => 'accepted'], 202);
        });

        $this->login();
        $response = $this->post($this->url(), ['file' => $this->upload()], static::AJAX);
        $response->assertOk()->assertJson(['result' => true, 'status' => AiServiceRequest::PENDING]);
        $requestId = strval($response->json('request_id'));
        $this->assertMatchesRegularExpression('/^[0-9a-f\-]{36}$/', $requestId);

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request) use ($requestId, $text) {
            $fields = json_decode(strval($this->part($request, 'fields')), true);
            $this->assertIsArray($fields);
            $names = array_column($fields, 'column_name');
            $this->assertContains($text->column_name, $names);
            $this->assertArrayHasKey('default_value', $fields[0]);
            // the columns of several values are not asked
            $this->assertNotContains('select_multiple', $names);
            return $request->method() === 'POST'
                && $request->url() === AiService::DEFAULT_HOST . '/api/' . OcrMarketShape::PATH
                && $request->hasHeader('Authorization', 'Bearer ' . $this->token)
                && $request->isMultipart()
                && $this->part($request, 'request_id') === $requestId
                // the version of the shape
                && $this->part($request, 'version') === '1'
                // the name of the file is not sent, only its extension
                && $request->hasFile('file', null, 'document.png');
        });

        // kept to wait for its result, with the send log
        /** @var AiServiceRequest $row */
        $row = AiServiceRequest::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame(AiServiceOcr::ACTION_TYPE, $row->action_type);
        $this->assertSame($this->table()->table_name, $row->target);
        $this->assertSame(intval(\Exment::getUserId()), $row->created_user_id);
        $this->assertGreaterThan(strlen("\x89PNG\r\n\x1a\nfake image"), intval($row->bytes_sent));
        $this->assertSame(0, $row->masked);
    }

    public function testTheNamesOfTheColumnsAreMaskedBeforeTheyAreSent(): void
    {
        $this->choose(AiServiceFeatures::SERVICE);
        $table = $this->table();
        $text = $this->column(ColumnType::TEXT);
        // a name with an email address in it (not saved: the column of this table only)
        $kept = $text->column_view_name;
        $text->column_view_name = 'Contact taro@example.com';
        Http::fake(function (ClientRequest $request) {
            return Http::response(['request_id' => $this->part($request, 'request_id'), 'status' => 'accepted'], 202);
        });
        $this->login();

        $row = AiServiceOcr::submit($table, 'fake image', 'scan.jpg');
        $this->assertGreaterThanOrEqual(1, intval($row->masked));
        Http::assertSent(function (ClientRequest $request) use ($text) {
            $field = $this->fieldOf($request, $text->column_name);
            return is_array($field)
                && !in_array('Contact taro@example.com', $field['keywords'], true)
                && in_array('Contact ' . AiMasking::MASK, $field['keywords'], true)
                && $request->hasFile('file', 'fake image', 'document.jpg');
        });

        // the masking off: as it is
        AiMasking::save(false, [], []);
        AiServiceOcr::submit($table, 'fake image', 'scan.jpg');
        Http::assertSent(function (ClientRequest $request) use ($text) {
            $field = $this->fieldOf($request, $text->column_name);
            return is_array($field) && in_array('Contact taro@example.com', $field['keywords'], true);
        });
        $text->column_view_name = $kept;
    }

    public function testTheResultFillsTheFormOnceForThePersonWhoAsked(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-05 09:00:00'));
        $this->choose(AiServiceFeatures::SERVICE);
        $text = $this->column(ColumnType::TEXT);
        $valtext = $this->column(ColumnType::SELECT_VALTEXT);
        $requestId = '';
        /** @var array<string, mixed> $state */
        $state = ['status' => 'processing'];
        Http::fake(function (ClientRequest $request) use (&$requestId, &$state) {
            if ($request->method() === 'POST') {
                $requestId = strval($this->part($request, 'request_id'));
                return Http::response(['request_id' => $requestId, 'action_type' => 'ocr_parse', 'status' => 'accepted'], 202);
            }
            return Http::response(['request_id' => $requestId, 'action_type' => 'ocr_parse'] + $state, 200);
        });
        $this->login();
        $requestId = strval($this->post($this->url(), ['file' => $this->upload('a.pdf')], static::AJAX)->assertOk()->json('request_id'));

        // before its time: pending, exments.com not asked
        $this->get($this->url($requestId), static::AJAX)->assertOk()->assertJson(['status' => AiServiceRequest::PENDING]);
        Http::assertSentCount(1);

        // its time: asked, still processing
        Carbon::setTestNow(Carbon::now()->addSeconds(AiServiceRequests::FIRST_POLL_SECONDS));
        $this->get($this->url($requestId), static::AJAX)->assertOk()->assertJson(['status' => AiServiceRequest::PENDING]);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === AiService::DEFAULT_HOST . '/api/ai/requests/' . $requestId);

        // completed: the values by column (the value of a choice from its text; what was not asked left out)
        $state = ['status' => 'completed', 'output_data' => [
            $text->column_name => ['value' => 'ACME Inc.', 'value_type' => 'text'],
            $valtext->column_name => ['value' => 'BAR', 'value_type' => 'select_valtext'],
            'not_asked' => ['value' => 'x', 'value_type' => 'text'],
        ], 'error' => null];
        Carbon::setTestNow(Carbon::now()->addMinutes(1));
        $response = $this->get($this->url($requestId), static::AJAX)->assertOk()->assertJson(['status' => AiServiceRequest::COMPLETED]);
        $values = (array)$response->json('values');
        $this->assertSame('ACME Inc.', $values[$text->column_name]);
        $this->assertSame('bar', $values[$valtext->column_name]);
        $this->assertArrayNotHasKey('not_asked', $values);
        $this->assertStringContainsString('2', strval($response->json('message')));

        // given once: what the AI read is not kept
        /** @var AiServiceRequest $row */
        $row = AiServiceRequest::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame(AiServiceRequest::COMPLETED, $row->status);
        $this->assertNull($row->output_data);

        // another person: not given (not found, or not allowed on the table)
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertContains($this->get($this->url($requestId), static::AJAX)->status(), [403, 404]);
    }

    public function testTheErrors(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-05 09:00:00'));
        $this->choose(AiServiceFeatures::SERVICE);
        /** @var mixed $answer */
        $answer = Http::response(['message' => 'x', 'error_code' => 'insufficient_credits', 'buy_url' => 'https://manage.exments.com/credits'], 429);
        Http::fake(function () use (&$answer) {
            return $answer;
        });
        $this->login();

        // a file the market does not read: nothing sent
        $this->post($this->url(), ['file' => UploadedFile::fake()->createWithContent('a.gif', 'GIF89a')], static::AJAX)
            ->assertStatus(422)->assertJson(['result' => false, 'code' => 'file_invalid']);
        $this->post($this->url(), [], static::AJAX)->assertStatus(422);
        Http::assertNothingSent();

        // no credits: the text of the code, and the page to buy them for an administrator; nothing kept
        $before = AiServiceRequest::query()->count();
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)
            ->assertJson(['result' => false, 'code' => 'insufficient_credits', 'buy_url' => 'https://manage.exments.com/credits']);
        $this->assertSame($before, AiServiceRequest::query()->count());

        // not reached
        $answer = Http::response('', 503);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => 'unreachable']);

        // failed by the service: the text of the failure
        $answer = Http::response(['request_id' => 'req-fail-1', 'status' => 'accepted'], 202);
        $this->assertSame('req-fail-1', $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertOk()->json('request_id'));
        $answer = Http::response(['request_id' => 'req-fail-1', 'status' => 'failed', 'output_data' => null, 'error' => ['code' => 'ocr_processing_failed', 'message' => 'OCR processing failed.'], 'error_code' => null], 200);
        Carbon::setTestNow(Carbon::now()->addSeconds(AiServiceRequests::FIRST_POLL_SECONDS));
        // the reason from error.code (error_code null), not a "failed" without it
        $this->get($this->url('req-fail-1'), static::AJAX)->assertOk()->assertJson([
            'result' => false,
            'status' => AiServiceRequest::FAILED,
            'code' => 'ocr_processing_failed',
            'message' => strval(exmtrans('ai_service.ocr.failures.processing_failed', ['code' => 'ocr_processing_failed'])),
        ]);

        // waited too long: expired
        $answer = Http::response(['request_id' => 'req-slow-1', 'status' => 'accepted'], 202);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertOk();
        $answer = Http::response(['request_id' => 'req-slow-1', 'status' => 'processing'], 200);
        Carbon::setTestNow(Carbon::now()->addMinutes(AiServiceRequests::PENDING_MINUTES + 1));
        $this->get($this->url('req-slow-1'), static::AJAX)->assertOk()->assertJson(['status' => AiServiceRequest::FAILED, 'code' => 'expired']);
    }

    public function testAShortageOfCreditsIsToldWithThePageToBuyThem(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-04-05 09:00:00'));
        $this->choose(AiServiceFeatures::SERVICE);
        // as the market answers its check of the balance: the code in "error", no error_code, no buy_url
        /** @var mixed $answer */
        $answer = Http::response([
            'error' => 'insufficient_credits',
            'message' => 'Your AI Credit balance is insufficient to fulfill this request.',
            'available_credits' => 10,
            'required_credits' => 50,
        ], 429);
        Http::fake(function (ClientRequest $request) use (&$answer) {
            if (str_ends_with($request->url(), '/api/ai/site')) {
                return Http::response([
                    'site' => ['uuid' => 'site-uuid-1', 'name' => 'Test site', 'kind' => 'onprem', 'callback' => 'poll'],
                    'subscription' => ['active' => true, 'plan' => 'Pro', 'period_end' => null],
                    'features' => ['ocr' => true],
                    'credits' => ['available' => 10, 'low' => true, 'buy_url' => 'https://manage.exments.com/ai/credits'],
                    'token' => [],
                ], 200);
            }
            return $answer;
        });
        $this->login();

        // the code of the shortage (not rate_limited); no page known yet
        $response = $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)
            ->assertJson(['result' => false, 'code' => 'insufficient_credits', 'message' => strval(exmtrans('ai_service.errors.insufficient_credits'))]);
        $this->assertNull($response->json('buy_url'));

        // the page of the site kept from the connection test
        \Exceedone\Exment\Services\AiService\AiServiceClient::make()->site(true);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)
            ->assertJson(['code' => 'insufficient_credits', 'buy_url' => 'https://manage.exments.com/ai/credits']);

        // another name of the code, with 402 and its own page
        $answer = Http::response(['error_code' => 'credit_insufficient', 'buy_url' => 'https://manage.exments.com/buy'], 402);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)
            ->assertJson(['code' => 'insufficient_credits', 'buy_url' => 'https://manage.exments.com/buy']);

        // a 429 without a code is still "too many requests"
        $answer = Http::response(['message' => 'Too Many Attempts.'], 429);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertStatus(422)->assertJson(['code' => 'rate_limited']);

        // the credits ran out while the document was read: error.code of the result
        $answer = Http::response(['request_id' => 'req-credit-1', 'status' => 'accepted'], 202);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)->assertOk();
        $answer = Http::response(['request_id' => 'req-credit-1', 'status' => 'failed', 'output_data' => null, 'error' => ['code' => 'insufficient_credits', 'message' => 'OCR processing failed.'], 'error_code' => null], 200);
        Carbon::setTestNow(Carbon::now()->addSeconds(AiServiceRequests::FIRST_POLL_SECONDS));
        $this->get($this->url('req-credit-1'), static::AJAX)->assertOk()->assertJson([
            'status' => AiServiceRequest::FAILED,
            'code' => 'insufficient_credits',
            'message' => strval(exmtrans('ai_service.errors.insufficient_credits')),
            'buy_url' => 'https://manage.exments.com/ai/credits',
        ]);
    }

    public function testASiteTheServiceCallsBackHasNoOcr(): void
    {
        $this->choose(AiServiceFeatures::SERVICE);
        /** @var string $callback */
        $callback = 'push';
        Http::fake(function (ClientRequest $request) use (&$callback) {
            if (str_ends_with($request->url(), '/api/ai/site')) {
                return Http::response([
                    'site' => ['uuid' => 'saas-uuid-1', 'name' => 'SaaS site', 'kind' => 'saas', 'callback' => $callback],
                    'subscription' => ['active' => true, 'plan' => 'Pro', 'period_end' => null],
                    'features' => ['ocr' => true],
                    'credits' => ['available' => 1000],
                    'token' => [],
                ], 200);
            }
            return Http::response(['request_id' => $this->part($request, 'request_id'), 'status' => 'accepted'], 202);
        });
        $this->login();
        $this->assertTrue(AiServiceOcr::available($this->table()));

        // the connection test says push: kept beyond the cache of the site
        \Exceedone\Exment\Services\AiService\AiServiceClient::make()->site(true);
        System::clearCache();
        $this->assertSame(AiService::CALLBACK_PUSH, System::ai_service_site_callback());
        $this->assertTrue(AiService::siteNeedsPoll());
        // no button, nothing sent, and the page warns the administrators
        $this->assertFalse(AiServiceOcr::available($this->table()));
        $this->get(admin_urls('data', $this->table()->table_name, 'create'))->assertOk()->assertDontSee('data-ai-ocr-url', false);
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)
            ->assertJson(['code' => AiServiceException::NEEDS_POLL, 'message' => strval(exmtrans('ai_service.errors.needs_poll'))]);
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), OcrMarketShape::PATH));
        $this->get(admin_url('ai_service'))->assertOk()->assertSee('data-ai-service-needs-poll', false);

        // set to poll on exments.com: the next test gives it back
        $callback = 'poll';
        \Exceedone\Exment\Services\AiService\AiServiceClient::make()->site(true);
        System::clearCache();
        $this->assertFalse(AiService::siteNeedsPoll());
        $this->assertTrue(AiServiceOcr::available($this->table()));
        $this->get(admin_url('ai_service'))->assertOk()->assertDontSee('data-ai-service-needs-poll', false);

        // another host or token: not known any more
        System::ai_service_site_callback(AiService::CALLBACK_PUSH);
        \Exceedone\Exment\Services\AiService\AiServiceClient::forgetSite();
        System::clearCache();
        $this->assertNull(System::ai_service_site_callback());
    }

    public function testTheServiceSaysTheSiteNeedsPoll(): void
    {
        $this->choose(AiServiceFeatures::SERVICE);
        Http::fake(fn () => Http::response(['message' => 'This tenant receives AI results by callback.', 'error_code' => 'needs_poll'], 422));
        $this->login();
        $this->assertFalse(AiService::siteNeedsPoll());

        // its own code and text, not bad_response
        $this->post($this->url(), ['file' => $this->upload()], static::AJAX)
            ->assertStatus(422)
            ->assertJson(['code' => AiServiceException::NEEDS_POLL, 'message' => strval(exmtrans('ai_service.errors.needs_poll'))]);
        // kept: no button and the warning, until the next connection test
        System::clearCache();
        $this->assertTrue(AiService::siteNeedsPoll());
        $this->assertFalse(AiServiceOcr::available($this->table()));
        $this->get(admin_url('ai_service'))->assertOk()->assertSee('data-ai-service-needs-poll', false);
    }

    public function testTheCodesOfTheService(): void
    {
        $this->assertSame('insufficient_credits', AiServiceException::codeOf(429, null, false, 'insufficient_credits'));
        $this->assertSame('insufficient_credits', AiServiceException::codeOf(429, null, false, ['code' => 'credit_insufficient']));
        $this->assertSame('insufficient_credits', AiServiceException::codeOf(402, null));
        $this->assertSame('rate_limited', AiServiceException::codeOf(429, null, false, 'Too Many Attempts.'));
        $this->assertSame('rate_limited', AiServiceException::codeOf(429, null));
        $this->assertSame('site_inactive', AiServiceException::codeOf(403, 'site_inactive', false, 'insufficient_credits'));
        // the market refuses a poll-only request of a site it pushes to
        $this->assertSame('needs_poll', AiServiceException::codeOf(422, 'needs_poll'));
        // the market refuses a version of the request it does not read
        $this->assertSame('unsupported_version', AiServiceException::codeOf(422, 'unsupported_version'));
        $this->assertSame(strval(exmtrans('ai_service.errors.unsupported_version')), AiServiceOcr::failureText('unsupported_version'));

        $this->assertSame('ocr_input_unavailable', AiServiceException::resultCode(['error' => ['code' => 'ocr_input_unavailable', 'message' => 'x'], 'error_code' => null]));
        $this->assertSame('insufficient_credits', AiServiceException::resultCode(['error' => 'credit_insufficient']));
        $this->assertSame('no_subscription', AiServiceException::resultCode(['error_code' => 'no_subscription', 'error' => ['code' => 'ocr_processing_failed']]));
        $this->assertSame('failed', AiServiceException::resultCode(['error' => 'Something went wrong.']));
        $this->assertSame('failed', AiServiceException::resultCode([]));

        // the text of each reason
        $this->assertSame(strval(exmtrans('ai_service.errors.insufficient_credits')), AiServiceOcr::failureText('insufficient_credits'));
        $this->assertSame(strval(exmtrans('ai_service.ocr.failures.input_unavailable', ['code' => 'ocr_input_integrity_failed'])), AiServiceOcr::failureText('ocr_input_integrity_failed'));
        $this->assertSame(strval(exmtrans('ai_service.ocr.failures.unexpected_result', ['code' => 'ocr_unexpected_result'])), AiServiceOcr::failureText('ocr_unexpected_result'));
        $this->assertSame(strval(exmtrans('ai_service.ocr.failures.failed', ['code' => 'something_new'])), AiServiceOcr::failureText('something_new'));
    }

    public function testAFailedResultKeepsItsReasonAndItsCredits(): void
    {
        // the poll of a queue, if any, gets "processing"
        Http::fake(fn () => Http::response(['status' => 'processing'], 200));
        $row = AiServiceRequests::track('req-reason-1', AiServiceOcr::ACTION_TYPE);
        $row = AiServiceRequests::apply($row, [
            'request_id' => 'req-reason-1',
            'status' => 'failed',
            'output_data' => null,
            'error' => ['code' => 'ocr_input_unavailable', 'message' => 'OCR input file is unavailable.'],
            'error_code' => null,
            'usage' => ['credits_used' => 3],
        ]);
        $this->assertSame(AiServiceRequest::FAILED, $row->status);
        $this->assertSame('ocr_input_unavailable', $row->error_code);
        $this->assertSame('OCR input file is unavailable.', $row->error_message);
        $this->assertSame(3.0, $row->creditsUsed());

        // the credits on the send log
        $row = AiServiceRequests::track('req-credits-2', AiServiceOcr::ACTION_TYPE);
        $row = AiServiceRequests::apply($row, ['request_id' => 'req-credits-2', 'status' => 'completed', 'output_data' => [], 'usage' => ['credits_used' => 12.5]]);
        $this->assertSame(12.5, $row->creditsUsed());
        $this->login();
        $this->get(admin_url('ai_service'))->assertOk()
            ->assertSee(strval(exmtrans('ai_service.sent.credits')), false)
            ->assertSee('12.5', false);
        // what the market gives now (no credits in its usage): not known
        $row->usage = (string)json_encode(['service' => 'ocr', 'api_calls_limit' => 0, 'api_calls_count' => 4]);
        $this->assertNull($row->creditsUsed());
    }

    public function testTheVersionOfTheShape(): void
    {
        $this->assertTrue(OcrMarketShape::versionSupported([]));
        $this->assertTrue(OcrMarketShape::versionSupported(['version' => null]));
        $this->assertTrue(OcrMarketShape::versionSupported(['version' => 1]));
        $this->assertTrue(OcrMarketShape::versionSupported(['version' => '1.2']));
        $this->assertFalse(OcrMarketShape::versionSupported(['version' => '2']));
        $this->assertFalse(OcrMarketShape::versionSupported(['version' => 'two']));
        $this->assertSame('1', OcrMarketShape::body('r', [])['version']);

        Http::fake(fn () => Http::response(['status' => 'processing'], 200));
        // a result of a newer version is not used
        $row = AiServiceRequests::track('req-version-2', AiServiceOcr::ACTION_TYPE);
        $row = AiServiceRequests::apply($row, ['request_id' => 'req-version-2', 'status' => 'completed', 'version' => '2', 'output_data' => ['a' => ['value' => 'x']]]);
        $this->assertSame(AiServiceRequest::FAILED, $row->status);
        $this->assertSame(AiServiceException::UNSUPPORTED_VERSION, $row->error_code);
        $this->assertNull($row->output());
        // none given: version 1
        $row = AiServiceRequests::track('req-version-1', AiServiceOcr::ACTION_TYPE);
        $row = AiServiceRequests::apply($row, ['request_id' => 'req-version-1', 'status' => 'completed', 'output_data' => ['a' => ['value' => 'x']]]);
        $this->assertSame(AiServiceRequest::COMPLETED, $row->status);
        // another feature: not checked here
        $row = AiServiceRequests::track('req-version-other', 'assistant');
        $row = AiServiceRequests::apply($row, ['request_id' => 'req-version-other', 'status' => 'completed', 'version' => '9', 'output_data' => []]);
        $this->assertSame(AiServiceRequest::COMPLETED, $row->status);
    }

    public function testTheValuesAreReadAsTheFieldsTakeThem(): void
    {
        $date = $this->column(ColumnType::DATE);
        $this->assertSame('2027-04-05', AiServiceOcr::normalize($date, '2027年4月5日'));
        $this->assertSame('2027-04-05', AiServiceOcr::normalize($date, '2027/4/5 (月)'));
        $this->assertSame('2027-04-05', AiServiceOcr::normalize($date, '２０２７－０４－０５'));
        $this->assertSame('2027-04-05', AiServiceOcr::normalize($date, '2027-04-05 10:00'));
        $this->assertNull(AiServiceOcr::normalize($date, '2027-02-30'));
        $this->assertNull(AiServiceOcr::normalize($date, 'April 5'));
        // the years of the Japanese eras
        $this->assertSame('2025-11-03', AiServiceOcr::normalize($date, '令和7年11月3日'));
        $this->assertSame('2019-05-01', AiServiceOcr::normalize($date, '令和元年5月1日'));
        $this->assertSame('1989-01-08', AiServiceOcr::normalize($date, '平成元年1月8日'));
        $this->assertSame('2019-04-30', AiServiceOcr::normalize($date, '平成31年4月30日'));
        $this->assertSame('1988-12-31', AiServiceOcr::normalize($date, '昭和 63 年 12 月 31 日'));
        $this->assertSame('2025-11-03', AiServiceOcr::normalize($date, '令和７年１１月３日'));
        // the letters of the eras
        $this->assertSame('2025-11-03', AiServiceOcr::normalize($date, 'R7.11.3'));
        $this->assertSame('2019-04-30', AiServiceOcr::normalize($date, 'H31/4/30'));
        $this->assertSame('1988-12-31', AiServiceOcr::normalize($date, 'S63-12-31'));
        $this->assertSame('1926-12-24', AiServiceOcr::normalize($date, 'T15.12.24'));
        $this->assertSame('1912-07-29', AiServiceOcr::normalize($date, 'M45.7.29'));
        $this->assertSame('2025-11-03', AiServiceOcr::normalize($date, 'Ｒ７．１１．３'));
        // within its era only (the first and the last days)
        $this->assertSame('2019-04-30', AiServiceOcr::normalize($date, 'H31.4.30'));
        $this->assertNull(AiServiceOcr::normalize($date, 'R1.4.1'));
        $this->assertNull(AiServiceOcr::normalize($date, '令和元年4月30日'));
        $this->assertSame('2019-05-01', AiServiceOcr::normalize($date, 'R1.5.1'));
        $this->assertNull(AiServiceOcr::normalize($date, 'H32.1.1'));
        $this->assertNull(AiServiceOcr::normalize($date, '平成32年1月1日'));
        $this->assertSame('1989-01-07', AiServiceOcr::normalize($date, 'S64.1.7'));
        $this->assertNull(AiServiceOcr::normalize($date, 'S64.1.8'));
        $this->assertNull(AiServiceOcr::normalize($date, '昭和64年1月8日'));
        $this->assertNull(AiServiceOcr::normalize($date, '大正15年12月25日'));
        $this->assertNull(AiServiceOcr::normalize($date, 'M45.7.30'));
        // a year without its era is not guessed
        $this->assertNull(AiServiceOcr::normalize($date, '7年11月3日'));
        $this->assertNull(AiServiceOcr::normalize($date, '7.11.3'));

        $datetime = $this->column(ColumnType::DATETIME);
        $this->assertSame('2027-04-05 09:30:00', AiServiceOcr::normalize($datetime, '2027/04/05 9:30'));
        $this->assertSame('2027-04-05 09:30:15', AiServiceOcr::normalize($datetime, '2027-04-05T09:30:15+09:00'));
        $this->assertSame('2027-04-05 15:05:00', AiServiceOcr::normalize($datetime, '2027年4月5日 午後3時5分'));
        $this->assertSame('2027-04-05 15:05:00', AiServiceOcr::normalize($datetime, '2027年4月5日午後3時5分'));
        $this->assertSame('2027-04-05 00:00:00', AiServiceOcr::normalize($datetime, '2027-04-05'));
        $this->assertSame('2025-11-03 10:00:00', AiServiceOcr::normalize($datetime, '令和7年11月3日 10:00'));
        $this->assertSame('2019-05-01 15:30:00', AiServiceOcr::normalize($datetime, '令和元年5月1日午後3時30分'));
        $this->assertSame('2025-11-03 10:00:00', AiServiceOcr::normalize($datetime, 'R7.11.3 10:00'));
        $this->assertNull(AiServiceOcr::normalize($datetime, '7年11月3日 10:00'));
        $this->assertNull(AiServiceOcr::normalize($datetime, 'R1.4.1 10:00'));
        $this->assertNull(AiServiceOcr::normalize($datetime, '2027-04-05 25:00'));

        $time = $this->column(ColumnType::TIME);
        $this->assertSame('09:30:00', AiServiceOcr::normalize($time, '9:30'));
        $this->assertSame('15:05:00', AiServiceOcr::normalize($time, '3:05 PM'));
        $this->assertSame('00:00:00', AiServiceOcr::normalize($time, '12:00 AM'));
        $this->assertSame('10:20:30', AiServiceOcr::normalize($time, '10時20分30秒'));
        $this->assertNull(AiServiceOcr::normalize($time, 'noon'));

        $integer = $this->column(ColumnType::INTEGER);
        $this->assertSame('1234', AiServiceOcr::normalize($integer, '1,234円'));
        $this->assertSame('1200', AiServiceOcr::normalize($integer, '¥1,200'));
        $this->assertNull(AiServiceOcr::normalize($integer, '12.5'));
        $decimal = $this->column(ColumnType::DECIMAL);
        $this->assertSame('1234.50', AiServiceOcr::normalize($decimal, '1,234.50'));
        $this->assertSame('ACME', AiServiceOcr::normalize($this->column(ColumnType::TEXT), 'ACME'));
    }

    public function testAMaskedChoiceIsReadBackAsItsValue(): void
    {
        $column = $this->column(ColumnType::SELECT_VALTEXT);
        $kept = $column->getOption('select_item_valtext');
        $column->setOption('select_item_valtext', "a,Mail taro@example.com\nb,Plain");
        // the text of the choice as it was sent, masked
        $this->assertSame('a', AiServiceOcr::normalize($column, 'Mail ' . AiMasking::MASK));
        $this->assertSame('b', AiServiceOcr::normalize($column, 'Plain'));
        $this->assertSame('a', AiServiceOcr::normalize($column, 'Mail taro@example.com'));
        $this->assertNull(AiServiceOcr::normalize($column, 'Other'));
        // two choices masked the same: left for the person
        $column->setOption('select_item_valtext', "a,Mail taro@example.com\nb,Mail hanako@example.com");
        $this->assertNull(AiServiceOcr::normalize($column, 'Mail ' . AiMasking::MASK));
        // the counts of what is sent are not changed by it
        $this->assertSame(0, AiMasking::takeTotal());
        $column->setOption('select_item_valtext', $kept);
    }

    public function testTheShapeOfTheResult(): void
    {
        $this->assertSame([], OcrMarketShape::values(null, ['a']));
        $this->assertSame(
            ['a' => 'x', 'c' => '12'],
            OcrMarketShape::values(['a' => ['value' => ' x ', 'value_type' => 'text'], 'b' => ['value' => ''], 'c' => ['value' => 12], 'd' => ['value' => 'y']], ['a', 'b', 'c'])
        );
        $field = OcrMarketShape::field('select', 'select', ['Kind'], ['A', 'B']);
        $this->assertSame(['column_name' => 'select', 'value_type' => 'select', 'keywords' => ['Kind'], 'default_value' => null, 'options' => ['A', 'B']], $field);
        $this->assertArrayNotHasKey('options', OcrMarketShape::field('text', 'text', ['Name']));
        $this->assertTrue(AiServiceOcr::supports('a.PDF', 10));
        $this->assertFalse(AiServiceOcr::supports('a.gif', 10));
        $this->assertFalse(AiServiceOcr::supports('a.png', 0));
        $this->assertFalse(AiServiceOcr::supports('a.png', OcrMarketShape::MAX_BYTES + 1));
    }
}
