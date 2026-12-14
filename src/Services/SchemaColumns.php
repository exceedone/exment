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
     * @return array<int, string>
     */
    public static function listing(string $table): array
    {
        $key = sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, $table);
        $columns = System::requestSession($key, function () use ($table) {
            $version = static::version();
            $storeKey = isset($version) ? static::storeKey($version, $table) : null;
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

            $columns = array_values(array_map('strval', DB::connection()->getSchemaBuilder()->getColumnListing($table)));

            if (isset($storeKey)) {
                try {
                    System::keptStore()->put($storeKey, $columns, Define::CACHE_CLEAR_MINUTE);
                } catch (\Throwable $e) {
                    // read again next time
                }
            }
            return $columns;
        });
        return is_array($columns) ? $columns : [];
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
        System::clearRequestSession(Define::SYSTEM_KEY_SESSION_ALL_DATABASE_TABLE_NAMES);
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
     * Whether a statement changes the schema (create, alter, drop or rename of a table, a column,
     * an index or a view).
     */
    public static function changesSchema(string $sql): bool
    {
        return preg_match('/^\s*(create|alter|drop|rename|exec\s+sp_rename|sp_rename)\b/i', $sql) === 1;
    }

    private static function storeKey(string $version, string $table): string
    {
        try {
            $database = strval(DB::connection()->getDatabaseName());
        } catch (\Throwable $e) {
            $database = '';
        }
        // under the prefix of the cache of Exment: removed with it (System::dropKept()). With the cache
        // of Exment, under its generation too (read for the request already): clearing the cache
        // reads the listings again as well
        $generation = boolval(config('exment.use_cache', false)) ? System::cacheGeneration() . ':' : '';
        return System::STORE_KEY_PREFIX . 'schema:' . $generation . $version . ':' . md5($database) . ':' . $table;
    }
}
