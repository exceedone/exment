<?php

namespace Exceedone\Exment\Database;

/**
 * A short wait for the connection where Exment only checks whether the database answers (the
 * commands, exment:install / exment:update / exment:check-connection, and the database step of the
 * web installer): a database host that does not answer (the packets dropped, not refused) made them
 * wait for the timeout of the OS, often minutes, before the message to check DB_* in .env.
 *
 * The check connects once with PDO::ATTR_TIMEOUT = config exment.db_connect_timeout (seconds,
 * EXMENT_DB_CONNECT_TIMEOUT, 5 by default) on a connection of its own, then the connection is made
 * again with the settings of the site: the timeout of the connection the site works with is not
 * changed (a long query is never cut). 0 or empty: no check, as before.
 *
 * The check connects once (not again as Laravel does after an error of a lost connection), and a
 * failure is kept for the rest of the process (the same settings of the connection): the helpers
 * of the commands (canConnection(), hasTable()) then answer at once instead of waiting again. A
 * check that connects drops it.
 *
 * MySQL and MariaDB only (for pdo_mysql, ATTR_TIMEOUT is the timeout of the connect); another
 * driver is not checked here.
 */
class ConnectTimeout
{
    /** The drivers whose PDO::ATTR_TIMEOUT is the timeout of the connect. */
    public const DRIVERS = ['mysql', 'mariadb'];

    /** The connects the check tried in this process (read by the tests). */
    public static int $attempts = 0;

    /**
     * The checks that failed in this process: the name of the connection => its settings and the error.
     *
     * @var array<string, array{config: array<string, mixed>, error: \Throwable}>
     */
    protected static array $failed = [];

    /** The seconds of the check; 0: no check. */
    public static function seconds(): int
    {
        $value = config('exment.db_connect_timeout', 5);
        if (is_null($value) || $value === '' || !is_numeric($value)) {
            return 0;
        }
        return max(0, intval($value));
    }

    /**
     * The settings of the connection for the check: the PDO options with ATTR_TIMEOUT. The settings
     * as they are for 0 seconds or a driver not in DRIVERS, and when the site set ATTR_TIMEOUT itself.
     *
     * @param array<string, mixed> $config a connection of config/database.php
     * @return array<string, mixed>
     */
    public static function checkingConfig(array $config, int $seconds): array
    {
        if ($seconds <= 0 || !in_array(strval($config['driver'] ?? ''), static::DRIVERS, true)) {
            return $config;
        }
        $options = (array) ($config['options'] ?? []);
        if (!array_key_exists(\PDO::ATTR_TIMEOUT, $options)) {
            $options[\PDO::ATTR_TIMEOUT] = $seconds;
        }
        $config['options'] = $options;
        return $config;
    }

    /**
     * Connect once with the short timeout. Null: connected, or not checked (0 seconds, another
     * driver, or already connected); else the error. The connection is then made again, when it is
     * used, with the settings of the site.
     */
    public static function probe(?string $name = null): ?\Throwable
    {
        $name = $name ?? strval(config('database.default'));
        $config = config("database.connections.{$name}");
        if (!is_array($config)) {
            return null;
        }
        $checking = static::checkingConfig($config, static::seconds());
        if ($checking === $config || static::connected($name)) {
            return null;
        }

        $app = app();
        $db = $app->make('db');
        $db->purge($name);
        config(["database.connections.{$name}" => $checking]);
        // one try: Laravel's connector tries again after "Connection timed out". A connector the site
        // bound itself is used as it is
        $key = 'db.connector.' . strval($checking['driver']);
        $bound = $app->bound($key);
        if (!$bound) {
            $driver = strval($checking['driver']);
            $app->bind($key, function () use ($driver) {
                return static::connector($driver);
            });
        }
        try {
            $db->connection($name)->getPdo();
            unset(static::$failed[$name]);
            return null;
        } catch (\Throwable $e) {
            static::$failed[$name] = ['config' => $config, 'error' => $e];
            return $e;
        } finally {
            if (!$bound) {
                $app->offsetUnset($key);
            }
            config(["database.connections.{$name}" => $config]);
            $db->purge($name);
        }
    }

    /**
     * As probe(), but a check that failed already in this process (the same settings) is answered
     * without connecting again: the commands check once.
     */
    public static function probeOnce(?string $name = null): ?\Throwable
    {
        return static::failed($name) ?? static::probe($name);
    }

    /**
     * The error of a check that failed in this process, for the settings of the connection as they
     * are now; null: not checked, or it connected.
     */
    public static function failed(?string $name = null): ?\Throwable
    {
        $name = $name ?? strval(config('database.default'));
        if (!isset(static::$failed[$name])) {
            return null;
        }
        if (static::seconds() <= 0) {
            // no check (0): as before
            return null;
        }
        if (static::$failed[$name]['config'] !== config("database.connections.{$name}")) {
            // the settings changed (the web installer, a test): checked again when asked
            unset(static::$failed[$name]);
            return null;
        }
        return static::$failed[$name]['error'];
    }

    /** Forget the checks that failed (a database that is made now, the tests). */
    public static function forget(?string $name = null): void
    {
        if ($name === null) {
            static::$failed = [];
            return;
        }
        unset(static::$failed[$name]);
    }

    /** The connector of the check: MySQL or MariaDB, with one try. */
    protected static function connector(string $driver): \Illuminate\Database\Connectors\MySqlConnector
    {
        if ($driver === 'mariadb') {
            return new class () extends \Illuminate\Database\Connectors\MariaDbConnector {
                use ConnectsOnce;
            };
        }
        return new class () extends \Illuminate\Database\Connectors\MySqlConnector {
            use ConnectsOnce;
        };
    }

    /**
     * Connect: with the short timeout first (probe()), then with the settings of the site.
     *
     * @throws \Throwable the database cannot be reached
     */
    public static function connect(?string $name = null): void
    {
        if (($e = static::probe($name)) !== null) {
            throw $e;
        }
        \DB::connection($name)->getPdo();
    }

    /** Whether the connection is open already (it answered: nothing to wait for). */
    protected static function connected(string $name): bool
    {
        $connections = app('db')->getConnections();
        if (!isset($connections[$name])) {
            return false;
        }
        return $connections[$name]->getRawPdo() instanceof \PDO;
    }
}
