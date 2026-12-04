<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\PlainCache;
use Illuminate\Support\Facades\Cache;

/**
 * The caches Exment keeps outside System::cache() keep no object (ISS00349): Laravel 13's
 * config/cache.php does not make objects again (serializable_classes => false).
 */
class PlainCacheTest extends UnitTestBase
{
    protected function tearDown(): void
    {
        Cache::forget('exment_test_plain_a');
        Cache::forget('exment_test_plain_b');
        Cache::forget('exment_test_plain_c');
        parent::tearDown();
    }

    public function testAPlainValueIsKept(): void
    {
        $reads = 0;
        $read = function () use (&$reads) {
            $reads++;
            return ['count' => 2, 'items' => [['label' => 'a']]];
        };
        $this->assertSame(['count' => 2, 'items' => [['label' => 'a']]], PlainCache::remember('exment_test_plain_a', 60, $read));
        // @phpstan-ignore method.alreadyNarrowedType (the second time, from the cache)
        $this->assertSame(['count' => 2, 'items' => [['label' => 'a']]], PlainCache::remember('exment_test_plain_a', 60, $read));
        $this->assertSame(1, $reads);
    }

    public function testAValueWithAnObjectIsNotKept(): void
    {
        $value = PlainCache::remember('exment_test_plain_b', 60, function () {
            return ['items' => collect([1])];
        });
        $this->assertInstanceOf(\Illuminate\Support\Collection::class, $value['items']);
        $this->assertNull(Cache::get('exment_test_plain_b'));
    }

    public function testAnObjectKeptBeforeIsReadAgain(): void
    {
        // as a store with serializable_classes => false gives back an object kept before
        Cache::put('exment_test_plain_c', ['items' => unserialize(serialize(collect([1])), ['allowed_classes' => false])], 60);
        $value = PlainCache::remember('exment_test_plain_c', 60, function () {
            return ['items' => [1]];
        });
        $this->assertSame(['items' => [1]], $value);
    }

    public function testTheBadgesOfTheNavbarAreKeptAsArrays(): void
    {
        // what the navbar polls: the items are arrays, so the answer is kept
        $method = new \ReflectionMethod(\Exceedone\Exment\Controllers\ApiController::class, 'emptyWorkflowTaskPage');
        $method->setAccessible(true);
        $answer = $method->invoke(new \Exceedone\Exment\Controllers\ApiController());
        $this->assertFalse(PlainCache::hasObject($answer));
    }
}
