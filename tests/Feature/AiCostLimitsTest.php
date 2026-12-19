<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Jobs\AiAgentRunJob;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\Ai\AiCostLimits;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiResponse;
use Exceedone\Exment\Services\Ai\FakeAiProvider;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\AiFeatures\AiFeatureCall;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Jobs\MailSendJob;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * The limits of the cost of AI (ISS03119, AiCostLimits): the monthly limit of the site (the screen,
 * .env, else the default) counted over every use of AI by the server (the AI workers, AI-OCR, the
 * chatbot), the warning at 80% (once a month), the stop at 100%, the limit of a person, the caps of
 * one request of the screen, the prices of the models the settings do not know, and the page.
 */
class AiCostLimitsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected array $kept = [];

    /** @var mixed */
    protected $keptGuard;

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
        config([
            'exment.features_locked' => '',
            'exment.ai_enable' => true,
            'exment.ai_agent.fallbacks' => '',
            'exment.ai_agent.monthly_cost_limit' => null,
        ]);
        System::ai_guard([]);
        System::clearCache();
        AiGuard::reset();
        AiCostLimits::reset();
        AiMasking::reset();
        AiProviders::reset();
        AiAgentUsers::forget();
        AccountSuspensions::reset();
        $this->features(true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        foreach (['80', '100'] as $level) {
            foreach (['2031-06', '2031-07'] as $month) {
                \Cache::forget('exment_ai_cost_notified_' . $level . '_' . $month);
            }
        }
        System::byo_ai_chat_model('');
        System::ai_guard($this->keptGuard ?? []);
        System::clearCache();
        AiGuard::reset();
        AiCostLimits::reset();
        config($this->kept);
        $this->features(false);
        AiMasking::reset();
        AiProviders::reset();
        parent::tearDown();
    }

    protected function features(bool $on): void
    {
        System::features([
            Features::BYO_AI_CHAT => ['enabled' => $on, 'role_groups' => null],
            Features::AI_AGENT => ['enabled' => $on, 'role_groups' => null],
        ]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    /**
     * A month no other test used: what other tests left in the tables is not counted (not for the
     * requests to the pages: the login would be too old).
     */
    protected function inAnotherMonth(): void
    {
        Carbon::setTestNow(Carbon::parse('2031-06-15 12:00:00'));
    }

    protected function login(string $loginId = TestDefine::TESTDATA_USER_LOGINID_ADMIN): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        return $user;
    }

    protected function userId(string $loginId = TestDefine::TESTDATA_USER_LOGINID_ADMIN): int
    {
        return intval(LoginUser::findOrFail($loginId)->base_user_id);
    }

    /**
     * A run of an AI worker that cost this.
     */
    protected function spendAgent(float $cost, ?int $userId = null, string $model = 'claude-opus-5-5', ?Carbon $at = null): AiAgentRun
    {
        $run = AiAgentRun::start(['source' => AiAgentRun::SOURCE_BUTTON, 'requested_user_id' => $userId]);
        $run->markDone([], [], ['provider' => 'fake', 'model' => $model, 'input_tokens' => 1000, 'output_tokens' => 100, 'cost' => $cost]);
        if (isset($at)) {
            AiAgentRun::query()->where('id', $run->id)->update(['created_at' => $at]);
        }
        return $run;
    }

    /**
     * A request of a feature (ocr, chat) that cost this (null: a model without a price).
     */
    protected function spendFeature(string $feature, ?float $cost, ?int $userId = null, string $model = 'claude-sonnet-5-5', ?Carbon $at = null): AiFeatureRequest
    {
        $row = new AiFeatureRequest();
        $row->fill([
            'request_id' => (string)Str::uuid(),
            'feature' => $feature,
            'status' => AiFeatureRequest::COMPLETED,
            'provider' => 'fake',
            'model' => $model,
            'usage' => json_encode(['provider' => 'fake', 'model' => $model, 'input_tokens' => 500, 'output_tokens' => 50, 'cost' => $cost]),
            'created_user_id' => $userId,
        ]);
        if (isset($at)) {
            $row->created_at = $at;
        }
        $row->save();
        return $row;
    }

    /** A row every user may read and edit (the transaction puts the table back). */
    protected function readableRow(): CustomValue
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        if (!boolval($table->getOption('all_user_viewable_flg')) || !boolval($table->getOption('all_user_editable_flg'))) {
            $table->setOption('all_user_viewable_flg', '1');
            $table->setOption('all_user_editable_flg', '1');
            $table->save();
            System::clearCache();
            System::clearRequestSession();
        }
        /** @var CustomValue $row */
        $row = $table->getValueModel()->query()->orderBy('id')->firstOrFail();
        return $row;
    }

    protected function startOcr(?FakeAiProvider $fake = null, string $model = 'claude-sonnet-5-5'): AiFeatureRequest
    {
        AiProviders::fake($fake ?? new FakeAiProvider([FakeAiProvider::answer('read')]));
        $request = AiProviders::request('system', 'read the document', [], null, ['model' => $model, 'max_tool_calls' => 0]);
        return AiFeatureCall::start('ocr', $request, ['bytes' => 10], fn (AiResponse $response) => $response->text);
    }

    // ---------------------------------------------------------------- the limit and where it comes from

    public function testTheMonthlyLimitTheScreenThenEnvThenTheDefault(): void
    {
        $this->inAnotherMonth();
        // nothing set: the default, said so
        $this->assertSame(['limit' => AiCostLimits::DEFAULT_MONTHLY_LIMIT, 'source' => AiCostLimits::SOURCE_DEFAULT], AiCostLimits::monthlyLimit());
        $this->assertStringContainsString('ai-cost-banner-default', \Exceedone\Exment\Controllers\AiGuardController::costBannerHtml());

        // .env
        config(['exment.ai_agent.monthly_cost_limit' => '5']);
        $this->assertSame(['limit' => 5.0, 'source' => AiCostLimits::SOURCE_ENV], AiCostLimits::monthlyLimit());
        config(['exment.ai_agent.monthly_cost_limit' => 0]);
        $this->assertSame(['limit' => 0.0, 'source' => AiCostLimits::SOURCE_ENV], AiCostLimits::monthlyLimit());
        $this->assertStringNotContainsString('ai-cost-banner-default', \Exceedone\Exment\Controllers\AiGuardController::costBannerHtml());
        // no limit at all: the page suggests one
        $this->assertStringContainsString('ai-cost-banner-unlimited', \Exceedone\Exment\Controllers\AiGuardController::costBannerHtml());
        AiCostLimits::save(['site_requests' => 100]);
        $this->assertStringNotContainsString('ai-cost-banner-unlimited', \Exceedone\Exment\Controllers\AiGuardController::costBannerHtml());
        AiCostLimits::save(['site_requests' => 0]);

        // the screen over .env (0 on the screen: no limit)
        AiCostLimits::save(['monthly_limit' => 12.5]);
        $this->assertSame(['limit' => 12.5, 'source' => AiCostLimits::SOURCE_SCREEN], AiCostLimits::monthlyLimit());
        AiCostLimits::save(['monthly_limit' => 0]);
        $this->assertSame(['limit' => 0.0, 'source' => AiCostLimits::SOURCE_SCREEN], AiCostLimits::monthlyLimit());
        $this->spendAgent(100);
        $this->assertNull(AiCostLimits::refusal(null), 'no limit');

        // empty on the screen again: .env
        AiCostLimits::save(['monthly_limit' => null]);
        config(['exment.ai_agent.monthly_cost_limit' => '7']);
        $this->assertSame(['limit' => 7.0, 'source' => AiCostLimits::SOURCE_ENV], AiCostLimits::monthlyLimit());
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT, AiCostLimits::refusal(null));

        // the other parts of the guard are kept
        AiGuard::saveLimits(1048576, 0, 0);
        AiCostLimits::save(['monthly_limit' => 3]);
        AiGuard::reset();
        $this->assertSame(1048576, AiGuard::settings()['limits']['site_bytes']);
        $this->assertSame(3.0, AiCostLimits::monthlyLimit()['limit']);
    }

    // ---------------------------------------------------------------- counted over every feature

    public function testEveryUseOfAiIsCounted(): void
    {
        $this->inAnotherMonth();
        $admin = $this->userId();
        $user = $this->userId(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->spendAgent(1.5, $admin);
        $this->spendFeature('ocr', 2.0, $admin);
        $this->spendFeature('chat', 0.5, $user);
        $this->spendFeature('chat', null, $user, 'llama3.1:8b');
        // the month before, and a run the AI of a person took (nothing paid by the server): not counted
        $this->spendAgent(50, $admin, 'claude-opus-5-5', Carbon::parse('2031-05-31 23:59:00'));
        $this->spendFeature('ocr', 50, $admin, 'claude-sonnet-5-5', Carbon::parse('2031-05-31 23:59:00'));
        AiAgentRun::start(['source' => AiAgentRun::SOURCE_BUTTON, 'mode' => AiAgentRun::MODE_MCP]);
        // the first second of the month is in it, the last second of the month before is not
        $this->spendFeature('chat', 0.25, $user, 'claude-sonnet-5-5', Carbon::parse('2031-06-01 00:00:00'));
        $this->spendFeature('chat', 9, $user, 'claude-sonnet-5-5', Carbon::parse('2031-05-31 23:59:59'));

        $this->assertEqualsWithDelta(4.25, AiCostLimits::spent(), 0.000001);
        $this->assertEqualsWithDelta(3.5, AiCostLimits::spent($admin), 0.000001);
        $this->assertEqualsWithDelta(0.75, AiCostLimits::spent($user), 0.000001);

        $usage = AiCostLimits::usage();
        $this->assertSame(5, $usage['total']['requests']);
        $this->assertEqualsWithDelta(4.25, $usage['total']['cost'], 0.000001);
        $this->assertSame(1, $usage['features'][AiCostLimits::FEATURE_AGENT]['requests']);
        $this->assertEqualsWithDelta(1.5, $usage['features'][AiCostLimits::FEATURE_AGENT]['cost'], 0.000001);
        $this->assertEqualsWithDelta(2.0, $usage['features'][AiCostLimits::FEATURE_OCR]['cost'], 0.000001);
        $this->assertSame(3, $usage['features'][AiCostLimits::FEATURE_CHAT]['requests']);
        $this->assertSame([$admin, $user], array_keys($usage['users']), 'the largest first');
        $this->assertFalse($usage['models']['llama3.1:8b']['priced']);
        $this->assertSame(500, $usage['models']['llama3.1:8b']['input']);
        $this->assertTrue($usage['models']['claude-opus-5-5']['priced']);

        // the limit counts all of them
        config(['exment.ai_agent.monthly_cost_limit' => 4.25]);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT, AiCostLimits::refusal(null));
        $this->assertTrue(AiAgents::monthlyLimitReached());
        config(['exment.ai_agent.monthly_cost_limit' => 4.26]);
        $this->assertNull(AiCostLimits::refusal(null));
        $this->assertFalse(AiAgents::monthlyLimitReached());
    }

    public function testAFailureAfterTheRequestWasSentIsCounted(): void
    {
        $this->inAnotherMonth();
        config(['exment.ai_agent.monthly_cost_limit' => 0]);
        $this->assertSame(['cost' => 0.0, 'requests' => 0, 'tokens' => 0], AiCostLimits::totals());

        // AI-OCR: never sent (not reached, no key): not counted
        foreach ([AiProviderException::CONNECTION, AiProviderException::NO_KEY, AiProviderException::BLOCKED_URL] as $reason) {
            $row = $this->startOcr(new FakeAiProvider([FakeAiProvider::fail($reason)]));
            $this->assertSame(AiFeatureRequest::FAILED, $row->status);
            $this->assertNull($row->usage, $reason);
        }
        $this->assertSame(0, AiCostLimits::totals()['requests']);

        // sent, then no answer in time: one request, no tokens (the service may count it)
        $row = $this->startOcr(new FakeAiProvider([FakeAiProvider::fail(AiProviderException::TIMEOUT, true)]));
        $this->assertSame(AiFeatureRequest::FAILED, $row->status);
        $this->assertSame(AiProviderException::TIMEOUT, $row->error_code);
        $usage = $row->usageArray();
        $this->assertSame('fake', $usage['provider'] ?? null);
        $this->assertSame(0, $usage['input_tokens'] ?? null);
        $this->assertSame(0, $usage['output_tokens'] ?? null);
        $this->assertSame(['cost' => 0.0, 'requests' => 1, 'tokens' => 0], AiCostLimits::totals());

        // an AI worker: never sent is not counted, sent is (its provider and model kept)
        Queue::fake();
        $agent = AiAgentUsers::create('AI agent (failures)');
        $record = $this->readableRow();
        $login = $this->login();
        $failed = function (array $step) use ($agent, $record, $login): AiAgentRun {
            AiProviders::fake(new FakeAiProvider([$step]));
            $run = AiAgents::request($record, intval($agent->base_user_id), $login);
            $this->assertSame(AiAgentRun::PENDING, $run->status, strval($run->reason));
            \Exceedone\Exment\Services\AiAgent\AiAgentRunner::run(intval($run->id));
            return $run->refresh();
        };
        $run = $failed(FakeAiProvider::fail(AiProviderException::CONNECTION));
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame(AiProviderException::CONNECTION, $run->reason);
        $this->assertNull($run->provider);
        $this->assertSame(1, AiCostLimits::totals()['requests']);

        $run = $failed(FakeAiProvider::fail(AiProviderException::TIMEOUT, true));
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame(AiProviderException::TIMEOUT, $run->reason);
        $this->assertSame('fake', $run->provider);
        $this->assertNotSame('', strval($run->model));
        $this->assertSame(['cost' => 0.0, 'requests' => 2, 'tokens' => 0], AiCostLimits::totals());

        // the limit of the requests counts them
        AiCostLimits::save(['site_requests' => 2]);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT, AiCostLimits::refusal(null));
        AiCostLimits::save(['site_requests' => 3]);
        $this->assertNull(AiCostLimits::refusal(null));
    }

    public function testWhatARunUsedBeforeItFailedIsKept(): void
    {
        $this->inAnotherMonth();
        config(['exment.ai_agent.monthly_cost_limit' => 0]);
        // a provider whose run fails after turns that used 700 + 70 tokens and 2 tool calls
        $provider = new class () implements \Exceedone\Exment\Services\Ai\AiProvider {
            public function name(): string
            {
                return 'fake';
            }

            public function run(\Exceedone\Exment\Services\Ai\AiRequest $request, ?callable $runTool = null): AiResponse
            {
                throw (new AiProviderException(AiProviderException::TIMEOUT, 'no answer in time'))
                    ->withUsage(new \Exceedone\Exment\Services\Ai\AiUsage(700, 70), 2, 'claude-sonnet-5-5', ['req_1']);
            }
        };

        // AI-OCR: the tokens and their cost are counted
        AiProviders::fake($provider);
        $request = AiProviders::request('system', 'read the document', [], null, ['model' => 'claude-sonnet-5-5', 'max_tool_calls' => 0]);
        $row = AiFeatureCall::start('ocr', $request, ['bytes' => 10], fn (AiResponse $response) => $response->text);
        $this->assertSame(AiFeatureRequest::FAILED, $row->status);
        $this->assertSame(AiProviderException::TIMEOUT, $row->error_code);
        $usage = $row->usageArray();
        $this->assertSame(700, $usage['input_tokens'] ?? null);
        $this->assertSame(70, $usage['output_tokens'] ?? null);
        $this->assertEqualsWithDelta(0.0021, floatval($usage['cost'] ?? 0), 0.000001);
        $totals = AiCostLimits::totals();
        $this->assertSame(1, $totals['requests']);
        $this->assertSame(770, $totals['tokens']);
        $this->assertEqualsWithDelta(0.0021, $totals['cost'], 0.000001);

        // an AI worker: the same in its run
        Queue::fake();
        $agent = AiAgentUsers::create('AI agent (midway)');
        AiProviders::fake($provider);
        $run = AiAgents::request($this->readableRow(), intval($agent->base_user_id), $this->login());
        $this->assertSame(AiAgentRun::PENDING, $run->status, strval($run->reason));
        \Exceedone\Exment\Services\AiAgent\AiAgentRunner::run(intval($run->id));
        $run->refresh();
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame(AiProviderException::TIMEOUT, $run->reason);
        $this->assertSame(700, intval($run->input_tokens));
        $this->assertSame(70, intval($run->output_tokens));
        $this->assertSame(2, intval($run->tool_calls));
        $this->assertSame('claude-sonnet-5-5', $run->model);
        $this->assertEqualsWithDelta(0.0021, floatval($run->cost), 0.000001);
        $totals = AiCostLimits::totals();
        $this->assertSame(2, $totals['requests']);
        $this->assertSame(1540, $totals['tokens']);
    }

    // ---------------------------------------------------------------- 80%: told once; 100%: stopped

    public function testTheWarningAt80AndTheStopAt100(): void
    {
        $this->inAnotherMonth();
        Notification::fake();
        // as a request of a person that used AI
        $this->login();
        config(['exment.ai_agent.monthly_cost_limit' => 10]);
        $subject80 = strval(exmtrans('ai_guard.cost.notify_80_subject', ['percent' => 85]));
        $subject100 = strval(exmtrans('ai_guard.cost.notify_100_subject'));
        $count = fn (string $subject) => NotifyNavbar::query()->where('notify_subject', $subject)->count();
        $users = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()
            ->whereIn('id', array_map('intval', (array)System::system_admin_users()))->get();
        $admins = $users->count();
        $mails = $users->filter(fn ($user) => strval($user->getValue('email')) !== '')->count();
        $this->assertGreaterThan(0, $admins);
        $this->assertGreaterThan(0, $mails);

        $this->spendAgent(7.9);
        AiCostLimits::afterUse();
        $this->assertSame(0, $count($subject80), 'below 80%');
        $this->assertSame('', \Exceedone\Exment\Controllers\AiGuardController::costBannerHtml());

        $this->spendFeature('chat', 0.6);
        AiCostLimits::afterUse();
        $this->assertSame($admins, $count($subject80));
        // the link once: in the mail template (page_url), never in the text
        foreach (NotifyNavbar::query()->where('notify_subject', $subject80)->pluck('notify_body') as $body) {
            $this->assertStringNotContainsString(admin_url('ai_guard'), strval($body));
            $this->assertStringContainsString(AiCostLimits::money(8.5), strval($body));
        }
        $this->assertTrue(getModelName(SystemTableName::MAIL_TEMPLATE)::withoutGlobalScopes()->where('value->mail_key_name', \Exceedone\Exment\Enums\MailKeyName::AI_COST_LIMIT)->exists(), 'the mail template');
        Notification::assertSentTimes(MailSendJob::class, $mails);
        AiCostLimits::afterUse();
        $this->assertSame($admins, $count($subject80), 'once a month');
        // another request that ended at once, and read the setting before it was written: not told twice
        $guard = (array)json_decode(strval(json_encode(System::ai_guard())), true);
        $guard[AiCostLimits::PART]['notified'] = [];
        System::ai_guard($guard);
        System::clearCache();
        AiCostLimits::reset();
        AiCostLimits::afterUse();
        $this->assertSame($admins, $count($subject80), 'told once when two requests end at once');
        $this->assertStringContainsString('ai-cost-banner-warning', \Exceedone\Exment\Controllers\AiGuardController::costBannerHtml());
        $this->assertNull(AiCostLimits::refusal(null), 'still allowed');

        $this->spendFeature('ocr', 1.5);
        AiCostLimits::afterUse();
        AiCostLimits::afterUse();
        $this->assertSame($admins, $count($subject100));
        Notification::assertSentTimes(MailSendJob::class, $mails * 2);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT, AiCostLimits::refusal(null));
        $this->assertStringContainsString('ai-cost-banner-reached', \Exceedone\Exment\Controllers\AiGuardController::costBannerHtml());

        // the next month: counted again from 0, told again
        Carbon::setTestNow(Carbon::parse('2031-07-02 09:00:00'));
        $this->assertNull(AiCostLimits::refusal(null));
        $this->spendAgent(9);
        AiCostLimits::afterUse();
        $this->assertSame($admins * 2, NotifyNavbar::query()->where('notify_subject', strval(exmtrans('ai_guard.cost.notify_80_subject', ['percent' => 90])))->count() + $count($subject80));
    }

    public function testPast100NewRequestsAreRefused(): void
    {
        Queue::fake();
        config(['exment.ai_agent.monthly_cost_limit' => 1]);
        $this->spendAgent(1.0);
        $refused = strval(exmtrans('ai_guard.cost.refused'));
        $this->assertSame($refused, AiFeatureCall::failureText(AiCostLimits::MONTHLY_LIMIT));

        // an AI worker: the work stays with a person, nothing queued
        $agent = AiAgentUsers::create('AI agent (cost)');
        $run = AiAgents::request($this->readableRow(), intval($agent->base_user_id), $this->login());
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT, $run->reason);
        Queue::assertNotPushed(AiAgentRunJob::class);

        // AI-OCR: nothing sent
        $fake = new FakeAiProvider([FakeAiProvider::answer('read')]);
        $row = $this->startOcr($fake);
        $this->assertSame(AiFeatureRequest::FAILED, $row->status);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT, $row->error_code);
        $this->assertSame(0, intval($row->bytes_sent));
        $this->assertCount(0, $fake->requests);

        // the chatbot: the words for the person, nothing sent
        System::byo_ai_chat_model('claude-sonnet-5-5');
        System::clearCache();
        System::clearRequestSession();
        $fake = new FakeAiProvider([FakeAiProvider::answer('hello')]);
        AiProviders::fake($fake);
        $this->post(admin_url('byo_ai_chat'), ['question' => 'hi'], static::AJAX)
            ->assertStatus(422)->assertJson(['result' => false, 'code' => AiCostLimits::MONTHLY_LIMIT, 'message' => $refused]);
        $this->assertCount(0, $fake->requests);

        // the limit raised: given again
        config(['exment.ai_agent.monthly_cost_limit' => AiCostLimits::MAX_AMOUNT]);
        $this->post(admin_url('byo_ai_chat'), ['question' => 'hi'], static::AJAX)->assertOk();
        $this->assertCount(1, $fake->requests);
    }

    public function testAWorkQueuedBeforeTheLimitIsNotGivenAfterIt(): void
    {
        $this->inAnotherMonth();
        config(['exment.ai_agent.monthly_cost_limit' => 1]);
        $this->spendAgent(1.0);
        $fake = new FakeAiProvider([FakeAiProvider::answer(['values' => []])]);
        AiProviders::fake($fake);
        $agent = AiAgentUsers::create('AI agent (queued)');
        $row = $this->readableRow();
        $run = AiAgentRun::start(['source' => AiAgentRun::SOURCE_PLUGIN, 'table_name' => TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL,
            'record_id' => $row->id, 'agent_user_id' => $agent->base_user_id, 'mode' => AiAgentRun::MODE_SERVER]);
        \Exceedone\Exment\Services\AiAgent\AiAgentRunner::run(intval($run->id));
        $run->refresh();
        $this->assertSame(AiAgentRun::FAILED, $run->status);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT, $run->reason);
        $this->assertCount(0, $fake->requests);
    }

    // ---------------------------------------------------------------- the limit of a person

    public function testTheMonthlyLimitOfAPerson(): void
    {
        $this->inAnotherMonth();
        $admin = $this->userId();
        $user = $this->userId(TestDefine::TESTDATA_USER_LOGINID_USER2);
        AiCostLimits::save(['user_monthly_limit' => 1.0]);
        $this->spendFeature('chat', 0.6, $admin);
        $this->assertNull(AiCostLimits::refusal($admin));
        $this->spendAgent(0.4, $admin);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT_USER, AiCostLimits::refusal($admin));
        $this->assertNull(AiCostLimits::refusal($user), 'the others go on');
        $this->assertNull(AiCostLimits::refusal(null));

        $this->login();
        $fake = new FakeAiProvider([FakeAiProvider::answer('read')]);
        $row = $this->startOcr($fake);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT_USER, $row->error_code);
        $this->assertSame(strval(exmtrans('ai_guard.cost.refused_user')), AiFeatureCall::failureText($row->error_code));
        $this->assertCount(0, $fake->requests);

        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $row = $this->startOcr($fake);
        $this->assertSame(AiFeatureRequest::COMPLETED, $row->status);
        $this->assertCount(1, $fake->requests);
    }

    // ---------------------------------------------------------------- the counts: also the models without a price

    public function testTheCountsStopTheModelsWithoutAPrice(): void
    {
        $this->inAnotherMonth();
        $admin = $this->userId();
        $user = $this->userId(TestDefine::TESTDATA_USER_LOGINID_USER2);
        config(['exment.ai_agent.monthly_cost_limit' => 30]);
        // a local LLM: no cost, never the limit of the cost
        $this->spendFeature('chat', null, $admin, 'llama3.1:8b');
        $this->spendFeature('chat', null, $admin, 'llama3.1:8b');
        $this->assertSame(['cost' => 0.0, 'requests' => 2, 'tokens' => 1100], AiCostLimits::totals());
        $this->assertNull(AiCostLimits::refusal($admin));

        // the requests of the site
        AiCostLimits::save(['site_requests' => 2]);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT, AiCostLimits::refusal($user));
        $this->assertSame(100, AiCostLimits::percent());
        AiCostLimits::save(['site_requests' => 3]);
        $this->assertNull(AiCostLimits::refusal($user));
        $this->assertSame(66, AiCostLimits::percent());

        // the tokens of the site (an AI worker counts its input, cache and output)
        $this->spendAgent(0, $user, 'llama3.1:8b');
        $this->assertSame(1100 + 1100, AiCostLimits::totals()['tokens']);
        AiCostLimits::save(['site_requests' => 0, 'site_tokens' => 2200]);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT, AiCostLimits::refusal(null));
        AiCostLimits::save(['site_tokens' => 0]);

        // the requests and the tokens of a person
        AiCostLimits::save(['user_requests' => 2]);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT_USER, AiCostLimits::refusal($admin));
        $this->assertNull(AiCostLimits::refusal($user));
        AiCostLimits::save(['user_requests' => 0, 'user_tokens' => 1100]);
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT_USER, AiCostLimits::refusal($admin));
        $this->assertSame(AiCostLimits::MONTHLY_LIMIT_USER, AiCostLimits::refusal($user));
        AiCostLimits::save(['user_tokens' => 1101]);
        $this->assertNull(AiCostLimits::refusal($admin));
        $this->assertNull(AiCostLimits::refusal($user));
    }

    // ---------------------------------------------------------------- the words of a use

    public function testAUseIsSaidAgainstEachOfItsLimits(): void
    {
        $locale = \App::getLocale();
        try {
            \App::setLocale('ja');
            $this->assertSame(
                '料金：$1.25 ／ $30.00・回数：5 回（上限なし）・トークン：1,100（上限なし）',
                AiCostLimits::describe(['cost' => 1.25, 'requests' => 5, 'tokens' => 1100], ['cost' => 30.0, 'requests' => 0, 'tokens' => 0])
            );
            $this->assertSame(
                '料金：$0.00（上限なし）・回数：2 回 ／ 2 回・トークン：1,100 ／ 50,000',
                AiCostLimits::describe(['cost' => 0.0, 'requests' => 2, 'tokens' => 1100], ['cost' => 0.0, 'requests' => 2, 'tokens' => 50000])
            );
            \App::setLocale('en');
            $this->assertSame(
                'cost: $1.25 / $30.00; requests: 5 (no limit); tokens: 1,100 (no limit)',
                AiCostLimits::describe(['cost' => 1.25, 'requests' => 5, 'tokens' => 1100], ['cost' => 30.0, 'requests' => 0, 'tokens' => 0])
            );
        } finally {
            \App::setLocale($locale);
        }
    }

    public function testThePercentOfTheUseIsThatOfTheNearestLimit(): void
    {
        $this->inAnotherMonth();
        config(['exment.ai_agent.monthly_cost_limit' => 30]);
        $this->spendFeature('chat', null, null, 'llama3.1:8b');
        $this->spendFeature('chat', null, null, 'llama3.1:8b');
        $this->assertSame(['key' => 'cost', 'percent' => 0], AiCostLimits::nearest());

        // the requests reached: the percent and the name of that limit, as the banner says
        AiCostLimits::save(['site_requests' => 2]);
        $this->assertSame(['key' => 'requests', 'percent' => 100], AiCostLimits::nearest());
        $this->assertSame(100, AiCostLimits::percent());
        $this->assertStringContainsString('ai-cost-banner-reached', \Exceedone\Exment\Controllers\AiGuardController::costBannerHtml());
        $html = \Exceedone\Exment\Controllers\AiGuardController::costUsageHtml();
        $this->assertStringContainsString(e(strval(exmtrans('ai_guard.cost.nearest', ['limit' => exmtrans('ai_guard.cost.limit_names.requests'), 'percent' => 100]))), $html);
        $this->assertStringContainsString(e(AiCostLimits::describe(AiCostLimits::totals(), AiCostLimits::siteLimits())), $html);

        // no limit at all
        config(['exment.ai_agent.monthly_cost_limit' => 0]);
        AiCostLimits::save(['site_requests' => 0]);
        $this->assertNull(AiCostLimits::nearest());
        $this->assertNull(AiCostLimits::percent());
        $this->assertStringContainsString(e(strval(exmtrans('ai_guard.cost.unlimited'))), \Exceedone\Exment\Controllers\AiGuardController::costUsageHtml());
    }

    // ---------------------------------------------------------------- the upgrade

    public function testASiteThatUsedAiKeepsNoLimit(): void
    {
        $this->inAnotherMonth();
        // .env decides: nothing saved
        config(['exment.ai_agent.monthly_cost_limit' => '5']);
        $this->spendAgent(0.1);
        $this->assertFalse(AiCostLimits::keepNoLimitForSitesThatUsedAi());
        $this->assertSame(AiCostLimits::SOURCE_ENV, AiCostLimits::monthlyLimit()['source']);

        // nothing set, the AI workers of the server used: no limit kept, the page suggests one
        config(['exment.ai_agent.monthly_cost_limit' => null]);
        $this->assertTrue(AiCostLimits::keepNoLimitForSitesThatUsedAi());
        $this->assertSame(['limit' => 0.0, 'source' => AiCostLimits::SOURCE_SCREEN], AiCostLimits::monthlyLimit());
        $this->assertStringContainsString('ai-cost-banner-unlimited', \Exceedone\Exment\Controllers\AiGuardController::costBannerHtml());
        // once: the screen decides now
        $this->assertFalse(AiCostLimits::keepNoLimitForSitesThatUsedAi());
    }

    // ---------------------------------------------------------------- one request; the prices

    public function testTheCapsOfOneRequestOnTheScreen(): void
    {
        $this->inAnotherMonth();
        config(['exment.ai_agent.max_cost_per_run' => 1.0, 'exment.ai_agent.max_output_tokens' => 16000]);
        $this->assertSame(1.0, AiCostLimits::maxCostPerRun());
        $this->assertSame(16000, AiCostLimits::maxOutputTokens());
        $request = AiCostLimits::cap(AiProviders::request('s', 'u'));
        $this->assertSame(1.0, $request->maxCost);
        $this->assertSame(16000, $request->maxOutputTokens);

        AiCostLimits::save(['max_cost_per_run' => 0.25, 'max_output_tokens' => 2000]);
        $this->assertSame(0.25, AiCostLimits::maxCostPerRun());
        $this->assertSame(2000, AiCostLimits::maxOutputTokens());
        $this->login();
        $fake = new FakeAiProvider([FakeAiProvider::answer('read')]);
        $this->startOcr($fake);
        $this->assertSame(0.25, $fake->requests[0]->maxCost);
        $this->assertSame(2000, $fake->requests[0]->maxOutputTokens);
    }

    public function testAModelWithoutAPriceIsCountedAndPricedOnTheScreen(): void
    {
        $this->inAnotherMonth();
        $this->login();
        $model = 'llama3.1:8b';
        $this->assertNull(AiProviders::prices($model));
        $row = $this->startOcr(new FakeAiProvider([FakeAiProvider::answer('read')]), $model);
        $this->assertSame(AiFeatureRequest::COMPLETED, $row->status);
        $this->assertNull($row->usageArray()['cost'], 'not known: no cost');
        $usage = AiCostLimits::usage();
        $this->assertSame(1, $usage['models'][$model]['requests']);
        $this->assertSame(1000, $usage['models'][$model]['input']);
        $this->assertSame(100, $usage['models'][$model]['output']);
        $this->assertFalse($usage['models'][$model]['priced']);
        $this->assertEqualsWithDelta(0.0, AiCostLimits::spent(), 0.000001);

        // a price on the screen: counted from then on
        AiCostLimits::save(['prices' => [$model => ['input' => 1.0, 'output' => 2.0], 'bad model!' => ['input' => 1, 'output' => 1]]]);
        $this->assertSame([$model], array_keys(AiCostLimits::settings()['prices']));
        $this->assertSame(['input' => 1.0, 'output' => 2.0], AiCostLimits::pricesOf($model));
        $row = $this->startOcr(new FakeAiProvider([FakeAiProvider::answer('read')]), $model);
        $this->assertEqualsWithDelta(0.0012, floatval($row->usageArray()['cost']), 0.0000001);
        $this->assertEqualsWithDelta(0.0012, AiCostLimits::spent(), 0.0000001);

        // a model the settings know keeps its price
        $this->assertSame(4.0, AiCostLimits::pricesOf('claude-opus-5-5')['input'] ?? null);
    }

    public function testTheCapOfTheCostOfOneRequestCountsAPriceOfTheScreen(): void
    {
        $this->inAnotherMonth();
        $this->login();
        $model = 'llama3.1:8b';
        AiCostLimits::save(['max_cost_per_run' => 0.001]);
        // no price: the cost is not known, the cap of the cost has nothing to count
        $row = $this->startOcr(new FakeAiProvider([FakeAiProvider::answer('read')]), $model);
        $this->assertSame(AiFeatureRequest::COMPLETED, $row->status);
        $this->assertNull($row->usageArray()['cost']);

        // a price on the screen: 1,000 in and 100 out are 0.0012, over the cap of one request
        AiCostLimits::save(['prices' => [$model => ['input' => 1.0, 'output' => 2.0]]]);
        $fake = new FakeAiProvider([FakeAiProvider::answer('read')]);
        $row = $this->startOcr($fake, $model);
        $this->assertSame(0.001, $fake->requests[0]->maxCost);
        $this->assertSame(AiFeatureRequest::FAILED, $row->status);
        $this->assertSame(AiFeatureCall::NOT_READ, $row->error_code);
        $this->assertEqualsWithDelta(0.0012, floatval($row->usageArray()['cost']), 0.0000001, 'what was used is still counted');

        // a cap above it: answered, the same cost
        AiCostLimits::save(['max_cost_per_run' => 0.01]);
        $row = $this->startOcr(new FakeAiProvider([FakeAiProvider::answer('read')]), $model);
        $this->assertSame(AiFeatureRequest::COMPLETED, $row->status);
        $this->assertEqualsWithDelta(0.0012, floatval($row->usageArray()['cost']), 0.0000001);
    }

    public function testThePageSaysTheModelsWithoutAPrice(): void
    {
        $this->inAnotherMonth();
        config(['exment.ai_agent.monthly_cost_limit' => 10]);
        $banner = fn () => \Exceedone\Exment\Controllers\AiGuardController::costBannerHtml();
        $models = fn () => \Exceedone\Exment\Controllers\AiGuardController::costUnpricedModels();
        // the model of the settings has a price
        $this->assertSame([], $models());
        $this->assertStringNotContainsString('ai-cost-banner-no-price', $banner());

        // the chatbot with a model the settings do not know
        System::byo_ai_chat_model('some-model-1');
        System::clearCache();
        $this->assertSame(['some-model-1'], $models());
        $this->assertStringContainsString('ai-cost-banner-no-price', $banner());
        $this->assertStringContainsString(strval(exmtrans('ai_guard.cost.banner_no_price', ['models' => 'some-model-1'])), html_entity_decode($banner(), ENT_QUOTES));

        // no limit of the cost: nothing to say about it
        AiCostLimits::save(['monthly_limit' => 0]);
        $this->assertStringNotContainsString('ai-cost-banner-no-price', $banner());
        AiCostLimits::save(['monthly_limit' => 10]);
        $this->assertStringContainsString('ai-cost-banner-no-price', $banner());

        // a price on the screen (0 for a model that is free): counted, nothing to say
        AiCostLimits::save(['prices' => ['some-model-1' => ['input' => 0, 'output' => 0]]]);
        $this->assertSame([], $models());
        $this->assertStringNotContainsString('ai-cost-banner-no-price', $banner());
    }

    // ---------------------------------------------------------------- the page

    public function testThePage(): void
    {
        $admin = $this->userId();
        $this->spendAgent(1.25, $admin);
        $this->spendFeature('chat', null, $admin, 'local-model');
        $this->login();
        $this->get(admin_url('ai_guard'))->assertOk()
            ->assertSee(exmtrans('ai_guard.cost.header'))
            ->assertSee('ai-cost-banner-default', false)
            ->assertSee(exmtrans('ai_guard.cost.usage_header'))
            ->assertSee(exmtrans('ai_guard.cost.estimate'))
            ->assertSee('data-ai-cost-usage', false)
            ->assertSee('local-model');

        // a wrong number: nothing saved
        $base = ['clients_unknown' => AiGuard::UNKNOWN_REFUSE];
        $this->post(admin_url('ai_guard'), $base + ['cost_monthly_limit' => '-1', 'cost_user_monthly_limit' => '0'])->assertRedirect()->assertSessionHasErrors('cost_monthly_limit');
        $this->post(admin_url('ai_guard'), $base + ['cost_monthly_limit' => '10', 'cost_site_requests' => '1.5'])->assertRedirect()->assertSessionHasErrors('cost_site_requests');
        AiCostLimits::reset();
        $this->assertNull(AiCostLimits::settings()['monthly_limit']);

        $this->post(admin_url('ai_guard'), $base + [
            'cost_monthly_limit' => '25',
            'cost_user_monthly_limit' => '2.5',
            'cost_max_cost_per_run' => '',
            'cost_max_output_tokens' => '4000',
            'cost_site_requests' => '500',
            'cost_user_tokens' => '100000',
            'cost_prices' => [['model' => 'local-model', 'input' => '0.5', 'output' => '1'], ['model' => '', 'input' => '1', 'output' => '1']],
        ])->assertRedirect();
        AiCostLimits::reset();
        $settings = AiCostLimits::settings();
        $this->assertSame(25.0, $settings['monthly_limit']);
        $this->assertSame(2.5, $settings['user_monthly_limit']);
        $this->assertNull($settings['max_cost_per_run']);
        $this->assertSame(4000, $settings['max_output_tokens']);
        $this->assertSame(500, $settings['site_requests']);
        $this->assertSame(0, $settings['site_tokens']);
        $this->assertSame(100000, $settings['user_tokens']);
        $this->assertSame(['local-model' => ['input' => 0.5, 'output' => 1.0]], $settings['prices']);
        $this->assertSame(AiCostLimits::SOURCE_SCREEN, AiCostLimits::monthlyLimit()['source']);
        $this->get(admin_url('ai_guard'))->assertOk()->assertDontSee('ai-cost-banner-default', false);
    }
}
