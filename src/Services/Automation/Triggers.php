<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Model\AutomationFlow;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Features;
use Illuminate\Support\Facades\Schema;

/**
 * What starts the automations by themselves (ISS00165, PR 4): only while the feature is used, only
 * the flows turned on. Each run goes through Automations::run(), so as in PR 1 the flow runs as the
 * person who made it, checked at each run (FlowRunner::creator), within the limits of RunLimits.
 * An automation never stops what started it: an error is logged, and the save goes on.
 */
class Triggers
{
    /** @var bool|null are the tables there (an update not migrated yet: nothing runs) */
    protected static ?bool $tables = null;

    /**
     * A record was created or updated: the flows of trigger "record_saved" on its table, for this
     * event. A save made by an action of a flow starts the next flows too, deeper (RunLimits).
     */
    public static function recordSaved(CustomValue $record, bool $isCreate): void
    {
        $event = $isCreate ? 'created' : 'updated';
        $table = strval($record->custom_table->table_name ?? '');
        if ($table === '') {
            return;
        }
        static::runAll(function (array $trigger) use ($table, $event) {
            return ($trigger['type'] ?? null) === 'record_saved'
                && ($trigger['table'] ?? null) === $table
                && in_array($event, (array) ($trigger['events'] ?? []), true);
        }, fn () => new RunContext($record, $event));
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
        $results = [];
        foreach (static::flows() as $flow) {
            $trigger = $flow->flow()['trigger'] ?? null;
            if (!is_array($trigger) || !$matches($trigger)) {
                continue;
            }
            try {
                $results[] = Automations::run($flow, $context(), Destinations::all());
            } catch (\Throwable $ex) {
                \Log::warning('[Exment] automation ' . $flow->key() . ': ' . $ex->getMessage());
            }
        }
        return $results;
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
