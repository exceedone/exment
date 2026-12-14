<?php

namespace Exceedone\Exment\Services\Installer;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Login\PasswordPolicy;
use Exceedone\Exment\Services\SystemRequire\Security\SecurityCheck;
use Exceedone\Exment\Services\SystemRequire\Tuning\AutoTuning;
use Exceedone\Exment\Model\ValueWriter;
use Exceedone\Exment\Services\EnvService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 *
 */
class InitializeForm
{
    use EnvTrait;
    use InitializeFormTrait;

    // @phpstan-ignore-next-line
    public function index()
    {
        $form = $this->getInitializeForm('initialize', true);
        $form->action(admin_url('initialize'));
        $form->disablePjax();
        $form->attribute(['class' => 'form-horizontal click_disabled_submit']);

        // ID and password --------------------------------------------------
        $form->exmheader(exmtrans('system.administrator'))->hr();
        $form->text('user_code', exmtrans('user.user_code'))->required()->help(exmtrans('common.help_code'));
        $form->text('user_name', exmtrans('user.user_name'))->required()->help(exmtrans('user.help.user_name'));
        $form->text('email', exmtrans('user.email'))->required()->help(exmtrans('user.help.email'));
        $form->password('password', exmtrans('user.password'))->required()->help(\Exment::get_password_help());
        $form->password('password_confirmation', exmtrans('user.password_confirmation'))->required();

        // the tuning Exment can do by itself: chosen here, done after the setup is saved
        $autoItems = (new AutoTuning(true))->available();
        if (count($autoItems) > 0) {
            $form->exmheader(exmtrans('tuning.install_header'))->hr();
            $form->checkbox('auto_tuning', exmtrans('tuning.auto.header'))
                ->options($autoItems)
                ->default(array_keys($autoItems))
                // the config cache keeps .env as it was: a change by hand needs config:clear
                ->help(exmtrans('tuning.auto.install_help') . (isset($autoItems['config_cache']) ? ' ' . exmtrans('tuning.auto.config_cache_help') : ''));
        }

        // the features that install a set of tables (as sales): chosen here, installed after the setup is saved
        $packs = $this->featurePackOptions();
        if (count($packs) > 0) {
            $form->exmheader(exmtrans('feature.pack_install_header'))->hr();
            $form->checkbox('feature_packs', exmtrans('feature.pack_install_label'))
                ->options($packs)
                ->help(exmtrans('feature.pack_install_help'));
        }
        return view('exment::initialize.content', [
            'content'=> $form->render(),
            'header' => exmtrans('system.initialize_header'),
            'description' => exmtrans('system.initialize_description'),
        ]);
    }

    // @phpstan-ignore-next-line
    public function post()
    {
        $request = request();

        try {
            \DB::beginTransaction();

            $result = $this->postInitializeForm($request, 'initialize', true, true);
            if ($result instanceof \Illuminate\Http\RedirectResponse) {
                // close the transaction before leaving, so nothing else in this request
                // (a database session write, for one) runs inside an open transaction
                DB::rollback();
                return $result;
            }

            // add user table
            // A half-installed tenant (migrated but never seeded) has no "user" table
            // definition yet — fail with guidance instead of a fatal on null.
            $userTable = CustomTable::getEloquent(SystemTableName::USER);
            if (is_null($userTable)) {
                DB::rollback();
                return back()->withErrors([
                    'initialize_error' => exmtrans('install.error.system_not_installed'),
                ]);
            }
            $user = $userTable->getValueModel();
            ValueWriter::replace($user, [
                'user_code' => $request->get('user_code'),
                'user_name' => $request->get('user_name'),
                'email' => $request->get('email'),
            ]);
            $user->saveOrFail();
            // add login_user table
            $loginuser = new LoginUser();
            $loginuser->base_user_id = $user->getUserId();
            $loginuser->password = $request->get('password');
            $loginuser->saveOrFail();
            // add system role
            System::system_admin_users([$user->getUserId()]);

            // the recommended password policy for a new site (EXMENT_PASSWORD_POLICY_NEW_SITE)
            PasswordPolicy::applyNewSite();

            // add system initialized flg.
            System::initialized(1);

            // write env: initialized, production, .env not readable by others
            try {
                AutoTuning::installedEnv();
            }
            // if cannot write, nothing do
            catch (\Exception $ex) {
            } catch (\Throwable $ex) {
            }
            InstalledState::markInstalled();

            \DB::commit();

            // the tuning chosen on the screen; a failure does not stop the setup (it is logged)
            try {
                (new AutoTuning(true))->apply((array) $request->get('auto_tuning', []), intval($loginuser->id));
            } catch (\Throwable $ex) {
                \Log::error($ex);
            }

            // the features chosen on the screen (as sales): a failure does not stop the setup
            // (it is logged, and the feature can be turned on later in Feature management)
            $failedPacks = [];
            try {
                $failedPacks = FeaturePacks::installChosen($request->get('feature_packs', []));
            } catch (\Throwable $ex) {
                \Log::error($ex);
            }

            admin_toastr(trans('admin.save_succeeded'));
            if (count($failedPacks) > 0) {
                admin_toastr(exmtrans('feature.pack_failed', ['name' => esc_html(implode(', ', $failedPacks))]), 'error');
            }
            $this->guard()->login($loginuser);

            // set session for 2factor
            \Exceedone\Exment\Services\Auth2factor\Auth2factorService::markSession();

            // the security check (ISS02833): something of a high risk opens its page (with
            // the fixes); the rest (two-step sign-in...) is told on the dashboard
            try {
                $after = (new SecurityCheck())->afterInitialize();
                if ($after['page']) {
                    admin_toastr(exmtrans('security_check.after_initialize_high', ['count' => $after['high']]), 'warning');
                    return redirect(admin_url('security_check'));
                }
                if ($after['other'] > 0) {
                    admin_warning(
                        exmtrans('security_check.header'),
                        admin_html_message(e(exmtrans('security_check.after_initialize', ['count' => $after['other']]))
                            . ' <a href="' . e(admin_url('security_check')) . '">' . e(exmtrans('security_check.open')) . '</a>')
                    );
                }
            } catch (\Throwable $ex) {
                \Log::error($ex);
            }

            return redirect(admin_url('/'));
        } catch (InvalidZipEntryException $exception) {
            // a refused template zip is a bad upload, not a crash. roll back here, where
            // the transaction was opened, then show the reason under the file field.
            // without this the installer would swallow it below and answer with a blank page.
            DB::rollback();
            return back()->withInput()->withErrors(['upload_template' => $exception->getMessage()]);
        } catch (\Throwable $exception) {
            // \Throwable, not \Exception: a TypeError/Error here must roll back and show
            // the friendly message too, not white-screen. Keep the cause in the log.
            DB::rollback();
            \Log::error($exception);
            return back()->withErrors([
                'initialize_error' => exmtrans('install.error.initialize_error'),
            ]);
        }
    }

    /**
     * The features with a pack the new site may turn on (the server may keep some off).
     *
     * @return array<string, string> the key => the question ("Use Sales (CRM / SFA)?")
     */
    public function featurePackOptions(): array
    {
        $options = [];
        try {
            foreach (FeaturePacks::keys() as $key) {
                if (!Features::locked($key)) {
                    $options[$key] = exmtrans('feature.pack_install_question', ['name' => Features::label($key)]);
                }
            }
        } catch (\Throwable $ex) {
            \Log::warning('[Exment] the features of the setup: ' . $ex->getMessage());
        }
        return $options;
    }

    // @phpstan-ignore-next-line
    protected function guard()
    {
        return Auth::guard('admin');
    }
}
