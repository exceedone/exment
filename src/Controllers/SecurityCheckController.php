<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Layout\Content;
use Exceedone\Exment\Services\SystemRequire\Security\SecurityCheck;
use Illuminate\Http\Request;

/**
 * The security check (ISS02833), next to Tuning: each item now / the good state /
 * how to fix it, with a button where Exment can fix it safely.
 * Only system administrators (Auth\Permission, "security_check").
 *
 * The page comes at once with the names of the items; the page then asks for each item (item()),
 * one after another, showing the progress. A result is kept for a while (KEEP_SECONDS), so that
 * opening the page again is quick; 「もう一度確かめる」 checks again.
 */
class SecurityCheckController extends AdminControllerBase
{
    /** How long the result of an item is kept. */
    public const KEEP_SECONDS = 600;

    public function __construct()
    {
        $this->setPageInfo(exmtrans('security_check.header'), exmtrans('security_check.header'), exmtrans('security_check.description'), 'fa-shield');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $this->AdminContent($content);
        $content->row(view('exment::security_check.index', [
            'check' => new SecurityCheck(),
            'serverItems' => SecurityCheck::serverItemsShown(),
            'itemUrl' => admin_urls('security_check', 'item', '__KEY__'),
            'firewallUrl' => admin_urls('security_check', 'firewall'),
        ]));
        return $content;
    }

    /**
     * One item, checked: its part of the page and when it was checked. Kept for KEEP_SECONDS
     * (?refresh=1: checked again).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function item(Request $request, string $key)
    {
        $items = (new SecurityCheck())->items();
        if (!isset($items[$key])) {
            abort(404);
        }
        $cacheKey = static::cacheKey($key);
        if (boolval($request->query('refresh'))) {
            \Cache::forget($cacheKey);
        }
        $kept = \Cache::get($cacheKey);
        if (!is_array($kept) || !isset($kept['html'], $kept['checked_at'])) {
            $kept = [
                'html' => view('exment::security_check._item', [
                    'item' => $items[$key],
                    'fixUrl' => admin_urls('security_check', 'fix'),
                ])->render(),
                'checked_at' => time(),
            ];
            \Cache::put($cacheKey, $kept, static::KEEP_SECONDS);
        }
        return response()->json($kept);
    }

    /** The key of the kept result of an item, of this site (sites may share a cache). */
    protected static function cacheKey(string $key): string
    {
        return 'exment_security_check:' . substr(hash('sha256', strval(config('app.key'))), 0, 16) . ':' . $key;
    }

    /** Forget the kept results (a fix changes them). */
    public static function forgetKept(): void
    {
        foreach (array_keys((new SecurityCheck())->items()) as $key) {
            \Cache::forget(static::cacheKey(strval($key)));
        }
    }

    /**
     * The test send of the item "a firewall in front of the site" (ISS02935): the page posts a
     * small body with the words firewalls refuse (an URL of localhost, an IP address, a path);
     * this answers that it arrived. An answer without the mark of Exment means something in
     * front refused it. Nothing is kept.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function firewall(Request $request)
    {
        return response()->json(['ok' => true, 'length' => mb_strlen(strval($request->input('probe', '')))]);
    }

    /**
     * Fix one item.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function fix(Request $request)
    {
        try {
            $done = (new SecurityCheck())->fix(strval($request->get('item')));
            static::forgetKept();
        } catch (\Throwable $ex) {
            \Log::error($ex);
            $done = false;
        }
        if ($done) {
            admin_toastr(exmtrans('security_check.fix_done'));
        } else {
            admin_toastr(exmtrans('security_check.fix_failed'), 'error');
        }
        return redirect(admin_url('security_check'));
    }
}
