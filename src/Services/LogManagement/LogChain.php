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
 * The check (exment:log-verify, the page) walks the chain: a row whose content no longer gives its
 * HMAC was changed; a row that is no longer there was deleted; a chain that does not follow was
 * changed itself. The old rows deleted on purpose (the retention, LogCatalog, exment:log-clear)
 * leave a cut (log_chain_cuts) with the chain at that place: the check goes on from there.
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

    /** The entries of the chain checked a table at most (the newest). */
    public const VERIFY_LIMIT = 100000;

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
     * Where the chain of a table goes on from: its last entry, else its last cut, else empty.
     *
     * @return array{0: int, 1: string}
     */
    protected static function head(string $table): array
    {
        $last = LogConnection::db()->table('log_chain')->where('table_name', $table)->orderByDesc('row_id')->first();
        if (isset($last)) {
            return [intval($last->row_id), strval($last->chain_hash)];
        }
        $cut = LogConnection::db()->table('log_chain_cuts')->where('table_name', $table)->orderByDesc('id')->first();
        return isset($cut) ? [intval($cut->upto_row_id), strval($cut->chain_hash)] : [0, ''];
    }

    /**
     * Seal the new rows of every log (the job).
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
            [$lastId, $chain] = static::head($table);
            $rows = $model::query()->where('id', '>', $lastId)->where('created_at', '<=', $settled)->orderBy('id')->limit(static::SEAL_LIMIT)->get();
            $insert = [];
            foreach ($rows as $row) {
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
                $heads[$table] = ['row_id' => intval(end($insert)['row_id']), 'chain_hash' => $chain];
                System::log_chain_heads($heads);
            }
        }
        return $out;
    }

    /**
     * The old rows of a log deleted on purpose (the retention) up to a row: a cut, with the chain at
     * that place, and the entries before it go. Called where they are deleted.
     */
    public static function cut(string $table, int $uptoRowId): void
    {
        try {
            if (!LogConnection::schema()->hasTable('log_chain')) {
                return;
            }
            $at = LogConnection::db()->table('log_chain')->where('table_name', $table)->where('row_id', '<=', $uptoRowId)->orderByDesc('row_id')->first();
            if (!isset($at)) {
                return;
            }
            LogConnection::db()->table('log_chain_cuts')->insert([
                'table_name' => $table, 'upto_row_id' => intval($at->row_id), 'chain_hash' => strval($at->chain_hash), 'created_at' => Carbon::now(),
            ]);
            LogConnection::db()->table('log_chain')->where('table_name', $table)->where('row_id', '<=', intval($at->row_id))->delete();
        } catch (\Throwable $e) {
            \Log::warning('[LogChain] cut: ' . $e->getMessage());
        }
    }

    /**
     * Check the chains.
     *
     * @return array<string, array{checked: int, changed: array<int, int>, deleted: array<int, int>, broken: array<int, int>, unsealed: int, cut_end: bool}>
     */
    public static function verify(): array
    {
        $heads = static::heads();
        $out = [];
        $keys = static::keys();
        foreach (static::tables() as $table => $def) {
            $result = ['checked' => 0, 'changed' => [], 'deleted' => [], 'broken' => [], 'unsealed' => 0, 'cut_end' => false];
            /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
            $model = $def['model'];
            if ((method_exists($model, 'tableExists') && !$model::tableExists()) || count($keys) === 0) {
                $out[$table] = $result;
                continue;
            }
            $cut = LogConnection::db()->table('log_chain_cuts')->where('table_name', $table)->orderByDesc('id')->first();
            $previous = isset($cut) ? strval($cut->chain_hash) : '';
            $entries = LogConnection::db()->table('log_chain')->where('table_name', $table)->orderBy('row_id')->limit(static::VERIFY_LIMIT)->get();
            foreach ($entries->chunk(1000) as $chunk) {
                $rows = $model::query()->whereIn('id', $chunk->pluck('row_id')->all())->get()->keyBy('id');
                foreach ($chunk as $entry) {
                    $key = $keys[strval($entry->key_id)] ?? null;
                    $result['checked']++;
                    if (!isset($key)) {
                        $result['broken'][] = intval($entry->row_id);
                        $previous = strval($entry->chain_hash);
                        continue;
                    }
                    // the chain itself: the entry follows the one before
                    if (!hash_equals(static::chainHash($key, $previous, strval($entry->row_hash)), strval($entry->chain_hash))) {
                        $result['broken'][] = intval($entry->row_id);
                        $previous = strval($entry->chain_hash);
                        continue;
                    }
                    $previous = strval($entry->chain_hash);
                    $row = $rows[intval($entry->row_id)] ?? null;
                    if (!isset($row)) {
                        $result['deleted'][] = intval($entry->row_id);
                        continue;
                    }
                    if (!hash_equals(static::rowHash($key, $table, intval($entry->row_id), static::content($row, $def['columns'])), strval($entry->row_hash))) {
                        $result['changed'][] = intval($entry->row_id);
                    }
                }
            }
            [$lastId, $lastChain] = static::head($table);
            // the end kept apart: the chain does not end before it
            $head = $heads[$table] ?? null;
            if (is_array($head) && (intval($head['row_id'] ?? 0) > $lastId
                || (intval($head['row_id'] ?? 0) === $lastId && !hash_equals(strval($head['chain_hash'] ?? ''), $lastChain)))) {
                $result['cut_end'] = true;
            }
            $result['unsealed'] = intval($model::query()->where('id', '>', $lastId)->count());
            $out[$table] = $result;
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
            if (count($table['changed']) + count($table['deleted']) + count($table['broken']) > 0 || $table['cut_end']) {
                return false;
            }
        }
        return true;
    }

    /**
     * The check of the night (exment:log-verify): kept for the page (System "log_chain_verified",
     * the counts and the first ids only), and the system administrators get the bell when
     * something is wrong.
     *
     * @return array<string, mixed>
     */
    public static function runVerify(): array
    {
        if (!static::enabled() || !static::hasKey()) {
            return [];
        }
        $result = static::verify();
        $kept = ['at' => Carbon::now()->format('Y-m-d H:i:s'), 'clean' => static::clean($result), 'tables' => []];
        foreach ($result as $table => $r) {
            $kept['tables'][$table] = [
                'checked' => $r['checked'], 'unsealed' => $r['unsealed'], 'cut_end' => $r['cut_end'],
                'changed' => count($r['changed']), 'deleted' => count($r['deleted']), 'broken' => count($r['broken']),
                // the first ids, to look at
                'ids' => array_slice(array_values(array_unique(array_merge($r['changed'], $r['deleted'], $r['broken']))), 0, 20),
            ];
        }
        System::log_chain_verified($kept);
        if (!$kept['clean']) {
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
