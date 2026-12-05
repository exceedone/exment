<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\LogManagement\LogChain;
use Exceedone\Exment\Services\LogManagement\LogConnection;
use Exceedone\Exment\Services\LogManagement\LogForward;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The chain of the logs (ISS00150, stage 2), for the system administrators while the feature is
 * on: whether there is a key (never the key), where the copies go (the kind only), the last check
 * and its result, the cuts (old rows deleted by the retention), and a check now.
 */
class LogIntegrityController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('log_integrity.header'), exmtrans('log_integrity.header'), exmtrans('log_integrity.description'), 'fa-link');
    }

    protected static function guard(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator() || !LogChain::enabled()) {
            abort(403);
        }
    }

    public function index(Request $request, Content $content): Content
    {
        static::guard();
        $this->AdminContent($content);
        $content->row(view('exment::log_integrity.index', [
            'hasKey' => LogChain::hasKey(),
            'keyCount' => count(LogChain::keys()),
            'forward' => LogForward::driver(),
            'verified' => LogChain::verified(),
            'tables' => array_keys(LogChain::tables()),
            'cuts' => LogConnection::db()->table('log_chain_cuts')->orderByDesc('id')->limit(50)->get(),
        ]));
        return $content;
    }

    public function verify(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        if (LogChain::hasKey()) {
            LogChain::seal();
            LogChain::runVerify();
            admin_toastr(exmtrans('common.message.success_execute'));
        }
        return redirect()->to(admin_url('log_integrity'));
    }
}
