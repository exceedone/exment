<?php

namespace Exceedone\Exment\Services\Auth2factor\Providers;

use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Services\Auth2factor\Auth2factorSettings;
use Exceedone\Exment\Auth\ThrottlesLogins;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Controllers\AuthTrait;
use Carbon\Carbon;

/**
 * For login controller 2 factor
 */
class Email
{
    use AuthTrait;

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
        return view('exment::auth.2factor.2factor-email', $this->getLoginPageData([
            'email_send_verify' => exmtrans('2factor.message.email_send_verify', Auth2factorSettings::validPeriod())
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

    // @phpstan-ignore-next-line
    public function insertVerify()
    {
        $loginuser = \Admin::user();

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
