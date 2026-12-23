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
 * Short tries, more of them: while one try waits, every other request of the table waits behind it (MySQL / MariaDB
 * queue later lock requests behind the pending exclusive one; SQL Server too). So the wait of one try is what the
 * other users feel; between the tries they run. The defaults (1 s x 8 tries, 1 s apart) keep the whole wait of the
 * administrator about as before (about 15 s) while the others wait at most about 1 s at a time (5 s with the old
 * 5 s x 3). The trade-off: a holder that keeps the table a little longer than one try (a 2-3 s report) is waited for
 * through several tries instead of one; a table that is never free for 1 s is refused, as before.
 * MySQL and MariaDB take whole seconds (lock_wait_timeout, 1 at least); SQL Server milliseconds (LOCK_TIMEOUT).
 *
 * A change that is still refused after the last try throws the QueryException of the last try; the callers turn it
 * into the message of the database error code (1205 mysql / 1222 sqlsrv: "try again later").
 *
 * Settings (config/exment.php):
 *  - storage_ddl_lock_wait_seconds  how long one try waits for the lock (default 1; 0 leaves the server's value)
 *  - storage_ddl_lock_attempts      how many tries (default 8)
 *  - storage_ddl_lock_pause_ms      the pause between two tries (default 1000), when the others run
 */
final class DdlLockTimeout
{
    /** MySQL / MariaDB: ER_LOCK_WAIT_TIMEOUT (a metadata lock wait too). */
    private const MYSQL_LOCK_WAIT = 1205;
    /** MySQL 8: a lock asked for with NOWAIT that another transaction holds (MariaDB: 1205) */
    private const MYSQL_NOWAIT = 3572;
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
        $seconds = max(0, intval(config('exment.storage_ddl_lock_wait_seconds', 1)));
        $attempts = max(1, intval(config('exment.storage_ddl_lock_attempts', 8)));
        $pauseMs = max(0, intval(config('exment.storage_ddl_lock_pause_ms', 1000)));

        $restore = $seconds > 0 ? static::apply($seconds) : null;
        try {
            for ($try = 1; ; $try++) {
                try {
                    return $change();
                } catch (QueryException $ex) {
                    if ($try >= $attempts || !static::isLockWait($ex)) {
                        throw $ex;
                    }
                    // the others run (and the holder of the lock may finish) before the next try
                    usleep($pauseMs * 1000);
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
        return in_array($code, [self::MYSQL_LOCK_WAIT, self::MYSQL_NOWAIT, self::SQLSRV_LOCK_WAIT], true);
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
