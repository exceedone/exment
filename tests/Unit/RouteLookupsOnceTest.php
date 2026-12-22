<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Providers\ExmentRouteServiceProvider;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;

/**
 * The names and the actions of the routes are looked up again once for all the route providers of
 * Exment (ExmentRouteServiceProvider::register()), after the routes of all of them are made.
 */
class RouteLookupsOnceTest extends UnitTestBase
{
    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    /**
     * @return array<int, ExmentRouteServiceProvider>
     */
    protected function providers(): array
    {
        return array_values($this->app->getProviders(ExmentRouteServiceProvider::class));
    }

    /**
     * The lookups of a collection, made again from its routes, are the ones it has.
     */
    protected function assertLookupsAreComplete(): void
    {
        $routes = Route::getRoutes();
        $this->assertInstanceOf(RouteCollection::class, $routes);
        $lookups = fn () => \Closure::bind(fn () => [array_keys($this->nameList), array_keys($this->actionList)], $routes, RouteCollection::class)();
        $before = $lookups();
        $this->assertGreaterThan(100, count($before[0]) + count($before[1]));
        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
        $this->assertEqualsCanonicalizing($lookups()[0], $before[0]);
        $this->assertEqualsCanonicalizing($lookups()[1], $before[1]);
    }

    public function testTheLookupsAreCompleteAfterTheBoot(): void
    {
        $this->assertGreaterThan(5, count($this->providers()));
        $this->assertLookupsAreComplete();
    }

    public function testTheRoutesOfAllTheProvidersAreFoundAndTheLookupsAreMadeOnce(): void
    {
        // an application that is not booted yet, with the route providers of Exment only
        $counted = new class () extends RouteCollection {
            /** @var array<int, int> how many routes there were at each refresh of the names */
            public $refreshes = [];

            public function refreshNameLookups()
            {
                $this->refreshes[] = count($this->allRoutes);
                parent::refreshNameLookups();
            }
        };
        $router = $this->app->make('router');
        $previous = $router->getRoutes();
        $this->assertInstanceOf(RouteCollection::class, $previous);
        $booted = fn (?bool $value) => \Closure::bind(function () use ($value) {
            $callbacks = $this->bootedCallbacks;
            if (is_null($value)) {
                return $callbacks;
            }
            $this->booted = $value;
            $this->bootedCallbacks = [];
            return $callbacks;
        }, $this->app, \Illuminate\Foundation\Application::class)();
        $kept = $booted(false);
        \Closure::bind(function () use ($counted) {
            $this->routes = $counted;
        }, $router, \Illuminate\Routing\Router::class)();
        try {
            foreach ($this->providers() as $provider) {
                $class = get_class($provider);
                $again = new $class($this->app);
                $again->register();
                $again->callBootedCallbacks();
            }
            $this->assertSame([], $counted->refreshes, 'not before the application is booted');
            $callbacks = $booted(true);
            foreach ($callbacks as $callback) {
                $callback($this->app);
            }
            $this->assertCount(1, $counted->refreshes);
            $this->assertSame(count($counted->getRoutes()), count(array_unique(array_map('spl_object_id', $counted->getRoutes()))));
            $this->assertSame([count(\Closure::bind(fn () => $this->allRoutes, $counted, RouteCollection::class)())], $counted->refreshes, 'after the routes of all of them');
            $this->assertLookupsAreComplete();
        } finally {
            $router->setRoutes($previous);
            \Closure::bind(function () use ($kept) {
                $this->booted = true;
                $this->bootedCallbacks = $kept;
            }, $this->app, \Illuminate\Foundation\Application::class)();
        }
    }

    /** the routes of a plugin: there when it is on, not when it is off (the next request) */
    public function testTheRoutesOfAPluginFollowItsSwitch(): void
    {
        $plugin = Plugin::query()->where('plugin_name', 'TestPluginPage')->firstOrFail();
        $names = function () use ($plugin): int {
            return count(array_filter(array_keys(Route::getRoutes()->getRoutesByName()), fn ($name) => str_starts_with($name, "exment.plugins.{$plugin->id}.")));
        };
        try {
            $plugin->active_flg = 1;
            $plugin->save();
            $this->refreshApplication();
            System::clearRequestSession();
            $this->assertGreaterThan(0, $names());

            $plugin->active_flg = 0;
            $plugin->save();
            $this->refreshApplication();
            $this->assertSame(0, $names());
        } finally {
            $plugin->active_flg = 1;
            $plugin->save();
        }
    }
}
