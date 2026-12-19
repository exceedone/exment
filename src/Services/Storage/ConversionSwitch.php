<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Services\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The switches that let a site use the typed (physical) columns: converting a table, and creating a
 * table with typed columns. Both are off by default.
 *
 *  1. the server: EXMENT_STORAGE_CONVERSION_ENABLED (config exment.storage_conversion_enabled). Not set: allowed on
 *     MySQL / MariaDB (StorageDefaults::driverSupported), off on the other databases; true: allowed; false: stopped
 *     (a SaaS). While it is off, the feature below is not even listed in Feature management.
 *  2. the site: the feature "storage_conversion" in Feature management, turned on by a system
 *     administrator (a new feature is off until it is turned on).
 *
 * While either is off, ConversionAvailability is UnavailableConversion (every step forward is refused,
 * the steps back to JSON still run), and new tables are JSON whatever EXMENT_STORAGE_NEW_TABLE_MODE says.
 * The feature has no endpoints. The storage_conversion page (and its actions) is reachable only while the
 * conversion is available, or while the site has something of the conversion: a table that is not plain JSON
 * (the steps back to JSON: a restore needs every table to be JSON again) or a run, a step or a failed job in its
 * history (pageReachable()). On a site that never used it, its address answers 404 like a feature that is off.
 * Its menu item is shown only while conversion is offered.
 */
final class ConversionSwitch
{
    /** The key of the feature (Features::core()). */
    public const FEATURE = 'storage_conversion';

    /** Codes of UnavailableConversion::missing() for a switch that is off. */
    public const MISSING_SERVER = 'server_switch';
    public const MISSING_FEATURE = 'feature_switch';

    /**
     * The server switch (EXMENT_STORAGE_CONVERSION_ENABLED). Not set: allowed where the typed columns are
     * verified (MySQL / MariaDB), so that Feature management decides; set: what it says.
     */
    public static function serverEnabled(): bool
    {
        $value = static::serverSetting();
        if (is_null($value)) {
            return StorageDefaults::driverSupported();
        }
        return $value;
    }

    /** The server administrator set EXMENT_STORAGE_CONVERSION_ENABLED=false: the typed columns are stopped (a SaaS). */
    public static function serverStopped(): bool
    {
        return static::serverSetting() === false;
    }

    /** EXMENT_STORAGE_CONVERSION_ENABLED as a bool, null when it is not set. */
    public static function serverSetting(): ?bool
    {
        $value = config('exment.storage_conversion_enabled');
        if (is_null($value) || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? boolval($value);
    }

    /** The site switch (Feature management); false while the server switch is off. */
    public static function featureEnabled(): bool
    {
        if (!static::serverEnabled()) {
            return false;
        }
        try {
            return Features::enabled(static::FEATURE);
        } catch (\Throwable $ex) {
            // the settings cannot be read (no database yet, an install): off
            return false;
        }
    }

    /**
     * The switches that are off (codes for UnavailableConversion::missing()); empty when both are on.
     *
     * @return array<int, string>
     */
    public static function missing(): array
    {
        if (!static::serverEnabled()) {
            return [static::MISSING_SERVER];
        }
        if (!static::featureEnabled()) {
            return [static::MISSING_FEATURE];
        }
        return [];
    }

    /**
     * Why the typed columns cannot be used on this site, for a screen (empty while both switches are on):
     *  - the server administrator stopped them (EXMENT_STORAGE_CONVERSION_ENABLED=false, a SaaS): said so,
     *    with nothing to change by the site (a tenant cannot edit the .env);
     *  - not set, on a database other than MySQL / MariaDB: not offered on this database;
     *  - the feature is off: where a system administrator turns it on (Admin Setting > Feature management).
     */
    public static function unavailableReason(): string
    {
        $missing = static::missing();
        if (empty($missing)) {
            return '';
        }
        return static::noteOf($missing[0]);
    }

    /** The text of a code of missing() (MISSING_SERVER, MISSING_FEATURE). */
    public static function noteOf(string $code): string
    {
        if ($code === static::MISSING_SERVER) {
            return strval(exmtrans(static::serverStopped() ? 'storage_conversion.missing_server_switch' : 'storage_conversion.missing_database'));
        }
        return strval(exmtrans('storage_conversion.missing_feature_switch'));
    }

    /**
     * A message of the language file with a ":reason" (custom_table.storage_mode_unavailable,
     * tuning.advice.conversion_off), the reason filled by unavailableReason().
     */
    public static function unavailableMessage(string $key): string
    {
        return trim(strval(exmtrans($key, ['reason' => static::unavailableReason()])));
    }

    /**
     * Whether the page of the conversion (storage_conversion) and its actions may be opened: while the conversion
     * is available, or while the site has something of it (a table that is not plain JSON, a run, a step or a failed
     * job), so that the steps back to JSON and the history stay reachable after the switches are turned off.
     * False on a site that never used it while it is off (the default): its address is blocked too.
     */
    public static function pageReachable(ConversionAvailability $availability): bool
    {
        if ($availability->isAvailable()) {
            return true;
        }
        try {
            if (!empty(TableStorage::nonJsonTableIds())) {
                return true;
            }
            foreach (['custom_table_storage_transitions', 'custom_table_storage_runs'] as $name) {
                if (Schema::hasTable($name) && DB::table($name)->exists()) {
                    return true;
                }
            }
        } catch (\Throwable $ex) {
            // the database cannot be read: not reachable
        }
        return false;
    }

    /** The ConversionAvailability of this request (ExmentServiceProvider binds it). */
    public static function availability(): ConversionAvailability
    {
        // tests only: every table the tests create is physical only, whatever the switches (PhysicalOnlyDefault)
        if (PhysicalOnlyDefault::forcedForTests()) {
            return new EnabledConversion();
        }
        $missing = static::missing();
        return empty($missing) ? new EnabledConversion() : new UnavailableConversion($missing);
    }
}
