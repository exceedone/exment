<?php

namespace Exceedone\Exment\Services\Installer;

use Exceedone\Exment\Enums\InitializeStatus;
use Exceedone\Exment\Enums\SystemLocale;
use Exceedone\Exment\Enums\Timezone;

/**
 *
 */
class LangForm
{
    use EnvTrait;

    // @phpstan-ignore-next-line
    public function index()
    {
        if (!session()->has('_exment_assets_published')) {
            \Artisan::call('exment:publish');
            session(['_exment_assets_published' => true]);
        }

        return view('exment::install.lang', [
            'locale_options' => SystemLocale::getLocaleOptions(),
            'timezone_options' => Timezone::TIMEZONE,
            'locale_default' => config('exment.default_locale', 'ja'),
            'timezone_default' => config('exment.default_timezone', 'Asia_Tokyo'),
            'setup_token_required' => SetupToken::required(),
        ]);
    }

    // @phpstan-ignore-next-line
    public function post()
    {
        // the installer does not run again on an installed site
        InstalledState::refuseIfInstalled();

        $request = request();

        $rules = [
            'locale' => 'required',
        ];

        $validation = \Validator::make($request->all(), $rules);
        if ($validation->fails()) {
            return back()->withInput($request->except('setup_token'))->withErrors($validation);
        }

        // the one-time setup token, when the server asks for it (it is never shown back)
        if (SetupToken::required()) {
            if (!SetupToken::matches(strval($request->get('setup_token', '')), SetupToken::expectedHash())) {
                \Log::warning('Exment install: a wrong setup token was entered.');
                return back()->withInput($request->except('setup_token'))->withErrors([
                    'setup_token' => exmtrans('install.setup_token.wrong'),
                ]);
            }
            SetupToken::pass();
        }

        $inputs = [
            'APP_LOCALE' => $request->get('locale'),
            'APP_TIMEZONE' => str_replace('_', '/', $request->get('timezone')),
        ];

        // try {
        //     $this->setEnv($inputs);
        // } catch (\Exception $ex) {
        //     return back()->withInput()->withErrors([
        //         'common_error' => exmtrans('install.error.cannot_write_env'),
        //     ]);
        // }

        InstallService::setInputParams($inputs);
        InstallService::setInitializeStatus(InitializeStatus::LANG);

        return redirect(admin_url('install'));
    }
}
