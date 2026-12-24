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

    /** @var array<string, int> the last id of each table before the test */
    private array $lastIds = [];

    /** @var array<int, mixed> the plugins that were on before the test */
    private array $pluginsOn = [];

    /** These tests really commit. What they add and turn off is put back by restoreDatabase(), or the tests after them see it. */
    private function rememberDatabase(): void
    {
        $this->pluginsOn = DB::table('plugins')->where('active_flg', 1)->pluck('id')->all();
        $this->lastIds = [];
        foreach ($this->tablesWithId() as $table) {
            $this->lastIds[$table] = intval(DB::table($table)->max('id'));
        }
    }

    private function restoreDatabase(): void
    {
        DB::table('plugins')->whereIn('id', $this->pluginsOn)->update(['active_flg' => 1]);
        $touched = [];
        DB::getSchemaBuilder()->withoutForeignKeyConstraints(function () use (&$touched) {
            foreach (array_intersect($this->tablesWithId(), array_keys($this->lastIds)) as $table) {
                if (DB::table($table)->where('id', '>', $this->lastIds[$table])->delete() > 0) {
                    $touched[] = $table;
                }
            }
        });
        // the next id too: some tests know the id their record gets
        foreach ($touched as $table) {
            DB::statement(DB::getDriverName() === 'sqlsrv'
                ? "dbcc checkident ('$table', reseed, {$this->lastIds[$table]})"
                : "alter table `$table` auto_increment = " . ($this->lastIds[$table] + 1));
        }
    }

    /**
     * Not by getTables(): MySQL keeps what it read there for a day, the next ids too, and tests after this one ask for them.
     *
     * @return array<int, string>
     */
    private function tablesWithId(): array
    {
        $schema = DB::getDriverName() === 'sqlsrv' ? 'schema_name()' : 'database()';
        $rows = DB::select("select c.table_name as name from information_schema.columns c where c.table_schema = $schema and c.column_name = 'id'"
            . " and c.data_type in ('int', 'bigint') and c.table_name <> ? and c.table_name not in (select v.table_name from information_schema.views v where v.table_schema = $schema)", [self::$deadlockTable]);
        return array_column($rows, 'name');
    }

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
     * Another process has changed the rows 2 to 100 and waits for row 1, which is changed here; then this connection asks for row 2.
     * The other one has changed more rows, so this one is rolled back. Not "id > 1": MariaDB 11.4 reads the whole table for it, and
     * waits for row 1 at once.
     *
     * @throws \Illuminate\Database\QueryException
     */
    private function deadlock(string $comment = ''): void
    {
        if (DB::getDriverName() === 'sqlsrv') {
            DB::select($comment . "select cast('abc' as int) as n");
        }
        $c = DB::connection()->getConfig();
        $code = '$p = new PDO("mysql:host=' . $c['host'] . ';port=' . $c['port'] . ';dbname=' . $c['database'] . '", $argv[1], (string)getenv("EXMENT_TEST_OTHER"));'
            . '$p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $p->beginTransaction(); $p->exec("update ' . self::$deadlockTable . ' set n = n + 1 where id between 2 and 100");'
            . 'echo "ready\n"; try { $p->exec("update ' . self::$deadlockTable . ' set n = n + 1 where id = 1"); } catch (Throwable $e) { echo $e->getMessage(); } $p->rollBack();';
        DB::table(self::$deadlockTable)->where('id', 1)->update(['n' => 5]);
        $process = proc_open([PHP_BINARY, '-r', $code, '--', $c['username']], [1 => ['pipe', 'w']], $pipes, null, ['EXMENT_TEST_OTHER' => strval($c['password'])]);
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]));
        usleep(300000); // the other process waits for row 1 now
        try {
            DB::update($comment . 'update ' . self::$deadlockTable . ' set n = 5 where id = 2');
        } finally {
            stream_get_contents($pipes[1]);
            proc_close($process);
        }
    }
}
