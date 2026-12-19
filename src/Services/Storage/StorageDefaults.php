<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * From 8.0, a NEW site stores the tables it creates in typed (physical) columns (ISS00064, 2026-12-17): it gets,
 * once, in the database (never in .env):
 *  - the feature "storage_conversion" (Feature management) on, when the site has not decided on it;
 *  - the system setting storage_new_table_mode = column, when it has none.
 * Existing tables never change: only the tables created afterwards follow the setting (NewTableStorage).
 *
 * A site UPDATED to 8.0 keeps JSON for its new tables until a system administrator chooses otherwise: nothing is
 * written on an update (the feature stays undecided and is listed in Feature management with the other new
 * features; the system setting stays unset = json). The administrator turns the feature on and chooses
 * "column" in System settings to have typed columns.
 *
 * Nothing is written:
 *  - on a database where the typed columns are not verified (SQL Server, SQLite, ...: driverSupported());
 *  - when the server stops them (EXMENT_STORAGE_CONVERSION_ENABLED=false: a SaaS);
 *  - when it was done once (storage_defaults_applied): a system administrator who chose JSON afterwards keeps it;
 *  - on a site updated (apply(true)).
 * EXMENT_STORAGE_NEW_TABLE_MODE of .env still wins over the system setting (NewTableStorage::configuredMode).
 *
 * The notice of the dashboard (storage_new_table_notice) stays for a site that got the defaults on an update from an
 * earlier 8.0 build: it is shown until one of the system administrators closes it; it is no longer set.
 *
 * Run by the migration 2027_04_04_000001_storage_new_tables_columns (exment:install, the web installer and
 * exment:update all run it once).
 */
final class StorageDefaults
{
    public const MARKER = 'storage_defaults_applied';
    public const NOTICE = 'storage_new_table_notice';

    /** @var string|null for tests: the driver name to take instead of the connection's */
    public static $driverForTest = null;

    /**
     * @var bool exment:inittest and the test bootstrap: the install writes nothing (the test data and the tests are written
     *           for JSON tables; the tests of the typed columns choose the storage themselves)
     */
    public static $skip = false;

    /** The typed columns are verified on this database: MySQL (8, the minimum of 8.0) and MariaDB. */
    public static function driverSupported(): bool
    {
        try {
            $driver = static::$driverForTest ?? DB::connection()->getDriverName();
        } catch (\Throwable $ex) {
            return false;
        }
        return in_array($driver, ['mysql', 'mariadb'], true);
    }

    /**
     * Give a new site the defaults, once. A site updated gets nothing (it keeps JSON for new tables until chosen).
     *
     * @param bool $updated a site updated (nothing is written), not a new one
     * @return bool whether they were written now
     */
    public static function apply(bool $updated): bool
    {
        if ($updated) {
            return false;
        }
        if (!Schema::hasTable('systems')) {
            return false;
        }
        if (static::$skip) {
            return false;
        }
        System::clearCache();
        if (!is_null(System::storedValue(self::MARKER))) {
            return false;
        }
        if (ConversionSwitch::serverStopped() || !static::driverSupported()) {
            return false;
        }

        if (Features::isNew(ConversionSwitch::FEATURE)) {
            Features::save([ConversionSwitch::FEATURE => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        }
        if (is_null(System::storedValue(NewTableStorage::SETTING))) {
            System::storage_new_table_mode(NewTableStorage::MODE_COLUMN);
        }
        System::storage_defaults_applied(now()->toIso8601String());
        System::clearCache();
        return true;
    }

    /**
     * A site updated, not a new install: the migrations of an install run before the system template is read,
     * so the menu has no row yet (as 2026_11_23_000001_add_feature_management tells them apart).
     */
    public static function siteUpdated(): bool
    {
        $menuTable = config('admin.database.menu_table', 'admin_menu');
        return Schema::hasTable($menuTable) && DB::table($menuTable)->exists();
    }

    /** The notice of the dashboard is still to be shown (a site updated by an earlier 8.0 build, nobody closed it). */
    public static function noticePending(): bool
    {
        try {
            return boolval(System::storage_new_table_notice());
        } catch (\Throwable $ex) {
            return false;
        }
    }

    /** A system administrator closed the notice. */
    public static function noticeKnown(): void
    {
        if (static::noticePending()) {
            System::storage_new_table_notice(false);
            System::clearCache();
        }
    }

    /**
     * exment:inittest: the test data and the tests written for JSON tables stay on JSON tables (the tests of
     * the typed columns choose the storage themselves). Removes what apply() wrote.
     */
    public static function forgetForTests(): void
    {
        if (!Schema::hasTable('systems')) {
            return;
        }
        DB::table('systems')->whereIn('system_name', [self::MARKER, self::NOTICE, NewTableStorage::SETTING])->delete();
        System::clearCache();
        System::clearRequestSession();
        $settings = Features::settings();
        if (array_key_exists(ConversionSwitch::FEATURE, $settings)) {
            unset($settings[ConversionSwitch::FEATURE]);
            System::features($settings);
        }
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }
}
