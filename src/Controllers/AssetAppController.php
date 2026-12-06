<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\AssetApp;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The page of the assets (AssetApp): the assets and the lending of the asset pack, for the people
 * who may read their tables, while the feature is on.
 */
class AssetAppController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('asset_app.header'), exmtrans('asset_app.header'), exmtrans('asset_app.description'), 'fa-cubes');
    }

    public function index(Request $request, Content $content): Content
    {
        if (!AssetApp::enabled()) {
            abort(404);
        }
        $this->AdminContent($content);
        $content->row(view('exment::asset_app.index', ['summary' => AssetApp::summary()]));
        return $content;
    }
}
