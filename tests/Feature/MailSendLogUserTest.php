<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Jobs\MailSendJob;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Notifications\Mail\MailChannel;
use Exceedone\Exment\Notifications\Mail\MailHistory;
use Exceedone\Exment\Notifications\Mail\MailInfo;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * The send log written by a queue worker (#2906): no login user there, so the created and
 * updated user of the row are the user kept in MailSendJob. A mail of the system (no user)
 * keeps them empty; the column "user" (the user who receives the mail) is not changed.
 */
class MailSendLogUserTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['mail.default' => 'log', 'mail.from.address' => 'exment-from@example.com']);
        config(['cache.default' => 'array']);
        config(['queue.default' => 'sync']);
        // as in a queue worker: nobody logged in
        System::clearRequestSession();
        $this->assertTrue(is_nullorempty(\Exment::getUserId()), 'no login user');
    }

    protected function tearDown(): void
    {
        foreach (collect(System::system_admin_users())->push(TestDefine::TESTDATA_USER_LOGINID_USER1) as $id) {
            Cache::forget(MailSendJob::NOTICE_CACHE_PREFIX . $id);
        }
        parent::tearDown();
    }

    /**
     * @param string|int|null $userId
     */
    protected function job(string $subject, $userId): MailSendJob
    {
        $mailInfo = (new MailInfo())
            ->setFrom('exment-from@example.com')
            ->setTo(['mail-log-user@example.com'])
            ->setSubject($subject)
            ->setBody('the body of ' . $subject)
            ->setBodyType('text/plain');
        return (new MailSendJob($userId))
            ->setMailInfo($mailInfo)
            ->setMailHistory((new MailHistory())->setUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    /**
     * @return \Exceedone\Exment\Model\CustomValue
     */
    protected function log(string $subject)
    {
        $log = getModelName(SystemTableName::MAIL_SEND_LOG)::query()->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::MAIL_SEND_LOG, 'mail_subject'), $subject)->first();
        $this->assertNotNull($log, 'the row of ' . $subject);
        return $log;
    }

    public function testASentMailKeepsTheUserWhoSentIt(): void
    {
        $subject = 'mail log user sent ' . uniqid();
        Mail::shouldReceive('send')->once();
        (new MailChannel())->send(new AnonymousNotifiable(), $this->job($subject, TestDefine::TESTDATA_USER_LOGINID_USER1));

        $log = $this->log($subject);
        $this->assertSame(MailChannel::RESULT_SENT, $log->getValue('send_result'));
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, strval($log->created_user_id));
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, strval($log->updated_user_id));
        // the user who receives the mail: as before
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_ADMIN, strval(array_get($log->value, 'user')));
    }

    public function testAFailedMailKeepsTheUserWhoSentIt(): void
    {
        $subject = 'mail log user failed ' . uniqid();
        $this->job($subject, TestDefine::TESTDATA_USER_LOGINID_USER1)->failed(new \RuntimeException('Connection refused'));

        $log = $this->log($subject);
        $this->assertSame(MailChannel::RESULT_FAILED, $log->getValue('send_result'));
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, strval($log->created_user_id));
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, strval($log->updated_user_id));
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_ADMIN, strval(array_get($log->value, 'user')));
    }

    public function testAMailOfTheSystemHasNoUser(): void
    {
        $subject = 'mail log user system ' . uniqid();
        Mail::shouldReceive('send')->once();
        (new MailChannel())->send(new AnonymousNotifiable(), $this->job($subject, null));

        $log = $this->log($subject);
        $this->assertNull($log->created_user_id);
        $this->assertNull($log->updated_user_id);
    }
}
