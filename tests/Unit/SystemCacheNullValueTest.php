<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Event;

/**
 * A value of System::cache() that is null (a setting without a value) is kept for the request like
 * any other: worked out and read from the store once, not on every call. It is not written to the
 * store (the store gives null for a key it does not have).
 */
class SystemCacheNullValueTest extends UnitTestBase
{
    /** @var mixed */
    private $useCacheBefore;

    /** @var object|null */
    private $generationRow;

    /** @var array<string, int> */
    private $events = ['read' => 0, 'write' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useCacheBefore = config('exment.use_cache');
        // EXMENT_USE_CACHE=true. No transaction: System::cache() does not write the store while
        // one is open, so the generation row is put back by hand (as CacheGenerationTest)
        config(['cache.default' => 'array', 'exment.use_cache' => true, 'exment.features_locked' => '']);
        $this->generationRow = \DB::table('systems')->where('system_name', Define::SYSTEM_KEY_CACHE_GENERATION)->first();
        System::clearCache();

        Event::listen([CacheHit::class, CacheMissed::class], function ($event) {
            if (str_contains(strval($event->key), 'system_cache_null_test')) {
                $this->events['read']++;
            }
        });
        Event::listen(KeyWritten::class, function ($event) {
            if (str_contains(strval($event->key), 'system_cache_null_test')) {
                $this->events['write']++;
            }
        });
    }

    protected function tearDown(): void
    {
        $row = \DB::table('systems')->where('system_name', Define::SYSTEM_KEY_CACHE_GENERATION);
        if ($this->generationRow) {
            $row->update(['system_value' => data_get($this->generationRow, 'system_value')]);
        } else {
            $row->delete();
        }
        config(['exment.use_cache' => $this->useCacheBefore, 'exment.features_locked' => '']);
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * System::cache() with a loader: read again on each call.
     *
     * @phpstan-impure
     */
    private function read(string $key, \Closure $load): mixed
    {
        return System::cache($key, $load);
    }

    public function testANullIsReadFromTheStoreOnceARequest(): void
    {
        $calls = 0;
        $load = function () use (&$calls) {
            $calls++;
            return null;
        };
        $this->events = ['read' => 0, 'write' => 0];
        for ($i = 0; $i < 3; $i++) {
            $this->assertNull(System::cache('system_cache_null_test', $load));
            $this->assertNull(System::cache('system_cache_null_test'));
        }
        $this->assertSame(1, $calls, 'worked out once in the request');
        $this->assertSame(1, $this->events['read'], 'the store read once in the request');
        $this->assertSame(0, $this->events['write'], 'a null is not written to the store');

        // the next request: read and worked out again (nothing kept), still not written
        System::clearRequestSession();
        $this->events = ['read' => 0, 'write' => 0];
        $this->assertNull(System::cache('system_cache_null_test', $load));
        $this->assertSame(2, $calls);
        $this->assertSame(1, $this->events['read']);
        $this->assertSame(0, $this->events['write']);
    }

    public function testAValueAfterANullIsKept(): void
    {
        $this->assertNull(System::cache('system_cache_null_test_value', fn () => null));
        // set in the request: the null kept before is replaced
        System::cache('system_cache_null_test_value', 'set');
        $this->assertSame('set', $this->read('system_cache_null_test_value', fn () => 'not read'));
        // and kept in the store for the next request
        System::clearRequestSession();
        $this->assertSame('set', $this->read('system_cache_null_test_value', fn () => 'not read'));

        // a value that is not null is kept from one request to the next, as before
        $calls = 0;
        $load = function () use (&$calls) {
            $calls++;
            return 'value';
        };
        $this->assertSame('value', $this->read('system_cache_null_test_kept', $load));
        System::clearRequestSession();
        $this->assertSame('value', $this->read('system_cache_null_test_kept', $load));
        $this->assertSame(1, $calls);
    }

    /**
     * A setting without a value, read many times in one request (a setting read for each record
     * or each column): from the store once.
     */
    public function testASettingWithoutAValue(): void
    {
        $key = 'setting.system_cache_null_test';
        $calls = 0;
        $this->events = ['read' => 0, 'write' => 0];
        for ($i = 0; $i < 10; $i++) {
            System::cache($key, function () use (&$calls) {
                $calls++;
                return null;
            });
        }
        $this->assertSame(1, $calls);
        $this->assertSame(1, $this->events['read']);
        $this->assertSame(0, $this->events['write']);
    }
}
