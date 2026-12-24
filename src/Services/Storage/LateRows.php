<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\Cache;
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

    /** Seconds until a look is tried again that failed, or met a row another save holds. */
    private const RETRY = 600;

    /** The errors of MySQL / MariaDB of a lock that was not given. */
    private const LOCK_WAIT = 1205;
    private const DEADLOCK = 1213;

    /** Seconds a look that somebody waits for (LookForLateRows), and one before a step of the conversion, wait for a lock. */
    private const WAIT_AFTER_THE_ANSWER = 1;
    private const WAIT_BEFORE_A_STEP = 5;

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
        $id = $storage->tableId();
        $entry = static::entries()[$id] ?? null;
        if (intval($entry['generation'] ?? -1) !== $storage->generation()) {
            // this request (or this worker) read the record before the state changed: read again, once in a request
            $key = "storage_late_rows_back_{$id}_" . $storage->generation();
            $entry = System::requestSession($key, fn () => static::stored()[$id] ?? []);
        }
        return boolval($entry['back'] ?? false) && intval($entry['generation'] ?? -1) === $storage->generation();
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
            static::change($storage->tableId(), function (?array $before) use ($storage, $from) {
                if ($before !== null && intval($before['generation'] ?? 0) > $storage->generation()) {
                    return $before; // a later change of the state was kept first
                }
                $back = $storage->state() === StorageState::DUALWRITE ? $from === StorageState::PHYSICAL_READ
                    : $storage->state() === StorageState::PROVISIONED && boolval($before['back'] ?? false);
                return $storage->readsPhysical() || $back ? static::newEntry($storage, $back, time(), 0) : null;
            });
        } catch (\Throwable $e) {
            Log::warning('storage: the rows written late are not looked for (table ' . $storage->tableId() . '): ' . $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private static function newEntry(TableStorage $storage, bool $back, int $since, int $done): array
    {
        return ['since' => $since, 'generation' => $storage->generation(), 'back' => $back, 'done' => $done, 'again' => false, 'not_before' => 0, 'left' => null];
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
        return intval($entry['not_before'] ?? 0) <= time()
            && (boolval($entry['again'] ?? false) || (isset(self::LOOKS[$done]) && intval($entry['since'] ?? 0) + self::LOOKS[$done] <= time()));
    }

    /**
     * Look at the tables that are due, for $seconds at the most (and the one row that is written then); what is not reached
     * goes on the next time.
     *
     * @param bool $shortWait somebody may wait for the end of the request: a row that another save holds is not waited for
     *     longer than a second
     * @return int the rows repaired
     */
    public static function lookDue(float $seconds, bool $shortWait = false): int
    {
        if (!static::enabled()) {
            return 0;
        }
        $end = microtime(true) + $seconds;
        static::$busy = [];
        $repaired = 0;
        foreach (static::entries() as $id => $entry) {
            if (!static::isDue($entry)) {
                continue;
            }
            // a portion of one table at least
            $repaired += static::lookAt((int)$id, $end, $shortWait);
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
        $ids = array_filter(static::convertedTableIds(), fn ($id) => $only === null || (int)$only->id === $id);
        if (count($ids) > 0) {
            static::changeAll(function (array $entries) use ($ids) {
                foreach ($ids as $id) {
                    $storage = TableStorage::fresh($id);
                    if (!isset($entries[$id]) || intval($entries[$id]['generation'] ?? -1) !== $storage->generation()) {
                        $entries[$id] = static::newEntry($storage, false, 0, count(self::LOOKS));
                    }
                    $entries[$id]['again'] = true;
                    $entries[$id]['not_before'] = 0;
                }
                return $entries;
            });
        }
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

    /** @var array<int, int> the tables lookDue() left, because another run has them */
    private static $busy = [];

    /**
     * The tables the last look of this process did not look at: another run is looking at them, or was stopped in the middle
     * (its lock stays for lockSeconds()).
     *
     * @return array<int, int>
     */
    public static function busy(): array
    {
        return static::$busy;
    }

    /** How long a look of $seconds holds a table: a run that was killed frees it after this time. */
    public static function lockSeconds(float $seconds): int
    {
        return intval(max(120, min(3600, $seconds + 120)));
    }

    private static function lookAt(int $id, float $end, bool $shortWait): int
    {
        // one at a time: another request that looks at the same table would find the same rows
        $lock = Cache::lock("exment_storage_late_rows_$id", static::lockSeconds($end - microtime(true)));
        if (!$lock->get()) {
            static::$busy[] = $id;
            return 0;
        }
        $restore = null;
        try {
            $restore = $shortWait ? static::waitAtMost(self::WAIT_AFTER_THE_ANSWER) : null;
            // what is kept now, not what this request read at its start: the state may have changed since, or it was looked at
            $entry = static::stored()[$id] ?? null;
            if ($entry === null || !static::isDue($entry)) {
                return 0;
            }
            $table = CustomTable::getEloquent($id);
            $storage = $table instanceof CustomTable && DB::table('custom_tables')->where('id', $id)->exists() ? TableStorage::fresh($table) : null;
            if ($storage === null || !in_array($storage->state(), static::lookedAtStates(), true)) {
                static::change($id, fn (?array $now) => static::isOf($now, $entry) ? null : $now);
                return 0;
            }
            if (intval($entry['generation'] ?? -1) !== $storage->generation()) {
                // the state changed and its record is not there yet (watch() comes in a moment); a minute later it is not coming
                $new = !boolval($entry['lost'] ?? false) ? array_merge($entry, ['lost' => true, 'not_before' => time() + 60])
                    : ($storage->readsPhysical() ? static::newEntry($storage, false, time(), 0) : null);
                static::change($id, fn (?array $now) => static::isOf($now, $entry) ? $new : $now);
                return 0;
            }
            $progress = static::progress($id, $entry);
            $result = static::look($table, $storage, $progress['from'], $end, static::leftOf($progress), boolval($entry['back'] ?? false) ? intval($entry['since'] ?? 0) : null);
            if ($result['from'] !== null) {
                // out of time, or a row was held: it goes on from there
                $later = $result['held'] ? time() + self::RETRY : 0;
                static::keepProgress($id, $entry, ['from' => $result['from'], 'started' => $progress['started'], 'left' => $result['left']], $later);
                return $result['repaired'];
            }
            // the looks whose time had come when this one started are done with it
            $left = static::isLeft($result['left']) ? $result['left'] : null;
            $done = max(intval($entry['done'] ?? 0), count(array_filter(self::LOOKS, fn ($after) => intval($entry['since'] ?? 0) + $after <= $progress['started'])));
            static::forgetProgress($id);
            static::change($id, function (?array $now) use ($entry, $done, $left) {
                if (!static::isOf($now, $entry)) {
                    return $now;
                }
                $finished = $done >= count(self::LOOKS) && $left === null && !boolval($entry['back'] ?? false);
                return $finished ? null : array_merge((array)$now, ['done' => $done, 'again' => false, 'not_before' => 0, 'left' => $left, 'progress' => null]);
            });
            static::tell($table, $left);
            return $result['repaired'];
        } catch (\Throwable $e) {
            Log::warning("storage: looking for rows written late stopped (table $id): " . $e->getMessage());
            // tried again in ten minutes, not with every request
            static::change($id, fn (?array $now) => $now === null ? null : array_merge($now, ['not_before' => time() + self::RETRY]));
            return 0;
        } finally {
            if ($restore !== null) {
                $restore();
            }
            $lock->release();
        }
    }

    /**
     * Whether what is kept now is still the record a look began with: a change of the state in between has its own.
     *
     * @param array<string, mixed>|null $now
     * @param array<string, mixed> $entry
     */
    private static function isOf(?array $now, array $entry): bool
    {
        return $now !== null && ($now['generation'] ?? null) === ($entry['generation'] ?? null) && ($now['since'] ?? null) === ($entry['since'] ?? null) && ($now['back'] ?? null) === ($entry['back'] ?? null);
    }

    /**
     * Before the typed columns of a table that went back to JSON are emptied, or written again from the JSON: the whole
     * table at once, since what is in them is lost then.
     *
     * @throws StorageConversionException a row is held by another save, or cannot be written: the step is not made
     */
    public static function lookBeforeTypedAreLost(CustomTable $table): void
    {
        if (!static::enabled()) {
            return;
        }
        $entry = static::stored()[(int)$table->id] ?? null;
        $storage = TableStorage::fresh($table);
        if ($entry === null || !boolval($entry['back'] ?? false) || intval($entry['generation'] ?? -1) !== $storage->generation()) {
            return;
        }
        $restore = static::waitAtMost(self::WAIT_BEFORE_A_STEP);
        try {
            $result = static::look($table, $storage, 0, INF, static::leftOf([]), intval($entry['since'] ?? 0));
        } catch (\Throwable $e) {
            if (static::lockError($e) === null) {
                throw $e;
            }
            $result = null;
        } finally {
            $restore();
        }
        if ($result === null || $result['from'] !== null) {
            // not to the end: another save holds a row, or the state changed. What is in the typed columns must not be lost.
            throw new StorageConversionException(strval(exmtrans('storage_conversion.late_rows_busy')));
        }
        if (static::isLeft($result['left'])) {
            // the others are written by now: who goes on without the look loses the values of these only
            static::tell($table, $result['left']);
            $ids = array_merge($result['left']['ids'], $result['left']['failed_ids']);
            sort($ids);
            throw new StorageConversionException(strval(exmtrans('storage_conversion.late_rows_stop', ['count' => number_format($result['left']['count'] + $result['left']['failed']), 'ids' => implode(', ', $ids)])));
        }
    }

    // ------------------------------------------------------------------ look and repair

    /**
     * From the id $from on: a portion of the ids looked at, what is found repaired, then the next one. The time is looked at
     * after each row that was written. A row that cannot be written is counted, and the look goes on after it.
     *
     * @param array{count: int, ids: array<int, int>, columns: array<int, string>, failed: int, failed_ids: array<int, int>} $left
     * @param int|null $backSince the table went back to JSON then
     * @return array{from: int|null, held: bool, repaired: int, left: array{count: int, ids: array<int, int>, columns: array<int, string>, failed: int, failed_ids: array<int, int>}}
     *     from: the id it goes on after, null when the end was reached; held: another save holds the row after it
     */
    private static function look(CustomTable $table, TableStorage $storage, int $from, float $end, array $left, ?int $backSince): array
    {
        $db = getDBTableName($table);
        $repaired = [];
        $held = false;
        $stopped = false;
        $condition = static::condition($table, $storage, $backSince);
        $max = $condition === null ? 0 : intval(PhysicalSchemaManager::storedRows($db)->max('id'));
        while ($condition !== null && !$stopped && $from < $max) {
            $to = $from + self::PORTION;
            do {
                $ids = PhysicalSchemaManager::storedRows($db)->where('id', '>', $from)->where('id', '<=', $to)
                    // @phpstan-ignore-next-line (the names of columns, wrapped; the values are bound)
                    ->whereRaw($condition[0], $condition[1])
                    ->orderBy('id')->limit(self::FOUND)->pluck('id')->all();
                foreach ($ids as $id) {
                    try {
                        $columns = static::repairAgain($table, intval($id), $storage, $backSince);
                    } catch (\Throwable $e) {
                        if (static::lockError($e) !== null) {
                            $held = $stopped = true;
                            break;
                        }
                        if (static::connectionLost($e)) {
                            throw $e;
                        }
                        // this row cannot be written (a trigger, a value the database refuses ...): the others can
                        $from = intval($id);
                        $left['failed']++;
                        if (count($left['failed_ids']) < self::KEPT_IDS) {
                            $left['failed_ids'][] = $from;
                            // no message of the database: it has the values in it
                            Log::warning("storage: table {$table->id}: row $from could not be written in the form of now (" . get_class($e) . ' ' . static::errorCode($e) . ')');
                        }
                        if (microtime(true) >= $end) {
                            $stopped = true;
                            break;
                        }
                        continue;
                    }
                    if ($columns === null) {
                        $stopped = true; // the state of the table is another one now: this look is over
                        break;
                    }
                    $from = intval($id);
                    if ($columns === true) {
                        $repaired[] = $from;
                    } elseif (is_array($columns)) {
                        $left['count']++;
                        $left['ids'] = array_slice(array_merge($left['ids'], [$from]), 0, self::KEPT_IDS);
                        $left['columns'] = array_values(array_unique(array_merge($left['columns'], $columns)));
                    }
                    if (microtime(true) >= $end) {
                        $stopped = true;
                        break;
                    }
                }
            } while (!$stopped && count($ids) === self::FOUND);
            if (!$stopped) {
                $from = $to;
                $stopped = microtime(true) >= $end;
            }
        }
        if (count($repaired) > 0) {
            StorageAudit::record((int)$table->id, $storage->state(), $storage->state(), $storage->generation(), $storage->generation(),
                ['operation' => 'late_rows_repaired', 'rows' => count($repaired), 'row_ids' => array_slice($repaired, 0, 100)]);
            Log::info("storage: table {$table->id}: " . count($repaired) . ' rows written in the form of before the conversion are written in the form of now (ids ' . implode(', ', array_slice($repaired, 0, self::KEPT_IDS)) . ')');
        }
        return ['from' => $condition !== null && $from < $max ? $from : null, 'held' => $held, 'repaired' => count($repaired), 'left' => $left];
    }

    /**
     * One row; a deadlock once more.
     *
     * @return array<int, string>|bool|null repair()
     */
    private static function repairAgain(CustomTable $table, int $id, TableStorage $expected, ?int $backSince)
    {
        try {
            return static::repair($table, $id, $expected, $backSince);
        } catch (\Throwable $e) {
            if (static::lockError($e) !== self::DEADLOCK) {
                throw $e;
            }
        }
        return static::repair($table, $id, $expected, $backSince);
    }

    /** 1205 or 1213 when the database gave up a lock (also inside of the exception of a nested transaction), else null. */
    private static function lockError(\Throwable $e): ?int
    {
        $code = static::errorCode($e);
        return in_array($code, [self::LOCK_WAIT, self::DEADLOCK], true) ? $code : null;
    }

    /** The error number of the database, 0 when it was no error of the database. */
    private static function errorCode(\Throwable $e): int
    {
        for ($one = $e; $one !== null; $one = $one->getPrevious()) {
            if ($one instanceof \PDOException && isset($one->errorInfo[1])) {
                return intval($one->errorInfo[1]);
            }
        }
        return 0;
    }

    /** No connection any more: not the fault of the row, the next one would fail too. */
    private static function connectionLost(\Throwable $e): bool
    {
        return in_array(static::errorCode($e), [2002, 2006, 2013, 4031], true);
    }

    /**
     * This connection waits $seconds for a lock - of a row, and of a table a DDL statement changes - and no longer; gives
     * back what sets it to what it was.
     */
    private static function waitAtMost(int $seconds): \Closure
    {
        $before = DB::selectOne('select @@session.innodb_lock_wait_timeout as of_rows, @@session.lock_wait_timeout as of_tables');
        $set = fn (int $rows, int $tables) => DB::statement("set session innodb_lock_wait_timeout = $rows, session lock_wait_timeout = $tables");
        $set($seconds, $seconds);
        return static function () use ($before, $set) {
            try {
                $set(max(1, intval($before->of_rows)), max(1, intval($before->of_tables)));
            } catch (\Throwable $e) {
                // the connection is gone: a new one has its own
            }
        };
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
                return $backSince !== null ? ["not ($allNull) and $noKey", $paths] : null;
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
        static::repair($table, $id, TableStorage::fresh($table), null);
    }

    /**
     * One row, read again under the locks of a save.
     *
     * @param TableStorage $expected the state the look was made for. In another one the row is not touched: what is a row
     *     written late in the one may be a row a person emptied in the other.
     * @return array<int, string>|bool|null true: repaired; false: nothing to do (any more); null: the state changed; else the
     *     columns that differ
     */
    private static function repair(CustomTable $table, int $id, TableStorage $expected, ?int $backSince)
    {
        $db = getDBTableName($table);
        $columns = PublicValueResolver::typedColumns($table);
        $select = array_merge(['id', 'value', PhysicalNaming::VALUE_ORIGINAL], array_column($columns, 'pcol'));
        $outcome = false;
        try {
            DB::transaction(function () use ($table, $db, $id, $columns, $select, $expected, $backSince, &$outcome) {
                $storage = TableStorage::lockedForWrite((int)$table->id);
                if ($storage === null || $storage->generation() !== $expected->generation() || $storage->state() !== $expected->state()) {
                    $outcome = null;
                    return;
                }
                $row = PhysicalSchemaManager::storedRows($db)->where('id', $id)->lockForUpdate()->first($select);
                if ($row === null) {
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
                } elseif ($side === self::TYPED_SIDE && ($state === StorageState::PHYSICAL_READ
                    || ($backSince !== null && in_array($state, [StorageState::DUALWRITE, StorageState::PROVISIONED], true)))) {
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
        $after = PublicValueResolver::publicOfStored($table, (array)PhysicalSchemaManager::storedRows($db)->where('id', $id)->first($select));
        if (!ShadowCopyRunner::samePublic($before, $after)) {
            throw new ShadowCopyBatchMismatch([$id]);
        }
    }

    // ------------------------------------------------------------------ what is kept and told

    /**
     * The rows of the tables that were left: only some of their columns differ (count, ids, columns), or they could not be
     * written (failed, failed_ids).
     *
     * @return array<int, array{count: int, ids: array<int, int>, columns: array<int, string>, failed: int, failed_ids: array<int, int>}> table id => rows
     */
    public static function left(): array
    {
        $out = [];
        foreach (static::entries() as $id => $entry) {
            $left = static::leftOf($entry);
            if (static::isLeft($left)) {
                $out[(int)$id] = $left;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{count: int, ids: array<int, int>, columns: array<int, string>, failed: int, failed_ids: array<int, int>}
     */
    private static function leftOf(array $entry): array
    {
        $left = is_array($entry['left'] ?? null) ? $entry['left'] : [];
        return ['count' => intval($left['count'] ?? 0), 'ids' => array_map(fn ($id) => intval($id), array_values((array)($left['ids'] ?? []))),
            'columns' => array_map(fn ($name) => strval($name), array_values((array)($left['columns'] ?? []))),
            'failed' => intval($left['failed'] ?? 0), 'failed_ids' => array_map(fn ($id) => intval($id), array_values((array)($left['failed_ids'] ?? [])))];
    }

    /** @param array{count: int, ids: array<int, int>, columns: array<int, string>, failed: int, failed_ids: array<int, int>} $left */
    private static function isLeft(array $left): bool
    {
        return $left['count'] + $left['failed'] > 0;
    }

    /**
     * What the administrators are told about the rows left(), in their language: one text for each kind.
     *
     * @param array{count: int, ids: array<int, int>, columns: array<int, string>, failed: int, failed_ids: array<int, int>} $left
     * @return array<int, string>
     */
    public static function texts(array $left): array
    {
        $texts = [];
        if ($left['count'] > 0) {
            $texts[] = strval(exmtrans('storage_conversion.late_rows_left', ['count' => number_format($left['count']), 'ids' => implode(', ', $left['ids']), 'columns' => implode(', ', $left['columns'])]));
        }
        if ($left['failed'] > 0) {
            $texts[] = strval(exmtrans('storage_conversion.late_rows_failed', ['count' => number_format($left['failed']), 'ids' => implode(', ', $left['failed_ids'])]));
        }
        return $texts;
    }

    /** @param array{count: int, ids: array<int, int>, columns: array<int, string>, failed: int, failed_ids: array<int, int>}|null $left */
    private static function tell(CustomTable $table, ?array $left): void
    {
        if ($left !== null && $left['count'] > 0) {
            Log::warning("storage: table {$table->id}: {$left['count']} rows say something else in their JSON than in their typed columns and are left as they are (ids "
                . implode(', ', $left['ids']) . '; columns ' . implode(', ', $left['columns']) . ')');
        }
        if ($left !== null && $left['failed'] > 0) {
            Log::warning("storage: table {$table->id}: {$left['failed']} rows could not be written in the form of now and are left as they are (ids " . implode(', ', $left['failed_ids']) . ')');
        }
    }

    public static function enabled(): bool
    {
        return boolval(config('exment.storage_late_rows', true)) && TableStorage::installed()
            && in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true);
    }

    /** @return array<int, array<string, mixed>> as this request read them (no query of its own): for the reads, and to see whether anything is due */
    private static function entries(): array
    {
        return static::decode(System::storage_late_rows());
    }

    /** @return array<int, array<string, mixed>> as they are in the database now */
    private static function stored(): array
    {
        return static::decode(DB::table('systems')->where('system_name', 'storage_late_rows')->value('system_value'));
    }

    /**
     * @param mixed $value
     * @return array<int, array<string, mixed>>
     */
    private static function decode($value): array
    {
        $value = is_array($value) ? $value : json_decode(is_string($value) ? $value : strval(json_encode($value ?? [])), true);
        return is_array($value) ? array_filter($value, 'is_array') : [];
    }

    /**
     * The record of one table changed; the ones of the others stay as they are in the database, whatever this request read.
     *
     * @param \Closure(array<string, mixed>|null): (array<string, mixed>|null) $change
     */
    private static function change(int $id, \Closure $change): void
    {
        static::changeAll(function (array $entries) use ($id, $change) {
            $entry = $change($entries[$id] ?? null);
            if ($entry === null) {
                unset($entries[$id]);
            } else {
                $entries[$id] = $entry;
            }
            return $entries;
        });
    }

    /**
     * Read again under a lock, changed and written. Written only when it is another one: a write of a setting clears the
     * cache of the site.
     *
     * @param \Closure(array<int, array<string, mixed>>): array<int, array<string, mixed>> $change
     */
    private static function changeAll(\Closure $change): void
    {
        DB::transaction(function () use ($change) {
            $locked = fn () => DB::table('systems')->where('system_name', 'storage_late_rows')->lockForUpdate()->first(['system_value']);
            $row = $locked();
            if ($row === null) {
                // the first one: two at the same time wait for each other here
                DB::table('systems')->insertOrIgnore(['system_name' => 'storage_late_rows', 'system_value' => '[]', 'created_at' => now(), 'updated_at' => now()]);
                $row = $locked();
            }
            $before = static::decode($row->system_value ?? null);
            // what is empty or false is left out: the column is a text of 64 KB, for every table that was converted
            $after = array_map(fn ($entry) => array_filter($entry), $change($before));
            if ($after !== $before) {
                System::storage_late_rows($after);
                // the save clears before the commit: a request in between would keep the record of before
                System::clearCacheAfterCommit();
            }
        });
    }

    /**
     * How far a look came that ran out of time: in the cache, so that a long one does not clear the cache of the site each
     * time; with a cache that keeps nothing, in the record.
     *
     * @param array<string, mixed> $entry
     * @return array{from: int, started: int, left: array{count: int, ids: array<int, int>, columns: array<int, string>, failed: int, failed_ids: array<int, int>}}
     */
    private static function progress(int $id, array $entry): array
    {
        $progress = static::cacheKeeps() ? Cache::get(static::progressKey($id)) : ($entry['progress'] ?? null);
        $fits = is_array($progress) && ($progress['generation'] ?? null) === ($entry['generation'] ?? null) && ($progress['since'] ?? null) === ($entry['since'] ?? null);
        return ['from' => $fits ? intval($progress['from'] ?? 0) : 0, 'started' => $fits ? intval($progress['started'] ?? time()) : time(), 'left' => static::leftOf($fits ? $progress : [])];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array{from: int, started: int, left: array{count: int, ids: array<int, int>, columns: array<int, string>, failed: int, failed_ids: array<int, int>}} $progress
     */
    private static function keepProgress(int $id, array $entry, array $progress, int $notBefore): void
    {
        $progress += ['generation' => $entry['generation'] ?? null, 'since' => $entry['since'] ?? null];
        if (static::cacheKeeps()) {
            Cache::put(static::progressKey($id), $progress, 86400);
        }
        if (!static::cacheKeeps() || $notBefore > 0) {
            static::change($id, fn (?array $now) => static::isOf($now, $entry) ? array_merge((array)$now, ['progress' => static::cacheKeeps() ? null : $progress, 'not_before' => $notBefore]) : $now);
        }
    }

    private static function forgetProgress(int $id): void
    {
        Cache::forget(static::progressKey($id));
    }

    private static function progressKey(int $id): string
    {
        return "exment_storage_late_rows_progress_$id";
    }

    private static function cacheKeeps(): bool
    {
        return !in_array(config('cache.stores.' . config('cache.default') . '.driver'), ['array', 'null', null], true);
    }
}
