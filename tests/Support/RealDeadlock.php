<?php

namespace Exceedone\Exment\Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * An error at which the database rolls back the whole open transaction of the test: on MySQL / MariaDB a real deadlock of which
 * its connection is the victim, on SQL Server a conversion error.
 */
trait RealDeadlock
{
    private static string $deadlockTable = 'zz_swallowed_a';

    /** DDL: not inside the transaction of a test. */
    private function makeDeadlockTable(): void
    {
        $this->dropDeadlockTable();
        DB::statement('create table ' . self::$deadlockTable . ' (id int primary key, n int, u int unique)' . (DB::getDriverName() === 'sqlsrv' ? '' : ' engine=InnoDB'));
        DB::table(self::$deadlockTable)->insert(array_map(fn ($i) => ['id' => $i, 'n' => 0, 'u' => $i], range(1, 300)));
    }

    private function dropDeadlockTable(): void
    {
        DB::statement('drop table if exists ' . self::$deadlockTable);
    }

    /**
     * Another process has changed the rows 2.. and waits for row 1, which is changed here; then this connection asks for row 2.
     * The other one has changed more rows, so this one is rolled back.
     *
     * @throws \Illuminate\Database\QueryException
     */
    private function deadlock(): void
    {
        if (DB::getDriverName() === 'sqlsrv') {
            DB::select("select cast('abc' as int) as n");
        }
        $c = DB::connection()->getConfig();
        $code = '$p = new PDO("mysql:host=' . $c['host'] . ';port=' . $c['port'] . ';dbname=' . $c['database'] . '", $argv[1], (string)getenv("EXMENT_TEST_OTHER"));'
            . '$p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $p->beginTransaction(); $p->exec("update ' . self::$deadlockTable . ' set n = n + 1 where id > 1");'
            . 'echo "ready\n"; try { $p->exec("update ' . self::$deadlockTable . ' set n = n + 1 where id = 1"); } catch (Throwable $e) { echo $e->getMessage(); } $p->rollBack();';
        DB::table(self::$deadlockTable)->where('id', 1)->update(['n' => 5]);
        $process = proc_open([PHP_BINARY, '-r', $code, '--', $c['username']], [1 => ['pipe', 'w']], $pipes, null, ['EXMENT_TEST_OTHER' => strval($c['password'])]);
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]));
        usleep(300000); // the other process waits for row 1 now
        try {
            DB::table(self::$deadlockTable)->where('id', 2)->update(['n' => 5]);
        } finally {
            stream_get_contents($pipes[1]);
            proc_close($process);
        }
    }
}
