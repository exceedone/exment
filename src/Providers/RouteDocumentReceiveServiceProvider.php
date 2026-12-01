<?php

namespace Exceedone\Exment\Providers;

use Exceedone\Exment\Providers\ExmentRouteServiceProvider as ServiceProvider;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

/**
 * The pages of the documents sent by mail (ISS02990, S5), for people who do not sign in:
 * /receive/{token}... (the first part is exment.document_receive_path).
 */
class RouteDocumentReceiveServiceProvider extends ServiceProvider
{
    /**
     * @var string
     */
    protected $namespace = 'Exceedone\Exment\Controllers';

    /**
     * @return void
     */
    public function map()
    {
        Route::group([
            'prefix' => url_join(\Exceedone\Exment\Services\Document\DocumentDeliveries::basePath(), '{token}'),
            'namespace' => $this->namespace,
            'middleware' => ['adminweb', 'exment.maintenance:public', 'throttle:60,1'],
            'where' => ['token' => '[0-9a-f]{40}'],
        ], function (Router $router) {
            $router->get('/', 'DocumentReceiveController@show');
            $router->get('pdf', 'DocumentReceiveController@pdf');
            $router->post('opened', 'DocumentReceiveController@opened');
            $router->get('download', 'DocumentReceiveController@download');
        });
    }
}
