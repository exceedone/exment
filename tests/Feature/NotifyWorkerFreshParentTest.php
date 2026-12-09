<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Queue\Jobs\SyncJob;

/**
 * A queue worker runs many jobs in one process: each job reads the records as they are now.
 * A record read by an earlier job (as the parent of the record a notification is about) was kept
 * in the process, and a later job used it as it was, until the worker was restarted.
 *
 * The record is changed by another process (a write to the database only) between two reads; the
 * worker starts a job (JobProcessing) in between. On the sync queue (inside the caller's request)
 * nothing is dropped. No transaction: the value changed is put back at the end.
 */
class NotifyWorkerFreshParentTest extends FeatureTestBase
{
    /** @var array<string, mixed>|null */
    protected $parentValue;

    /** @var CustomValue|null */
    protected $parent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        if (isset($this->parent, $this->parentValue)) {
            \DB::table(getDBTableName($this->parent->custom_table))->where('id', $this->parent->id)->update(['value' => json_encode($this->parentValue)]);
        }
        System::clearCache();
        parent::tearDown();
    }

    public function testEachJobOfAWorkerReadsTheRecordAsItIsNow(): void
    {
        $table = $this->prepareParent();

        // the first job reads the parent: user1
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, $this->readUser($table));

        // another process changes it to user2 (this process is not told)
        $this->setUser(TestDefine::TESTDATA_USER_LOGINID_USER2);
        // still kept in this process, as before the fix
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, $this->readUser($table));

        // the worker starts the next job: it reads user2
        event(new JobProcessing('database', $this->job(Job::class)));
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER2, $this->readUser($table));
    }

    public function testTheSyncQueueKeepsTheRequest(): void
    {
        $table = $this->prepareParent();
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, $this->readUser($table));
        $this->setUser(TestDefine::TESTDATA_USER_LOGINID_USER2);

        // a job on the sync queue runs inside the request: what the request read stays
        event(new JobProcessing('sync', $this->job(SyncJob::class)));
        $this->assertSame(TestDefine::TESTDATA_USER_LOGINID_USER1, $this->readUser($table));
    }

    protected function prepareParent(): CustomTable
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $this->parent = $table->getValueModel()->query()->firstOrFail();
        $this->parentValue = (array) $this->parent->getAttribute('value');
        $this->setUser(TestDefine::TESTDATA_USER_LOGINID_USER1);
        System::clearRequestSession();
        return $table;
    }

    /**
     * The person in charge of the parent as this process reads it (the record kept per request).
     */
    protected function readUser(CustomTable $table): string
    {
        /** @var CustomValue $value */
        $value = $table->getValueModel($this->parent->id);
        return strval(array_get((array) $value->getAttribute('value'), 'user'));
    }

    /**
     * A write to the database only, as another process does it.
     */
    protected function setUser(string $userId): void
    {
        $value = (array) $this->parentValue;
        $value['user'] = $userId;
        \DB::table(getDBTableName($this->parent->custom_table))->where('id', $this->parent->id)->update(['value' => json_encode($value)]);
    }

    /**
     * @param class-string $class
     * @return \Illuminate\Contracts\Queue\Job
     */
    protected function job(string $class)
    {
        /** @var \Illuminate\Contracts\Queue\Job $job */
        $job = \Mockery::mock($class)->shouldIgnoreMissing();
        return $job;
    }
}
