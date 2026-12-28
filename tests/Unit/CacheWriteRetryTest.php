<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\PlainCache;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;

/**
 * A write to the cache never fails the request. With the file store, a write can meet a cache
 * folder that another process emptied just then ("file_put_contents(...): Failed to open stream:
 * No such file or directory"): it is tried once more, and left out when that fails too.
 */
class CacheWriteRetryTest extends UnitTestBase
{
    /** @var CacheWriteRetryStore */
    private $flaky;

    /** @var mixed */
    private $defaultBefore;

    /** @var mixed */
    private $useCacheBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->defaultBefore = config('cache.default');
        $this->useCacheBefore = config('exment.use_cache');
        $this->flaky = $flaky = new CacheWriteRetryStore();
        Cache::extend('exment_test_flaky', function () use ($flaky) {
            return Cache::repository($flaky);
        });
        // the cache store of the site: the one whose writes fail. EXMENT_USE_CACHE=true
        config([
            'cache.stores.exment_test_flaky' => ['driver' => 'exment_test_flaky'],
            'cache.default' => 'exment_test_flaky',
            'exment.use_cache' => true,
        ]);
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        // the cache store of the site as it was
        config(['cache.default' => $this->defaultBefore, 'exment.use_cache' => $this->useCacheBefore]);
        Cache::forgetDriver('exment_test_flaky');
        System::clearRequestSession();
        parent::tearDown();
    }

    public function testAWriteThatFailsOnceIsTriedAgain(): void
    {
        $this->flaky->failNext(1);
        $this->assertTrue(PlainCache::put('exment_test_retry_a', ['n' => 1], 60));
        $this->assertSame(2, $this->flaky->attempts());
        $this->assertSame(['n' => 1], Cache::get('exment_test_retry_a'));
    }

    public function testAWriteThatFailsTwiceIsLeftOut(): void
    {
        $this->flaky->failNext(2);
        $this->assertFalse(PlainCache::put('exment_test_retry_b', ['n' => 1], 60));
        $this->assertSame(2, $this->flaky->attempts());
        $this->assertNull(Cache::get('exment_test_retry_b'));
    }

    public function testAValueKeptForeverIsTriedAgainToo(): void
    {
        $this->flaky->failNext(1);
        $this->assertTrue(PlainCache::put('exment_test_retry_c', 3));
        $this->assertSame(2, $this->flaky->attempts());
        $this->assertSame(3, Cache::get('exment_test_retry_c'));
    }

    public function testRememberKeepsTheValueWhenTheWriteFailsOnce(): void
    {
        $this->flaky->failNext(1);
        $value = PlainCache::remember('exment_test_retry_e', 60, function () {
            return ['n' => 3];
        });
        $this->assertSame(['n' => 3], $value);
        $this->assertSame(2, $this->flaky->attempts());

        // kept: not read again
        $value = PlainCache::remember('exment_test_retry_e', 60, function () {
            return ['n' => 4];
        });
        $this->assertSame(['n' => 3], $value);
    }

    public function testRememberGivesTheValueWhenTheWriteFails(): void
    {
        $this->flaky->failNext(2);
        $value = PlainCache::remember('exment_test_retry_d', 60, function () {
            return ['n' => 2];
        });
        $this->assertSame(['n' => 2], $value);
        $this->assertNull(Cache::get('exment_test_retry_d'));
    }

    public function testTheCacheOfExmentTriesAgain(): void
    {
        $this->flaky->failNext(1);
        $value = System::cache('exment_test_retry_system_a', function () {
            return 'v';
        });
        $this->assertSame('v', $value);
        $this->assertSame(2, $this->flaky->attempts());

        // the next request reads it from the store
        System::clearRequestSession();
        $this->assertSame('v', System::cache('exment_test_retry_system_a'));
    }

    public function testTheCacheOfExmentGoesOnWithoutTheWrite(): void
    {
        $this->flaky->failNext(2);
        $value = System::cache('exment_test_retry_system_b', function () {
            return 'v';
        });
        $this->assertSame('v', $value);
        $this->assertSame(2, $this->flaky->attempts());

        // nothing was kept: the next request works it out again
        System::clearRequestSession();
        $this->assertNull(System::cache('exment_test_retry_system_b'));
    }
}

/**
 * A store whose first writes fail as a file store whose folder was removed.
 */
class CacheWriteRetryStore extends ArrayStore
{
    /** @var int how many writes fail from now */
    private $failures = 0;

    /** @var int how many writes of the keys of this test were tried */
    private $attempts = 0;

    public function failNext(int $failures): void
    {
        $this->failures = $failures;
        $this->attempts = 0;
    }

    public function attempts(): int
    {
        return $this->attempts;
    }

    /**
     * @param string $key
     * @param mixed $value
     * @param int $seconds
     * @return bool
     */
    public function put($key, $value, $seconds)
    {
        // only the keys of this test: a write of another key (as one made when a line is logged)
        // is not counted, and does not fail
        if (!str_contains(strval($key), 'exment_test_retry')) {
            return parent::put($key, $value, $seconds);
        }
        $this->attempts++;
        if ($this->failures > 0) {
            $this->failures--;
            throw new \ErrorException('file_put_contents(storage/framework/cache/data/ab/cd/abcd): Failed to open stream: No such file or directory');
        }
        return parent::put($key, $value, $seconds);
    }
}
