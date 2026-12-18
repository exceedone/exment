<?php

namespace Exceedone\Exment\Services\Auth2factor;

use Carbon\Carbon;
use Exceedone\Exment\Enums\Login2FactorProviderType;
use Exceedone\Exment\Enums\UserSetting;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Guest\GuestPolicy;

/**
 * The settings of the 2-step verification in one place: whether it is used, how long a code is
 * good, the days a user may put off the registration (the grace period), and the days a
 * browser is remembered.
 *
 * Every default keeps the behaviour of before: no grace period, no remembered browser, and the
 * time of the codes from .env (EXMENT_LOGIN_2FACTOR_VALID_PERIOD).
 *
 * A site may require the 2-step verification by .env (EXMENT_LOGIN_2FACTOR_REQUIRED, for a
 * hosted service): it is then on whatever the screen says, and the screen cannot turn it off.
 */
class Auth2factorSettings
{
    /** The user setting: the user has passed a code by mail once (the "registration" of the mail). */
    public const SETTING_EMAIL_ENROLLED = 'login_2factor_email_enrolled';

    /**
     * Required by the configuration (.env): on, and not turned off on the screen.
     */
    public static function required(): bool
    {
        return boolval(config('exment.login_2factor_required', false));
    }

    /**
     * The switch of the screen and the start, as they are in the database now: one query by the
     * primary key, not the values read at the start of the request (or kept in the cache), so
     * that a change of the settings takes effect at once, from the next check on.
     *
     * @return array{use: bool, started_at: Carbon|null}
     */
    public static function current(): array
    {
        try {
            $rows = \DB::table((new System())->getTable())
                ->whereIn('system_name', ['login_use_2factor', 'login_2factor_started_at'])
                ->pluck('system_value', 'system_name');
        } catch (\Throwable $e) {
            // no database yet (the install): the values as System reads them
            $started = System::login_2factor_started_at();
            return [
                'use' => boolval(System::login_use_2factor()),
                'started_at' => $started instanceof Carbon ? $started : null,
            ];
        }
        $started = $rows->get('login_2factor_started_at');
        return [
            'use' => boolval($rows->get('login_use_2factor')),
            'started_at' => is_nullorempty($started) ? null : new Carbon(strval($started)),
        ];
    }

    /**
     * Whether the site uses the 2-step verification (for the users who are not guests).
     *
     * @param array{use: bool, started_at: Carbon|null}|null $current the values of current(); null: as System reads them
     */
    public static function enabled(?array $current = null): bool
    {
        if (static::required()) {
            return true;
        }
        $use = isset($current) ? $current['use'] : boolval(System::login_use_2factor());
        return boolval(config('exment.login_use_2factor', false)) && $use;
    }

    /**
     * Whether the box of the 2-step verification is shown on the login settings.
     */
    public static function configurable(): bool
    {
        return static::required() || boolval(config('exment.login_use_2factor', false));
    }

    /**
     * How many minutes a code sent by mail is good: the value of the screen, else .env (10 by default).
     */
    public static function validPeriod(): int
    {
        $screen = System::login_2factor_valid_period();
        if (!is_null($screen) && intval($screen) > 0) {
            return intval($screen);
        }
        $env = intval(config('exment.login_2factor_valid_period', 10));
        return $env > 0 ? $env : 10;
    }

    /**
     * The days a user may put off the registration: the value of the screen, else .env (0 by default: none).
     */
    public static function graceDays(): int
    {
        $screen = System::login_2factor_grace_days();
        $days = !is_null($screen) ? intval($screen) : intval(config('exment.login_2factor_grace_days', 0));
        return max(0, $days);
    }

    /**
     * The days a browser is remembered after a code (0: not remembered).
     */
    public static function rememberDays(): int
    {
        return max(0, intval(System::login_2factor_remember_days() ?? 0));
    }

    /**
     * When the 2-step verification was turned on: the start of the grace period.
     *
     * Kept when the administrator turns it on on the screen. A site where .env requires it and the
     * screen had it off: the first time it is seen on (kept then), so that the users of before have
     * the whole grace period after the update. A site where it was on before this version: none
     * (no grace period: the users have been asked for the codes already).
     *
     * @param array{use: bool, started_at: Carbon|null}|null $current the values of current(); null: as System reads them
     */
    public static function startedAt(?array $current = null): ?Carbon
    {
        $started = isset($current) ? $current['started_at'] : System::login_2factor_started_at();
        if ($started instanceof Carbon) {
            return $started;
        }
        $use = isset($current) ? $current['use'] : boolval(System::login_use_2factor());
        if (static::required() && !$use) {
            $now = Carbon::now();
            System::login_2factor_started_at($now);
            System::clearCache();
            return $now;
        }
        return null;
    }

    /** @var (\Closure(): bool)|null for the tests: whether the library of Google Authenticator is there */
    protected static ?\Closure $googleResolver = null;

    /**
     * For the tests: answer googleAvailable() with this (null: the library is looked for again).
     *
     * @param (callable(): bool)|null $resolver
     */
    public static function resolveGoogleAvailableUsing(?callable $resolver): void
    {
        static::$googleResolver = is_null($resolver) ? null : \Closure::fromCallable($resolver);
    }

    /**
     * Whether Google Authenticator can be used: its library (pragmarx/google2fa) is installed.
     */
    public static function googleAvailable(): bool
    {
        if (!is_null(static::$googleResolver)) {
            return boolval(call_user_func(static::$googleResolver));
        }
        return class_exists(\PragmaRX\Google2FA\Google2FA::class);
    }

    /**
     * The providers that can be chosen: Google Authenticator only when its library is installed.
     *
     * @return array<mixed>
     */
    public static function providerOptions(): array
    {
        $options = (array) Login2FactorProviderType::transKeyArray('2factor.2factor_provider_options');
        if (!static::googleAvailable()) {
            unset($options[Login2FactorProviderType::GOOGLE]);
        }
        return $options;
    }

    /**
     * The provider set for the user (email or google): the user's own choice, else the site's,
     * as it is stored (Google even when its library is not installed).
     */
    public static function chosenProviderOf(LoginUser $user): string
    {
        if (GuestPolicy::is($user)) {
            return Login2FactorProviderType::EMAIL;
        }
        return strval($user->getSettingValue(
            implode(".", [UserSetting::USER_SETTING, 'login_2factor_provider']),
            System::login_2factor_provider() ?? Login2FactorProviderType::EMAIL
        ));
    }

    /**
     * The provider used for the user (email or google): the one set (chosenProviderOf), but a code
     * by mail when it is Google and its library is not installed.
     */
    public static function providerOf(LoginUser $user): string
    {
        return static::usableProvider(static::chosenProviderOf($user));
    }

    /**
     * The provider that is used for the one set: Google without its library is a code by mail.
     */
    public static function usableProvider(?string $provider): string
    {
        $provider = is_nullorempty($provider) ? Login2FactorProviderType::EMAIL : strval($provider);
        if ($provider === Login2FactorProviderType::GOOGLE && !static::googleAvailable()) {
            return Login2FactorProviderType::EMAIL;
        }
        return $provider;
    }

    /**
     * Whether the user has Google Authenticator set, but its library is not installed (the code is
     * sent by mail instead, and the page tells why).
     */
    public static function googleMissingFor(LoginUser $user): bool
    {
        return static::chosenProviderOf($user) === Login2FactorProviderType::GOOGLE && !static::googleAvailable();
    }

    /**
     * Whether the user has registered the 2-step verification: the authenticator app set up
     * (Google), or a code by mail passed once (Email).
     */
    public static function enrolled(LoginUser $user): bool
    {
        if (static::providerOf($user) === Login2FactorProviderType::GOOGLE) {
            return boolval($user->auth2fa_available);
        }
        return boolval($user->getSettingValue(implode(".", [UserSetting::USER_SETTING, static::SETTING_EMAIL_ENROLLED])));
    }

    /**
     * The end of the grace period of the user, or null (no grace period).
     *
     * From the later of: when the 2-step verification was turned on, when the login was made.
     * A user made after it was turned on has the same days to register.
     */
    public static function graceDeadline(LoginUser $user): ?Carbon
    {
        $days = static::graceDays();
        if ($days <= 0) {
            return null;
        }
        $started = static::startedAt();
        if (!isset($started)) {
            return null;
        }
        $from = $started->copy();
        if (isset($user->created_at) && $user->created_at instanceof Carbon && $user->created_at->gt($from)) {
            $from = $user->created_at->copy();
        }
        return $from->addDays($days);
    }

    /**
     * Whether the user may put off the registration now: in the grace period, and not registered.
     * Not for a guest (its rules ask for a code every time).
     */
    public static function inGrace(LoginUser $user): bool
    {
        if (!static::enabled() || GuestPolicy::is($user)) {
            return false;
        }
        $deadline = static::graceDeadline($user);
        if (!isset($deadline) || !Carbon::now()->lt($deadline)) {
            return false;
        }
        return !static::enrolled($user);
    }

    /**
     * The user passed a code by mail: registered from now on (the grace period is over for the user).
     */
    public static function markEmailEnrolled(LoginUser $user): void
    {
        $key = implode(".", [UserSetting::USER_SETTING, static::SETTING_EMAIL_ENROLLED]);
        if (!boolval($user->getSettingValue($key))) {
            $user->setSettingValue($key, true);
        }
    }
}
