<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Facades\Admin;
use ExmentAdminCore\Admin\Layout\Content;
use Exceedone\Exment\Auth\Permission as Checker;
use Illuminate\Http\Request;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\DataShareAuthoritable;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Form\Tools\DashboardMenu;
use Exceedone\Exment\Form\Tools\ShareButton;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Dashboard\ColumnOptions;
use Exceedone\Exment\Services\Dashboard\DashboardFilter;
use Exceedone\Exment\Services\Dashboard\FilterBarConfig;
use Exceedone\Exment\Services\Dashboard\FilterBarForm;
use Exceedone\Exment\Services\Dashboard\FilterBarView;
use Exceedone\Exment\Services\Dashboard\FilterValue;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\DashboardType;
use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Enums\SystemVersion;
use Exceedone\Exment\Enums\UserSetting;
use Exceedone\Exment\Enums\ShareTargetType;

class DashboardController extends AdminControllerBase
{
    use HasResourceActions {
        destroy as resourceDestroy;
    }
    // @phpstan-ignore-next-line
    protected $dashboard;

    /**
     * The max height (px) of a dashboard item in the stylesheet (.box-body-inner-body), shown as
     * the default of the max height of a row.
     */
    protected const ROW_HEIGHT_DEFAULT = 400;

    /**
     * The range (px) of the max height of a row. The lowest is the min-height of the stylesheet.
     */
    protected const ROW_HEIGHT_MIN = 150;
    protected const ROW_HEIGHT_MAX = 3000;

    public function __construct()
    {
        $this->setPageInfo(exmtrans("dashboard.header"), exmtrans("dashboard.header"), null, 'fa-home');
    }

    // @phpstan-ignore-next-line
    protected function setDashboardInfo(Request $request)
    {
        $this->dashboard = Dashboard::getDefault();
    }

    /**
     * @param Request $request
     * @param Content $content
     * @return Content|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function index(Request $request, Content $content)
    {
        return redirect(admin_url(''));
    }

    /**
     * Edit interface.
     *
     * @param Request $request
     * @param Content $content
     * @param string|int|null $id
     * @return Content|false
     */
    public function edit(Request $request, Content $content, $id)
    {
        $this->setDashboardInfo($request);

        // check has system permission
        $dashboard = Dashboard::find($id);
        if (!$dashboard || !$dashboard->hasEditPermission()) {
            Checker::notFoundOrDeny();
            return false;
        }

        return parent::edit($request, $content, $id);
    }

    /**
     * Create interface.
     *
     * @param Request $request
     * @param Content $content
     * @return Content|false
     */
    public function create(Request $request, Content $content)
    {
        $this->setDashboardInfo($request);
        // check has system permission or acceptable user view
        if (!Dashboard::hasPermission()) {
            Checker::error();
            return false;
        }
        return parent::create($request, $content);
    }

    /**
     * Saves an edited dashboard: only one this user may edit (edit() checks the screen, the
     * request itself was open to anyone who may view the dashboard).
     *
     * @param int $id
     * @return mixed
     */
    public function update($id)
    {
        $dashboard = Dashboard::find($id);
        if (!$dashboard || !$dashboard->hasEditPermission()) {
            abort(403, exmtrans('common.message.notfound_or_deny'));
        }
        return $this->form($id)->update($id);
    }

    /**
     * Saves a new dashboard: only for a user create() lets in.
     *
     * @return mixed
     */
    public function store()
    {
        if (!Dashboard::hasPermission()) {
            abort(403, trans('admin.deny'));
        }
        return $this->form()->store();
    }

    /**
     * Deletes dashboards (DELETE admin/dashboard/{id}, ids comma separated): only ones this
     * user may edit, the request was open to anyone who may view them.
     *
     * @param mixed $id
     * @return mixed
     */
    public function destroy($id)
    {
        foreach (collect(explode(',', (string) $id))->filter() as $key) {
            $dashboard = Dashboard::find($key);
            if (!$dashboard || !$dashboard->hasEditPermission()) {
                return response()->json([
                    'status'  => false,
                    'message' => trans('admin.deny'),
                ], 403);
            }
        }
        return $this->resourceDestroy($id);
    }

    // @phpstan-ignore-next-line
    public function home(Request $request, Content $content)
    {
        // check permission. if not permission, show message
        if (\Exment::user()->noPermission()) {
            admin_warning(trans('admin.deny'), exmtrans('common.help.no_permission'));
        }
        // if system admin, check version
        $this->showVersionUpdate();
        // the files were replaced and the update is not run yet: a button runs it
        $this->showPendingUpdate();
        // the system administrators only: the fixes for the safety of the bundled plugins, the new features
        $this->showAdminNotices();

        $this->setDashboardInfo($request);

        // keep this user's current filter selection (also reached by the ?_df_bar=1
        // partial of every selective bar change), so it survives logout / another browser
        $this->rememberFilterSelection($request);

        // entry with no filter state: restore the user's remembered selection, or apply
        // the filter bar's configured defaults, by redirecting to the URL that carries
        // them — the whole filter mechanism is URL-driven, so everything downstream works
        $redirect = $this->filterDefaultRedirect($request);
        if ($redirect !== null) {
            return redirect($redirect);
        }

        $this->AdminContent($content);
        // add dashboard header
        $content->row((new DashboardMenu($this->dashboard))->render());

        // dashboard filter bar (options.filter_bar); nothing when not configured
        $bar = FilterBarView::build($this->dashboard, DashboardFilter::fromRequest($this->dashboard));

        // bar-only render for a selective (pushState) filter change: the boxes that keep
        // their content still need the bar's fresh option lists (dashboard.js refreshFilterBar)
        if ($request->boolean('_df_bar')) {
            return response($bar === null ? '' : view('exment::dashboard.filter_bar', $bar)->render());
        }

        if ($bar !== null) {
            $content->row(view('exment::dashboard.filter_bar', $bar)->render());
        }

        //set row
        for ($i = 1; $i <= intval(config('exment.dashboard_rows', 4)); $i++) {
            $row_name = 'row'.$i;
            $row_column = intval($this->dashboard->getOption($row_name));
            if ($row_column > 0) {
                $this->setDashboardBox($content, $row_column, $i);
            }
        }

        // dashboard runtime (public/vendor/exment/js/dashboard.js): box loading, filter bar,
        // chart toolbar — only the texts are passed from here
        $lang = [
            'delete_confirm' => trans('admin.delete_confirm'),
            'confirm' => trans('admin.confirm'),
            'cancel' => trans('admin.cancel'),
            'error' => exmtrans('error.header'),
            'filter_not_affected' => exmtrans('dashboard.filter_bar.not_affected'),
            'filter_partially_affected' => exmtrans('dashboard.filter_bar.partially_affected'),
            'color_theme' => exmtrans('dashboard.chart_color.theme'),
            'color_standard' => exmtrans('dashboard.chart_color.standard'),
            'color_auto' => exmtrans('dashboard.chart_color.auto'),
            'color_more' => exmtrans('dashboard.chart_color.more'),
            'color_ok' => exmtrans('dashboard.chart_color.ok'),
            'chart_load_error' => exmtrans('dashboard.message.chart_load_error'),
        ];
        // each chart box starts with the toolbar choices this user left on it
        // (DashboardBoxController::chartState): box suuid => {ct, cs, cd}
        $charts = Admin::user() ? Admin::user()->getSettingValue('dashboard_chart.' . $this->dashboard->suuid) : null;
        // the bundle is cached by the browser (dashboard.js fetches it with cache: true), so its
        // URL carries the version the way Bootstrap's script list does, and an upgrade is fetched
        $ver = \Exment::getExmentCurrentVersion() ?? date('YmdHis');
        $init = [
            'lang' => $lang,
            'charts' => is_array($charts) ? $charts : new \stdClass(),
            // fetched by dashboard.js on first use, so no other admin page carries them: the ECharts
            // bundle (the ECharts chart types) and the admin layer's own Ion.RangeSlider (its Slider
            // form field), the two-handle slider under a number range item of the bar
            'assets' => [
                'echarts' => admin_asset('vendor/exment/echarts/echarts.min.js?ver=' . $ver),
                'ionslider' => asset('vendor/open-admin/AdminLTE/plugins/ionslider'),
            ],
        ];
        Admin::script('ExmentDashboard.init(' . json_encode($init, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ');');
        return $content;
    }

    /**
     * Make a form builder.
     *
     * @return Form
     */
    // @phpstan-ignore-next-line
    protected function form($id = null)
    {
        $form = new Form(new Dashboard());

        if (isset($id)) {
            $model = Dashboard::getEloquent($id);
            $dashboard_type = $model->dashboard_type;
        } else {
            $dashboard_type = null;
        }

        if (!isset($id)) {
            $form->text('dashboard_name', exmtrans("dashboard.dashboard_name"))
                ->required()
                ->default(short_uuid())
                ->rules("max:30|unique:".Dashboard::getTableName()."|regex:/".Define::RULES_REGEX_ALPHANUMERIC_UNDER_HYPHEN."/")
                ->help(sprintf(exmtrans('common.help.max_length'), 30) . exmtrans('common.help_code'));
        } else {
            $form->display('dashboard_name', exmtrans("dashboard.dashboard_name"));
        }

        $form->text('dashboard_view_name', exmtrans("dashboard.dashboard_view_name"))
            ->required()
            ->rules("max:40");
        // the name in the other languages (ISS02859)
        \Exceedone\Exment\Services\NameLocales::addEmbeds($form, exmtrans("dashboard.dashboard_view_name"));

        if (!System::userdashboard_available()) {
            $form->internal('dashboard_type')->default(DashboardType::SYSTEM);
        } elseif (Dashboard::hasSystemPermission() && (is_null($dashboard_type) || $dashboard_type == DashboardType::USER)) {
            $form->select('dashboard_type', exmtrans('dashboard.dashboard_type'))
                ->options(DashboardType::transKeyArray('dashboard.dashboard_type_options'))
                ->disableClear()
                ->default(DashboardType::SYSTEM);
        } else {
            $form->internal('dashboard_type')->default($dashboard_type?? DashboardType::USER);
        }

        $form->switchbool('default_flg', exmtrans("common.default"))->default(false);

        // create row select options
        $form->embeds('row_setting', exmtrans("dashboard.row"), function ($form) {
            for ($row_count = 1; $row_count <= intval(config('exment.dashboard_rows', 4)); $row_count++) {
                $row = [];
                for ($i = 1; $i <= 4; $i++) {
                    $row[$i] = $i.exmtrans('dashboard.row_optionsX');
                }
                if ($row_count > 1) {
                    $row[0] = exmtrans('dashboard.row_options0');
                }

                // get default
                switch ($row_count) {
                    case 1:
                        $default = 1;
                        break;
                    case 2:
                        $default = 2;
                        break;
                    default:
                        $default = 0;
                        break;
                }

                $form->radio('row'.$row_count, sprintf(exmtrans("dashboard.row"), $row_count))
                    ->options($row)
                    ->help(sprintf(exmtrans("dashboard.description_row"), $row_count))
                    ->required()
                    ->default($default);

                // the max height of the items of the row. Empty: the height of the stylesheet
                $form->text('row'.$row_count.'_height', sprintf(exmtrans("dashboard.row_height"), $row_count))
                    ->rules(['nullable', 'integer', 'min:'.static::ROW_HEIGHT_MIN, 'max:'.static::ROW_HEIGHT_MAX])
                    ->attribute(['placeholder' => static::ROW_HEIGHT_DEFAULT])
                    ->help(sprintf(exmtrans("dashboard.description_row_height"), $row_count, static::ROW_HEIGHT_DEFAULT, static::ROW_HEIGHT_MIN, static::ROW_HEIGHT_MAX));
            }
        })->disableHeader();

        FilterBarForm::build($form, $model ?? null);

        // the form binds virtual attributes (each merges into options on save, so keys no
        // field manages survive); expose them on the model the form reads from
        $form->editing(function ($form) {
            $form->model()->append(['row_setting', 'filter_bar_table', 'filter_bar_dims']);
        });

        $form->tools(function (Form\Tools $tools) use ($id, $dashboard_type) {
            $tools->disableList();

            // add share button
            if ($dashboard_type == DashboardType::USER) {
                $tools->append(new ShareButton(
                    $id,
                    admin_urls(ShareTargetType::DASHBOARD()->lowerkey(), $id, "shareClick")
                ));
            }

            // addhome button
            $tools->append('<a href="'.admin_url('').'" class="btn btn-sm btn-default"  style="margin-right: 5px"><i class="fa fa-home"></i>&nbsp;'. exmtrans('common.home').'</a>');
        });

        $form->saved(function ($form) {
            // get form model
            $model = $form->model();
            if (isset($model)) {
                // set setting value
                Admin::user()->setSettingValue(UserSetting::DASHBOARD, array_get($model, 'suuid'));
            }
        });

        return $form;
    }

    /**
     * Per-user store of the last filter selection of this dashboard (user setting
     * `dashboard_filter.{suuid}`), written by every render that carries filter state:
     * - the configured defaults (the entry redirect, リセット) → forgotten (null): the user
     *   follows the defaults, so a later change of them reaches this user too
     * - any other selection → stored (df_ params of the bar's items)
     * - a bar the user emptied (dfr) → stored as empty ([]): no defaults on the next entry
     * A request without df_ params or dfr carries no new state and writes nothing.
     *
     * @param Request $request
     * @return void
     */
    protected function rememberFilterSelection(Request $request)
    {
        $user = Admin::user();
        $config = FilterBarConfig::forViewer($this->dashboard);
        if ($user === null || $config === null) {
            return;
        }
        $params = $config->selection($request->query());
        if (empty($params) && !$request->has('dfr')) {
            return;
        }
        $atDefaults = DashboardFilter::of($this->dashboard, $params)
            ->sameAs(DashboardFilter::of($this->dashboard, $this->filterDefaults($config)));
        $key = 'dashboard_filter.' . $this->dashboard->suuid;
        $value = $atDefaults ? null : $params;
        if ($user->getSettingValue($key) !== $value) {
            $user->setSettingValue($key, $value);
        }
    }

    /**
     * URL carrying the filter selection an entry with no filter state should start from:
     * the user's remembered last selection (minus items no longer on the bar), else the
     * configured defaults (filter_bar.dims[].default). null = no redirect: a selection or
     * dfr present, the bar partial, a bar the user left empty, or nothing to restore.
     *
     * @param Request $request
     * @return string|null
     */
    protected function filterDefaultRedirect(Request $request)
    {
        $config = FilterBarConfig::forViewer($this->dashboard);
        if ($config === null || $request->boolean('_df_bar') || $request->has('dfr') || !empty($config->selection($request->query()))) {
            return null;
        }
        $saved = Admin::user() ? Admin::user()->getSettingValue('dashboard_filter.' . $this->dashboard->suuid) : null;
        if ($saved === []) {
            return null;
        }
        $params = $config->selection(is_array($saved) ? $saved : []);
        if (empty($params)) {
            $params = $this->filterDefaults($config);
        }
        if (empty($params)) {
            return null;
        }
        return admin_url('') . '?' . FilterBarConfig::queryString(['dashboard' => (string) $this->dashboard->suuid] + $params);
    }

    /**
     * The df_ params of the filter bar's configured defaults ([] when none).
     *
     * @return array<string, string|array<string|int, string>>
     */
    protected function filterDefaults(FilterBarConfig $config)
    {
        return $config->defaultQuery(CustomTable::getEloquent($config->sourceTable()));
    }

    /**
     * The table a request parameter names (id or table name), or null: getEloquent() would
     * answer an array (?q[id][]=1) with that array.
     *
     * @param mixed $value
     */
    private static function requestedTable($value): ?CustomTable
    {
        return is_scalar($value) ? CustomTable::getEloquent($value) : null;
    }

    /**
     * Linkage endpoint of the filter bar setting section: filter columns of the table
     * picked in `filter_bar_table` (sent as `q`). A table this user may not read answers
     * with an empty list.
     *
     * @param Request $request
     * @return array<int, array{id:string, text:string}>
     */
    public function filterBarColumns(Request $request)
    {
        $results = [];
        foreach (FilterBarForm::columnOptions(self::requestedTable($request->get('q'))) as $id => $text) {
            $results[] = ['id' => $id, 'text' => $text];
        }
        return $results;
    }

    /**
     * Linkage endpoint of the filter bar setting section: what the デフォルト値 cell renders
     * for one filter column (`table` + `column`) — the same control the bar shows for the
     * item at runtime (dashboard.js ExmentDashboardForm):
     * - `select`: the stored values to pick from (`options`; `capped` when too many to list)
     * - `range`: from / to inputs (`input` number | date | text), with the data's ends
     *   `min` / `max` as placeholders — a date, an item configured `style: range`, or a
     *   number whose list outgrows the option cap and so shows from / to on the bar
     * `dashboard` (id) applies that dashboard's fixed option scope (filter_bar.scope) and its
     * items' configured style. A table this user may not read answers with an empty list.
     *
     * @param Request $request
     * @return array{kind: string, options: array<int, array{id:string, text:string}>, capped: bool, input?: string, min?: string, max?: string}
     */
    public function filterBarValues(Request $request)
    {
        $table = self::requestedTable($request->get('table'));
        if ($table !== null && !$table->hasPermission(Permission::AVAILABLE_VIEW_CUSTOM_VALUE)) {
            $table = null;
        }
        $column = $table ? $table->custom_columns->firstWhere('column_name', $request->get('column')) : null;
        if ($column === null) {
            return ['kind' => 'select', 'options' => [], 'capped' => false];
        }
        // an id: find() would answer a list to an array
        $dashboard_id = $request->get('dashboard');
        $dashboard = is_numeric($dashboard_id) ? Dashboard::find($dashboard_id) : null;
        $config = FilterBarConfig::fromDashboard($dashboard);
        $dim = $config ? $config->dim($column->column_name) : null;
        $kind = FilterValue::kind($column);
        $filter = DashboardFilter::of($dashboard, []);
        // the whole catalogue — no selection cross-filters a picker; the fixed scope only bounds
        // a list that falls back to the values in use
        $scope = empty($filter->fixedScopeColumnsFor($table)) ? null : function ($query) use ($filter, $table) {
            $filter->applyFixedScope($query, $table);
        };
        if (FilterValue::style($column, $dim['style'] ?? null) === 'select') {
            $result = ColumnOptions::choices($table, $column, $scope, false, $filter->maxOptions());
            // a number list too long to pick from shows from / to on the bar: so does its default
            if (!$result['capped'] || $kind === 'text') {
                return [
                    'kind' => 'select',
                    'options' => array_map(function ($option) {
                        return ['id' => (string) $option['id'], 'text' => (string) $option['name']];
                    }, $result['options']),
                    'capped' => $result['capped'],
                ];
            }
        }
        return ['kind' => 'range', 'input' => $kind === 'number' ? 'number' : ($kind === 'text' ? 'text' : 'date'), 'options' => [], 'capped' => false]
            + ColumnOptions::bounds($table, $column, $scope);
    }

    /**
     * Set daashboard box.
     *
     * @param Content $content
     * @param int $row_column_count
     * @param int $row_no
     * @return void
     */
    protected function setDashboardBox($content, $row_column_count, $row_no)
    {
        $content->row(function ($row) use ($row_column_count, $row_no) {
            $box_height = $this->getRowHeight($row_no);
            // check role.
            $has_role = $this->dashboard->hasEditPermission();
            $filter_bar = FilterBarConfig::forViewer($this->dashboard);
            for ($i = 1; $i <= $row_column_count; $i++) {
                // get $boxes as $row_no
                $boxes = $this->dashboard->dashboard_row_boxes($row_no);

                // get target column by database
                $dashboard_box = $boxes->where('column_no', $i)->first();
                // the boxes about Exment itself (guidelines, news) on the dashboard made at the
                // install: for the system administrators only (Services\DashboardGuide)
                if (\Exceedone\Exment\Services\DashboardGuide::hidesBox($dashboard_box, $this->dashboard)) {
                    continue;
                }
                $id = $dashboard_box->id ?? null;

                // new dashboadbox dropdown button list
                $dashboardboxes_newbuttons = [];
                if ($has_role) {
                    foreach (DashboardBoxType::DASHBOARD_BOX_TYPE_OPTIONS() as $options) {
                        // if type is plugin, check has dashboard item
                        if (array_get($options, 'dashboard_box_type') == DashboardBoxType::PLUGIN) {
                            if (count(Plugin::getByPluginTypes(PluginType::DASHBOARD)) == 0) {
                                continue;
                            }
                        }

                        // create query
                        $query = http_build_query([
                            'dashboard_suuid' => $this->dashboard->suuid,
                            'dashboard_box_type' => array_get($options, 'dashboard_box_type'),
                            'row_no' => $row_no,
                            'column_no' => $i,
                        ]);
                        $dashboardboxes_newbuttons[] = [
                            'url' => admin_url("dashboardbox/create?{$query}"),
                            'icon' =>  $options['icon'],
                            'view_name' => exmtrans("dashboard.dashboard_box_type_options.{$options['dashboard_box_type']}"),
                        ];
                    }
                }

                // right-top icons
                $icons = [['widget' => 'reload', 'icon' => 'fa-refresh', 'tooltip' => trans('admin.refresh')]];
                // check role.
                if ($has_role) {
                    $icons = array_prepend($icons, ['link' => admin_url('dashboardbox/'.$id.'/edit'), 'icon' => 'fa-cog', 'tooltip' => trans('admin.edit')]);
                    $icons[] = ['widget' => 'delete', 'icon' => 'fa-trash', 'tooltip' => trans('admin.delete')];
                }

                // set column. use grid system
                $grids = [
                    'xs' => 12,
                    'md' => 12 / $row_column_count
                ];

                $attributes = isset($dashboard_box) ? $dashboard_box->getBoxHtmlAttr() : [];
                // data-df-dims: the filter bar items that narrow this box — dashboard.js only
                // reloads the boxes whose items changed on a bar change (empty = never narrowed)
                if (isset($dashboard_box) && $filter_bar !== null) {
                    $dims = [];
                    $table = CustomTable::getEloquent(array_get($dashboard_box->options ?? [], 'target_table_id'));
                    if ($dashboard_box->dashboard_box_type == DashboardBoxType::CHART) {
                        $dims = $filter_bar->dimsFor($table, $dashboard_box);
                    }
                    $attributes['data-df-dims'] = implode(',', $dims);
                    // a box without a table (system, html) shows no data a filter could
                    // narrow: no "not affected" badge, as DashboardBoxController::filterBadge
                    if (!isset($table)) {
                        $attributes['data-df-badge'] = 'none';
                    }
                }

                $row->column($grids, view('exment::dashboard.box', [
                    'title' => $dashboard_box->dashboard_box_view_name ?? null,
                    'id' => $id,
                    'suuid' => $dashboard_box->suuid ?? null,
                    'dashboard_suuid' => $this->dashboard->suuid,
                    'dashboardboxes_newbuttons' => $dashboardboxes_newbuttons,
                    'icons' => $icons,
                    'attributes' => \Exment::formatAttributes($attributes),
                    'box_height' => $box_height,
                ]));
            }
        });
    }

    /**
     * Get the max height (px) of the items of a row, set on the dashboard setting page.
     *
     * @param int $row_no
     * @return int|null null if not set: the items keep the height of the stylesheet
     */
    protected function getRowHeight($row_no): ?int
    {
        $height = $this->dashboard->getOption('row'.$row_no.'_height');
        if (!is_numeric($height)) {
            return null;
        }

        $height = intval($height);
        if ($height < static::ROW_HEIGHT_MIN || $height > static::ROW_HEIGHT_MAX) {
            return null;
        }

        return $height;
    }

    /**
     * The files were replaced (a zip, composer update) and `php artisan exment:update` is not run
     * yet: told, with a button that runs it (SystemController::runUpdate()). For the system
     * administrators only (the others see nothing of it).
     */
    protected function showPendingUpdate(): void
    {
        // off where someone else runs the updates (config exment.pending_update_button)
        if (!boolval(config('exment.pending_update_button', true))) {
            return;
        }
        // the system administrators (without the roles: those of the settings, PendingUpdate::mayRun()); when a site
        // without the roles has none, everybody is told how to go on (without a button)
        $mayRun = \Exceedone\Exment\Services\Update\PendingUpdate::mayRun(\Exment::user());
        $noAdministrator = !$mayRun && \Exceedone\Exment\Services\Update\PendingUpdate::noAdministrator();
        if (!$mayRun && !$noAdministrator) {
            return;
        }
        $pending = \Exceedone\Exment\Services\Update\PendingUpdate::migrations();
        if (count($pending) === 0) {
            return;
        }
        if ($noAdministrator) {
            admin_warning(
                exmtrans('system.pending_update_title'),
                admin_html_message(e(exmtrans('system.pending_update_message', ['count' => count($pending)])) . '<br>'
                    . e(exmtrans('system.pending_update_no_admin')))
            );
            return;
        }
        // a database too old for this version: the update would stop (after a backup for nothing),
        // so no button, and the reason instead
        if (($blocked = \Exceedone\Exment\Services\Update\PendingUpdate::blocked()) !== null) {
            admin_warning(
                exmtrans('system.pending_update_title'),
                admin_html_message(e(exmtrans('system.pending_update_message_blocked', ['count' => count($pending)])) . '<br>'
                    . e($blocked) . ' ' . e(exmtrans('system.pending_update_database_too_old')) . static::adminOnlyNote())
            );
            return;
        }
        $form = '<form method="POST" action="' . e(admin_url('system/run_update')) . '" style="margin-top:8px;"'
            . ' onsubmit="var b=this.querySelector(\'button\');b.disabled=true;b.innerText=' . e(strval(json_encode(strval(exmtrans('system.pending_update_running'))))) . ';">'
            . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
            . '<button type="submit" class="btn btn-sm btn-warning">' . e(exmtrans('system.pending_update_button')) . '</button>'
            . '</form>';
        admin_warning(
            exmtrans('system.pending_update_title'),
            admin_html_message(e(exmtrans('system.pending_update_message', ['count' => count($pending)])) . $form . static::adminOnlyNote())
        );
    }

    /**
     * For the system administrators only (the others see nothing of it).
     */
    protected function showAdminNotices(): void
    {
        if (!\Exment::user()->hasPermission(Permission::SYSTEM)) {
            return;
        }
        try {
            $link = '<a href="' . e(admin_url('feature')) . '">' . e(exmtrans('plugin_distribution.open_feature')) . '</a>';
            $only = static::adminOnlyNote();
            // APP_KEY is still the one of the download zip: others have it too (the security check says how)
            if (\Exceedone\Exment\Services\SystemRequire\Security\AppKeySecurity::isShipped()) {
                admin_error(
                    exmtrans('security_check.item.app_key.label'),
                    admin_html_message(e(exmtrans('security_check.item.app_key.shipped_warning')) . '<br>' . e(exmtrans('security_check.item.app_key.shipped_fix'))
                        . '<br><a href="' . e(admin_url('security_check')) . '">' . e(exmtrans('security_check.header')) . '</a>' . $only)
                );
            } elseif (\Exceedone\Exment\Services\SystemRequire\Security\AppKeySecurity::onlyPreviousShipped()) {
                // the key was changed (rotate), but the one of the zip is still read: the steps left
                admin_error(
                    exmtrans('security_check.item.app_key.label'),
                    admin_html_message(e(exmtrans('security_check.item.app_key.previous_shipped_warning')) . '<br>' . e(exmtrans('security_check.item.app_key.previous_shipped_fix'))
                        . '<br><a href="' . e(admin_url('security_check')) . '">' . e(exmtrans('security_check.header')) . '</a>' . $only)
                );
            }
            // composer.json keeps composer update from bringing a new version (no error is shown there)
            $this->showUpgradeBlock($only);
            foreach (\Exceedone\Exment\Services\PluginDistribution\AdminNotices::security() as $item) {
                // a notice (a warning), not an error: nothing is broken, an update is waiting
                admin_warning(
                    exmtrans('plugin_distribution.notice_security_subject', ['name' => $item['label']]),
                    admin_html_message(e(exmtrans('plugin_distribution.notice_security', ['name' => $item['label'], 'version' => $item['version']]))
                        . ($item['note'] !== '' ? '<br>' . e($item['note']) : '') . '<br>' . $link . $only)
                );
            }
            // a formula of a total the site changed, kept by the update of the pack (the server writes the total with the tax)
            foreach (\Exceedone\Exment\Services\FeaturePacks::notices() as $notice) {
                if (!str_starts_with($notice, 'formula:')) {
                    continue;
                }
                [$tableName, $columnName] = array_pad(explode('.', substr($notice, 8), 2), 2, '');
                $table = \Exceedone\Exment\Model\CustomTable::getEloquent($tableName);
                $column = isset($table) ? \Exceedone\Exment\Model\CustomColumn::getEloquent($columnName, $table) : null;
                if (!isset($table, $column)) {
                    continue;
                }
                admin_warning(
                    exmtrans('feature.pack_formula_kept_subject'),
                    admin_html_message(e(exmtrans('feature.pack_formula_kept', ['table' => $table->table_view_name, 'column' => $column->column_view_name]))
                        . '<br><a href="' . e(admin_urls('column', $table->table_name, $column->id, 'edit')) . '">' . e(exmtrans('feature.pack_formula_open')) . '</a>'
                        . $only . static::noticesKnownScript())
                );
            }
            // encrypted values whose key is not here, found by the last check of the keys (ISS03002): ids and numbers only
            $check = \Exceedone\Exment\Services\Encryption\DataKeyCheck::last();
            // (where the server is the operator's, as a SaaS, the site cannot fix it: not told here)
            if (\Exceedone\Exment\Services\Encryption\DataKeyCheck::hasProblem($check) && \Exceedone\Exment\Services\SystemRequire\Security\SecurityCheck::serverItemsShown()) {
                $keys = \Exceedone\Exment\Services\Encryption\DataKeyCheck::describe(array_merge((array) array_get($check, 'missing', []), (array) array_get($check, 'failed', [])));
                admin_error(
                    exmtrans('security_check.item.data_key_read.notice_subject'),
                    admin_html_message(e(exmtrans('security_check.item.data_key_read.notice', ['at' => array_get($check, 'at'), 'keys' => $keys]))
                        . '<br><a href="' . e(admin_url('security_check')) . '">' . e(exmtrans('security_check.item.data_key_read.label')) . '</a>' . $only)
                );
            }
            // the prefixes of the URLs in .env collide (ISS03105): the site goes on as it is
            $problems = \Exceedone\Exment\Services\Site\RoutePrefixes::problems();
            if (count($problems) > 0) {
                $lines = [];
                foreach ($problems as $layer => $error) {
                    $lines[] = e(\Exceedone\Exment\Services\Site\RoutePrefixMessages::message($layer, $error));
                }
                admin_warning(
                    exmtrans('install.route_prefix.notice_subject'),
                    admin_html_message(e(exmtrans('install.route_prefix.notice')) . '<br>' . implode('<br>', $lines) . $only)
                );
            }
            // a site updated to 8.0: the tables created from now on are typed columns (StorageDefaults), told once
            if (\Exceedone\Exment\Services\Storage\StorageDefaults::noticePending()) {
                admin_info(exmtrans('system.storage_new_table_notice_subject'), admin_html_message(e(exmtrans('system.storage_new_table_notice'))
                    . '<br><a href="' . e(admin_url('system') . '?advanced=1') . '">' . e(exmtrans('system.storage_new_table_notice_open')) . '</a>' . $only . static::noticesKnownScript()));
            }
            $features = \Exceedone\Exment\Services\PluginDistribution\AdminNotices::newFeatures();
            if (count($features) > 0) {
                admin_info(exmtrans('plugin_distribution.notice_features_subject'), admin_html_message(e(exmtrans('plugin_distribution.notice_features', ['names' => implode(', ', $features)])) . '<br>' . $link . $only . static::noticesKnownScript()));
            }
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the notices to the administrators: ' . $e->getMessage());
        }
    }

    /**
     * composer.json keeps `composer update` from bringing a new version of Exment, without an
     * error: the causes and the command that fixes them. Not on a server whose items are the
     * operator's (a SaaS).
     */
    protected function showUpgradeBlock(string $only): void
    {
        try {
            if (!\Exceedone\Exment\Services\SystemRequire\Security\SecurityCheck::serverItemsShown()) {
                return;
            }
            // only the causes that stop the update for sure (the others are in the security check)
            $causes = \Exceedone\Exment\Services\SystemRequire\Security\UpgradeBlockSecurity::blockingCauses(\Exceedone\Exment\Services\SystemRequire\Security\UpgradeBlockSecurity::causes());
            if (count($causes) === 0) {
                return;
            }
            $list = '';
            foreach (\Exceedone\Exment\Services\SystemRequire\Security\UpgradeBlockSecurity::causeTexts($causes) as $text) {
                $list .= '<li>' . e($text) . '</li>';
            }
            $command = \Exceedone\Exment\Services\SystemRequire\Security\UpgradeBlockSecurity::fixCommand();
            admin_warning(
                exmtrans('security_check.item.upgrade_block.notice_title'),
                admin_html_message(e(exmtrans('security_check.item.upgrade_block.warning'))
                    . '<ul style="margin:4px 0;">' . $list . '</ul>'
                    . e(exmtrans('security_check.item.upgrade_block.fix'))
                    . ($command !== '' ? '<pre class="exment-upgrade-block-command" style="white-space:pre-wrap;word-break:break-all;margin:4px 0;">' . e($command) . '</pre>' : '')
                    // the same with composer, folded
                    . ($command !== \Exceedone\Exment\Services\SystemRequire\Security\UpgradeBlockSecurity::FALLBACK_COMMAND
                        ? '<details class="exment-upgrade-block-fallback" style="margin:4px 0;"><summary>' . e(exmtrans('security_check.item.upgrade_block.fallback')) . '</summary>'
                            . '<pre style="white-space:pre-wrap;word-break:break-all;margin:4px 0;">' . e(\Exceedone\Exment\Services\SystemRequire\Security\UpgradeBlockSecurity::FALLBACK_COMMAND) . '</pre></details>'
                        : '')
                    . '<a href="' . e(admin_url('security_check')) . '">' . e(exmtrans('security_check.header')) . '</a>' . $only)
            );
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the check of composer.json: ' . $e->getMessage());
        }
    }

    /**
     * The × of the notice of new features remembers it (FeatureController::noticesKnown):
     * the close of the alert alone would bring it back on the next page.
     */
    protected static function noticesKnownScript(): string
    {
        $url = json_encode(admin_url('feature/notices_known'));
        return '<span class="exment-features-notice" hidden></span><script>(function(){if(window.exmentFeaturesNotice){return;}window.exmentFeaturesNotice=true;'
            . 'document.addEventListener("click",function(e){var t=e.target;if(!t||!t.closest){return;}'
            . 'if(!t.closest("[data-bs-dismiss=alert],[data-dismiss=alert],.close,.btn-close")){return;}'
            . 'var a=t.closest(".alert");if(!a||!a.querySelector(".exment-features-notice")){return;}'
            . 'var m=document.querySelector("meta[name=csrf-token]");'
            . 'fetch(' . $url . ',{method:"POST",credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest","X-CSRF-TOKEN":m?m.content:""}});'
            . '},true);})();</script>';
    }

    // @phpstan-ignore-next-line
    protected function showVersionUpdate()
    {
        // if system admin, check version
        if (!\Exment::user()->hasPermission(Permission::SYSTEM)) {
            return;
        }

        if (boolval(config('exment.disable_latest_version_dashboard', false))) {
            return;
        }

        $versionCheck = \Exment::checkLatestVersion();
        if ($versionCheck === SystemVersion::HAS_NEXT) {
            list($latest, $current) = \Exment::getExmentVersion();
            // admin-core 2 shows the alerts as text: the content is marked as HTML (admin_html_message()),
            // and its values are escaped here
            $title = exmtrans("system.version_old") . ' (' . $latest . ')';
            if (\Exment::needsManualUpdate()) {
                // a version that "composer update" cannot reach: the steps of the manual for it
                $content = esc_html(\Exment::getManualUpdateNotice($latest))
                    . '<br><a href="' . esc_html(\Exment::getManualUrl(\Exment::getManualUpdatePath($latest))) . '" target="_blank" rel="noopener noreferrer">'
                    . esc_html(exmtrans('system.version_needs_manual_link')) . '</a>';
            } else {
                $content = '<a href="'. esc_html(\Exment::versionUpdateUrl()).'">'.esc_html(exmtrans("system.update_guide")).'</a>';
            }
            // the one line on the server (SSH); composer is never run from the screens
            // only when the line of the site has a newer version (a newer version of another line
            // alone is not brought by it)
            if (\Exceedone\Exment\Services\Update\SiteUpgrade::enabled()
                && \Exment::hasNewerVersionInLine(\Exceedone\Exment\Services\Update\SiteUpgrade::LINE)) {
                $content .= '<br>' . esc_html(exmtrans('system.version_upgrade_command', [
                    'line' => \Exceedone\Exment\Services\Update\SiteUpgrade::LINE,
                    'command' => \Exceedone\Exment\Services\Update\UpgradeHint::NEW_VERSION,
                ]));
            }
            admin_info($title, admin_html_message($content . static::adminOnlyNote()));
        }
    }

    /**
     * The line under a notice for the system administrators: the others never see
     * it, and could not act on it (they cannot update or turn features on).
     */
    protected static function adminOnlyNote(): string
    {
        return '<br><small>' . e(exmtrans('common.notice_admin_only')) . '</small>';
    }

    /**
     * create share form
     */
    // @phpstan-ignore-next-line
    public function shareClick(Request $request, $id)
    {
        $model = Dashboard::getEloquent($id);
        // the dialog, like its save (sendShares), is for whoever may edit the dashboard: the
        // button is shown to them alone, the request itself is open to anyone who may view it
        if (!isset($model) || !$model->hasEditPermission()) {
            return getAjaxResponse(['result' => false, 'toastr' => trans('admin.deny')]);
        }

        $form = DataShareAuthoritable::getShareDialogForm($model);

        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => exmtrans('common.shared')
        ]);
    }

    /**
     * set share users organizations
     */
    // @phpstan-ignore-next-line
    public function sendShares(Request $request, $id)
    {
        // get custom view
        $model = Dashboard::getEloquent($id);
        return DataShareAuthoritable::saveShareDialogForm($model);
    }
}
