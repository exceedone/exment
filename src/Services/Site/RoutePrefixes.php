<?php

namespace Exceedone\Exment\Services\Site;

use Illuminate\Support\Facades\Route;

/**
 * The three layers of the screens and the prefix of their URLs (ISS03105):
 *
 * - public: the pages before the login (public forms, shared files, ...).
 *   EXMENT_PUBLIC_ROUTE_PREFIX, empty (none) when not set.
 * - app: the screens after the login (the dashboard, the data, ...).
 *   ADMIN_ROUTE_PREFIX as before (config('admin.route.prefix')).
 * - manage: the settings of the site. EXMENT_MANAGE_ROUTE_PREFIX; when it is not
 *   set, it is computed from the app prefix so that an updated site keeps its
 *   rule without writing .env: "admin" -> "admin/manage", none -> "manage",
 *   any other X -> "X/manage".
 *
 * Only the values are decided here: no route uses the public and the manage
 * prefixes yet. The checks (validate()) are the same for the setup page, the
 * update and the tests.
 */
class RoutePrefixes
{
    public const PUBLIC = 'public';
    public const APP = 'app';
    public const MANAGE = 'manage';

    /** The segment added to the app prefix when the manage prefix is not set. */
    public const MANAGE_SEGMENT = 'manage';

    /** The errors of validate(). */
    public const ERROR_FORMAT = 'format';
    public const ERROR_RESERVED = 'reserved';
    public const ERROR_SAME = 'same';
    public const ERROR_NESTED = 'nested';
    public const ERROR_USED = 'used';

    /**
     * Words a prefix may not start with: the paths outside the layers, which stay where
     * they are whatever the prefixes are.
     */
    public const RESERVED = [
        'api', 'oauth', 'webapi', 'publicform', 'publicformapi', 'forms', 'share', 'receive',
        'dav', 'install', 'initialize', 'favicon', 'theme-assets', 'files', 'tmpfiles', 'tmpimages',
        'line', 'backup', 'sanctum', '_ignition', 'storage', 'vendor', 'build',
    ];

    /**
     * The prefix of the public pages ("" for none).
     */
    public static function publicPrefix(): string
    {
        return static::clean(config('exment.public_route_prefix'));
    }

    /**
     * The prefix of the screens after the login ("" for none), as before.
     */
    public static function appPrefix(): string
    {
        return static::clean(config('admin.route.prefix'));
    }

    /**
     * The prefix of the settings (never empty).
     */
    public static function managePrefix(): string
    {
        $manage = static::clean(config('exment.manage_route_prefix'));
        if ($manage !== '') {
            return $manage;
        }
        return static::computedManagePrefix(static::appPrefix());
    }

    /**
     * The manage prefix of a site that has not set it: under the app prefix.
     */
    public static function computedManagePrefix(string $appPrefix): string
    {
        $appPrefix = static::clean($appPrefix);
        return $appPrefix === '' ? static::MANAGE_SEGMENT : $appPrefix . '/' . static::MANAGE_SEGMENT;
    }

    /**
     * The three prefixes of this site.
     *
     * @return array{public: string, app: string, manage: string}
     */
    public static function all(): array
    {
        return [
            'public' => static::publicPrefix(),
            'app' => static::appPrefix(),
            'manage' => static::managePrefix(),
        ];
    }

    /**
     * A typed prefix as it goes to .env: spaces and slashes at both ends taken off; "" for
     * none. Null when it is not 1 to $maxSegments segments of letters, digits, "-" and "_".
     */
    public static function normalize(?string $value, int $maxSegments = 1): ?string
    {
        $value = static::clean($value);
        if ($value === '') {
            return '';
        }
        $segments = explode('/', $value);
        if (count($segments) > max(1, $maxSegments)) {
            return null;
        }
        foreach ($segments as $segment) {
            if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $segment) !== 1) {
                return null;
            }
        }
        return $value;
    }

    /**
     * The checks of the three prefixes. Rules:
     *
     * - public and app: one segment or none; manage: one or two segments, not none. The new
     *   keys (public, manage) are small letters, digits, "-" and "_"; the app prefix keeps the
     *   rule it had (capital letters too).
     * - no prefix starts with a word of RESERVED.
     * - no two are the same, but public and app may be (the top page tells them apart).
     * - a manage prefix of two segments is inside the app prefix ("admin/manage").
     * - a segment that is right after the app prefix ("" when it has none) is not one that
     *   the screens of the app use (data, table, ...).
     *
     * @param array<string, string|null> $prefixes public, app, manage (manage null: computed)
     * @return array<string, string> the layer => the error (ERROR_*); empty when all is right
     */
    public static function validate(array $prefixes): array
    {
        $errors = [];
        $public = static::normalize($prefixes[static::PUBLIC] ?? '', 1);
        $app = static::normalize($prefixes[static::APP] ?? '', 1);
        $manageValue = $prefixes[static::MANAGE] ?? null;
        // not set: computed from the app prefix (then it follows the rule of the app prefix)
        $manageGiven = static::clean($manageValue) !== '';
        $manage = $manageGiven ? static::normalize($manageValue, 2) : static::computedManagePrefix($app ?? '');

        if (!isset($public) || preg_match('/[A-Z]/', $public) === 1) {
            $errors[static::PUBLIC] = static::ERROR_FORMAT;
        }
        if (!isset($app)) {
            $errors[static::APP] = static::ERROR_FORMAT;
        }
        if (!isset($manage) || $manage === '' || ($manageGiven && preg_match('/[A-Z]/', $manage) === 1)) {
            $errors[static::MANAGE] = static::ERROR_FORMAT;
        }
        if (count($errors) > 0) {
            return $errors;
        }

        $values = [static::PUBLIC => strval($public), static::APP => strval($app), static::MANAGE => strval($manage)];
        foreach ($values as $layer => $value) {
            if ($value !== '' && in_array(strtolower(static::firstSegment($value)), static::RESERVED, true)) {
                $errors[$layer] = static::ERROR_RESERVED;
            }
        }

        $lower = array_map(function (string $value): string {
            return strtolower($value);
        }, $values);
        if ($lower[static::MANAGE] === $lower[static::APP] || $lower[static::MANAGE] === $lower[static::PUBLIC]) {
            $errors[static::MANAGE] ??= static::ERROR_SAME;
        }

        $manageSegments = explode('/', $lower[static::MANAGE]);
        if (count($manageSegments) === 2 && $manageSegments[0] !== $lower[static::APP]) {
            $errors[static::MANAGE] ??= static::ERROR_NESTED;
        }

        // the segments right after the app prefix that are not free for another layer
        $used = static::appSegments();
        if (count($manageSegments) === 2 && in_array($manageSegments[1], $used, true)) {
            $errors[static::MANAGE] ??= static::ERROR_USED;
        }
        if ($lower[static::APP] === '') {
            if (count($manageSegments) === 1 && in_array($manageSegments[0], $used, true)) {
                $errors[static::MANAGE] ??= static::ERROR_USED;
            }
            if ($lower[static::PUBLIC] !== '' && in_array($lower[static::PUBLIC], $used, true)) {
                $errors[static::PUBLIC] ??= static::ERROR_USED;
            }
        }
        return $errors;
    }

    /**
     * The first segments the screens use after the app prefix (the lists of AreaMap, which a
     * test keeps complete), in small letters.
     *
     * @return string[]
     */
    public static function appSegments(): array
    {
        $segments = array_merge(AreaMap::ADMIN_PATHS, AreaMap::SITE_PATHS, AreaMap::NONE_PATHS, AreaMap::PUBLIC_PATHS, array_keys(AreaMap::SUB_PATHS));
        $segments = array_map(function ($path) {
            return strtolower(static::firstSegment(strval($path)));
        }, $segments);
        return array_values(array_unique(array_filter($segments, function ($segment) {
            return $segment !== '' && !str_starts_with($segment, '{');
        })));
    }

    /**
     * The first segments of the routes registered now (parameters left out), in small letters.
     * With $under, of the routes under that prefix, the prefix taken off.
     *
     * @return string[]
     */
    public static function routeSegments(?string $under = null): array
    {
        $under = static::clean($under);
        $segments = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = trim($route->uri(), '/');
            if ($under !== '') {
                if ($uri === $under || !str_starts_with($uri, $under . '/')) {
                    continue;
                }
                $uri = substr($uri, strlen($under) + 1);
            }
            $segment = strtolower(static::firstSegment($uri));
            if ($segment !== '' && !str_starts_with($segment, '{')) {
                $segments[$segment] = true;
            }
        }
        $segments = array_keys($segments);
        sort($segments);
        return $segments;
    }

    /**
     * The words a public page may not be named (its first segment): RESERVED, the first
     * segments of the routes, and those after the app prefix.
     *
     * @return string[]
     */
    public static function reservedWords(): array
    {
        $words = array_merge(static::RESERVED, static::routeSegments(), static::appSegments());
        $app = static::appPrefix();
        if ($app !== '') {
            $words = array_merge($words, static::routeSegments($app));
        }
        $words = array_values(array_unique(array_map('strtolower', $words)));
        sort($words);
        return $words;
    }

    /**
     * Whether a word may not be the name of a public page.
     */
    public static function isReserved(string $word): bool
    {
        return in_array(strtolower(static::firstSegment(static::clean($word))), static::reservedWords(), true);
    }

    /**
     * The first segment of a path.
     */
    public static function firstSegment(string $path): string
    {
        $path = trim($path, '/');
        $position = strpos($path, '/');
        return $position === false ? $path : substr($path, 0, $position);
    }

    protected static function clean(mixed $value): string
    {
        return trim(trim(strval($value)), '/');
    }
}
