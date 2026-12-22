<?php

namespace Exceedone\Exment\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;

/**
 * Base route service provider for Exment. Loads the routes of the provider itself only.
 *
 * Laravel keeps the application route loader in a *static* property of
 * Illuminate\Foundation\Support\Providers\RouteServiceProvider, set by withRouting() in
 * bootstrap/app.php. That property is shared with every subclass, so each Exment route
 * provider would re-run the application route files (routes/web.php ...) before calling
 * its own map().
 *
 * Besides loading those files once per provider on every request, the re-run registers
 * the application routes again *after* Exment's own routes, and Laravel keeps only the
 * route registered last for the same method and URI. With an empty ADMIN_ROUTE_PREFIX
 * the Exment home route is "/" - the same URI as the welcome route of a new Laravel
 * application - so the admin screen was unreachable.
 *
 * The application routes are still loaded, once, by the application's own route provider.
 */
abstract class ExmentRouteServiceProvider extends ServiceProvider
{
    /**
     * The route providers of Exment whose refresh of the lookups of the routes is still to come, for
     * each application (the tests make several in one process).
     *
     * @var \WeakMap<object, int>|null
     */
    private static $refreshes;

    /**
     * As the parent, but the names and the actions of the routes are looked up again once for all the
     * route providers of Exment, not once for each: the lookups read every route of the application (a
     * thousand), and only the last time counts. It is done where the last provider did it, after the
     * routes of all of them are made.
     *
     * @return void
     */
    public function register()
    {
        $this->booted(function () {
            $this->setRootControllerNamespace();

            if ($this->routesAreCached()) {
                $this->loadCachedRoutes();
                return;
            }

            $this->loadRoutes();

            $refreshes = self::$refreshes ??= new \WeakMap();
            $app = $this->app;
            $refreshes->offsetSet($app, ($refreshes->offsetExists($app) ? $refreshes->offsetGet($app) : 0) + 1);
            $app->booted(function () use ($refreshes, $app) {
                $left = $refreshes->offsetGet($app) - 1;
                $refreshes->offsetSet($app, $left);
                if ($left > 0) {
                    return;
                }
                $routes = $app->make('router')->getRoutes();
                $routes->refreshNameLookups();
                $routes->refreshActionLookups();
            });
        });
    }

    /**
     * Load the routes of this provider, without re-running the application route files.
     *
     * The application loader is hidden from the parent implementation for the time it
     * loads the routes of this provider, and put back right after, so the application's
     * own route provider still loads them.
     *
     * @return void
     */
    protected function loadRoutes()
    {
        $appRoutes = self::$alwaysLoadRoutesUsing;

        parent::loadRoutesUsing(null);

        try {
            parent::loadRoutes();
        } finally {
            parent::loadRoutesUsing($appRoutes);
        }
    }
}
