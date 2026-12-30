<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Jobs\AutomationRunJob;
use Exceedone\Exment\Model\AutomationFlow;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\SavedEffects;
use Illuminate\Support\Facades\Schema;

/**
 * What starts the automations by themselves (ISS00165, PR 4): only while the feature is used, only
 * the flows turned on. Each run goes through Automations::run(), so as in PR 1 the flow runs as the
 * person who made it, checked at each run (FlowRunner::creator), within the limits of RunLimits.
 * An automation never stops what started it: an error is logged, and the save goes on.
 * With a queue worker, the flows of a record saved or of a step of a workflow run in a job after
 * the save (AutomationRunJob, ISS03086); a button runs its flow at once (its result is shown).
 */
class Triggers
{
    /** @var bool|null are the tables there (an update not migrated yet: nothing runs) */
    protected static ?bool $tables = null;

    /**
     * A record was created or updated: the flows of trigger "record_saved" on its table, for this
     * event. A save made by an action of a flow starts the next flows too, deeper (RunLimits).
     * With a queue worker, they run in a job after the save (start()).
     */
    public static function recordSaved(CustomValue $record, bool $isCreate): void
    {
        $event = $isCreate ? 'created' : 'updated';
        $table = strval($record->custom_table->table_name ?? '');
        if ($table === '') {
            return;
        }
        // a save that may still be taken back: started once it is kept
        if (SavedEffects::hold(fn () => static::recordSaved($record, $isCreate))) {
            return;
        }
        static::start($record, $event, static::onSaved($table, $event), fn () => new RunContext($record, $event));
    }

    /**
     * The flows a save of a table starts ("created" or "updated").
     *
     * @return \Illuminate\Support\Collection<int, AutomationFlow>
     */
    public static function savedFlows(string $table, string $event)
    {
        return static::matching(static::onSaved($table, $event));
    }

    /**
     * @return \Closure(array<string, mixed>): bool
     */
    protected static function onSaved(string $table, string $event): \Closure
    {
        return fn (array $trigger) => ($trigger['type'] ?? null) === 'record_saved'
            && ($trigger['table'] ?? null) === $table
            && in_array($event, (array) ($trigger['events'] ?? []), true);
    }

    /**
     * A step of a workflow moved a record on: the flows of trigger "workflow" on its table, and
     * when the flow names statuses ("statuses": ids of workflow statuses, "start" for the first),
     * only for those reached.
     */
    public static function workflowMoved(CustomValue $record, mixed $statusTo): void
    {
        $table = strval($record->custom_table->table_name ?? '');
        if ($table === '') {
            return;
        }
        $status = (is_null($statusTo) || $statusTo === Define::WORKFLOW_START_KEYNAME) ? 'start' : strval($statusTo);
        static::start($record, 'workflow', function (array $trigger) use ($table, $status) {
            if (($trigger['type'] ?? null) !== 'workflow' || ($trigger['table'] ?? null) !== $table) {
                return false;
            }
            $statuses = array_map('strval', (array) ($trigger['statuses'] ?? []));
            return count($statuses) === 0 || in_array($status, $statuses, true);
        }, fn () => new RunContext($record->fresh() ?? $record, 'workflow'));
    }

    /**
     * The flows of trigger "button" on the table of a record, for its page: only for a person who
     * may change the record (the flow runs as its maker, but it is started on this record).
     *
     * @return \Illuminate\Support\Collection<int, AutomationFlow>
     */
    public static function buttonsFor(CustomValue $record)
    {
        $table = strval($record->custom_table->table_name ?? '');
        if ($table === '' || $record->trashed() || $record->enableEdit(true) !== true) {
            return collect();
        }
        return static::flows()->filter(function (AutomationFlow $flow) use ($table) {
            $trigger = $flow->flow()['trigger'] ?? null;
            return is_array($trigger) && ($trigger['type'] ?? null) === 'button' && ($trigger['table'] ?? null) === $table;
        })->values();
    }

    /** The job of the schedules runs every this many minutes (ExmentServiceProvider). */
    public const SCHEDULE_EVERY = 5;

    /**
     * The flows of trigger "schedule" whose cron fell due since the job before (within
     * SCHEDULE_EVERY minutes, and not run for that time yet): each runs once, with no record.
     *
     * @return array<int, array<string, mixed>> the results
     */
    public static function scheduleDue(?\Carbon\Carbon $now = null): array
    {
        $results = [];
        foreach (static::dueSchedules($now) as [$flow, $key]) {
            // once for that time, even when the job runs again (a retry, two servers)
            if (!\Cache::add($key, true, now()->addDay())) {
                continue;
            }
            try {
                // each schedule is a trigger of its own (its chain)
                $results[] = RunLimits::chain(fn () => Automations::run($flow, new RunContext(null, 'schedule'), Destinations::all()));
            } catch (\Throwable $ex) {
                \Log::warning('[Exment] automation ' . $flow->key() . ': ' . $ex->getMessage());
            }
        }
        return $results;
    }

    /**
     * Whether a flow of trigger "schedule" falls due now and has not run for that time (as
     * scheduleDue(), without running it): the scheduler asks it before it starts the job.
     */
    public static function anyScheduleDue(?\Carbon\Carbon $now = null): bool
    {
        foreach (static::dueSchedules($now) as [$flow, $key]) {
            if (!\Cache::has($key)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The flows of trigger "schedule" whose cron fell due within SCHEDULE_EVERY minutes before
     * $now, each with the key of the cache that it ran for that time.
     *
     * @return \Generator<int, array{0: AutomationFlow, 1: string}>
     */
    protected static function dueSchedules(?\Carbon\Carbon $now = null): \Generator
    {
        $now = ($now ?? \Carbon\Carbon::now())->copy()->second(0);
        $since = $now->copy()->subMinutes(static::SCHEDULE_EVERY);
        foreach (static::flows() as $flow) {
            $trigger = $flow->flow()['trigger'] ?? null;
            if (!is_array($trigger) || ($trigger['type'] ?? null) !== 'schedule' || !is_string($trigger['cron'] ?? null)) {
                continue;
            }
            try {
                $due = (new \Cron\CronExpression($trigger['cron']))->getPreviousRunDate($now->toDateTime(), 0, true);
            } catch (\Throwable $ex) {
                continue;
            }
            $dueAt = \Carbon\Carbon::instance($due);
            if ($dueAt->lte($since)) {
                continue;
            }
            yield [$flow, 'exment_automation_schedule_' . $flow->id . '_' . $dueAt->format('YmdHi')];
        }
    }

    /**
     * The flows turned on whose trigger matches, each run in turn.
     *
     * @param callable(array<string, mixed>): bool $matches
     * @param callable(): RunContext $context a context for each run
     * @return array<int, array<string, mixed>> the results (Automations::run)
     */
    public static function runAll(callable $matches, callable $context): array
    {
        return static::runFlows(static::matching($matches), $context);
    }

    /**
     * Start the flows of a trigger on a record: with a queue worker, in a job after the save
     * (AutomationRunJob), so that a slow webhook or notification does not hold the save; else
     * (QUEUE_CONNECTION=sync), or for a save made by an action of a flow (the same chain), here.
     *
     * @param callable(array<string, mixed>): bool $matches
     * @param callable(): RunContext $context a context for each run, when run here
     */
    protected static function start(CustomValue $record, string $event, callable $matches, callable $context): void
    {
        if (!static::queued()) {
            static::runAll($matches, $context);
            return;
        }
        $ids = static::matching($matches)->pluck('id')->map(fn ($id) => intval($id))->values()->all();
        if (count($ids) === 0) {
            return;
        }
        try {
            AutomationRunJob::dispatch(strval($record->custom_table->table_name), $record->id, $event, $ids);
        } catch (\Throwable $ex) {
            // as a flow that fails: logged, the save goes on
            \Log::warning('[Exment] automation job: ' . $ex->getMessage());
        }
    }

    /**
     * Are the flows of a trigger run by the queue worker? Not with QUEUE_CONNECTION=sync, nor
     * within a chain already running (a save made by an action of a flow: its flows are of the
     * same chain, run in the same job or request, within the limits of RunLimits).
     */
    public static function queued(): bool
    {
        return strval(config('queue.default')) !== 'sync' && !RunLimits::running();
    }

    /**
     * The flows turned on whose trigger matches, in the order of their ids.
     *
     * @param callable(array<string, mixed>): bool $matches
     * @return \Illuminate\Support\Collection<int, AutomationFlow>
     */
    protected static function matching(callable $matches)
    {
        return static::flows()->filter(function (AutomationFlow $flow) use ($matches) {
            $trigger = $flow->flow()['trigger'] ?? null;
            return is_array($trigger) && $matches($trigger);
        })->values();
    }

    /**
     * Run flows in turn, as one chain (an error of one is logged, the next runs).
     *
     * @param \Illuminate\Support\Collection<int, AutomationFlow> $flows
     * @param callable(): RunContext $context a context for each run
     * @return array<int, array<string, mixed>> the results (Automations::run)
     */
    public static function runFlows($flows, callable $context): array
    {
        if ($flows->isEmpty()) {
            return [];
        }
        // all the flows of this trigger, and what they start, are one chain (RunLimits::MAX_RUNS)
        return RunLimits::chain(function () use ($flows, $context) {
            $results = [];
            foreach ($flows as $flow) {
                try {
                    $results[] = Automations::run($flow, $context(), Destinations::all());
                } catch (\Throwable $ex) {
                    // rolled back by the database: the record is gone too
                    \Exceedone\Exment\Exceptions\TransactionRolledBackException::throwIfRolledBack();
                    \Log::warning('[Exment] automation ' . $flow->key() . ': ' . $ex->getMessage());
                }
            }
            return $results;
        });
    }

    /**
     * The flows turned on, while the feature is used (none otherwise).
     *
     * @return \Illuminate\Support\Collection<int, AutomationFlow>
     */
    public static function flows()
    {
        if (!static::used()) {
            return collect();
        }
        return AutomationFlow::query()->where('enabled', true)->orderBy('id')->get();
    }

    /** Is the feature used, and are its tables there? */
    public static function used(): bool
    {
        try {
            if (!Features::enabled(Automations::FEATURE)) {
                return false;
            }
            if (static::$tables === null) {
                static::$tables = Schema::hasTable('automation_flows') && Schema::hasTable('automation_runs');
            }
            return static::$tables;
        } catch (\Throwable $ex) {
            return false;
        }
    }

    /** For the tests. */
    public static function reset(): void
    {
        static::$tables = null;
    }
}
