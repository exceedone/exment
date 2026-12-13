<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\System;
//use ExmentAdminCore\Admin\Controllers\HasResourceActions;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Layout\Column;
use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Layout\Row;
use ExmentAdminCore\Admin\Tree;
use ExmentAdminCore\Admin\Widgets\Box;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use ExmentAdminCore\Admin\Facades\Admin;

class MenuController extends AdminControllerBase
{
    use HasResourceActions;
    use ExmentControllerTrait;

    public function __construct()
    {
        $this->setPageInfo(trans('admin.menu'), trans('admin.menu'), exmtrans('menu.description'), 'fa-bars');
    }

    /**
     * Index interface.
     *
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $this->AdminContent($content);
        return
            $content->row(function (Row $row) {
                $row->column(7, '<p class="exm-menu-arrange-link"><a class="btn btn-default btn-sm" href="' . esc_html(admin_url('auth/menu_arrange')) . '"><i class="fa fa-sort-amount-asc"></i> ' . esc_html(exmtrans('menu.arrange.button')) . '</a></p>' . $this->treeView()->render());

                $row->column(5, function (Column $column) {
                    $form = new \ExmentAdminCore\Admin\Widgets\Form();
                    $form->action(admin_url('auth/menu'));

                    $this->createMenuForm($form);
                    $form->hidden('_token')->default(csrf_token());

                    $column->append((new Box(trans('admin.new'), $form))->style('success'));
                });
            });
    }

    /**
     * "Arrange in the standard order": what changes, and the buttons to do it or undo it.
     *
     * @return Content
     */
    public function arrange(Request $request, Content $content)
    {
        $this->AdminContent($content);
        $arranger = new \Exceedone\Exment\Services\MenuArranger();
        $plan = $arranger->plan();

        $html = '<p>' . esc_html(exmtrans('menu.arrange.description')) . '</p>';
        if (count($plan) === 0) {
            $html .= '<p class="text-muted">' . esc_html(exmtrans('menu.arrange.nothing')) . '</p>';
        } else {
            $html .= '<table class="table table-condensed"><thead><tr><th>' . esc_html(exmtrans('menu.title')) . '</th><th>' . esc_html(exmtrans('menu.arrange.from')) . '</th><th>' . esc_html(exmtrans('menu.arrange.to')) . '</th></tr></thead><tbody>';
            foreach ($plan as $change) {
                $html .= '<tr><td>' . esc_html($change['title']) . '</td><td>' . esc_html($change['from']) . '</td><td>' . esc_html($change['to']) . '</td></tr>';
            }
            $html .= '</tbody></table>';
            $html .= '<form method="post" action="' . esc_html(admin_url('auth/menu_arrange')) . '" style="display:inline-block" onsubmit="return confirm(' . esc_html(strval(json_encode(exmtrans('menu.arrange.confirm')))) . ')">'
                . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
                . '<button type="submit" class="btn btn-primary"><i class="fa fa-sort-amount-asc"></i> ' . esc_html(exmtrans('menu.arrange.run')) . '</button></form> ';
        }
        if ($arranger->canRestore()) {
            $html .= '<form method="post" action="' . esc_html(admin_url('auth/menu_arrange/restore')) . '" style="display:inline-block" onsubmit="return confirm(' . esc_html(strval(json_encode(exmtrans('menu.arrange.restore_confirm')))) . ')">'
                . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
                . '<button type="submit" class="btn btn-default"><i class="fa fa-undo"></i> ' . esc_html(exmtrans('menu.arrange.restore')) . '</button></form> ';
        }
        $html .= ' <a class="btn btn-default" href="' . esc_html(admin_url('auth/menu')) . '">' . esc_html(trans('admin.back')) . '</a>';

        $content->row((new Box(exmtrans('menu.arrange.button'), $html))->style('info'));

        // a site with the menu before 8.0.0: the groups of the admin screens of a new site, when the administrator chooses them (ISS03082)
        if (!$arranger->siteGrouped()) {
            $grouped = new \Exceedone\Exment\Services\MenuArranger(true);
            $groupedPlan = $grouped->plan();
            $html = '<p>' . esc_html(exmtrans('menu.arrange.grouped_description')) . '</p>';
            if (count($groupedPlan) > 0) {
                $html .= '<table class="table table-condensed exm-menu-arrange-grouped"><thead><tr><th>' . esc_html(exmtrans('menu.title')) . '</th><th>' . esc_html(exmtrans('menu.arrange.from')) . '</th><th>' . esc_html(exmtrans('menu.arrange.to')) . '</th></tr></thead><tbody>';
                foreach ($groupedPlan as $change) {
                    $html .= '<tr><td>' . esc_html($change['title']) . '</td><td>' . esc_html($change['from']) . '</td><td>' . esc_html($change['to']) . '</td></tr>';
                }
                $html .= '</tbody></table>';
                $html .= '<form method="post" action="' . esc_html(admin_url('auth/menu_arrange')) . '" style="display:inline-block" onsubmit="return confirm(' . esc_html(strval(json_encode(exmtrans('menu.arrange.grouped_confirm')))) . ')">'
                    . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
                    . '<input type="hidden" name="layout" value="grouped">'
                    . '<button type="submit" class="btn btn-primary"><i class="fa fa-th-list"></i> ' . esc_html(exmtrans('menu.arrange.grouped_run')) . '</button></form> ';
            }
            $content->row((new Box(exmtrans('menu.arrange.grouped_button'), $html))->style('default'));
        }
        return $content;
    }

    /**
     * Arrange the menu in the standard order.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function arrangeRun(Request $request)
    {
        // the groups of the admin screens of 8.0.0, when the administrator chose them; else the layout the site has
        $count = (new \Exceedone\Exment\Services\MenuArranger($request->input('layout') === 'grouped' ? true : null))->arrange();
        admin_toastr(exmtrans('menu.arrange.done', ['count' => $count]));
        return redirect(admin_url('auth/menu'));
    }

    /**
     * Put the menu back as it was before arranging it.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function arrangeRestore(Request $request)
    {
        $done = (new \Exceedone\Exment\Services\MenuArranger())->restore();
        admin_toastr(exmtrans($done ? 'menu.arrange.restored' : 'menu.arrange.nothing_to_restore'), $done ? 'success' : 'warning');
        return redirect(admin_url('auth/menu'));
    }

    /**
     * Redirect to edit page.
     *
     * @param Request $request
     * @param Content $content
     * @param $id
     * @return Content|\Illuminate\Http\RedirectResponse
     */
    public function show(Request $request, Content $content, $id)
    {
        return redirect()->route('menu.edit', ['menu' => $id]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param int $id
     *
     * @return \Illuminate\Http\Response
     */
    public function update($id)
    {
        return $this->form($id)->update($id);
    }

    /**
     * @return \ExmentAdminCore\Admin\Tree
     */
    protected function treeView()
    {
        // with the menus of the features not used, to move or remove them, marked
        // (Services\MenuVisibility); not taken out for the user who edits
        return new Tree((new Menu())->withHidden(), function (Tree $tree) {
            $tree->disableCreate();

            $tree->branch(function ($branch) {
                switch ($branch['menu_type']) {
                    case MenuType::PLUGIN:
                        $icon = null;
                        $uri = array_get($branch, 'uri');
                        break;
                    case MenuType::TABLE:
                        $icon = $branch['icon'];
                        $uri = isset($branch['uri']) ? $branch['uri'] : url_join('data', $branch['table_name']);
                        break;
                    case MenuType::SYSTEM:
                        $icon = $branch['icon'];
                        $uri = array_get(\Exceedone\Exment\Services\CoreExtensions::systemMenus(), "{$branch['menu_name']}.uri");
                        break;
                    case MenuType::PARENT_NODE:
                        $icon = $branch['icon'] ?? null;
                        $uri = null;
                        break;
                    default:
                        $icon = $branch['icon'] ?? null;
                        $uri = $branch['uri'] ?? null;
                        break;
                }

                // the title in the language of the user, as the menu of the pages shows it; the
                // stored title (what the form edits) after it when it is not the same
                $stored = strval($branch['title']);
                $shown = \Exceedone\Exment\Services\MenuTitle::shownTitle($branch);
                $shown = is_string($shown) && trim($shown) !== '' ? $shown : $stored;
                $payload = "<i class='fa {$icon}'></i>&nbsp;<strong>" . esc_html($shown) . "</strong>";
                if (trim($shown) !== trim($stored)) {
                    // full-width parentheses in Japanese and Chinese, " (...)" in the other languages
                    $payload .= \Illuminate\Support\Str::startsWith(strval(app()->getLocale()), ['ja', 'zh'])
                        ? "<small class=\"text-muted exm-menu-stored-title\">（" . esc_html($stored) . "）</small>"
                        : " <small class=\"text-muted exm-menu-stored-title\">(" . esc_html($stored) . ")</small>";
                }
                if (boolval($branch['feature_hidden'] ?? false)) {
                    // a small icon (its words in the tooltip): a badge took the width of the name
                    $hidden = esc_html(exmtrans('menu.feature_hidden'));
                    $payload .= "&nbsp;<i class=\"fa fa-eye-slash text-muted exm-menu-feature-hidden\" title=\"{$hidden}\" aria-label=\"{$hidden}\" role=\"img\" data-bs-toggle=\"tooltip\"></i>";
                }

                if (!isset($branch['children'])) {
                    if (!admin_is_valid_url($uri)) {
                        $esc_uri = esc_html(trim(admin_base_path($uri), '/'));
                        $uri = admin_url($uri);
                    } else {
                        $esc_uri = esc_html($uri);
                    }

                    $payload .= "&nbsp;&nbsp;&nbsp;<a href=\"$uri\" class=\"dd-nodrag\">$esc_uri</a>";
                }

                return $payload;
            });
        });
    }

    /**
     * Make a form builder.
     *
     * @return Form
     */
    // @phpstan-ignore-next-line
    public function form($id = null)
    {
        return Menu::form(function (Form $form) use ($id) {
            $this->createMenuForm($form, $id);
        });
    }

    // @phpstan-ignore-next-line
    protected function createMenuForm($form, $id = null)
{
    // Get setting menu object
    $menu = Menu::find($id);

    // Set controller
    $contoller = $this;
    $form->select('parent_id', trans('admin.parent_id'))->options(Menu::selectOptions());
    $form->select('menu_type', exmtrans("menu.menu_type"))->options(MenuType::transArray("menu.menu_type_options"))
        ->load('menu_target', admin_url('webapi/menu/menutype'))
        ->required();

    $form->select('menu_target', exmtrans("menu.menu_target"))
        ->attribute(['data-changedata' => json_encode(
            ['getitem' =>
                [  'uri' => admin_url('webapi/menu/menutargetvalue')
                    , 'key' => ['menu_type']
                ]
            ]
        ), 'data-filter' => json_encode([
            'key' => 'menu_type', 'readonlyValue' => [MenuType::CUSTOM, MenuType::PARENT_NODE]
        ])])
        ->options(function ($value, $field, $model) use ($menu, $contoller) {
            // Get menu type
            $menu_type = $contoller->getMenuTypeValue($field, $menu);

            if (!isset($menu_type)) {
                return [];
            }

            // Get model
            return $contoller->getMenuType($menu_type, false);
        })
        ->attribute([
            'data-linkage' => json_encode(['menu_target_view' => admin_url('webapi/menu/menutargetview')])
        ]);
        
    $form->select('menu_target_view', exmtrans("menu.menu_target_view"))
        ->attribute(['data-filter' => json_encode([
            'key' => 'menu_type', 'value' => [MenuType::TABLE]
        ])])
        ->rules('nullable')
        ->options(function ($value, $field) use ($menu, $contoller) {
            $menu_type = $contoller->getMenuTypeValue($field, $menu);
            if ($menu_type != MenuType::TABLE) {
                return [];
            }

            // Check $value or $field->data()
            $custom_table = null;
            if (isset($value) && $value !== false) {
                $custom_view = CustomView::getEloquent($value);
                $custom_table = $custom_view ? $custom_view->custom_table : null;
            } elseif (!is_nullorempty($field->data())) {
                $custom_table = CustomTable::getEloquent(array_get($field->data(), 'menu_target'));
            }

            if (!isset($custom_table)) {
                return [];
            }

            return $contoller->getViewList($custom_table, false);
        });

    $uriField = $form->text('uri', trans('admin.uri'))
        ->attribute([
            'data-filter' => json_encode([
                'key' => 'menu_type',
                'readonlyValue' => [MenuType::SYSTEM, MenuType::PLUGIN, MenuType::TABLE, MenuType::PARENT_NODE]
            ])
        ]);
        
    if (!isset($id)) {
        $form->text('menu_name', exmtrans("menu.menu_name"))
        ->required()
        ->rules(
            [
                Rule::unique(config('admin.database.menu_table'))->ignore($id),
                "max:40",
                'regex:/'.Define::RULES_REGEX_ALPHANUMERIC_UNDER_HYPHEN.'/'
            ]
        )->help(exmtrans('common.help_code'));
    } else {
        $form->display('menu_name', exmtrans("menu.menu_name"));
    }
    $form->text('title', exmtrans("menu.title"))->required()->rules("max:40");
    // the title in the other languages (ISS02859)
    \Exceedone\Exment\Services\NameLocales::addEmbeds($form, exmtrans("menu.title"));
    $form->icon('icon', trans('admin.icon'))->required()->default('');
    // a parent menu (a group): the role groups it is shown to (empty: everyone)
    $form->multipleSelect('visible_role_groups', exmtrans('menu.visible_role_groups'))
        ->options(function () {
            return \Exceedone\Exment\Model\RoleGroup::orderBy('role_group_order')->orderBy('id')->pluck('role_group_view_name', 'id')->toArray();
        })
        ->attribute(['data-filter' => json_encode(['key' => 'menu_type', 'value' => [MenuType::PARENT_NODE]])])
        ->help(exmtrans('menu.visible_role_groups_help'));
    $form->hidden('order');

    $tableTypeValue = MenuType::TABLE;
    
    // CSS to handle menu_target_view field visibility
    Admin::style("
        .form-group:has(select[name='menu_target_view']) {
            display: none !important;
        }
        .menu-target-view-visible .form-group:has(select[name='menu_target_view']) {
            display: flex !important;
        }
    ");
    
    // JavaScript to handle show/hide menu_target_view field
   Admin::script("
    function toggleMenuFields() {
        var menuType = $('select[name=\"menu_type\"]').val();
        var formContainer = $('form').closest('.box, .card, .content');

        var targetViewField = $('select[name=\"menu_target_view\"]');
        var uriField = $('input[name=\"uri\"]');
        var menuTargetField = $('select[name=\"menu_target\"]');

         // If menu_type is not selected yet → do nothing
        if (!menuType) {
             // Keep menu_target_view visible as it is
            formContainer.removeClass('menu-target-view-visible');
            targetViewField.prop('disabled', false);
            uriField.prop('disabled', false);
            menuTargetField.prop('disabled', false);
            return;
        }

         // Reset menu_target_view visibility
        formContainer.removeClass('menu-target-view-visible');

        if (menuType == '{$tableTypeValue}') {
            // TABLE → show target view, enable all fields
            formContainer.addClass('menu-target-view-visible');
            targetViewField.prop('disabled', false);
            uriField.prop('disabled', false);
            menuTargetField.prop('disabled', false);
        } else if (menuType == '" . MenuType::PARENT_NODE . "') {
            //  // PARENT_NODE → hide target view, disable uri and target
            targetViewField.prop('disabled', true).val('');
            uriField.val('').prop('disabled', true);
            menuTargetField.val('').prop('disabled', true);
        } else if (menuType == '" . MenuType::CUSTOM . "') {
             // CUSTOM → hide target view, enable uri, disable target
            targetViewField.prop('disabled', true).val('');
            uriField.prop('disabled', false);
            menuTargetField.val('').prop('disabled', true);
        } else if (menuType == '" . MenuType::SYSTEM . "' || menuType == '" . MenuType::PLUGIN . "') {
            // SYSTEM / PLUGIN → keep menu_target selectable (it identifies the system page or plugin)
            targetViewField.prop('disabled', true).val('');
            uriField.prop('disabled', true);
            menuTargetField.prop('disabled', false);
        } else {
            // Default fallback
            targetViewField.prop('disabled', true).val('');
            uriField.prop('disabled', true);
            menuTargetField.prop('disabled', true);
        }
    }

    toggleMenuFields();

    $(document).ready(function() {
        toggleMenuFields();
        $('select[name=\"menu_type\"]').on('change', function() {
            toggleMenuFields();
        });
    });
");



    $form->saving(function ($form) {
        // Handle menu_target_view before validate and save
        if ($form->menu_type != MenuType::TABLE) {
            $form->menu_target_view = null;
        }

        if (in_array($form->menu_type, [MenuType::CUSTOM, MenuType::PARENT_NODE])) {
            $form->menu_target = null;
        }
        // the role groups are for a parent menu only
        if ($form->menu_type != MenuType::PARENT_NODE) {
            $form->visible_role_groups = [];
        }
        // Whether set order
        $isset_order = false;
        // Get parent id
        $parent_id = $form->parent_id;

        // Get id
        $id = $form->model()->id;
        // If not set id (create), set order
        if (!isset($id)) {
            $isset_order = true;
        }
        // If set id (update), check whether parent id changed
        else {
            $model_parent_id = $form->model()->parent_id;
            $isset_order = ($model_parent_id != $parent_id);
        }

        // Get same parent_id count
        if ($isset_order) {
            $query = Menu::where('parent_id', $parent_id);
            if (isset($id)) {
                $query->where('id', '<>', $id);
            }
            $count = $query->count();
            // Set order as $count+1
            $form->order = $count + 1;
        }
    });
}
    // menu_type and menutargetvalue --------------------------------------------------

    // get menu type(calling from menu_type)
    // @phpstan-ignore-next-line
    public function menutype(Request $request)
    {
        $type = $request->input('q');
        return $this->getMenuType($type, true);
    }

    // get menu target view(calling from menu_target)
    // @phpstan-ignore-next-line
    public function menutargetview(Request $request)
    {
        $menu_target = $request->input('q');
        return $this->getViewList($menu_target, true);
    }

    /**
     * get view option array
     * @param string $menu_target string
     * @param boolean $isApi is api. if true, return id and value array. if false, return array(key:id, value:name)
     */
    /**
     * @param $custom_table
     * @param bool $isApi
     * @return array|mixed[]
     */
    // @phpstan-ignore-next-line
    protected function getViewList($custom_table, $isApi)
    {
        $custom_table = CustomTable::getEloquent($custom_table);
        if (!$custom_table) {
            return [];
        }

        $options = [];

        CustomView::where('view_type', ViewType::SYSTEM)
            ->where('custom_table_id', $custom_table->id)
            ->where('view_kind_type', '<>', ViewKindType::FILTER)->get()->each(function ($item) use (&$options) {
                $options[] = ['id' => $item->id, 'text' =>  $item->view_view_name ];
            });

        // if api, return
        if ($isApi) {
            return $options;
        }
        // if not api, return key:id, value:text array
        return collect($options)->pluck('text', 'id')->toArray();
    }

    /**
     * get menu type option array
     * @param string $type string
     * @param boolean $isApi is api. if true, return id and value array. if false, return array(key:id, value:name)
     */
    // @phpstan-ignore-next-line
    protected function getMenuType($type, $isApi)
    {
        $options = [];
        switch ($type) {
            case MenuType::SYSTEM:
                foreach (\Exceedone\Exment\Services\CoreExtensions::systemMenus() as $k => $value) {
                    if (!$this->isAddSystemMenuOptions($k, $value)) {
                        continue;
                    }
                    $options[] = ['id' => $k, 'text' => exmtrans("menu.system_definitions.".$k) ];
                }
                break;
            case MenuType::PLUGIN:
                $options = [];
                foreach (Plugin::getByPluginTypes(PluginType::PLUGIN_TYPE_SHOW_MENU()) as $value) {
                    $options[] = ['id' => $value->id, 'text' => $value->plugin_view_name];
                }
                break;
            case MenuType::TABLE:
                foreach (CustomTable::where('showlist_flg', true)->get() as $value) {
                    $options[] = ['id' => $value->id, 'text' => $value->table_view_name];
                }
                break;
        }

        // if api, return
        if ($isApi) {
            return $options;
        }
        // if not api, return key:id, value:text array
        return collect($options)->pluck('text', 'id')->toArray();
    }

    // @phpstan-ignore-next-line
    public function menutargetvalue(Request $request)
    {
        $type = $request->input('menu_type');
        $value = $request->input('value');
        switch ($type) {
            case MenuType::SYSTEM:
                $item = array_get(\Exceedone\Exment\Services\CoreExtensions::systemMenus(), $value);
                $result = [
                    'menu_name' => $value,
                    'title' => exmtrans("menu.system_definitions.".$value),
                    'icon' => array_get($item, 'icon'),
                    'uri' => array_get($item, 'uri'),
                ];
                break;
            case MenuType::PLUGIN:
                $item = Plugin::getEloquent($value);
                $result = [
                    'menu_name' => array_get($item, 'plugin_name'),
                    'title' => array_get($item, 'plugin_view_name'),
                    'icon' => array_get($item, 'options.icon'),
                    'uri' => $item->getRouteUri(),
                ];
                break;
            case MenuType::TABLE:
                $item = CustomTable::getEloquent($value);
                $result = [
                    'menu_name' => array_get($item, 'table_name'),
                    'title' => array_get($item, 'table_view_name'),
                    'icon' => array_get($item, 'options.icon'),
                    'uri' => array_get($item, 'table_name'),
                ];
                break;
            case MenuType::CUSTOM:
                $result = [
                    'menu_name' => '',
                    'title' => '',
                    'icon' => '',
                    'uri' => '',
                ];
                break;
            case MenuType::PARENT_NODE:
                $result = [
                    'menu_name' => '',
                    'title' => '',
                    'icon' => '',
                    'uri' => '#',
                ];
                break;
        }

        if (!isset($result) || is_nullorempty(array_get($result, 'menu_name'))) {
            return [];
        }


        // check same menu name
        $menu_name_base = array_get($result, 'menu_name');
        $menu_name = $menu_name_base;
        $menus = Menu::all();

        for ($i = 1; $i < 1000; $i++) {
            if (!$menus->contains(function ($menu) use ($menu_name) {
                return $menu_name == $menu->menu_name;
            })) {
                $result['menu_name'] = $menu_name;
                return $result;
            }

            $menu_name = "{$menu_name_base}_{$i}";
        }

        return $result;
    }

    /**
     * Whether is add system menu options
     *
     * @param string $k
     * @param mixed $value
     * @return boolean
     */
    protected function isAddSystemMenuOptions($k, $value)
    {
        if ($k == 'role_group') {
            return System::permission_available();
        } elseif ($k == 'api_setting') {
            return System::api_available();
        } elseif ($k == 'notify') {
            return false;
        } elseif ($k == 'meili_filter' || $k == 'meili_dictionary') {
            // Both screens only configure the Meilisearch global search.
            return boolval(config('meilisearch.global_search'));
        }

        return true;
    }


    // @phpstan-ignore-next-line
    protected function getMenuTypeValue($field, $menu = null)
    {
        // get menu type
        $menu_type = null;
        if ($field) {
            $menu_type = array_get($field->data(), 'menu_type');
        }
        if (!$menu_type && request()->has('menu_type')) {
            $menu_type = request()->get('menu_type');
        }
        if (!$menu_type && isset($menu)) {
            $menu_type = array_get($menu, 'menu_type');
        }

        return $menu_type;
    }
}
