<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\CachedObjectWarning;
use Exceedone\Exment\Services\PlainCache;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Cache\Repository;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/**
 * An object in the cache cannot be read back (serializable_classes => false in config/cache.php of Laravel 13): one line in
 * the log for a class and a key. With a store of files, which writes the values as a site does.
 */
class CachedObjectWarningTest extends FeatureTestBase
{
    private string $folder;

    /** @var array<int, string> */
    private array $told = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->folder = storage_path('framework/zz_cached_objects');
        \File::deleteDirectory($this->folder);
        config([
            'cache.stores.zz_files' => ['driver' => 'file', 'path' => $this->folder, 'lock_path' => $this->folder],
            'cache.default' => 'zz_files',
            'cache.serializable_classes' => false,
            'exment.use_cache' => true,
        ]);
        Cache::forgetDriver('zz_files');
        CachedObjectWarning::forget();
        CachedObjectWarning::register();
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            if (str_contains($event->message, 'is kept in the cache under the key')) {
                $this->told[] = $event->level . ' ' . $event->message;
            }
        });
    }

    protected function tearDown(): void
    {
        \File::deleteDirectory($this->folder);
        Repository::handleUnserializableClassUsing(null);
        CachedObjectWarning::register();
        CachedObjectWarning::forget();
        parent::tearDown();
    }

    public function testAnObjectIsToldOnce(): void
    {
        foreach ([1, 2] as $id) {
            Cache::put("zz_plugin_list_$id", collect([1, 2]), 60);
            $this->assertInstanceOf(\__PHP_Incomplete_Class::class, Cache::get("zz_plugin_list_$id"));
            Cache::get("zz_plugin_list_$id");
        }
        $this->assertCount(1, $this->told, implode("\n", $this->told));
        $this->assertStringContainsString('warning [Exment] an object (Illuminate\Support\Collection) is kept in the cache under the key "zz_plugin_list_*"', $this->told[0]);
        $this->assertMatchesRegularExpression('#\(read at \S*CachedObjectWarningTest\.php:\d+\)#', $this->told[0]);

        // another process of the same day, and then another class
        CachedObjectWarning::forget();
        Cache::get('zz_plugin_list_1');
        $this->assertCount(1, $this->told);
        Cache::put('zz_plugin_list_1', now(), 60);
        Cache::many(['zz_plugin_list_1']);
        $this->assertCount(2, $this->told);

        // what can be read back, and an array with an object in it, of which Laravel says nothing
        foreach (['a' => ['x' => 1], 'b' => 'text', 'c' => 5, 'd' => [collect([1])]] as $key => $value) {
            Cache::put("zz_other_$key", $value, 60);
            Cache::get("zz_other_$key");
        }
        $this->assertCount(2, $this->told);
    }

    /** What may be an id, a person or a secret in a key is not written to the log. */
    public function testTheKeyInTheLog(): void
    {
        foreach ([
            'list_42' => 'list_*',
            'plugin.token:ab12cd34ef56' => 'plugin.token:*',
            'reset|taro.yamada@example.com|x' => 'reset|*|x',
            'session/QWERTYUIOPASDFGHJKLZXCVBNM' => 'session/*',
            '7f3e9a10-1c2d-4e5f-8a9b-0c1d2e3f4a5b' => '*-*-*-*-*',
            '顧客の一覧' => '*',
            '' => '',
            str_repeat('word ', 30) => substr(str_repeat('word ', 30), 0, 80) . '...',
        ] as $key => $expected) {
            $this->assertSame($expected, CachedObjectWarning::wordsOf(strval($key)));
        }
    }

    /** The handler of an application stays, set before or after Exment. */
    public function testTheHandlerOfTheApplicationStays(): void
    {
        $own = [];
        Cache::handleUnserializableClassUsing(function ($key, $class) use (&$own): void {
            $own[] = $key;
        });
        CachedObjectWarning::register();
        Cache::put('zz_own', collect([1]), 60);
        Cache::get('zz_own');
        $this->assertSame([['zz_own'], []], [$own, $this->told]);
    }

    /** A failure of the log or the cache does not reach the one who reads. */
    public function testItNeverFails(): void
    {
        Cache::put('zz_fails', collect([1]), 60);
        Event::listen(MessageLogged::class, function (): void {
            throw new \RuntimeException('the log of a test');
        });
        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, Cache::get('zz_fails'));
        CachedObjectWarning::tell(null, null);
    }

    /** A store that gives the object back and fails at every write: nothing is told, and nothing asks again and again. */
    public function testAStoreThatCannotBeWritten(): void
    {
        $asked = 0;
        $store = new class ($asked) extends \Illuminate\Cache\ArrayStore {
            /** @var int */
            private $asked;

            public function __construct(int &$asked)
            {
                parent::__construct();
                $this->asked = &$asked;
            }

            /**
             * @param string $key
             * @return mixed
             */
            public function get($key): mixed
            {
                $this->asked++;
                return unserialize(serialize(collect([1])), ['allowed_classes' => false]);
            }

            /**
             * @param string $key
             * @param mixed $value
             * @param int $seconds
             */
            public function put($key, $value, $seconds): bool
            {
                throw new \RuntimeException('the store of a test');
            }
        };
        Cache::extend('zz_broken', fn () => Cache::repository($store));
        config(['cache.stores.zz_broken' => ['driver' => 'zz_broken'], 'cache.default' => 'zz_broken']);
        foreach ([1, 2, 3] as $id) {
            $this->assertInstanceOf(\__PHP_Incomplete_Class::class, Cache::get("zz_any_$id"));
        }
        $this->assertSame(4, $asked, 'three reads, and one question whether it was told');
        $this->assertSame([], $this->told);

        // very many keys: not more than 20 lines of one process
        config(['cache.default' => 'zz_files']);
        CachedObjectWarning::forget();
        foreach (range('a', 'z') as $letter) {
            Cache::put("zz_many_$letter", collect([1]), 60);
            Cache::get("zz_many_$letter");
        }
        $this->assertCount(20, $this->told);
    }

    /** Exment keeps no object: its pages, opened twice, and a value an older version kept as an object. */
    public function testExmentItselfKeepsNoObject(): void
    {
        Cache::put('zz_older', collect([1]), 60);
        $this->assertSame([5], PlainCache::remember('zz_older', 60, fn () => [5]));

        System::clearCache();
        $user = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $this->assertInstanceOf(CustomTable::class, $table);
        $id = $table->getValueModel()->query()->value('id');
        $name = $table->table_name;
        $written = 0;
        foreach ([1, 2] as $round) {
            foreach (['', 'system', 'table', "column/$name", "form/$name", "view/$name", "data/$name", "data/$name/$id", "data/$name/$id/edit", "data/$name/create", 'loginuser', 'plugin', 'role_group',
                'workflow', 'notify', 'api_setting', 'template', 'auth/menu', 'dashboard', 'notify_navbar', 'auth/logs', 'search?query=test'] as $page) {
                // a request of its own: what the one before kept in memory is gone
                System::clearRequestSession();
                $this->be($user, 'admin');
                $response = $this->get(admin_url($page));
                $this->assertContains($response->getStatusCode(), [200, 302], $page);
            }
            $written = count(\File::allFiles($this->folder));
        }
        $this->assertGreaterThan(5, $written, 'the store was used');
        $this->assertSame([], $this->told);
    }
}
