<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\CoreExtensions;
use Exceedone\Exment\Services\StorageUsage;
use ExmentAdminCore\Admin\Auth\Database\OperationLog as OperationLogModel;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The page "Storage usage" (ISS03075), for the system administrators while the feature is on:
 * the breakdown of the storage, the largest tables and folders, and the temporary files left
 * behind (deleted only when old enough, see StorageUsage::clean()).
 */
class StorageUsageController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('storage_usage.header'), exmtrans('storage_usage.header'), exmtrans('storage_usage.description'), 'fa-hdd-o');
    }

    protected static function guard(): void
    {
        // the class, not the alias \Exment (as VersionThinningController)
        $user = app(\Exceedone\Exment\Exment::class)->user();
        if (!($user instanceof LoginUser) || !AccountSuspensions::isAdministratorLogin($user) || !StorageUsage::enabled()) {
            abort(403);
        }
    }

    public function index(Request $request, Content $content): Content
    {
        static::guard();
        $this->AdminContent($content);
        $breakdown = StorageUsage::breakdown($request->boolean('refresh'));

        // what an application built on Exment adds on the top (as the quota of a SaaS)
        $sections = [];
        foreach (CoreExtensions::storageUsageSections() as $section) {
            try {
                $html = $section($breakdown);
                if (is_string($html) && $html !== '') {
                    $sections[] = $html;
                }
            } catch (\Throwable $e) {
                Log::warning('[Exment] storage usage: a section could not be shown: ' . $e->getMessage());
            }
        }

        $content->row(view('exment::storage_usage.index', [
            'breakdown' => $breakdown,
            'sections' => $sections,
            'cacheMinutes' => intdiv(StorageUsage::CACHE_SECONDS, 60),
            'minAgeMinutes' => StorageUsage::minAgeMinutes(),
            'now' => StorageUsage::now(),
            'url' => admin_url('storage_usage'),
        ]));
        return $content;
    }

    public function clean(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $result = StorageUsage::clean();

        // what and how much, not the names of the files
        $detail = [
            'action' => 'clean_temporary_files',
            'files' => $result['files'],
            'bytes' => $result['bytes'],
            'kept' => $result['kept'],
            'partial' => $result['partial'],
            'busy' => $result['busy'],
            'min_age_minutes' => StorageUsage::minAgeMinutes(),
            'locations' => $result['locations'],
        ];
        $userId = app(\Exceedone\Exment\Exment::class)->getUserId();
        Log::info('[Exment] storage usage: temporary files deleted', ['user_id' => $userId] + $detail);
        try {
            OperationLogModel::create([
                'user_id' => $userId ?? 0,
                'path' => 'storage_usage/clean',
                'method' => substr($request->method(), 0, 10),
                'ip' => strval(\Exceedone\Exment\Services\LogManagement\LogPrivacy::ip($request->getClientIp())),
                'input' => json_encode($detail, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            // the log file has it
        }

        $message = exmtrans($result['partial'] ? 'storage_usage.message.deleted_partial' : 'storage_usage.message.deleted', [
            'count' => $result['files'],
            'size' => bytesToHuman($result['bytes']),
        ]);
        if ($result['busy']) {
            $message .= ' ' . exmtrans('storage_usage.message.busy');
        }
        admin_toastr($message, $result['busy'] || $result['partial'] ? 'warning' : 'success');
        return redirect(admin_url('storage_usage'));
    }
}
