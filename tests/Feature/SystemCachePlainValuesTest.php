<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;

/**
 * The cache of Exment (EXMENT_USE_CACHE) with Laravel 13's config/cache.php, where the cache does
 * not make objects again (serializable_classes => false): the values are kept as arrays and
 * scalars, and the models and collections are made again when they are read (ISS00349).
 */
class SystemCachePlainValuesTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        config(['exment.use_cache' => false]);
        System::clearCache();
        parent::tearDown();
    }

    /**
     * What a store with serializable_classes => false gives back: no object.
     *
     * @param mixed $value
     * @return mixed
     */
    protected function throughAStoreWithoutClasses($value)
    {
        return unserialize(serialize($value), ['allowed_classes' => false]);
    }

    public function testModelsAndCollectionsComeBackFromPlainValues(): void
    {
        $tables = CustomTable::query()->orderBy('id')->limit(3)->get();
        $this->assertGreaterThan(0, $tables->count());

        $plain = System::toCacheValue($tables);
        $back = System::fromCacheValue($this->throughAStoreWithoutClasses($plain));

        $this->assertInstanceOf(get_class($tables), $back);
        $this->assertSame($tables->pluck('id')->all(), $back->pluck('id')->all());
        $this->assertInstanceOf(CustomTable::class, $back->first());
        $this->assertTrue($back->first()->exists);
        $this->assertSame($tables->first()->table_name, $back->first()->table_name);
        // the attributes are the ones of the database (casts work again)
        $this->assertEquals($tables->first()->options, $back->first()->options);
    }

    public function testAnotherObjectIsNotKept(): void
    {
        $this->assertSame(['a' => 1, 'b' => ['c' => 'd']], System::fromCacheValue(System::toCacheValue(['a' => 1, 'b' => ['c' => 'd']])));
        $notKept = System::toCacheValue(['a' => new \stdClass()]);
        $this->assertIsString($notKept);
        $this->assertStringContainsString('not-cacheable', $notKept);
    }

    public function testTheCacheOfExmentWithAStoreThatKeepsNoObject(): void
    {
        config(['exment.use_cache' => true]);
        System::clearCache();
        $key = 'exment_test_plain_cache';
        $first = System::cache($key, function () {
            return CustomTable::query()->orderBy('id')->limit(2)->get();
        });
        // the next request: no request session, read from the store
        System::clearRequestSession();
        $stored = \Illuminate\Support\Facades\Cache::store(config('cache.default'))->get(
            (new \ReflectionMethod(System::class, 'storeKey'))->invoke(null, $key)
        );
        if (!is_null($stored)) {
            $this->assertIsArray($stored, 'kept as an array, not as an object');
            $this->assertSame('collection', $stored[System::CACHE_MARKER] ?? null);
        }
        $again = System::cache($key, function () {
            return collect();
        });
        $this->assertSame($first->pluck('id')->all(), $again->pluck('id')->all());
    }
}
