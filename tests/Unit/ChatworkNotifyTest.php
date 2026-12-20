<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Jobs\ChatworkSendJob;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\NotifyTarget;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Chatwork\Chatwork;
use Exceedone\Exment\Services\Chatwork\ChatworkClient;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Notify\NotifyRunner;
use Exceedone\Exment\Services\NotifyService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The notifications to Chatwork, with HTTP fakes only (the address of the API is a .invalid
 * host): the message to the room (the notation, the escaping, the mentions), the token of the
 * notification or of the site, kept encrypted, the tries, the wait on 429 and the bell when it
 * is not sent, and nothing while the feature is off.
 */
class ChatworkNotifyTest extends UnitTestBase
{
    protected const API = 'https://api.chatwork.invalid/v2';
    protected const SITE_TOKEN = 'site-token-0123456789abcdef';
    protected const NOTIFY_TOKEN = 'notify-token-fedcba9876543210';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        // the bells are read as the administrator (they go to the system administrators)
        $this->be(LoginUser::find(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config([
            'exment.chatwork.api_url' => static::API,
            // the fake host does not resolve: allowed by name, as an administrator allows a host
            'exment.notify_webhook_allow_hosts' => 'api.chatwork.invalid',
            'exment.notify_webhook_retry_seconds' => [0, 0],
            'exment.chatwork.sync_max_wait' => 0,
            'exment.notify_mode' => NotifyRunner::SYNC,
            'queue.default' => 'sync',
        ]);
        \DB::beginTransaction();
        $this->useFeature(true);
        System::system_chatwork_api_token(static::SITE_TOKEN);
        System::system_chatwork_user_column(null);
        System::clearCache();
    }

    protected function tearDown(): void
    {
        \DB::rollBack();
        config(['exment.notify_mode' => 'auto']);
        System::clearCache();
        parent::tearDown();
    }

    protected function useFeature(bool $on): void
    {
        Features::save([Features::CHATWORK_NOTIFY => ['enabled' => $on]]);
        System::clearRequestSession();
    }

    protected function fakeOk(): void
    {
        Http::fake([static::API . '/*' => Http::response(['message_id' => '1'], 200)]);
    }

    public function testAMessageToTheRoomWithTheTokenOfTheSite(): void
    {
        $this->fakeOk();
        $job = NotifyService::notifyChatwork(
            ['subject' => 'Subject 1', 'body' => "Line A\nLine B\n\n\n\nPara 2", 'url' => 'https://exment.test/admin/data/x/1'],
            ['chatwork_room_id' => '123456']
        );
        $this->assertInstanceOf(ChatworkSendJob::class, $job);
        $this->assertNull($job->token, 'the site token is not carried by the job');

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            return $request->url() === static::API . '/rooms/123456/messages'
                && $request->method() === 'POST'
                && $request->hasHeader(ChatworkClient::HEADER_TOKEN, static::SITE_TOKEN)
                && str_contains(strval($request->header('Content-Type')[0] ?? ''), 'application/x-www-form-urlencoded')
                && $request['body'] === "[info][title]Subject 1[/title]Line A\nLine B\n\nPara 2\n\nhttps://exment.test/admin/data/x/1[/info]";
        });
    }

    public function testTheTokenOfTheNotificationIsUsedAndKeptEncrypted(): void
    {
        $this->fakeOk();
        $table = CustomTable::getEloquent('custom_value_edit_all');
        $userModel = getModelName(SystemTableName::USER);
        $admin = $userModel::withoutGlobalScopes()->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'user_code'), 'admin')->first();
        \Auth::guard('admin')->login(LoginUser::where('base_user_id', $admin->id)->first());

        $notify = new Notify();
        $notify->notify_view_name = 'chatwork_test';
        $notify->target_id = $table->id;
        $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $notify->mail_template_id = 6;
        $notify->active_flg = 1;
        $notify->trigger_settings = ['notify_saved_trigger' => ['created']];
        $notify->action_settings = [[
            'notify_action' => NotifyAction::CHATWORK,
            'chatwork_room_id' => '42',
            'chatwork_api_token' => static::NOTIFY_TOKEN,
        ]];
        $notify->save();

        $stored = strval(Notify::findOrFail(intval($notify->id))->action_settings[0]['chatwork_api_token']);
        $this->assertStringNotContainsString(static::NOTIFY_TOKEN, $stored);
        $this->assertTrue(Chatwork::isEncryptedToken($stored));
        $this->assertSame(static::NOTIFY_TOKEN, Chatwork::tokenOf($stored));
        // saved again: not encrypted twice
        $notify = Notify::findOrFail(intval($notify->id));
        $notify->active_flg = 1;
        $notify->save();
        $this->assertSame(static::NOTIFY_TOKEN, Chatwork::tokenOf(strval(Notify::findOrFail(intval($notify->id))->action_settings[0]['chatwork_api_token'])));

        System::clearCache();
        $record = $table->getValueModel()->setValue('text', 'chatwork_record');
        $record->save();

        Http::assertSent(function (Request $request) {
            return $request->url() === static::API . '/rooms/42/messages'
                && $request->hasHeader(ChatworkClient::HEADER_TOKEN, static::NOTIFY_TOKEN)
                && str_starts_with(strval($request['body']), '[info]');
        });
    }

    public function testTheTextOfTheUsersCannotBreakTheNotation(): void
    {
        $message = Chatwork::message('[/title][toall]', "a [/info] b [To:1] c [ code ] d [x] e [1]", null);
        // the tags of the message are the ones it made
        $this->assertSame(1, substr_count($message, '[info]'));
        $this->assertSame(1, substr_count($message, '[/info]'));
        $this->assertSame(1, substr_count($message, '[title]'));
        $this->assertSame(1, substr_count($message, '[/title]'));
        $this->assertStringNotContainsString('[toall]', $message);
        $this->assertStringNotContainsString('[To:1]', $message);
        $this->assertStringNotContainsString('[x]', $message);
        // a "[" before a number is left as it is
        $this->assertStringContainsString('[1]', $message);
        // it reads as it was, without the zero width spaces
        $this->assertStringContainsString('a [/info] b [To:1] c [ code ]', str_replace("\u{200B}", '', $message));

        // an HTML body loses its tags
        $this->assertSame("A\nB & C", Chatwork::plainText('<p>A</p><p>B &amp; C</p>'));

        // at most 65535 characters, the end kept
        $long = Chatwork::message('S', str_repeat('a', 70000), 'https://exment.test/x');
        $this->assertLessThanOrEqual(Chatwork::MAX_BODY, mb_strlen($long));
        $this->assertStringEndsWith("https://exment.test/x[/info]", $long);
    }

    public function testTheUsersWithAChatworkIdAreMentioned(): void
    {
        $column = CustomColumn::getEloquent('user_code', SystemTableName::USER);
        $this->assertNotNull($column);
        System::system_chatwork_user_column($column->id);
        System::clearCache();

        $userModel = getModelName(SystemTableName::USER);
        $admin = $userModel::withoutGlobalScopes()->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'user_code'), 'admin')->first();
        $other = $userModel::withoutGlobalScopes()->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'user_code'), '!=', 'admin')->first();
        // in memory only: the Chatwork account id of the user
        $admin->setValue('user_code', '4242');
        $other->setValue('user_code', 'not-a-number');

        $targets = [NotifyTarget::getModelAsUser($admin), NotifyTarget::getModelAsUser($other), NotifyTarget::getModelAsUser($admin)];
        $this->assertSame('4242', $targets[0]->chatwork_id());
        $mentions = (new Notify())->getChatworkMentions($targets);
        $this->assertCount(1, $mentions, 'a number only, once');
        $this->assertSame('4242', $mentions[0]['id']);

        $this->fakeOk();
        NotifyService::notifyChatwork(['subject' => 'S', 'body' => 'B', 'chatwork_mentions' => $mentions], ['chatwork_room_id' => '7']);
        $name = strval($admin->getLabel());
        Http::assertSent(function (Request $request) use ($name) {
            $body = strval($request['body']);
            return str_starts_with($body, '[To:4242] ' . exmtrans('notify.chatwork_mention_name', ['name' => Chatwork::escape($name)]) . "\n[info]");
        });

        // the target of the notification is offered for Chatwork while the column is set
        $this->assertSame(['get_user' => true], NotifyAction::getColumnGettingOptions(NotifyAction::CHATWORK));
        System::system_chatwork_user_column(null);
        System::clearCache();
        $this->assertSame([], NotifyAction::getColumnGettingOptions(NotifyAction::CHATWORK));
    }

    public function testTooManyRequestsWaitsAndTriesAgain(): void
    {
        // without a worker: a limit that ends within sync_max_wait is waited for
        config(['exment.chatwork.sync_max_wait' => 2]);
        Http::fake([
            static::API . '/*' => Http::sequence()
                ->push(['errors' => ['Rate limit for message posting per room exceeded.']], 429, ['x-ratelimit-reset' => strval(time() + 1)])
                ->push(['message_id' => '2'], 200),
        ]);
        $before = NotifyNavbar::query()->count();
        NotifyService::notifyChatwork(['subject' => 'S', 'body' => 'B'], ['chatwork_room_id' => '9']);
        Http::assertSentCount(2);
        $this->assertSame($before, NotifyNavbar::query()->count(), 'sent at the second try: no bell');

        $this->assertSame(5, ChatworkClient::waitOf('1000005', 1000000));
        $this->assertSame(1, ChatworkClient::waitOf('999999', 1000000));
        $this->assertSame(ChatworkClient::MAX_WAIT, ChatworkClient::waitOf('9999999999', 1000000));
        $this->assertNull(ChatworkClient::waitOf(null));
    }

    public function testNotSentAtLastIsABellWithoutTheToken(): void
    {
        Http::fake([static::API . '/*' => Http::response(['errors' => ['boom']], 500)]);
        $before = NotifyNavbar::query()->count();
        NotifyService::notifyChatwork(['subject' => 'S', 'body' => 'B'], ['chatwork_room_id' => '99']);
        // without a worker: 2 tries (a worker tries 3 times)
        Http::assertSentCount(ChatworkSendJob::SYNC_TRIES);
        $this->assertGreaterThan($before, NotifyNavbar::query()->count(), 'a bell');
        $bell = NotifyNavbar::query()->orderByDesc('id')->first();
        $this->assertStringContainsString('99', strval($bell->notify_body ?? ''));
        $this->assertStringNotContainsString(static::SITE_TOKEN, strval($bell->notify_body ?? ''));
    }

    public function testWithoutAWorkerALongLimitIsNotWaitedFor(): void
    {
        config(['exment.chatwork.sync_max_wait' => 3]);
        Http::fake([
            static::API . '/*' => Http::sequence()
                ->push(['errors' => ['Rate limit exceeded.']], 429, ['x-ratelimit-reset' => strval(time() + 60)])
                ->push(['message_id' => '3'], 200),
        ]);
        $before = NotifyNavbar::query()->count();
        $start = microtime(true);
        NotifyService::notifyChatwork(['subject' => 'S', 'body' => 'B'], ['chatwork_room_id' => '77']);
        $this->assertLessThan(3, microtime(true) - $start, 'the page does not wait for a limit of a minute');
        Http::assertSentCount(1);
        $this->assertGreaterThan($before, NotifyNavbar::query()->count(), 'given up at once: a bell');
        $bell = NotifyNavbar::query()->orderByDesc('id')->first();
        $this->assertStringContainsString('77', strval($bell->notify_body ?? ''));
        $this->assertStringContainsString('429', strval($bell->notify_body ?? ''));
    }

    public function testWithoutAWorkerARequestHasAShortTimeoutAndOneMoreTry(): void
    {
        /** @var \ArrayObject<int, array<mixed>> $options */
        $options = new \ArrayObject();
        Http::fake(function (Request $request, array $opts) use ($options) {
            $options[] = $opts;
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
        });
        $before = NotifyNavbar::query()->count();
        NotifyService::notifyChatwork(['subject' => 'S', 'body' => 'B'], ['chatwork_room_id' => '66']);
        $this->assertCount(ChatworkSendJob::SYNC_TRIES, $options, 'not reached: one more try only');
        $this->assertEquals(ChatworkSendJob::SYNC_TIMEOUT, $options[0]['timeout'] ?? null);
        $this->assertEquals(ChatworkSendJob::SYNC_CONNECT_TIMEOUT, $options[0]['connect_timeout'] ?? null);
        $this->assertGreaterThan($before, NotifyNavbar::query()->count(), 'a bell');

        // a setting cannot make it long
        config(['exment.chatwork.sync_timeout' => 600]);
        $options->exchangeArray([]);
        NotifyService::notifyChatwork(['subject' => 'S', 'body' => 'B'], ['chatwork_room_id' => '66']);
        $this->assertEquals(10, $options[0]['timeout'] ?? null);
    }

    public function testAWorkerKeepsItsTimeoutAndWaitsForTheLimit(): void
    {
        /** @var \ArrayObject<int, array<mixed>> $options */
        $options = new \ArrayObject();
        Http::fake(function (Request $request, array $opts) use ($options) {
            $options[] = $opts;
            return Http::response(['errors' => ['Rate limit exceeded.']], 429, ['x-ratelimit-reset' => strval(time() + 120)]);
        });
        $job = new ChatworkSendJob('55', 'B', null, null);
        /** @var \Illuminate\Contracts\Queue\Job&\Mockery\MockInterface $queueJob */
        $queueJob = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $queueJob->shouldReceive('getConnectionName')->andReturn('database');
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('release')->once()->with(\Mockery::on(fn ($delay) => $delay >= 110 && $delay <= 120));
        $job->setJob($queueJob);
        $before = NotifyNavbar::query()->count();

        $job->handle();

        $this->assertCount(1, $options);
        $this->assertEquals(ChatworkClient::TIMEOUT, $options[0]['timeout'] ?? null);
        $this->assertEquals(ChatworkClient::CONNECT_TIMEOUT, $options[0]['connect_timeout'] ?? null);
        $this->assertSame(3, $job->tries);
        $this->assertSame($before, NotifyNavbar::query()->count(), 'released to try later: no bell yet');
    }

    public function testAClientErrorIsNotTriedAgain(): void
    {
        Http::fake([static::API . '/*' => Http::response(['errors' => ['Invalid API token']], 401)]);
        NotifyService::notifyChatwork(['subject' => 'S', 'body' => 'B'], ['chatwork_room_id' => '5']);
        Http::assertSentCount(1);
    }

    public function testAnAddressNotAllowedIsNotPosted(): void
    {
        config(['exment.chatwork.api_url' => 'https://127.0.0.1/v2']);
        $this->fakeOk();
        NotifyService::notifyChatwork(['subject' => 'S', 'body' => 'B'], ['chatwork_room_id' => '5']);
        Http::assertNothingSent();
    }

    public function testNothingWhileTheFeatureIsOffOrWithoutARoomOrAToken(): void
    {
        $this->fakeOk();
        $this->assertArrayHasKey(NotifyAction::CHATWORK, NotifyAction::selectOptions());
        $this->assertTrue(NotifyAction::isChatMessage(NotifyAction::CHATWORK));
        $this->assertFalse(NotifyAction::isUserTarget(NotifyAction::CHATWORK));

        $this->assertNull(NotifyService::notifyChatwork(['subject' => 'S'], ['chatwork_room_id' => '']));

        System::system_chatwork_api_token(null);
        System::clearCache();
        $this->assertNull(NotifyService::notifyChatwork(['subject' => 'S'], ['chatwork_room_id' => '5']), 'no token');

        $this->useFeature(false);
        $this->assertArrayNotHasKey(NotifyAction::CHATWORK, NotifyAction::selectOptions());
        $this->assertNull(NotifyService::notifyChatwork(['subject' => 'S'], ['chatwork_room_id' => '5', 'chatwork_api_token' => static::NOTIFY_TOKEN]));
        Http::assertNothingSent();
    }

    public function testTheTokenOfTheSiteIsKeptEncrypted(): void
    {
        $raw = strval(\DB::table('systems')->where('system_name', 'system_chatwork_api_token')->value('system_value'));
        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString(static::SITE_TOKEN, $raw);
        $this->assertSame(static::SITE_TOKEN, System::system_chatwork_api_token());
    }
}
