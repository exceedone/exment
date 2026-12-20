<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\Storage;

/**
 * The boot asks for the class of a plugin three times (its views, the routes of the pages, the
 * routes of the scripts and styles), and the constructor of a plugin may read the database: the
 * class is made once while the application boots. After the boot each call makes a new class,
 * as before.
 */
class PluginBootClassOnceTest extends FeatureTestBase
{
    protected const NAME = 'TestPluginBootOnce';
    protected const UUID = '9d6f1d0e-3b8a-4c39-9a51-2f3c7f0b0a21';
    /** what the constructor of the plugin counts */
    protected const COUNTER = 'exment_test_plugin_boot_once';

    /** @var Plugin|null */
    protected $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        if (isset($this->plugin)) {
            $this->plugin->delete();
        }
        Storage::disk(Define::DISKNAME_PLUGIN_LOCAL)->deleteDirectory(static::NAME);
        unset($GLOBALS[static::COUNTER]);
        Plugin::forgetBootClasses();
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    public function testThePluginClassIsMadeOnceInTheBoot(): void
    {
        $this->makePlugin();

        // a request: the application boots with the plugin
        $GLOBALS[static::COUNTER] = 0;
        $this->refreshApplication();
        $this->assertSame(1, $GLOBALS[static::COUNTER], 'the class of the plugin made more than once in the boot');

        // what the boot made with the class: the routes of the plugin
        $this->assertTrue(app('router')->has("exment.plugins.{$this->plugin->id}.get.index"), 'the routes of the plugin');

        // after the boot: one class in the request too (Plugin::REQUEST_CLASSES_KEY), a new one
        // in the next request (the request session cleared)
        $this->initAllTest();
        $find = function () {
            return Plugin::getByPluginTypes(PluginType::PAGE, true)->first(function ($class) {
                return $class->_plugin()->id == $this->plugin->id;
            });
        };
        $first = $find();
        $second = $find();
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame($first, $second);
        \Exceedone\Exment\Model\System::clearRequestSession();
        $third = $find();
        $this->assertNotNull($third);
        $this->assertNotSame($first, $third);
        $this->assertSame(3, $GLOBALS[static::COUNTER]);
    }

    protected function makePlugin(): void
    {
        $disk = Storage::disk(Define::DISKNAME_PLUGIN_LOCAL);
        $ns = 'App\\Plugins\\' . static::NAME;
        $disk->put(static::NAME . '/config.json', strval(json_encode([
            'plugin_name' => static::NAME,
            'plugin_view_name' => static::NAME,
            'uuid' => static::UUID,
            'version' => '1.0.0',
            'plugin_type' => 'page',
            'route' => [['method' => 'get', 'uri' => '', 'function' => 'index']],
        ])));
        $counter = static::COUNTER;
        $disk->put(static::NAME . '/Plugin.php', "<?php\nnamespace {$ns};\n\nclass Plugin extends \\Exceedone\\Exment\\Services\\Plugin\\PluginPageBase\n{\n    public function __construct(\$plugin)\n    {\n        parent::__construct(\$plugin);\n        \$GLOBALS['{$counter}'] = (\$GLOBALS['{$counter}'] ?? 0) + 1;\n    }\n\n    public function index()\n    {\n        return 'once';\n    }\n}\n");

        $plugin = new Plugin();
        $plugin->uuid = static::UUID;
        $plugin->plugin_name = static::NAME;
        $plugin->plugin_view_name = static::NAME;
        $plugin->plugin_types = PluginType::PAGE;
        $plugin->active_flg = true;
        $plugin->version = '1.0.0';
        $plugin->options = [];
        $plugin->save();
        $this->plugin = $plugin;

        System::clearCache();
        System::clearRequestSession();
    }
}
