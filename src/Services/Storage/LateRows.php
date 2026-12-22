<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The rows written in the form of before: the net under a conversion, for the saves that slip through its lock.
 *
 * A save reads the state of its table under a shared lock, which a change of the state waits for (StorageWriteGate). A save
 * that loses its transaction in between (a plugin that commits by itself, a DDL statement) goes on without the lock, and
 * writes its row in the form it read at its start, after the table was converted - maybe long after. Such a row has its
 * values on the side nobody reads: it was shown empty.
 *
 * Recognised only when the WHOLE row is so, on a table that was converted (wholeRow()):
 *  - no typed column and no value_original has a value, and the JSON has: written as on a JSON table;
 *  - the JSON has no key of a typed column, and the typed columns have values: written as on a table without the copy, in a
 *    table that keeps one, or reads its JSON again.
 * A row a person emptied has no value on either side; a value the typed column cannot hold is in value_original; the keys of
 * deleted columns, the columns of several values and the ones of plugins are no typed columns. A row where only some columns
 * differ is never written here: it is counted and told (left()), a person decides.
 *
 * Reading: such a row is shown with the values of the side that has them (PublicValueResolver), so the next save of it
 * writes it in the form of now. Looking (look()): the searches and the sorts need the row itself repaired. Right after the
 * change, then 10 minutes, an hour, a day and 7 days later, and at each exment:update - by the web requests after their
 * answer (Middleware\LookForLateRows; no cron and no queue needed), by the schedule, by exment:storage-late-rows. No lock but
 * the ones of a save on the rows it repairs, a portion of the ids after the other within a limit of time, each portion looked
 * at and repaired before the next one; the place it stopped at is kept.
 *
 * MySQL and MariaDB. EXMENT_STORAGE_LATE_ROWS=false turns the looking off (not the reading).
 */
final class LateRows
{
    /** Written as on a JSON table. */
    public const JSON_SIDE = 'json';
    /** Written as on a table without the JSON copy. */
    public const TYPED_SIDE = 'typed';

    /** Seconds after the change of the state at which the table is looked at. */
    public const LOOKS = [0, 600, 3600, 86400, 604800];

    /** The ids of one portion. */
    public const PORTION = 10000;

    /** The rows one portion hands over at a time, and the most ids kept for the notice. */
    private const FOUND = 200;
    private const KEPT_IDS = 20;

    // ------------------------------------------------------------------ recognise

    /**
     * The side that has the values of a row whose other side has none, or null for any other row. $raw: the row as stored
     * (`value`, value_original and every typed column; else null).
     *
     * @param array<string, array{pcol: string, type: string}> $columns PublicValueResolver::typedColumns()
     * @param array<string, mixed>|null $json the decoded `value`
     * @param array<string, mixed> $raw
     * @return self::JSON_SIDE|self::TYPED_SIDE|null
     */
    public static function wholeRow(array $columns, ?array $json, array $raw): ?string
    {
        if (count($columns) === 0 || !array_key_exists(PhysicalNaming::VALUE_ORIGINAL, $raw)) {
            return null;
        }
        $inJson = false;
        $keys = false;
        $inTyped = false;
        foreach ($columns as $name => $c) {
            if (!array_key_exists($c['pcol'], $raw)) {
                return null;
            }
            $inTyped = $inTyped || $raw[$c['pcol']] !== null;
            if ($json !== null && array_key_exists($name, $json)) {
                $keys = true;
                $inJson = $inJson || $json[$name] !== null;
            }
        }
        if (!$inTyped) {
            $original = Projection::decode($raw[PhysicalNaming::VALUE_ORIGINAL]) ?? [];
            $inTyped = count(array_intersect_key($original, $columns)) > 0;
        }
        if ($inJson && !$inTyped) {
            return self::JSON_SIDE;
        }
        return $inTyped && !$keys ? self::TYPED_SIDE : null;
    }

    /**
     * Whether a table that reads its JSON is on the way back from typed columns (rollback()), so that a row without its
     * values in the JSON was written late. Not after the conversion was cancelled or started again: the typed columns hold
     * what they held then, also of a row that a person emptied since.
     */
    public static function onTheWayBack(TableStorage $storage): bool
    {
        if ($storage->state() !== StorageState::DUALWRITE) {
            return false;
        }
        $entry = static::entries()[$storage->tableId()] ?? null;
        return $entry !== null && boolval($entry['back'] ?? false) && intval($entry['generation'] ?? -1) === $storage->generation();
    }

    // ------------------------------------------------------------------ when

    /**
     * The state of a table changed: it is looked at from now on (LOOKS) when it reads its typed columns, or went back from
     * them ($from: the state before); in the steps before that, the verification of the conversion finds such rows. Never
     * breaks the step.
     */
    public static function watch(TableStorage $storage, string $from): void
    {
        try {
            $entries = static::entries();
            $before = $entries[$storage->tableId()] ?? null;
            $back = $storage->state() === StorageState::DUALWRITE ? $from === StorageState::PHYSICAL_READ
                : $storage->state() === StorageState::PROVISIONED && boolval($before['back'] ?? false);
            if (!$storage->readsPhysical() && !$back) {
                if ($before === null) {
                    return;
                }
                unset($entries[$storage->tableId()]);
            } else {
                $entries[$storage->tableId()] = ['since' => time(), 'generation' => $storage->generation(), 'back' => $back, 'done' => 0, 'from' => 0, 'started' => null, 'left' => null];
            }
            static::keep($entries);
        } catch (\Throwable $e) {
            Log::warning('storage: the rows written late are not looked for (table ' . $storage->tableId() . '): ' . $e->getMessage());
        }
    }

    /** Whether a table is to be looked at now. No query of its own: the system settings are read already. */
    public static function due(): bool
    {
        foreach (static::entries() as $entry) {
            if (static::isDue($entry)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $entry */
    private static function isDue(array $entry): bool
    {
        $done = intval($entry['done'] ?? 0);
        return isset($entry['started']) || (isset(self::LOOKS[$done]) && intval($entry['since'] ?? 0) + self::LOOKS[$done] <= time());
    }

    /**
     * Look at the tables that are due, for $seconds at the most; what is not reached goes on the next time.
     *
     * @return int the rows repaired
     */
    public static function lookDue(float $seconds): int
    {
        if (!static::enabled()) {
            return 0;
        }
        $end = microtime(true) + $seconds;
        $repaired = 0;
        foreach (static::entries() as $id => $entry) {
            if (!static::isDue($entry)) {
                continue;
            }
            // a portion of one table at least
            $repaired += static::lookAt((int)$id, $entry, $end);
            if (microtime(true) >= $end) {
                break;
            }
        }
        return $repaired;
    }

    /**
     * Every table that was converted once, from its start (exment:update, exment:storage-late-rows).
     *
     * @return int the rows repaired
     */
    public static function lookAll(float $seconds, ?CustomTable $only = null): int
    {
        if (!static::enabled() || !DB::connection()->getSchemaBuilder()->hasTable('custom_table_storage_transitions')) {
            return 0;
        }
        $entries = static::entries();
        foreach (static::convertedTableIds() as $id) {
            if (($only === null || (int)$only->id === $id) && !static::isDue($entries[$id] ?? ['done' => count(self::LOOKS)])) {
                $storage = TableStorage::fresh($id);
                $entries[$id] = ($entries[$id] ?? ['since' => 0, 'generation' => $storage->generation(), 'back' => false, 'done' => count(self::LOOKS), 'left' => null]);
                $entries[$id]['from'] = 0;
                $entries[$id]['started'] = time();
            }
        }
        static::keep($entries);
        return static::lookDue($seconds);
    }

    /**
     * The tables a conversion was made of, not the ones created with typed columns.
     *
     * @return array<int, int>
     */
    private static function convertedTableIds(): array
    {
        $converted = DB::table('custom_table_storage_transitions')->where('from_state', '<>', StorageState::INITIALIZING)
            ->whereIn('to_state', [StorageState::PHYSICAL_READ, StorageState::CLEANED])->distinct()->pluck('custom_table_id')->all();
        return DB::table('custom_tables')->whereIn('id', $converted)->whereIn('storage_state', static::lookedAtStates())->orderBy('id')->pluck('id')
            ->map(fn ($id) => intval($id))->all();
    }

    /** @return array<int, string> */
    private static function lookedAtStates(): array
    {
        return [StorageState::CLEANING, StorageState::CLEANED, StorageState::REHYDRATING, StorageState::PHYSICAL_READ, StorageState::DUALWRITE, StorageState::PROVISIONED];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function lookAt(int $id, array $entry, float $end): int
    {
        // one at a time: another request that looks at the same table would find the same rows
        $lock = \Illuminate\Support\Facades\Cache::lock("exment_storage_late_rows_$id", 120);
        if (!$lock->get()) {
            return 0;
        }
        try {
            $table = CustomTable::getEloquent($id);
            $storage = $table instanceof CustomTable ? TableStorage::fresh($table) : null;
            if ($storage === null || !in_array($storage->state(), static::lookedAtStates(), true)) {
                static::put($id, null);
                return 0;
            }
            $from = isset($entry['started']) ? intval($entry['from'] ?? 0) : 0;
            $started = intval($entry['started'] ?? time());
            $left = static::leftOf($from > 0 ? $entry : []);
            $result = static::look($table, $storage, $from, $end, $left, boolval($entry['back'] ?? false) ? intval($entry['since'] ?? 0) : null);

            $entry['left'] = $result['left']['count'] > 0 ? $result['left'] : null;
            $entry['from'] = $result['from'];
            $entry['started'] = $started;
            if ($result['from'] === null) {
                // the looks whose time had come when this one started are done with it
                $done = max(intval($entry['done'] ?? 0), count(array_filter(self::LOOKS, fn ($after) => intval($entry['since'] ?? 0) + $after <= $started)));
                $entry = array_merge($entry, ['from' => 0, 'started' => null, 'done' => $done]);
                static::tell($table, $entry['left']);
                if ($done >= count(self::LOOKS) && $entry['left'] === null && !boolval($entry['back'] ?? false)) {
                    $entry = null;
                }
            }
            static::put($id, $entry);
            return $result['repaired'];
        } catch (\Throwable $e) {
            // tried again in ten minutes, not with every request
            $entry['since'] = max(intval($entry['since'] ?? 0), time() + 600 - (self::LOOKS[intval($entry['done'] ?? 0)] ?? 0));
            $entry['started'] = null;
            static::put($id, $entry);
            Log::warning("storage: looking for rows written late stopped (table $id): " . $e->getMessage());
            return 0;
        } finally {
            $lock->release();
        }
    }

    /**
     * Before the typed columns of a table that went back to JSON are emptied, or written again from the JSON: the whole
     * table at once, since what is in them is lost then.
     */
    public static function lookBeforeTypedAreLost(CustomTable $table): void
    {
        $entry = static::entries()[(int)$table->id] ?? null;
        if (!static::enabled() || $entry === null || !boolval($entry['back'] ?? false)) {
            return;
        }
        $result = static::look($table, TableStorage::fresh($table), 0, INF, static::leftOf([]), intval($entry['since'] ?? 0));
        static::tell($table, $result['left']['count'] > 0 ? $result['left'] : null);
    }

    // ------------------------------------------------------------------ look and repair

    /**
     * From the id $from on: a portion of the ids looked at, what is found repaired, then the next one.
     *
     * @param array{count: int, ids: array<int, int>, columns: array<int, string>} $left
     * @param int|null $backSince the table went back to JSON then
     * @return array{from: int|null, repaired: int, left: array{count: int, ids: array<int, int>, columns: array<int, string>}} from: null when the end was reached
     */
    private static function look(CustomTable $table, TableStorage $storage, int $from, float $end, array $left, ?int $backSince): array
    {
        $db = getDBTableName($table);
        $repaired = [];
        $condition = static::condition($table, $storage, $backSince);
        $max = $condition === null ? 0 : intval(DB::table($db)->max('id'));
        while ($condition !== null && $from < $max) {
            $to = $from + self::PORTION;
            $after = $from;
            do {
                // @phpstan-ignore-next-line (the names of columns, wrapped; the values are bound)
                $ids = DB::table($db)->where('id', '>', $after)->where('id', '<=', $to)->whereRaw($condition[0], $condition[1])->orderBy('id')->limit(self::FOUND)->pluck('id')->all();
                foreach ($ids as $id) {
                    $after = intval($id);
                    $columns = static::repair($table, intval($id), $backSince);
                    if ($columns === true) {
                        $repaired[] = intval($id);
                    } elseif (is_array($columns)) {
                        $left['count']++;
                        $left['ids'] = array_slice(array_merge($left['ids'], [intval($id)]), 0, self::KEPT_IDS);
                        $left['columns'] = array_values(array_unique(array_merge($left['columns'], $columns)));
                    }
                }
            } while (count($ids) === self::FOUND);
            $from = $to;
            if (microtime(true) >= $end) {
                break;
            }
        }
        if (count($repaired) > 0) {
            StorageAudit::record((int)$table->id, $storage->state(), $storage->state(), $storage->generation(), $storage->generation(),
                ['operation' => 'late_rows_repaired', 'rows' => count($repaired), 'row_ids' => array_slice($repaired, 0, 100)]);
            Log::info("storage: table {$table->id}: " . count($repaired) . ' rows written in the form of before the conversion are written in the form of now (ids ' . implode(', ', array_slice($repaired, 0, self::KEPT_IDS)) . ')');
        }
        return ['from' => $condition !== null && $from < $max ? $from : null, 'repaired' => count($repaired), 'left' => $left];
    }

    /**
     * The rows to look at more closely, in SQL; null: nothing to look for in this state.
     *
     * @return array{0: string, 1: array<int, mixed>}|null
     */
    private static function condition(CustomTable $table, TableStorage $storage, ?int $backSince): ?array
    {
        $plan = Projection::plan($table);
        if (count($plan) === 0 || !in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            return null;
        }
        $grammar = DB::connection()->getQueryGrammar();
        $value = $grammar->wrap('value');
        // {"$."name""}: the names of the columns, as paths
        $paths = array_map(fn ($c) => '$."' . str_replace(['\\', '"'], ['\\\\', '\\"'], $c[1]) . '"', $plan);
        $hasKey = "json_contains_path($value, 'one', " . implode(', ', array_fill(0, count($paths), '?')) . ')';
        $allNull = implode(' and ', array_map(fn ($c) => $grammar->wrap($c[0]) . ' is null', $plan));
        $noKey = "($value is null or not $hasKey)";
        switch ($storage->state()) {
            case StorageState::CLEANING:
            case StorageState::CLEANED:
                return [$hasKey, $paths];
            case StorageState::REHYDRATING:
                return ["($allNull) and $hasKey", $paths];
            case StorageState::PHYSICAL_READ:
                return ["((($allNull) and $hasKey) or (not ($allNull) and $noKey))", array_merge($paths, $paths)];
            case StorageState::DUALWRITE:
                return static::onTheWayBack($storage) ? ["not ($allNull) and $noKey", $paths] : null;
            case StorageState::PROVISIONED:
                // only a row made since (not in the same second: it may be older): the typed columns of the others hold what
                // they held when it went back, also what a person emptied since
                return $backSince === null ? null : ["not ($allNull) and $noKey and created_at > ?", array_merge($paths, [now()->setTimestamp($backSince)->format('Y-m-d H:i:s')])];
        }
        return null;
    }

    /** One row that is to be written to now (StorageBulkWrite::writeKey). */
    public static function repairRow(CustomTable $table, int $id): void
    {
        static::repair($table, $id, null);
    }

    /**
     * One row, read again under the locks of a save.
     *
     * @return array<int, string>|bool true: repaired; false: nothing to do (any more); else the columns that differ
     */
    private static function repair(CustomTable $table, int $id, ?int $backSince)
    {
        $db = getDBTableName($table);
        $columns = PublicValueResolver::typedColumns($table);
        $select = array_merge(['id', 'value', PhysicalNaming::VALUE_ORIGINAL], array_column($columns, 'pcol'));
        $outcome = false;
        try {
            DB::transaction(function () use ($table, $db, $id, $columns, $select, $backSince, &$outcome) {
                $storage = TableStorage::lockedForWrite((int)$table->id);
                $row = $storage === null ? null : DB::table($db)->where('id', $id)->lockForUpdate()->first($select);
                if ($storage === null || $row === null) {
                    return;
                }
                $raw = (array)$row;
                $json = Projection::decode($raw['value']);
                $side = static::wholeRow($columns, $json, $raw);
                $state = $storage->state();
                $withoutCopy = in_array($state, [StorageState::CLEANING, StorageState::CLEANED], true);
                if ($withoutCopy && $side !== self::JSON_SIDE) {
                    $present = array_intersect_key($json ?? [], $columns);
                    if (count($present) === 0) {
                        return;
                    }
                    // written with both sides: the copy goes, when it says the same
                    $copy = PublicValueResolver::copyOfStored($table, $raw);
                    $differ = array_keys(array_filter($present, fn ($value, $name) => json_encode($value) !== json_encode($copy[$name] ?? null), ARRAY_FILTER_USE_BOTH));
                    if (count($differ) > 0) {
                        $outcome = array_map('strval', $differ);
                        return;
                    }
                    static::write($table, $db, $id, $raw, $select, fn () => DB::table($db)->where('id', $id)->update(['value' => Projection::encodeObject(Projection::withoutTyped($table, $json))]), false);
                    $outcome = true;
                    return;
                }
                $readsTyped = $storage->readsPhysical();
                if ($side === self::JSON_SIDE && $readsTyped) {
                    static::write($table, $db, $id, $raw, $select, fn () => 0, true);
                    $outcome = true;
                } elseif ($side === self::TYPED_SIDE && ($state === StorageState::PHYSICAL_READ || static::onTheWayBack($storage) || ($state === StorageState::PROVISIONED && $backSince !== null))) {
                    $whole = array_merge($json ?? [], PublicValueResolver::copyOfStored($table, $raw));
                    static::write($table, $db, $id, $raw, $select, fn () => DB::table($db)->where('id', $id)->update(['value' => Projection::encodeObject($whole)]), $state !== StorageState::PROVISIONED);
                    $outcome = true;
                }
            });
        } catch (ShadowCopyBatchMismatch $e) {
            return array_map('strval', array_keys($columns));
        }
        return $outcome;
    }

    /**
     * The write of one row, as a set-based write of Exment; what the row shows must be the same after it, else it is taken
     * back (ShadowCopyBatchMismatch).
     *
     * @param array<string, mixed> $raw
     * @param array<int, string> $select
     */
    private static function write(CustomTable $table, string $db, int $id, array $raw, array $select, \Closure $statement, bool $project): void
    {
        $before = PublicValueResolver::publicOfStored($table, $raw);
        StorageBulkWrite::run($db, $statement, null, function ($storageTable) use ($project, $db, $id) {
            if ($project) {
                StorageBulkWrite::projectRow($storageTable, $db, $id);
            }
        });
        $after = PublicValueResolver::publicOfStored($table, (array)DB::table($db)->where('id', $id)->first($select));
        if (!ShadowCopyRunner::samePublic($before, $after)) {
            throw new ShadowCopyBatchMismatch([$id]);
        }
    }

    // ------------------------------------------------------------------ what is kept and told

    /**
     * The rows of the tables that were left because only some of their columns differ.
     *
     * @return array<int, array{count: int, ids: array<int, int>, columns: array<int, string>}> table id => rows
     */
    public static function left(): array
    {
        $out = [];
        foreach (static::entries() as $id => $entry) {
            $left = static::leftOf($entry);
            if ($left['count'] > 0) {
                $out[(int)$id] = $left;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{count: int, ids: array<int, int>, columns: array<int, string>}
     */
    private static function leftOf(array $entry): array
    {
        $left = is_array($entry['left'] ?? null) ? $entry['left'] : [];
        return ['count' => intval($left['count'] ?? 0), 'ids' => array_map(fn ($id) => intval($id), array_values((array)($left['ids'] ?? []))),
            'columns' => array_map(fn ($name) => strval($name), array_values((array)($left['columns'] ?? [])))];
    }

    /** @param array{count: int, ids: array<int, int>, columns: array<int, string>}|null $left */
    private static function tell(CustomTable $table, ?array $left): void
    {
        if ($left !== null) {
            Log::warning("storage: table {$table->id}: {$left['count']} rows say something else in their JSON than in their typed columns and are left as they are (ids "
                . implode(', ', $left['ids']) . '; columns ' . implode(', ', $left['columns']) . ')');
        }
    }

    public static function enabled(): bool
    {
        return boolval(config('exment.storage_late_rows', true)) && TableStorage::installed()
            && in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true);
    }

    /** @return array<int, array<string, mixed>> */
    private static function entries(): array
    {
        $value = System::storage_late_rows();
        $value = is_array($value) ? $value : json_decode(strval(json_encode($value ?? [])), true);
        return is_array($value) ? array_filter($value, 'is_array') : [];
    }

    /** @param array<int, array<string, mixed>> $entries */
    private static function keep(array $entries): void
    {
        if ($entries !== static::entries()) {
            System::storage_late_rows($entries);
        }
    }

    /**
     * The entry of one table; the others as they are now (another request may have written them).
     *
     * @param array<string, mixed>|null $entry
     */
    private static function put(int $id, ?array $entry): void
    {
        $entries = static::entries();
        $now = $entries[$id] ?? null;
        // the state changed since this look began: its new entry stays
        if ($entry !== null && $now !== null && intval($now['generation'] ?? 0) > intval($entry['generation'] ?? 0)) {
            return;
        }
        if ($entry === null) {
            unset($entries[$id]);
        } else {
            $entries[$id] = $entry;
        }
        static::keep($entries);
    }
}
