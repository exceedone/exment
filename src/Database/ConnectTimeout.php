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
 * MySQL and MariaDB only (for pdo_mysql, ATTR_TIMEOUT is the timeout of the connect); another
 * driver is not checked here.
 */
class ConnectTimeout
{
    /** The drivers whose PDO::ATTR_TIMEOUT is the timeout of the connect. */
    public const DRIVERS = ['mysql', 'mariadb'];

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

        $db = app('db');
        $db->purge($name);
        config(["database.connections.{$name}" => $checking]);
        try {
            $db->connection($name)->getPdo();
            return null;
        } catch (\Throwable $e) {
            return $e;
        } finally {
            config(["database.connections.{$name}" => $config]);
            $db->purge($name);
        }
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
