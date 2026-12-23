<?php

namespace Exceedone\Exment\Facades;

/**
 * @method static \Illuminate\Database\ConnectionInterface connection(string $name = null)
 * @method static string getDefaultConnection()
 * @method static void setDefaultConnection(string $name)
 * @method static \Illuminate\Database\Query\Builder table(string $table)
 * @method static \Illuminate\Database\Query\Expression raw($value)
 * @method static mixed selectOne(string $query, array<mixed> $bindings = [])
 * @method static array<mixed> select(string $query, array<mixed> $bindings = [])
 * @method static bool insert(string $query, array<mixed> $bindings = [])
 * @method static int update(string $query, array<mixed> $bindings = [])
 * @method static int delete(string $query, array<mixed> $bindings = [])
 * @method static bool statement(string $query, array<mixed> $bindings = [])
 * @method static int affectingStatement(string $query, array<mixed> $bindings = [])
 * @method static bool unprepared(string $query)
 * @method static array<mixed> prepareBindings(array<mixed> $bindings)
 * @method static mixed transaction(\Closure $callback, int $attempts = 1)
 * @method static void beginTransaction()
 * @method static void commit()
 * @method static void rollBack()
 * @method static int transactionLevel()
 * @method static array<mixed> pretend(\Closure $callback)

 * @method static string getDatabaseDriverName();
 * @method static bool isUseUnicodeMultipleColumn();
 * @method static bool isSqlServer();
 * @method static bool checkBackup();
 * @method static void backupDatabase($tempDir, ?callable $progress = null)
 * @method static void restoreDatabase($dirFullPath, ?callable $progress = null)
 * @method static void checkRestore(string $dirFullPath)
 * @method static void importTsv($dirFullPath, ?callable $progress = null)
 * @method static void createView($viewName, $query)
 * @method static void dropView($viewName)
 *
 *
 * @see \Illuminate\Database\DatabaseManager
 * @see \Illuminate\Database\Connection
 */
class ExmentDBFacade extends \Illuminate\Support\Facades\DB
{
    /** The drivers of the connections Exment makes with its own classes (ExmentServiceProvider::bootDatabase). */
    public const DRIVERS = ['mysql', 'mariadb', 'sqlsrv'];

    /**
     * Whether the default connection is one of Exment's classes (MySQL, MariaDB, SQL Server), whatever its name.
     * Not for another driver, as the sqlite of the .env of a new Laravel project before the database is set.
     */
    public static function isExmentConnection(): bool
    {
        try {
            $connection = static::connection();
        } catch (\Throwable $e) {
            return false;
        }
        return $connection instanceof \Exceedone\Exment\Database\ConnectionInterface && method_exists($connection, 'canConnection');
    }

    /**
     * Whether the database can be reached. A connection that is not one of Exment's classes (another driver, as
     * sqlite) cannot be used by Exment: false, never an error (the boot, package:discover, a command).
     */
    public static function canConnection(): bool
    {
        if (!static::isExmentConnection()) {
            return false;
        }
        $connection = static::connection();
        return method_exists($connection, 'canConnection') && boolval($connection->canConnection());
    }

    /** The driver of the default connection as the config says it (for a message), or null. */
    public static function configuredDriver(): ?string
    {
        $default = config('database.default');
        $driver = is_string($default) ? config("database.connections.{$default}.driver") : null;
        return is_string($driver) ? $driver : null;
    }
}
