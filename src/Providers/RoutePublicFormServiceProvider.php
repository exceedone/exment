<?php

namespace Exceedone\Exment\Providers;

use Illuminate\Support\Facades\Route;
use Exceedone\Exment\Providers\ExmentRouteServiceProvider as ServiceProvider;
use Illuminate\Routing\Router;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Site\PublicFormPaths;

class RoutePublicFormServiceProvider extends ServiceProvider
{
    use PluginPublicTrait;

    /**
     * This namespace is applied to your controller routes.
     *
     * In addition, it is set as the URL generator's root namespace.
     *
     * @var string
     */
    protected $namespace = 'Exceedone\Exment\Controllers';

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        $this->mapExmentPublicFormWebRotes();
    }

    /**
     * @return void
     */
    protected function mapExmentPublicFormWebRotes()
    {
        if (!canConnection() || !hasTable(SystemTableName::SYSTEM) || !System::publicform_available()) {
            return;
        }

        // the old place (/publicform/{key}) as before, and the new place under the public prefix
        // (/<public>/forms/{key}, ISS03105) that answers only while the feature "public_site" is
        // used. Both are registered whatever the feature is (the routes may be cached).
        $this->mapPublicFormRoutes(PublicFormPaths::legacyBase(), []);
        if (PublicFormPaths::hasPublicBase()) {
            $this->mapPublicFormRoutes(PublicFormPaths::publicBase(), ['admin.feature:' . Features::PUBLIC_SITE]);
        }


        // Append Plugin public ----------------------------------------------------
        $public_form = PublicForm::getPublicFormByRequest();
        if (!$public_form) {
            return;
        }

        foreach ($public_form->getCssJsPlugins() as $plugin) {
            /** @var \Exceedone\Exment\Model\Plugin $plugin */
            $this->pluginScriptStyleRoute($plugin, $public_form->getBasePath(), 'publicform_plugin_public');
        }
    }

    /**
     * The pages of the public forms under a place.
     *
     * @param string[] $before the middleware run first
     * @return void
     */
    protected function mapPublicFormRoutes(string $base, array $before)
    {
        Route::group([
            'prefix'        => url_join($base, '{form_key}'),
            'namespace'     => $this->namespace,
            'middleware'    => array_merge($before, ['adminweb', 'publicform']),
        ], function (Router $router) {
            $router->get('/', 'PublicFormController@index');
            // the script that puts the form in a web site (ISS02942)
            $router->get('embed.js', 'PublicFormController@embedJs');
            $router->post('/', 'PublicFormController@backed');
            $router->get('/confirm', 'PublicFormController@redirect');
            $router->post('/confirm', 'PublicFormController@confirm');
            $router->get('/create', 'PublicFormController@redirect');
            $router->post('/create', 'PublicFormController@create');
            $router->get('files/{uuid}', 'FileController@downloadPublicForm');
            $router->post('tmpimages', 'FileController@uploadTempImagePublicForm');
            $router->get('tmpfiles/{uuid}', 'FileController@downloadTempFilePublicForm');
        });
    }
}
