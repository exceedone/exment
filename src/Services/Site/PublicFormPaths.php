<?php

namespace Exceedone\Exment\Services\Site;

use Exceedone\Exment\Services\Features;

/**
 * Where the public forms are (ISS03105, the public layer ①):
 *
 * - the old place: "/publicform/{key}" (EXMENT_PUBLICFORM_ROUTE_PREFIX). It always answers, as
 *   before: the links sent by mail and the forms put in other web sites (embed.js, POST) keep
 *   working.
 * - the new place: under the public prefix, "/<public>/forms/{key}" ("/forms/{key}" when the
 *   public prefix is empty). A site that set EXMENT_PUBLICFORM_ROUTE_PREFIX keeps its word:
 *   "/<public>/<its word>/{key}". It answers only while the feature "public_site" is used
 *   (else "not found"); then the URLs shown on the screens are the new ones.
 *
 * When both are the same path (no public prefix and a word of its own), there is one place only.
 * The routes of both are always registered (the routes may be cached); the feature is asked when
 * a request comes (FeatureGuard with the key of the feature).
 */
class PublicFormPaths
{
    /** The word of the public forms under the public prefix. */
    public const SEGMENT = 'forms';

    /** The word of the old place (the default of EXMENT_PUBLICFORM_ROUTE_PREFIX). */
    public const LEGACY_SEGMENT = 'publicform';

    /**
     * The old place: "publicform" (EXMENT_PUBLICFORM_ROUTE_PREFIX).
     */
    public static function legacyBase(): string
    {
        return static::clean(config('exment.publicform_route_prefix', static::LEGACY_SEGMENT));
    }

    /**
     * The new place: "<public>/forms", or "<public>/<the word of EXMENT_PUBLICFORM_ROUTE_PREFIX>"
     * when the site set its own word.
     */
    public static function publicBase(): string
    {
        $legacy = static::legacyBase();
        $segment = ($legacy === '' || $legacy === static::LEGACY_SEGMENT) ? static::SEGMENT : $legacy;
        return static::clean(url_join(RoutePrefixes::publicPrefix(), $segment));
    }

    /**
     * Whether the new place is another path than the old one (then it has its own routes).
     */
    public static function hasPublicBase(): bool
    {
        return static::publicBase() !== static::legacyBase();
    }

    /**
     * Whether the new place is used (the feature "public_site" is on).
     */
    public static function publicBaseUsed(): bool
    {
        if (!static::hasPublicBase()) {
            return false;
        }
        try {
            return Features::enabled(Features::PUBLIC_SITE);
        } catch (\Throwable $e) {
            // before the install (no table yet)
            return false;
        }
    }

    /**
     * The places a public form answers at (the new one first, being the longer when nested).
     *
     * @return string[]
     */
    public static function bases(): array
    {
        $bases = [static::legacyBase()];
        if (static::hasPublicBase()) {
            array_unshift($bases, static::publicBase());
        }
        return $bases;
    }

    /**
     * The place of the forms for the URLs: the place of the request now when it is one of
     * them (the links and the cookie of one visit stay on one address), else the new place
     * while it is used, else the old one.
     */
    public static function base(): string
    {
        $current = static::baseOfPath(static::requestPath());
        if ($current !== null) {
            return $current;
        }
        return static::publicBaseUsed() ? static::publicBase() : static::legacyBase();
    }

    /**
     * The place a path is under ("publicform" or "<public>/forms"), or null.
     */
    public static function baseOfPath(?string $path): ?string
    {
        $path = static::clean($path);
        if ($path === '') {
            return null;
        }
        foreach (static::bases() as $base) {
            // as the routes: the case of the letters counts
            if ($base !== '' && str_starts_with($path, $base . '/')) {
                return $base;
            }
        }
        return null;
    }

    /**
     * Whether a path is a page of a public form ("publicform/{key}/...").
     */
    public static function isFormPath(?string $path): bool
    {
        return static::baseOfPath($path) !== null;
    }

    /**
     * The key of the form of a path ("publicform/{key}/confirm" → "{key}"), or null.
     */
    public static function keyOfPath(?string $path): ?string
    {
        $path = static::clean($path);
        $base = static::baseOfPath($path);
        if ($base === null) {
            return null;
        }
        $rest = substr($path, strlen($base) + 1);
        $key = RoutePrefixes::firstSegment($rest);
        return $key === '' ? null : $key;
    }

    /**
     * The path of the request now ("" out of a request).
     */
    protected static function requestPath(): string
    {
        try {
            if (!app()->bound('request')) {
                return '';
            }
            return request()->decodedPath();
        } catch (\Throwable $e) {
            return '';
        }
    }

    protected static function clean(mixed $value): string
    {
        return trim(trim(strval($value)), '/');
    }
}
