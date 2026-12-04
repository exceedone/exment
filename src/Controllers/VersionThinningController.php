<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\VersionThinning;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The thinning of the older versions of the attachments (ISS02982), for the system administrators
 * while the feature is on: the policy, the preview (how many versions and bytes would go), run it
 * now, the trash (brought back), and the record of the nights.
 */
class VersionThinningController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('version_thinning.header'), exmtrans('version_thinning.header'), exmtrans('version_thinning.description'), 'fa-scissors');
    }

    protected static function guard(): void
    {
        // the class, not the alias \Exment: after the alias PHPStan read the facade wrongly (QrCodeAliasTest)
        $user = app(\Exceedone\Exment\Exment::class)->user();
        if (!($user instanceof LoginUser) || !AccountSuspensions::isAdministratorLogin($user) || !VersionThinning::enabled()) {
            abort(403);
        }
    }

    protected static function me(): ?int
    {
        $id = app(\Exceedone\Exment\Exment::class)->getUserId();
        return is_null($id) ? null : intval($id);
    }

    public function index(Request $request, Content $content): Content
    {
        static::guard();
        $this->AdminContent($content);
        $content->row(view('exment::version_thinning.index', [
            'settings' => VersionThinning::settings(),
            // the preview reads the sizes of the files: only when asked
            'preview' => $request->boolean('preview') ? VersionThinning::preview() : session('version_thinning_preview'),
            'trash' => VersionThinning::trash(),
            // the storage (stage 2b)
            'stats' => VersionThinning::stats(),
            'monthly' => VersionThinning::monthly(),
            // the policies of the tables (stage 2a)
            'tables' => static::tables(),
            'log' => VersionThinning::log(),
            'url' => admin_url('version_thinning'),
        ]));
        return $content;
    }

    public function settings(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate([
            'mode' => 'required|in:' . implode(',', VersionThinning::MODES),
            'count' => 'required|integer|min:1|max:10000',
            'days' => 'required|integer|min:0|max:36500',
            'max' => 'required|integer|min:1|max:10000',
            'batch' => 'required|integer|min:1|max:100000',
            'trash_days' => 'required|integer|min:1|max:3650',
            'ia_days' => 'nullable|integer|min:0|max:3650',
        ]);
        $values = $request->only(['mode', 'count', 'days', 'max', 'batch', 'trash_days', 'ia_days']);
        // a policy that removes more: how many first, saved once the count is confirmed
        $settings = array_merge(VersionThinning::settings(), array_map(fn ($v) => is_numeric($v) ? intval($v) : $v, $values));
        $now = count(VersionThinning::candidates());
        $after = VersionThinning::preview($settings);
        if ($after['versions'] > $now && strval($request->get('confirm', '')) !== strval($after['versions'])) {
            admin_toastr(exmtrans('version_thinning.confirm_needed', ['count' => $after['versions']]), 'warning');
            return redirect()->to(admin_url('version_thinning'))->withInput()->with('version_thinning_confirm', $after)->with('version_thinning_preview', $after);
        }
        VersionThinning::save($values);
        admin_toastr(trans('admin.save_succeeded'));
        return redirect()->to(admin_url('version_thinning'))->with('version_thinning_preview', $after);
    }

    /**
     * The tables of the site (not the system tables) with their policies: name => [label, policy].
     *
     * @return array<string, array{label: string, policy: array<string, mixed>|null}>
     */
    protected static function tables(): array
    {
        $out = [];
        foreach (\Exceedone\Exment\Model\CustomTable::allRecords() as $table) {
            if (boolval($table->system_flg)) {
                continue;
            }
            $out[strval($table->table_name)] = [
                'label' => strval($table->table_view_name),
                'policy' => VersionThinning::normalizePolicy($table->getOption('version_policy')),
            ];
        }
        return $out;
    }

    /**
     * The policies of the tables (stage 2a). Policies that remove more than now: how many first,
     * saved once the count is confirmed (as the policy of the site).
     */
    public function policies(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate([
            'policies' => 'array',
            'policies.*.mode' => 'required|in:' . implode(',', VersionThinning::POLICY_MODES),
            'policies.*.count' => 'nullable|integer|min:1|max:10000',
            'policies.*.days' => 'nullable|integer|min:0|max:36500',
            'policies.*.max' => 'nullable|integer|min:1|max:10000',
        ]);
        $tables = static::tables();
        $policies = array_intersect_key((array)$request->get('policies', []), $tables);
        // a version the new policies remove and the ones of now do not: a table made stricter asks
        // first, even when another one is made looser in the same save (the total may not grow)
        $nowIds = array_keys(VersionThinning::candidates());
        $newIds = array_diff(array_keys(VersionThinning::candidates(null, null, null, $policies)), $nowIds);
        $after = VersionThinning::preview(null, null, $policies);
        if (count($newIds) > 0 && strval($request->get('confirm', '')) !== strval($after['versions'])) {
            admin_toastr(exmtrans('version_thinning.confirm_needed', ['count' => $after['versions']]), 'warning');
            return redirect()->to(admin_url('version_thinning') . '#version-thinning-tables')->withInput()
                ->with('version_thinning_tables_confirm', $after)->with('version_thinning_preview', $after);
        }
        VersionThinning::saveTablePolicies($policies);
        admin_toastr(trans('admin.save_succeeded'));
        return redirect()->to(admin_url('version_thinning') . '#version-thinning-tables')->with('version_thinning_preview', $after);
    }

    /**
     * Count the storage now (the night counts it too), with a part of the sizes not known yet.
     */
    public function stats(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        VersionThinning::fillSizes();
        VersionThinning::makeStats();
        admin_toastr(exmtrans('common.message.success_execute'));
        return redirect()->to(admin_url('version_thinning') . '#version-thinning-storage');
    }

    public function run(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $result = VersionThinning::run(static::me());
        admin_toastr(exmtrans('version_thinning.ran', ['trashed' => $result['trashed'], 'size' => bytesToHuman($result['bytes']), 'purged' => $result['purged']]));
        return redirect()->to(admin_url('version_thinning'));
    }

    public function restore(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $count = VersionThinning::restore(null, static::me());
        admin_toastr(exmtrans('version_thinning.restored', ['count' => $count]));
        return redirect()->to(admin_url('version_thinning'));
    }
}
