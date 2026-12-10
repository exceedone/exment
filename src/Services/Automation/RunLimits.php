<?php

namespace Exceedone\Exment\Services\Automation;

/**
 * Keeps automations from calling themselves or each other without end (ISS00165):
 * - depth: a flow whose actions save a record that starts another flow (or itself) is one level
 *   deeper; past MAX_DEPTH, the flow is not run (recorded as skipped);
 * - runs: one trigger made by a person (or a schedule) starts at most MAX_RUNS runs in all,
 *   however the flows call each other;
 * - the same flow is not run twice for the same record in one chain (a flow that updates the
 *   record that triggered it does not start itself again).
 *
 * Within one request or job (static), started by begin() and ended by end().
 */
class RunLimits
{
    public const MAX_DEPTH = 3;
    public const MAX_RUNS = 20;

    protected static int $depth = 0;
    protected static int $runs = 0;

    /** @var array<string, true> flow and record already run in this chain */
    protected static array $seen = [];

    /**
     * May the flow run now? Null: yes (and it is counted; call end() after it); else why not:
     * depth, runs or again.
     */
    public static function begin(string $flowKey, ?string $recordKey): ?string
    {
        if (static::$depth >= static::MAX_DEPTH) {
            return 'depth';
        }
        if (static::$runs >= static::MAX_RUNS) {
            return 'runs';
        }
        $key = $flowKey . '|' . ($recordKey ?? '');
        if ($recordKey !== null && isset(static::$seen[$key])) {
            return 'again';
        }
        static::$seen[$key] = true;
        static::$depth++;
        static::$runs++;

        return null;
    }

    public static function end(): void
    {
        static::$depth = max(0, static::$depth - 1);
        // the chain of one trigger is over: the next trigger starts fresh (not while a trigger
        // still runs its other flows: they are of the same chain, see chain())
        if (static::$depth === 0 && static::$chains === 0) {
            static::$runs = 0;
            static::$seen = [];
        }
    }

    /** @var int the triggers open (chain()), the outermost first */
    protected static int $chains = 0;

    /**
     * Run what one trigger starts (all its flows, side by side, and what they start) as one
     * chain: MAX_RUNS and "again" count over all of it, not over each flow. A trigger inside
     * (a save made by an action) is of the same chain. The counts start again when the
     * outermost trigger is over.
     *
     * @template T
     * @param callable(): T $run
     * @return T
     */
    public static function chain(callable $run)
    {
        static::$chains++;
        try {
            return $run();
        } finally {
            static::$chains = max(0, static::$chains - 1);
            if (static::$chains === 0 && static::$depth === 0) {
                static::$runs = 0;
                static::$seen = [];
            }
        }
    }

    /** Is a chain running (a trigger, or a flow, not over yet)? */
    public static function running(): bool
    {
        return static::$chains > 0 || static::$depth > 0;
    }

    public static function depth(): int
    {
        return static::$depth;
    }

    /** For the tests and for a job that runs several triggers. */
    public static function reset(): void
    {
        static::$depth = 0;
        static::$runs = 0;
        static::$seen = [];
        static::$chains = 0;
    }
}
