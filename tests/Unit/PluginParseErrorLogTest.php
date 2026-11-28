<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\Plugin;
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
}
