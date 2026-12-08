<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\ExpenseApp;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The page of the expenses (ExpenseApp): the claims of the request pack (an applicant sees their own), for the people
 * who may read their tables, while the feature is on.
 */
class ExpenseAppController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('expense_app.header'), exmtrans('expense_app.header'), exmtrans('expense_app.description'), 'fa-jpy');
    }

    public function index(Request $request, Content $content): Content
    {
        if (!ExpenseApp::enabled()) {
            abort(404);
        }
        $this->AdminContent($content);
        $content->row(view('exment::expense_app.index', ['summary' => ExpenseApp::summary()]));
        return $content;
    }
}
