<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Services\Automation\RunContext;
use Illuminate\Database\Eloquent\Model;

/**
 * The record of a run of an automation (ISS00165). What was done, not with what: the result of
 * each action without its values (personal data), the reason of a skip or a stop, what started it.
 * Removed after the days of the system setting (automation_run_days, 90 at first).
 *
 * @property int $id
 * @property int $flow_id
 * @property string $status
 * @property string|null $reason
 * @property bool $dry_run
 * @property string|null $trigger_table
 * @property int|null $trigger_id
 * @property string|null $actions
 * @property int|null $duration_ms
 * @property \Carbon\Carbon|null $created_at
 */
class AutomationRun extends Model
{
    public const UPDATED_AT = null;

    public const DEFAULT_DAYS = 90;

    /** purge() deletes this many records at a time, and at most PURGE_MAX in one run. */
    public const PURGE_PORTION = 1000;
    public const PURGE_MAX = 100000;

    protected $table = 'automation_runs';

    protected $guarded = ['id'];

    protected $casts = [
        'id' => 'integer',
        'flow_id' => 'integer',
        'dry_run' => 'boolean',
        'trigger_id' => 'integer',
        'duration_ms' => 'integer',
    ];

    /**
     * Keep the result of FlowRunner::run(). The values of the actions (what a test run shows) are
     * not kept: per action only its number, kind, status and error.
     *
     * @param array<string, mixed> $result FlowRunner::run()
     */
    public static function record(AutomationFlow $flow, RunContext $context, array $result, int $durationMs): self
    {
        $actions = array_map(function ($action) {
            return [
                'index' => intval($action['index'] ?? 0),
                'type' => strval($action['type'] ?? ''),
                'status' => strval($action['status'] ?? ''),
                'error' => strval($action['error'] ?? ''),
            ];
        }, (array) ($result['actions'] ?? []));
        $record = $context->record;

        return static::create([
            'flow_id' => $flow->id,
            'status' => strval($result['status'] ?? ''),
            'reason' => strval($result['reason'] ?? '') ?: null,
            'dry_run' => boolval($result['dry_run'] ?? false),
            'trigger_table' => $record !== null ? strval($record->custom_table->table_name) : null,
            'trigger_id' => $record !== null ? intval($record->id) : null,
            'actions' => strval(json_encode($actions)),
            'duration_ms' => max(0, $durationMs),
        ]);
    }

    /**
     * The actions of the run.
     *
     * @return array<int, array{index: int, type: string, status: string, error: string}>
     */
    public function actionResults(): array
    {
        $actions = json_decode(strval($this->actions), true);
        return is_array($actions) ? $actions : [];
    }

    /** The days a record is kept (system setting automation_run_days; 90 at first, 1 at least). */
    public static function days(): int
    {
        try {
            $days = System::automation_run_days();
        } catch (\Throwable $e) {
            $days = null;
        }
        return max(1, intval($days ?: static::DEFAULT_DAYS));
    }

    /**
     * Remove the records older than days(), the oldest first; returns how many. In portions, and at
     * most $max: a site with millions of old records loses them over some nights, not in one long
     * statement.
     */
    public static function purge(int $max = self::PURGE_MAX): int
    {
        $before = now()->subDays(static::days());
        $deleted = 0;
        while ($deleted < $max) {
            $portion = min(static::PURGE_PORTION, $max - $deleted);
            $count = \DB::table('automation_runs')->where('created_at', '<', $before)->orderBy('created_at')->orderBy('id')->limit($portion)->delete();
            $deleted += $count;
            if ($count < $portion) {
                break;
            }
        }
        return $deleted;
    }
}
