<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Meili\MeiliStatus;
use Exceedone\Exment\Services\QueueByCron;
use Exceedone\Exment\Services\QueueWorker;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Console\Scheduling\Schedule;

/**
 * The queue run by the scheduler of cron, without a resident worker (ISS02836): off at first;
 * on, exment:queue-cron runs the jobs waiting for at most a minute, every minute; nothing with
 * the queue "sync"; the state of the full-text search says it runs from cron.
 */
class QueueByCronTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        MeiliStatus::$probe = null;
        parent::tearDown();
    }

    protected function useQueue(string $connection): void
    {
        config(['queue.default' => $connection]);
    }

    public function testOffAtFirstAndNothingWithTheQueueSync(): void
    {
        $this->assertFalse(QueueByCron::enabled());
        $this->useQueue('database');
        $this->assertFalse(QueueByCron::active());
        $this->assertSame(0, \Artisan::call('exment:queue-cron'));
        $this->assertStringContainsString('not run from cron', \Artisan::output());

        System::queue_by_cron(true);
        System::clearRequestSession();
        $this->useQueue('sync');
        $this->assertTrue(QueueByCron::enabled());
        $this->assertFalse(QueueByCron::active(), 'no queue: the jobs run at once anyway');
        $this->useQueue('database');
        $this->assertTrue(QueueByCron::active());
    }

    public function testTheOptionsOfOneRun(): void
    {
        $this->useQueue('database');
        config(['meilisearch.reindex_queue' => 'meili-reindex', 'meilisearch.sync_queue' => 'default']);
        $options = QueueByCron::workOptions();
        $this->assertSame('database', $options['connection']);
        // the conversion of the storage has its own queue: the run takes it too (a run on default alone never did)
        $this->assertSame('meili-reindex,default,' . \Exceedone\Exment\Services\Storage\StorageJobProgress::DEFAULT_QUEUE, $options['--queue']);
        $this->assertTrue($options['--stop-when-empty']);
        $this->assertSame(QueueByCron::MAX_SECONDS, $options['--max-time']);
        $this->assertLessThan(60, QueueByCron::MAX_SECONDS, 'done before the next minute');
    }

    public function testTheSchedulerRunsItEveryMinuteWhileOn(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains(strval($event->command), 'exment:queue-cron'));
        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('* * * * *', $event->expression);

        $this->useQueue('database');
        $this->assertFalse($event->filtersPass(app()), 'off: not run');
        System::queue_by_cron(true);
        System::clearRequestSession();
        $this->assertTrue($event->filtersPass(app()), 'on: run');
    }

    public function testTheStateSaysItRunsFromCron(): void
    {
        if (!class_exists(\Meilisearch\Client::class)) {
            $this->markTestSkipped('meilisearch/meilisearch-php is not installed');
        }
        config(['meilisearch.host' => 'http://127.0.0.1:7799']);
        MeiliStatus::$probe = fn () => [true, ['numberOfDocuments' => 10, 'isIndexing' => false]];
        System::queue_by_cron(true);
        System::clearRequestSession();

        $this->useQueue('sync');
        $worker = collect(MeiliStatus::checks())->firstWhere('key', 'worker');
        $this->assertSame('warn_cronsync', $worker['state']);

        $this->useQueue('database');
        // the heartbeat sent (its job faked: no table of jobs here) and done
        \Illuminate\Support\Facades\Queue::fake();
        QueueWorker::beat();
        QueueWorker::done();
        $worker = collect(MeiliStatus::checks())->firstWhere('key', 'worker');
        $this->assertSame('ok_cron', $worker['state']);
        $this->assertSame(exmtrans('meili_status.check.worker.ok_cron'), $worker['text']);
        $this->assertSame(MeiliStatus::OK, MeiliStatus::overall([$worker]));
    }
}
