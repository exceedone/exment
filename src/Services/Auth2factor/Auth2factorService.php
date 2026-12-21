<?php

namespace Exceedone\Exment\Services\Auth2factor;

use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomValueModelScope;
use Exceedone\Exment\Services\Guest\GuestRules;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\UserSetting;
use Exceedone\Exment\Enums\Login2FactorProviderType;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Services\Storage\ValueKey;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * For login 2 factor
 */
class Auth2factorService
{
    protected const VERIFY_TYPE_2FACTOR = '2factor_';

    /** The session: the user chose to register now in the grace period. */
    public const SESSION_ENROLLING = 'auth_2factor_enrolling';

    /** The seconds between two mails of the registration to a user ("register now", the mail of the authenticator app). */
    public const ENROLL_MAIL_SECONDS = 120;

    /**
     * Whether a mail of the registration may be sent to the user now: one in ENROLL_MAIL_SECONDS
     * (opening the page again does not send another one). Counted when it may.
     */
    public static function enrollMailAllowed(\Exceedone\Exment\Model\LoginUser $user, string $type): bool
    {
        if (!boolval(config('exment.throttle', true))) {
            return true;
        }
        $key = static::enrollMailKey($user, $type);
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, 1)) {
            return false;
        }
        \Illuminate\Support\Facades\RateLimiter::hit($key, static::ENROLL_MAIL_SECONDS);
        return true;
    }

    public static function enrollMailKey(\Exceedone\Exment\Model\LoginUser $user, string $type): string
    {
        return '2factor-enroll-mail:' . $type . ':' . $user->getKey();
    }

    /** The message when the mail was sent a short while ago. */
    public static function enrollMailWaitMessage(\Exceedone\Exment\Model\LoginUser $user, string $type): string
    {
        $seconds = \Illuminate\Support\Facades\RateLimiter::availableIn(static::enrollMailKey($user, $type));
        return strval(exmtrans('2factor.message.mail_sent_recently', ['minutes' => max(1, intval(ceil($seconds / 60)))]));
    }

    // @phpstan-ignore-next-line
    protected static $providers = [
    ];

    /**
     * Register providers.
     *
     * @param string $abstract
     * @param string $class
     *
     * @return void
     */
    public static function providers($abstract, $class)
    {
        static::$providers[$abstract] = $class;
    }

    /**
     * Whether the second factor is asked of the user: a guest whose rules ask for it (whatever
     * the site uses), or anybody when the site uses it. The web pages (Authenticate2factor), the
     * web API (AuthenticateWebApi) and the login (AuthController) ask the same.
     *
     * @param mixed $user
     * @param array{use: bool, started_at: \Carbon\Carbon|null}|null $current the values of Auth2factorSettings::current(); null: as System reads them
     */
    public static function requiredFor($user, ?array $current = null): bool
    {
        if ($user instanceof LoginUser && GuestRules::requires2factor($user)) {
            return true;
        }
        return Auth2factorSettings::enabled($current);
    }

    /**
     * Whether the user has passed the password but not yet the second factor asked of the user.
     *
     * @param mixed $user
     * @param array{use: bool, started_at: \Carbon\Carbon|null}|null $current the values of Auth2factorSettings::current(); null: as System reads them
     */
    public static function waiting($user, ?array $current = null): bool
    {
        if (!isset($user) || !static::requiredFor($user, $current)) {
            return false;
        }
        return !static::sessionPasses($current);
    }

    // @phpstan-ignore-next-line
    public static function getProvider()
    {
        $user = \Exment::user();
        // a guest: always a code by mail (the rules of the guests, ISS02980), whatever the site uses
        $provider = $user instanceof \Exceedone\Exment\Model\LoginUser && \Exceedone\Exment\Services\Guest\GuestPolicy::is($user)
            ? Login2FactorProviderType::EMAIL
            : $user->getSettingValue(
                implode(".", [UserSetting::USER_SETTING, 'login_2factor_provider']),
                System::login_2factor_provider() ?? Login2FactorProviderType::EMAIL
            );

        // Google Authenticator without its library (pragmarx/google2fa): a code by mail
        $provider = Auth2factorSettings::usableProvider(is_null($provider) ? null : strval($provider));

        if (!array_has(static::$providers, $provider)) {
            throw new \Exception("Login 2factor provider [$provider] does not exist.");
        }

        return new static::$providers[$provider]();
    }

    /**
     * Verify code
     *
     * @param string $verify_type
     * @param string $verify_code
     * @param bool $matchDelete if true, remove match records
     * @return mixed|bool
     */
    public static function verifyCode($verify_type, #[\SensitiveParameter] $verify_code, $matchDelete = false)
    {
        $loginuser = \Admin::user();

        // remove old datetime value
        \DB::table('email_code_verifies')
            ->where('valid_period_datetime', '<', \Carbon\Carbon::now())
            ->delete();

        // get from database
        $query = \DB::table(SystemTableName::EMAIL_CODE_VERIFY)
            ->where('verify_code', $verify_code)
            ->where('verify_type', static::VERIFY_TYPE_2FACTOR . $verify_type)
            ->where('email', $loginuser->email)
            ->where('login_user_id', $loginuser->id);

        if ($query->count() == 0) {
            return false;
        }

        $verify = $query->first();

        if ($matchDelete) {
            static::deleteCode($verify_type, $verify_code);
        }

        return $verify;
    }

    /**
     * Add database and Send verify
     *
     * @param string $verify_type
     * @param string|int $verify_code
     * @param \Carbon\Carbon $valid_period_datetime
     * @param string|CustomValue $mail_template
     * @param array $mail_prms
     * @return bool
     */
    // @phpstan-ignore-next-line
    public static function addAndSendVerify($verify_type, #[\SensitiveParameter] $verify_code, $valid_period_datetime, $mail_template, $mail_prms = [])
    {
        // @phpstan-ignore-next-line
        static::addVerify($verify_type, $verify_code, $valid_period_datetime);

        // send mail
        try {
            static::sendVerify($mail_template, $mail_prms);

            return true;
        }
        // throw mailsend Exception
        catch (TransportExceptionInterface $ex) {
            \Log::error($ex);
            return false;
        }
    }

    /**
     * Add database
     *
     * @param string $verify_type
     * @param string $verify_code
     * @param \Carbon\Carbon $valid_period_datetime
     * @return bool
     */
    protected static function addVerify($verify_type, #[\SensitiveParameter] $verify_code, $valid_period_datetime)
    {
        $loginuser = \Exment::user();

        // only the newest code is good: a code sent before is taken back, so
        // logging in again and again does not make many codes good at once
        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)
            ->where('verify_type', static::VERIFY_TYPE_2FACTOR . $verify_type)
            ->where('login_user_id', $loginuser->id)
            ->delete();

        // set database
        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)
            ->insert(
                [
                    'login_user_id' => $loginuser->id,
                    'email' => $loginuser->email,
                    'verify_code' => $verify_code,
                    'verify_type' => static::VERIFY_TYPE_2FACTOR . $verify_type,
                    'valid_period_datetime' => $valid_period_datetime->format('Y/m/d H:i'),
                ]
            );

        return true;
    }

    /**
     * Send verify
     *
     * @param string|CustomValue $mail_template
     * @param array $mail_prms
     * @return MailSender
     */
    // @phpstan-ignore-next-line
    protected static function sendVerify($mail_template, $mail_prms = []): MailSender
    {
        $loginuser = \Admin::user();

        // send mail, with where the login came from (ISS00268)
        $sender = MailSender::make(static::mailTemplate($mail_template), $loginuser->email)
            ->prms(array_merge(LoginContext::prms(), $mail_prms))
            ->user($loginuser)
            ->disableHistoryBody()
            // the user is waiting for the code: not through the queue (ISS00161)
            ->sendNow();
        $sender->send();
        return $sender;
    }


    /**
     * The mail template of the code, read as the mails sent before the login read theirs (the
     * password reset: no user yet, every row of the system table). The user is between the
     * password and the code, and may not read the mail templates (a guest): only this row is
     * read so, the permissions of the user are not changed for anything else.
     *
     * @param string|CustomValue $mail_template
     * @return string|CustomValue the template, or the key as it was when there is none (MailSender says so)
     */
    protected static function mailTemplate($mail_template)
    {
        if (!is_string($mail_template) || is_numeric($mail_template)) {
            return $mail_template;
        }
        $template = getModelName(SystemTableName::MAIL_TEMPLATE)::withoutGlobalScope(CustomValueModelScope::class)
            ->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), $mail_template)
            ->first();
        return $template ?? $mail_template;
    }

    /**
     * The user passed the 2-step verification: the session marked (with a new id), the
     * registration of the mail kept, and the browser remembered when the user asked for it.
     *
     * @param mixed $loginuser
     */
    public static function completeVerification($loginuser, string $provider, bool $rememberDevice = false): void
    {
        static::markSession();
        session()->forget(static::SESSION_ENROLLING);
        // a new id for the session: it is worth more now (the second factor is passed)
        session()->regenerate();

        if (!$loginuser instanceof LoginUser) {
            return;
        }
        if ($provider === Login2FactorProviderType::EMAIL) {
            Auth2factorSettings::markEmailEnrolled($loginuser);
        }
        if ($rememberDevice && RememberedDevices::available($loginuser)) {
            RememberedDevices::remember($loginuser, request());
            static::writeLog($loginuser, 'device_remembered', ['days' => Auth2factorSettings::rememberDays()]);
        }
    }

    /**
     * A browser remembered by the user: the code not asked this time.
     */
    public static function passByRememberedDevice(LoginUser $loginuser): void
    {
        static::markSession();
        session()->regenerate();
    }

    /**
     * The session marked as passed, with the time.
     *
     * @param \Carbon\Carbon|null $laterUntil "later" in the grace period: asked again after this time
     * @param bool $byProvider logged in by SAML or OAuth: no code asked (as before)
     */
    public static function markSession(?\Carbon\Carbon $laterUntil = null, bool $byProvider = false): void
    {
        session([
            Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR => true,
            Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_AT => \Carbon\Carbon::now()->getTimestamp(),
        ]);
        if (isset($laterUntil)) {
            session([Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_LATER_UNTIL => $laterUntil->getTimestamp()]);
        } else {
            session()->forget(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_LATER_UNTIL);
        }
        if ($byProvider) {
            session([Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_BY_PROVIDER => true]);
        } else {
            session()->forget(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_BY_PROVIDER);
        }
    }

    /**
     * Whether the session has passed the 2-step verification and it is still good:
     * - passed (the flag), at a time kept with it;
     * - not before the 2-step verification was turned on (on, off and on again: asked again);
     * - "later" in the grace period: only until the end of the grace period.
     * A login by SAML or OAuth passes as before.
     *
     * @param array{use: bool, started_at: \Carbon\Carbon|null}|null $current the values of Auth2factorSettings::current(); null: as System reads them
     */
    public static function sessionPasses(?array $current = null): bool
    {
        if (!boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR))) {
            return false;
        }
        if (boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_BY_PROVIDER))) {
            return true;
        }

        $at = session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_AT);
        if (!is_numeric($at)) {
            return false;
        }
        $started = Auth2factorSettings::startedAt($current);
        if (isset($started) && intval($at) < $started->getTimestamp()) {
            return false;
        }

        $until = session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_LATER_UNTIL);
        if (is_numeric($until) && \Carbon\Carbon::now()->getTimestamp() >= intval($until)) {
            return false;
        }
        return true;
    }

    /**
     * The session no longer passes: the flag and its time taken away.
     */
    public static function forgetSession(): void
    {
        session()->forget([
            Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR,
            Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_AT,
            Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_LATER_UNTIL,
            Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR_BY_PROVIDER,
        ]);
    }

    /**
     * An event of the 2-step verification kept in the operation log ("later" in the grace period,
     * a browser remembered, the remembered browsers cleared).
     *
     * @param mixed $user the login user who did it
     * @param array<string, mixed> $values
     */
    public static function writeLog($user, string $event, array $values = []): void
    {
        try {
            $request = request();
            LogWriter::insert(OperationLog::class, [
                'user_id' => is_object($user) ? intval($user->id ?? 0) : 0,
                'path' => 'auth-2factor/' . $event,
                'method' => $request->method(),
                'ip' => LogPrivacy::ip($request->ip()),
                'input' => json_encode(array_merge(['2factor' => $event], $values), JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('[2factor] the operation log was not written: ' . get_class($e));
        }
    }

    // @phpstan-ignore-next-line
    public static function deleteCode($verify_type, #[\SensitiveParameter] $verify_code)
    {
        $loginuser = \Admin::user();
        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)
            ->where('verify_code', $verify_code)
            ->where('verify_type', static::VERIFY_TYPE_2FACTOR . $verify_type)
            ->where('email', $loginuser->email)
            ->where('login_user_id', $loginuser->id)
            ->delete();
    }
}
