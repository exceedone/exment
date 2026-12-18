<?php

namespace Exceedone\Exment\Services\Auth2factor\Providers;

use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Services\Auth2factor\Auth2factorSettings;
use Exceedone\Exment\Auth\ThrottlesLogins;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Controllers\AuthTrait;
use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\LoginUser;
use Illuminate\Cache\RateLimiter;

/**
 * For login controller 2 factor
 */
class Email
{
    use AuthTrait;

    /** A code by mail is sent at most once in this many seconds for a user (from the page). */
    public const SEND_INTERVAL_SECONDS = 60;

    /** The flash of the page: the code was sent again / wait before sending again. */
    public const SESSION_RESENT = 'auth_2factor_resent';
    public const SESSION_RESEND_WAIT = 'auth_2factor_resend_wait';

    public function __construct()
    {
        $this->maxAttempts = \Exceedone\Exment\Services\Login\LoginThrottle::maxAttempts();
        $this->decayMinutes = \Exceedone\Exment\Services\Login\LoginThrottle::decayMinutes();

        $this->throttle = config("exment.throttle", true);
    }

    /**
     * Handle index
     *
     * @return mixed
     */
    public function index()
    {
        // no good code for the user (logged in before the 2-step verification was turned on, or
        // the code is over): one is sent now, so the user does not have to log in again
        $user = \Exment::user();
        if ($user instanceof LoginUser && !static::hasValidCode($user)) {
            $this->sendFromPage($user);
        }

        // Google Authenticator is set, but its library is not installed: the code comes by mail, and the page tells why
        $googleMissing = $user instanceof LoginUser && Auth2factorSettings::googleMissingFor($user);
        if ($googleMissing) {
            \Log::warning('[2factor] Google Authenticator is set, but pragmarx/google2fa is not installed: a code is sent by mail (composer require pragmarx/google2fa)');
        }

        return view('exment::auth.2factor.2factor-email', $this->getLoginPageData([
            'google_unavailable' => $googleMissing ? exmtrans('2factor.message.google_unavailable') : null,
            'email_send_verify' => exmtrans('2factor.message.email_send_verify', Auth2factorSettings::validPeriod()),
            'resent' => session(static::SESSION_RESENT),
            'resend_wait' => session(static::SESSION_RESEND_WAIT),
        ]));
    }

    /**
     * Handle verify posting
     *
     * @return mixed
     */
    public function verify()
    {
        $request = request();

        // If the class is using the ThrottlesLogins trait, we can automatically throttle
        // the login attempts for this application. We'll key this by the username and
        // the IP address of the client making these requests into this application.
        if ($this->throttle && $this->hasTooManyLoginAttempts($request)) {
            $this->fireLockoutEvent($request);

            return $this->redirectLockoutResponse($request, 'verify_code');
        }

        $verify_code = $request->get('verify_code');
        $loginuser = \Admin::user();

        if (!Auth2factorService::verifyCode('email', $verify_code, true)) {
            $this->incrementLoginAttempts($request);
            \Exceedone\Exment\Services\LogManagement\LoginRecorder::twoFactorFailed($loginuser);

            // error
            return back()->withInput()->withErrors([
                'verify_code' => exmtrans('2factor.message.verify_failed')
            ]);
        }

        // the right code: the wrong tries before it are not counted any more
        $this->clearLoginAttempts($request);

        // set session for 2factor; the browser remembered when the user asked for it
        Auth2factorService::completeVerification($loginuser, \Exceedone\Exment\Enums\Login2FactorProviderType::EMAIL, $request->boolean('remember_device'));
        admin_toastr(trans('admin.login_successful'));

        return redirect(admin_url(''));
    }

    /**
     * Whether the user has a code by mail that is still good.
     */
    public static function hasValidCode(LoginUser $user): bool
    {
        return \DB::table(SystemTableName::EMAIL_CODE_VERIFY)
            ->where('login_user_id', $user->id)
            ->where('verify_type', '2factor_email')
            ->where('valid_period_datetime', '>', Carbon::now())
            ->exists();
    }

    /**
     * A code sent from the page (shown, or "send the code again"), at most once in
     * SEND_INTERVAL_SECONDS for a user.
     *
     * @return int 0: sent; else the seconds to wait
     */
    public function sendFromPage(LoginUser $user): int
    {
        $limiter = app(RateLimiter::class);
        $key = static::sendKey($user->id);
        if ($limiter->tooManyAttempts($key, 1)) {
            return max(1, intval($limiter->availableIn($key)));
        }
        $this->insertVerify();
        return 0;
    }

    /**
     * The key of the limit of the codes sent for a user.
     *
     * @param int|string $id
     */
    public static function sendKey($id): string
    {
        return 'exment_2factor_send|' . $id;
    }

    // @phpstan-ignore-next-line
    public function insertVerify()
    {
        $loginuser = \Admin::user();
        // counted for the limit of "send the code again" (the code at the login too)
        $user = \Exment::user();
        if ($user instanceof LoginUser) {
            app(RateLimiter::class)->hit(static::sendKey($user->id), static::SEND_INTERVAL_SECONDS);
        }

        // set 2factor params
        $verify_code = random_int(100000, 999999);
        // the value of the screen, else .env (an int: Carbon 3 refuses a string)
        $valid_period_datetime = Carbon::now()->addMinutes(Auth2factorSettings::validPeriod());

        // send verify
        if (!Auth2factorService::addAndSendVerify('email', $verify_code, $valid_period_datetime, MailKeyName::VERIFY_2FACTOR, [
            'verify_code' => $verify_code,
            'valid_period_datetime' => $valid_period_datetime->format('Y/m/d H:i'),
        ])) {
            // show warning message
            admin_warning(exmtrans('error.header'), exmtrans('error.mailsend_failed'));
        }
    }

    /**
     * The key of the failed attempts. It is the user who passed the password,
     * not a value of the request: a value the client sends could be changed
     * on every try, and then the limit would never be reached.
     */
    protected function throttleKey(\Illuminate\Http\Request $request): string
    {
        $loginuser = \Admin::user();
        return \Exceedone\Exment\Auth\LoginLockout::twoFactorKey($loginuser ? $loginuser->id : \Exceedone\Exment\Services\IpAddress::limiterKey($request->ip()));
    }

    /**
     * Get the login username to be used by the controller.
     *
     * @return string
     */
    protected function username()
    {
        return 'username';
    }
}
