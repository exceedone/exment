<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Model\ApiClient;
use Exceedone\Exment\Model\ApiRateRaise;
use Exceedone\Exment\Model\UserApiKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Temporary raises of the API rate limit (ISS00442). A system administrator lets a user or
 * an API client make more requests per minute (than config exment.api_max_rate_limit) until
 * a time, for an import or a move of data, without a change on the server.
 *
 * - The "api" rate limiter (RouteServiceProvider) asks perMinute(). The raises in use are
 *   kept in the cache: the database is read only when they change or the cache runs out.
 * - A raise past its time is not used; it stays in the list.
 * - A SaaS sets a ceiling (EXMENT_API_MAX_RATE_LIMIT_CEILING): no raise may be over it.
 * - The feature api_rate_raise (off until it is turned on), the system administrators only.
 */
class ApiRateRaises
{
    public const FEATURE = 'api_rate_raise';

    /** How long the raises in use stay in the cache (a change clears it at once). */
    public const CACHE_SECONDS = 300;

    public const CACHE_KEY = 'exment_api_rate_raises:';

    /**
     * The raises in use this request: [type => [id => [per_minute, expires_at (timestamp)]]]
     *
     * @var array<string, array<string, array{0: int, 1: int}>>|null
     */
    protected static ?array $memo = null;

    public static function used(): bool
    {
        return Features::enabled(static::FEATURE);
    }

    /** The rate limit of the site when nothing is set (requests per minute). */
    public const DEFAULT_RATE_LIMIT = 60;

    /**
     * The rate limit of the site (requests per minute): EXMENT_API_MAX_RATE_LIMIT of .env when
     * set (as before), else the system setting "API rate limit" when the page may change it
     * (capped by the ceiling of a SaaS), else 60.
     */
    public static function base(): int
    {
        $env = static::envValue();
        if (!is_null($env)) {
            return max(1, $env);
        }
        if (static::settingEnabled()) {
            $value = intval(\Exceedone\Exment\Model\System::api_max_rate_limit());
            if ($value > 0) {
                $ceiling = static::ceiling();
                return max(1, is_null($ceiling) ? $value : min($value, $ceiling));
            }
        }
        return static::DEFAULT_RATE_LIMIT;
    }

    /** EXMENT_API_MAX_RATE_LIMIT of .env (config exment.api_max_rate_limit); null when it is not set. */
    public static function envValue(): ?int
    {
        $value = config('exment.api_max_rate_limit');
        if (is_null($value) || $value === '' || intval($value) <= 0) {
            return null;
        }
        return intval($value);
    }

    /** Whether system administrators may change the rate limit on the page of the system settings. */
    public static function settingEnabled(): bool
    {
        return boolval(config('exment.api_max_rate_limit_setting', true));
    }

    /** The most requests per minute a raise may give; null: no ceiling (on premises). */
    public static function ceiling(): ?int
    {
        $value = config('exment.api_max_rate_limit_ceiling');
        if (is_null($value) || $value === '' || intval($value) <= 0) {
            return null;
        }
        return intval($value);
    }

    /**
     * The requests (points) per minute of the whole site, all its users and keys together
     * (ISS00441): the system setting "API rate limit of the whole site", never over the ceiling
     * of a SaaS; the ceiling itself when the setting is empty. Null: no limit of the whole site
     * (on premises without a setting: as before, only the limit of each user). A raise does not
     * go over it either.
     *
     * @phpstan-impure
     */
    public static function siteLimit(): ?int
    {
        $ceiling = static::siteCeiling();
        $value = static::settingEnabled() ? intval(\Exceedone\Exment\Model\System::api_site_rate_limit()) : 0;
        if ($value <= 0) {
            return $ceiling;
        }
        return is_null($ceiling) ? $value : min($value, $ceiling);
    }

    /**
     * The most requests per minute of a whole site a SaaS allows its tenants: set by the SaaS
     * (config exment.api_site_rate_limit_ceiling, from the settings of the SaaS); null: none.
     *
     * @phpstan-impure
     */
    public static function siteCeiling(): ?int
    {
        $value = config('exment.api_site_rate_limit_ceiling');
        if (is_null($value) || $value === '' || intval($value) <= 0) {
            return null;
        }
        return intval($value);
    }

    /** The hours the calls are kept (the page shows 24 hours and 14 days). */
    public const CALLS_KEPT_HOURS = 15 * 24;

    /**
     * A call of the API counted for its hour (ISS00441): only while the raises are used (their
     * page shows them); nothing of the call is kept.
     */
    public static function countCall(?\Carbon\Carbon $now = null): void
    {
        try {
            if (!static::used()) {
                return;
            }
            $key = static::callsKey(($now ?? \Carbon\Carbon::now())->format('YmdH'));
            \Cache::add($key, 0, static::CALLS_KEPT_HOURS * 3600);
            \Cache::increment($key);
        } catch (\Throwable $e) {
            // only a count: the call goes on
        }
    }

    /**
     * The calls of each of the last hours, the oldest first: ['Y-m-d H:00' => count].
     *
     * @return array<string, int>
     */
    public static function callsByHour(int $hours = 24, ?\Carbon\Carbon $now = null): array
    {
        $now = ($now ?? \Carbon\Carbon::now())->copy()->startOfHour();
        $out = [];
        for ($i = $hours - 1; $i >= 0; $i--) {
            $at = $now->copy()->subHours($i);
            $out[$at->format('Y-m-d H:00')] = intval(\Cache::get(static::callsKey($at->format('YmdH')), 0));
        }
        return $out;
    }

    /**
     * The calls of each of the last days, the oldest first: ['Y-m-d' => count].
     *
     * @return array<string, int>
     */
    public static function callsByDay(int $days = 14, ?\Carbon\Carbon $now = null): array
    {
        $today = ($now ?? \Carbon\Carbon::now())->copy()->startOfDay();
        $out = [];
        for ($d = $days - 1; $d >= 0; $d--) {
            $day = $today->copy()->subDays($d);
            $sum = 0;
            for ($h = 0; $h < 24; $h++) {
                $sum += intval(\Cache::get(static::callsKey($day->copy()->addHours($h)->format('YmdH')), 0));
            }
            $out[$day->format('Y-m-d')] = $sum;
        }
        return $out;
    }

    protected static function callsKey(string $hour): string
    {
        return 'exment_api_calls_' . \Exceedone\Exment\Services\UserApiKeys::siteHash() . '_' . $hour;
    }

    /** The requests refused today ("user": the limit of a user or a key; "site": the whole site). */
    public static function refusedToday(string $kind): int
    {
        return intval(\Cache::get(static::refusedKey($kind), 0));
    }

    /** A request refused: counted for the day (nothing of the request is kept). */
    public static function countRefused(string $kind): void
    {
        $key = static::refusedKey($kind);
        \Cache::add($key, 0, 2 * 86400);
        \Cache::increment($key);
    }

    protected static function refusedKey(string $kind): string
    {
        return 'exment_api_refused_' . \Exceedone\Exment\Services\UserApiKeys::siteHash() . '_' . (in_array($kind, ['site', 'write'], true) ? $kind : 'user') . '_' . date('Ymd');
    }

    /**
     * The fixed limits of some users or API clients (ISS00441), in place of the limit of the site,
     * lower (a client that sends too much) or higher (an integration that needs more), never over
     * the ceiling of a SaaS: [type => [id => requests per minute]]. Kept in the system settings.
     *
     * @return array<string, array<string, int>>
     * @phpstan-impure
     */
    public static function fixedLimits(): array
    {
        $value = \Exceedone\Exment\Model\System::api_rate_fixed();
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        $ceiling = static::ceiling();
        $out = [ApiRateRaise::TARGET_USER => [], ApiRateRaise::TARGET_CLIENT => []];
        foreach ((array) json_decode(strval(json_encode($value ?? [])), true) as $type => $rows) {
            if (!isset($out[$type]) || !is_array($rows)) {
                continue;
            }
            foreach ($rows as $id => $perMinute) {
                if (is_numeric($perMinute) && intval($perMinute) > 0) {
                    $out[$type][strval($id)] = is_null($ceiling) ? intval($perMinute) : min(intval($perMinute), $ceiling);
                }
            }
        }
        return $out;
    }

    /**
     * A fixed limit set (or changed): an error to show, or null when it is kept.
     *
     * @param array<string, mixed> $input target_type, target_id, per_minute
     */
    public static function setFixed(array $input, ?int $byUserId): ?string
    {
        $type = strval($input['target_type'] ?? '');
        $id = strval($input['target_id'] ?? '');
        if (!in_array($type, [ApiRateRaise::TARGET_USER, ApiRateRaise::TARGET_CLIENT], true) || $id === '' || !static::targetExists($type, $id)) {
            return strval(exmtrans('api_rate_raise.errors.target'));
        }
        $perMinute = $input['per_minute'] ?? null;
        $max = static::ceiling() ?? 100000;
        if (!is_numeric($perMinute) || intval($perMinute) != $perMinute || intval($perMinute) < 1 || intval($perMinute) > $max) {
            return strval(exmtrans('api_rate_raise.errors.fixed', ['max' => $max]));
        }
        $fixed = static::fixedLimits();
        $fixed[$type][$id] = intval($perMinute);
        \Exceedone\Exment\Model\System::api_rate_fixed($fixed);
        \Exceedone\Exment\Model\System::clearCache();
        static::forget();
        \Log::info('[ApiRateRaise] fixed limit set', ['type' => $type, 'id' => $id, 'per_minute' => intval($perMinute), 'by' => $byUserId]);
        return null;
    }

    /** A fixed limit taken away (the limit of the site again). */
    public static function removeFixed(string $type, string $id, ?int $byUserId): void
    {
        $fixed = static::fixedLimits();
        if (!isset($fixed[$type][$id])) {
            return;
        }
        unset($fixed[$type][$id]);
        \Exceedone\Exment\Model\System::api_rate_fixed($fixed);
        \Exceedone\Exment\Model\System::clearCache();
        static::forget();
        \Log::info('[ApiRateRaise] fixed limit removed', ['type' => $type, 'id' => $id, 'by' => $byUserId]);
    }

    /**
     * The writes (POST, PUT, PATCH, DELETE) per minute of each user or key (ISS00441), besides the
     * limit of all its calls; never over the ceiling of a SaaS. Null: no limit of the writes.
     *
     * @phpstan-impure
     */
    public static function writeLimit(): ?int
    {
        $value = static::settingEnabled() ? intval(\Exceedone\Exment\Model\System::api_write_rate_limit()) : 0;
        if ($value <= 0) {
            return null;
        }
        $ceiling = static::ceiling();
        return is_null($ceiling) ? $value : min($value, $ceiling);
    }

    /** Whether a request writes (its method). */
    public static function isWrite(string $method): bool
    {
        return !in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /** The longest a raise may last (hours). */
    public static function maxHours(): int
    {
        return max(1, intval(config('exment.api_rate_raise_max_hours', 24)));
    }

    /**
     * The requests per minute of a request: the rate limit of the site, or more when a
     * raise in use is for its user or its API client.
     *
     * @param int|string|null $userId the user (base_user_id) of the request
     * @param int|string|null $clientId the API client of the request
     */
    public static function perMinute(int $base, $userId = null, $clientId = null): int
    {
        if (is_null($userId) && is_null($clientId)) {
            return $base;
        }
        if (!static::used()) {
            return $base;
        }
        // a fixed limit of the API client, else of the user, in place of the limit of the site (ISS00441)
        $fixed = static::fixedLimits();
        $own = $fixed[ApiRateRaise::TARGET_CLIENT][strval($clientId)] ?? $fixed[ApiRateRaise::TARGET_USER][strval($userId)] ?? null;
        if (isset($own)) {
            $base = $own;
        }
        $raised = max(
            static::raisedFor(ApiRateRaise::TARGET_USER, $userId),
            static::raisedFor(ApiRateRaise::TARGET_CLIENT, $clientId)
        );
        $ceiling = static::ceiling();
        if (isset($ceiling)) {
            // a raise made before the ceiling was lowered
            $raised = min($raised, $ceiling);
        }
        return max($base, $raised);
    }

    /**
     * The user of a user API key (ISS00437): read only while a raise of a user is in use.
     */
    public static function userOfApiKey(#[\SensitiveParameter] string $plain): ?int
    {
        if (!static::used() || (count(static::active()[ApiRateRaise::TARGET_USER] ?? []) === 0 && count(static::fixedLimits()[ApiRateRaise::TARGET_USER] ?? []) === 0)) {
            return null;
        }
        $userId = UserApiKey::where('key_hash', UserApiKeys::hash($plain))->whereNull('revoked_at')->value('user_id');
        return isset($userId) ? intval($userId) : null;
    }

    /**
     * @param int|string|null $id
     */
    protected static function raisedFor(string $type, $id): int
    {
        if (is_null($id) || $id === '') {
            return 0;
        }
        $found = static::active()[$type][strval($id)] ?? null;
        if (!isset($found) || $found[1] <= Carbon::now()->getTimestamp()) {
            return 0;
        }
        return $found[0];
    }

    /**
     * The raises in use, from the cache.
     *
     * @return array<string, array<string, array{0: int, 1: int}>>
     */
    public static function active(): array
    {
        if (isset(static::$memo)) {
            return static::$memo;
        }
        return static::$memo = Cache::remember(static::cacheKey(), static::CACHE_SECONDS, function () {
            $active = [];
            try {
                $raises = ApiRateRaise::query()->where('expires_at', '>', Carbon::now())->get();
            } catch (\Illuminate\Database\QueryException $e) {
                // (the table not made yet: before the update ran)
                return [];
            }
            foreach ($raises as $raise) {
                $current = $active[$raise->target_type][$raise->target_id] ?? null;
                // two raises of one target: the higher
                if (!isset($current) || $current[0] < $raise->per_minute) {
                    $active[$raise->target_type][$raise->target_id] = [$raise->per_minute, $raise->expires_at->getTimestamp()];
                }
            }
            return $active;
        });
    }

    /**
     * Check a new raise: null when it may be made, or why not.
     *
     * @param array<string, mixed> $input target_type, target_id, per_minute, hours
     */
    public static function validate(array $input): ?string
    {
        $type = strval($input['target_type'] ?? '');
        $id = strval($input['target_id'] ?? '');
        if (!in_array($type, [ApiRateRaise::TARGET_USER, ApiRateRaise::TARGET_CLIENT], true) || $id === '') {
            return strval(exmtrans('api_rate_raise.errors.target'));
        }
        if (!static::targetExists($type, $id)) {
            return strval(exmtrans('api_rate_raise.errors.target'));
        }
        $perMinute = $input['per_minute'] ?? null;
        if (!is_numeric($perMinute) || intval($perMinute) != $perMinute || intval($perMinute) <= static::base()) {
            return strval(exmtrans('api_rate_raise.errors.per_minute', ['base' => static::base()]));
        }
        $ceiling = static::ceiling();
        if (isset($ceiling) && intval($perMinute) > $ceiling) {
            return strval(exmtrans('api_rate_raise.errors.ceiling', ['ceiling' => $ceiling]));
        }
        $hours = $input['hours'] ?? null;
        if (!is_numeric($hours) || intval($hours) != $hours || intval($hours) < 1 || intval($hours) > static::maxHours()) {
            return strval(exmtrans('api_rate_raise.errors.hours', ['max' => static::maxHours()]));
        }
        return null;
    }

    public static function targetExists(string $type, string $id): bool
    {
        if ($type === ApiRateRaise::TARGET_USER) {
            return ctype_digit($id) && getModelName(\Exceedone\Exment\Enums\SystemTableName::USER)::query()->whereKey(intval($id))->exists();
        }
        return ApiClient::query()->whereKey($id)->exists();
    }

    /**
     * Make a raise (checked with validate() first).
     *
     * @param array<string, mixed> $input target_type, target_id, per_minute, hours, reason
     */
    public static function add(array $input, ?int $byUserId): ApiRateRaise
    {
        $raise = ApiRateRaise::create([
            'target_type' => strval($input['target_type']),
            'target_id' => strval($input['target_id']),
            'per_minute' => intval($input['per_minute']),
            'expires_at' => Carbon::now()->addHours(intval($input['hours'])),
            'reason' => mb_substr(trim(strval($input['reason'] ?? '')), 0, 1000) ?: null,
            'created_user_id' => $byUserId,
        ]);
        static::forget();
        static::log('added', $raise, $byUserId);
        return $raise;
    }

    public static function delete(ApiRateRaise $raise, ?int $byUserId): void
    {
        $raise->delete();
        static::forget();
        static::log('deleted', $raise, $byUserId);
    }

    /** The raises in use changed: read them again. */
    public static function forget(): void
    {
        Cache::forget(static::cacheKey());
        static::$memo = null;
    }

    /** (the tests, and a new request in a long process) */
    public static function reset(): void
    {
        static::$memo = null;
    }

    protected static function cacheKey(): string
    {
        return static::CACHE_KEY . UserApiKeys::siteHash();
    }

    protected static function log(string $action, ApiRateRaise $raise, ?int $byUserId): void
    {
        Log::info('[Exment] API rate limit raise ' . $action, [
            'id' => $raise->id,
            'target_type' => $raise->target_type,
            'target_id' => $raise->target_id,
            'per_minute' => $raise->per_minute,
            'expires_at' => $raise->expires_at->toIso8601String(),
            'reason' => $raise->reason,
            'user_id' => $byUserId,
        ]);
    }
}
