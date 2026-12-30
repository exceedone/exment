<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiTableAccess;
use Exceedone\Exment\Services\Storage\ValueKey;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Facades\Admin;
use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Layout\Row;
use ExmentAdminCore\Admin\Grid\Linker;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Validator\ExmentCustomValidator;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Form\Tools;
use Exceedone\Exment\Form\Widgets\ModalForm;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\FilterType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyActionTarget;
use Exceedone\Exment\Enums\NotifySavedType;
use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\FormActionType;
use Exceedone\Exment\Enums\MultisettingType;
use Exceedone\Exment\Enums\ShareTrigger;
use Exceedone\Exment\Enums\SharePermission;
use Exceedone\Exment\Enums\CompareColumnType;
use Exceedone\Exment\Enums\ShowPositionType;
use Exceedone\Exment\Enums\DataSubmitRedirectEx;
use Exceedone\Exment\Enums\DataScanSubmitRedirect;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Services\TableService;

class CustomTableController extends AdminControllerBase
{
    use HasResourceActions;

    // @phpstan-ignore-next-line
    protected $exists = false;

    public function __construct()
    {
        $this->setPageInfo(exmtrans("custom_table.header"), exmtrans("custom_table.header"), exmtrans("custom_table.description"), 'fa-table');
    }

    /**
     * Index interface.
     *
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $content = $this->AdminContent($content);

        /** @phpstan-ignore-next-line constructor expects string, ExmentAdminCore\Admin\Grid given*/
        $row = new Row($this->grid());
        $row->class(['block_custom_table']);

        return $content->row($row);
    }
    /**
     * Active qrcode setting
     *
     * @param Request $request
     * @param string|int|null $id
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function qrcodeActivate(Request $request, $id)
    {
        // @phpstan-ignore-next-line
        return $this->toggleActivateQr($request, $id, true);
    }

    /**
     * Deactive qrcode setting
     *
     * @param Request $request
     * @param string|int|null $id
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function qrcodeDeactivate(Request $request, $id)
    {
        // @phpstan-ignore-next-line
        return $this->toggleActivateQr($request, $id, false);
    }
    /**
     * Toggle activate and deactivate Qr
     *
     * @param Request $request
     * @param string $id
     * @param boolean $active_qr_flg
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected function toggleActivateQr(Request $request, $id, $active_qr_flg)
    {
        if (!$this->validateTable($id, Permission::CUSTOM_TABLE)) {
            return getAjaxResponse(['result' => false]);
        }
        $custom_table = CustomTable::getEloquent($id);
        $custom_table->setOption('active_qr_flg', $active_qr_flg);
        $custom_table->setOption('qr_use', true);
        $custom_table->save();
        return getAjaxResponse([
            'result'  => true,
            'message' => trans('admin.update_succeeded'),
        ]);
    }

    /**
     * Active jancode setting
     *
     * @param Request $request
     * @param string|int|null $id
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function jancodeActivate(Request $request, $id)
    {
        // @phpstan-ignore-next-line
        return $this->toggleActivateJancode($request, $id, true);
    }

    /**
     * Deactive jancode setting
     *
     * @param Request $request
     * @param string|int|null $id
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function jancodeDeactivate(Request $request, $id)
    {
        // @phpstan-ignore-next-line
        return $this->toggleActivateJancode($request, $id, false);
    }
    /**
     * Toggle activate and deactivate Jancode
     *
     * @param Request $request
     * @param string $id
     * @param boolean $active_jan_flg
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected function toggleActivateJancode(Request $request, $id, $active_jan_flg)
    {
        if (!$this->validateTable($id, Permission::CUSTOM_TABLE)) {
            return getAjaxResponse(['result' => false]);
        }
        $custom_table = CustomTable::getEloquent($id);
        $custom_table->setOption('active_jan_flg', $active_jan_flg);
        $custom_table->setOption('jan_use', true);
        $custom_table->save();
        return getAjaxResponse([
            'result'  => true,
            'message' => trans('admin.update_succeeded'),
        ]);
    }

    /**
     * Make a grid builder.
     *
     * @return Grid
     */
    protected function grid()
    {
        $grid = new Grid(new CustomTable());
        $grid->column('table_name', exmtrans("custom_table.table_name"))->sortable();
        $grid->column('table_view_name', exmtrans("custom_table.table_view_name"))->sortable();
        $grid->column('order', exmtrans("custom_table.order"))->sortable()->text();

        $grid->tools(function (Grid\Tools $tools) {
            $tools->disableBatchActions();
            /** @phpstan-ignore-next-line append() expects ExmentAdminCore\Admin\Grid\Tools\AbstractTool|string, Exceedone\Exment\Form\Tools\CustomTableMenuAjaxButton given */
            $tools->append(new Tools\CustomTableMenuAjaxButton());
        });

        $grid->disableExport();
        if (!\Exment::user()->hasPermission(Permission::CUSTOM_TABLE)) {
            $grid->disableCreateButton();
        }

        $grid->actions(function (Grid\Displayers\Actions $actions) {
            $actions->disableView();
            $actions->disableDelete();

            // add new multiple columns
            $linker = (new Linker())
                ->url(admin_urls('table', $actions->getKey(), 'edit').'?columnmulti=1')
                ->icon('fa-cogs')
                ->tooltip(exmtrans('custom_table.expand_setting'));
            $actions->append($linker);

            /** @var CustomTable $custom_table */
            $custom_table = $actions->row;

            // add custom column
            if ($custom_table->hasPermission(Permission::CUSTOM_TABLE)) {
                $linker = (new Linker())
                ->url(admin_urls('column', $custom_table->table_name))
                ->icon('fa-list')
                ->tooltip(exmtrans('change_page_menu.custom_column'));
                $actions->append($linker);
            }

            // add data
            if ($custom_table->hasPermission(Permission::AVAILABLE_VIEW_CUSTOM_VALUE)) {
                $linker = (new Linker())
                ->url($actions->row->getGridUrl())
                ->icon('fa-database')
                ->tooltip(exmtrans('change_page_menu.custom_value'));
                $actions->append($linker);
            }

            if (\Exment::user()->hasPermission(Permission::CUSTOM_TABLE) &&
                !in_array($custom_table->table_name, SystemTableName::SYSTEM_TABLE_NAME_MASTER())) {
                $actions->append((new Tools\ModalLink(
                    admin_urls('table', $actions->getKey(), 'copyModal'),
                    [
                        'icon' => 'fa-copy',
                        'modal_title' => exmtrans('common.copy_item', exmtrans('custom_table.table')),
                        'attributes' => [
                            'data-bs-toggle' => "tooltip",
                        ],
                    ]
                ))->render());
            }
        });

        // filter table --------------------------------------------------
        CustomTable::filterList($grid->model(), ['getModel' => false]);

        $grid->filter(function ($filter) {
            $filter->like('table_name', exmtrans("custom_table.table_name"));
            $filter->like('table_view_name', exmtrans("custom_table.table_view_name"));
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
        $form = new Form(new CustomTable());
        $has_parent = false;
        if (!isset($id)) {
            $form->text('table_name', exmtrans("custom_table.table_name"))
                ->required()
                ->rules("max:30|unique:".CustomTable::getTableName()."|regex:/".Define::RULES_REGEX_SYSTEM_NAME."/")
                ->help(sprintf(exmtrans('common.help.max_length'), 30) . exmtrans('common.help_code'));
        } else {
            $form->display('table_name', exmtrans("custom_table.table_name"));

            // get parent table
            $custom_table = CustomTable::getEloquent($id);
            $custom_relation_parent = CustomRelation::getRelationByChild($custom_table, RelationType::ONE_TO_MANY);
            $has_parent = isset($custom_relation_parent);

            // a small hint when the performance advice suggests the regular columns for this table (ISS03088):
            // the estimate kept by the count, read on this page only
            $plainHint = $custom_table instanceof CustomTable ? \Exceedone\Exment\Services\Tuning\PlainColumnEstimate::hintFor($custom_table) : null;
            if (isset($plainHint)) {
                $form->html(view('exment::tuning.table-hint', ['estimate' => $plainHint])->render())->plain();
            }
        }
        $form->text('table_view_name', exmtrans("custom_table.table_view_name"))
            ->required()
            ->rules("max:40")
            ->help(exmtrans('common.help.view_name'));
        $form->textarea('description', exmtrans("custom_table.field_description"))->rows(3);

        $form->number('order', exmtrans("custom_table.order"))->rules("integer")
            ->help(sprintf(exmtrans("common.help.order"), exmtrans('common.custom_table')));

        $form->exmheader(exmtrans('common.detail_setting'))->hr();

        $form->embeds('options', exmtrans("custom_column.options.header"), function ($form) use ($has_parent, $id) {
            $form->color('color', exmtrans("custom_table.color"))->help(exmtrans("custom_table.help.color"));
            $form->icon('icon', exmtrans("custom_table.icon"))->help(exmtrans("custom_table.help.icon"));
            // an emoji in place of the icon in the left menu (ISS00357)
            $form->text('emoji', exmtrans("custom_table.emoji"))
                ->attribute(['maxlength' => \Exceedone\Exment\Services\TableEmoji::MAX_LENGTH, 'style' => 'max-width:8em', 'placeholder' => '📁'])
                ->rules([function ($attribute, $value, $fail) {
                    if (!\Exceedone\Exment\Services\TableEmoji::valid(is_string($value) ? $value : null)) {
                        $fail(exmtrans('custom_table.emoji_invalid'));
                    }
                }])
                ->help(exmtrans("custom_table.help.emoji"));
            \Exceedone\Exment\Services\ScreenExtensions::call('custom_table.options', $form, $id);
            $form->switchbool('search_enabled', exmtrans("custom_table.search_enabled"))->help(exmtrans("custom_table.help.search_enabled"))->default("1")
            ;
            $form->switchbool('use_label_id_flg', exmtrans("custom_table.use_label_id_flg"))
                ->help(sprintf(exmtrans("custom_table.help.use_label_id_flg"), getManualUrl('table?id=' . \Exment::getManualAnchor('custom_table.help.use_label_id_flg_id'))))
                ->default("0")
            ;
            $form->switchbool('one_record_flg', exmtrans("custom_table.one_record_flg"))
                ->help(exmtrans("custom_table.help.one_record_flg"))
                ->default("0")
            ;
            // the lines of this table typed like a spreadsheet, where a form shows them as a table
            $form->switchbool('grid_input', exmtrans("custom_table.grid_input"))
                ->help(exmtrans("custom_table.help.grid_input"))
                ->default("0")
            ;
            $form->switchbool('attachment_flg', exmtrans("custom_table.attachment_flg"))->help(exmtrans("custom_table.help.attachment_flg"))
                ->default("1")
            ;
            $form->switchbool('comment_flg', exmtrans("custom_table.comment_flg"))
                ->help(exmtrans("custom_table.help.comment_flg"))
                ->default("1")
            ;
            $form->switchbool('revision_flg', exmtrans("custom_table.revision_flg"))->help(exmtrans("custom_table.help.revision_flg"))
                ->default("1")
                ->attribute(['data-filtertrigger' =>true])
            ;
            $form->number('revision_count', exmtrans("custom_table.revision_count"))->help(exmtrans("custom_table.help.revision_count"))
                ->min(0)
                ->max(500)
                ->default(config('exment.revision_count_default', 100))
                ->attribute(['data-filter' => json_encode(['key' => 'options_revision_flg', 'value' => "1"])])
            ;
            // the deleted data deleted for good after these days, kept in the archive (ISS00147)
            if (!isset($id) || \Exceedone\Exment\Services\TrashPurge::purgeable(CustomTable::getEloquent($id))) {
                $form->number(\Exceedone\Exment\Services\TrashPurge::OPTION, exmtrans("custom_table.deleted_keep_days"))
                    ->help(exmtrans("custom_table.help.deleted_keep_days"))
                    ->min(0)
                    ->rules('nullable|integer|min:0')
                ;
            }

            $form->select('data_submit_redirect', exmtrans("system.data_submit_redirect"))
                ->options(DataSubmitRedirectEx::transKeyArray("custom_table.data_submit_redirect_options"))
                ->default(DataSubmitRedirectEx::INHERIT)
                ->help(exmtrans("system.help.data_submit_redirect"));

            $form->switchbool('lazy_grid_enabled', exmtrans('custom_table.lazy_grid_enabled'))
                ->help(exmtrans('custom_table.help.lazy_grid_enabled'))
                ->default("0")
                ->rules('boolean');

            // what of the table an AI is given: shown while a feature that gives data to an AI
            // is on, or when it is opened (so it can be closed); kept either way. Only a system
            // administrator opens a table: the others see how it is
            $aiTable = isset($id) ? CustomTable::getEloquent($id) : null;
            $aiAccess = AiDataFilter::tableAccess($aiTable);
            if ((!isset($aiTable) || AiDataFilter::tableChoosable($aiTable)) && (AiDataFilter::settingShown() || $aiAccess !== AiDataFilter::ACCESS_NONE)) {
                $levels = AiTableAccess::labelsOf($aiTable);
                if (\Exment::user()->isAdministrator()) {
                    // not chosen: closed, or what a feature opens by itself (then "none" is a choice)
                    $aiDefault = AiDataFilter::defaultAccess($aiTable);
                    $aiAuto = $aiDefault !== AiDataFilter::ACCESS_NONE;
                    $form->select(AiDataFilter::TABLE_OPTION, exmtrans("custom_table.ai_access"))
                        ->options($aiAuto ? $levels : array_diff_key($levels, [AiDataFilter::ACCESS_NONE => null]))
                        ->placeholder($aiAuto ? strval(exmtrans('ai_tables.auto', ['level' => $levels[$aiDefault]])) : $levels[AiDataFilter::ACCESS_NONE])
                        ->rules('nullable|in:' . implode(',', array_keys($levels)))
                        ->help(exmtrans("custom_table.help.ai_access"));
                } else {
                    $form->descriptionHtml(esc_html(exmtrans("custom_table.ai_access") . ': ' . $levels[$aiAccess]));
                }
            }

            $form->exmheader(exmtrans('role_group.permission_setting'))->hr();

            $form->switchbool('all_user_editable_flg', exmtrans("custom_table.all_user_editable_flg"))->help(exmtrans("custom_table.help.all_user_editable_flg"))
                ->default("0");

            $form->switchbool('all_user_viewable_flg', exmtrans("custom_table.all_user_viewable_flg"))->help(exmtrans("custom_table.help.all_user_viewable_flg"))
                ->default("0");

            $form->switchbool('all_user_accessable_flg', exmtrans("custom_table.all_user_accessable_flg"))->help(exmtrans("custom_table.help.all_user_accessable_flg"))
                ->default("0");

            if ($has_parent) {
                $form->switchbool('inherit_parent_permission', exmtrans("custom_table.inherit_parent_permission"))->help(exmtrans("custom_table.help.inherit_parent_permission"))
                    ->default("0");

                $form->switchbool('editable_with_parent', exmtrans("custom_table.editable_with_parent"))->help(exmtrans("custom_table.help.editable_with_parent"))
                    ->default("1");
            }

            // the name in the other languages (ISS02859)
            \Exceedone\Exment\Services\NameLocales::addFields($form, exmtrans("custom_table.table_view_name"));
        })->disableHeader()->preserveExistingValues();

        // if create table, show menulist
        if (!isset($id)) {
            $form->exmheader(exmtrans('common.create_only_setting'))->hr();

            $form->switchbool('add_parent_menu_flg', exmtrans("custom_table.add_parent_menu_flg"))->help(exmtrans("custom_table.help.add_parent_menu_flg"))
                ->default("0")
                ->attribute(['data-filtertrigger' =>true])
            ;
            $form->select('add_parent_menu', exmtrans("custom_table.add_parent_menu"))->help(exmtrans("custom_table.help.add_parent_menu"))
            ->options(function ($value) {
                $options = Menu::selectOptions();
                return $options;
            })
            ->attribute(['data-filter' => json_encode(['key' => 'add_parent_menu_flg', 'value' => '1'])]);
            ;
            $form->ignore('add_parent_menu');
            $form->ignore('add_parent_menu_flg');

            $form->switchbool('add_notify_flg', exmtrans("custom_table.add_notify_flg"))->help(exmtrans("custom_table.help.add_notify_flg"))
                ->default("0")
            ;
            $form->ignore('add_notify_flg');

            // hybrid storage (02 §16): how the table stores single-valued columns, chosen once at creation.
            // Offered only where the typed columns are on (ConversionSwitch); the initial choice is the
            // setting EXMENT_STORAGE_NEW_TABLE_MODE (NewTableStorage, JSON by default).
            if (app(\Exceedone\Exment\Services\Storage\PhysicalTableInitializer::class)->isOffered()) {
                $form->select('storage_mode_request', exmtrans('custom_table.storage_mode'))
                    ->options([
                        \Exceedone\Exment\Enums\StorageMode::JSON => exmtrans('custom_table.storage_mode_json'),
                        \Exceedone\Exment\Enums\StorageMode::PHYSICAL => exmtrans('custom_table.storage_mode_physical'),
                    ])
                    ->default(\Exceedone\Exment\Services\Storage\NewTableStorage::defaultMode())
                    ->disableClear()
                    ->help(\Exceedone\Exment\Services\Storage\NewTableStorage::formHelp());
                $form->ignore('storage_mode_request');
            }
        } elseif (\Exment::user() && \Exment::user()->hasPermission(\Exceedone\Exment\Enums\Permission::SYSTEM)
            && !\Exceedone\Exment\Services\Storage\ConversionEligibility::isSystemTable(CustomTable::getEloquent($id))
            && app(\Exceedone\Exment\Services\Storage\PhysicalTableInitializer::class)->isOffered()) {
            // the way to the page of this table (it has no other entry): system administrators only, like the page
            // a table asked for with typed columns and created as JSON: why, as long as it stays so (NewTableFallback)
            $fallbackTable = CustomTable::getEloquent($id);
            $fallback = $fallbackTable instanceof CustomTable ? \Exceedone\Exment\Services\Storage\NewTableFallback::note($fallbackTable) : null;
            $form->display('storage_mode_manage', exmtrans('custom_table.storage_mode'))
                ->displayText('<a href="' . e(admin_url('storage_conversion/' . intval($id))) . '">' . e(exmtrans('custom_table.storage_mode_manage')) . '</a>'
                    . (is_null($fallback) ? '' : '<div class="text-warning exm-storage-fallback mt-1"><i class="fa fa-exclamation-triangle"></i> ' . e($fallback) . '</div>'))
                ->escape(false);
        }

        // Role setting --------------------------------------------------
        $deleteButton = $this->confirmDeleteButton($id);

        $form->tools(function (Form\Tools $tools) use ($id, $deleteButton) {
            $custom_table = CustomTable::getEloquent($id);
            if (isset($custom_table) && $custom_table->disabled_delete) {
                $tools->disableDelete();
            } elseif (isset($deleteButton)) {
                $tools->disableDelete();
                $tools->prepend($deleteButton);
            }
            // if edit mode
            if ($id != null) {
                $model = CustomTable::getEloquent($id);
                $tools->append((new Tools\CustomTableMenuButton('table', $model, 'default_setting')));
            }
        });

        $form->saving(function (Form $form) {
            $this->exists = $form->model()->exists;
            // a new table to be made physical: its row is inserted closed to its data until it is initialized below
            if (!$this->exists && \Exceedone\Exment\Services\Storage\NewTableStorage::resolve(request()->get('storage_mode_request')) === \Exceedone\Exment\Enums\StorageMode::PHYSICAL) {
                \Exceedone\Exment\Services\Storage\NewTableStorage::claimNextRow(\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forCaller());
            }
        });

        $form->savedInTransaction(function (Form $form) {
            // create or drop index --------------------------------------------------
            $model = $form->model();
            // if has value 'add_parent_menu', add menu
            $this->addMenuAfterSaved($model);

            // if has value 'add_notify_flg', add notify
            $this->addNotifyAfterSaved($model);
        });

        if ($id != null) {
            $form->disableEditingCheck(false);
        }
        $form->saved(function (Form $form) {
            \Exceedone\Exment\Services\Storage\NewTableStorage::forgetNextRow();
            // create or drop index --------------------------------------------------
            $model = $form->model();
            // @phpstan-ignore-next-line
            $model->createTable();

            // created as physical (02 §16): what was chosen, else EXMENT_STORAGE_NEW_TABLE_MODE (NewTableStorage);
            // the empty table is initialized, a failure leaves it initializing, to be resumed
            $mode = $this->exists ? null : \Exceedone\Exment\Services\Storage\NewTableStorage::resolve(request()->get('storage_mode_request'));
            if ($mode === \Exceedone\Exment\Enums\StorageMode::PHYSICAL) {
                try {
                    $note = \Exceedone\Exment\Services\Storage\NewTableStorage::apply(CustomTable::getEloquent($model->id), $mode, \Exceedone\Exment\Services\Storage\NewTableStorage::actor());
                    if (isset($note)) {
                        admin_warning(exmtrans('custom_table.storage_mode'), $note);
                    }
                    \Exceedone\Exment\Services\Storage\NewTableStorage::takeNotes();
                } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                    admin_toastr(exmtrans('custom_table.storage_mode_failed') . ' ' . $ex->getMessage(), 'error');
                    return redirect(admin_url('storage_conversion/' . $model->id));
                }
            }

            // redirect custom column page
            if (!$this->exists) {
                $table_name = CustomTable::getEloquent($model->id)->table_name;
                $custom_column_url = admin_urls('column', $table_name);

                admin_toastr(exmtrans('custom_table.help.saved_redirect_column'));
                return redirect($custom_column_url);
            }
        });
        \Exceedone\Exment\Services\ScreenExtensions::call('custom_table.form', $form, $id);

        return $form;
    }

    /**
     * Render `delete` button.
     *
     * @return ?string
     */
    // @phpstan-ignore-next-line
    protected function confirmDeleteButton($id = null)
    {
        if (is_null($id)) {
            return null;
        }

        $url = url(admin_urls('table', $id));
        $listUrl = url(admin_urls('table'));
        $keyword = Define::DELETE_CONFIRM_KEYWORD;
        $trans = [
            'delete_confirm' => trans('admin.delete_confirm'),
            'confirm'        => trans('admin.confirm'),
            'cancel'         => trans('admin.cancel'),
            'delete'         => trans('admin.delete'),
            'delete_guide'   => sprintf(exmtrans('custom_table.help.delete_confirm_message'), $keyword),
            'delete_keyword' => exmtrans('custom_table.help.delete_confirm_error'),
        ];

        $class = uniqid();
        // The words go into the script as JavaScript strings: a translation may hold a double quote
        // (vi, es, ko: 'nhập "%s"'), which ended the string and stopped the whole script of the page.
        $js = array_map(fn ($text) => json_encode(strval($text), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE), $trans + ['url' => $url, 'list_url' => $listUrl, 'keyword' => $keyword]);
        $deleteHtml = esc_html($trans['delete']);

        $script = <<<SCRIPT

$('.{$class}-delete').unbind('click').click(function() {
    Exment.CommonEvent.ShowSwal({$js['url']}, {
        title: {$js['delete_confirm']},
        text: {$js['delete_guide']},
        input: 'text',
        method: 'delete',
        confirm: {$js['confirm']},
        cancel: {$js['cancel']},
        redirect: {$js['list_url']},
        preConfirmValidate: function(input){
            if (input != {$js['keyword']}) {
                return {$js['delete_keyword']};
            }

            return true;
        }
    });
});

SCRIPT;

        Admin::script($script);

        return <<<HTML
<div class="btn-group float-end" style="margin-right: 5px">
    <a href="javascript:void(0);" class="btn btn-sm btn-danger d-flex align-items-center p-2 {$class}-delete" title="{$deleteHtml}">
        <i class="fa fa-trash"></i><span class="d-none d-md-inline">  {$deleteHtml}</span>
    </a>
</div>
HTML;
    }

    /**
     * Make a formMultiColumn.
     *
     * @return Form
     */
    // @phpstan-ignore-next-line
    protected function formMultiColumn($id = null)
    {
        $form = new Form(new CustomTable());
        $form->display('table_name', exmtrans("custom_table.table_name"));
        $form->display('table_view_name', exmtrans("custom_table.table_view_name"));

        $form->hidden('columnmulti')->default(1);
        $form->ignore('columnmulti');

        $custom_table = CustomTable::getEloquent($id);

        $form->hasManyTable('table_labels', exmtrans("custom_table.custom_column_multi.table_labels"), function ($form) use ($custom_table) {
            $form->select('table_label_id', exmtrans("custom_table.custom_column_multi.column_target"))->required()
                ->options($custom_table->getColumnsSelectOptions([
                    'include_system' => false,
                ]));

            $form->hidden('priority')->default(1);
            $form->hidden('multisetting_type')->default(MultisettingType::TABLE_LABELS);
        })->setTableColumnWidth(10, 2)
        ->rowUpDown('priority')
        ->descriptionHtml(sprintf(exmtrans("custom_table.custom_column_multi.help.table_labels"), getManualUrl('table?id=' . \Exment::getManualAnchor('custom_table.custom_column_multi.table_labels'))));

        $form->hasManyTable('multi_uniques', exmtrans("custom_table.custom_column_multi.uniques"), function ($form) use ($custom_table) {
            $form->select('unique1', exmtrans("custom_table.custom_column_multi.unique1"))->required()
                ->options($custom_table->getColumnsSelectOptions([
                    'include_system' => false,
                    'include_parent_id' => true,
                    'ignore_many_to_many' => true,
                    'ignore_attachment' => true
                ]));
            $form->select('unique2', exmtrans("custom_table.custom_column_multi.unique2"))->required()
                ->options($custom_table->getColumnsSelectOptions([
                    'include_system' => false,
                    'include_parent_id' => true,
                    'ignore_many_to_many' => true,
                    'ignore_attachment' => true
                ]));
            $form->select('unique3', exmtrans("custom_table.custom_column_multi.unique3"))
                ->options($custom_table->getColumnsSelectOptions([
                    'include_system' => false,
                    'include_parent_id' => true,
                    'ignore_many_to_many' => true,
                    'ignore_attachment' => true
                ]));
            $form->hidden('multisetting_type')->default(MultisettingType::MULTI_UNIQUES);
        })->setTableColumnWidth(4, 4, 3, 1)
        ->descriptionHtml(exmtrans("custom_table.custom_column_multi.help.uniques"));


        $form->hasManyTable('compare_columns', exmtrans("custom_table.custom_column_multi.compare_columns"), function ($form) use ($custom_table) {
            $form->select('compare_column1_id', exmtrans("custom_table.custom_column_multi.compare_column1_id"))->required()
                ->options($custom_table->getColumnsSelectOptions([
                    'include_system' => false,
                ]));
            $form->select('compare_type', exmtrans("custom_table.custom_column_multi.compare_type"))->required()
                ->options(function () {
                    $options = FilterOption::FILTER_OPTIONS()[FilterType::COMPARE];
                    return collect($options)->map(function ($option) {
                        return ['id' => $option['id'], 'label' => exmtrans("custom_table.custom_column_multi.filter_condition_compare_options.{$option['name']}")];
                    })->pluck('label', 'id');
                });
            $form->select('compare_column2_id', exmtrans("custom_table.custom_column_multi.compare_column2_id"))->required()
                ->options($this->getColumnsSelectOptions($custom_table, [
                    'include_system' => false,
                ]));
            $form->hidden('multisetting_type')->default(MultisettingType::COMPARE_COLUMNS);
        })->setTableColumnWidth(4, 3, 4, 1)
        ->descriptionHtml(exmtrans("custom_table.custom_column_multi.help.compare_columns"));


        // if not master, share setting
        if (!in_array($custom_table->table_name, SystemTableName::SYSTEM_TABLE_NAME_MASTER())) {
            $manualUrl = getManualUrl('table?id=' . \Exment::getManualAnchor('custom_table.custom_column_multi.share_settings'));
            $form->hasManyTable('share_settings', exmtrans("custom_table.custom_column_multi.share_settings"), function ($form) use ($custom_table) {
                $form->multipleSelect('share_trigger_type', exmtrans("custom_table.custom_column_multi.share_trigger_type"))->required()
                    ->options(ShareTrigger::transKeyArray("custom_table.custom_column_multi.share_trigger_type_options"));
                $form->select('share_column_id', exmtrans("custom_table.custom_column_multi.share_column_id"))->required()
                    ->options($custom_table->getUserOrgColumnsSelectOptions(['index_enabled_only' => false]));
                $form->select('share_permission', exmtrans("custom_table.custom_column_multi.share_permission"))->required()
                    ->options(SharePermission::transKeyArray("custom_table.custom_column_multi.share_permission_options"));
                $form->hidden('multisetting_type')->default(MultisettingType::SHARE_SETTINGS);
            })->setTableColumnWidth(3, 5, 3, 1)
            ->descriptionHtml(exmtrans("custom_table.custom_column_multi.help.share_settings") . '<br/>' . exmtrans('common.help.more_help_here', $manualUrl));
        }


        $form->embeds('options', exmtrans("custom_table.custom_column_multi.options_label"), function ($form) use ($custom_table) {
            if (!in_array($custom_table->table_name, SystemTableName::SYSTEM_TABLE_NAME_MASTER())) {
                $manualUrl = getManualUrl('table?id=' . \Exment::getManualAnchor('custom_table.custom_column_multi.share_settings'));
                $form->switchbool('share_setting_sync', exmtrans("custom_table.custom_column_multi.share_setting_sync"))
                    ->help(exmtrans("custom_table.custom_column_multi.help.share_setting_sync") . exmtrans('common.help.more_help_here', $manualUrl))
                    ->default('0')
                ;
            }

            $form->checkbox('form_action_disable_flg', exmtrans("custom_table.custom_column_multi.form_action_disable_flg"))
                ->help(exmtrans("custom_table.custom_column_multi.help.form_action_disable_flg"))
                ->options(FormActionType::transArray('custom_table.custom_column_multi.form_action_options'))
            ;
            $form->select('system_values_pos', exmtrans("system.system_values_pos"))
                ->default(ShowPositionType::DEFAULT)
                ->options(ShowPositionType::transArray("system.system_values_pos_options"))
                ->help(exmtrans("system.help.system_values_pos"))
            ;
            $form->select('gridrow_select_transition', exmtrans("custom_table.custom_column_multi.gridrow_select_transition"))
                ->default('default')
                ->options(exmtrans('custom_table.custom_column_multi.gridrow_select_options'))
            ;

            // the related tables the related search shows, and their order (#1570)
            if (isset($custom_table)) {
                $form->relationSearchList(\Exceedone\Exment\Services\Search\RelationSearchSetting::OPTION_NAME, exmtrans('custom_table.relation_search_label'))
                    ->customTable($custom_table)
                    ->help(exmtrans('custom_table.help.relation_search_label'));
            }

            if (boolval(config('exment.expart_mode', false))) {
                $form->text('table_label_format', exmtrans("custom_table.custom_column_multi.table_label_format"))
                ->rules("max:200")
                ->help(sprintf(exmtrans("custom_table.custom_column_multi.help.table_label_format"), getManualUrl('table?id=' . \Exment::getManualAnchor('custom_table.custom_column_multi.table_label_format'))));
            }
        });

        $form->tools(function (Form\Tools $tools) use ($id) {
            $tools->disableDelete();

            // if edit mode
            if ($id != null) {
                $model = CustomTable::getEloquent($id);
                $tools->append((new Tools\CustomTableMenuButton('table', $model, 'expand_setting')));
            }
        });

        $form->disableEditingCheck(false);
        $form->saved(function (Form $form) {
            if (request()->get('after-save') != '1') {
                return;
            }

            $model = $form->model();
            admin_toastr(trans('admin.update_succeeded'));
            return redirect(admin_urls_query('table', $model->id, 'edit', ['columnmulti' => 1, 'after-save' => 1]));
        });

        return $form;
    }

    /**
     * Make a form Qr setting.
     *
     * @return Form
     */
    // @phpstan-ignore-next-line
    protected function formQrCodeSetting($id = null)
    {
        $form = new Form(new CustomTable());
        $custom_table = CustomTable::getEloquent($id);
        $manualUrl = getManualUrl('2d_barcode?id=' . \Exment::getManualAnchor('custom_table.qr_code.image_size'));
        $form->setTitle(exmtrans("custom_table.qr_code.setting"));
        $form->embeds('options', exmtrans("custom_column.options.header"), function ($form) use ($id, $manualUrl) {
            $form->exmheader(exmtrans("custom_table.qr_code.content"))->hr();
            $form->text('text_qr', exmtrans("custom_table.qr_code.text"))
                ->attribute(['maxlength' => 8])
                ->help(exmtrans("custom_table.qr_code.text_qr_description"));
            $custom_column_arr = CustomColumn::where('custom_table_id', $id)
                    ->where([
                        'options->required' => 1,
                        'options->unique' => 1,
                        'column_type' => 'auto_number',
                    ])->get()->mapWithKeys(function ($item) {
                        return [$item->id => $item->column_view_name];
                    })->toArray();
            $custom_column_arr = ['id' => 'ID'] + $custom_column_arr;
            $form->select('refer_column', exmtrans("custom_table.qr_code.refer_column"))
                ->options($custom_column_arr)
                ->help(exmtrans("custom_table.qr_code.refer_column_description"));
            $form->exmheader(exmtrans("custom_table.qr_code.image_size"))->hr();
            $form->number('cell_width', exmtrans("custom_table.qr_code.cell_width"))->default(62)->min(1);
            $form->number('cell_height', exmtrans("custom_table.qr_code.cell_height"))->default(31)->min(1);
            $form->number('margin_left', exmtrans("custom_table.qr_code.margin_left"))->default(9);
            $form->number('margin_top', exmtrans("custom_table.qr_code.margin_top"))->default(9);
            $form->number('col_per_page', exmtrans("custom_table.qr_code.column_per_page"))->default(3)->min(1);
            $form->number('row_per_page', exmtrans("custom_table.qr_code.row_per_page"))->default(9)->min(1);
            $form->number('col_spacing', exmtrans("custom_table.qr_code.column_spacing"))->default(3);
            $form->number('row_spacing', exmtrans("custom_table.qr_code.row_spacing"))->help(sprintf(exmtrans("custom_table.qr_code.description"), $manualUrl));
            $form->exmheader(exmtrans("custom_table.qr_code.advance_setting"))->hr();
            $custom_form_arr = CustomForm::where('custom_table_id', $id)->get()->mapWithKeys(function ($item) {
                return [$item->id => $item->form_view_name];
            })->toArray();
            $form->select('form_after_read', exmtrans("custom_table.qr_code.form_after_read"))
                ->options($custom_form_arr)
                ->default(array_key_first($custom_form_arr));
            $form->select('action_after_read', exmtrans("custom_table.qr_code.action_after_read"))
                ->options(DataScanSubmitRedirect::transKeyArray("custom_table.data_qr_redirect_options"))
                ->default(DataScanSubmitRedirect::TOP);
        })->disableHeader();
        

        $form->hidden('qrcodesetting')->default(1);
        $form->ignore('qrcodesetting');


        $form->tools(function (Form\Tools $tools) use ($id, $custom_table) {
            $tools->disableDelete();

            // if edit mode
            if ($id != null) {
                $model = CustomTable::getEloquent($id);
                $tools->append((new Tools\CustomTableMenuButton('table', $model, 'expand_setting')));
            }
            TableService::appendActivateSwalButtonQRCode($tools, $custom_table);
        });

        $form->disableEditingCheck(false);
        $form->saved(function (Form $form) {
            if (request()->get('after-save') != '1') {
                return;
            }

            $model = $form->model();
            admin_toastr(trans('admin.update_succeeded'));
            return redirect(admin_urls_query('table', $model->id, 'edit', ['qrcodesetting' => 1, 'after-save' => 1]));
        });

        return $form;
    }

    /**
     * Make a form Jancode setting.
     *
     * @return Form
     */
    // @phpstan-ignore-next-line
    protected function formJanCodeSetting($id = null)
    {
        $form = new Form(new CustomTable());
        $custom_table = CustomTable::getEloquent($id);
        $form->setTitle(exmtrans("custom_table.jan_code.setting"));
        $form->embeds('options', exmtrans("custom_column.options.header"), function ($form) use ($id) {
            $form->exmheader(exmtrans("custom_table.jan_code.advance_setting"))->hr();
            $custom_form_arr = CustomForm::where('custom_table_id', $id)->get()->mapWithKeys(function ($item) {
                return [$item->id => $item->form_view_name];
            })->toArray();
            $form->select('form_after_create_jan_code', exmtrans("custom_table.jan_code.form_after_create"))
                ->options($custom_form_arr)
                ->default(array_key_first($custom_form_arr));
            $form->select('action_after_create_jan_code', exmtrans("custom_table.jan_code.action_after_create"))
                ->options(DataScanSubmitRedirect::transKeyArray("custom_table.data_qr_redirect_options"))
                ->default(DataScanSubmitRedirect::TOP);
            $form->select('form_after_read_jan_code', exmtrans("custom_table.jan_code.form_after_edit"))
                ->options($custom_form_arr)
                ->default(array_key_first($custom_form_arr));
            $form->select('action_after_read_jan_code', exmtrans("custom_table.jan_code.action_after_edit"))
                ->options(DataScanSubmitRedirect::transKeyArray("custom_table.data_qr_redirect_options"))
                ->default(DataScanSubmitRedirect::TOP);
        })->disableHeader();

        $form->hidden('jancodesetting')->default(1);
        $form->ignore('jancodesetting');

        $form->tools(function (Form\Tools $tools) use ($id, $custom_table) {
            $tools->disableDelete();

            // if edit mode
            if ($id != null) {
                $model = CustomTable::getEloquent($id);
                $tools->append((new Tools\CustomTableMenuButton('table', $model, 'expand_setting')));
            }
            TableService::appendActivateSwalButtonJanCode($tools, $custom_table);
        });

        $form->disableEditingCheck(false);
        $form->saved(function (Form $form) {
            if (request()->get('after-save') != '1') {
                return;
            }

            $model = $form->model();
            admin_toastr(trans('admin.update_succeeded'));
            return redirect(admin_urls_query('table', $model->id, 'edit', ['jancodesetting' => 1, 'after-save' => 1]));
        });

        return $form;
    }

    /**
     * get columns select options.include system date
     * @param CustomTable $custom_table
     * @param array $selectOptions
     * @return array|mixed[]
     */
    // @phpstan-ignore-next-line
    protected function getColumnsSelectOptions($custom_table, $selectOptions = [])
    {
        $options = collect(CompareColumnType::transArray('custom_table.custom_column_multi.compare_column_options'))
            ->mapWithKeys(function ($val, $key) {
                return [$key => "**{$val}"];
            })->toArray();
        return $options + $custom_table->getColumnsSelectOptions($selectOptions);
    }

    /**
     * Edit interface.
     *
     * @param Request $request
     * @param Content $content
     * @param $id
     * @return Content|void
     */
    public function edit(Request $request, Content $content, $id)
    {
        if (!$this->validateTable($id, Permission::CUSTOM_TABLE)) {
            return;
        }

        if ($request->has('columnmulti')) {
            return $this->AdminContent($content)->body($this->formMultiColumn($id)->edit($id));
        }
        if ($request->has('qrcodesetting')) {
            $this->setPageInfo(exmtrans("custom_table.header"), exmtrans("custom_table.qr_code.setting"), exmtrans("qrcode.description"), 'fa-table');
            return $this->AdminContent($content)->body($this->formQrCodeSetting($id)->edit($id));
        }
        if ($request->has('jancodesetting')) {
            $this->setPageInfo(exmtrans("custom_table.header"), exmtrans("custom_table.jan_code.setting"), exmtrans("jancode.description"), 'fa-table');
            return $this->AdminContent($content)->body($this->formJanCodeSetting($id)->edit($id));
        }

        return parent::edit($request, $content, $id);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param int $id
     *
     * @return \Illuminate\Http\Response|void
     */
    public function update($id)
    {
        if (!$this->validateTable($id, Permission::CUSTOM_TABLE)) {
            return;
        }

        if (request()->has('columnmulti')) {
            return $this->formMultiColumn($id)->update($id);
        }
        if (request()->has('qrcodesetting')) {
            return $this->formQrCodeSetting($id)->update($id);
        }
        if (request()->has('jancodesetting')) {
            return $this->formJanCodeSetting($id)->update($id);
        }
        return $this->form($id)->update($id);
    }

    /**
     * add menu after saved
     */
    // @phpstan-ignore-next-line
    protected function addMenuAfterSaved($model)
    {
        // if has value 'add_parent_menu', add menu
        if (!app('request')->has('add_parent_menu_flg') || !app('request')->has('add_parent_menu')) {
            return;
        }

        $add_parent_menu_flg = app('request')->input('add_parent_menu_flg');
        if (!boolval($add_parent_menu_flg)) {
            return;
        }

        $add_parent_menu = app('request')->input('add_parent_menu');
        if (!isset($add_parent_menu)) {
            return;
        }

        // get order
        $order = Menu::where('parent_id', $add_parent_menu)->max('order');
        if (!isset($order)) {
            $order = 0;
        }
        $order++;

        // insert
        Menu::insert([
            'parent_id' => $add_parent_menu,
            'order' => $order,
            'title' => $model->table_view_name,
            'icon' => $model->getOption('icon'),
            'uri' => $model->table_name,
            'menu_type' => MenuType::TABLE,
            'menu_name' => $model->table_name,
            'menu_target' => $model->id,
        ]);
    }

    /**
     * add notofy after saved
     */
    // @phpstan-ignore-next-line
    protected function addNotifyAfterSaved($model)
    {
        // if has value 'add_parent_menu', add menu
        if (!app('request')->has('add_notify_flg')) {
            return;
        }

        $add_notify_flg = app('request')->input('add_notify_flg');
        if (!boolval($add_notify_flg)) {
            return;
        }

        // get mail template
        $mail_template_id = getModelName(SystemTableName::MAIL_TEMPLATE)::where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::DATA_SAVED_NOTIFY)
            ->first()
            ->id;

        // insert
        $notify = new Notify();
        $notify->notify_view_name = exmtrans('notify.notify_trigger_options.create_update_data');
        $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $notify->target_id = $model->id;
        $notify->mail_template_id = $mail_template_id;
        $notify->trigger_settings = [
            'notify_saved_trigger' =>  NotifySavedType::arrays()
        ];
        $notify->action_settings = [[
            'notify_action' => NotifyAction::SHOW_PAGE,
            'notify_action_target' =>  [NotifyActionTarget::HAS_ROLES]
        ]];
        $notify->save();
    }

    /**
     * validate before delete.
     * @param int|string $id
     */
    // @phpstan-ignore-next-line
    protected function validateDestroy($id)
    {
        return CustomTable::validateDestroy($id);
    }


    /**
     * Showing menu modal
     *
     * @param Request $request
     * @param string|int|null $id
     * @return Response
     */
    public function menuModal(Request $request, $id)
    {
        $tool = new Tools\CustomTableMenuAjaxButton();
        $tool->id($id);

        return getAjaxResponse([
            'body'  => $tool->ajaxHtml(),
            'title' => exmtrans("change_page_menu.change_page_label"),
            'showSubmit' => false,
        ]);
    }

    /**
     * Showing copy modal
     *
     * @param Request $request
     * @param string|int|null $id
     * @return Response
     */
    public function copyModal(Request $request, $id)
    {
        $copy_table = CustomTable::getEloquent($id);
        $actionPath = admin_urls('table', $id, 'copy');
        // create form fields
        $form = new ModalForm();
        $form->action($actionPath);

        $form->descriptionHtml(exmtrans('custom_table.help.copy_custom_table'));

        $form->display('copy_from_table', exmtrans("custom_table.copy_from_table"))
            ->displayText($copy_table->table_view_name);

        $form->text('table_name', exmtrans("custom_table.table_name"))
            ->required()
            ->rules("max:30|unique:".CustomTable::getTableName()."|regex:/".Define::RULES_REGEX_SYSTEM_NAME."/")
            ->help(sprintf(exmtrans('common.help.max_length'), 30) . exmtrans('common.help_code'));

        $form->text('table_view_name', exmtrans("custom_table.table_view_name"))
            ->required()
            ->rules("max:40")
            ->help(exmtrans('common.help.view_name'));

        $form->switchbool('include_view_flg', exmtrans("custom_table.include_view_flg"))
            ->help(exmtrans("custom_table.help.include_view_flg"))
            ->default("0");

        $form->switchbool('include_form_flg', exmtrans("custom_table.include_form_flg"))
            ->help(exmtrans("custom_table.help.include_form_flg"))
            ->default("0");

        // hybrid storage (02 §16): the copy is a new table; its storage mode is chosen here (EXMENT_STORAGE_NEW_TABLE_MODE first)
        if (app(\Exceedone\Exment\Services\Storage\PhysicalTableInitializer::class)->isOffered() && !\Exceedone\Exment\Services\Storage\ConversionEligibility::isSystemTable($copy_table)) {
            $form->select('storage_mode_request', exmtrans('custom_table.storage_mode'))
                ->options([
                    \Exceedone\Exment\Enums\StorageMode::JSON => exmtrans('custom_table.storage_mode_json'),
                    \Exceedone\Exment\Enums\StorageMode::PHYSICAL => exmtrans('custom_table.storage_mode_physical'),
                ])
                ->default(\Exceedone\Exment\Services\Storage\NewTableStorage::defaultMode())
                ->disableClear()
                ->help(\Exceedone\Exment\Services\Storage\NewTableStorage::formHelp());
        }

        $form->setWidth(9, 2);

        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => exmtrans('custom_table.copy_custom_table')
        ]);
    }

    /**
     * Copy custom_table
     *
     * @param Request $request
     * @param $id
     * @return Response
     */
    // @phpstan-ignore-next-line
    public function copyTable(Request $request, $id)
    {
        /** @var ExmentCustomValidator $validator */
        $validator = \Validator::make($request->all(), [
            'table_name' => "max:30|unique:".CustomTable::getTableName()."|regex:/".Define::RULES_REGEX_SYSTEM_NAME."/",
            'table_view_name' => "max:40"
        ], [], [
            'table_name' => exmtrans("custom_table.table_name"),
            'table_view_name' => exmtrans("custom_table.table_view_name")
        ]);

        if (!$validator->passes()) {
            return getAjaxResponse([
                'result' => false,
                'toastr' => implode(' ', $validator->getMessageStrings()),
                'errors' => [],
            ]);
        }

        $target_table = CustomTable::getEloquent($id);
        $inputs = $request->only(['table_name','table_view_name']);
        $include_view = boolval($request->get('include_view_flg', 0));
        $include_form = boolval($request->get('include_form_flg', 0));
        try {
            // the copy is schema only (no records); created as physical when chosen (or by EXMENT_STORAGE_NEW_TABLE_MODE),
            // after its columns exist. Its row is inserted closed to its data until then (NewTableStorage::claimNewRows)
            $physical = \Exceedone\Exment\Services\Storage\NewTableStorage::resolve($request->get('storage_mode_request')) === \Exceedone\Exment\Enums\StorageMode::PHYSICAL;
            if ($physical) {
                $response = \Exceedone\Exment\Services\Storage\NewTableStorage::claimNewRows(\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forCaller(), function () use ($target_table, $inputs, $include_view, $include_form) {
                    return $target_table->copyTable($inputs, $include_view, $include_form);
                });
            } else {
                $response = $target_table->copyTable($inputs, $include_view, $include_form);
            }
            if ($physical && ($response['result'] ?? false)) {
                $response = $this->initializeCopy($response, (string)$inputs['table_name']);
            } elseif ($physical) {
                \Exceedone\Exment\Services\Storage\NewTableStorage::release([(string)($inputs['table_name'] ?? '')]);
            }
        } catch (\Exception $e) {
            $response = [
                'result' => false,
                'toastr' => $e->getMessage(),
                'errors' => [],
            ];
        }

        if (isset($response)) {
            return getAjaxResponse($response);
        }
        return getAjaxResponse(false);
    }

    /**
     * Initialize the copy of a table as physical (02 §16). A refusal leaves the copy as an initializing
     * table (or plain JSON when nothing was claimed) and sends the user to the conversion screen.
     *
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    protected function initializeCopy(array $response, string $table_name): array
    {
        // from the database, not the cache of the tables (it may hold the list from before the copy)
        \Exceedone\Exment\Model\System::clearCache();
        $new = CustomTable::query()->where('table_name', $table_name)->firstOrFail();
        try {
            $note = \Exceedone\Exment\Services\Storage\NewTableStorage::apply($new, \Exceedone\Exment\Enums\StorageMode::PHYSICAL, \Exceedone\Exment\Services\Storage\NewTableStorage::actor());
            if (isset($note)) {
                $response['toastr'] = $note;
            }
            \Exceedone\Exment\Services\Storage\NewTableStorage::takeNotes();
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $response['toastr'] = exmtrans('custom_table.storage_mode_failed') . ' ' . $ex->getMessage();
            $response['redirect'] = admin_url('storage_conversion/' . $new->id);
        }
        return $response;
    }
}
