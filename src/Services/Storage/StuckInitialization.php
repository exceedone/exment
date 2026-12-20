<?php

namespace Exceedone\Exment\Services\Storage;

use Carbon\Carbon;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * New user tables left closed to their data (storage state initializing, mode json) by a creation that stopped: the
 * pre-release 8.0 builds did not release them, so they refuse every row (503) until an administrator releases them
 * (php artisan exment:storage-release). A table counts as stuck only when its last storage change is older than a
 * threshold: a table being initialized by another request right now is never touched (except when named with --force).
 * System tables are never stuck here: they are left to their own creation.
 */
final class StuckInitialization
{
    /** minutes since the last storage change after which an initializing table counts as stuck */
    public const DEFAULT_MINUTES = 10;

    public const RELEASED_CANCELLED = 'cancelled';
    public const RELEASED_STATE_ONLY = 'state_only';

    /** Whether the table is a user table in initializing (mode json): the state the release takes back to JSON. */
    public static function isInitializing(CustomTable $table): bool
    {
        if (!TableStorage::installed() || ConversionEligibility::isSystemTable($table)) {
            return false;
        }
        try {
            $storage = TableStorage::fresh($table);
        } catch (\InvalidArgumentException $ex) {
            return false;
        }
        return $storage->state() === StorageState::INITIALIZING && $storage->mode() === StorageMode::JSON;
    }

    /**
     * When the storage of the table last changed: its last row in the storage history, else the update of the table.
     */
    public static function lastChange(CustomTable $table): ?Carbon
    {
        $at = null;
        try {
            if (DB::connection()->getSchemaBuilder()->hasTable('custom_table_storage_transitions')) {
                $at = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->max('created_at');
            }
        } catch (\Throwable $ex) {
            $at = null;
        }
        if ($at === null) {
            $at = DB::table('custom_tables')->where('id', $table->id)->value('updated_at');
        }
        return $at === null ? null : Carbon::parse($at);
    }

    /** Whether the table is initializing and its storage has not changed for $minutes (no date at all: stuck). */
    public static function isStuck(CustomTable $table, int $minutes = self::DEFAULT_MINUTES): bool
    {
        if (!static::isInitializing($table)) {
            return false;
        }
        $last = static::lastChange($table);
        return $last === null || $last->lte(Carbon::now()->subMinutes(max(0, $minutes)));
    }

    /**
     * The user tables in initializing (mode json), stuck or not, in the order of their ids.
     *
     * @return array<int, CustomTable>
     */
    public static function initializingTables(): array
    {
        if (!TableStorage::installed()) {
            return [];
        }
        $tables = [];
        $ids = DB::table('custom_tables')->where('storage_state', StorageState::INITIALIZING)->where('storage_mode', StorageMode::JSON)->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            $table = CustomTable::query()->where('id', $id)->first();
            if ($table instanceof CustomTable && static::isInitializing($table)) {
                $tables[] = $table;
            }
        }
        return $tables;
    }

    /**
     * Release a table in initializing: back to a JSON table that takes rows, its empty typed columns dropped
     * (PhysicalTableInitializer::cancel); when the cancel is refused (conversion not offered, or a row was written
     * around Exment), the state alone goes back to JSON (the typed columns stay as orphans, never read). Kept in the
     * storage history. Nothing is done when the state or (given) the generation changed meanwhile.
     *
     * @param array<string, mixed> $details added to the history row of a state-only release
     * @return string|null RELEASED_CANCELLED, RELEASED_STATE_ONLY, or null when the table was not released
     */
    public static function release(CustomTable $table, ?int $actorUserId = null, ?int $generation = null, array $details = []): ?string
    {
        $storage = TableStorage::fresh($table);
        if ($storage->state() !== StorageState::INITIALIZING || $storage->mode() !== StorageMode::JSON
            || ($generation !== null && $storage->generation() !== $generation)) {
            return null;
        }
        try {
            app(PhysicalTableInitializer::class)->cancel($table, $actorUserId);
            return self::RELEASED_CANCELLED;
        } catch (\Throwable $cancel) {
            return DB::transaction(function () use ($table, $actorUserId, $generation, $details) {
                $locked = TableStorage::lockedForTransition((int)$table->id);
                if ($locked->state() !== StorageState::INITIALIZING || $locked->mode() !== StorageMode::JSON
                    || ($generation !== null && $locked->generation() !== $generation)) {
                    return null;
                }
                $next = $locked->transitionTo(StorageState::JSON, StorageMode::JSON, true);
                if ($next === null) {
                    return null;
                }
                StorageAudit::record((int)$table->id, StorageState::INITIALIZING, StorageState::JSON, $locked->generation(), $next->generation(),
                    array_merge(['operation' => 'initialize_released'], $details), $actorUserId);
                return self::RELEASED_STATE_ONLY;
            });
        }
    }
}
