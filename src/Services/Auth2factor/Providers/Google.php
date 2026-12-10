<?php

namespace Exceedone\Exment\Services\Auth2factor\Providers;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Auth\ThrottlesLogins;
use Exceedone\Exment\Controllers\AuthTrait;
use PragmaRX\Google2FA\Google2FA;
use Carbon\Carbon;

/**
 * For login 2 factor
 */
class Google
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
        $loginUser = \Admin::user();

        // if not available, send email
        if (!boolval($loginUser->auth2fa_available)) {
            return view('exment::auth.2factor.2factor-google-email', $this->getLoginPageData([
                'message_available' => exmtrans('2factor.message.google.message_available')
            ]));
        }

        return view('exment::auth.2factor.2factor-google-verify', $this->getLoginPageData());
    }

    /**
     * Handle index
     *
     * @return mixed
     */
    public function sendmail()
    {
        $loginuser = \Admin::user();

        // one mail in a while (the page opened again sends no other): the link of the mail sent before is still valid
        $exmentUser = \Exment::user();
        if ($exmentUser instanceof \Exceedone\Exment\Model\LoginUser && !Auth2factorService::enrollMailAllowed($exmentUser, 'google')) {
            session()->now('status', Auth2factorService::enrollMailWaitMessage($exmentUser, 'google'));
            return view('exment::auth.2factor.2factor-google-email-sended', $this->getLoginPageData());
        }

        // set 2factor params
        $verify_code = str_random(32);
        $valid_period_datetime = Carbon::now()->addMinutes(60);
        $register_url = admin_urls('auth-2factor', 'google', 'register?code=' . $verify_code);

        // send verify
        if (!Auth2factorService::addAndSendVerify('google', $verify_code, $valid_period_datetime, 'verify_2factor_google', [
            '2factor_google_register_url' => $register_url,
            'valid_period_datetime' => $valid_period_datetime->format('Y/m/d H:i'),
        ])) {
            // show warning message
            admin_warning(exmtrans('error.header'), exmtrans('error.mailsend_failed'));
        }

        return view('exment::auth.2factor.2factor-google-email-sended', $this->getLoginPageData());
    }

    /**
     * Handle verify posting
     *
     * @return mixed
     */
    public function register()
    {
        $request = request();

        // If the class is using the ThrottlesLogins trait, we can automatically throttle
        // the login attempts for this application. We'll key this by the username and
        // the IP address of the client making these requests into this application.
        if ($this->throttle && $this->hasTooManyLoginAttempts($request)) {
            $this->fireLockoutEvent($request);

            return $this->redirectLockoutResponse($request, 'verify_code');
        }

        $verify_code = $request->get('code');
        $loginuser = \Admin::user();

        if (!Auth2factorService::verifyCode('google', $verify_code)) {
            $this->incrementLoginAttempts($request);

            // error
            return redirect()->back()
                ->withErrors(['code' => '']);
        }

        $g2fa = $this->getG2fa();

        // a key kept that no key reads now (APP_KEY or the keys of the columns changed, ISS00152): the
        // registration (with the code of the mail) makes a new one: the setting made again
        $key = isset($loginuser->auth2fa_key) ? \Exceedone\Exment\Services\Encryption\Secrets::decrypt($loginuser->auth2fa_key) : null;
        if (is_nullorempty($key)) {
            // Create SecretKey
            $key = $g2fa->generateSecretKey();

            // with the keys of the columns when the site has them (ISS00152)
            $loginuser->auth2fa_key = \Exceedone\Exment\Services\Encryption\Secrets::encrypt(strval($key));
            $loginuser->auth2fa_available = false;
            $loginuser->save();
        }
        $key = strval($key);

        $qrUrl = $g2fa->getQRCodeUrl(
            System::site_name(),
            $loginuser->email,
            $key
        );
        $qrSrc = base64_encode(\Exceedone\Exment\Facades\QrCodeFacade::format('png')->size(200)->generate($qrUrl));

        // android and iphone url
        $urlAndroid = 'https://play.google.com/store/apps/details?id=com.google.android.apps.authenticator2';
        $urlIphone = 'https://apps.apple.com/jp/app/google-authenticator/id388497605';

        $qrSrcAndroid = base64_encode(\Exceedone\Exment\Facades\QrCodeFacade::format('png')->size(100)->generate($urlAndroid));
        $qrSrcIphone = base64_encode(\Exceedone\Exment\Facades\QrCodeFacade::format('png')->size(100)->generate($urlIphone));

        return view('exment::auth.2factor.2factor-google-register', $this->getLoginPageData([
            'qrSrc' => $qrSrc,
            'qrSrcAndroid' => $qrSrcAndroid,
            'qrSrcIphone' => $qrSrcIphone,
            'urlAndroid' => $urlAndroid,
            'urlIphone' => $urlIphone,
            'code' => $verify_code,
            'key' => $key,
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
        $g2fa = $this->getG2fa();
        $loginuser = \Admin::user();
        $key = \Exceedone\Exment\Services\Encryption\Secrets::decrypt($loginuser->auth2fa_key);

        // the key not read (APP_KEY or the keys of the columns changed, ISS00152): never checked with
        // an empty key; the user asks for the setting to be made again, the administrators are told
        if (is_nullorempty($key)) {
            $this->incrementLoginAttempts($request);
            \Exceedone\Exment\Services\LogManagement\LoginRecorder::twoFactorFailed($loginuser);
            static::tellKeyUnreadable($loginuser);
            return back()->withInput()->withErrors([
                'verify_code' => exmtrans('2factor.message.key_unreadable'),
            ]);
        }

        // validation google 2fa
        if (!$g2fa->verifyKey($key, $verify_code, 5)) {
            $this->incrementLoginAttempts($request);
            \Exceedone\Exment\Services\LogManagement\LoginRecorder::twoFactorFailed($loginuser);

            return back()->withInput()->withErrors([
                'verify_code' => exmtrans('2factor.message.verify_failed')
            ]);
        }

        if (!boolval($loginuser->auth2fa_available)) {
            $loginuser->auth2fa_available = true;
            $loginuser->save();
        }

        // get from database
        if ($request->has('code')) {
            Auth2factorService::verifyCode('google', $request->get('code'), true);
        }

        // the right code: the wrong tries before it are not counted any more
        $this->clearLoginAttempts($request);

        // set session for 2factor; the browser remembered when the user asked for it
        Auth2factorService::completeVerification($loginuser, \Exceedone\Exment\Enums\Login2FactorProviderType::GOOGLE, $request->boolean('remember_device'));
        admin_toastr(trans('admin.login_successful'));

        return redirect(admin_url(''));
    }

    // @phpstan-ignore-next-line
    public function insertVerify()
    {
    }

    /**
     * The system administrators told that the key of the 2-step verification of a user is not read
     * (once a day for a user).
     *
     * @param mixed $loginuser
     */
    protected static function tellKeyUnreadable($loginuser): void
    {
        try {
            if (!\Cache::add('exment_2fa_key_unreadable_' . $loginuser->id, true, 86400)) {
                return;
            }
            $name = strval(optional($loginuser->base_user)->getValue('user_name') ?? $loginuser->login_user_id ?? $loginuser->id);
            foreach (array_map('intval', (array)(System::system_admin_users() ?? [])) as $adminId) {
                $navbar = new \Exceedone\Exment\Model\NotifyNavbar();
                $navbar->fill([
                    'notify_id' => 0,
                    'target_user_id' => $adminId,
                    'notify_subject' => mb_substr(strval(exmtrans('2factor.message.key_unreadable_subject')), 0, 200),
                    'notify_body' => strval(exmtrans('2factor.message.key_unreadable_body', ['user' => $name])),
                    'trigger_user_id' => null,
                ]);
                $navbar->save();
            }
        } catch (\Throwable $e) {
            \Log::warning('[2factor] the administrators were not told: ' . get_class($e));
        }
    }

    // @phpstan-ignore-next-line
    protected function getG2fa()
    {
        $g2fa = new Google2FA();
        return $g2fa;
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
