<?php

namespace Exceedone\Exment\Services\DbMaintenance;

use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;

/**
 * The upkeep of the database (ISS02989), on the tuning page and with exment:db-maintenance.
 *
 * - what it shows: the size and the free space of each table (InnoDB keeps the space of deleted
 *   rows: a data archive or a purge does not make the disk smaller), when its statistics were
 *   taken, and the search indexes of Exment that nothing used (MySQL 8, performance_schema)
 * - "refresh the statistics" (ANALYZE TABLE / UPDATE STATISTICS): light; from the page, or at the
 *   hour of the plan
 * - "compact" (OPTIMIZE TABLE / ALTER INDEX ... REORGANIZE): the table is copied and made again.
 *   Only a system administrator who presses it, or the hour an administrator set: never on its
 *   own. Before, the size, the time it may take and the free space it needs are shown; it stops
 *   when the free space is known and too small, and asks for a backup of the last days.
 *
 * Only the tables of the database of Exment are named (taken from the schema, never from the
 * request as they are). Each run is kept (System::db_maintenance_log) and in the log.
 */
class DbMaintenance
{
    public const FEATURE = 'db_maintenance';

    public const ANALYZE = 'analyze';
    public const OPTIMIZE = 'optimize';

    /** A table is worth compacting from this much free space (and 10% of its size). */
    public const COMPACT_MIN_BYTES = 64 * 1024 * 1024;
    public const COMPACT_MIN_RATIO = 0.1;

    /** What a compaction copies in a second, for the estimate (a slow disk: on the safe side). */
    public const BYTES_PER_SECOND = 30 * 1024 * 1024;

    /** A backup this recent (days) lets a compaction run without asking. */
    public const BACKUP_DAYS = 7;

    /** A data archive that deleted this many rows suggests to compact. */
    public const SUGGEST_AFTER_ROWS = 10000;

    /** The runs kept in System::db_maintenance_log. */
    public const LOG_KEEP = 50;

    /** @var string|null a test sets the driver ("mysql", "mariadb", "sqlsrv") */
    public static $driver;

    /** @var int|null|false a test sets the free space of the disk of the database (false: unknown) */
    public static $diskFree;

    /**
     * mysql, mariadb, sqlsrv or another one (nothing is offered then).
     */
    public static function driver(): string
    {
        if (isset(static::$driver)) {
            return static::$driver;
        }
        $name = DB::connection()->getDriverName();
        if ($name === 'mysql' || $name === 'mariadb') {
            try {
                $version = strval(DB::selectOne('select version() as v')->v ?? '');
                return stripos($version, 'mariadb') !== false ? 'mariadb' : 'mysql';
            } catch (\Throwable $e) {
                return 'mysql';
            }
        }
        return $name === 'sqlsrv' ? 'sqlsrv' : $name;
    }

    public static function supported(): bool
    {
        return in_array(static::driver(), ['mysql', 'mariadb', 'sqlsrv'], true);
    }

    /**
     * The tables of the database of Exment, the biggest first.
     *
     * @return array<int, array{name: string, label: string|null, rows: int, bytes: int, free: int, analyzed_at: string|null, compactable: bool, seconds: int}>
     */
    public static function tables(?int $limit = null): array
    {
        $rows = static::driver() === 'sqlsrv' ? static::tablesOfSqlServer() : static::tablesOfMysql();
        $labels = static::labels();
        $tables = [];
        foreach ($rows as $row) {
            $name = strval($row['name']);
            $bytes = intval($row['bytes']);
            $free = intval($row['free']);
            $tables[] = [
                'name' => $name, 'label' => $labels[$name] ?? null, 'rows' => intval($row['rows']), 'bytes' => $bytes, 'free' => $free,
                'analyzed_at' => isset($row['analyzed_at']) ? substr(strval($row['analyzed_at']), 0, 16) : null,
                'compactable' => static::compactable($bytes, $free), 'seconds' => static::seconds($bytes),
            ];
        }
        usort($tables, function ($a, $b) {
            return $b['bytes'] <=> $a['bytes'] ?: strcmp($a['name'], $b['name']);
        });
        return isset($limit) ? array_slice($tables, 0, $limit) : $tables;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function tablesOfMysql(): array
    {
        $rows = DB::select('select TABLE_NAME as name, TABLE_ROWS as `rows`, DATA_LENGTH + INDEX_LENGTH as bytes, DATA_FREE as free
            from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_TYPE = ?', ['BASE TABLE']);
        $analyzed = [];
        if (static::driver() === 'mysql') {
            // the statistics of InnoDB (MySQL 8): readable with the privileges Exment needs; else not shown
            try {
                foreach (DB::select('select table_name as name, last_update as at from mysql.innodb_table_stats where database_name = database()') as $stat) {
                    $analyzed[strval($stat->name)] = strval($stat->at);
                }
            } catch (\Throwable $e) {
            }
        }
        return array_map(function ($row) use ($analyzed) {
            return ['name' => $row->name, 'rows' => $row->rows, 'bytes' => $row->bytes, 'free' => $row->free, 'analyzed_at' => $analyzed[strval($row->name)] ?? null];
        }, $rows);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function tablesOfSqlServer(): array
    {
        // SQL Server gives back the space of deleted rows to its own file: no "free" to compact
        // by table; REORGANIZE puts the pages of the indexes in order
        $rows = DB::select("select t.name as name, sum(case when p.index_id in (0, 1) then p.row_count else 0 end) as [rows],
                sum(p.reserved_page_count) * 8192 as bytes, 0 as free,
                (select max(STATS_DATE(s.object_id, s.stats_id)) from sys.stats s where s.object_id = t.object_id) as analyzed_at
            from sys.tables t join sys.dm_db_partition_stats p on p.object_id = t.object_id group by t.name, t.object_id");
        return array_map(function ($row) {
            return (array)$row;
        }, $rows);
    }

    /**
     * The names of the custom tables by the name of their table in the database.
     *
     * @return array<string, string>
     */
    protected static function labels(): array
    {
        $labels = [];
        try {
            foreach (CustomTable::allRecords() as $table) {
                $labels[getDBTableName($table)] = strval($table->table_view_name);
            }
        } catch (\Throwable $e) {
        }
        return $labels;
    }

    public static function compactable(int $bytes, int $free): bool
    {
        return $free >= static::COMPACT_MIN_BYTES && $free >= ($bytes + $free) * static::COMPACT_MIN_RATIO;
    }

    /** About how long a compaction of so many bytes takes, in seconds. */
    public static function seconds(int $bytes): int
    {
        return max(1, intval(ceil($bytes / static::BYTES_PER_SECOND)));
    }

    /**
     * The free space of the disk of the database, when the database is on this server (else null:
     * a database on another server, as RDS, is not known here).
     */
    public static function diskFree(): ?int
    {
        if (isset(static::$diskFree)) {
            return static::$diskFree === false ? null : intval(static::$diskFree);
        }
        if (static::driver() === 'sqlsrv') {
            return null;
        }
        try {
            $dir = strval(DB::selectOne('select @@datadir as d')->d ?? '');
            if ($dir !== '' && @is_dir($dir)) {
                $free = @disk_free_space($dir);
                return $free === false ? null : intval($free);
            }
        } catch (\Throwable $e) {
        }
        return null;
    }

    /**
     * The search indexes of Exment (index_column_*) that nothing read since the database started
     * (MySQL 8 with performance_schema; else none is shown). They only make the writes slower.
     *
     * @return array<int, array{table: string, label: string|null, index: string}>
     */
    public static function unusedIndexes(): array
    {
        if (static::driver() !== 'mysql') {
            return [];
        }
        try {
            $rows = DB::select("select object_name as t, index_name as i from sys.schema_unused_indexes where object_schema = database() and index_name like 'index\\_column\\_%' order by object_name, index_name");
        } catch (\Throwable $e) {
            return [];
        }
        $labels = static::labels();
        return array_map(function ($row) use ($labels) {
            return ['table' => strval($row->t), 'label' => $labels[strval($row->t)] ?? null, 'index' => strval($row->i)];
        }, $rows);
    }

    /**
     * The last backup that succeeded, if it is recent (BACKUP_DAYS).
     */
    public static function recentBackup(): ?BackupRun
    {
        try {
            return BackupRun::query()->where('kind', BackupRun::KIND_BACKUP)
                ->whereIn('status', [BackupRun::STATUS_SUCCEEDED, BackupRun::STATUS_WARNING])
                ->where('created_at', '>=', now()->subDays(static::BACKUP_DAYS))->orderByDesc('id')->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * What a compaction of the table would take, and whether it may run now.
     *
     * @return array{table: string, bytes: int, seconds: int, needs: int, disk_free: int|null, enough: bool|null, backup: bool}
     */
    public static function preview(string $table): array
    {
        $row = static::tableOf($table);
        $needs = $row['bytes'];
        $free = static::diskFree();
        return [
            'table' => $row['name'], 'bytes' => $row['bytes'], 'seconds' => $row['seconds'], 'needs' => $needs,
            'disk_free' => $free, 'enough' => isset($free) ? $free > $needs : null, 'backup' => static::recentBackup() !== null,
        ];
    }

    /**
     * Refresh the statistics of the tables (all: none named).
     *
     * @param array<int, string> $names
     * @return array<int, string> the tables done
     */
    public static function analyze(array $names = [], ?int $userId = null, string $by = 'screen'): array
    {
        static::ensureSupported();
        $tables = count($names) > 0 ? array_map(function ($name) {
            return static::tableOf($name)['name'];
        }, $names) : array_column(static::tables(), 'name');
        $done = [];
        foreach ($tables as $name) {
            $quoted = static::quote($name);
            if (static::driver() === 'sqlsrv') {
                DB::statement('UPDATE STATISTICS ' . $quoted);
            } else {
                DB::select('ANALYZE TABLE ' . $quoted);
            }
            $done[] = $name;
        }
        static::record(static::ANALYZE, $done, $userId, $by, null);
        return $done;
    }

    /**
     * Compact one table: it is copied and made again (MySQL 8 and MariaDB: OPTIMIZE TABLE, online
     * for InnoDB but with a short lock at its start and its end; SQL Server: the indexes
     * reorganized). Refused when the free space is known and too small, or without a recent
     * backup unless $withoutBackup.
     *
     * @return array{table: string, seconds: float, before: int, after: int}
     */
    public static function optimize(string $table, ?int $userId = null, bool $withoutBackup = false, string $by = 'screen'): array
    {
        static::ensureSupported();
        $preview = static::preview($table);
        if ($preview['enough'] === false) {
            throw new DbMaintenanceException('disk', ['needs' => static::mb($preview['needs']), 'free' => static::mb(intval($preview['disk_free']))]);
        }
        if (!$preview['backup'] && !$withoutBackup) {
            throw new DbMaintenanceException('backup', ['days' => static::BACKUP_DAYS]);
        }
        $name = $preview['table'];
        $quoted = static::quote($name);
        $start = microtime(true);
        if (static::driver() === 'sqlsrv') {
            DB::statement('ALTER INDEX ALL ON ' . $quoted . ' REORGANIZE');
        } else {
            $results = DB::select('OPTIMIZE TABLE ' . $quoted);
            foreach ($results as $result) {
                // InnoDB answers "note: Table does not support optimize, doing recreate + analyze instead" and then "status: OK"
                if (strtolower(strval($result->Msg_type ?? '')) === 'error') {
                    throw new DbMaintenanceException('failed', ['message' => strval($result->Msg_text ?? '')]);
                }
            }
        }
        $seconds = round(microtime(true) - $start, 1);
        $after = static::tableOf($name)['bytes'];
        static::record(static::OPTIMIZE, [$name], $userId, $by, ['seconds' => $seconds, 'before' => $preview['bytes'], 'after' => $after, 'without_backup' => !$preview['backup']]);
        return ['table' => $name, 'seconds' => $seconds, 'before' => $preview['bytes'], 'after' => $after];
    }

    // ---------------------------------------------------------------- the plan

    /**
     * The plan an administrator set: the hour (0-23, null: none), the tables to compact at that
     * hour, and whether the statistics are refreshed then.
     *
     * @return array{hour: int|null, optimize: array<int, string>, analyze: bool}
     */
    public static function plan(): array
    {
        $plan = static::asArray(System::db_maintenance_plan());
        $hour = $plan['hour'] ?? null;
        return [
            'hour' => is_numeric($hour) && intval($hour) >= 0 && intval($hour) <= 23 ? intval($hour) : null,
            'optimize' => array_values(array_map('strval', (array)($plan['optimize'] ?? []))),
            'analyze' => boolval($plan['analyze'] ?? false),
        ];
    }

    /**
     * @param array<int, string> $optimize
     */
    public static function savePlan(?int $hour, array $optimize, bool $analyze): void
    {
        $names = array_values(array_unique(array_map(function ($name) {
            return static::tableOf(strval($name))['name'];
        }, $optimize)));
        System::db_maintenance_plan(['hour' => $hour, 'optimize' => $names, 'analyze' => $analyze]);
        System::clearCache();
    }

    /**
     * The run of the plan (exment:db-maintenance scheduled, every hour): only at its hour. A table
     * that cannot be compacted now (the disk, no backup) is skipped and kept in the record.
     *
     * @return array<int, string> what was done or skipped, one line each
     */
    public static function runPlan(?\Carbon\Carbon $now = null): array
    {
        $plan = static::plan();
        $now = $now ?? now();
        if (!isset($plan['hour']) || intval($now->format('G')) !== $plan['hour'] || !static::supported()) {
            return [];
        }
        $lines = [];
        if ($plan['analyze']) {
            $lines[] = 'analyze: ' . count(static::analyze([], null, 'schedule')) . ' tables';
        }
        foreach ($plan['optimize'] as $name) {
            try {
                $result = static::optimize($name, null, false, 'schedule');
                $lines[] = 'optimize ' . $result['table'] . ': ' . static::mb($result['before']) . ' -> ' . static::mb($result['after']) . ' (' . $result['seconds'] . ' s)';
            } catch (DbMaintenanceException $e) {
                $lines[] = 'optimize ' . $name . ': skipped: ' . $e->text();
                static::record('skipped', [$name], null, 'schedule', ['reason' => $e->reason]);
            }
        }
        return $lines;
    }

    // ---------------------------------------------------------------- the record

    /**
     * The last runs, the newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function log(): array
    {
        return array_values(array_filter(static::asArray(System::db_maintenance_log()), 'is_array'));
    }

    /**
     * @param array<int, string> $tables
     * @param array<string, mixed>|null $more
     */
    protected static function record(string $action, array $tables, ?int $userId, string $by, ?array $more): void
    {
        $entry = ['at' => now()->format('Y-m-d H:i:s'), 'action' => $action, 'tables' => $tables, 'user_id' => $userId, 'by' => $by] + ($more ?? []);
        \Log::info('[Exment] database upkeep: ' . json_encode($entry));
        $log = array_slice(array_merge([$entry], static::log()), 0, static::LOG_KEEP);
        System::db_maintenance_log($log);
        System::clearCache();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The table of the database of that name, as the schema has it (never the name of a request
     * as it is).
     *
     * @return array{name: string, label: string|null, rows: int, bytes: int, free: int, analyzed_at: string|null, compactable: bool, seconds: int}
     */
    public static function tableOf(string $name): array
    {
        foreach (static::tables() as $table) {
            if ($table['name'] === $name) {
                return $table;
            }
        }
        throw new DbMaintenanceException('table', ['table' => $name]);
    }

    /**
     * A json setting as an array (System gives objects for json).
     *
     * @param mixed $value
     * @return array<mixed>
     */
    protected static function asArray($value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        } elseif (is_object($value)) {
            $value = json_decode(strval(json_encode($value)), true);
        }
        if (!is_array($value)) {
            return [];
        }
        return array_map(function ($item) {
            return is_object($item) ? json_decode(strval(json_encode($item)), true) : $item;
        }, $value);
    }

    protected static function quote(string $name): string
    {
        return static::driver() === 'sqlsrv' ? '[' . str_replace(']', ']]', $name) . ']' : '`' . str_replace('`', '``', $name) . '`';
    }

    protected static function ensureSupported(): void
    {
        if (!static::supported()) {
            throw new DbMaintenanceException('driver', ['driver' => static::driver()]);
        }
    }

    public static function mb(int $bytes): string
    {
        return number_format($bytes / 1024 / 1024, 1) . ' MB';
    }
}
