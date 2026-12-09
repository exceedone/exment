<?php

namespace Exceedone\Exment\Services\Storage;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Runs a schema change of a value table (ADD / DROP COLUMN, CREATE INDEX) with a short wait for the table's metadata
 * lock, and tries again a few times when the wait ends.
 *
 * Why: an ALTER needs the metadata lock of its table. While a long query or an open transaction holds that table, the
 * ALTER waits, and every query that comes after it waits behind it - the table stops. MySQL and MariaDB wait for
 * lock_wait_timeout seconds (default 1 year on MySQL 8.4, 1 day on the RDS of the staging), SQL Server forever
 * (LOCK_TIMEOUT -1). The measurement on the shared staging RDS (200 thousand rows, an open transaction of 15 s): the
 * ALTER waited 13 s and the reads and writes of the table stopped for up to 13 s; with lock_wait_timeout=5 it ended at
 * 5 s with error 1205 and the table was held at most 5 s. An ALGORITHM clause (INSTANT, INPLACE) does not shorten that
 * wait. Only the session's timeout does, and it is put back when the change ends.
 *
 * A change that is still refused after the last try throws the QueryException of the last try; the callers turn it
 * into the message of the database error code (1205 mysql / 1222 sqlsrv: "try again later").
 *
 * Settings (config/exment.php):
 *  - storage_ddl_lock_wait_seconds  how long one try waits for the lock (default 5; 0 leaves the server's value)
 *  - storage_ddl_lock_attempts      how many tries (default 3), with a pause that grows between them
 */
final class DdlLockTimeout
{
    /** MySQL / MariaDB: ER_LOCK_WAIT_TIMEOUT (a metadata lock wait too). */
    private const MYSQL_LOCK_WAIT = 1205;
    /** SQL Server: lock request time out period exceeded. */
    private const SQLSRV_LOCK_WAIT = 1222;

    /**
     * @template T
     * @param callable(): T $change the schema change; idempotent (a try can follow a try that ended in the middle)
     * @return T
     * @throws QueryException
     */
    public static function run(callable $change)
    {
        $seconds = max(0, intval(config('exment.storage_ddl_lock_wait_seconds', 5)));
        $attempts = max(1, intval(config('exment.storage_ddl_lock_attempts', 3)));

        $restore = $seconds > 0 ? static::apply($seconds) : null;
        try {
            for ($try = 1; ; $try++) {
                try {
                    return $change();
                } catch (QueryException $ex) {
                    if ($try >= $attempts || !static::isLockWait($ex)) {
                        throw $ex;
                    }
                    // let the holder of the lock finish: 1 s, then 2 s, ...
                    usleep($try * 1000000);
                }
            }
        } finally {
            if ($restore !== null) {
                $restore();
            }
        }
    }

    /** Whether the database gave up waiting for a lock (1205 on MySQL / MariaDB, 1222 on SQL Server). */
    public static function isLockWait(QueryException $ex): bool
    {
        $info = $ex->errorInfo ?? null;
        $code = is_array($info) && isset($info[1]) ? intval($info[1]) : 0;
        return in_array($code, [self::MYSQL_LOCK_WAIT, self::SQLSRV_LOCK_WAIT], true);
    }

    /**
     * Put the session's lock wait to $seconds. Returns the function that puts back what was there, or null when the
     * driver has no such setting or it could not be read (the change then runs with the server's value, as before).
     *
     * @return callable|null
     */
    private static function apply(int $seconds): ?callable
    {
        try {
            if (PhysicalSchemaManager::driverFamily() === 'sqlsrv') {
                $old = intval((DB::selectOne('SELECT @@LOCK_TIMEOUT AS v')->v ?? -1));
                DB::statement('SET LOCK_TIMEOUT ' . ($seconds * 1000));
                return static function () use ($old) {
                    DB::statement('SET LOCK_TIMEOUT ' . $old);
                };
            }
            $old = intval((DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 0));
            if ($old <= 0) {
                return null;
            }
            DB::statement('SET SESSION lock_wait_timeout = ' . $seconds);
            return static function () use ($old) {
                DB::statement('SET SESSION lock_wait_timeout = ' . $old);
            };
        } catch (\Throwable $ex) {
            return null;
        }
    }
}
