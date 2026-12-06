<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\ContractApp;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The page of the contracts (ContractApp): the figures and the lists of the contract pack, for the
 * people who may read its table, while the feature is on.
 */
class ContractAppController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('contract_app.header'), exmtrans('contract_app.header'), exmtrans('contract_app.description'), 'fa-file-text-o');
    }

    public function index(Request $request, Content $content): Content
    {
        if (!ContractApp::enabled()) {
            abort(404);
        }
        $this->AdminContent($content);
        $table = ContractApp::table();
        if (!isset($table) || !$table->hasPermission()) {
            $content->row(view('exment::contract_app.index', ['table' => null, 'summary' => null]));
            return $content;
        }
        $content->row(view('exment::contract_app.index', ['table' => $table, 'summary' => ContractApp::summary($table)]));
        return $content;
    }
}
