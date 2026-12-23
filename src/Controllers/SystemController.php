<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Box;
use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;
use Exceedone\Exment\Enums;
use Exceedone\Exment\Enums\CustomValueAutoShare;
use Exceedone\Exment\Enums\FilterSearchType;
use Exceedone\Exment\Enums\JoinedOrgFilterType;
use Exceedone\Exment\Enums\JoinedMultiUserFilterType;
use Exceedone\Exment\Enums\ShowPositionType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\SystemVersion;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Exment;
use Exceedone\Exment\Form\Tools;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Installer\InitializeFormTrait;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\NotifyService;
use Exceedone\Exment\Services\SystemInfo;
use Exceedone\Exment\Services\SystemRequire;
use Exceedone\Exment\Enums\SystemRequireResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Validator;

class SystemController extends AdminControllerBase
{
    /** Flashed when the skin or the screen design changed: the next system page loads the whole page. */
    public const SESSION_KEY_RELOAD_PAGE = 'exment_system_reload_page';

    /**
     * The sections of the detail page that have a page of their own now (#2157): the name
     * of the section (as "?advanced=1&section=meili" or "?advanced=1#meili") => the page.
     */
    public const MOVED_SECTIONS = [
        'safety_check' => 'safety_check_setting',
        'meili' => 'meili_setting',
        'meilisearch' => 'meili_setting',
    ];

    /**
     * What the page frame looks like: the skin and the screen design.
     *
     * @return array<int, mixed>
     */
    protected static function screenLook(): array
    {
        return [System::site_skin(), \Exment::isModernUi()];
    }

    use InitializeFormTrait;

    public function __construct()
    {
        $this->setPageInfo(exmtrans("system.header"), exmtrans("system.system_header"), exmtrans("system.system_description"), 'fa-cogs');
    }

    /**
     * Index interface.
     *
     * @return Content|\Illuminate\Http\RedirectResponse
     */
    public function index(Request $request, Content $content)
    {
        // The skin is a class of <body> and the screen design adds a stylesheet to <head>,
        // both outside the part of the page that pjax replaces. After either changed,
        // load the whole page once (the "saved" message is kept for that load).
        if (session()->pull(static::SESSION_KEY_RELOAD_PAGE)) {
            session()->keep(['toastr']);
            \Admin::script('window.location.reload();');
        }

        if ($request->has('advanced')) {
            // a link to a section that has a page of its own now (#2157)
            $moved = array_get(static::MOVED_SECTIONS, strval($request->query('section')));
            if (isset($moved)) {
                return redirect(admin_url($moved));
            }
            return $this->formAdvancedBox($request, $content);
        }

        return $this->formBasicBox($request, $content);
    }

    /**
     * Index interface.
     *
     * @return Content
     */
    protected function formBasicBox(Request $request, Content $content)
    {
        $this->AdminContent($content);
        $form = $this->formBasic($request);
        $box = new Box(exmtrans('common.basic_setting'), $form);
        $box->tools(new Tools\SystemChangePageMenu());

        $content->row($box);

        // Version infomation: always (ISS02828). The system requirements are on the tuning page.
        $content->row(new Box(exmtrans("system.version_header"), $this->getVersionInfo()));

        return $content;
    }

    /**
     * Index interface.
     *
     * @param Request $request
     * @return WidgetForm
     */
    protected function formBasic(Request $request): WidgetForm
    {
        $form = $this->getInitializeForm('system', false);
        $form->action(admin_url('system'));

        $admin_users = System::system_admin_users();
        $form->multipleSelect('system_admin_users', exmtrans('system.system_admin_users'))
            ->help(DemoMode::keepsSystemAdmins() ? exmtrans('demo_mode.message_system_admin') : exmtrans('system.help.system_admin_users'))
            ->required()
            ->ajax(CustomTable::getEloquent(SystemTableName::USER)->getOptionAjaxUrl())
            ->options(function ($option) use ($admin_users) {
                return CustomTable::getEloquent(SystemTableName::USER)->getSelectOptions([
                    'selected_value' => $admin_users,
                ]);
            })
            ->validationOptions(function ($option) use ($admin_users) {
                return CustomTable::getEloquent(SystemTableName::USER)->getSelectOptions([
                    'selected_value' => $admin_users,
                    'all' => true,
                    'notAjax' => true,
                ]);
            })
            ->default($admin_users);

        return $form;
    }

    /**
     * index advanced setting
     *
     * @param Request $request
     * @param Content $content
     * @return Content
     */
    protected function formAdvancedBox(Request $request, Content $content)
    {
        $this->AdminContent($content);

        // an old link to a moved section ("#meili"): the page of its own (#2157)
        $movedUrls = [];
        foreach (static::MOVED_SECTIONS as $section => $uri) {
            $movedUrls[$section] = admin_url($uri);
        }
        \Admin::script('(function () { var moved = ' . json_encode($movedUrls) . '; var hash = window.location.hash.replace(/^#/, ""); if (Object.prototype.hasOwnProperty.call(moved, hash)) { window.location.replace(moved[hash]); } })();');

        $form = $this->formAdvanced($request);
        $box = new Box(exmtrans('common.detail_setting'), $form);

        $box->tools(new Tools\SystemChangePageMenu());

        $content->row($box);

        // sendmail test. demo mode sends no mail.
        if (!DemoMode::enabled()) {
            $content->row($this->getsendmailTestBox());
        }

        return $content;
    }

    /**
     * index advanced setting
     *
     * @param Request $request
     * @return WidgetForm
     */
    protected function formAdvanced(Request $request): WidgetForm
    {
        $form = new WidgetForm(DemoMode::maskSystemValues(System::get_system_values(['advanced', 'notify'])));
        $form->disableReset();
        $form->action(admin_url('system'));

        if (DemoMode::enabled()) {
            $form->descriptionHtml(esc_html(exmtrans('demo_mode.message_system_setting')));
        }

        $form->progressTracker()->options($this->getProgressInfo(true));

        // table of contents for the sections below
        $form->sectionNav();

        $form->hidden('advanced')->default(1);
        $form->ignore('advanced');

        $form->exmheader(exmtrans('system.display_header'))->hr();

        $grid_per_pages = stringToArray(config('exment.grid_per_pages'));
        if (empty($grid_per_pages)) {
            $grid_per_pages = Define::PAGER_GRID_COUNTS;
        }

        $form->select('grid_pager_count', exmtrans("system.grid_pager_count"))
        ->options(getPagerOptions(false, $grid_per_pages))
        ->disableClear()
        ->default(20)
        ->help(exmtrans("system.help.grid_pager_count"));

        $form->select('datalist_pager_count', exmtrans("system.datalist_pager_count"))
            ->options(getPagerOptions(false, Define::PAGER_DATALIST_COUNTS))
            ->disableClear()
            ->default(5)
            ->help(exmtrans("system.help.datalist_pager_count"));

        // two people saving the same record (ISS02991): on at first
        $form->switchbool('data_optimistic_lock', exmtrans("system.data_optimistic_lock"))
            ->default(1)
            ->help(exmtrans("system.help.data_optimistic_lock"));
        // the storage of new tables (ISS00064): json or column. Set by .env (EXMENT_STORAGE_NEW_TABLE_MODE): shown, not
        // changed here. Not shown while the server stops the typed columns or the database does not have them.
        // No empty choice: "not decided" is only the state before the install/update writes the default
        // (StorageDefaults), and nothing saved reads as JSON; an empty post keeps what is saved (InitializeFormTrait)
        if (\Exceedone\Exment\Services\Storage\ConversionSwitch::serverEnabled()) {
            $storageEnv = \Exceedone\Exment\Services\Storage\NewTableStorage::envMode();
            $storageHelp = exmtrans('system.help.storage_new_table_mode');
            if (!\Exceedone\Exment\Services\Storage\ConversionSwitch::featureEnabled()) {
                $storageHelp .= ' ' . exmtrans('system.help.storage_new_table_mode_feature_off');
            }
            if (is_null($storageEnv)) {
                $form->select('storage_new_table_mode', exmtrans('system.storage_new_table_mode'))
                    ->options(\Exceedone\Exment\Services\Storage\NewTableStorage::options())
                    ->addEmpty(false)
                    ->disableClear()
                    ->default(\Exceedone\Exment\Services\Storage\NewTableStorage::MODE_JSON)
                    ->help($storageHelp);
            } else {
                $form->display('storage_new_table_mode_env', exmtrans('system.storage_new_table_mode'))
                    ->default(exmtrans('system.storage_new_table_mode_env', \Exceedone\Exment\Services\Storage\NewTableStorage::options()[$storageEnv]))
                    ->help($storageHelp);
            }
        }
        // the order of a list nobody sorted (ISS02977): newest first by default
        $form->select('grid_default_order', exmtrans("system.grid_default_order"))
            ->options(\Exceedone\Exment\Services\ListOrder::options())
            ->disableClear()
            ->default(\Exceedone\Exment\Services\ListOrder::NEWEST)
            ->help(exmtrans("system.help.grid_default_order"));

        // the default of how the left menu opens (ISS02958); a user's own choice wins
        $form->select('menu_open', exmtrans("system.menu_open"))
            ->options(\Exceedone\Exment\Services\MenuOpen::options())
            ->disableClear()
            ->default(\Exceedone\Exment\Services\MenuOpen::FLYOUT)
            ->help(exmtrans("system.help.menu_open"));

        $form->select('default_date_format', exmtrans("system.default_date_format"))
            ->options(getTransArray(Define::SYSTEM_DATE_FORMAT, "system.date_format_options"))
            ->disableClear()
            ->default('format_default')
            ->help(exmtrans("system.help.default_date_format"));

        $form->select('filter_search_type', exmtrans("system.filter_search_type"))
            ->default(FilterSearchType::FORWARD)
            ->options(FilterSearchType::transArray("system.filter_search_type_options"))
            ->disableClear()
            ->required()
            ->help(exmtrans("system.help.filter_search_type"));

        $form->checkbox('grid_filter_disable_flg', exmtrans("system.grid_filter_disable_flg"))
            ->options(function () {
                return collect(SystemColumn::transArray("common"))->filter(function ($value, $key) {
                    return boolval(array_get(SystemColumn::getOption(['name' => $key]), 'grid_filter', false));
                })->toArray();
            })
            ->help(exmtrans("system.help.grid_filter_disable_flg"));

        $form->switchbool('grid_inline_edit_available', exmtrans("system.grid_inline_edit_available"))
            ->default(1)
            ->help(exmtrans("system.help.grid_inline_edit_available"));

        $form->select('system_values_pos', exmtrans("system.system_values_pos"))
            ->default(ShowPositionType::TOP)
            ->disableClear()
            ->options(ShowPositionType::transKeyArrayFilter("system.system_values_pos_options", ShowPositionType::SYSTEM_SETTINGS()))
            ->help(exmtrans("system.help.system_values_pos"));

        $form->select('data_submit_redirect', exmtrans("system.data_submit_redirect"))
            ->options(Enums\DataSubmitRedirect::transKeyArray("admin", false))
            ->default(Enums\DataSubmitRedirect::LIST)
            ->disableClear()
            ->help(exmtrans("system.help.data_submit_redirect"));

        // the languages the users can choose (ISS02835)
        $form->multipleSelect('allowed_locales', exmtrans('system.allowed_locales'))
            ->options(\Exceedone\Exment\Services\UserLocale::options())
            ->help(exmtrans('system.help.allowed_locales'));
        // set by .env (EXMENT_LOCALE_FROM_BROWSER): shown, not changed here (the value of the page would not be used)
        $browserLanguageEnv = \Exceedone\Exment\Services\UserLocale::browserLanguageFromEnv();
        if (is_null($browserLanguageEnv)) {
            $form->switchbool('locale_from_browser', exmtrans('system.locale_from_browser'))
                ->default(1)
                ->help(exmtrans('system.help.locale_from_browser'));
        } else {
            $form->display('locale_from_browser_env', exmtrans('system.locale_from_browser'))
                ->default(exmtrans('system.locale_from_browser_env', $browserLanguageEnv ? exmtrans('common.yes') : exmtrans('common.no')))
                ->help(exmtrans('system.help.locale_from_browser'));
        }

        $form->multipleSelect('header_user_info', exmtrans('system.header_user_info'))
            ->help(exmtrans('system.help.header_user_info'))
            ->config('maximumSelectionLength', 2)
            ->options(function ($option) {
                $options = CustomTable::getEloquent(SystemTableName::USER)->getColumnsSelectOptions([
                    'include_system' => false,
                    'ignore_attachment' => true
                ]);
                $options[SystemColumn::CREATED_AT] = exmtrans('common.created_at');
                return $options;
            });

        $form->exmheader(exmtrans('system.publicform'))->hr();
        $form->switchbool('publicform_available', exmtrans("system.publicform_available"))
            ->default(0)
            ->attribute(['data-filtertrigger' => true])
            ->help(exmtrans("system.help.publicform_available"));

        $form->radio('recaptcha_type', exmtrans('system.recaptcha_type'))
            ->attribute(['data-filter' => json_encode(['key' => 'publicform_available', 'value' => '1'])])
            ->help(exmtrans("system.help.recaptcha_type"))
            ->options([
                '' => exmtrans('common.no_use'),
                'v2' => 'V2',
                'v3' => 'V3',
            ]);

        $form->password('recaptcha_site_key', exmtrans('system.recaptcha_site_key'))
            ->attribute([
                'data-filter' => json_encode([
                    ['key' => 'publicform_available', 'value' => "1"],
                    ['key' => 'recaptcha_type', 'hasValue' => "1"],
                ]),
            ])
            ->help(exmtrans("system.help.recaptcha_site_key"));

        $form->password('recaptcha_secret_key', exmtrans('system.recaptcha_secret_key'))
        ->attribute([
            'data-filter' => json_encode([
                ['key' => 'publicform_available', 'value' => "1"],
                ['key' => 'recaptcha_type', 'hasValue' => "1"],
            ]),
        ])
            ->help(exmtrans("system.help.recaptcha_secret_key"));




        if (boolval(System::organization_available())) {
            $form->exmheader(exmtrans('system.organization_header'))->hr();

            $manualUrl = getManualUrl('organization');
            $form->select('org_joined_type_role_group', exmtrans("system.org_joined_type_role_group"))
                ->help(exmtrans("system.help.org_joined_type_role_group") . exmtrans("common.help.more_help_here", $manualUrl))
                ->options(JoinedOrgFilterType::transKeyArray('system.joined_org_filter_role_group_options'))
                ->disableClear()
                ->default(JoinedOrgFilterType::ALL)
            ;

            $form->select('org_joined_type_custom_value', exmtrans("system.org_joined_type_custom_value"))
                ->help(exmtrans("system.help.org_joined_type_custom_value") . exmtrans("common.help.more_help_here", $manualUrl))
                ->options(JoinedOrgFilterType::transKeyArray('system.joined_org_filter_custom_value_options'))
                ->disableClear()
                ->default(JoinedOrgFilterType::ONLY_JOIN)
            ;

            $form->select('custom_value_save_autoshare', exmtrans("system.custom_value_save_autoshare"))
                ->help(exmtrans("system.help.custom_value_save_autoshare") . exmtrans("common.help.more_help_here", $manualUrl))
                ->options(CustomValueAutoShare::transKeyArray('system.custom_value_save_autoshare_options'))
                ->disableClear()
                ->default(CustomValueAutoShare::USER_ONLY)
            ;
        }

        $manualUrl = getManualUrl('multiuser');
        $form->select('filter_multi_user', exmtrans(boolval(System::organization_available()) ? "system.filter_multi_orguser" : "system.filter_multi_user"))
            ->help(exmtrans("system.help.filter_multi_orguser") . exmtrans("common.help.more_help_here", $manualUrl))
            ->options(JoinedMultiUserFilterType::getOptions())
            ->disableClear()
            ->default(JoinedMultiUserFilterType::NOT_FILTER)
        ;



        // View and dashbaord ----------------------------------------------------
        $form->exmheader(exmtrans('system.view_dashboard_header'))->hr();

        $form->switchbool('userdashboard_available', exmtrans("system.userdashboard_available"))
            ->default(0)
            ->help(exmtrans("system.help.userdashboard_available"));

        // "Guidelines" and "Exment News" of the dashboard made at the install (Services\DashboardGuide)
        $form->switchbool('dashboard_guide_admin_only', exmtrans("system.dashboard_guide_admin_only"))
            ->default(0)
            ->help(exmtrans("system.help.dashboard_guide_admin_only"));

        $form->switchbool('userview_available', exmtrans("system.userview_available"))
            ->default(0)
            ->help(exmtrans("system.help.userview_available"));


        // use mail setting
        $this->setNotifyForm($form);

        // the safety check and the full-text search (Meilisearch) have pages of their own (#2157)

        $form->exmheader(exmtrans('system.ip_filter'))->hr();
        $form->descriptionHtml(exmtrans("system.help.ip_filter"));

        $form->textarea('web_ip_filters', exmtrans('system.web_ip_filters'))->rows(3);
        $form->textarea('api_ip_filters', exmtrans('system.api_ip_filters'))->rows(3);

        // who the filter of the web pages does not refuse (ISS02915): the API keeps its own filter
        foreach (['web_ip_filter_exempt_users' => SystemTableName::USER, 'web_ip_filter_exempt_organizations' => SystemTableName::ORGANIZATION] as $key => $tableName) {
            if ($tableName === SystemTableName::ORGANIZATION && !boolval(System::organization_available())) {
                continue;
            }
            $selected = System::{$key}();
            $form->multipleSelect($key, exmtrans('system.' . $key))
                ->help(exmtrans('system.help.' . $key))
                ->ajax(CustomTable::getEloquent($tableName)->getOptionAjaxUrl())
                ->options(function ($option) use ($tableName, $selected) {
                    return CustomTable::getEloquent($tableName)->getSelectOptions([
                        'selected_value' => $selected,
                    ]);
                })
                ->validationOptions(function ($option) use ($tableName, $selected) {
                    return CustomTable::getEloquent($tableName)->getSelectOptions([
                        'selected_value' => $selected,
                        'all' => true,
                        'notAjax' => true,
                    ]);
                })
                ->default($selected);
        }
        $form->multipleSelect('web_ip_filter_exempt_role_groups', exmtrans('system.web_ip_filter_exempt_role_groups'))
            ->help(exmtrans('system.help.web_ip_filter_exempt_role_groups'))
            ->options(function ($option) {
                return \Exceedone\Exment\Model\RoleGroup::all()->pluck('role_group_view_name', 'id');
            })
            ->default(System::web_ip_filter_exempt_role_groups());

        // who may use the API (ISS02915): nothing chosen, every user; the system administrators always
        $form->exmheader(exmtrans('system.api_users'))->hr();
        $form->descriptionHtml(exmtrans('system.help.api_users'));
        foreach (['api_allowed_users' => SystemTableName::USER, 'api_allowed_organizations' => SystemTableName::ORGANIZATION] as $key => $tableName) {
            if ($tableName === SystemTableName::ORGANIZATION && !boolval(System::organization_available())) {
                continue;
            }
            $selected = System::{$key}();
            $form->multipleSelect($key, exmtrans('system.' . $key))
                ->ajax(CustomTable::getEloquent($tableName)->getOptionAjaxUrl())
                ->options(function ($option) use ($tableName, $selected) {
                    return CustomTable::getEloquent($tableName)->getSelectOptions([
                        'selected_value' => $selected,
                    ]);
                })
                ->validationOptions(function ($option) use ($tableName, $selected) {
                    return CustomTable::getEloquent($tableName)->getSelectOptions([
                        'selected_value' => $selected,
                        'all' => true,
                        'notAjax' => true,
                    ]);
                })
                ->default($selected);
        }
        $form->multipleSelect('api_allowed_role_groups', exmtrans('system.api_allowed_role_groups'))
            ->options(function ($option) {
                return \Exceedone\Exment\Model\RoleGroup::all()->pluck('role_group_view_name', 'id');
            })
            ->default(System::api_allowed_role_groups());

        \Exceedone\Exment\Services\ScreenExtensions::call('system.advanced', $form);

        return $form;
    }

    /**
     * The versions of Exment, PHP, the web server, the database and the OS, with a copy
     * button (ISS02828); the latest version when the server may ask outside; a link to tuning.
     */
    protected function getVersionInfo(): string
    {
        return view('exment::widgets.version-info', [
            'items' => SystemInfo::items(),
            'text' => SystemInfo::text(),
            'latestForm' => System::outside_api() ? $this->getVersionBox()->render() : null,
            'tuningUrl' => Features::enabled(Features::TUNING) ? admin_url('tuning') : null,
        ])->render();
    }

    /**
     * get exment version infoBox.
     *
     * @return WidgetForm
     */
    protected function getVersionBox()
    {
        list($latest, $current) = \Exment::getExmentVersion();
        $version = \Exment::checkLatestVersion();
        $showLink = false;

        $form = new WidgetForm();
        $form->disableReset()->disableSubmit();

        $form->display('version_latest', exmtrans($version == SystemVersion::PRE_RELEASE ? 'system.version_latest_stable_label' : 'system.version_latest_label'))
            ->default(is_nullorempty($latest) ? '-' : $latest);

        $updateButton = false;
        if ($version == SystemVersion::ERROR) {
            $message = exmtrans("system.version_error");
        } elseif ($version == SystemVersion::DEV) {
            $message = exmtrans("system.version_develope");
        } elseif ($version == SystemVersion::LATEST) {
            $message = exmtrans("system.version_latest");
        } elseif ($version == SystemVersion::PRE_RELEASE) {
            // the latest stable version is older than this one: not an update
            $message = exmtrans("system.version_pre_release", ['version' => $latest]);
        } else {
            $message = exmtrans("system.version_old") . ' (' . $latest . ')';
            $updateButton = true;
        }
        $form->display('version_compare', exmtrans('system.version_compare_label'))
            ->default($message);
        // a new version waits some days after its release before it is told (ISS02936)
        $waitDays = \Exment::updateNoticeDays();
        if ($waitDays > 0) {
            $form->display('version_wait_days', exmtrans('system.update_notice_days'))
                ->default(exmtrans('system.update_notice_days_now', ['days' => $waitDays]));
        }

        if ($updateButton) {
            // a version that "composer update" cannot reach: the steps of the manual for it
            $needsManual = \Exment::needsManualUpdate();
            $manualPath = $needsManual ? \Exment::getManualUpdatePath($latest) : 'update';

            $manualUrl = exmtrans('common.message.label_link', [
                        'label' => esc_html(exmtrans('system.call_update_howto')),
                        'link' => esc_html(\Exment::getManualUrl($manualPath)),
                    ]);
            if ($needsManual) {
                $manualUrl = esc_html(\Exment::getManualUpdateNotice($latest)) . '<br />' . $manualUrl;
            }
            // the one line that updates the site to the newest version of its line (composer is
            // run on the server by the administrator, never from this screen)
            // only when the line of the site has a newer version (a newer version of another line
            // alone is not brought by it)
            if (\Exceedone\Exment\Services\Update\SiteUpgrade::enabled()
                && \Exment::hasNewerVersionInLine(\Exceedone\Exment\Services\Update\SiteUpgrade::LINE)) {
                $manualUrl .= '<br />' . esc_html(exmtrans('system.version_upgrade_command', [
                    'line' => \Exceedone\Exment\Services\Update\SiteUpgrade::LINE,
                    'command' => \Exceedone\Exment\Services\Update\UpgradeHint::NEW_VERSION,
                ]));
            }
            $form->display(exmtrans('system.call_update_howto'))
                        ->displayText($manualUrl)
                        ->escape(false);
        }

        return $form;
    }

    /**
     * The values of the settings whose change reloads the whole page ('reload' => true in
     * their definition, CoreExtensions::addSystemSettings()).
     *
     * @return array<string, mixed>
     */
    protected static function reloadSettingValues(): array
    {
        $values = [];
        foreach (\Exceedone\Exment\Services\CoreExtensions::systemSettings() as $name => $setting) {
            if (boolval(array_get($setting, 'reload'))) {
                $values[$name] = System::{$name}();
            }
        }
        return $values;
    }

    /**
     * Send data
     *
     * @param Request $request
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|true
     * @throws \Throwable
     */
    public function post(Request $request)
    {
        $advanced = $request->has('advanced');
        $lookBefore = static::screenLook();
        $reloadBefore = static::reloadSettingValues();

        // validation
        $form = $advanced ? $this->formAdvanced($request) : $this->formBasic($request);
        if (($response = $form->validateRedirect($request)) instanceof \Illuminate\Http\RedirectResponse) {
            return $response;
        }
        // the IP filters: IPv4 and IPv6, an address or a range (ISS02909). A wrong line would
        // never match, and a filter of wrong lines only refuses everyone.
        if ($advanced) {
            foreach (['web_ip_filters', 'api_ip_filters'] as $key) {
                $invalid = \Exceedone\Exment\Services\IpAddress::invalidRules(strval($request->get($key)));
                if (count($invalid) > 0) {
                    return back()->withInput()->withErrors([$key => exmtrans('maintenance.error.ip', ['ip' => implode(', ', $invalid)])]);
                }
            }
        }

        DB::beginTransaction();
        try {
            $result = $this->postInitializeForm($request, ($advanced ? ['advanced', 'notify'] : ['initialize', 'system']), false, !$advanced);
            if ($result instanceof \Illuminate\Http\RedirectResponse) {
                // close the transaction before leaving, so nothing else in this request
                // (a database session write, for one) runs inside an open transaction
                DB::rollback();
                return $result;
            }

            // Set Role. demo mode keeps the system administrators, so the published login stays one.
            if (!$advanced && !DemoMode::keepsSystemAdmins()) {
                System::system_admin_users($request->get('system_admin_users'));
            }

            DB::commit();

            admin_toastr(trans('admin.save_succeeded'));

            System::clearCache();
            if (static::screenLook() !== $lookBefore || static::reloadSettingValues() !== $reloadBefore) {
                session()->flash(static::SESSION_KEY_RELOAD_PAGE, true);
            }

            return redirect(admin_url('system') . ($advanced ? '?advanced=1' : ''));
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
     * The update waiting after the files were replaced (the button of the dashboard): what
     * `php artisan exment:update --force` does, the site in maintenance meanwhile.
     *
     * @param Request $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function runUpdate(Request $request)
    {
        // off where someone else runs the updates (config exment.pending_update_button)
        if (!boolval(config('exment.pending_update_button', true))) {
            abort(404);
        }
        // the system administrators only (the button is shown to them only)
        if (!\Exment::user()->hasPermission(Enums\Permission::SYSTEM)) {
            abort(403);
        }
        // a site that does not use the roles: everybody who logs in counts as a system administrator, so the update
        // is not run from the screen there (the command, or the roles on)
        if (\Exceedone\Exment\Services\Update\PendingUpdate::refusedWithoutRoles()) {
            abort(403, strval(exmtrans('system.pending_update_no_roles')));
        }
        if (!\Exceedone\Exment\Services\Update\PendingUpdate::waiting()) {
            admin_toastr(exmtrans('system.pending_update_none'));
            return redirect(admin_url(''));
        }
        $result = \Exceedone\Exment\Services\Update\PendingUpdate::run();
        // one message, a success or an error: the dashboard it goes to writes its own notices as
        // info and warning (new features, a new version, an update that is waiting), and a page
        // shows one message of each kind, so a message of those kinds from here was replaced
        [$kind, $title, $message] = \Exceedone\Exment\Services\Update\PendingUpdate::report($result);
        if ($kind === 'success') {
            admin_toastr($title);
            admin_success($title, $message);
        } else {
            admin_error($title, $message);
        }
        return redirect(admin_url(''));
    }

    /**
     * send test mail
     *
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function sendTestMail(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'test_mail_to' => 'required|email',
        ]);
        if ($validator->fails()) {
            return getAjaxResponse([
                'result'  => false,
                'toastr' => $validator->errors()->first(),
                'reload' => false,
            ]);
        }

        \Exment::setTimeLimitLong();
        $test_mail_to = $request->get('test_mail_to');

        try {
            NotifyService::executeTestNotify([
                'type' => 'mail',
                'to' => $test_mail_to,
            ]);

            return getAjaxResponse([
                'result'  => true,
                'toastr' => exmtrans('common.message.sendmail_succeeded'),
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
    }
}
