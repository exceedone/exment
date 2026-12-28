<?php

namespace Exceedone\Exment\Services\Installer;

use Exceedone\Exment\Enums\InitializeStatus;

/**
 *
 */
class InstallingForm
{
    use EnvTrait;

    // @phpstan-ignore-next-line
    public function index()
    {
        return view('exment::install.installing');
    }

    // @phpstan-ignore-next-line
    public function post()
    {
        // the installer does not run again on an installed site
        InstalledState::refuseIfInstalled();

        try {
            $inputs = [
                'APP_DEBUG' => boolval(request()->get('APP_DEBUG')) ? 'true' : 'false'
            ];
            $this->setEnv($inputs);
            InstallService::forgetInputParams();
        } catch (\Exception $ex) {
            return back()->withInput()->withErrors([
                'install_error' => exmtrans('install.error.cannot_write_env'),
            ]);
        }

        // --force: also on a site whose APP_ENV is production, where it would otherwise ask
        \Artisan::call('key:generate', ['--force' => true]);
        \Artisan::call('passport:keys');
        \Artisan::call('exment:install');

        InstallService::setInitializeStatus(InitializeStatus::INSTALLING);

        admin_toastr(exmtrans('install.help.install_success'));
        return redirect(admin_url('initialize'));
    }
}
