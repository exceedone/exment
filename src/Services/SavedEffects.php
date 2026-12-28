<?php

namespace Exceedone\Exment\Services;

/**
 * What a save sets off outside the database (the notifications, the automations), held while the
 * rows are saved in a transaction that may be taken back: done after it is committed, and not at
 * all when it is not. Used by the writes of the MCP server (all or nothing).
 */
class SavedEffects
{
    /** @var array<int, \Closure>|null what is held; null: nothing is held, everything is done at once */
    protected static ?array $held = null;

    /**
     * Run a work in a transaction, and what its saves set off after it.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function transaction(\Closure $work)
    {
        // inside another one: the outer one decides
        if (static::$held !== null) {
            return \DB::transaction($work);
        }
        static::$held = [];
        try {
            $result = \DB::transaction($work);
            $effects = static::held();
        } finally {
            static::$held = null;
        }
        foreach ($effects as $effect) {
            try {
                $effect();
            } catch (\Throwable $e) {
                // the rows are saved: an error here is not an error of the save
                \Log::error('[Exment] after a save: ' . $e->getMessage(), ['exception' => $e]);
            }
        }
        return $result;
    }

    /**
     * @return array<int, \Closure>
     */
    protected static function held(): array
    {
        return static::$held ?? [];
    }

    /**
     * Hold an effect of a save.
     *
     * @return bool false: nothing is held now, the caller does it at once
     */
    public static function hold(\Closure $effect): bool
    {
        if (static::$held === null) {
            return false;
        }
        static::$held[] = $effect;
        return true;
    }
}
