<?php

namespace Exceedone\Exment\Services\ScheduledJobs;

use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Model\Plugin;
<<<<<<< HEAD
use Exceedone\Exment\Services\Automation\Triggers;
=======
use Exceedone\Exment\Services\CoreExtensions;
>>>>>>> dd4666fc4 (IdleChecks: an application tells whether a job of its own has nothing to do (CoreExtensions::addScheduleIdleCheck))
use Exceedone\Exment\Services\LogManagement\LogChain;
use Exceedone\Exment\Services\MaintenanceMode;
use Exceedone\Exment\Services\Plugin\PluginBootGuard;
use Exceedone\Exment\Services\Sync\SyncEngine;
use Exceedone\Exment\Services\SystemRequire\Tuning\ScheduleStatus;
use Illuminate\Console\Scheduling\Event;

/**
 * Whether a scheduled job has nothing to do now, so that "php artisan schedule:run" does not start
 * a PHP process for it. Each job is a process of its own that boots Exment and its plugins (about
 * half a second, more on a small server), and the jobs that run every few minutes are idle most of
 * the time: the planned start and end of a maintenance, the seal of the logs, the data sync, the
 * automations of trigger "schedule" and the batches of the plugins.
 *
 * The console only (ExmentServiceProvider::bootSchedule): the page "Scheduled jobs" and
 * "Run now" do not use it. A check that fails says "not idle", so the job runs as before.
 * EXMENT_SCHEDULE_SKIP_IDLE=false turns it off.
 *
 * A batch plugin tells whether it has something to do with a public static method of its class
 * PluginBatch: `public static function scheduleDue($plugin): bool` (false: nothing to do now, it
 * is not started). A plugin without it is started each time, as before.
 *
 * An application tells it for a job of its own with CoreExtensions::addScheduleIdleCheck().
 */
class IdleChecks
{
    /** The name of the method of a batch plugin's class that says whether it has something to do. */
    public const PLUGIN_METHOD = 'scheduleDue';

    protected const TICK = 'exment:maintenance tick';

    /**
     * The events found idle in this process (spl_object_id => true): skipped, not recorded as a run.
     *
     * @var array<int, bool>
     */
    protected static array $idle = [];

    public static function enabled(): bool
    {
        return boolval(config('exment.schedule_skip_idle', true));
    }

    /**
     * Whether the job of the event has nothing to do now (true: it is not started).
     */
    public static function idle(Event $event): bool
    {
        if (!static::enabled()) {
            return false;
        }
        $key = ScheduledJobs::key($event);
        $idle = static::check($key);
        if ($idle) {
            static::$idle[spl_object_id($event)] = true;
            // the tick (every minute) tells the pages that cron runs schedule:run: kept as a run of 0 seconds
            if ($key === static::TICK) {
                try {
                    ScheduleStatus::record($key, 0.0);
                } catch (\Throwable $e) {
                    // never stop the scheduler for this
                }
            }
        } else {
            unset(static::$idle[spl_object_id($event)]);
        }
        return $idle;
    }

    /**
     * Whether the event was skipped as idle in this process.
     */
    public static function wasIdle(Event $event): bool
    {
        return isset(static::$idle[spl_object_id($event)]);
    }

    /**
     * Whether the job of the key (as ScheduledJobs::key) has nothing to do now.
     */
    public static function check(string $key): bool
    {
        try {
            if ($key === static::TICK) {
                return !MaintenanceMode::tickDue();
            }
            if ($key === 'exment:log-seal') {
                return !LogChain::enabled() || !LogChain::hasKey();
            }
            if ($key === 'exment:sync') {
                return !SyncEngine::hasWork();
            }
            if ($key === 'exment:automation-schedule') {
                return !Triggers::used() || !Triggers::anyScheduleDue();
            }
            if (preg_match('/^exment:batch (\d+)$/D', $key, $m) === 1) {
                return static::pluginIdle(intval($m[1]));
            }
            // a job of an application (CoreExtensions::addScheduleIdleCheck())
            $check = CoreExtensions::scheduleIdleCheck($key);
            if (!is_null($check)) {
                return boolval($check());
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    /**
     * Whether the batch plugin says it has nothing to do now (its PluginBatch::scheduleDue()).
     */
    public static function pluginIdle(int $pluginId): bool
    {
        $plugin = Plugin::find($pluginId);
        if (!($plugin instanceof Plugin) || !$plugin->matchPluginType(PluginType::BATCH)) {
            return false;
        }
        return boolval(PluginBootGuard::run($plugin, 'schedule', function () use ($plugin) {
            $class = PluginType::getPluginClassName(PluginType::getEnum(PluginType::BATCH), $plugin);
            $method = is_string($class) ? [$class, static::PLUGIN_METHOD] : null;
            if (!is_callable($method)) {
                return false;
            }
            return !boolval($method($plugin));
        }, false));
    }

    /**
     * Forget the events found idle (for the tests).
     */
    public static function reset(): void
    {
        static::$idle = [];
    }
}
