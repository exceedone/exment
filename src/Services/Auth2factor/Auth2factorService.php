<?php

namespace Exceedone\Exment\Services\Auth2factor;

use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomValueModelScope;
use Exceedone\Exment\Services\Guest\GuestRules;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\UserSetting;
use Exceedone\Exment\Enums\Login2FactorProviderType;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * For login 2 factor
 */
class Auth2factorService
{
    protected const VERIFY_TYPE_2FACTOR = '2factor_';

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
     */
    public static function requiredFor($user): bool
    {
        if ($user instanceof LoginUser && GuestRules::requires2factor($user)) {
            return true;
        }
        return boolval(config('exment.login_use_2factor', false)) && boolval(System::login_use_2factor());
    }

    /**
     * Whether the user has passed the password but not yet the second factor asked of the user.
     *
     * @param mixed $user
     */
    public static function waiting($user): bool
    {
        if (!isset($user) || !static::requiredFor($user)) {
            return false;
        }
        return !boolval(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR));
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
     * The provider set for the user (the user's own choice, else the site's), as it is stored.
     *
     * @param mixed $user
     */
    public static function chosenProviderOf($user): string
    {
        // a guest: always a code by mail (the rules of the guests, ISS02980), whatever the site uses
        if (!isset($user) || ($user instanceof \Exceedone\Exment\Model\LoginUser && \Exceedone\Exment\Services\Guest\GuestPolicy::is($user))) {
            return Login2FactorProviderType::EMAIL;
        }
        $provider = $user->getSettingValue(
            implode(".", [UserSetting::USER_SETTING, 'login_2factor_provider']),
            System::login_2factor_provider() ?? Login2FactorProviderType::EMAIL
        );
        return is_scalar($provider) ? strval($provider) : Login2FactorProviderType::EMAIL;
    }

    /**
     * Whether the user has Google Authenticator set, but its library is not installed (the code is
     * sent by mail instead, and the page tells why).
     *
     * @param mixed $user
     */
    public static function googleMissingFor($user): bool
    {
        return static::chosenProviderOf($user) === Login2FactorProviderType::GOOGLE && !static::googleAvailable();
    }

    // @phpstan-ignore-next-line
    public static function getProvider()
    {
        $user = \Exment::user();
        // Google Authenticator without its library (pragmarx/google2fa): a code by mail
        $provider = static::usableProvider(static::chosenProviderOf($user));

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
            ->where('value->mail_key_name', $mail_template)
            ->first();
        return $template ?? $mail_template;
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
