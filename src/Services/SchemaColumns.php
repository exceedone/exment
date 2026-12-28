<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;

/**
 * The columns of the tables of the database (hasColumn()), kept from one request to the next.
 *
 * The listing of a table is a query of the schema (information_schema on MySQL / MariaDB): it was
 * kept for the request only, so every request asked it again for each table it looked at (the
 * login users and the tables of the values of a data API request: three queries).
 *
 * It is kept in the cache store under the version of the schema: a value in the table systems that
 * changes with every statement that changes the schema through the connection of Exment (create,
 * alter, drop, rename: the migrations, the columns and the tables of Exment, the conversions of the
 * storage, see ConnectionTrait::statement()), and after a restore or an update (SchemaCheck). It is
 * read once a request; every server of the site sees a new version at once, so a server whose store
 * was not cleared (a file cache on each web server, a worker of the queue) does not read a listing
 * of before. Kept whether the cache of Exment (EXMENT_USE_CACHE) is used or not; with it, under its
 * generation too (a clear of the cache reads the listings again). A change of the schema made around
 * Exment (an ALTER by hand) is seen after a clear of the cache, or after an hour.
 */
final class SchemaColumns
{
    /** The version of the schema read in this request. */
    private const REQUEST_VERSION = 'exment_schema_version';

    /** @var bool a change of the version is being written (not one more for its own statement) */
    private static $changing = false;

    /**
     * The columns of a table (empty when it is not there).
     *
     * @param string|null $connection a connection of config/database.php, null: the default
     * @return array<int, string>
     */
    public static function listing(string $table, ?string $connection = null): array
    {
        $key = sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, (isset($connection) ? $connection . ':' : '') . $table);
        return static::kept($key, 'columns:' . $table, $connection, function () use ($table, $connection) {
            return static::knownOrNull(static::readWhileAltered(
                fn (): array => DB::connection($connection)->getSchemaBuilder()->getColumnListing($table),
                fn (): bool => static::hasTable($table, $connection)
            ), $table, $connection);
        });
    }

    /**
     * $listing, or null (kept(): not remembered) when it is empty although the table is there - the schema did not tell
     * (readWhileAltered()). Every table of Exment has columns and a primary key, so nothing is asked twice for it.
     *
     * @template T
     * @param array<int, T> $listing
     * @return array<int, T>|null
     */
    private static function knownOrNull(array $listing, string $table, ?string $connection = null): ?array
    {
        return count($listing) === 0 && static::hasTable($table, $connection) ? null : $listing;
    }

    /** How often a listing that came empty is read again, and the pause between, in milliseconds (readWhileAltered()). */
    private const ALTERED_TRIES = 20;
    private const ALTERED_PAUSE_MS = 100;

    /**
     * A listing of the schema that is empty although the table is there: read again. MariaDB answers information_schema
     * with no column at all for a table that another connection alters at that moment (an ALTER TABLE takes the
     * table for itself when it begins and when it ends, some hundredths of a second), and the listing was kept as "no
     * column": a record saved then was refused ("lacks pcol_...") while an index was made. A table that is not there has none, at
     * once.
     *
     * @template T
     * @param \Closure(): array<int, T> $read
     * @param \Closure(): bool $isThere
     * @return array<int, T>
     */
    public static function readWhileAltered(\Closure $read, \Closure $isThere, int $tries = self::ALTERED_TRIES, int $pauseMs = self::ALTERED_PAUSE_MS): array
    {
        $listing = $read();
        for ($i = 0; $i < $tries && count($listing) === 0 && ($i > 0 || $isThere()); $i++) {
            usleep($pauseMs * 1000);
            $listing = $read();
        }
        return $listing;
    }

    /**
     * The columns of a table as the schema builder gives them (readWhileAltered()). Default connection only.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function columnsOf(string $table): array
    {
        return static::readWhileAltered(
            fn (): array => DB::connection()->getSchemaBuilder()->getColumns($table),
            fn (): bool => static::hasTable($table)
        );
    }

    /**
     * The collation of each column of a table that has one (the text columns), kept as listing() is: a change of the
     * schema through Exment (an ALTER ... COLLATE) is seen at once. Default connection only.
     *
     * @return array<string, string> column name => collation
     */
    public static function collations(string $table): array
    {
        $key = sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, 'collations:' . $table);
        $pairs = static::kept($key, 'collations:' . $table, null, function () use ($table) {
            $columns = static::columnsOf($table);
            if (static::knownOrNull($columns, $table) === null) {
                return null;
            }
            $out = [];
            foreach ($columns as $c) {
                if (!empty($c['collation'])) {
                    $out[] = strval($c['name']) . '=' . strval($c['collation']);
                }
            }
            return $out;
        });
        $map = [];
        foreach ($pairs as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) === 2) {
                $map[$parts[0]] = $parts[1];
            }
        }
        return $map;
    }

    /**
     * The columns that are the first column of an index of a table (an index the database can range-scan for a
     * condition on that column), kept as listing() is: an index made or dropped through Exment is seen at once.
     * Default connection only.
     *
     * @return array<int, string>
     */
    public static function indexLeads(string $table): array
    {
        $key = sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, 'index_leads:' . $table);
        return static::kept($key, 'index_leads:' . $table, null, function () use ($table) {
            $out = [];
            foreach (DB::connection()->getSchemaBuilder()->getIndexes($table) as $index) {
                $first = $index['columns'][0] ?? null;
                if ($first !== null) {
                    $out[strtolower(strval($first))] = true;
                }
            }
            // no wait here: "no index" for a moment makes a search slower, nothing fails
            return static::knownOrNull(array_keys($out), $table);
        });
    }

    /**
     * The mediumtext columns of a table, kept as listing() is. Default connection only.
     *
     * @return array<int, string>
     */
    public static function mediumtexts(string $table): array
    {
        $key = sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, 'mediumtexts:' . $table);
        return static::kept($key, 'mediumtexts:' . $table, null, function () use ($table) {
            $columns = static::columnsOf($table);
            if (static::knownOrNull($columns, $table) === null) {
                return null;
            }
            $out = [];
            foreach ($columns as $c) {
                if (strtolower($c['type_name']) === 'mediumtext') {
                    $out[] = strval($c['name']);
                }
            }
            return $out;
        });
    }

    /**
     * The generated columns of a table made from a typed column of the storage (pcol_<suuid>), not from the JSON
     * (PhysicalTextSearch::sortsRight), kept as listing() is. Default connection only.
     *
     * @return array<int, string>
     */
    public static function generatedFromTyped(string $table): array
    {
        $key = sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, 'generated_typed:' . $table);
        return static::kept($key, 'generated_typed:' . $table, null, function () use ($table) {
            $columns = static::columnsOf($table);
            if (static::knownOrNull($columns, $table) === null) {
                return null;
            }
            $out = [];
            foreach ($columns as $c) {
                if (\Exceedone\Exment\Services\Storage\PhysicalTextSearch::sortsRight(strval($c['generation']['expression'] ?? ''))) {
                    $out[] = strval($c['name']);
                }
            }
            return $out;
        });
    }

    /**
     * Whether a column of a table is the first column of one of its indexes (case aside).
     */
    public static function leadsIndex(string $table, string $column): bool
    {
        return in_array(strtolower($column), static::indexLeads($table), true);
    }

    /**
     * Whether a table has a column (the name compared as Schema::hasColumn() does, case aside).
     *
     * @param string|null $connection a connection of config/database.php, null: the default
     */
    public static function hasColumn(string $table, string $column, ?string $connection = null): bool
    {
        return in_array(strtolower($column), array_map('strtolower', static::listing($table, $connection)), true);
    }

    /**
     * The tables of the database of a connection (its own schema, unqualified).
     *
     * @param string|null $connection a connection of config/database.php, null: the default
     * @return array<int, string>
     */
    public static function tables(?string $connection = null): array
    {
        $key = Define::SYSTEM_KEY_SESSION_ALL_DATABASE_TABLE_NAMES . (isset($connection) ? ':' . $connection : '');
        return static::kept($key, 'tables', $connection, function () use ($connection) {
            $schema = DB::connection($connection)->getSchemaBuilder();
            return $schema->getTableListing($schema->getCurrentSchemaName(), false);
        });
    }

    /**
     * Whether the database of a connection has a table (the name compared as the schema of MySQL
     * compares it, case aside).
     *
     * @param string|null $connection a connection of config/database.php, null: the default
     */
    public static function hasTable(string $table, ?string $connection = null): bool
    {
        $tables = static::tables($connection);
        return in_array($table, $tables, true) || in_array(strtolower($table), array_map('strtolower', $tables), true);
    }

    /**
     * A listing kept for the request and, under the version of the schema, in the cache store.
     *
     * @param \Closure(): (array<mixed>|null) $read null: the schema did not tell, nothing is remembered (knownOrNull())
     * @return array<int, string>
     */
    private static function kept(string $requestKey, string $what, ?string $connection, \Closure $read): array
    {
        $known = true;
        $listing = System::requestSession($requestKey, function () use ($what, $connection, $read, &$known) {
            $version = static::version();
            $storeKey = isset($version) ? static::storeKey($version, $what, $connection) : null;
            if (isset($storeKey)) {
                try {
                    $kept = System::keptStore()->get($storeKey);
                    if (is_array($kept)) {
                        return array_values(array_map('strval', $kept));
                    }
                } catch (\Throwable $e) {
                    // no store: read from the schema
                }
            }

            $found = $read();
            $known = is_array($found);
            $listing = array_values(array_map('strval', $found ?? []));

            if ($known && isset($storeKey)) {
                try {
                    System::keptStore()->put($storeKey, $listing, Define::CACHE_CLEAR_MINUTE);
                } catch (\Throwable $e) {
                    // read again next time
                }
            }
            return $listing;
        });
        if (!$known) {
            System::clearRequestSession($requestKey);
        }
        return is_array($listing) ? $listing : [];
    }

    /**
     * The version of the schema, read once a request. Null before the install (no table systems):
     * nothing is kept then.
     */
    public static function version(): ?string
    {
        $version = System::requestSession(static::REQUEST_VERSION, function () {
            try {
                $value = DB::table((new System())->getTable())
                    ->where('system_name', Define::SYSTEM_KEY_SCHEMA_VERSION)->value('system_value');
            } catch (\Throwable $e) {
                return false;
            }
            return strval($value ?? '0');
        });
        return is_string($version) ? $version : null;
    }

    /**
     * The schema changed: a new version for every server of the site, and what this request knows
     * of the columns and the tables is forgotten.
     */
    public static function changed(): void
    {
        System::clearRequestSessionPrefix(sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, ''));
        System::clearRequestSessionPrefix(Define::SYSTEM_KEY_SESSION_ALL_DATABASE_TABLE_NAMES);
        System::clearRequestSession(static::REQUEST_VERSION);
        AccountSuspensions::forgetColumns();

        if (static::$changing) {
            return;
        }
        static::$changing = true;
        try {
            // after the statement: on MySQL / MariaDB it has committed (and with it any transaction
            // open before); on SQL Server it is in the transaction, as this change of the version
            DB::table((new System())->getTable())->updateOrInsert(
                ['system_name' => Define::SYSTEM_KEY_SCHEMA_VERSION],
                ['system_value' => dechex(time()) . bin2hex(random_bytes(4))]
            );
        } catch (\Throwable $e) {
            // no table systems yet (the install, the first migrations): nothing is kept before it
        } finally {
            static::$changing = false;
        }
    }

    /**
     * Read the columns of a table again: the database said that one of the kept list is not there (it was dropped by
     * another process, or outside Exment). What this request and the store have of this table is forgotten; the other
     * servers are not told, as nothing was changed here.
     *
     * @return bool whether the list is another one now
     */
    public static function readAgain(string $table): bool
    {
        $before = static::listing($table);
        $version = static::version();
        foreach (['' => 'columns:', 'collations:' => 'collations:', 'index_leads:' => 'index_leads:', 'generated_typed:' => 'generated_typed:'] as $request => $what) {
            System::clearRequestSession(sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, $request . $table));
            if ($version !== null) {
                try {
                    System::keptStore()->forget(static::storeKey($version, $what . $table, null));
                } catch (\Throwable $e) {
                    // no store: read from the schema
                }
            }
        }
        return static::listing($table) !== $before;
    }

    /**
     * Columns this request knows to be there from somewhere else (the state of the storage, read under its lock): added to
     * what it has listed. In a transaction begun before they were made, the database may still list the old ones.
     *
     * @param array<int, string> $columns
     */
    public static function areThere(string $table, array $columns): void
    {
        $listing = static::listing($table);
        $missing = array_diff($columns, $listing);
        if (count($missing) > 0) {
            $key = sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, $table);
            System::clearRequestSession($key);
            System::requestSession($key, fn () => array_merge($listing, array_values($missing)));
        }
    }

    /**
     * Whether a statement changes the schema (create, alter, drop or rename of a table, a column,
     * an index or a view).
     */
    public static function changesSchema(string $sql): bool
    {
        return preg_match('/^\s*(create|alter|drop|rename|exec\s+sp_rename|sp_rename)\b/i', $sql) === 1;
    }

    private static function storeKey(string $version, string $what, ?string $connection): string
    {
        try {
            $database = strval(DB::connection($connection)->getDatabaseName());
        } catch (\Throwable $e) {
            $database = '';
        }
        // under the prefix of the cache of Exment: removed with it (System::dropKept()). With the cache
        // of Exment, under its generation too (read for the request already): clearing the cache
        // reads the listings again as well
        $generation = boolval(config('exment.use_cache', false)) ? System::cacheGeneration() . ':' : '';
        return System::STORE_KEY_PREFIX . 'schema:' . $generation . $version . ':' . md5(strval($connection) . '|' . $database) . ':' . $what;
    }
}
