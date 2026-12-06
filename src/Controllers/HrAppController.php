<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\HrApp;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The page of the people (HrApp): the people of the HR pack (personal data: what the viewer may read only), for the people
 * who may read their tables, while the feature is on.
 */
class HrAppController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('hr_app.header'), exmtrans('hr_app.header'), exmtrans('hr_app.description'), 'fa-users');
    }

    public function index(Request $request, Content $content): Content
    {
        if (!HrApp::enabled()) {
            abort(404);
        }
        $this->AdminContent($content);
        $content->row(view('exment::hr_app.index', ['summary' => HrApp::summary()]));
        return $content;
    }
}
