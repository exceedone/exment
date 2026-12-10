<?php

namespace Exceedone\Exment\Services\Auth2factor;

use Carbon\Carbon;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The browsers a user asked to remember after a code of the 2-step verification ("remember this
 * device for N days"): the next logins from that browser are not asked for a code until then.
 *
 * The cookie holds only random values: a selector (to find the row) and a verifier. The table keeps
 * the selector and the SHA-256 of the verifier, never the verifier itself; the verifier is compared
 * in constant time. The cookie is HttpOnly, Secure on HTTPS, SameSite=Lax, for the path of the admin
 * pages; its name depends on the user (a browser shared by several users keeps one for each).
 *
 * Forgotten: when the password changes, the account is stopped, the provider changes, the 2-step
 * verification is turned off or on, the user clears them, or an administrator clears them for the user.
 */
class RememberedDevices
{
    public const TABLE = 'login_2factor_devices';
    public const COOKIE_PREFIX = 'exment_2fa_device_';
    /** At most this many browsers a user; the oldest are forgotten. */
    public const MAX_PER_USER = 20;

    protected static ?bool $tableExists = null;

    public static function tableExists(): bool
    {
        if (static::$tableExists === null) {
            try {
                static::$tableExists = Schema::hasTable(static::TABLE);
            } catch (\Throwable $e) {
                return false;
            }
        }
        return static::$tableExists;
    }

    /** For the tests: the table looked for again. */
    public static function resetTableCache(): void
    {
        static::$tableExists = null;
    }

    /**
     * Whether the browser may be remembered for the user (the setting on, not a guest).
     */
    public static function available(?LoginUser $user = null): bool
    {
        if (Auth2factorSettings::rememberDays() <= 0 || !static::tableExists()) {
            return false;
        }
        return !isset($user) || !GuestPolicy::is($user);
    }

    /**
     * The name of the cookie for the user: not the id itself (a keyed hash of it).
     *
     * @return non-empty-string
     */
    public static function cookieName(LoginUser $user): string
    {
        $key = strval(config('app.key'));
        return static::COOKIE_PREFIX . substr(hash_hmac('sha256', 'exment-2fa-device|' . $user->getKey(), $key), 0, 16);
    }

    /**
     * The path of the cookie: the admin pages.
     */
    public static function cookiePath(): string
    {
        $path = parse_url(admin_url(''), PHP_URL_PATH);
        $path = is_string($path) ? rtrim($path, '/') : '';
        return $path === '' ? '/' : $path;
    }

    /**
     * Remember the browser of the request for the user: a row, and the cookie queued to the response.
     *
     * @return \Symfony\Component\HttpFoundation\Cookie|null the cookie (null: not remembered)
     */
    public static function remember(LoginUser $user, Request $request)
    {
        if (!static::available($user)) {
            return null;
        }
        $days = Auth2factorSettings::rememberDays();
        $selector = bin2hex(random_bytes(12));
        $verifier = bin2hex(random_bytes(32));
        $now = Carbon::now();

        DB::table(static::TABLE)->insert([
            'login_user_id' => $user->getKey(),
            'selector' => $selector,
            'token_hash' => hash('sha256', $verifier),
            'provider' => Auth2factorSettings::providerOf($user),
            'user_agent' => mb_substr(static::agentSummary(strval($request->userAgent())), 0, 255),
            'expires_at' => $now->copy()->addDays($days),
            'last_used_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        static::prune($user);

        $cookie = cookie(
            static::cookieName($user),
            $selector . '.' . $verifier,
            $days * 1440,
            static::cookiePath(),
            null,
            // HTTPS, or the session cookie set to Secure (SESSION_SECURE_COOKIE: behind a proxy that
            // does not tell the request was HTTPS)
            $request->isSecure() || boolval(config('session.secure')),
            true,
            false,
            'lax'
        );
        \Cookie::queue($cookie);
        return $cookie;
    }

    /**
     * Whether the browser of the request is remembered for the user: a cookie with a row of the user
     * that is not over, for the provider the user has now. A cookie that does not match is removed.
     */
    public static function passes(LoginUser $user, Request $request): bool
    {
        if (!static::available($user)) {
            return false;
        }
        $name = static::cookieName($user);
        $value = $request->cookie($name);
        if (!is_string($value) || $value === '') {
            return false;
        }
        $parts = explode('.', $value, 2);
        if (count($parts) !== 2 || !preg_match('/\A[0-9a-f]{24}\z/', $parts[0]) || !preg_match('/\A[0-9a-f]{64}\z/', $parts[1])) {
            static::forgetCookie($user);
            return false;
        }
        [$selector, $verifier] = $parts;

        $row = DB::table(static::TABLE)
            ->where('selector', $selector)
            ->where('login_user_id', $user->getKey())
            ->first();
        $now = Carbon::now();
        if (!isset($row)
            || !hash_equals(strval($row->token_hash), hash('sha256', $verifier))
            || !Carbon::parse($row->expires_at)->gt($now)
            || strval($row->provider) !== Auth2factorSettings::providerOf($user)) {
            static::forgetCookie($user);
            return false;
        }

        DB::table(static::TABLE)->where('id', $row->id)->update(['last_used_at' => $now, 'updated_at' => $now]);
        return true;
    }

    /**
     * The browsers remembered for the user, newest first (not the ones that are over).
     *
     * @return \Illuminate\Support\Collection<int, \stdClass>
     */
    public static function of(LoginUser $user)
    {
        if (!static::tableExists()) {
            return collect();
        }
        return DB::table(static::TABLE)
            ->where('login_user_id', $user->getKey())
            ->where('expires_at', '>', Carbon::now())
            ->orderByDesc('id')
            ->get(['id', 'user_agent', 'created_at', 'last_used_at', 'expires_at']);
    }

    /**
     * Forget the browsers of a login.
     *
     * @return int how many
     */
    public static function forgetLogin(int $loginUserId): int
    {
        if (!static::tableExists()) {
            return 0;
        }
        return DB::table(static::TABLE)->where('login_user_id', $loginUserId)->delete();
    }

    /**
     * Forget the browsers of every login of a person (the user of the user table).
     *
     * @return int how many
     */
    public static function forgetPerson(int $baseUserId): int
    {
        if (!static::tableExists()) {
            return 0;
        }
        $ids = LoginUser::query()->where('base_user_id', $baseUserId)->pluck('id')->all();
        if (empty($ids)) {
            return 0;
        }
        return DB::table(static::TABLE)->whereIn('login_user_id', $ids)->delete();
    }

    /**
     * Forget every browser (the 2-step verification turned off or on, the provider of the site changed).
     *
     * @return int how many
     */
    public static function forgetAll(): int
    {
        if (!static::tableExists()) {
            return 0;
        }
        return DB::table(static::TABLE)->delete();
    }

    /**
     * The cookie of the user removed from the browser of the request.
     */
    public static function forgetCookie(LoginUser $user): void
    {
        \Cookie::queue(\Cookie::forget(static::cookieName($user), static::cookiePath()));
    }

    /**
     * A short name of the browser and the OS (not the whole user agent).
     */
    public static function agentSummary(string $userAgent): string
    {
        $browser = LoginContext::browser($userAgent);
        return $browser ?? \Illuminate\Support\Str::limit($userAgent, 60);
    }

    /**
     * The rows of the user that are over, and the oldest above the limit, deleted.
     */
    protected static function prune(LoginUser $user): void
    {
        DB::table(static::TABLE)
            ->where('login_user_id', $user->getKey())
            ->where('expires_at', '<=', Carbon::now())
            ->delete();
        $keep = DB::table(static::TABLE)
            ->where('login_user_id', $user->getKey())
            ->orderByDesc('id')
            ->limit(static::MAX_PER_USER)
            ->pluck('id')
            ->all();
        if (!empty($keep)) {
            DB::table(static::TABLE)
                ->where('login_user_id', $user->getKey())
                ->whereNotIn('id', $keep)
                ->delete();
        }
    }
}
