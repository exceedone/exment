<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\ClassLoader;
use Exceedone\Exment\Services\Plugin\PluginBootGuard;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

class PluginParseErrorLogTest extends UnitTestBase
{
    protected const NAME = 'TestPluginParseErrorLog';

    protected function tearDown(): void
    {
        PluginBootGuard::forget([static::NAME]);
        parent::tearDown();
    }

    public function testAParseErrorIsLoggedOnceForThePlugin(): void
    {
        $plugin = new Plugin();
        $plugin->plugin_name = static::NAME;
        PluginBootGuard::forget([static::NAME]);

        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            if (strpos($event->message, '[Exment] plugin ' . static::NAME . ':') === 0) {
                $logged[] = $event->message;
            }
        });

        // the same file fails in each step that loads the plugin
        $error = new \ParseError('syntax error, unexpected end of file');
        foreach (['views', 'routes', 'scripts and styles', 'plugins loaded'] as $step) {
            PluginBootGuard::report($plugin, $step, $error);
        }
        $this->assertCount(1, $logged, implode("\n", $logged));
        $this->assertStringContainsString('ParseError: syntax error, unexpected end of file', $logged[0]);

        // another error is still logged for each step
        $other = new \RuntimeException('broken');
        PluginBootGuard::report($plugin, 'views', $other);
        PluginBootGuard::report($plugin, 'routes', $other);
        $this->assertCount(3, $logged, implode("\n", $logged));
    }

    /**
     * On a site the ParseError is caught by the class loader of the plugins (it never reaches the
     * steps): it is logged once for the plugin, without the stack trace, not on every request.
     */
    public function testAParseErrorFoundByTheClassLoaderIsLoggedOnce(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exment_parse_error_' . uniqid();
        mkdir($dir);
        $file = $dir . DIRECTORY_SEPARATOR . 'Plugin.php';
        file_put_contents($file, "<?php\nnamespace App\\Plugins\\" . static::NAME . ";\nclass Plugin extends {\n");
        PluginBootGuard::forget([static::NAME]);

        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $message = $event->message;
            $text = $message instanceof \Throwable ? get_class($message) . ': ' . $message->getMessage() : strval($message);
            if (strpos($text, static::NAME) !== false || strpos($text, 'ParseError') !== false) {
                $logged[] = $text;
            }
        });

        try {
            // a loader for each request: the class is looked for again on each one
            foreach ([1, 2, 3] as $request) {
                (new ClassLoader())
                    ->registerDir($dir, 'App\\Plugins\\' . static::NAME)
                    ->loadClass('App\\Plugins\\' . static::NAME . '\\Plugin');
            }
        } finally {
            @unlink($file);
            @rmdir($dir);
        }

        $this->assertCount(1, $logged, implode("\n", $logged));
        $this->assertStringStartsWith('[Exment] plugin ' . static::NAME . ': ', $logged[0]);
        $this->assertStringContainsString('ParseError: syntax error', $logged[0]);
        $this->assertStringNotContainsString('Stack trace', $logged[0]);
    }
}
