<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\SalesApp;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The page of the sales outlook (SalesApp): the deals, orders and invoices of the sales pack, for
 * the people who may read their tables, while the feature is on.
 */
class SalesAppController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('sales_app.header'), exmtrans('sales_app.header'), exmtrans('sales_app.description'), 'fa-line-chart');
    }

    public function index(Request $request, Content $content): Content
    {
        if (!SalesApp::enabled()) {
            abort(404);
        }
        $this->AdminContent($content);
        $content->row(view('exment::sales_app.index', ['summary' => SalesApp::summary()]));
        return $content;
    }
}
