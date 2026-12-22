<?php

namespace Exceedone\Exment\Auth;

use Illuminate\Support\Str;
use Illuminate\Cache\RateLimiter;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Enums\SystemTableName;

/**
 * The lockout of the failed logins (ThrottlesLogins), cleared for a user.
 *
 * The key of the login form has the IP address in it, and the keys of the
 * other addresses can not be found. So the key also has a number for the
 * name the user signs in with (and one for all the users): adding 1 to the
 * number makes new keys, and the old counts are no longer read.
 */
class LoginLockout
{
    public const GENERATION_KEY = 'exment_login_throttle_gen|';

    /**
     * The end of the key of the login form for a name: empty until the counts
     * of the name (or of all the users) are cleared once, so the keys stay as
     * they were before.
     */
    public static function suffix(?string $username): string
    {
        $cache = static::cache();
        $all = intval($cache->get(static::GENERATION_KEY . '*', 0));
        $name = intval($cache->get(static::GENERATION_KEY . Str::lower(strval($username)), 0));
        return ($all === 0 && $name === 0) ? '' : "|g{$all}.{$name}";
    }

    /**
     * The key of the 2-step verification of a user.
     *
     * @param  int|string  $id  the id of the login user (or the IP address without a user)
     */
    public static function twoFactorKey($id): string
    {
        $all = intval(static::cache()->get(static::GENERATION_KEY . '*', 0));
        return '2factor|' . $id . ($all === 0 ? '' : "|g{$all}");
    }

    /**
     * Clear the counts of a user: the login form (with any IP address) and the 2-step verification.
     */
    public static function clearUser(?LoginUser $login_user): void
    {
        if (!$login_user) {
            return;
        }
        try {
            foreach (static::names($login_user) as $name) {
                static::clearName($name);
            }
            app(RateLimiter::class)->clear(static::twoFactorKey($login_user->id));
        } catch (\Throwable $e) {
            // the password is changed all the same
            \Log::warning('[login] the failed logins were not cleared: ' . get_class($e));
        }
    }

    /**
     * Clear the counts of the login form for a name (with any IP address).
     */
    public static function clearName(string $username): void
    {
        static::bump(static::GENERATION_KEY . Str::lower($username));
    }

    /**
     * Count a failure. The stop lasts the minutes of the setting from the failure that reaches the
     * limit, as the message then tells ("try again after N minutes"): the counts start again at
     * that failure. Without this, the minutes were counted from the first failure of the series.
     *
     * @return int the failures counted
     */
    public static function hit(RateLimiter $limiter, string $key, int $maxAttempts, int $decaySeconds): int
    {
        $hits = intval($limiter->hit($key, $decaySeconds));
        if ($hits === $maxAttempts) {
            $limiter->clear($key);
            $hits = intval($limiter->increment($key, $decaySeconds, $hits));
        }
        return $hits;
    }

    /**
     * Clear the counts of all the users.
     */
    public static function clearAll(): void
    {
        static::bump(static::GENERATION_KEY . '*');
    }

    /**
     * The names a user signs in with: the user code and the email.
     *
     * @return string[]
     */
    public static function names(LoginUser $login_user): array
    {
        $base_user = $login_user->base_user;
        if (!$base_user) {
            return [];
        }
        $names = [];
        foreach (['user_code', 'email'] as $column) {
            $value = $base_user->getValue($column);
            if (is_string($value) && $value !== '') {
                $names[] = $value;
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * The login users with the name (the user code or the email).
     *
     * @return LoginUser[]
     */
    public static function findUsers(string $username): array
    {
        $users = [];
        foreach (['user_code', 'email'] as $column) {
            $custom_column = CustomColumn::getEloquent($column, SystemTableName::USER);
            if (!$custom_column) {
                continue;
            }
            $values = getModelName(SystemTableName::USER)::query()
                ->where($custom_column->getQueryKey(), $username)
                ->get();
            foreach ($values as $value) {
                foreach (LoginUser::where('base_user_id', $value->id)->get() as $login_user) {
                    $users[$login_user->id] = $login_user;
                }
            }
        }
        return array_values($users);
    }

    protected static function bump(string $key): void
    {
        $cache = static::cache();
        $cache->forever($key, intval($cache->get($key, 0)) + 1);
    }

    /**
     * The store of the rate limiter.
     *
     * @return \Illuminate\Contracts\Cache\Repository
     */
    protected static function cache()
    {
        return app('cache')->store(config('cache.limiter'));
    }
}
