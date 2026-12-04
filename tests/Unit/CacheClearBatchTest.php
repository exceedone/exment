<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;

/**
 * Every save of an organization asks for the whole cache to be cleared after the commit; a transaction that
 * saves a hundred of them (an import, a directory sync) cleared it a hundred times (ISS00064 H-17). A clear
 * writes a new cache generation, which is what is counted here. Not transactional on purpose: the callbacks
 * run at a real commit. The generation row it writes is the cache's own bookkeeping.
 */
class CacheClearBatchTest extends UnitTestBase
{
    /** @var int */
    private $clears = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['exment.use_cache' => true, 'cache.default' => 'array']);
        $this->clears = 0;
        DB::listen(function ($query) {
            // updateOrInsert(): an update when the generation row exists, an insert the first time (a new database)
            if (in_array(Define::SYSTEM_KEY_CACHE_GENERATION, $query->bindings, true) && preg_match('/^(update|insert)\b/i', $query->sql)) {
                $this->clears++;
            }
        });
    }

    protected function tearDown(): void
    {
        app('events')->forget(\Illuminate\Database\Events\QueryExecuted::class);
        config(['exment.use_cache' => false]);
        System::clearRequestSession();
        parent::tearDown();
    }

    public function testManyAsksInOneTransactionClearOnce(): void
    {
        DB::beginTransaction();
        for ($i = 0; $i < 20; $i++) {
            System::clearCacheAfterCommit();
        }
        $this->assertSame(0, $this->clears, 'nothing is cleared before the commit');
        DB::commit();
        $this->assertSame(1, $this->clears, 'one clear for the commit');
    }

    public function testOutsideATransactionItClearsAtOnce(): void
    {
        System::clearCacheAfterCommit();
        $this->assertSame(1, $this->clears);
    }

    public function testARolledBackTransactionClearsNothingAndDoesNotMakeALaterOneSkip(): void
    {
        DB::beginTransaction();
        System::clearCacheAfterCommit();
        System::clearCacheAfterCommit();
        DB::rollBack();
        $this->assertSame(0, $this->clears);

        DB::beginTransaction();
        System::clearCacheAfterCommit();
        DB::commit();
        $this->assertSame(1, $this->clears, 'the next commit clears');
    }

    public function testEveryCommitClearsOnce(): void
    {
        foreach ([1, 2, 3] as $round) {
            DB::beginTransaction();
            System::clearCacheAfterCommit();
            System::clearCacheAfterCommit();
            DB::commit();
        }
        $this->assertSame(3, $this->clears);
    }

    public function testABulkJobClearsOnceAtItsEnd(): void
    {
        $result = System::withDeferredCacheClear(function () {
            for ($i = 0; $i < 20; $i++) {
                System::clearCacheAfterCommit();
            }
            $this->assertSame(0, $this->clears, 'not while the job runs');
            // a nested block does not clear at its own end
            System::withDeferredCacheClear(function () {
                System::clearCacheAfterCommit();
            });
            $this->assertSame(0, $this->clears);
            return 'done';
        });
        $this->assertSame('done', $result);
        $this->assertSame(1, $this->clears);
    }

    public function testABulkJobThatThrowsStillClearsAndNothingIsAskedWhenNothingWasAsked(): void
    {
        try {
            System::withDeferredCacheClear(function () {
                System::clearCacheAfterCommit();
                throw new \RuntimeException('sync failed');
            });
            $this->fail('the exception goes on');
        } catch (\RuntimeException $e) {
            $this->assertSame('sync failed', $e->getMessage());
        }
        $this->assertSame(1, $this->clears);

        $this->clears = 0;
        System::withDeferredCacheClear(function () {
        });
        $this->assertSame(0, $this->clears, 'a job that asked for nothing clears nothing');
    }
}
