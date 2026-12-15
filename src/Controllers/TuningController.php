<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Layout\Content;
use Exceedone\Exment\Enums\SystemRequireCalledType;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DbMaintenance\DbMaintenance;
use Exceedone\Exment\Services\DbMaintenance\DbMaintenanceException;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\SystemRequire\SystemRequireList;
use Exceedone\Exment\Services\SystemRequire\Tuning\AutoTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\ConfigCacheTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\DebugLogTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\UnindexedColumnTuning;
use Illuminate\Http\Request;

/**
 * Tuning (ISS00414): what would make this site faster, and buttons for what can be
 * changed safely from the screen. Only system administrators (Auth\Permission, "tuning").
 *
 * The buttons only do what can be undone: make or remove the config cache, turn off
 * the system performance log. Each press is kept in the operation log (admin.log).
 */
class TuningController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('tuning.header'), exmtrans('tuning.header'), exmtrans('tuning.description'), 'fa-tachometer');
    }

    /**
     * Whether buttons may change a setting of the whole server (the config cache).
     * Turn it off where several sites share the code (a multi-tenant server).
     */
    public static function serverActionsAllowed(): bool
    {
        return boolval(config('exment.tuning_server_actions', true));
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $this->AdminContent($content);
        $content->row(view('exment::tuning.index', [
            'checkResult' => SystemRequireList::make(SystemRequireCalledType::TUNING),
            // the system requirements (PHP's limits, the permissions...), moved here from the system setting (ISS02828)
            'requireResult' => SystemRequireList::make(SystemRequireCalledType::WEB),
            'serverActions' => static::serverActionsAllowed(),
            'actionUrl' => admin_urls('tuning', 'action'),
            'autoItems' => (new AutoTuning())->available(),
            // what it did last (at the setup or here)
            'autoLast' => AutoTuning::last(),
            // the upkeep of the database (ISS02989), while its feature is on
            'db' => static::dbData(),
            // the performance advice, while its feature is on (ISS03041)
            'adviceUrl' => \Exceedone\Exment\Services\Features::allowed(\Exceedone\Exment\Services\Tuning\UsageMeter::FEATURE) ? admin_urls('tuning', 'advice') : null,
        ]));
        return $content;
    }

    /**
     * The performance advice (ISS03041): what would make the site faster, with its usage.
     *
     * @return Content
     */
    public function advice(Request $request, Content $content)
    {
        $this->setPageInfo(exmtrans('tuning.advice.header'), exmtrans('tuning.advice.header'), exmtrans('tuning.advice.description'), 'fa-tachometer');
        $this->AdminContent($content);
        $advice = new \Exceedone\Exment\Services\Tuning\TuningAdvice();
        $content->row(view('exment::tuning.advice', [
            'counted' => $advice->counted(),
            'dataCounted' => $advice->dataCounted(),
            'keepDays' => \Exceedone\Exment\Services\Tuning\UsageMeter::KEEP_DAYS,
            'slowPages' => $advice->slowPages(),
            'indexes' => $advice->indexes(),
            'regularColumns' => $advice->regularColumns(),
            // the estimates of the regular columns (ISS03088): counted by the job, read here
            'countedAt' => $advice->countedAt(),
            'conversionReachable' => $advice->conversionReachable(),
            'oldData' => $advice->oldData(),
            'settings' => $advice->settings(),
            'actionUrl' => admin_urls('tuning', 'action'),
            'tuningUrl' => admin_url('tuning'),
        ]));
        return $content;
    }

    /**
     * Run one of the buttons.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function action(Request $request)
    {
        $action = (string) $request->get('action');
        $serverWide = in_array($action, [ConfigCacheTuning::ACTION_CACHE, ConfigCacheTuning::ACTION_CLEAR], true);
        if ($serverWide && !static::serverActionsAllowed()) {
            abort(403);
        }

        // the tuning Exment can do by itself, the chosen items (AutoTuning)
        if ($action === 'auto') {
            // kept from the sites (SaaS) or the server-wide buttons off: not here
            if (!AutoTuning::enabled()) {
                abort(403);
            }
            $result = (new AutoTuning())->apply((array) $request->get('auto_tuning', []));
            if (count($result['failed']) > 0) {
                admin_toastr(exmtrans('tuning.action_failed'), 'error');
            } else {
                admin_toastr(exmtrans('tuning.action_done'));
            }
            return redirect(admin_url('tuning'));
        }

        // the upkeep of the database (ISS02989)
        if (in_array($action, ['db_analyze', 'db_optimize', 'db_plan'], true)) {
            return $this->dbAction($request, $action);
        }

        // the data of the advice counted now, by its scheduled job (ISS03041)
        if ($action === \Exceedone\Exment\Services\Tuning\TuningAdvice::ACTION_COUNT) {
            if (!\Exceedone\Exment\Services\Features::allowed(\Exceedone\Exment\Services\Tuning\UsageMeter::FEATURE)) {
                abort(404);
            }
            [$done, $reason] = \Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs::runNow(\Exceedone\Exment\Services\Tuning\TuningAdvice::COUNT_JOB, \Exment::getUserId());
            if ($done) {
                admin_toastr(exmtrans('tuning.advice.count_started'));
            } else {
                admin_toastr(\Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs::unavailableText($reason ?? 'failed') . ' ' . exmtrans('tuning.advice.count_command'), 'error');
            }
            return redirect()->to(admin_urls('tuning', 'advice'));
        }

        // the search index of the chosen columns, added in the background (ISS02927)
        if ($action === UnindexedColumnTuning::ACTION) {
            $started = (new UnindexedColumnTuning())->addIndexes((array) $request->get('choices', []));
            if ($started == 0) {
                admin_toastr(exmtrans('tuning.item.unindexed_columns.none_chosen'), 'error');
            } else {
                admin_toastr(exmtrans('tuning.item.unindexed_columns.started', ['count' => $started]));
            }
            return redirect(admin_url('tuning'));
        }

        try {
            switch ($action) {
                case ConfigCacheTuning::ACTION_CACHE:
                    // the same routine as AutoTuning (keeps the application of this request)
                    AutoTuning::cacheConfig();
                    break;
                case ConfigCacheTuning::ACTION_CLEAR:
                    \Artisan::call('config:clear');
                    break;
                case DebugLogTuning::ACTION:
                    System::logging_toggle_available(false);
                    System::clearCache();
                    break;
                default:
                    abort(404);
            }
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            \Log::error($ex);
            admin_toastr(exmtrans('tuning.action_failed'), 'error');
            return redirect(admin_url('tuning'));
        }

        admin_toastr(exmtrans('tuning.action_done'));
        return redirect(admin_url('tuning'));
    }

    /**
     * What the box of the upkeep of the database shows (null: the feature is off, or a database
     * Exment has no upkeep for).
     *
     * @return array<string, mixed>|null
     */
    protected static function dbData(): ?array
    {
        if (!Features::allowed(DbMaintenance::FEATURE) || !DbMaintenance::supported()) {
            return null;
        }
        try {
            $tables = DbMaintenance::tables(30);
        } catch (\Throwable $ex) {
            \Log::warning('[Exment] the upkeep of the database: the tables: ' . $ex->getMessage());
            return null;
        }
        return [
            'driver' => DbMaintenance::driver(),
            'tables' => $tables,
            'unused' => DbMaintenance::unusedIndexes(),
            'plan' => DbMaintenance::plan(),
            'log' => array_slice(DbMaintenance::log(), 0, 10),
            'diskFree' => DbMaintenance::diskFree(),
            'backup' => DbMaintenance::recentBackup() !== null,
            'backupDays' => DbMaintenance::BACKUP_DAYS,
        ];
    }

    /**
     * Refresh the statistics, compact a table, save the plan (system administrators, the feature on).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    protected function dbAction(Request $request, string $action)
    {
        if (!Features::allowed(DbMaintenance::FEATURE)) {
            abort(403);
        }
        $back = redirect(admin_url('tuning') . '#tuning-db');
        $userId = \Exment::getUserId();
        try {
            if ($action === 'db_analyze') {
                $done = DbMaintenance::analyze(array_values(array_map('strval', (array) $request->get('tables', []))), is_numeric($userId) ? intval($userId) : null);
                admin_toastr(exmtrans('tuning.db.analyzed', ['count' => count($done)]));
            } elseif ($action === 'db_optimize') {
                // the page asks to confirm that the table is copied and locked a moment
                if (!$request->boolean('understood')) {
                    admin_toastr(exmtrans('tuning.db.errors.understood'), 'error');
                    return $back;
                }
                $result = DbMaintenance::optimize(strval($request->get('table')), is_numeric($userId) ? intval($userId) : null, $request->boolean('without_backup'));
                admin_toastr(exmtrans('tuning.db.optimized', ['table' => $result['table'], 'before' => DbMaintenance::mb($result['before']), 'after' => DbMaintenance::mb($result['after']), 'seconds' => $result['seconds']]));
            } else {
                $hour = $request->get('hour');
                DbMaintenance::savePlan(is_numeric($hour) && intval($hour) >= 0 && intval($hour) <= 23 ? intval($hour) : null, array_values(array_map('strval', (array) $request->get('optimize', []))), $request->boolean('analyze'));
                admin_toastr(exmtrans('tuning.db.plan_saved'));
            }
        } catch (DbMaintenanceException $ex) {
            admin_toastr($ex->text(), 'error');
        } catch (\Throwable $ex) {
            \Log::error($ex);
            admin_toastr(exmtrans('tuning.action_failed'), 'error');
        }
        return $back;
    }
}
