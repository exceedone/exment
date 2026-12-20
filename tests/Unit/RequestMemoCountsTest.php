<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Storage\ConversionSwitch;
use Exceedone\Exment\Tests\DatabaseTransactions;

/**
 * What a request works out once (8.0 used much more CPU on each page than 7.3):
 * - the features of Exment (Features::core()) are made once, not again for each feature a
 *   plugin registers (53 times in one request of a site with 7 plugins)
 * - the classes of the plugins made with the plugin alone (the scripts and styles of the page,
 *   the features of the plugins) are made once for each plugin and type in the request
 * and what changes in the request is seen after the reset that is documented for it.
 */
class RequestMemoCountsTest extends UnitTestBase
{
    use DatabaseTransactions;

    /** @var mixed */
    protected $conversionSwitch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conversionSwitch = config('exment.storage_conversion_enabled');
        Features::reset();
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        config(['exment.storage_conversion_enabled' => $this->conversionSwitch]);
        Features::reset();
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function coreBuilds(): int
    {
        $property = new \ReflectionProperty(Features::class, 'coreBuilds');
        return intval($property->getValue());
    }

    public function testTheFeaturesOfExmentAreMadeOnce(): void
    {
        $before = $this->coreBuilds();
        $core = Features::core();
        Features::definitions();
        // a plugin registers its features: the definitions are made again, core() is not
        foreach (range(1, 10) as $i) {
            Features::register('memo_test_plugin.feature' . $i, ['label' => 'memo ' . $i]);
            Features::definitions();
            Features::exists('memo_test_plugin.feature' . $i);
            Features::core();
        }
        $this->assertSame(1, $this->coreBuilds() - $before, 'Features::core() is made once');
        $this->assertSame($core, Features::core());
        $this->assertTrue(Features::exists('memo_test_plugin.feature10'));
        // a feature of Exment cannot be registered by a plugin, as before
        $key = strval(array_key_first($core));
        Features::register($key, ['label' => 'not this one']);
        $this->assertSame($core[$key], Features::definitions()[$key]);
    }

    public function testTheFeaturesOfExmentFollowTheServerSwitch(): void
    {
        config(['exment.storage_conversion_enabled' => true]);
        $this->assertArrayHasKey(ConversionSwitch::FEATURE, Features::core());
        $before = $this->coreBuilds();

        // the server switch changed in the process: made again
        config(['exment.storage_conversion_enabled' => false]);
        $this->assertArrayNotHasKey(ConversionSwitch::FEATURE, Features::core());
        $this->assertArrayNotHasKey(ConversionSwitch::FEATURE, Features::definitions());
        config(['exment.storage_conversion_enabled' => true]);
        $this->assertArrayHasKey(ConversionSwitch::FEATURE, Features::core());
        $this->assertSame(2, $this->coreBuilds() - $before);

        // Features::reset() and Features::forgetPluginsCache() forget it
        Features::reset();
        Features::core();
        Features::forgetPluginsCache();
        Features::core();
        $this->assertSame(4, $this->coreBuilds() - $before);
    }

    /**
     * A plugin whose classes are counted (none of its files are read).
     *
     * @param array<int, int> $made
     */
    protected function countedPlugin(int $id, string $updatedAt, array &$made): Plugin
    {
        $plugin = new class () extends Plugin {
            /** @var array<int, int>|null */
            public $made;

            /**
             * @param mixed $plugin_type
             * @param mixed $options
             * @return mixed
             */
            public function getClass($plugin_type, $options = [])
            {
                $this->made[$this->id] = ($this->made[$this->id] ?? 0) + 1;
                $class = new \stdClass();
                $class->plugin_id = $this->id;
                return $class;
            }
        };
        $plugin->setRawAttributes([
            'id' => $id,
            'plugin_name' => 'MemoTestPlugin' . $id,
            'plugin_types' => PluginType::SCRIPT . ',' . PluginType::STYLE,
            'active_flg' => 1,
            'updated_at' => $updatedAt,
        ], true);
        $plugin->made = &$made;
        return $plugin;
    }

    public function testTheClassesOfThePluginsAreMadeOnceInTheRequest(): void
    {
        $this->assertTrue(app()->isBooted());
        /** @var array<int, int> $made */
        $made = [];
        $plugins = collect([
            $this->countedPlugin(990001, '2026-12-01 00:00:00', $made),
            $this->countedPlugin(990002, '2026-12-01 00:00:00', $made),
        ]);
        System::setRequestSession(Define::SYSTEM_KEY_SESSION_PLUGINS, $plugins);

        foreach (range(1, 5) as $i) {
            $classes = Plugin::getPluginScriptStyles();
            $this->assertCount(2, $classes);
        }
        $this->assertSame([990001 => 1, 990002 => 1], $made, 'one class for each plugin in the request');
        $first = Plugin::getPluginScriptStyles()->first();
        $this->assertSame($first, Plugin::getPluginScriptStyles()->first(), 'the same class');

        // a plugin changed (another updated_at): its class is made again
        $plugins[0]->setRawAttributes(array_merge($plugins[0]->getAttributes(), ['updated_at' => '2026-12-02 00:00:00']), true);
        Plugin::getPluginScriptStyles();
        $this->assertSame([990001 => 2, 990002 => 1], $made);

        // the request session cleared (a plugin, a table... saved: System::clearCache()): made again
        System::clearRequestSession(Plugin::REQUEST_CLASSES_KEY);
        Plugin::getPluginScriptStyles();
        $this->assertSame([990001 => 3, 990002 => 2], $made);

        // a new request (all of the request session cleared): made again
        System::clearRequestSession();
        System::setRequestSession(Define::SYSTEM_KEY_SESSION_PLUGINS, $plugins);
        Plugin::getPluginScriptStyles();
        $this->assertSame([990001 => 4, 990002 => 3], $made);
    }

    public function testAPluginSavedForgetsTheClasses(): void
    {
        System::setRequestSession(Plugin::REQUEST_CLASSES_KEY, ['1:page:' => new \stdClass()]);
        $plugin = new Plugin();
        $plugin->uuid = (string)\Illuminate\Support\Str::uuid();
        $plugin->plugin_name = 'MemoTestSavedPlugin';
        $plugin->plugin_view_name = 'MemoTestSaved';
        $plugin->plugin_types = PluginType::SCRIPT;
        $plugin->active_flg = false;
        $plugin->version = '1.0.0';
        $plugin->save();
        $this->assertNull(System::requestSession(Plugin::REQUEST_CLASSES_KEY));
    }
}
