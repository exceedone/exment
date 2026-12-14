<?php

namespace Exceedone\Exment\Services\Meili;

/**
 * The versions of Meilisearch that Exment works with (ISS03137 stage 0).
 *
 * - MIN: the full-text search works (older: exment:meili-setup stops).
 * - RECOMMENDED: the AI (hybrid) search of Meilisearch is stable from 1.13; the search by
 *   meaning of Exment 8.1 needs it. Older works for the full-text search, with a warning.
 * - INSTALLED: what the install scripts (resources/meilisearch) and docker-exment install.
 *
 * Upgrading Meilisearch: a database of Meilisearch older than 1.12 cannot be upgraded in place
 * (--experimental-dumpless-upgrade / --upgrade-db need 1.12 or later). The index of Exment is made
 * from the data of Exment, so the simplest way is a new, empty data folder for the new version and
 * "php artisan exment:meili-setup" (or "php artisan exment:meili-index --fresh"), which builds it again.
 */
class MeiliVersion
{
    public const MIN = '1.10.0';

    public const RECOMMENDED = '1.13.0';

    public const INSTALLED = '1.60.1';

    /** The version is not known (Meilisearch did not say). */
    public const UNKNOWN = 'unknown';

    /** Older than MIN: Exment does not work with it. */
    public const TOO_OLD = 'too_old';

    /** MIN or later, older than RECOMMENDED: the full-text search works, the search by meaning does not. */
    public const OLD = 'old';

    public const OK = 'ok';

    public static function state(?string $version): string
    {
        $version = static::normalize($version);
        if ($version === '') {
            return static::UNKNOWN;
        }
        if (version_compare($version, static::MIN, '<')) {
            return static::TOO_OLD;
        }
        if (version_compare($version, static::RECOMMENDED, '<')) {
            return static::OLD;
        }
        return static::OK;
    }

    /**
     * What to tell about the version ('' when nothing): in English, for the commands.
     */
    public static function message(?string $version): string
    {
        $shown = static::normalize($version);
        switch (static::state($version)) {
            case static::TOO_OLD:
                return "Meilisearch {$shown} is too old: use " . static::MIN . ' or later (' . static::INSTALLED . ' is recommended).';
            case static::OLD:
                return "Meilisearch {$shown} works for the full-text search, but the search by meaning (Exment 8.1) needs "
                    . static::RECOMMENDED . ' or later: upgrade it to ' . static::INSTALLED . '. A database of Meilisearch older than 1.12 cannot be upgraded in place:'
                    . ' start the new version with a new, empty data folder, then run "php artisan exment:meili-index --fresh" to build the index again.';
            default:
                return '';
        }
    }

    /** "v1.60.1", " 1.60.1 " -> "1.60.1"; "" when it is not a version. */
    protected static function normalize(?string $version): string
    {
        $version = ltrim(trim(strval($version)), 'vV');
        return preg_match('/^\d+\.\d+(\.\d+)?/', $version, $match) === 1 ? $match[0] : '';
    }
}
