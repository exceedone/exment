<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Services\Features;

/**
 * The switches that let a site use the typed (physical) columns: converting a table, and creating a
 * table with typed columns. Both are off by default.
 *
 *  1. the server: EXMENT_STORAGE_CONVERSION_ENABLED=true (config exment.storage_conversion_enabled).
 *     While it is off, the feature below is not even listed in Feature management.
 *  2. the site: the feature "storage_conversion" in Feature management, turned on by a system
 *     administrator (a new feature is off until it is turned on).
 *
 * While either is off, ConversionAvailability is UnavailableConversion (every step forward is refused,
 * the steps back to JSON still run), and new tables are JSON whatever EXMENT_STORAGE_NEW_TABLE_MODE says.
 * The feature has no endpoints: the storage_conversion page stays reachable for the steps back to JSON
 * (a restore needs every table to be JSON again); its menu item is shown only while conversion is offered.
 */
final class ConversionSwitch
{
    /** The key of the feature (Features::core()). */
    public const FEATURE = 'storage_conversion';

    /** Codes of UnavailableConversion::missing() for a switch that is off. */
    public const MISSING_SERVER = 'server_switch';
    public const MISSING_FEATURE = 'feature_switch';

    /** The server switch (EXMENT_STORAGE_CONVERSION_ENABLED). */
    public static function serverEnabled(): bool
    {
        return boolval(config('exment.storage_conversion_enabled', false));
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

    /** The ConversionAvailability of this request (ExmentServiceProvider binds it). */
    public static function availability(): ConversionAvailability
    {
        $missing = static::missing();
        return empty($missing) ? new EnabledConversion() : new UnavailableConversion($missing);
    }
}
