<?php

namespace Exceedone\Exment\Services\LogManagement;

use Carbon\Carbon;
use Exceedone\Exment\Model\DataAccessLog;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\PermissionChangeLog;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;

/**
 * The chain of the logs (ISS00150, stage 2): a change or a deletion of a row of a log is found.
 *
 * A job (exment:log-seal, every few minutes) takes the new rows of the operation log, the logins,
 * the permission changes and the reads and writes of the data, in the order of their ids, and
 * writes for each the HMAC of its content and the HMAC of the chain up to it (log_chain). The key
 * is not APP_KEY: EXMENT_LOG_INTEGRITY_KEYS ("id:base64key,..."; the first makes the new ones, the
 * others are kept to check the old ones), set on the server, never shown nor written. Without a
 * key, no chain is made and the page says so.
 *
 * The chain is in the order the entries were made (a row that came late is sealed when it comes,
 * within LATE_SECONDS). The check (exment:log-verify, the page) walks the chain in pieces: a row
 * whose content no longer gives its HMAC was changed; a row that is no longer there was deleted; a
 * chain that does not follow was changed itself; an entry of a key no longer set needs the old key;
 * a row older than the job seals and not chained was put in afterwards (or written very late). The
 * old rows deleted on purpose (the retention, LogCatalog, exment:log-clear) leave a cut
 * (log_chain_cuts) with the chain at that place: the check goes on from there.
 *
 * The end of each chain is also kept in the database of the data (System "log_chain_heads"),
 * so that rows cut off the end of a log (with their entries) are found when the logs are on
 * another connection. Each row sealed is also sent where the server says (LogForward: syslog, a
 * file), out of the reach of the site: the copy to compare with when the logs and the chain
 * were changed together.
 */
class LogChain
{
    public const FEATURE = 'log_integrity';

    /** A row of a log is sealed after this many seconds (a write may still be on its way). */
    public const SETTLE_SECONDS = 60;

    /** The rows sealed a table a run at most. */
    public const SEAL_LIMIT = 5000;

    /** The entries and rows checked a table a run of the check (the next run goes on from there). */
    public const VERIFY_LIMIT = 200000;

    /** A row written this many seconds late (an id below rows already chained) is still sealed. */
    public const LATE_SECONDS = 7200;

    /** The ids kept of each thing found. */
    public const IDS_KEPT = 20;

    /**
     * The logs chained: their model, and the columns of their content.
     *
     * @return array<string, array{model: class-string, type: string, columns: array<int, string>}>
     */
    public static function tables(): array
    {
        return [
            'operation_log' => ['type' => 'operation_log', 'model' => OperationLog::class, 'columns' => ['user_id', 'path', 'method', 'ip', 'input', 'created_at']],
            'login_logs' => ['type' => 'login_log', 'model' => LoginLog::class, 'columns' => ['login_user_id', 'base_user_id', 'login_name', 'provider', 'provider_name', 'result', 'failure_reason', 'ip', 'user_agent', 'created_at']],
            'permission_change_logs' => ['type' => 'permission_change', 'model' => PermissionChangeLog::class, 'columns' => ['role_group_id', 'role_group_name', 'change', 'kind', 'role_type', 'target_type', 'target_id', 'permission', 'changed_user_id', 'source', 'created_at']],
            'data_access_logs' => ['type' => 'data_access', 'model' => DataAccessLog::class, 'columns' => ['base_user_id', 'custom_table_id', 'record_id', 'custom_view_id', 'custom_column_id', 'kind', 'via', 'ip', 'created_at']],
        ];
    }

    /**
     * The keys: id => the bytes. The first makes the new entries.
     *
     * @return array<string, string>
     */
    public static function keys(): array
    {
        $out = [];
        foreach (preg_split('/\s*,\s*/', trim(strval(config('exment.log_integrity_keys', '')))) ?: [] as $pair) {
            if (!str_contains($pair, ':')) {
                continue;
            }
            [$id, $key] = explode(':', $pair, 2);
            $bytes = base64_decode($key, true);
            if (preg_match('/^[A-Za-z0-9_-]{1,32}$/', $id) === 1 && is_string($bytes) && strlen($bytes) >= 32) {
                $out[$id] = $bytes;
            }
        }
        return $out;
    }

    /**
     * The ends of the chains kept apart: table => [row_id, chain_hash].
     *
     * @return array<string, array<string, mixed>>
     */
    protected static function heads(): array
    {
        return static::arrayOf(System::log_chain_heads());
    }

    /** The pieces of the check kept between runs. */
    public static function resetPass(): void
    {
        System::log_chain_pass([]);
    }

    /**
     * The last check kept for the page (see runVerify()).
     *
     * @return array<string, mixed>
     */
    public static function verified(): array
    {
        return static::arrayOf(System::log_chain_verified());
    }

    /**
     * A json setting as arrays all through (it may come back as objects).
     *
     * @param mixed $value
     * @return array<mixed>
     */
    protected static function arrayOf($value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        return is_null($value) ? [] : (array)json_decode(strval(json_encode($value)), true);
    }

    public static function hasKey(): bool
    {
        return count(static::keys()) > 0;
    }

    public static function enabled(): bool
    {
        try {
            return Features::enabled(static::FEATURE) && LogConnection::schema()->hasTable('log_chain');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The content of a row, always written the same way.
     *
     * @param array<int, string> $columns
     */
    public static function content(\Illuminate\Database\Eloquent\Model $row, array $columns): string
    {
        $values = [];
        foreach ($columns as $column) {
            $value = $row->getAttributes()[$column] ?? null;
            if ($value instanceof \DateTimeInterface) {
                $value = Carbon::instance($value)->format('Y-m-d H:i:s');
            }
            $values[$column] = is_null($value) ? null : strval($value);
        }
        return strval(json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function rowHash(string $key, string $table, int $id, string $content): string
    {
        return hash_hmac('sha256', $table . "\n" . $id . "\n" . $content, $key);
    }

    public static function chainHash(string $key, string $previous, string $rowHash): string
    {
        return hash_hmac('sha256', $previous . $rowHash, $key);
    }

    /**
     * Where the chain of a table goes on from: its last entry (in the order made), else its last
     * cut, else empty.
     */
    protected static function head(string $table): string
    {
        $last = LogConnection::db()->table('log_chain')->where('table_name', $table)->orderByDesc('id')->first();
        if (isset($last)) {
            return strval($last->chain_hash);
        }
        $cut = static::lastCut($table);
        return isset($cut) ? strval($cut->chain_hash) : '';
    }

    /**
     * @return \stdClass|null
     */
    protected static function lastCut(string $table)
    {
        return LogConnection::db()->table('log_chain_cuts')->where('table_name', $table)->orderByDesc('id')->first();
    }

    /** The rows up to this id were deleted by the retention (0: none). */
    protected static function prunedUpto(string $table): int
    {
        return intval(LogConnection::db()->table('log_chain_cuts')->where('table_name', $table)->max('upto_row_id') ?? 0);
    }

    /**
     * The rows of a table to seal: the new ones (after the greatest id chained), and the ones that
     * came late (an id below it, written in the last LATE_SECONDS, not chained yet: a write after
     * the response, a transaction that ended later), in the order of their ids.
     *
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model
     * @return \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model>
     */
    protected static function toSeal(string $table, string $model, Carbon $settled): \Illuminate\Support\Collection
    {
        $pruned = static::prunedUpto($table);
        $max = max($pruned, intval(LogConnection::db()->table('log_chain')->where('table_name', $table)->max('row_id') ?? 0));
        $rows = $model::query()->where('id', '>', $max)->where('created_at', '<=', $settled)->orderBy('id')->limit(static::SEAL_LIMIT)->get();
        $lateIds = $model::query()->where('id', '<=', $max)->where('id', '>', $pruned)
            ->where('created_at', '>=', $settled->copy()->subSeconds(static::LATE_SECONDS))->where('created_at', '<=', $settled)
            ->orderBy('id')->limit(static::SEAL_LIMIT)->pluck('id')->map(fn ($id) => intval($id))->all();
        if (count($lateIds) > 0) {
            $chained = LogConnection::db()->table('log_chain')->where('table_name', $table)->whereIn('row_id', $lateIds)->pluck('row_id')->map(fn ($id) => intval($id))->all();
            $late = array_values(array_diff($lateIds, $chained));
            if (count($late) > 0) {
                $rows = $model::query()->whereIn('id', $late)->get()->concat($rows)->sortBy('id')->values();
            }
        }
        return $rows;
    }

    /**
     * Seal the rows not chained yet of every log (the job).
     *
     * @return array<string, int> table => rows sealed
     */
    public static function seal(?Carbon $now = null): array
    {
        $out = [];
        if (!static::enabled() || !static::hasKey()) {
            return $out;
        }
        $keys = static::keys();
        $keyId = strval(array_key_first($keys));
        $key = $keys[$keyId];
        $settled = ($now ?? Carbon::now())->copy()->subSeconds(static::SETTLE_SECONDS);
        foreach (static::tables() as $table => $def) {
            $out[$table] = 0;
            /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
            $model = $def['model'];
            if (method_exists($model, 'tableExists') && !$model::tableExists()) {
                continue;
            }
            $chain = static::head($table);
            $insert = [];
            foreach (static::toSeal($table, $model, $settled) as $row) {
                $content = static::content($row, $def['columns']);
                $rowHash = static::rowHash($key, $table, intval($row->id), $content);
                $chain = static::chainHash($key, $chain, $rowHash);
                $insert[] = ['table_name' => $table, 'row_id' => intval($row->id), 'row_hash' => $rowHash, 'chain_hash' => $chain,
                    'key_id' => $keyId, 'created_at' => Carbon::now()];
                LogForward::send($table, intval($row->id), $content, $chain);
            }
            foreach (array_chunk($insert, 500) as $chunk) {
                LogConnection::db()->table('log_chain')->insert($chunk);
            }
            $out[$table] = count($insert);
            if (count($insert) > 0) {
                $heads = static::heads();
                // and the greatest row sealed (kept apart from the chain: entries taken out of its end
                // do not make rows below it look "not sealed yet")
                $sealed = max(intval($heads[$table]['row_id'] ?? 0), max(array_column($insert, 'row_id')));
                $heads[$table] = ['chain_hash' => $chain, 'row_id' => $sealed];
                System::log_chain_heads($heads);
            }
        }
        return $out;
    }

    /**
     * The old rows of a log deleted on purpose (the retention) up to a row: a cut, with the chain at
     * the end of the first entries that are all of those rows, and those entries go. Entries of
     * those rows made later (rows that came late) stay until a later cut: their rows are counted
     * as deleted by the retention, not as deleted. Called where the rows are deleted.
     */
    public static function cut(string $table, int $uptoRowId): void
    {
        try {
            if (!LogConnection::schema()->hasTable('log_chain')) {
                return;
            }
            $first = LogConnection::db()->table('log_chain')->where('table_name', $table)->where('row_id', '>', $uptoRowId)->orderBy('id')->first();
            $query = LogConnection::db()->table('log_chain')->where('table_name', $table);
            if (isset($first)) {
                $query->where('id', '<', intval($first->id));
            }
            $at = $query->orderByDesc('id')->first();
            $last = static::lastCut($table);
            LogConnection::db()->table('log_chain_cuts')->insert([
                'table_name' => $table,
                'upto_row_id' => max($uptoRowId, isset($last) ? intval($last->upto_row_id) : 0),
                'upto_chain_id' => isset($at) ? intval($at->id) : (isset($last) ? intval($last->upto_chain_id) : 0),
                'chain_hash' => isset($at) ? strval($at->chain_hash) : (isset($last) ? strval($last->chain_hash) : ''),
                'created_at' => Carbon::now(),
            ]);
            if (isset($at)) {
                LogConnection::db()->table('log_chain')->where('table_name', $table)->where('id', '<=', intval($at->id))->delete();
            }
        } catch (\Throwable $e) {
            \Log::warning('[LogChain] cut: ' . get_class($e));
        }
    }

    /**
     * A new pass of the check of a table.
     *
     * @return array<string, mixed>
     */
    protected static function newPass(): array
    {
        return ['after' => 0, 'previous' => null, 'row_after' => 0, 'entries_done' => false, 'rows_done' => false, 'checked' => 0,
            'changed' => [], 'deleted' => [], 'broken' => [], 'no_key' => [], 'unchained' => [],
            'n_changed' => 0, 'n_deleted' => 0, 'n_broken' => 0, 'n_no_key' => 0, 'n_unchained' => 0];
    }

    /**
     * @param array<string, mixed> $pass
     * @param-out array<string, mixed> $pass
     */
    protected static function found(array &$pass, string $what, int $rowId): void
    {
        $pass['n_' . $what]++;
        if (count($pass[$what]) < static::IDS_KEPT) {
            $pass[$what][] = $rowId;
        }
    }

    /**
     * One piece of the check of a table, from where the pass is: the entries of the chain in the
     * order made (the chain follows, the row gives its HMAC, the row is there), then the rows
     * (each is chained, except the last LATE_SECONDS, which the job still seals).
     *
     * @param array{model: class-string, type: string, columns: array<int, string>} $def
     * @param array<string, string> $keys
     * @param array<string, mixed> $pass
     * @param-out array<string, mixed> $pass
     */
    protected static function step(string $table, array $def, array $keys, array &$pass, int $limit): void
    {
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
        $model = $def['model'];
        $pruned = static::prunedUpto($table);
        // the chain goes on from the last cut when the old entries went
        $cut = static::lastCut($table);
        if (is_null($pass['previous'])) {
            $pass['previous'] = '';
        }
        if (isset($cut) && intval($cut->upto_chain_id) >= intval($pass['after'])) {
            $pass['after'] = intval($cut->upto_chain_id);
            $pass['previous'] = strval($cut->chain_hash);
        }
        $read = 0;
        while (!$pass['entries_done'] && $read < $limit) {
            $chunk = LogConnection::db()->table('log_chain')->where('table_name', $table)->where('id', '>', intval($pass['after']))
                ->orderBy('id')->limit(min(1000, $limit - $read))->get();
            if ($chunk->isEmpty()) {
                $pass['entries_done'] = true;
                break;
            }
            $rows = $model::query()->whereIn('id', $chunk->pluck('row_id')->all())->get()->keyBy('id');
            foreach ($chunk as $entry) {
                $read++;
                $pass['checked']++;
                $pass['after'] = intval($entry->id);
                $rowId = intval($entry->row_id);
                $key = $keys[strval($entry->key_id)] ?? null;
                $previous = strval($pass['previous']);
                $pass['previous'] = strval($entry->chain_hash);
                if (!isset($key)) {
                    // made with a key no longer set: the old key is needed to check it
                    static::found($pass, 'no_key', $rowId);
                    continue;
                }
                if (!hash_equals(static::chainHash($key, $previous, strval($entry->row_hash)), strval($entry->chain_hash))) {
                    static::found($pass, 'broken', $rowId);
                    continue;
                }
                $row = $rows[$rowId] ?? null;
                if (!isset($row)) {
                    if ($rowId > $pruned) {
                        static::found($pass, 'deleted', $rowId);
                    }
                    continue;
                }
                if (!hash_equals(static::rowHash($key, $table, $rowId, static::content($row, $def['columns'])), strval($entry->row_hash))) {
                    static::found($pass, 'changed', $rowId);
                }
            }
        }
        $before = Carbon::now()->subSeconds(static::LATE_SECONDS);
        // only the rows below the end of the chain: the ones after it are not sealed yet (the job
        // seals SEAL_LIMIT rows a run; turned on over a large log, it catches up over some runs)
        $end = max(intval(static::heads()[$table]['row_id'] ?? 0), intval(LogConnection::db()->table('log_chain')->where('table_name', $table)->max('row_id') ?? 0));
        while ($pass['entries_done'] && !$pass['rows_done'] && $read < $limit) {
            $ids = $model::query()->where('id', '>', max($pruned, intval($pass['row_after'])))->where('id', '<=', $end)->where('created_at', '<=', $before)
                ->orderBy('id')->limit(min(1000, $limit - $read))->pluck('id')->map(fn ($id) => intval($id))->all();
            if (count($ids) === 0) {
                $pass['rows_done'] = true;
                break;
            }
            $read += count($ids);
            $chained = LogConnection::db()->table('log_chain')->where('table_name', $table)->whereIn('row_id', $ids)->pluck('row_id')->map(fn ($id) => intval($id))->all();
            foreach (array_diff($ids, $chained) as $rowId) {
                // older than the job seals: not chained (written very late, or put in afterwards)
                static::found($pass, 'unchained', intval($rowId));
            }
            $pass['row_after'] = max($ids);
        }
    }

    /**
     * The end of a table's pass: whether the end kept in the data database is still in the chain
     * (the last rows and their entries deleted together are found so).
     */
    protected static function endCut(string $table): bool
    {
        $head = static::heads()[$table] ?? null;
        if (!is_array($head) || strval($head['chain_hash'] ?? '') === '') {
            return false;
        }
        $hash = strval($head['chain_hash']);
        return !LogConnection::db()->table('log_chain')->where('table_name', $table)->where('chain_hash', $hash)->exists()
            && !LogConnection::db()->table('log_chain_cuts')->where('table_name', $table)->where('chain_hash', $hash)->exists();
    }

    /**
     * A pass as a result: the ids found (the first IDS_KEPT of each), their counts, what is left.
     *
     * @param array<string, mixed> $pass
     * @return array<string, mixed>
     */
    protected static function resultOf(string $table, array $pass): array
    {
        $done = $pass['entries_done'] && $pass['rows_done'];
        $left = 0;
        if (!$done) {
            /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
            $model = static::tables()[$table]['model'];
            $left = intval(LogConnection::db()->table('log_chain')->where('table_name', $table)->where('id', '>', intval($pass['after']))->count());
            if (!$pass['entries_done'] || !$pass['rows_done']) {
                $left += intval($model::query()->where('id', '>', max(static::prunedUpto($table), intval($pass['row_after'])))->count());
            }
        }
        return [
            'complete' => $done, 'left' => $left, 'checked' => intval($pass['checked']),
            'changed' => $pass['changed'], 'deleted' => $pass['deleted'], 'broken' => $pass['broken'], 'no_key' => $pass['no_key'], 'unchained' => $pass['unchained'],
            'n_changed' => intval($pass['n_changed']), 'n_deleted' => intval($pass['n_deleted']), 'n_broken' => intval($pass['n_broken']),
            'n_no_key' => intval($pass['n_no_key']), 'n_unchained' => intval($pass['n_unchained']),
            'cut_end' => $done && static::endCut($table),
        ];
    }

    /**
     * Check the chains all through (by hand, the tests).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function verify(): array
    {
        $out = [];
        $keys = static::keys();
        foreach (static::tables() as $table => $def) {
            $pass = static::newPass();
            /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
            $model = $def['model'];
            if ((method_exists($model, 'tableExists') && !$model::tableExists()) || count($keys) === 0) {
                $pass['entries_done'] = $pass['rows_done'] = true;
            } else {
                static::step($table, $def, $keys, $pass, PHP_INT_MAX);
            }
            $out[$table] = static::resultOf($table, $pass);
        }
        return $out;
    }

    /**
     * Whether a result of verify() found nothing wrong.
     *
     * @param array<string, array<string, mixed>> $result
     */
    public static function clean(array $result): bool
    {
        foreach ($result as $table) {
            if ($table['n_changed'] + $table['n_deleted'] + $table['n_broken'] + $table['n_no_key'] + $table['n_unchained'] > 0 || $table['cut_end']) {
                return false;
            }
        }
        return true;
    }

    /**
     * The check of the night (exment:log-verify) and of the button: a piece of VERIFY_LIMIT rows a
     * table, from where the last one stopped (System "log_chain_pass"); when a table is read to its
     * end, its pass ends and the next starts from the beginning. Kept for the page (System
     * "log_chain_verified": the counts and the first ids): "no problem" only when every table was
     * read all through; otherwise "partway". The system administrators get the bell when something
     * is found.
     *
     * @return array<string, mixed>
     */
    public static function runVerify(?int $limit = null): array
    {
        if (!static::enabled() || !static::hasKey()) {
            return [];
        }
        $keys = static::keys();
        $passes = static::arrayOf(System::log_chain_pass());
        $kept = ['at' => Carbon::now()->format('Y-m-d H:i:s'), 'tables' => []];
        $found = false;
        $complete = true;
        foreach (static::tables() as $table => $def) {
            $pass = isset($passes[$table]) && is_array($passes[$table]) ? $passes[$table] + static::newPass() : static::newPass();
            /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
            $model = $def['model'];
            if (method_exists($model, 'tableExists') && !$model::tableExists()) {
                $pass['entries_done'] = $pass['rows_done'] = true;
            } else {
                static::step($table, $def, $keys, $pass, $limit ?? static::VERIFY_LIMIT);
            }
            $result = static::resultOf($table, $pass);
            $kept['tables'][$table] = $result;
            $complete = $complete && $result['complete'];
            $found = $found || !static::clean([$table => $result]);
            // a pass read to its end: the next starts again
            $passes[$table] = $result['complete'] ? static::newPass() : $pass;
        }
        $kept['complete'] = $complete;
        $kept['clean'] = $complete && !$found;
        System::log_chain_pass($passes);
        System::log_chain_verified($kept);
        if ($found) {
            foreach (array_map('intval', (array)(System::system_admin_users() ?? [])) as $adminId) {
                $navbar = new NotifyNavbar();
                $navbar->fill([
                    'notify_id' => 0,
                    'target_user_id' => $adminId,
                    'notify_subject' => mb_substr(strval(exmtrans('log_integrity.bell_subject')), 0, 200),
                    'notify_body' => strval(exmtrans('log_integrity.bell_body')),
                    'trigger_user_id' => null,
                ]);
                $navbar->save();
            }
        }
        return $kept;
    }
}
