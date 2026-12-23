<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * Whether a NEW table created in typed columns keeps no JSON copy of its single-valued columns from the start
 * (physical only: PhysicalTableInitializer publishes it as CLEANED, not PHYSICAL_READ). It is empty, so there is no
 * copy to take out.
 *
 *  - config exment.storage_physical_only (EXMENT_STORAGE_PHYSICAL_ONLY, on by default in 8.0); off: the table keeps
 *    the copy (PHYSICAL_READ) as before;
 *  - MySQL / MariaDB only (StorageDefaults::driverSupported): on another database the table keeps the copy;
 *  - the tables a plugin creates: only when its config.json says "storage_physical_only_ready": true
 *    (PhysicalOnlyPlugins::READY_KEY), besides "storage_column_ready" that makes them typed at all;
 *  - an existing table never changes here (the copy of a table that has one is taken out by exment:storage-clean).
 *
 * The tests can make every table they create physical only (forcedForTests: EXMENT_TEST_FORCE_PHYSICAL_ONLY=1), to
 * find the code that still reads the JSON copy.
 */
final class PhysicalOnlyDefault
{
    /** The setting of the site (and the database): a new table in typed columns keeps no copy. */
    public static function enabled(): bool
    {
        if (self::forcedForTests()) {
            return !self::keepsCopyForTests();
        }
        $value = config('exment.storage_physical_only', true);
        $on = is_bool($value) ? $value : (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? boolval($value));
        return $on && StorageDefaults::driverSupported();
    }

    /**
     * Whether the tables of a plugin are made physical only: the site does, and the config.json of the plugin (or the
     * options the installer kept of it) says "storage_physical_only_ready": true.
     *
     * @param array<string, mixed> $config
     */
    public static function forPluginConfig(array $config): bool
    {
        if (self::forcedForTests()) {
            return !self::keepsCopyForTests();
        }
        return self::enabled() && PhysicalOnlyPlugins::isReady($config);
    }

    /**
     * Whether the tables created now are made physical only, as the code that creates them is: a class of a plugin on
     * the stack (NewTableStorage::callingPluginNamespace) follows the config.json of that plugin (not installed: no),
     * anything else the site.
     */
    public static function forCaller(): bool
    {
        if (self::forcedForTests()) {
            return !self::keepsCopyForTests();
        }
        if (!NewTableStorage::calledFromPlugin()) {
            return self::enabled();
        }
        $plugin = PluginTableStorage::callingPlugin();
        return !is_null($plugin) && self::forPluginConfig((array)($plugin->options ?? []));
    }

    /**
     * The states of a table settled on its typed columns, with the JSON copy (PHYSICAL_READ) or without it (CLEANED):
     * the columns of such a table may be added, changed and deleted (PhysicalColumnLifecycle).
     *
     * @return array<int, string>
     */
    public static function settledStates(): array
    {
        return [StorageState::PHYSICAL_READ, StorageState::CLEANED];
    }

    /** The table is settled on its typed columns (settledStates, storage_mode physical). */
    public static function isSettled(TableStorage $storage): bool
    {
        return $storage->mode() === StorageMode::PHYSICAL && in_array($storage->state(), self::settledStates(), true);
    }

    /**
     * Tests only (EXMENT_TEST_FORCE_PHYSICAL_ONLY=1 or all, APP_ENV testing or local, MySQL / MariaDB): every custom
     * table the tests create is made physical only (the system tables with "all" only: forcedForSystemTables).
     */
    public static function forcedForTests(): bool
    {
        $value = config('exment.test_force_physical_only', false);
        $on = is_bool($value) ? $value : (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? boolval($value));
        if (!$on) {
            return false;
        }
        try {
            // the driver from the config, not the connection: this is read while the providers boot, before the
            // connection of Exment is made
            $driver = StorageDefaults::$driverForTest ?? config('database.connections.' . strval(config('database.default')) . '.driver');
            return app()->environment('testing', 'local') && in_array($driver, ['mysql', 'mariadb'], true);
        } catch (\Throwable $ex) {
            return false;
        }
    }

    /**
     * Tests only: EXMENT_TEST_FORCE_PHYSICAL_ONLY=all makes the system tables (users, organizations, mails, ...)
     * physical only as well; 1 the other tables only.
     */
    public static function forcedForSystemTables(): bool
    {
        return self::forcedForTests() && strtolower(trim(strval(config('exment.test_force_physical_only')))) === 'all';
    }

    /**
     * Tests only: EXMENT_TEST_FORCE_PHYSICAL_ONLY=copy makes the same tables in typed columns WITH the JSON copy
     * (PHYSICAL_READ), the form a table converted from JSON has until its copy is taken out.
     */
    public static function keepsCopyForTests(): bool
    {
        return self::forcedForTests() && strtolower(trim(strval(config('exment.test_force_physical_only')))) === 'copy';
    }

    /** Whether EXMENT_STORAGE_PHYSICAL_ONLY is set in the environment (not the default of the config). */
    public static function envSet(): bool
    {
        $name = 'EXMENT_STORAGE_PHYSICAL_ONLY';
        return array_key_exists($name, $_ENV) || array_key_exists($name, $_SERVER) || getenv($name) !== false;
    }

    /**
     * The tests (the test bootstrap, exment:inittest): the tables they create in typed columns keep the JSON copy, as
     * the tests were written for, unless EXMENT_STORAGE_PHYSICAL_ONLY is set or EXMENT_TEST_FORCE_PHYSICAL_ONLY forces
     * physical only. The tests of physical only turn it on themselves.
     */
    public static function keepCopyInTests(): void
    {
        if (!self::envSet() && !self::forcedForTests()) {
            config(['exment.storage_physical_only' => false]);
        }
    }

    /** @var bool a forced initialization runs (the value table it creates must not start another one) */
    private static $forcing = false;

    /**
     * Tests only (forcedForTests): the value table of a custom table was just created (CustomTable::createTable); the
     * table is made physical only at once, before any row is written. A table that cannot be (a blocker, a failure)
     * stays JSON and is told on the standard error ("PHYSONLY-SKIP"), so the run lists it.
     */
    public static function forceNewValueTable(CustomTable $table): void
    {
        if (self::$deferForce) {
            return;
        }
        self::forceTable($table);
    }

    /**
     * @var bool tests only: the value tables created now are not made physical only at once; the caller makes the
     *           table so with forceTable() once its columns exist (the test data: a wide table over the limits of the
     *           database then stays JSON, as a new table over them does, instead of failing on a column)
     */
    public static $deferForce = false;

    /**
     * Tests only (forcedForTests): make a table that is still JSON and empty physical only now. A table that cannot be
     * (a blocker: over a limit of the database, a column type without a typed column; a failure) stays JSON and is
     * told on the standard error ("PHYSONLY-SKIP").
     */
    public static function forceTable(CustomTable $table): void
    {
        if (self::$forcing || !self::forcedForTests() || !TableStorage::installed()) {
            return;
        }
        if (!self::forcedForSystemTables() && ConversionEligibility::isSystemTable($table)) {
            return;
        }
        self::$forcing = true;
        try {
            // the DDL of the value table committed the transaction of the test (MySQL / MariaDB commit on DDL): the
            // connection is told so, or the savepoints of the initialization would not exist
            $connection = DB::connection();
            if ($connection->transactionLevel() > 0) {
                $pdo = $connection->getPdo();
                if (!$pdo->inTransaction()) {
                    $connection->setPdo($pdo);
                }
            }
            if (!TableStorage::fresh($table)->isJson() || DB::table(getDBTableName($table))->exists()) {
                return;
            }
            $initializer = app(PhysicalTableInitializer::class);
            $blockers = $initializer->blockers($table, true);
            if (!empty($blockers)) {
                self::tellSkipped($table, implode(',', array_unique(array_map(function ($b) {
                    return strval($b['code'] ?? '');
                }, $blockers))));
                return;
            }
            $initializer->initialize($table, null, true, !self::keepsCopyForTests());
        } catch (\Throwable $ex) {
            self::tellSkipped($table, get_class($ex) . ': ' . $ex->getMessage());
            try {
                if (TableStorage::fresh($table)->state() === StorageState::INITIALIZING) {
                    app(PhysicalTableInitializer::class)->cancel($table);
                }
            } catch (\Throwable $ignored) {
                // the table stays as it is; the line above tells it
            }
        } finally {
            self::$forcing = false;
        }
    }

    private static function tellSkipped(CustomTable $table, string $reason): void
    {
        $line = 'PHYSONLY-SKIP ' . strval($table->table_name) . ' stays JSON: ' . $reason;
        \Log::warning('[Exment] ' . $line);
        if (defined('STDERR')) {
            fwrite(STDERR, $line . PHP_EOL);
        }
    }
}
