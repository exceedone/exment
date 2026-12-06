<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\GeneralApp;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The page of general affairs (GeneralApp): the bookings and filings of the general affairs pack (the staff see the bookings), for the people
 * who may read their tables, while the feature is on.
 */
class GeneralAppController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('general_app.header'), exmtrans('general_app.header'), exmtrans('general_app.description'), 'fa-building');
    }

    public function index(Request $request, Content $content): Content
    {
        if (!GeneralApp::enabled()) {
            abort(404);
        }
        $this->AdminContent($content);
        $content->row(view('exment::general_app.index', ['summary' => GeneralApp::summary()]));
        return $content;
    }
}
