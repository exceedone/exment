<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Jobs\MailSendJob;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\MailFailedContent;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Notifications\Mail\MailChannel;
use Exceedone\Exment\Notifications\Mail\MailHistory;
use Exceedone\Exment\Notifications\Mail\MailInfo;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Exceedone\Exment\Services\MailQueue\FailedMails;
use Exceedone\Exment\Services\MailQueue\QueueStatus;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/**
 * The page "Failed mails and queue": only the system administrators, only when the feature is
 * used; the failed mails of the send log (kept encrypted to be sent again, the address masked as
 * in the logs), the filters, "Send again" (one, the chosen ones; who and when kept), and the state
 * of the queue (the jobs waiting, the failed jobs with "Retry" and "Forget"). No mail goes out:
 * the mailer is "log", and the sending is faked.
 */
class MailQueuePageTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    public const TO = 'mq-to@example.com';

    /** @var string[] files written on the disk of the attachments */
    protected array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        config(['mail.default' => 'log', 'mail.from.address' => 'exment-from@example.com']);
        config(['cache.default' => 'array']);
        config(['queue.default' => 'sync']);
        LogPrivacy::$storeInput = false;
        $this->useFeature(true);
        $this->forgetNotices();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \Storage::disk(Define::DISKNAME_ADMIN)->delete($file);
        }
        LogPrivacy::$storeInput = null;
        $this->forgetNotices();
        Features::reset();
        parent::tearDown();
    }

    protected function forgetNotices(): void
    {
        foreach (collect(System::system_admin_users())->push(TestDefine::TESTDATA_USER_LOGINID_ADMIN) as $id) {
            Cache::forget(MailSendJob::NOTICE_CACHE_PREFIX . $id);
        }
    }

    protected function useFeature(bool $enabled): void
    {
        $settings = Features::settings();
        $settings[FailedMails::FEATURE] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
    }

    protected function login(string $loginId): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        return $user;
    }

    /**
     * A mail that failed after its tries, as the queue worker leaves it.
     *
     * @param array<int, array{path: string, filename: string}> $attachments
     * @return \Exceedone\Exment\Model\CustomValue the row "failed" of the send log
     */
    protected function failMail(string $subject, ?MailHistory $history = null, array $attachments = [])
    {
        $mailInfo = (new MailInfo())
            ->setFrom('exment-from@example.com')
            ->setTo([static::TO])
            ->setSubject($subject)
            ->setBody('the body of ' . $subject)
            ->setBodyType('text/plain');
        if (count($attachments) > 0) {
            $mailInfo->setAttachments($attachments);
        }
        $job = (new MailSendJob(TestDefine::TESTDATA_USER_LOGINID_ADMIN))
            ->setMailInfo($mailInfo)
            ->setMailHistory($history ?? new MailHistory());
        $job->failed(new \RuntimeException('Connection refused by smtp.example.com'));

        $log = $this->logs($subject)->first();
        $this->assertNotNull($log, 'the row "failed" of ' . $subject);
        return $log;
    }

    /**
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    protected function logs(string $subject)
    {
        return getModelName(SystemTableName::MAIL_SEND_LOG)::query()
            ->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::MAIL_SEND_LOG, 'mail_subject'), $subject)
            ->orderBy('id')
            ->get();
    }

    protected function contentOf(int $logId): ?MailFailedContent
    {
        return MailFailedContent::query()->where('mail_send_log_id', $logId)->orderByDesc('id')->first();
    }

    public function testTheFeatureIsOffByDefault(): void
    {
        $settings = Features::settings();
        unset($settings[FailedMails::FEATURE]);
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
        $this->assertFalse(Features::enabled(FailedMails::FEATURE));

        // off: the pages are not found, and no mail is kept
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_url('mail_queue'))->assertNotFound();
        $this->post(admin_urls('mail_queue', 'resend'), ['id' => 1])->assertNotFound();
        $this->post(admin_urls('mail_queue', 'failed_jobs', 'forget'), ['id' => 1])->assertNotFound();
        $log = $this->failMail('mq off ' . uniqid());
        $this->assertNull($this->contentOf($log->id));
        $this->assertSame(FailedMails::REASON_NOT_KEPT, FailedMails::unavailable(null));
        $this->assertTrue(Features::hidesSystemMenu('mail_queue'));
    }

    public function testAFailedMailIsRecordedWhenItCannotBeEncrypted(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.driver' => 'database']);
        Queue::fake();
        // the service of the keys of the columns not reached: the mail cannot be encrypted (ISS00152)
        $before = [config('exment.data_key_provider'), config('exment.data_encryption_keys')];
        config(['exment.data_key_provider' => 'somewhere']);
        \Exceedone\Exment\Services\Encryption\DataKeys::reset();
        try {
            $subject = 'mq no key ' . uniqid();
            $log = $this->failMail($subject);
            $content = $this->contentOf($log->id);
            // the record is kept all the same, without the mail
            $this->assertNotNull($content);
            $this->assertNull($content->content);
            $this->assertSame(FailedMails::REASON_NO_KEY, $content->reason);
            $this->assertSame(FailedMails::REASON_NO_KEY, FailedMails::unavailable($content));
        } finally {
            config(['exment.data_key_provider' => $before[0], 'exment.data_encryption_keys' => $before[1]]);
            \Exceedone\Exment\Services\Encryption\DataKeys::reset();
        }
    }

    public function testAFailedMailIsKeptEncrypted(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.driver' => 'database']);
        Queue::fake();
        $subject = 'mq kept ' . uniqid();
        $log = $this->failMail($subject);
        $this->assertSame(MailChannel::RESULT_FAILED, $log->getValue('send_result'));

        $content = $this->contentOf($log->id);
        $this->assertNotNull($content);
        $this->assertSame(3, $content->tries, 'the tries of the job through a worker');
        $this->assertNull($content->reason);
        // encrypted: the body is not in the database as it is
        $this->assertStringNotContainsString('the body of', strval($content->content));
        $mail = $content->mail();
        $this->assertIsArray($mail);
        $this->assertSame('the body of ' . $subject, $mail['body']);
        $this->assertSame([static::TO], $mail['to']);
        $this->assertNull(FailedMails::unavailable($content));

        // kept for keepDays() days only
        $content->forceFill(['created_at' => now()->subDays(FailedMails::keepDays() + 1)])->save();
        $this->assertSame(1, FailedMails::prune());
        $content->refresh();
        $this->assertNull($content->content);
        $this->assertSame(FailedMails::REASON_EXPIRED, FailedMails::unavailable($content));
    }

    public function testAMailWithoutItsBodyIsNotKept(): void
    {
        // a security mail (the send log keeps no body)
        $log = $this->failMail('mq no body ' . uniqid(), (new MailHistory())->setHistoryBody(false));
        $content = $this->contentOf($log->id);
        $this->assertNotNull($content);
        $this->assertSame(1, $content->tries, 'sent at once (sync)');
        $this->assertNull($content->content);
        $this->assertSame(FailedMails::REASON_NO_BODY, FailedMails::unavailable($content));

        // the log setting "no body"
        System::mail_log_no_body(true);
        System::clearRequestSession();
        $log = $this->failMail('mq log no body ' . uniqid());
        $this->assertSame(FailedMails::REASON_NO_BODY, FailedMails::unavailable($this->contentOf($log->id)));
    }

    public function testThePageListsTheFailedMailsMasked(): void
    {
        $subject = 'mq list ' . uniqid();
        $this->failMail($subject);
        $noBody = 'mq list no body ' . uniqid();
        $this->failMail($noBody, (new MailHistory())->setHistoryBody(false));

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $page = $this->get(admin_url('mail_queue'))->assertOk();
        $page->assertSee('mail-queue-table', false);
        $page->assertSee($subject);
        $page->assertSee('Connection refused');
        // the address masked as in the logs
        $page->assertDontSee(static::TO);
        $page->assertSee(LogPrivacy::MASK . '@' . LogPrivacy::MASK);
        $page->assertSee('mail-queue-resend', false);
        // the one that cannot be sent again says why
        $page->assertSee($noBody);
        $page->assertSee(FailedMails::unavailableText(FailedMails::REASON_NO_BODY));
        // the queue: none (sync)
        $page->assertSee('QUEUE_CONNECTION=sync');
        $page->assertSee('mail-queue-worker-unused', false);

        // the logs keep the input: the address as it is
        LogPrivacy::$storeInput = true;
        $this->get(admin_url('mail_queue'))->assertOk()->assertSee(static::TO);
    }

    public function testTheFilters(): void
    {
        $template = getModelName(SystemTableName::MAIL_TEMPLATE)::query()->first();
        $this->assertNotNull($template);

        $old = 'mq old ' . uniqid();
        $log = $this->failMail($old);
        $log->setValue('send_datetime', '2020-01-15 10:00:00')->save();
        $withTemplate = 'mq template ' . uniqid();
        $this->failMail($withTemplate, (new MailHistory())->setMailTemplate($template));

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->get(admin_urls_query('mail_queue', ['from' => '2020-01-01', 'to' => '2020-01-31']))
            ->assertOk()->assertSee($old)->assertDontSee($withTemplate);
        $this->get(admin_urls_query('mail_queue', ['template' => $template->id]))
            ->assertOk()->assertSee($withTemplate)->assertDontSee($old);
        // a date that is not one: no filter
        $this->get(admin_urls_query('mail_queue', ['from' => '2020-13-45']))
            ->assertOk()->assertSee($old)->assertSee($withTemplate);
    }

    public function testSendAgainQueuesTheSameMail(): void
    {
        $admin = $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $subject = 'mq resend ' . uniqid();
        $log = $this->failMail($subject);

        Notification::fake();
        $this->post(admin_urls('mail_queue', 'resend'), ['id' => $log->id])->assertRedirect();

        Notification::assertSentOnDemandTimes(MailSendJob::class, 1);
        Notification::assertSentOnDemand(MailSendJob::class, function (MailSendJob $job) use ($subject) {
            $message = $job->toMail(null);
            return $message->getSubject() === $subject
                && $message->getTo() === [static::TO]
                && $message->getBody() === 'the body of ' . $subject
                && $message->getBodyType() === 'text/plain';
        });

        // who sent it again and when; the mail is no longer kept
        $content = $this->contentOf($log->id);
        $this->assertNotNull($content);
        $this->assertSame(strval($admin->getUserId()), $content->resent_by);
        $this->assertNotNull($content->resent_at);
        $this->assertNull($content->content);
        $this->assertSame(FailedMails::REASON_RESENT, FailedMails::unavailable($content));
        $this->get(admin_url('mail_queue'))->assertOk()->assertSee('mail-queue-resent', false);

        // a second click sends nothing
        $this->post(admin_urls('mail_queue', 'resend'), ['id' => $log->id])->assertRedirect();
        Notification::assertSentOnDemandTimes(MailSendJob::class, 1);
    }

    public function testSendAgainTheChosenOnes(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $first = $this->failMail('mq chosen 1 ' . uniqid());
        $second = $this->failMail('mq chosen 2 ' . uniqid());
        $notKept = $this->failMail('mq chosen 3 ' . uniqid(), (new MailHistory())->setHistoryBody(false));
        $notChosen = $this->failMail('mq chosen 4 ' . uniqid());

        Notification::fake();
        $this->post(admin_urls('mail_queue', 'resend'), ['ids' => [$first->id, $second->id, $notKept->id]])->assertRedirect();
        Notification::assertSentOnDemandTimes(MailSendJob::class, 2);
        $this->assertNotNull($this->contentOf($first->id)?->resent_at);
        $this->assertNotNull($this->contentOf($second->id)?->resent_at);
        $this->assertNull($this->contentOf($notKept->id)?->resent_at);
        $this->assertNull($this->contentOf($notChosen->id)?->resent_at);
    }

    public function testSendAgainAtOnceLogsTheMailAgain(): void
    {
        // QUEUE_CONNECTION=sync: sent in the request (the mailer is faked)
        $template = getModelName(SystemTableName::MAIL_TEMPLATE)::query()->first();
        $this->assertNotNull($template);
        $subject = 'mq resend sync ' . uniqid();
        $log = $this->failMail($subject, (new MailHistory())->setMailTemplate($template));

        Mail::shouldReceive('send')->once();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->post(admin_urls('mail_queue', 'resend'), ['id' => $log->id])->assertRedirect();

        $logs = $this->logs($subject);
        $this->assertCount(2, $logs);
        $this->assertSame(MailChannel::RESULT_SENT, $logs->last()->getValue('send_result'));
        $this->assertSame(static::TO, $logs->last()->getValue('mail_to'));
        $this->assertSame(strval($template->id), strval(array_get($logs->last()->value, 'mail_template')));
    }

    public function testTheFilesAttachedAreSentAgain(): void
    {
        $path = 'mail_queue_test/' . uniqid() . '.txt';
        \Storage::disk(Define::DISKNAME_ADMIN)->put($path, 'a file');
        $this->files[] = $path;
        $subject = 'mq attachment ' . uniqid();
        $log = $this->failMail($subject, null, [['path' => $path, 'filename' => 'report.txt']]);
        $this->assertNull(FailedMails::unavailable($this->contentOf($log->id)));

        $missing = 'mq attachment missing ' . uniqid();
        $missingLog = $this->failMail($missing, null, [['path' => 'mail_queue_test/' . uniqid() . '-none.txt', 'filename' => 'none.txt']]);
        $this->assertSame(FailedMails::REASON_ATTACHMENT, FailedMails::unavailable($this->contentOf($missingLog->id)));

        Notification::fake();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->post(admin_urls('mail_queue', 'resend'), ['ids' => [$log->id, $missingLog->id]])->assertRedirect();
        Notification::assertSentOnDemandTimes(MailSendJob::class, 1);
        Notification::assertSentOnDemand(MailSendJob::class, function (MailSendJob $job) use ($subject, $path) {
            $message = $job->toMail(null);
            $attachments = $message->getAttachments();
            return $message->getSubject() === $subject && count($attachments) === 1
                && $attachments[0]->path === $path && $attachments[0]->filename === 'report.txt';
        });
    }

    public function testOnlyTheAdministrators(): void
    {
        $log = $this->failMail('mq admin only ' . uniqid());
        Notification::fake();
        // (ajax: admin-core answers 403; without it, it sends the page and stops)
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_url('mail_queue'), $ajax)->assertForbidden();
        $this->post(admin_urls('mail_queue', 'resend'), ['id' => $log->id], $ajax)->assertForbidden();
        $this->post(admin_urls('mail_queue', 'failed_jobs', 'retry'), ['id' => '1'], $ajax)->assertForbidden();
        $this->post(admin_urls('mail_queue', 'failed_jobs', 'forget'), ['id' => '1'], $ajax)->assertForbidden();

        // the roles not used: Auth\Permission lets everyone in, the page still does not
        System::permission_available(false);
        System::clearRequestSession();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_url('mail_queue'), $ajax)->assertForbidden();
        $this->post(admin_urls('mail_queue', 'resend'), ['id' => $log->id], $ajax)->assertForbidden();

        Notification::assertNothingSent();
        $this->assertNull($this->contentOf($log->id)?->resent_at);
    }

    public function testTheQueueAndItsFailedJobs(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.driver' => 'database']);
        Queue::fake();
        Queue::push('Exceedone\\Exment\\Jobs\\QueueHeartbeatJob');
        $failer = new MailQueueTestFailer([
            (object)[
                'id' => 'job-1',
                'connection' => 'database',
                'queue' => 'default',
                'payload' => json_encode(['displayName' => 'Exceedone\\Exment\\Jobs\\MailSendJob', 'attempts' => 3]),
                'exception' => "Symfony\\Component\\Mailer\\Exception\\TransportException: Connection to mq-smtp@example.com refused\n#0 trace",
                'failed_at' => '2026-12-01 10:00:00',
            ],
            (object)[
                'id' => 'job-2',
                'connection' => 'database',
                'queue' => 'default',
                'payload' => json_encode(['displayName' => 'Exceedone\\Exment\\Jobs\\NavbarJob']),
                'exception' => 'RuntimeException: other',
                'failed_at' => '2026-12-01 09:00:00',
            ],
        ]);
        app()->instance('queue.failer', $failer);

        $this->assertSame(1, QueueStatus::pending());
        $this->assertSame(2, QueueStatus::failedCount());

        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $page = $this->get(admin_url('mail_queue'))->assertOk();
        $page->assertSee('QUEUE_CONNECTION=database');
        $page->assertSee('mail-queue-failed-job', false);
        $page->assertSee('Exceedone\\Exment\\Jobs\\MailSendJob');
        $page->assertSee('mail-queue-retry', false);
        // the error without the address, its first line only
        $page->assertDontSee('mq-smtp@example.com');
        $page->assertDontSee('#0 trace');

        // forget
        $this->post(admin_urls('mail_queue', 'failed_jobs', 'forget'), ['id' => 'job-2'])->assertRedirect(admin_url('mail_queue'));
        $this->assertNull($failer->find('job-2'));
        $this->assertSame(1, QueueStatus::failedCount());

        // retry: back in its queue, no longer failed
        $this->post(admin_urls('mail_queue', 'failed_jobs', 'retry'), ['id' => 'job-1'])->assertRedirect(admin_url('mail_queue'));
        $this->assertNull($failer->find('job-1'));
        $this->assertSame(0, QueueStatus::failedCount());

        // one that is not there
        $this->assertFalse(QueueStatus::retry('job-9'));
        $this->assertFalse(QueueStatus::forget(''));
    }

    public function testAMailPastItsDaysIsNotSentAgain(): void
    {
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $log = $this->failMail('mq past days ' . uniqid());
        $content = $this->contentOf($log->id);
        $this->assertNotNull($content);

        // older than keepDays(), the nightly prune not run yet: the mail is still there, not sent again
        $content->forceFill(['created_at' => now()->subDays(FailedMails::keepDays())->subHour()])->save();
        $content->refresh();
        $this->assertNotNull($content->content);
        $this->assertTrue(FailedMails::expired($content));
        $this->assertSame(FailedMails::REASON_EXPIRED, FailedMails::unavailable($content));

        Notification::fake();
        $this->post(admin_urls('mail_queue', 'resend'), ['id' => $log->id])->assertRedirect();
        Notification::assertNothingSent();
        $this->assertSame(['resent' => 0, 'skipped' => 1, 'failed' => 0], FailedMails::resend([$log->id], null));
        Notification::assertNothingSent();
        $this->assertNull($this->contentOf($log->id)?->resent_at);

        // within its days: it can
        $content->forceFill(['created_at' => now()->subDays(FailedMails::keepDays())->addHour()])->save();
        $this->assertFalse(FailedMails::expired($content->refresh()));
        $this->assertNull(FailedMails::unavailable($content));
    }

    public function testTheNightlyLogMaintenanceRemovesTheMailsPastTheirDaysAlsoWhenOff(): void
    {
        $old = $this->failMail('mq nightly old ' . uniqid());
        $new = $this->failMail('mq nightly new ' . uniqid());
        $oldContent = $this->contentOf($old->id);
        $this->assertNotNull($oldContent);
        $oldContent->forceFill(['created_at' => now()->subDays(FailedMails::keepDays() + 1)])->save();

        // the page no longer used: the encrypted mails past their days still go
        $this->useFeature(false);
        $this->assertSame(0, \Artisan::call('exment:log-maintenance'));

        $oldContent = $this->contentOf($old->id);
        $this->assertNotNull($oldContent, 'the row stays (a year)');
        $this->assertNull($oldContent->content);
        $this->assertSame(FailedMails::REASON_EXPIRED, $oldContent->reason);
        $newContent = $this->contentOf($new->id);
        $this->assertNotNull($newContent);
        $this->assertNotNull($newContent->content, 'within its days: kept');
    }
}

/**
 * The failed jobs of the queue, in memory.
 */
class MailQueueTestFailer implements FailedJobProviderInterface, CountableFailedJobProvider
{
    /** @var array<int, \stdClass> */
    public array $records;

    /**
     * @param array<int, \stdClass> $records
     */
    public function __construct(array $records)
    {
        $this->records = $records;
    }

    public function log($connection, $queue, $payload, $exception)
    {
        return null;
    }

    /**
     * @return array<int, string>
     */
    public function ids($queue = null)
    {
        return array_map(function ($record) {
            return $record->id;
        }, $this->records);
    }

    /**
     * @return array<int, \stdClass>
     */
    public function all()
    {
        return $this->records;
    }

    public function find($id)
    {
        foreach ($this->records as $record) {
            if ($record->id === $id) {
                return $record;
            }
        }
        return null;
    }

    public function forget($id)
    {
        $before = count($this->records);
        $this->records = array_values(array_filter($this->records, function ($record) use ($id) {
            return $record->id !== $id;
        }));
        return count($this->records) < $before;
    }

    public function flush($hours = null)
    {
        $this->records = [];
    }

    public function count($connection = null, $queue = null)
    {
        return count($this->records);
    }
}
