<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Widgets\Box;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;
use Exceedone\Exment\Form\Tools;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Enums;
use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\Login2FactorProviderType;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Exceptions\SsoLoginErrorException;
use Exceedone\Exment\Services\Installer\InitializeFormTrait;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Services\Auth2factor\Auth2factorSettings;
use Exceedone\Exment\Services\Auth2factor\RememberedDevices;
use Exceedone\Exment\Services\Login\LoginService;
use Exceedone\Exment\Services\Login as LoginServiceBase;
use ExmentAdminCore\Admin\Layout\Content;
use Carbon\Carbon;
use Exceedone\Exment\Exceptions\NoMailTemplateException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class LoginSettingController extends AdminControllerBase
{
    /** The most minutes a code by mail may be good (a day). */
    public const MAX_2FACTOR_VALID_PERIOD = 1440;
    /** The most days of the grace period and of a remembered browser. */
    public const MAX_2FACTOR_DAYS = 365;

    use HasResourceActions;
    use InitializeFormTrait;

    public function __construct()
    {
        $this->setPageInfo(exmtrans("login.header"), exmtrans("login.header"), exmtrans("login.description"), 'fa-sign-in');
    }

    /**
     * Index interface.
     *
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $content = $this->AdminContent($content);

        $content->row($this->grid());
        $content->row($this->globalSettingBox($request));

        // 2factor box
        if (Auth2factorSettings::configurable()) {
            $form = $this->get2factorSettingForm();
            $content->row(new Box(exmtrans("2factor.2factor"), $form->render()));
        } else {
            // off on the server (.env EXMENT_LOGIN_USE_2FACTOR): say so, the page alone cannot turn it on
            $content->row(new Box(exmtrans("2factor.2factor"), '<p class="exment-2factor-env-off">' . esc_html(exmtrans('2factor.env_off')) . '</p>'));
        }

        return $content;
    }

    /**
     * Make a grid builder.
     *
     * @return Grid
     */
    protected function grid()
    {
        $grid = new Grid(new LoginSetting());
        $grid->column('login_type', exmtrans('login.login_type'))->display(function ($v) {
            $enum = LoginType::getEnum($v);
            return $enum ? $enum->transKey('login.login_type_options') : null;
        });
        $grid->column('login_view_name', exmtrans('login.login_view_name'));
        $grid->column('active_flg', exmtrans("plugin.active_flg"))->display(function ($active_flg) {
            return \Exment::getTrueMark($active_flg);
        })->escape(false);

        $grid->filter(function ($filter) {
            $filter->disableIdFilter();

            $filter->equal('login_type', exmtrans("login.login_type"))->select(LoginType::transArrayFilter('login.login_type_options', LoginType::SETTING()));
            $filter->like('login_view_name', exmtrans("login.login_view_name"));
            $filter->like('active_flg', exmtrans("plugin.active_flg"))->radio(\Exment::getYesNoAllOption());
        });

        $grid->disableExport();
        // no setting yet: say so, not "0 of 0, - to -"
        if (!LoginSetting::query()->exists()) {
            $grid->disablePagination();
            $grid->header(function () {
                return '<p class="text-muted mb-0 exm-login-setting-empty">' . esc_html(exmtrans('login.no_setting')) . '</p>';
            });
        }
        $grid->actions(function (Grid\Displayers\Actions $actions) {
            $actions->disableView();
            // demo mode: these settings are refused
            if (DemoMode::enabled()) {
                $actions->disableEdit();
                $actions->disableDelete();
            }
        });
        if (DemoMode::enabled()) {
            $grid->disableCreateButton();
        }
        $grid->tools(function (Grid\Tools $tools) {
            $tools->prepend(new Tools\SystemChangePageMenu());
        });
        return $grid;
    }

    /**
     * Make a form builder.
     *
     * @return Form
     */
    // @phpstan-ignore-next-line
    protected function form($id = null)
    {
        $form = new Form(new LoginSetting());
        $login_setting = LoginSetting::getEloquent($id);

        $errors = $this->checkLibraries();

        $form->descriptionHtml(exmtrans('common.help.more_help'));

        $form->text('login_view_name', exmtrans('login.login_view_name'))->required();

        if (!isset($id)) {
            $form->radio('login_type', exmtrans('login.login_type'))->options(LoginType::transArrayFilter('login.login_type_options', LoginType::SETTING()))
                ->required()
                ->attribute(['data-filtertrigger' =>true])
                ->help(exmtrans('common.help.init_flg'));
        } else {
            $form->display('login_type_text', exmtrans('login.login_type'));
            $form->hidden('login_type');

            $form->display('active_flg', exmtrans("plugin.active_flg"))
            ->customFormat(function ($value) {
                return getYesNo($value);
            });
        }

        $form->embeds('options', exmtrans("login.options"), function (Form\EmbeddedForm $form) use ($login_setting, $errors) {
            $user_custom_columns = CustomTable::getEloquent(SystemTableName::USER)->custom_columns_cache;
            ///// toggle
            // if create or oauth
            if (!isset($login_setting) || $login_setting->login_type == LoginType::OAUTH) {
                LoginServiceBase\OAuth\OAuthService::setOAuthForm($form, $login_setting, $errors);
            }
            if (!isset($login_setting) || $login_setting->login_type == LoginType::SAML) {
                LoginServiceBase\Saml\SamlService::setSamlForm($form, $login_setting, $errors);
            }
            if (!isset($login_setting) || $login_setting->login_type == LoginType::LDAP) {
                LoginServiceBase\Ldap\LdapService::setLdapForm($form, $login_setting, $errors);
            }



            if (!isset($login_setting) || in_array($login_setting->login_type, [LoginType::SAML, LoginType::LDAP])) {
                $form->exmheader(exmtrans('login.mapping_setting'))->hr()
                ->attribute(['data-filter' => json_encode(['key' => 'login_type', 'parent' => 1, 'value' => [LoginType::SAML, LoginType::LDAP]])]);

                $form->descriptionHtml(exmtrans("login.help.mapping_description"))
                ->attribute(['data-filter' => json_encode(['key' => 'login_type', 'parent' => 1, 'value' => [LoginType::SAML, LoginType::LDAP]])]);

                // setting mapping list
                foreach ($user_custom_columns as $user_custom_column) {
                    $field = $form->text("mapping_column_{$user_custom_column->column_name}", $user_custom_column->column_view_name)
                        ->attribute(['data-filter' => json_encode(['key' => 'login_type', 'parent' => 1, 'value' => [LoginType::SAML, LoginType::LDAP]])]);

                    if ($user_custom_column->required) {
                        $field->required();
                    }
                }
            }


            $form->exmheader(exmtrans('login.user_setting'))->hr();

            // showing "user"'s Custom column and unique
            $form->select('mapping_user_column', exmtrans("login.mapping_user_column"))
            ->required()
            ->disableClear()
            ->help(exmtrans('login.help.mapping_user_column'))
            ->options(function ($column) use ($user_custom_columns) {
                return $user_custom_columns->filter(function ($custom_column) {
                    return boolval($custom_column->unique);
                })->pluck('column_view_name', 'column_name');
            })->default('email');

            $form->switchbool('sso_jit', exmtrans("login.sso_jit"))
            ->help(exmtrans("login.help.sso_jit"))
            ->default(false)
            ->attribute(['data-filtertrigger' =>true]);

            $form->multipleSelect('jit_rolegroups', exmtrans("role_group.header"))
            ->help(exmtrans('login.help.jit_rolegroups'))
            ->options(function ($option) {
                return RoleGroup::all()->pluck('role_group_view_name', 'id');
            })
            ->attribute(['data-filter' => json_encode(['key' => 'options_sso_jit', 'value' => '1'])]);

            $form->switchbool('update_user_info', exmtrans("login.update_user_info"))
            ->help(exmtrans("login.help.update_user_info"))
            ->default(false);

            // the avatar of the IdP (#1593): on, as before the setting
            $form->switchbool('get_avatar', exmtrans("login.get_avatar"))
            ->help(exmtrans("login.help.get_avatar"))
            ->default(true);


            $form->exmheader(exmtrans('login.login_button'))->hr();

            $form->text('login_button_label', exmtrans('login.login_button_label'))
            ->default(null)
            ->rules('max:30')
            ->help(exmtrans('login.help.login_button_label'));

            $form->icon('login_button_icon', exmtrans('login.login_button_icon'))
            ->default(null)
            ->help(exmtrans('login.help.login_button_icon'))
            ->attribute(['data-filter' => json_encode(['key' => 'login_type', 'parent' => 1, 'value' => [LoginType::SAML, LoginType::OAUTH]])]);

            $form->color('login_button_background_color', exmtrans('login.login_button_background_color'))
            ->default(null)
            ->help(exmtrans('login.help.login_button_background_color'));

            $form->color('login_button_background_color_hover', exmtrans('login.login_button_background_color_hover'))
            ->default(null)
            ->help(exmtrans('login.help.login_button_background_color_hover'));

            $form->color('login_button_font_color', exmtrans('login.login_button_font_color'))
            ->default(null)
            ->help(exmtrans('login.help.login_button_font_color'));

            $form->color('login_button_font_color_hover', exmtrans('login.login_button_font_color_hover'))
            ->default(null)
            ->help(exmtrans('login.help.login_button_font_color_hover'));

            // setting for each settings of login oauth. --------------------------------------------------
            // Form options area -- start
            $form->html('<div class="form_dynamic_options">')->plain();

            // get provider_name
            $request = request();
            $provider_name = null;
            if (isset($login_setting) && $login_setting->login_type == LoginType::OAUTH) {
                $provider_name = $login_setting->provider_name;
            } elseif ($request->get('login_type') == LoginType::OAUTH) {
                $provider_name = array_get($request->all(), 'options.oauth_provider_type') == 'other' ? array_get($request->all(), 'options.oauth_provider_name') : array_get($request->all(), 'options.oauth_provider_type');
            } elseif ($request->old('login_type') == LoginType::OAUTH) {
                // @phpstan-ignore-next-line
                $provider_name = array_get($request->old(), 'options.oauth_provider_type') == 'other' ? array_get($request->old(), 'options.oauth_provider_name') : array_get($request->old(), 'options.oauth_provider_type');
            }
            if (!is_nullorempty($provider_name)) {

                LoginServiceBase\OAuth\OAuthService::setLoginSettingForm($provider_name, $form);
            }
            // Form options area -- End
            $form->html('</div>')->plain();
        })->disableHeader();

        $form->disableReset();

        if (request()->has('test_callback') && session()->has(Define::SYSTEM_KEY_SESSION_SSO_TEST_MESSAGE)) {
            $form->hidden('logintest_modal')
            ->attribute(['data-widgetmodal_autoload' => route('exment.logintest_modal', ['id' => $id])]);
            $form->ignore('logintest_modal');
        }

        $form->tools(function (Form\Tools $tools) use ($login_setting) {
            $tools->append(new Tools\SystemChangePageMenu());

            if (isset($login_setting) && !is_null($className = $login_setting->getLoginServiceClassName())) {
                $tools->append(new Tools\ModalMenuButton(
                    route('exment.logintest_modal', ['id' => $login_setting->id]),
                    [
                        'label' => exmtrans('login.login_test'),
                        'button_class' => 'btn-success p-2',
                        'icon' => 'fa-check-circle',
                    ]
                ));

                $className::appendActivateSwalButton($tools, $login_setting);
            }
        });

        // Server-side "required" validation for OAuth options.
        // Field::required() in laravel-admin only adds the HTML5 "required" attribute
        // and the label asterisk; it does NOT add a validation rule (see Field::required()).
        // So the browser check can be removed via devtools and empty values get saved.
        // These fields are toggled by "login_type", so we validate conditionally here
        // (the embedded form validator can't see the top-level "login_type").
        $form->validatorSavingCallback(function ($input, $message, $form) {
            if (array_get($input, 'login_type') != LoginType::OAUTH) {
                return;
            }

            $rules = [
                'options.oauth_provider_type' => 'required',
                'options.oauth_client_id'     => 'required',
                'options.oauth_client_secret' => 'required',
            ];
            $attributes = [
                'options.oauth_provider_type' => exmtrans('login.oauth_provider_type'),
                'options.oauth_client_id'     => exmtrans('login.oauth_client_id'),
                'options.oauth_client_secret' => exmtrans('login.oauth_client_secret'),
            ];

            // "provider name" is required only when the provider type is "other".
            if (array_get($input, 'options.oauth_provider_type') == Enums\LoginProviderType::OTHER) {
                $rules['options.oauth_provider_name'] = 'required';
                $attributes['options.oauth_provider_name'] = exmtrans('login.oauth_provider_name');
            }

            $validator = \Validator::make($input, $rules, [], $attributes);
            if ($validator->fails()) {
                $message->merge($validator->errors());
            }
        });

        $form->saved(function (Form $form) {
            return redirect($this->getEditUrl($form->model()->id));
        });


        return $form;
    }



    /**
     * Checking library
     *
     * @return \Illuminate\Support\Collection
     */
    // @phpstan-ignore-next-line
    protected function checkLibraries()
    {
        $errors = [];
        if (!class_exists('\\Laravel\\Socialite\\SocialiteServiceProvider')) {
            $errors[] = LoginType::OAUTH();
        }

        // onelogin/php-saml (ISS00170: no more aacotroneo/laravel-saml2)
        if (!\Exceedone\Exment\Services\Login\Saml\SamlAuth::available()) {
            $errors[] = LoginType::SAML();
        }

        if (!LoginServiceBase\Ldap\LdapService::isLibraryInstalled()) {
            $errors[] = LoginType::LDAP();
        }

        /** @var Collection $collection */
        // @phpstan-ignore-next-line
        $collection =  collect($errors)->mapWithKeys(function ($error) {
            return [$error->getValue() => '<span class="red">' . exmtrans('login.message.not_install_library', [
                'name' => $error->transKey('login.login_type_options'),
                'url' => getManualUrl('login_'.$error->getValue()),
            ]) . '</span>'];
        });
        return $collection;
    }

    /**
     * Send data for global setting
     *
     * @param Request $request
     * @return Box
     */
    protected function globalSettingBox(Request $request)
    {
        $form = $this->globalSettingForm($request);
        $box = new Box(exmtrans('common.detail_setting'), $form);
        return $box;
    }


    /**
     * Get form for global setting
     *
     * @param Request $request
     * @return WidgetForm
     */
    protected function globalSettingForm(Request $request): WidgetForm
    {
        $values = System::get_system_values(['login']);
        // the limit of the failed sign-ins not set (0 as an int): empty, so the placeholder says
        // the value of the server that is used (a 0 in the box read as "no limit")
        foreach (['login_max_attempts', 'login_decay_minutes'] as $key) {
            if (intval($values[$key] ?? 0) <= 0) {
                $values[$key] = null;
            }
        }
        $form = new WidgetForm($values);
        $form->disableReset();
        $form->action(route('exment.postglobal'));


        $form->exmheader(exmtrans('system.password_policy'))->hr();
        $form->descriptionHtml(exmtrans("system.help.password_policy"));

        $form->switchbool('complex_password', exmtrans("system.complex_password"))
            ->help(exmtrans("system.help.complex_password"));

        $form->number('password_expiration_days', exmtrans("system.password_expiration_days"))
            ->default(0)
            ->between(0, 999)
            ->help(exmtrans("system.help.password_expiration_days"));

        $form->switchbool('first_change_password', exmtrans("system.first_change_password"))
            ->help(exmtrans("system.help.first_change_password"));

        $form->number('password_history_cnt', exmtrans("system.password_history_cnt"))
            ->default(0)
            ->between(0, 20)
            ->help(exmtrans("system.help.password_history_cnt"));

        // a notice of a login from a new IP address (ISS00104)
        // the limit of the failed sign-ins (ISS00441): empty = .env as before; a SaaS may keep it on the server
        if (\Exceedone\Exment\Services\Login\LoginThrottle::settingEnabled()) {
            $form->exmheader(exmtrans('login.throttle_header'))->hr();
            $form->number('login_max_attempts', exmtrans('login.login_max_attempts'))
                ->min(0)
                ->max(\Exceedone\Exment\Services\Login\LoginThrottle::MAX_ATTEMPTS)
                ->rules('nullable|integer|min:0|max:' . \Exceedone\Exment\Services\Login\LoginThrottle::MAX_ATTEMPTS)
                ->attribute(['placeholder' => strval(exmtrans('login.server_value', ['value' => intval(config('exment.max_attempts', 5))]))])
                ->defaultEmpty()
                ->setFieldWidth(200)
                ->help(exmtrans('login.help.login_max_attempts', ['min' => \Exceedone\Exment\Services\Login\LoginThrottle::MIN_ATTEMPTS, 'max' => \Exceedone\Exment\Services\Login\LoginThrottle::MAX_ATTEMPTS, 'now' => \Exceedone\Exment\Services\Login\LoginThrottle::maxAttempts()]));
            $form->number('login_decay_minutes', exmtrans('login.login_decay_minutes'))
                ->min(0)
                ->max(\Exceedone\Exment\Services\Login\LoginThrottle::MAX_MINUTES)
                ->rules('nullable|integer|min:0|max:' . \Exceedone\Exment\Services\Login\LoginThrottle::MAX_MINUTES)
                ->attribute(['placeholder' => strval(exmtrans('login.server_value', ['value' => intval(config('exment.decay_minutes', 60))]))])
                ->defaultEmpty()
                ->setFieldWidth(200)
                ->help(exmtrans('login.help.login_decay_minutes', ['min' => \Exceedone\Exment\Services\Login\LoginThrottle::MIN_MINUTES, 'max' => \Exceedone\Exment\Services\Login\LoginThrottle::MAX_MINUTES, 'now' => \Exceedone\Exment\Services\Login\LoginThrottle::decayMinutes()]));
        }

        $form->exmheader(exmtrans('login.new_ip_header'))->hr();

        $form->switchbool('login_notify_new_ip', exmtrans('login.login_notify_new_ip'))
            ->help(exmtrans('login.help.login_notify_new_ip', ['days' => \Exceedone\Exment\Services\LogManagement\LoginHistory::NEW_IP_DAYS]))
            ->attribute(['data-filtertrigger' => true]);

        $form->switchbool('login_notify_new_ip_mail', exmtrans('login.login_notify_new_ip_mail'))
            ->help(exmtrans('login.help.login_notify_new_ip_mail'))
            ->attribute(['data-filter' => json_encode(['key' => 'login_notify_new_ip', 'value' => '1'])]);

        $form->exmheader(exmtrans('system.login_page_view'))->hr();

        $form->color('login_background_color', exmtrans('system.login_background_color'))
            ->default(null)
            ->help(exmtrans('system.help.login_background_color'));

        $fileOption = array_merge(
            Define::FILE_OPTION(),
            [
                'showPreview' => true,
                'deleteUrl' => admin_urls('system', 'filedelete'),
                'deleteExtraData'      => [
                    '_token'           => csrf_token(),
                    '_method'          => 'PUT',
                    'delete_flg'       => 'login_page_image'
                ]
            ]
        );
        $form->image('login_page_image', exmtrans("system.login_page_image"))
            ->help(exmtrans("system.help.login_page_image"))
            ->options($fileOption)
            ->removable()
            ->attribute(['accept' => "image/*"])
        ;

        $form->select('login_page_image_type', exmtrans("system.login_page_image_type"))
            ->help(exmtrans("system.help.login_page_image_type"))
            ->disableClear()
            ->options(Enums\LoginBgImageType::transArray('system.login_page_image_type_options'))
        ;


        if (!is_nullorempty(LoginSetting::getAllSettings())) {
            $form->exmheader(exmtrans('login.sso_setting'))->hr();

            $form->switchbool('show_default_login_provider', exmtrans("login.show_default_login_provider"))
                ->help(exmtrans("login.help.show_default_login_provider"))
                ->attribute(['data-filtertrigger' => true]);

            $form->switchbool('sso_redirect_force', exmtrans("login.sso_redirect_force"))
                ->help(exmtrans("login.help.sso_redirect_force"))
                ->attribute(['data-filter' => json_encode(['key' => 'show_default_login_provider', 'value' => '0'])]);

            $form->textarea('sso_accept_mail_domain', exmtrans('login.sso_accept_mail_domain'))
                ->help(exmtrans("login.help.sso_accept_mail_domain"))
                ->rows(3)
            ;
        }

        return $form;
    }

    /**
     * Send data for global setting
     *
     * @param Request $request
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|true
     * @throws \Throwable
     */
    public function postGlobal(Request $request)
    {
        // validation
        $form = $this->globalSettingForm($request);
        if (($response = $form->validateRedirect($request)) instanceof \Illuminate\Http\RedirectResponse) {
            return $response;
        }

        DB::beginTransaction();
        try {
            $result = $this->postInitializeForm($request, ['login'], false, false);
            if ($result instanceof \Illuminate\Http\RedirectResponse) {
                // close the transaction before leaving, so nothing else in this request
                // (a database session write, for one) runs inside an open transaction
                DB::rollback();
                return $result;
            }

            DB::commit();

            admin_toastr(trans('admin.save_succeeded'));

            return redirect(route('exment.login_setting.index'));
        } catch (InvalidZipEntryException $exception) {
            // a refused template zip is a bad upload, not a crash. roll back here, where
            // the transaction was opened, then show the reason under the file field.
            DB::rollback();
            return back()->withInput()->withErrors(['upload_template' => $exception->getMessage()]);
        } catch (\Exception $exception) {
            //TODO:error handling
            DB::rollback();
            throw $exception;
        }
    }

    /**
     * Showing login test modal
     *
     * @param Request $request
     * @param mixed $id
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function loginTestModal(Request $request, $id)
    {
        $login_setting = LoginSetting::getEloquent($id);

        $form = $login_setting->getLoginServiceClassName()::getTestForm($login_setting);
        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => exmtrans('login.login_test'),
            'showReset' => false,
            'showSubmit' => $login_setting->login_type == LoginType::LDAP,
        ]);
    }

    /**
     * execute login test for form
     *
     * @param Request $request
     * @param mixed $id
     * @return mixed
     */
    public function loginTestForm(Request $request, $id)
    {
        $login_setting = LoginSetting::getEloquent($id);

        return $login_setting->getLoginServiceClassName()::loginTest($request, $login_setting);
    }

    /**
     * execute login test for SSO
     *
     * @param Request $request
     * @param mixed $id
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function loginTestSso(Request $request, $id)
    {
        try {
            $login_setting = LoginSetting::getEloquent($id);

            return $login_setting->getLoginServiceClassName()::loginTest($request, $login_setting);
        } catch (SsoLoginErrorException $ex) {
            \Log::error($ex);

            session([Define::SYSTEM_KEY_SESSION_SSO_TEST_MESSAGE => $ex->getSsoAdminErrorMessage()]);

            return redirect($this->getEditUrl($id, true));

            // if error, redirect edit page
        } catch (\Exception $ex) {
            \Log::error($ex);

            list($result, $message, $adminMessage, $custom_login_user) = LoginService::getLoginResult(false, exmtrans('login.sso_provider_error'), [$ex]);
            session([Define::SYSTEM_KEY_SESSION_SSO_TEST_MESSAGE => $adminMessage]);

            return redirect($this->getEditUrl($id, true));

            // if error, redirect edit page
        }
    }

    /**
     * execute login test for callback
     *
     * @param Request $request
     * @param Content $content
     * @param mixed $id
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function loginTestCallback(Request $request, Content $content, $id)
    {
        try {
            $login_setting = LoginSetting::getEloquent($id);

            list($result, $message, $adminMessage, $custom_login_user) = $login_setting->getLoginServiceClassName()::loginCallback($request, $login_setting, true);
            session([Define::SYSTEM_KEY_SESSION_SSO_TEST_MESSAGE => $adminMessage]);

            return redirect($this->getEditUrl($id, true));
        } catch (\Exception $ex) {
            \Log::error($ex);

            list($result, $message, $adminMessage, $custom_login_user) = LoginService::getLoginResult(false, exmtrans('login.sso_provider_error'), [$ex]);
            session([Define::SYSTEM_KEY_SESSION_SSO_TEST_MESSAGE => $adminMessage]);

            return redirect($this->getEditUrl($id, true));
        }
    }


    // @phpstan-ignore-next-line
    protected function getEditUrl($id, $testCallback = false)
    {
        $uri = route('exment.login_setting.edit', ['id' => $id]);
        if (!$testCallback) {
            admin_toastr(trans('admin.save_succeeded'));
            return $uri;
        }
        return  $uri . '?' . http_build_query(['test_callback' => 1]);
    }

    /**
     * Active login setting
     *
     * @param Request $request
     * @param string|int|null $id
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function activate(Request $request, $id)
    {
        // @phpstan-ignore-next-line
        return $this->toggleActivate($request, $id, true);
    }

    /**
     * Deactive login setting
     *
     * @param Request $request
     * @param string|int|null $id
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function deactivate(Request $request, $id)
    {
        // @phpstan-ignore-next-line
        return $this->toggleActivate($request, $id, false);
    }

    /**
     * Toggle activate and deactivate
     *
     * @param Request $request
     * @param string $id
     * @param boolean $active_flg
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected function toggleActivate(Request $request, $id, bool $active_flg)
    {
        $login_setting = LoginSetting::getEloquent($id);
        $login_setting->active_flg = $active_flg;
        $login_setting->save();

        return getAjaxResponse([
            'result'  => true,
            'message' => trans('admin.update_succeeded'),
        ]);
    }

    /**
     * get 2factor setting box.
     *
     * @return WidgetForm
     */
    protected function get2factorSettingForm(): WidgetForm
    {
        $values = System::get_system_values(['2factor']);
        $required = Auth2factorSettings::required();
        if ($required) {
            $values['login_use_2factor'] = true;
        }
        $form = new WidgetForm($values);
        $form->action(route('exment.post2factor'));
        $form->disableReset();

        $form->descriptionHtml(exmtrans("2factor.message.description", getManualUrl('login_2factor_setting')));

        // required by the server (.env): shown as on, and not changed here
        $filter = $required ? [] : ['data-filter' => json_encode(['key' => 'login_use_2factor', 'value' => '1'])];
        if ($required) {
            $form->display('login_use_2factor_fixed', exmtrans("2factor.login_use_2factor"))
                ->default(exmtrans('2factor.required_fixed'))
                ->help(exmtrans('2factor.help.required_fixed'));
        } else {
            $form->switchbool('login_use_2factor', exmtrans("2factor.login_use_2factor"))
                ->help(exmtrans("2factor.help.login_use_2factor"))
                ->attribute(['data-filtertrigger' =>true]);
        }

        // Google Authenticator only when its library (pragmarx/google2fa) is installed
        $googleAvailable = \Exceedone\Exment\Services\Auth2factor\Auth2factorSettings::googleAvailable();
        $form->select('login_2factor_provider', exmtrans("2factor.login_2factor_provider"))
            ->options(\Exceedone\Exment\Services\Auth2factor\Auth2factorSettings::providerOptions())
            ->disableClear()
            ->default(Login2FactorProviderType::EMAIL)
            ->help(exmtrans("2factor.help.login_2factor_provider") . ($googleAvailable ? '' : ' ' . exmtrans("2factor.help.google_unavailable")))
            ->attribute($filter);

        // the minutes of the codes by mail: empty = .env (EXMENT_LOGIN_2FACTOR_VALID_PERIOD)
        // defaultEmpty: nothing stored is shown empty (not 0, which the rule min:1 refuses)
        $form->number('login_2factor_valid_period', exmtrans("2factor.login_2factor_valid_period"))
            ->defaultEmpty()
            ->min(1)
            ->max(static::MAX_2FACTOR_VALID_PERIOD)
            ->rules('nullable|integer|min:1|max:' . static::MAX_2FACTOR_VALID_PERIOD)
            ->help(exmtrans("2factor.help.login_2factor_valid_period", ['env' => intval(config('exment.login_2factor_valid_period', 10))]))
            ->attribute(array_merge($filter, ['placeholder' => strval(intval(config('exment.login_2factor_valid_period', 10)))]));

        // the days to put off the registration: empty = .env (EXMENT_LOGIN_2FACTOR_GRACE_DAYS), 0 = none
        // defaultEmpty: nothing stored is shown empty (.env), 0 only when it is saved as 0
        $form->number('login_2factor_grace_days', exmtrans("2factor.login_2factor_grace_days"))
            ->defaultEmpty()
            ->min(0)
            ->max(static::MAX_2FACTOR_DAYS)
            ->rules('nullable|integer|min:0|max:' . static::MAX_2FACTOR_DAYS)
            ->help(exmtrans("2factor.help.login_2factor_grace_days"))
            ->attribute(array_merge($filter, ['placeholder' => strval(intval(config('exment.login_2factor_grace_days', 0)))]));

        // the days a browser is remembered: 0 = not remembered
        $form->number('login_2factor_remember_days', exmtrans("2factor.login_2factor_remember_days"))
            ->default(0)
            ->min(0)
            ->max(static::MAX_2FACTOR_DAYS)
            ->rules('nullable|integer|min:0|max:' . static::MAX_2FACTOR_DAYS)
            ->help(exmtrans("2factor.help.login_2factor_remember_days"))
            ->attribute($filter);

        $form->ajaxButton('login_2factor_verify_button', exmtrans("2factor.submit_verify_code"))
            ->help(exmtrans("2factor.help.submit_verify_code"))
            ->url(route('exment.2factor_verify'))
            ->button_class('btn-sm btn-info')
            ->button_label(exmtrans('2factor.submit_verify_code'))
            ->attribute($filter);

        $form->text('login_2factor_verify_code', exmtrans("2factor.login_2factor_verify_code"))
            ->required()
            ->help(exmtrans("2factor.help.login_2factor_verify_code"))
            ->attribute($filter);

        return $form;
    }



    /**
     * Send data
     * @param Request $request
     */
    // @phpstan-ignore-next-line
    public function post2factor(Request $request)
    {
        $required = Auth2factorSettings::required();
        // as it is in the database now (not a value kept in the cache): the start is kept when it is turned on
        $wasOn = Auth2factorSettings::enabled(Auth2factorSettings::current());
        $oldProvider = strval(System::login_2factor_provider());
        $oldRememberDays = Auth2factorSettings::rememberDays();

        $login_2factor_verify_code = $request->get('login_2factor_verify_code');
        if ($required || boolval($request->get('login_use_2factor'))) {
            // check verifyCode
            if (!Auth2factorService::verifyCode('system', $login_2factor_verify_code)) {
                // error
                return back()->withInput()->withErrors([
                    'login_2factor_verify_code' => exmtrans('2factor.message.verify_failed')
                ]);
            }
        }

        // validation
        $form = $this->get2factorSettingForm();
        if (($response = $form->validateRedirect($request)) instanceof \Illuminate\Http\RedirectResponse) {
            return $response;
        }

        DB::beginTransaction();
        try {
            $inputs = $request->all(System::get_system_keys(['2factor']));

            // set system_key and value
            foreach ($inputs as $k => $input) {
                // required by the server: the switch of the screen is not changed
                if ($k === 'login_use_2factor' && $required) {
                    continue;
                }
                // a number left empty: the value of .env (not 0)
                if (in_array($k, ['login_2factor_valid_period', 'login_2factor_grace_days', 'login_2factor_remember_days'], true) && ($input === '' || is_null($input))) {
                    $input = $k === 'login_2factor_remember_days' ? 0 : null;
                }
                System::{$k}($input);
            }
            System::clearCache();

            // the start of the grace period: when it is turned on; none when it is off
            $isOn = Auth2factorSettings::enabled(Auth2factorSettings::current());
            if (!$wasOn && $isOn) {
                System::login_2factor_started_at(Carbon::now());
                // the administrator passed the code of the system just now: not asked again;
                // the other sessions are asked (their time is before the start)
                Auth2factorService::markSession();
            } elseif ($wasOn && !$isOn) {
                System::login_2factor_started_at(null);
            }

            // the remembered browsers forgotten: turned off or on, another provider, not remembered any more
            $newRememberDays = intval(System::login_2factor_remember_days() ?? 0);
            if ($wasOn !== $isOn || $oldProvider !== strval(System::login_2factor_provider()) || ($oldRememberDays > 0 && $newRememberDays <= 0)) {
                RememberedDevices::forgetAll();
            }

            DB::commit();
            System::clearCache();

            if (isset($login_2factor_verify_code)) {
                Auth2factorService::deleteCode('system', $login_2factor_verify_code);
            }

            admin_toastr(trans('admin.save_succeeded'));

            return redirect(admin_url('login_setting'));
        } catch (\Exception $exception) {
            //TODO:error handling
            DB::rollback();
            throw $exception;
        }
    }

    /**
     * 2factor verify
     *
     * @return \Symfony\Component\HttpFoundation\Response
     * @throws \Exception
     */
    public function auth_2factor_verify()
    {
        $loginuser = \Admin::user();

        // set 2factor params
        $verify_code = random_int(100000, 999999);
        $valid_period_datetime = Carbon::now()->addMinutes(60);

        // send verify
        try {
            if (!Auth2factorService::addAndSendVerify('system', $verify_code, $valid_period_datetime, MailKeyName::VERIFY_2FACTOR_SYSTEM, [
                'verify_code' => $verify_code,
                'valid_period_datetime' => $valid_period_datetime->format('Y/m/d H:i'),
            ])) {
                // show warning message
                return getAjaxResponse([
                    'result'  => false,
                    'toastr' => exmtrans('error.mailsend_failed'),
                    'reload' => false,
                ]);
            }
        } catch (NoMailTemplateException $ex) {
            // show warning message
            return getAjaxResponse([
                'result'  => false,
                'toastr' => exmtrans('error.no_mail_template'),
                'reload' => false,
            ]);
        }
        // throw mailsend Exception
        catch (TransportExceptionInterface $ex) {
            \Log::error($ex);
            return getAjaxResponse([
                'result'  => false,
                'toastr' => exmtrans('error.mailsend_failed'),
                'reload' => false,
            ]);
        }

        // set session for 2factor
        Auth2factorService::markSession();

        return getAjaxResponse([
            'result'  => true,
            'toastr' => exmtrans('common.message.sendmail_succeeded'),
            'reload' => false,
        ]);
    }


    /**
     * Get login option form
     *
     * @param Request $request
     * @return array
     */
    // @phpstan-ignore-next-line
    public function loginOptionHtml(Request $request)
    {
        $val = $request->get('val');
        $form_type = $request->get('form_type');
        $form_uniqueName = $request->get('form_uniqueName');
        $id = $request->route('id');

        $form = new Form(new LoginSetting());
        $form->setUniqueName($form_uniqueName)->embeds('options', exmtrans("login.options"), function ($form) use ($val) {
            // Form options area -- start
            $form->html('<div class="form_dynamic_options_response">')->plain();
            LoginServiceBase\OAuth\OAuthService::setLoginSettingForm($val, $form);
            $form->html('</div>')->plain();
        });

        $body = $form->render();
        $script = \Admin::purescript()->render();
        return [
            'body'  => $body,
            'script' => $script,
        ];
    }
}
