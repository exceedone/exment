<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;

/**
 * A job of a queue worker reads the generation of the cache again (A15 on rc24, MySQL, a store that keeps the values
 * of a generation before, as redis): the next job, within a second of the one before, read the generation that one
 * read and the definitions and settings of before a change made meanwhile by another process (the screen). The fake
 * store is the "array" store: as redis, the clear of the cache leaves the values of the generation before in it
 * (System::dropKept removes them only for files and the database). The idea of the test and of the store that keeps the
 * values of the generation before: A15 (stg-80-redis-speed).
 */
class QueueJobCacheGenerationTest extends FeatureTestBase
{
    private const KEY = 'exment_test_job_generation';

    /** @var mixed */
    private $generationBefore;

    protected function setUp(): void
    {
        parent::setUp();
        config(['exment.use_cache' => true, 'cache.default' => 'array']);
        $this->generationBefore = DB::table('systems')->where('system_name', Define::SYSTEM_KEY_CACHE_GENERATION)->value('system_value');
        System::clearRequestSession();
        System::forgetCacheGeneration();
    }

    protected function tearDown(): void
    {
        if ($this->generationBefore === null) {
            DB::table('systems')->where('system_name', Define::SYSTEM_KEY_CACHE_GENERATION)->delete();
        } else {
            DB::table('systems')->where('system_name', Define::SYSTEM_KEY_CACHE_GENERATION)->update(['system_value' => $this->generationBefore]);
        }
        System::clearRequestSession();
        System::forgetCacheGeneration();
        parent::tearDown();
    }

    public function testAJobWithinASecondReadsWhatAnotherProcessChanged(): void
    {
        // job 1 of the worker: works the value out and keeps it under the generation it read
        $this->startJob('redis');
        $this->assertSame('old', System::cache(self::KEY, function () {
            return 'old';
        }));
        $first = System::cacheGeneration();

        // meanwhile, another process (the screen) changes the definition and clears the cache: a new generation in
        // the database; the store keeps the values of the one before (as redis)
        DB::table('systems')->updateOrInsert(['system_name' => Define::SYSTEM_KEY_CACHE_GENERATION], ['system_value' => 'other' . substr(md5((string)microtime(true)), 0, 8)]);

        // without the fix, what job 2 would read within the second: the generation of job 1, and its value
        System::clearRequestSession();
        $this->assertSame($first, System::cacheGeneration(), 'the generation is remembered for a second inside a job (the test is able to fail)');
        $this->assertSame('old', System::cache(self::KEY), 'and the value of before is read under it');

        // job 2 starts (well within a second): the generation is read again, and the value worked out again
        $this->startJob('redis');
        $this->assertNotSame($first, System::cacheGeneration(), 'job 2 reads the generation of now');
        $this->assertNull(System::cache(self::KEY), 'nothing kept under the new generation: worked out again');
        $this->assertSame('new', System::cache(self::KEY, function () {
            return 'new';
        }));
    }

    /** The sync queue runs inside the caller's request: nothing is forgotten there (the request goes on). */
    public function testTheSyncQueueKeepsTheGenerationOfItsRequest(): void
    {
        $first = System::cacheGeneration();
        DB::table('systems')->updateOrInsert(['system_name' => Define::SYSTEM_KEY_CACHE_GENERATION], ['system_value' => 'other' . substr(md5((string)microtime(true)), 0, 8)]);
        $this->startJob('sync');
        $this->assertSame($first, System::cacheGeneration(), 'the request of the sync queue keeps it as before');
    }

    /**
     * A setting of the site (the case of A15: the name of the site), read through System as the jobs read it: job 2
     * within the second of job 1 reads the name another process saved meanwhile.
     */
    public function testAJobReadsTheSettingAnotherProcessSaved(): void
    {
        $nameBefore = DB::table('systems')->where('system_name', 'site_name')->value('system_value');
        try {
            $this->startJob('database');
            DB::table('systems')->updateOrInsert(['system_name' => 'site_name'], ['system_value' => 'before']);
            System::clearRequestSession();
            $this->assertSame('before', System::site_name(), 'job 1 reads the name (and keeps it in the store)');

            // another process saves the name and clears the cache: the value and a new generation in the database
            DB::table('systems')->updateOrInsert(['system_name' => 'site_name'], ['system_value' => 'after']);
            DB::table('systems')->updateOrInsert(['system_name' => Define::SYSTEM_KEY_CACHE_GENERATION], ['system_value' => bin2hex(random_bytes(8))]);

            $this->startJob('database');
            $this->assertSame('after', System::site_name(), 'job 2, within the second: the name of now');
        } finally {
            if ($nameBefore === null) {
                DB::table('systems')->where('system_name', 'site_name')->delete();
            } else {
                DB::table('systems')->where('system_name', 'site_name')->update(['system_value' => $nameBefore]);
            }
        }
    }

    /** What a worker fires at the start of a job (a job of a real queue: not the sync one). */
    private function startJob(string $connection): void
    {
        event(new JobProcessing($connection, new class () extends \Illuminate\Queue\Jobs\Job implements \Illuminate\Contracts\Queue\Job {
            public function getJobId(): string
            {
                return '1';
            }

            public function attempts(): int
            {
                return 1;
            }

            public function getRawBody(): string
            {
                return '{}';
            }
        }));
    }
}
