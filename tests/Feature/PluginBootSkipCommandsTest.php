<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\ExmentServiceProvider;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Providers\PluginServiceProvider;
use Exceedone\Exment\Services\Plugin\PluginBootGuard;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * exment:update and cache:clear (the commands that bring a site back) boot without reading the
 * plugins: a plugin whose file stops PHP when it is read cannot stop them. Other commands and the
 * pages read the plugins as before, and a plugin that throws when it is read is logged and left out.
 */
class PluginBootSkipCommandsTest extends FeatureTestBase
{
    protected const FLAG = 'exment_test_plugin_boot_read';

    /** @var array<string, Plugin> */
    protected $plugins = [];

    /** @var array<mixed>|null */
    protected $argv;

    /** @var array<MessageLogged> */
    protected $logged = [];

    protected function setUp(): void
    {
        $this->argv = $_SERVER['argv'] ?? null;
        parent::setUp();
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->argv;
        foreach ($this->plugins as $name => $plugin) {
            $plugin->delete();
            Storage::disk(Define::DISKNAME_PLUGIN_LOCAL)->deleteDirectory($name);
        }
        PluginBootGuard::forget(array_keys($this->plugins));
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    public function testTheCommandsFound(): void
    {
        $this->assertTrue(PluginBootGuard::skipsBoot(['artisan', 'exment:update']));
        $this->assertTrue(PluginBootGuard::skipsBoot(['artisan', 'exment:update', '--force']));
        $this->assertTrue(PluginBootGuard::skipsBoot(['/var/www/exment/artisan', 'cache:clear']));
        $this->assertTrue(PluginBootGuard::skipsBoot(['artisan', '--env=production', '-q', 'cache:clear']));

        $this->assertFalse(PluginBootGuard::skipsBoot(['artisan']));
        $this->assertFalse(PluginBootGuard::skipsBoot(['artisan', 'list']));
        $this->assertFalse(PluginBootGuard::skipsBoot(['artisan', 'queue:work']));
        $this->assertFalse(PluginBootGuard::skipsBoot(['artisan', 'route:cache']));
        $this->assertFalse(PluginBootGuard::skipsBoot(['artisan', 'config:clear']));
        $this->assertFalse(PluginBootGuard::skipsBoot(['artisan', 'help', 'cache:clear']));
        $this->assertFalse(PluginBootGuard::skipsBoot(['artisan', 'exment:update-check']));
        $this->assertTrue(PluginBootGuard::skipsBoot(['C:\exment\artisan', 'cache:clear']));
        $this->assertFalse(PluginBootGuard::skipsBoot(['vendor/bin/phpunit', 'cache:clear']));
        $this->assertFalse(PluginBootGuard::skipsBoot(['vendor/bin/phpunit', '--filter', 'cache:clear']));
        $this->assertFalse(PluginBootGuard::skipsBoot([]));
    }

    public function testTheRecoveryCommandsDoNotReadThePlugins(): void
    {
        $read = $this->makePlugin('TestPluginSkipRead', false);
        $throws = $this->makePlugin('TestPluginSkipThrows', true);

        // the boot of each command: neither plugin is read
        foreach ([
            ['artisan', 'cache:clear'],
            ['artisan', '-q', 'cache:clear'],
            ['artisan', 'exment:update', '--force'],
        ] as $argv) {
            $_SERVER['argv'] = $argv;
            $this->refreshApplication();
            $this->initAllTest();
            $this->assertTrue(PluginBootGuard::skipsBoot(), implode(' ', $argv));
            $this->assertNotRead($read, implode(' ', $argv));
            $this->assertNotRead($throws, implode(' ', $argv));
        }

        // what exment:update runs in the same process, and cache:clear: still not read
        foreach (['cache:clear', 'config:clear', 'route:clear', 'view:clear'] as $command) {
            $this->assertSame(0, Artisan::call($command), $command);
        }
        $this->assertNotRead($read, 'the commands');
        $this->assertNotRead($throws, 'the commands');

        // another command: the boot reads the plugins as before; the one that throws is logged
        // and left out, the other is loaded
        $_SERVER['argv'] = ['artisan', 'list'];
        $this->assertFalse(PluginBootGuard::skipsBoot());
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logged[] = $event;
        });
        $this->callProtected($this->app->getProvider(ExmentServiceProvider::class), 'load');
        $this->callProtected($this->app->getProvider(PluginServiceProvider::class), 'map');

        $this->assertTrue(isset($GLOBALS[static::FLAG][$read]), "{$read} was not read");
        $this->assertTrue(class_exists("App\\Plugins\\{$read}\\Plugin", false));
        $this->assertTrue(isset($GLOBALS[static::FLAG][$throws]), "{$throws} was not read");
        $this->assertFalse(class_exists("App\\Plugins\\{$throws}\\Plugin", false));
        $pages = Plugin::getByPluginTypes(PluginType::PAGE, true)->map(function ($page) {
            return get_class($page);
        })->values()->all();
        $this->assertContains("App\\Plugins\\{$read}\\Plugin", $pages);
        $this->assertNotContains("App\\Plugins\\{$throws}\\Plugin", $pages);

        $errors = collect($this->logged)->filter(function (MessageLogged $event) {
            return $event->level === 'error';
        })->map(function (MessageLogged $event) {
            $message = $event->message;
            if (isset($event->context['exception']) && $event->context['exception'] instanceof \Throwable) {
                $message .= ' ' . $event->context['exception']->getMessage();
            }
            return strval($message);
        })->implode("\n");
        $this->assertStringContainsString("broken when read ({$throws})", $errors);

        // a page and a new boot of another command with the plugin that throws
        $this->refreshApplication();
        $this->initAllTest();
        $this->assertFalse(PluginBootGuard::skipsBoot());
        $this->get(admin_url('auth/login'))->assertStatus(200);
    }

    protected function assertNotRead(string $name, string $when): void
    {
        $this->assertFalse(isset($GLOBALS[static::FLAG][$name]), "{$name} was read ({$when})");
        $this->assertFalse(class_exists("App\\Plugins\\{$name}\\Plugin", false), "{$name} was loaded ({$when})");
    }

    /**
     * A page plugin whose file says it was read, and throws then when $throws.
     */
    protected function makePlugin(string $prefix, bool $throws): string
    {
        // a new name in each run: a file is read once in a process
        $name = $prefix . Str::random(8);
        $uuid = strval(Str::uuid());
        $ns = 'App\\Plugins\\' . $name;
        $disk = Storage::disk(Define::DISKNAME_PLUGIN_LOCAL);
        $disk->put($name . '/config.json', strval(json_encode([
            'plugin_name' => $name,
            'plugin_view_name' => $name,
            'uuid' => $uuid,
            'version' => '1.0.0',
            'plugin_type' => 'page',
        ])));
        $body = "<?php\nnamespace {$ns};\n\n\$GLOBALS['" . static::FLAG . "']['{$name}'] = true;\n\n";
        $body .= $throws
            ? "throw new \\RuntimeException('broken when read ({$name})');\n"
            : "class Plugin extends \\Exceedone\\Exment\\Services\\Plugin\\PluginPageBase\n{\n}\n";
        $disk->put($name . '/Plugin.php', $body);

        $plugin = new Plugin();
        $plugin->uuid = $uuid;
        $plugin->plugin_name = $name;
        $plugin->plugin_view_name = $name;
        $plugin->plugin_types = PluginType::PAGE;
        $plugin->active_flg = true;
        $plugin->version = '1.0.0';
        $plugin->options = [];
        $plugin->save();
        $this->plugins[$name] = $plugin;

        System::clearCache();
        System::clearRequestSession();
        return $name;
    }

    /**
     * @param object $object
     * @return mixed
     */
    protected function callProtected($object, string $method)
    {
        $reflection = new \ReflectionMethod($object, $method);
        return $reflection->invoke($object);
    }
}
