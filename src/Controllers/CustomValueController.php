<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Auth\Permission as Checker;
use ExmentAdminCore\Admin\Facades\Admin;
use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Layout\Row;
use ExmentAdminCore\Admin\Widgets\Box;
use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Grid\Exporter;
use Exceedone\Exment\Services\BackButton;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\CustomOperationType;
use Exceedone\Exment\Enums\ErrorCode;
use Illuminate\Http\Request;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomOperation;
use Exceedone\Exment\Model\CustomValueAuthoritable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowAction;
use Exceedone\Exment\Model\WorkflowStatus;
use Exceedone\Exment\DataItems\Grid\GridBase;
use Exceedone\Exment\DataItems\Grid\KanbanGrid;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\FormActionType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\CustomValuePageType;
use Exceedone\Exment\Enums\PluginEventType;
use Exceedone\Exment\Enums\PluginPageType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\NotifyService;
use Exceedone\Exment\Services\PartialCrudService;
use Exceedone\Exment\Services\FormHelper;
use Symfony\Component\HttpFoundation\Response;
use Exceedone\Exment\Form\Widgets\ModalForm;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Storage\StorageWriteGate;
use Exceedone\Exment\Services\TableService;
use Exceedone\Exment\Services\Workflow\WorkflowBulkService;
use Exceedone\Exment\Enums\WorkflowCommentType;
use Carbon\Carbon;
use Exceedone\Exment\Facades\QrCodeFacade as QrCode;
use Elibyy\TCPDF\Facades\TCPDF;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\RedirectResponse;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomColumn;

class CustomValueController extends AdminControllerTableBase
{
    use HasResourceTableActions{
        HasResourceTableActions::update as updateTrait;
        HasResourceTableActions::store as storeTrait;
        HasResourceTableActions::destroy as destroyTrait;
    }

    public const CLASSNAME_CUSTOM_VALUE_SHOW = 'block_custom_value_show';
    public const CLASSNAME_CUSTOM_VALUE_GRID = 'block_custom_value_grid';
    public const CLASSNAME_CUSTOM_VALUE_FORM = 'block_custom_value_form';
    public const CLASSNAME_CUSTOM_VALUE_PREFIX = 'custom_value_';
    public const DATANAME_CUSTOM_VIEW_ID = 'data-custom_view_id';
    public const DATANAME_CUSTOM_VIEW_SUUID = 'data-custom_view_suuid';
    public const DATANAME_CUSTOM_VIEW_NAME = 'data-view_view_name';
    /**
     * Query flag that asks for the edit form on a bare page, for a screen that
     * shows it in a frame of its own.
     */
    public const FORM_FRAME_KEY = 'formframe';

    /**
     * Whether the view named by the request becomes the one this table opens
     * with for the user next time. True for the screens the user navigates to.
     * The calls a kanban board makes in the background set it to false: they
     * name the board's view only to say which board is asking, and a board
     * embedded in another screen would otherwise become the default view of
     * the table's own list.
     *
     * @var bool
     */
    protected $remember_view = true;

    /**
     * CustomValueController constructor.
     * @param Request $request
     */
    public function __construct(?CustomTable $custom_table, Request $request)
    {
        parent::__construct($custom_table, $request);

        if (!$this->custom_table) {
            return;
        }

        $this->setPageInfo($this->custom_table->table_view_name, $this->custom_table->table_view_name, $this->custom_table->description, $this->custom_table->getOption('icon'));
    }

    /**
     * Execute an action on the controller. A table being prepared (created as physical a few seconds ago) is told before
     * the page is built: the list, the form and the detail would otherwise catch the refusal of its data inside the
     * page and show it as an error (Exment::tableInitializing() answers instead).
     *
     * @param  string  $method
     * @param  array<string, mixed>   $parameters
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function callAction($method, $parameters)
    {
        if ($this->custom_table && \Exceedone\Exment\Services\Storage\TableStorage::refusesDataAccessOf($this->custom_table)) {
            throw new \Exceedone\Exment\Exceptions\TableInitializingException(strval($this->custom_table->table_name));
        }
        return parent::callAction($method, $parameters);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param $tableKey
     * @param int $id
     * @return bool|Response|\Illuminate\Http\RedirectResponse|\Illuminate\Http\Response|\Illuminate\Routing\Redirector
     */
    // @phpstan-ignore-next-line
    public function update($tableKey, $id)
    {
        $request = request();
        if (($response = $this->firstFlow($request, CustomValuePageType::EDIT, $id)) instanceof Response) {
            return $response;
        }
        $response = StorageWriteGate::keepLocks(function () use ($tableKey, $id) {
            return $this->updateTrait($tableKey, $id);
        });

        if ($request->has(static::FORM_FRAME_KEY)) {
            // Sent by the window the form is in. It is staying on screen
            // either way, so all it is told is whether the record went in -
            // and if it did not, what to write beside which field. Redrawing
            // the form here would take back everything typed since.
            if ($request->ajax() && $response instanceof RedirectResponse) {
                return $this->frameSaveResult($id);
            }
            // Opened in a frame of its own. Following the redirect would load
            // a whole screen inside a window the size of a dialog, and the
            // screen it would load is the one already open behind it - so the
            // frame reports the save instead, and its opener does the rest.
            // A failed validation redirects back to the form itself, which is
            // exactly what should happen: the frame redraws it, errors and all.
            if ($response instanceof RedirectResponse && $this->isFrameSaved($response, $id)) {
                return $this->frameSignal('saved', $id);
            }
        }

        return $response;
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return mixed
     */
    public function store()
    {
        $request = request();
        if (($response = $this->firstFlow($request, CustomValuePageType::CREATE)) instanceof Response) {
            return $response;
        }
        return StorageWriteGate::keepLocks(function () {
            return $this->storeTrait();
        });
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param $tableKey
     * @param int $id
     * @return bool|Response|\Illuminate\Http\RedirectResponse|\Illuminate\Http\Response|\Illuminate\Routing\Redirector
     */
    // @phpstan-ignore-next-line
    public function destroy($tableKey, $id)
    {
        $request = request();
        // if destory, id is comma string
        foreach (stringtoArray($id) as $i) {
            if (($response = $this->firstFlow($request, CustomValuePageType::DELETE, $i)) instanceof Response) {
                return $response;
            }
        }

        return $this->destroyTrait($tableKey, $id);
    }

    /**
     * Index interface.
     *
     * @param Request $request
     * @param Content $content
     * @return bool|Content|Response|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function index(Request $request, Content $content)
    {
        $modal = $request->has('modal');
        $modalframe = $request->has('modalframe');

        if ($modalframe) {
            if (($response = $this->firstFlow($request, CustomValuePageType::GRIDMODAL, null)) instanceof Response) {
                return $response;
            }
        } else {
            if (($response = $this->firstFlow($request, CustomValuePageType::GRID, null)) instanceof Response) {
                return $response;
            }
        }

        // Checking export. Any request that carries the exporter's key is
        // answered with a file - `action` only picks which one: the plain list
        // (export, or no action at all), the view's own layout (view_export) or
        // a plugin's (plugin_export). So the right is checked whenever a file is
        // asked for, not only for action=export.
        if (!is_nullorempty($request->get(Exporter::$queryName))) {
            // The import template is the heading row and nothing else, and the
            // import dialog offers it to whoever may import.
            $page_type = GridBase::isImportTemplateRequest($request) && $this->custom_table->enableExport() !== true
                ? CustomValuePageType::IMPORT
                : CustomValuePageType::EXPORT;
            if (($response = $this->firstFlow($request, $page_type)) instanceof Response) {
                return $response;
            }
        }

        // who listed or exported the table (ISS02905): one row a list, not one a record shown
        if (!$modalframe) {
            \Exceedone\Exment\Services\LogManagement\DataAccessLogs::listed(
                $this->custom_table,
                isset($this->custom_view) ? intval($this->custom_view->id) : null,
                !is_nullorempty($request->get(Exporter::$queryName)) && !GridBase::isImportTemplateRequest($request)
                    ? \Exceedone\Exment\Model\DataAccessLog::KIND_EXPORT
                    : \Exceedone\Exment\Model\DataAccessLog::KIND_LIST
            );
        }

        if (!$modalframe || $modal) {
            Plugin::pluginExecuteEvent(PluginEventType::LOADING, $this->custom_table, [
                'is_modal' => $modal,
                'page_type' => PluginPageType::LIST
            ]);
        }
        $this->AdminContent($content);

        // if table setting is "one_record_flg" (can save only one record)
        if ($this->custom_table->isOneRecord()) {
            // get record list
            $record = $this->custom_table->getValueModel()->first();
            $id = isset($record) ? $record->id : null;

            // if no edit permission show readonly form
            if (!$this->custom_table->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
                return $this->show($request, $content, $this->custom_table->table_name, $id);
            }

            // has record, execute
            if (isset($record)) {
                // check if form edit action disabled
                if ($this->custom_table->formActionDisable(FormActionType::EDIT)) {
                    admin_toastr(exmtrans('custom_value.message.action_disabled'), 'error');
                    return $this->show($request, $content, $this->custom_table->table_name, $id);
                }
                $form = $this->form($id)->edit($id);
                $form->setAction(admin_url("data/{$this->custom_table->table_name}/$id"));
                /** @phpstan-ignore-next-line constructor expects string, ExmentAdminCore\Admin\Form given */
                $row = new Row($form);
            }
            // no record
            else {
                // check if form create action disabled
                if ($this->custom_table->formActionDisable(FormActionType::CREATE)) {
                    admin_toastr(exmtrans('custom_value.message.action_disabled'), 'error');
                    return redirect(admin_url('/'));
                }
                $form = $this->form(null);
                $form->setAction(admin_url("data/{$this->custom_table->table_name}"));
                /** @phpstan-ignore-next-line constructor expects string, ExmentAdminCore\Admin\Form given*/
                $row = new Row($form);
            }

            $form->disableViewCheck();
            $form->disableEditingCheck();
            $form->disableCreatingCheck();

            $row->class([static::CLASSNAME_CUSTOM_VALUE_FORM, static::CLASSNAME_CUSTOM_VALUE_PREFIX . $this->custom_table->table_name]);
            $row->attribute([
                static::DATANAME_CUSTOM_VIEW_ID => $this->custom_view->id,
                static::DATANAME_CUSTOM_VIEW_SUUID => $this->custom_view->suuid,
                static::DATANAME_CUSTOM_VIEW_NAME => $this->custom_view->view_view_name,
            ]);
        } else {
            $callback = null;
            // the view the user is on: a free word search shows the "all data" view for it,
            // and does so again when the list is opened with the same query
            $state_view = $this->custom_view;
            if ($request->has('query')) {
                if (!boolval(config('exment.search_keep_default_view', false)) ||
                    !($this->custom_view->view_kind_type == ViewKindType::DEFAULT || $this->custom_view->view_kind_type == ViewKindType::ALLDATA)) {
                    $this->custom_view = CustomView::getAllData($this->custom_table);
                }
            }
            // if modal, set alldata view
            if ($modalframe) {
                $this->custom_view = CustomView::getAllData($this->custom_table);
            }

            $grid_item = $this->custom_view->grid_item
                ->modal($modal);
            $grid_item->callback($grid_item->getCallbackFilter());

            if ($request->has('filter_ajax')) {
                return $grid_item->getFilterHtml();
            }

            // Append ----------------------------------------------------
            if (boolval($this->custom_view->use_view_infobox)) {
                $box = new Box($this->custom_view->view_infobox_title, html_clean($this->custom_view->view_infobox));
                $content->row($box);
            }

            $grid = $grid_item->grid($callback);
            if ($grid instanceof Grid) {
                $grid->tools(function ($tools) {
                    TableService::appendCreateAndDownloadButtonQRCode($tools, $this->custom_table);
                });
            }
            if ($request->boolean('lazy_grid_rows') && $grid instanceof Grid) {
                return response($grid->render());
            }
            if ($modal) {
                $content = $grid_item->renderModal($grid);
                Plugin::pluginExecuteEvent(PluginEventType::LOADED, $this->custom_table, [
                    'is_modal' => true,
                    'page_type' => PluginPageType::LIST
                ]);
                return $content;
            } elseif ($modalframe) {
                return $grid_item->renderModalFrame();
            }

            // remember the list as it is shown (view, filter, sort, page, ...): "back to the
            // list" and the redirect after a save come back to it (ISS00363)
            if (is_nullorempty($request->get(Exporter::$queryName))) {
                $this->custom_table->saveGridState($state_view);
            }

            $row = new Row($grid);
            $row->class([static::CLASSNAME_CUSTOM_VALUE_GRID, static::CLASSNAME_CUSTOM_VALUE_PREFIX . $this->custom_table->table_name]);
            // a list with no row says what to do next. After the grid: it is rendered when the grid
            // has read its page, so nothing is counted twice
            if ($grid instanceof Grid && $grid_item instanceof \Exceedone\Exment\DataItems\Grid\DefaultGrid) {
                $hint = $grid_item->emptyListHint($grid);
                if (!is_null($hint)) {
                    $row->column(12, $hint);
                }
            }
            $row->attribute([
                static::DATANAME_CUSTOM_VIEW_ID => $this->custom_view->id,
                static::DATANAME_CUSTOM_VIEW_SUUID => $this->custom_view->suuid,
                static::DATANAME_CUSTOM_VIEW_NAME => $this->custom_view->view_view_name,
            ]);
        }

        $content->row($row);

        $this->setHiddens($content);

        if (!$modal) {
            PartialCrudService::setGridContent($this->custom_table, $content);
        }
        if (!$modalframe || $modal) {
            Plugin::pluginExecuteEvent(PluginEventType::LOADED, $this->custom_table, [
                'is_modal' => $modal,
                'page_type' => PluginPageType::LIST
            ]);
        }

        return $content;
    }

    /**
     * Create interface.
     *
     * @param Request $request
     * @param Content $content
     * @return bool|Content|Response|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function create(Request $request, Content $content)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::CREATE)) instanceof Response) {
            return $response;
        }

        $this->AdminContent($content);

        Plugin::pluginExecuteEvent(PluginEventType::LOADING, $this->custom_table, [
            'page_type' => PluginPageType::CREATE
        ]);

        $copy_from = $this->getCopyFromSource($request);
        if (isset($copy_from)) {
            // start from the values of a record of another table (#1828); the
            // record is made only when the user saves
            [$copy, $from_custom_value] = $copy_from;
            $model = $copy->makeNewModel($from_custom_value);
            $form = $this->form(null);
            // the read-only columns keep the values copied when the record is saved
            $form->hidden('readonly_copy_from')->default($copy->suuid);
            $form->hidden('readonly_copy_from_id')->default($from_custom_value->id);
            $form->editing(function ($form) {
                $this->filterCopyColumn($form->model());
            })->replicate($model);
            admin_info(
                exmtrans('custom_copy.copy_from.button'),
                admin_html_message(exmtrans('custom_copy.copy_from.message', esc_html($copy->from_custom_table->table_view_name), esc_html($from_custom_value->getLabel())))
            );
        } elseif (!is_null($copy_id = $request->get('copy_id'))) {
            // ignore file and autonumber from target model
            $form = $this->form(null);
            // the read-only columns keep the values copied when the record is saved
            if (is_string($copy_id) || is_int($copy_id)) {
                $form->hidden('readonly_copy_id')->default($copy_id);
            }
            $form->editing(function($form) {
                $model = $form->model();
                $this->filterCopyColumn($model);
                foreach ($model->getRelations() as $relations) {
                    foreach ($relations as $relation) {
                        $this->filterCopyColumn($relation);
                    }
                }
            })->replicate($copy_id);
        } else {
            $form = $this->form(null);
            $jan_code = $request->get("jan_code");
            if($jan_code) {
                $form->hidden("jan_code")->default($jan_code);
                $form->hidden("table_code")->default($this->custom_table->id);
            }
        }

        /** @phpstan-ignore-next-line constructor expects string, ExmentAdminCore\Admin\Form given */
        $row = new Row($form);
        $row->class([static::CLASSNAME_CUSTOM_VALUE_FORM, static::CLASSNAME_CUSTOM_VALUE_PREFIX . $this->custom_table->table_name]);
        $row->attribute([
            static::DATANAME_CUSTOM_VIEW_ID => $this->custom_view->id,
            static::DATANAME_CUSTOM_VIEW_SUUID => $this->custom_view->suuid,
            static::DATANAME_CUSTOM_VIEW_NAME => $this->custom_view->view_view_name,
        ]);
        $content->row($row);
        $this->appendBackToListButton();

        Plugin::pluginExecuteEvent(PluginEventType::LOADED, $this->custom_table, [
            'page_type' => PluginPageType::CREATE
        ]);
        return $content;
    }

    /**
     * Show what the record will look like, without saving it.
     *
     * Backlog puts a プレビュー button next to 追加 for a reason: an issue is read far
     * more often than it is written, and the writer is the only person who can
     * still fix a mangled table or a broken link. Once it is saved, every watcher
     * has already had it in their inbox.
     *
     * Reached by posting the form itself - preview.js retargets the form at this
     * url in a second window - so what is rendered is the form as it stands, not
     * as it was last saved. Nothing here writes: the record is built in memory and
     * dropped when the response ends.
     *
     * @param Request $request
     * @param Content $content
     * @param string $tableKey
     * @param string|int|null $id
     * @return Content|Response
     */
    public function preview(Request $request, Content $content, $tableKey, $id = null)
    {
        $pageType = is_null($id) ? CustomValuePageType::CREATE : CustomValuePageType::EDIT;
        if (($response = $this->firstFlow($request, $pageType, $id)) instanceof Response) {
            return $response;
        }

        $this->AdminContent($content);

        // Start from the stored record when editing, so columns kept off the form
        // (or not editable by this user) still show their real value rather than
        // appearing to have been emptied.
        $custom_value = isset($id) ? $this->custom_table->getValueModel($id) : null;
        if (!isset($custom_value)) {
            $custom_value = $this->custom_table->getValueModel();
        }

        $posted = $request->get('value');
        if (is_array($posted)) {
            $custom_value->setValue($posted);
        }

        $groups = [];
        foreach ($this->custom_form->custom_form_blocks as $custom_form_block) {
            if (!boolval($custom_form_block->available)) {
                continue;
            }
            // A child block holds another table's columns. The detail page lists
            // those rows on their own and never reads them off this record.
            if (array_get($custom_form_block, 'form_block_type') != FormBlockType::DEFAULT) {
                continue;
            }

            $rows = [];
            foreach ($custom_form_block->custom_form_columns as $form_column) {
                if ($form_column->form_column_type != FormColumnType::COLUMN) {
                    continue;
                }

                $column_item = $form_column->column_item;
                if (is_null($column_item)) {
                    continue;
                }

                // the same options and the same hiding as the detail page
                $column_item->setFormColumnOptions($form_column->options);
                $column_item->setCustomForm($this->custom_form);
                if ($column_item->disableDisplayWhenShow()) {
                    continue;
                }

                try {
                    $html = $column_item->setCustomValue($custom_value)->html();
                } catch (\Throwable $ex) {
                    // one column that cannot render must not cost the whole preview
                    \Log::warning($ex);
                    $html = null;
                }

                $rows[] = [
                    'label' => $column_item->label(),
                    'html' => $html,
                ];
            }

            if (!empty($rows)) {
                $groups[] = [
                    'title' => $custom_form_block->form_block_view_name,
                    'rows' => $rows,
                ];
            }
        }

        $content->row(view('exment::form.preview', [
            'table_view_name' => $this->custom_table->table_view_name,
            'groups' => $groups,
        ]));

        return $content;
    }

    /**
     * edit
     *
     * @param Request $request
     * @param Content $content
     * @param $tableKey
     * @param $id
     * @return bool|Content|Response|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function edit(Request $request, Content $content, $tableKey, $id)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::EDIT, $id)) instanceof Response) {
            return $response;
        }

        // if user doesn't have edit permission, redirect to show
        $redirect = $this->redirectShow($id);
        if (isset($redirect)) {
            // Followed inside a frame that redirect would draw a whole record
            // screen, sidebar and all, at the size of a dialog. The screen
            // that opened the frame is told instead, and shows this reader
            // what they were always going to get: the record, not the form.
            if ($request->has(static::FORM_FRAME_KEY)) {
                if ($request->ajax()) {
                    return response()->json([
                        'noedit' => true,
                        'id' => strval($id),
                        'table' => $this->custom_table->table_name,
                    ]);
                }
                return $this->frameSignal('noedit', $id);
            }
            return $redirect;
        }

        $custom_value = $this->custom_table->getValueModel($id);

        // Asked for by a screen that draws its own chrome and wants the form
        // inside a frame - the kanban board's edit popup. Same permissions,
        // same form, same save: only the header, the sidebar and the footer
        // of the admin around it are left out.
        if ($request->has(static::FORM_FRAME_KEY)) {
            return $this->editFrame($request, $id, $custom_value);
        }

        $this->AdminContent($content);

        Plugin::pluginExecuteEvent(PluginEventType::LOADING, $this->custom_table, [
            'page_type' => PluginPageType::EDIT,
            'custom_value' => $custom_value
        ]);
        /** @phpstan-ignore-next-line constructor expects string, ExmentAdminCore\Admin\Form given */
        $row = new Row($this->form($id)->edit($id));
        $row->class([static::CLASSNAME_CUSTOM_VALUE_FORM, static::CLASSNAME_CUSTOM_VALUE_PREFIX . $this->custom_table->table_name]);
        $row->attribute([
            static::DATANAME_CUSTOM_VIEW_ID => $this->custom_view->id,
            static::DATANAME_CUSTOM_VIEW_SUUID => $this->custom_view->suuid,
            static::DATANAME_CUSTOM_VIEW_NAME => $this->custom_view->view_view_name,
        ]);

        $content->row($row);
        $this->appendBackToListButton();
        Plugin::pluginExecuteEvent(PluginEventType::LOADED, $this->custom_table, [
            'page_type' => PluginPageType::EDIT,
            'custom_value' => $custom_value
        ]);
        return $content;
    }

    /**
     * The edit form, alone: no header, no sidebar, no menu.
     *
     * Asked for over ajax - which is how the kanban board asks - the answer
     * is the form and nothing else, because the screen it is going into is a
     * page of this same admin and already holds every stylesheet and script
     * the form needs. Sending all of them again, into a frame of its own,
     * was more than a second of the two it took to open a card.
     *
     * @param Request $request
     * @param mixed $id
     * @param mixed $custom_value
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    protected function editFrame(Request $request, $id, $custom_value)
    {
        Plugin::pluginExecuteEvent(PluginEventType::LOADING, $this->custom_table, [
            'page_type' => PluginPageType::EDIT,
            'custom_value' => $custom_value
        ]);

        $form = $this->frameForm($id);
        $ajax = $request->ajax();
        $body = view('exment::widgets.formframe', array_filter([
            'content' => $form->render(),
            // a page of its own may style the page; a form going into one
            // that is already open may not
            'standalone' => !$ajax,
        ]))->render();

        Plugin::pluginExecuteEvent(PluginEventType::LOADED, $this->custom_table, [
            'page_type' => PluginPageType::EDIT,
            'custom_value' => $custom_value
        ]);

        if ($ajax) {
            return response()->json([
                // the order the layout itself uses: what the fields look
                // like, the fields, what they need beside them, what starts
                // them up
                'body' => static::renderAssetView(Admin::style())
                    . $body
                    . static::renderAssetView(Admin::html())
                    . static::renderAssetView(Admin::script()),
                'assets' => static::frameAssets(),
                'title' => $custom_value->getLabel(),
            ]);
        }

        // Opened as a page of its own - a saved link, or a screen that shows
        // it in a frame. Meant to be framed, which is the reason to say by
        // whom: an edit form of this site, framed by another site, is a form
        // a reader can be made to save without seeing what they are saving.
        return response(view('exment::widgets.partialindex', ['content' => $body])->render())
            ->header('X-Frame-Options', 'SAMEORIGIN');
    }

    /**
     * The edit form as a window wants it: saving to itself, with no way out
     * of the window written into it.
     *
     * @param mixed $id
     * @return \ExmentAdminCore\Admin\Form
     */
    protected function frameForm($id)
    {
        // Every after-save choice leaves for a screen a dialog cannot show -
        // the list, a new record - and "continue editing" would leave the
        // window sitting on a form the board has already been told was saved.
        $form = $this->custom_form->form_item
            ->id($id)
            ->disableSavedRedirectCheck()
            ->form()
            ->edit($id);
        // Pjax posts the form and then looks for a pjax container in the
        // answer. There is none in an answer that only reports the save, so
        // pjax reloaded the url it had posted to - the record screen, chrome
        // and all, in a window the size of a dialog.
        $form->disablePjax();
        // Form::disablePjax() only sets the builder's flag; the attribute
        // that the pjax handler actually matches on lives on the form itself
        $form->removeAttribute('pjax-container');
        // the save has to come back here, not to the screen behind the window
        $form->setAction(admin_urls_query('data', $this->custom_table->table_name, $id, [
            static::FORM_FRAME_KEY => 1,
        ]));

        return $form;
    }

    /**
     * Stylesheets and scripts a field asked for while the form was drawn.
     *
     * A json answer skips the layout, so these buckets hold what the fields
     * added and little else. The screen that receives them loads only what
     * it does not already have.
     *
     * @return array<string, array<int, string>>
     */
    protected static function frameAssets(): array
    {
        $srcs = function ($html, $pattern) {
            preg_match_all($pattern, $html, $matches);
            return array_values(array_unique($matches[1] ?? []));
        };

        return [
            'js' => $srcs(static::renderAssetView(Admin::js()), '/<script[^>]+src=["\']([^"\']+)/'),
            'css' => $srcs(static::renderAssetView(Admin::css()), '/<link[^>]+href=["\']([^"\']+)/'),
        ];
    }

    /**
     * Html of one of the layout's asset buckets.
     *
     * Called without an argument, Admin::style(), html(), script(), js() and
     * css() return the view that draws their bucket; the array in their
     * declared return type belongs to the call that adds to it.
     *
     * @param mixed $view
     * @return string
     */
    protected static function renderAssetView($view): string
    {
        return $view instanceof \Illuminate\Contracts\Support\Renderable ? $view->render() : '';
    }

    /**
     * Did a save from a framed form go through?
     *
     * Read the other way round: a refused save sends the reader back to the
     * form they were on, with the messages in the session. Anything still
     * pointing at that form counts as refused, so a doubtful answer leaves
     * the form on screen instead of closing it over work not yet written.
     *
     * @param RedirectResponse $response
     * @param mixed $id
     * @return bool
     */
    protected function isFrameSaved(RedirectResponse $response, $id): bool
    {
        if (session()->has('errors')) {
            return false;
        }

        $target = $response->getTargetUrl();

        return strpos($target, "/$id/edit") === false
            && strpos($target, static::FORM_FRAME_KEY) === false;
    }

    /**
     * What became of a save sent from a window, as json.
     *
     * admin-core answers a refused save with back()->withErrors(), so by now
     * the messages are in the session, keyed the way the form names its
     * fields. They are taken out of it: the window shows them itself, and
     * left where they are they would surface on the next page opened.
     *
     * @param mixed $id
     * @return \Illuminate\Http\JsonResponse
     */
    protected function frameSaveResult($id)
    {
        $errors = session()->get('errors');
        $bag = $errors ? $errors->getBag('default') : null;

        session()->forget(['toastr', 'errors', '_old_input']);

        if ($bag && $bag->any()) {
            $messages = [];
            foreach ($bag->messages() as $key => $texts) {
                $messages[$key] = implode(' ', (array)$texts);
            }

            return response()->json(['errors' => $messages], 422);
        }

        return response()->json([
            'saved' => true,
            'id' => strval($id),
            'table' => $this->custom_table->table_name,
        ]);
    }

    /**
     * Tell the screen that opened the frame what became of the record.
     *
     * @param string $action 'saved', or 'noedit' for a record this user may read but not write
     * @param mixed $id
     * @return \Illuminate\Http\Response
     */
    protected function frameSignal(string $action, $id)
    {
        // the message belongs to the board, which says so itself. Left in the
        // session it would surface on whatever page the user opened next.
        session()->forget('toastr');

        return response(view('exment::widgets.formframe-signal', [
            'action' => $action,
            'id' => $id,
            'table' => $this->custom_table->table_name,
            'fallback' => admin_url('data', [$this->custom_table->table_name, $id]),
        ])->render())->header('X-Frame-Options', 'SAMEORIGIN');
    }

    /**
     * Render one opt-in relation block after the edit page has loaded.
     *
     * @param Request $request
     * @param string $tableKey
     * @param int|string $id
     * @param int|string $blockId
      * @return \Illuminate\Http\JsonResponse|Response
     */
    public function lazyRelation(Request $request, $tableKey, $id, $blockId)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::EDIT, $id)) instanceof Response) {
            return $response;
        }

        if ($this->redirectShow($id) !== null) {
            abort(403);
        }

        return response()->json($this->custom_form->form_item->id($id)->renderLazyRelationBlock($blockId));
    }

    /**
     * A "back to the list" button at the left of the page title of the data show, create and edit
     * pages, where it is easy to reach. It goes to the list as the user last saw it (the view,
     * the filter, the sort and the page: CustomTable::getGridUrl(true), ISS00363).
     * The button of the other pages is the same (BackButton, added by the Bootstrap middleware),
     * which leaves these pages to this one.
     */
    protected function appendBackToListButton(): void
    {
        BackButton::append($this->custom_table->getGridUrl(true), exmtrans('custom_value.back_to_list'));
    }

    /**
     * Show interface.
     *
     * @param Request $request
     * @param Content $content
     * @param $tableKey
     * @param $id
     * @return bool|Content|Response|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function show(Request $request, Content $content, $tableKey, $id)
    {
        $modal = boolval($request->get('modal'));

        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }

        // who read it (ISS02905)
        \Exceedone\Exment\Services\LogManagement\DataAccessLogs::read($this->custom_table, $id);

        $custom_value = $this->custom_table->getValueModel($id);

        Plugin::pluginExecuteEvent(PluginEventType::LOADING, $this->custom_table, [
            'is_modal' => $modal,
            'page_type' => PluginPageType::SHOW,
            'custom_value' => $custom_value
        ]);

        $show_item = $this->custom_form->show_item->id($id)->modal($modal);
        if ($modal) {
            $content = $show_item->createShowForm();
        } else {
            $this->AdminContent($content);
            $class_type = config('exment.show_page_class_type', 1);
            $content->row(function ($row) use ($show_item, $class_type) {
                if ($class_type != 1) {
                    $row->class([static::CLASSNAME_CUSTOM_VALUE_SHOW, static::CLASSNAME_CUSTOM_VALUE_PREFIX . $this->custom_table->table_name]);
                }
                $row->column(12, $show_item->createShowForm());
            });
            $content->row(function ($row) use ($show_item, $class_type) {
                if ($class_type == 2) {
                    $row->class(['row-eq-height']);
                } else {
                    $row->class(['row-eq-height', static::CLASSNAME_CUSTOM_VALUE_SHOW, static::CLASSNAME_CUSTOM_VALUE_PREFIX . $this->custom_table->table_name]);
                }
                $show_item->setOptionBoxes($row);
            });
            // who read and who changed it, for the users with Audit (ISS02905)
            $box = AuditReportController::recordAccessBox($this->custom_table, intval($id));
            if (isset($box)) {
                $content->row(function ($row) use ($box) {
                    $row->column(12, $box);
                });
            }
            $this->appendBackToListButton();
        }

        Plugin::pluginExecuteEvent(PluginEventType::LOADED, $this->custom_table, [
            'is_modal' => $modal,
            'page_type' => PluginPageType::SHOW,
            'custom_value' => $custom_value
        ]);

        return $content;
    }


    /**
     * compare
     */
    // @phpstan-ignore-next-line
    public function compare(Request $request, Content $content, $tableKey, $id)
    {
        $this->firstFlow($request, CustomValuePageType::SHOW, $id);
        $this->AdminContent($content);

        $show_item = $this->custom_form->show_item->id($id);

        $content->body($show_item->getRevisionCompare($request->get('revision')));
        return $content;
    }

    /**
     * get compare item for pjax
     */
    // @phpstan-ignore-next-line
    public function compareitem(Request $request, Content $content, $tableKey, $id)
    {
        $this->firstFlow($request, CustomValuePageType::SHOW, $id);

        $show_item = $this->custom_form->show_item->id($id);

        return $show_item->getRevisionCompare($request->get('revision'), true);
    }

    /**
     * restore data
     */
    // @phpstan-ignore-next-line
    public function restoreRevision(Request $request, $tableKey, $id)
    {
        $this->firstFlow($request, CustomValuePageType::EDIT, $id);

        $show_item = $this->custom_form->show_item->id($id);

        $revision_suuid = $request->get('revision');

        return $show_item->restoreRevision($revision_suuid);
    }

    /**
     * for file upload function.
     */
    // @phpstan-ignore-next-line
    public function fileupload(Request $request, $tableKey, $id)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }
        $show_item = $this->custom_form->show_item->id($id);
        return $show_item->fileupload($request->file('file_data'));
    }

    /**
     * Replace the file of an attachment (the file it had becomes an older version).
     */
    // @phpstan-ignore-next-line
    public function documentReplace(Request $request, $tableKey, $id, $documentId)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }
        $show_item = $this->custom_form->show_item->id($id);
        return $show_item->documentReplace($request->file('file_data'), $documentId);
    }

    /**
     * The older versions of an attachment.
     */
    // @phpstan-ignore-next-line
    public function documentVersions(Request $request, $tableKey, $id, $documentId)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }
        $show_item = $this->custom_form->show_item->id($id);
        return $show_item->documentVersions($documentId);
    }

    /**
     * The mark "keep" of an older version of an attachment (ISS02982).
     */
    // @phpstan-ignore-next-line
    public function documentVersionKeep(Request $request, $tableKey, $id, $documentId, $versionId)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }
        $show_item = $this->custom_form->show_item->id($id);
        return $show_item->documentVersionKeep($documentId, $versionId, $request->boolean('keep'));
    }

    /**
     * file delete custom column.
     */
    // @phpstan-ignore-next-line
    public function filedelete(Request $request, $tableKey, $id)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::EDIT, $id)) instanceof Response) {
            return $response;
        }

        $show_item = $this->custom_form->show_item->id($id);
        return $show_item->filedelete($request, $this->form($id));
    }

    /**
     * add comment.
     */
    // @phpstan-ignore-next-line
    public function addComment(Request $request, $tableKey, $id)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }
        $comment = $request->get('comment');

        $show_item = $this->custom_form->show_item->id($id);
        return $show_item->addComment($comment);
    }


    /**
     * The html a comment will be shown as (the preview of the comment box).
     *
     * @param Request $request
     * @param mixed $tableKey
     * @param mixed $id
     * @return mixed
     */
    public function previewComment(Request $request, $tableKey, $id)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }

        $show_item = $this->custom_form->show_item->id($id);
        return $show_item->previewComment($request->get('comment'));
    }

    /**
     * Attach an image pasted or dropped into the comment box.
     *
     * @param Request $request
     * @param mixed $tableKey
     * @param mixed $id
     * @return mixed
     */
    public function uploadCommentImage(Request $request, $tableKey, $id)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }

        $show_item = $this->custom_form->show_item->id($id);
        return $show_item->uploadCommentImage($request->file('file'));
    }

    /**
     * remove comment.
     */
    // @phpstan-ignore-next-line
    public function deleteComment(Request $request, $tableKey, $id, $suuid)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }

        $show_item = $this->custom_form->show_item->id($id);
        return $show_item->deleteComment($id, $suuid);
    }


    /**
     * @param Request $request
     */
    // @phpstan-ignore-next-line
    public function import(Request $request)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::IMPORT)) instanceof Response) {
            return $response;
        }

        $grid = $this->custom_view->grid_item;
        return $grid->import($request);
    }

    /**
     * get import modal
     */
    // @phpstan-ignore-next-line
    public function importModal(Request $request, $tableKey)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::IMPORT)) instanceof Response) {
            return $response;
        }

        $grid = $this->custom_view->grid_item;
        $service = $grid->getImportExportService();
        $importlist = Plugin::pluginPreparingImport($this->custom_table);
        return $service->getImportModal($importlist);
    }

    //Function handle plugin click event
    /**
     * @param Request $request
     * @return Response
     */
    // @phpstan-ignore-next-line
    public function pluginClick(Request $request, $tableKey, $id = null)
    {
        if ($request->input('uuid') === null) {
            abort(404);
        }
        // get plugin
        $plugin = Plugin::getPluginByUUID($request->input('uuid'));
        if (!isset($plugin)) {
            abort(404);
        }
        // only a plugin the page offers: active, set for this table, usable by the user
        $offered = Plugin::getPluginsByTable($this->custom_table)->contains(function ($p) use ($plugin) {
            return $p->id == $plugin->id;
        });
        if (!$offered) {
            abort(404);
        }
        // and on a record the user may see
        if (isset($id)) {
            $custom_value = $this->custom_table->getValueModel($id);
            if (!isset($custom_value) || $custom_value->enableAccess() !== true) {
                return getAjaxResponse(['result' => false, 'swaltext' => ErrorCode::PERMISSION_DENY()->getMessage()]);
            }
        }

        \Exment::setTimeLimitLong();

        $class = $plugin->getClass($request->input('plugin_type'), [
            'custom_table' => $this->custom_table,
            'id' => $id,
            'selected_custom_values' => (!is_nullorempty($request->get('select_ids')) ? $this->custom_table->getValueModel()->find($request->get('select_ids')) : collect()),
        ]);
        $response = $class->execute();

        if ($response === false) {
            return getAjaxResponse(false);
        } elseif ($response instanceof \Illuminate\Http\RedirectResponse) {
            return getAjaxResponse([
                'result' => true,
                'toastr' => exmtrans('common.message.success_execute'),
                'redirect' => $response->getTargetUrl(),
            ]);
        } elseif ($response instanceof Response) {
            return $response;
        } elseif (is_array($response)) {
            return getAjaxResponse($response);
        }
        return getAjaxResponse([
            'result' => true,
            'toastr' => exmtrans('common.message.success_execute'),
        ]);
    }

    /**
     * Function handle operation button click event
     *
     * @param Request $request
     * @param $tableKey
     * @param $id
     * @return array|Response
     */
    // @phpstan-ignore-next-line
    public function operationClick(Request $request, $tableKey, $id = null)
    {
        $ids = !is_nullorempty($id) ? $id : $request->input('id');
        if ($request->input('suuid') === null) {
            abort(404);
        }

        // get custom operation
        $operation = CustomOperation::where('suuid', $request->input('suuid'))->first();
        if (!isset($operation)) {
            abort(404);
        }

        // Only what the screens offer: an active operation of this table that
        // is run by a button (the record's page) or as a bulk update (the list).
        if ($operation->custom_table_id != $this->custom_table->id
            || !$operation->active_flg
            || !$operation->matchOperationType([CustomOperationType::BUTTON, CustomOperationType::BULK_UPDATE])) {
            abort(404);
        }

        \Exment::setTimeLimitLong();

        // The button of the record's page runs as it is shown
        // (CustomOperation::enableButton): the table's "Disable on screen" of
        // editing does not stop it (#2171), the permission to edit the record,
        // the workflow lock and the operation's conditions do.
        $response = $operation->execute($this->custom_table, $ids, $request->all(), !is_nullorempty($id));

        if ($response === true) {
            return getAjaxResponse([
                'result' => true,
                'toastr' => exmtrans('common.message.success_execute'),
            ]);
        } else {
            if ($request->has('id')) {
                return [
                    'result' => false,
                    'message' => $response,
                ];
            } else {
                return getAjaxResponse([
                    'result'  => false,
                    'swal' => exmtrans('common.error'),
                    'swaltext' => $response,
                ]);
            }
        }
    }


    /**
     * Function handle workflow history click event
     *
     * @param Request $request
     * @param $tableKey
     * @param $id
     * @return bool|Response|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|Response
     */
    // @phpstan-ignore-next-line
    public function workflowHistoryModal(Request $request, $tableKey, $id = null)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }

        // execute history
        $custom_value = $this->custom_table->getValueModel($id);
        $show_item = $this->custom_form->show_item->id($id);
        $form = $show_item->getWorkflowHistory();

        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => exmtrans('common.workflow_history'),
            'showSubmit' => false,
            'modalSize' => 'modal-xl',
        ]);
    }

    /**
     * The board a background call of a kanban board belongs to.
     *
     * The call names the board's view, and that view is the one answered for -
     * not the one the user opened last, which can be another board in another
     * tab. Naming it does not make it the table's default view for the user
     * either, see $remember_view.
     *
     * @param Request $request
     * @return KanbanGrid|Response
     */
    protected function kanbanGridOf(Request $request)
    {
        $this->remember_view = false;
        if (($response = $this->firstFlow($request, CustomValuePageType::GRID)) instanceof Response) {
            return $response;
        }

        // A view that no longer exists, or one of another table, leaves the
        // user's default view of this table in its place - an answer for a
        // board nobody asked about.
        if (!isMatchString($this->custom_view->suuid, $request->get('view'))) {
            abort(404);
        }

        $grid_item = $this->custom_view->grid_item;
        if (!($grid_item instanceof KanbanGrid)) {
            abort(404);
        }

        return $grid_item;
    }

    /**
     * Next slice of one kanban column, for the "load more" button.
     *
     * The board asks for one column at a time, so a lane with thousands of
     * records never has to arrive in one page. The same route answers the
     * keyword search and the column figures, so a board only ever has one
     * url to know about.
     */
    // @phpstan-ignore-next-line
    public function kanbanCards(Request $request, $tableKey)
    {
        $grid_item = $this->kanbanGridOf($request);
        if ($grid_item instanceof Response) {
            return $grid_item;
        }

        // an embedded board (project portal) shows one parent's records only,
        // and its ajax calls have to stay inside that parent too
        if (!is_nullorempty($request->get('embed_ptype')) && !is_nullorempty($request->get('embed_pid'))) {
            $grid_item->setEmbedRelation($request->get('embed_ptype'), $request->get('embed_pid'));
        }

        // The filters on screen. A board read per column holds the first
        // slice of each column only, so the filters are run here, on every
        // read below - the cards, the next slice, the figures (#2185).
        $state = $request->get('state');
        if (is_string($state) && $state !== '') {
            $decoded = json_decode($state, true);
            if (is_array($decoded)) {
                $grid_item->setBoardState($decoded);
            }
        }
        if ($request->get('reload')) {
            return response()->json($grid_item->filteredBoard());
        }

        // the board asks for its figures again after it has written a record,
        // so the totals it shows describe the table as it is now
        if ($request->get('stats')) {
            return response()->json($grid_item->columnStats());
        }

        // one card read back after it was edited on the board, so the chip,
        // the colour and the label on it come from the same place they came
        // from when the board was drawn
        if (!is_nullorempty($request->get('cards'))) {
            return response()->json($grid_item->cardsOf(explode(',', strval($request->get('cards')))));
        }

        // the same endpoint answers both: a keyword searches the whole table,
        // otherwise it is the next slice of one board column
        $keyword = trim(strval($request->get('q')));
        if ($keyword !== '') {
            return response()->json($grid_item->searchCards($keyword));
        }

        return response()->json($grid_item->moreCards(
            strval($request->get('key')),
            intval($request->get('offset')),
            $request->get('lane')
        ));
    }

    /**
     * Save what a kanban board is showing as a new view of the same table.
     *
     * The board filters in the browser, so this writes no filter conditions:
     * it copies the view the board was drawn from and remembers the state on
     * screen as the state the new view opens with.
     */
    // @phpstan-ignore-next-line
    public function kanbanSaveView(Request $request, $tableKey)
    {
        $grid_item = $this->kanbanGridOf($request);
        if ($grid_item instanceof Response) {
            return $grid_item;
        }

        // A view belongs to the table's settings, not to its data, so the
        // board asks the same as the view settings screen does - see
        // KanbanGrid::canSaveAsView().
        if (!KanbanGrid::canSaveAsView($this->custom_table)) {
            abort(403);
        }

        // the length of the column the name is stored in, as on the view
        // settings screen
        $validator = \Validator::make($request->all(), [
            'name' => 'required|string|max:40',
        ], [], [
            'name' => exmtrans('custom_view.kanban_save_view_name'),
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $view = $grid_item->saveAsView(
            strval($request->get('name')),
            (array)$request->get('state', [])
        );

        return response()->json([
            'suuid' => strval($view->suuid),
            'url' => $this->custom_table->getGridUrl(true, ['view' => $view->suuid]),
            'name' => strval($view->view_view_name),
            'view_type' => intval($view->view_type),
            // what was made: a user view, or a system view where user views are not used (#2151)
            'message' => exmtrans(
                intval($view->view_type) === \Exceedone\Exment\Enums\ViewType::USER ? 'custom_view.message.kanban_view_saved' : 'custom_view.message.kanban_view_saved_system',
                strval($view->view_view_name)
            ),
        ]);
    }


    /**
     * Workflow history of one record, as plain json.
     *
     * The record screen already has a modal for this, built as a form. The
     * board draws a compact timeline inside its drawer instead, and asks for
     * it only when a card is opened - so a 300 card board keeps its weight.
     */
    // @phpstan-ignore-next-line
    public function kanbanHistory(Request $request, $tableKey, $id = null)
    {
        if (($response = $this->firstFlow($request, CustomValuePageType::SHOW, $id)) instanceof Response) {
            return $response;
        }

        $custom_value = $this->custom_table->getValueModel($id);
        if (!isset($custom_value)) {
            abort(404);
        }

        $rows = [];
        foreach ($custom_value->getWorkflowHistories() as $workflow_value) {
            $workflow_action = $workflow_value->workflow_action_cache;
            // created_user is already the printable name, not a model
            $created_user = strval($workflow_value->created_user);

            $rows[] = [
                'at' => isset($workflow_value->created_at) ? $workflow_value->created_at->format('Y-m-d H:i') : '',
                'action' => isset($workflow_action) ? strval($workflow_action->action_name) : '',
                // a deleted (deactivated) workflow's start is still named
                'from' => strval(WorkflowStatus::getWorkflowStatusName(
                    $workflow_value->workflow_status_from_id,
                    Workflow::getEloquentWithTrashed($workflow_value->workflow_id)
                )),
                'to' => strval($workflow_value->workflow_status_name),
                'user' => $created_user,
                'comment' => strval($workflow_value->comment),
            ];
        }

        return response()->json(['rows' => $rows]);
    }

    /**
     * get action modal
     */
    // @phpstan-ignore-next-line
    public function actionModal(Request $request, $tableKey, $id)
    {
        if (is_null($id) || $request->input('action_id') === null) {
            abort(404);
        }
        // get action
        $action = WorkflowAction::find($request->input('action_id'));
        if (!isset($action)) {
            abort(404);
        }

        // @phpstan-ignore-next-line
        return $action->actionModal($this->custom_table->getValueModel($id));
    }

    /**
     * Function handle workflow click event
     *
     * @param Request $request
     * @param $tableKey
     * @param $id
     * @return array
     */
    // @phpstan-ignore-next-line
    public function actionClick(Request $request, $tableKey, $id)
    {
        if (is_null($id) || $request->input('action_id') === null) {
            abort(404);
        }
        // get action
        $action = WorkflowAction::find($request->input('action_id'));
        if (!isset($action)) {
            abort(404);
        }

        $custom_value = $this->custom_table->getValueModel($id);

        //validation - an approval this user already gave is not given again
        $workflow_actions = $custom_value->getWorkflowActions(true, false, true);
        if (!$workflow_actions->contains(function($workflow_action) use($action){
            // @phpstan-ignore-next-line
            return $workflow_action->id == $action->id;
        })) {
            return ([
                'result'  => false,
                'toastr' => sprintf(exmtrans('workflow.message.status_changed')),
            ]);
        }

        // @phpstan-ignore-next-line
        $action->executeAction($custom_value, [
            'comment' => $request->get('comment'),
            'next_work_users' => $request->get('next_work_users'),
            'get_by_userinfo_action' => $request->get('get_by_userinfo_action'),
        ]);

        return ([
            'result'  => true,
            'toastr' => sprintf(exmtrans('common.message.success_execute')),
        ]);
    }

    /**
     * The modal of the workflow action run on the ticked records of the list (#1648).
     *
     * @param Request $request
     * @param mixed $tableKey
     * @return Response
     */
    public function workflowBulkModal(Request $request, $tableKey)
    {
        $service = new WorkflowBulkService($this->custom_table, $request->input('id'));
        $count = count($service->getIds());
        $candidates = $service->getCandidates();

        $form = new ModalForm();
        $form->action(admin_urls('data', $this->custom_table->table_name, 'workflowBulkClick'));
        $form->method('POST');

        if ($candidates->count() == 0) {
            $form->descriptionHtml('<p>' . esc_html(exmtrans('workflow.bulk.message.no_action', $count)) . '</p>');
            return getAjaxResponse([
                'body'  => $form->render(),
                'script' => $form->getScript(),
                'title' => exmtrans('workflow.bulk.title'),
                'showSubmit' => false,
            ]);
        }

        $form->descriptionHtml('<p>' . esc_html(exmtrans('workflow.bulk.message.description', $count)) . '</p>');

        $options = $candidates->mapWithKeys(function ($candidate) use ($count) {
            $action = $candidate['action'];
            return [$action->id => exmtrans('workflow.bulk.action_option', $action->action_name, count($candidate['ids']), $count)];
        })->toArray();
        $field = $form->select('action_id', exmtrans('workflow.action_name'))
            ->options($options)
            ->required()
            ->disableClear();
        if (count($options) == 1) {
            $field->default(array_key_first($options));
        }

        // the next work users: only when one of the actions asks for them on one of the records
        $selectActions = $candidates->filter(function ($candidate) use ($service) {
            return $service->needsNextWorkUsers($candidate['action']);
        });
        if ($selectActions->count() > 0) {
            list($userOptions, $ajax) = CustomValueAuthoritable::getUserOrgSelectOptions($this->custom_table, null, true);
            $field = $form->multipleSelect('next_work_users', exmtrans('workflow.next_work_users'))
                ->options($userOptions)
                ->ajax($ajax)
                ->help(exmtrans('workflow.bulk.help.next_work_users', $selectActions->map(function ($candidate) {
                    return $candidate['action']->action_name;
                })->implode(exmtrans('common.separate_word'))));
            if ($selectActions->count() == $candidates->count()) {
                $field->required();
            }
        }

        $commentActions = $candidates->filter(function ($candidate) {
            return $candidate['action']->comment_type != WorkflowCommentType::NOTUSE;
        });
        if ($commentActions->count() > 0) {
            $field = $form->textarea('comment', exmtrans('common.comment'))->rows(3);
            $requiredActions = $candidates->filter(function ($candidate) {
                return $candidate['action']->comment_type == WorkflowCommentType::REQUIRED;
            });
            if ($requiredActions->count() == $candidates->count()) {
                $field->required();
            } elseif ($requiredActions->count() > 0) {
                $field->help(exmtrans('workflow.bulk.help.comment', $requiredActions->map(function ($candidate) {
                    return $candidate['action']->action_name;
                })->implode(exmtrans('common.separate_word'))));
            }
        }

        $form->hidden('id')->default(implode(',', $service->getIds()));
        $form->setWidth(9, 3);

        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => exmtrans('workflow.bulk.title'),
            'submitlabel' => exmtrans('workflow.bulk.submit'),
        ]);
    }

    /**
     * Run the workflow action on the ticked records of the list (#1648).
     *
     * @param Request $request
     * @param mixed $tableKey
     * @return array<string, mixed>
     */
    public function workflowBulkClick(Request $request, $tableKey)
    {
        $service = new WorkflowBulkService($this->custom_table, $request->input('id'));
        $action = is_numeric($request->input('action_id')) ? WorkflowAction::where('id', $request->input('action_id'))->first() : null;
        $data = [
            'comment' => $request->get('comment'),
            'next_work_users' => $request->get('next_work_users'),
        ];

        $error = $service->validate($action, $data);
        if (!is_null($error)) {
            return [
                'result'  => false,
                'toastr' => $error,
            ];
        }

        \Exment::setTimeLimitLong();
        /** @var WorkflowAction $action */
        $result = $service->execute($action, $data);
        $skipped = WorkflowBulkService::skippedText($result);

        if (count($result['executed']) == 0) {
            return [
                'result'  => false,
                'swal' => exmtrans('workflow.bulk.message.none_executed'),
                'swaltext' => $skipped,
                // the list behind is stale
                'reload' => true,
            ];
        }

        return [
            'result'  => true,
            'swal' => exmtrans('workflow.bulk.message.executed', count($result['executed'])),
            'swaltext' => $skipped,
        ];
    }

    /**
     * get copy modal
     */
    // @phpstan-ignore-next-line
    public function copyModal(Request $request, $tableKey, $id)
    {
        if ($request->input('uuid') === null) {
            abort(404);
        }
        // get copy eloquent
        $uuid = $request->input('uuid');
        $copy = CustomCopy::findBySuuid($uuid);
        if (!isset($copy)) {
            abort(404);
        }

        $from_table_view_name = esc_html($this->custom_table->table_view_name);
        $to_table_view_name = esc_html($copy->to_custom_table->table_view_name);
        $path = admin_urls('data', $this->custom_table->table_name, $id, 'copyClick');

        // create form fields
        $form = new ModalForm();
        $form->action($path);
        $form->method('POST');

        $copy_input_columns = $copy->custom_copy_input_columns ?? [];

        // add form
        $form->descriptionHtml(sprintf(exmtrans('custom_copy.dialog_description'), $from_table_view_name, $to_table_view_name, $to_table_view_name));
        foreach ($copy_input_columns as $copy_input_column) {
            $field = FormHelper::getFormFieldObj($this->custom_table, $copy_input_column->to_custom_column, [
                'columnOptions' => [
                    'as_modal' => true,
                ]
            ]);
            $form->pushField($field);
        }
        $form->hidden('uuid')->default($uuid);

        $form->setWidth(10, 2);

        // get label
        if ($copy instanceof CustomCopy && !is_null($copy->label())) {
            $label = $copy->label();
        } elseif (!is_null(array_get($copy, 'options.label'))) {
            $label = array_get($copy, 'options.label');
        } else {
            $label = exmtrans('common.copy');
        }

        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => $label
        ]);
    }

    /**
     * The copy setting and the record the new-record form starts from.
     *
     * From "copy_from" (the suuid of a copy setting) and "copy_from_id" (a record
     * of its source table). Anything that does not hold - another table's
     * setting, a setting not on the create form, a record the user may not see -
     * gives null, and the form opens empty.
     *
     * @param Request $request
     * @return array{0: CustomCopy, 1: \Exceedone\Exment\Model\CustomValue}|null
     */
    protected function getCopyFromSource(Request $request): ?array
    {
        $uuid = $request->get('copy_from');
        $id = $request->get('copy_from_id');
        if (!is_string($uuid) || is_nullorempty($id)) {
            return null;
        }

        $copy = $this->getCopyFromSetting($uuid);
        if (!isset($copy)) {
            return null;
        }

        $from_custom_value = getModelName($copy->from_custom_table)::find($id);
        if (!isset($from_custom_value) || $from_custom_value->enableAccess() !== true) {
            return null;
        }
        return [$copy, $from_custom_value];
    }

    /**
     * A copy setting whose button is on this table's new-record form.
     *
     * @param mixed $uuid
     * @return CustomCopy|null
     */
    protected function getCopyFromSetting($uuid): ?CustomCopy
    {
        if (!is_string($uuid)) {
            return null;
        }
        /** @var CustomCopy|null $copy */
        $copy = CustomCopy::getCreateSources($this->custom_table)->first(function ($copy) use ($uuid) {
            return $copy->suuid === $uuid;
        });
        return $copy;
    }

    /**
     * get operation modal
     */
    // @phpstan-ignore-next-line
    public function operationModal(Request $request, $tableKey, $id = null)
    {
        if ($request->input('suuid') === null) {
            abort(404);
        }
        // get copy eloquent
        $suuid = $request->input('suuid');
        $operation = CustomOperation::findBySuuid($suuid);
        if (!isset($operation)) {
            abort(404);
        }

        $table_view_name = esc_html($this->custom_table->table_view_name);
        $path = admin_urls('data', $this->custom_table->table_name, $id, 'operationClick');

        if (is_null($id)) {
            if ($request->input('id') === null) {
                abort(404);
            }
            $id = $request->input('id');
        }

        // create form fields
        $form = new ModalForm();
        $form->action($path);
        $form->method('POST');

        $operation_input_columns = $operation->custom_operation_input_columns ?? [];

        // add form
        $form->descriptionHtml(sprintf(exmtrans('custom_operation.dialog_description'), $table_view_name));
        foreach ($operation_input_columns as $operation_input_column) {
            $field = FormHelper::getFormFieldObj($this->custom_table, $operation_input_column->custom_column, [
                'columnOptions' => [
                    'as_modal' => true,
                    'is_operation' => true,
                ]
            ]);
            \Exceedone\Exment\Services\HiddenReferences::showInDialog($field, $this->custom_table, $operation_input_column->custom_column, $id);
            $form->pushField($field);
        }
        $form->hidden('suuid')->default($suuid);
        $form->hidden('id')->default($id);

        $form->setWidth(10, 2);

        // get label
        if (!is_null(array_get($operation, 'options.label'))) {
            $label = array_get($operation, 'options.label');
        } else {
            $label = exmtrans('common.updated');
        }

        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => $label
        ]);
    }

    /**
     * Function handle copy click event
     *
     * @param Request $request
     * @param $tableKey
     * @param $id
     * @return Response
     */
    // @phpstan-ignore-next-line
    public function copyClick(Request $request, $tableKey, $id = null)
    {
        if ($request->input('uuid') === null) {
            abort(404);
        }
        // get copy eloquent
        $copy = CustomCopy::findBySuuid($request->input('uuid'));
        if (!isset($copy)) {
            abort(404);
        }

        // The copy is a setting of this table; the record is one the user may
        // see; the copy creates a record in the other table, so the user may
        // create there (the button holds to the same).
        if ($copy->from_custom_table_id != $this->custom_table->id) {
            abort(404);
        }
        $custom_value = getModelName($this->custom_table)::find($id);
        if (!isset($custom_value) || $custom_value->enableAccess() !== true) {
            return getAjaxResponse(['result' => false, 'swaltext' => ErrorCode::PERMISSION_DENY()->getMessage()]);
        }
        $to_custom_table = $copy->to_custom_table;
        if (!isset($to_custom_table) || $to_custom_table->enableCreate(true) !== true) {
            return getAjaxResponse(['result' => false, 'swaltext' => ErrorCode::PERMISSION_DENY()->getMessage()]);
        }

        // execute copy
        $response = $copy->executeRequest($custom_value, $request);

        if (isset($response)) {
            return getAjaxResponse($response);
        }
        //TODO:error
        return getAjaxResponse(false);
    }

    /**
     * create notify mail send form
     */
    // @phpstan-ignore-next-line
    public function notifyClick(Request $request, $tableKey, $id = null)
    {
        $targetid = $request->get('targetid');
        if (!isset($targetid)) {
            abort(404);
        }

        $notify = Notify::where('suuid', $targetid)->where('active_flg', 1)->first();
        if (!isset($notify)) {
            abort(404);
        }

        $service = new NotifyService($notify, $targetid, $tableKey, $id);
        $form = $service->getNotifyDialogForm();

        if ($form === false) {
            return getAjaxResponse([
                'result'  => false,
                'swal' => exmtrans('common.error'),
                'swaltext' => exmtrans('notify.message.no_action_target'),
            ]);
        }

        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => exmtrans('custom_value.sendmail.title')
        ]);
    }

    /**
     * create share form
     */
    // @phpstan-ignore-next-line
    public function shareClick(Request $request, $tableKey, $id)
    {
        // get customvalue
        $custom_table = CustomTable::getEloquent($tableKey);
        $custom_value = $custom_table->getValueModel($id);
        // the dialog, like its save (CustomValueAuthoritable::saveShareDialogForm), is for whoever
        // may edit and share the record: the button is shown to them alone, the request itself is
        // open to anyone who may view it
        if (!isset($custom_value) || !$custom_table->hasPermissionEditData($id) || !$custom_table->hasPermission(Permission::CUSTOM_VALUE_SHARE)) {
            return getAjaxResponse(['result' => false, 'toastr' => trans('admin.deny')]);
        }
        $form = CustomValueAuthoritable::getShareDialogForm($custom_value);

        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => exmtrans('common.shared')
        ]);
    }

    /**
     * restore trashed value
     */
    // @phpstan-ignore-next-line
    public function restoreClick(Request $request, $tableKey, $id)
    {
        return $this->restore($request, $tableKey, $id);
    }

    /**
     * restore trashed value
     */
    // @phpstan-ignore-next-line
    public function rowRestore(Request $request, $tableKey)
    {
        return $this->restore($request, $tableKey, $request->get('id'));
    }

    /**
     * set notify target users and  get form
     */
    // @phpstan-ignore-next-line
    public function sendTargetUsers(Request $request, $tableKey, $id = null)
    {
        $service = $this->getNotifyService($tableKey, $id);

        // get target users
        $target_users = request()->get('target_users');

        $form = $service->getNotifyDialogFormMultiple($target_users);

        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => exmtrans('custom_value.sendmail.title')
        ]);
    }


    /**
     * send mail
     */
    // @phpstan-ignore-next-line
    public function sendMail(Request $request, $tableKey, $id = null)
    {
        $service = $this->getNotifyService($tableKey, $id);

        return $service->sendNotifyMail($this->custom_table);
    }


    /**
     * set share users organizations
     */
    // @phpstan-ignore-next-line
    public function sendShares(Request $request, $tableKey, $id)
    {
        // get customvalue
        $custom_value = CustomTable::getEloquent($tableKey)->getValueModel($id);
        return CustomValueAuthoritable::saveShareDialogForm($custom_value);
    }


    /**
     * Make a form builder.
     * @param string|int|null $id if edit mode, set model id
     * @return Form
     */
    protected function form($id = null)
    {
        $form_item = $this->custom_form->form_item;
        return $form_item->id($id)->form();
    }

    // @phpstan-ignore-next-line
    protected function restore(Request $request, $tableKey, $id)
    {
        $ids = stringToArray($id);

        \DB::beginTransaction();
        try {
            foreach ($ids as $id) {
                // get customvalue
                $custom_value = CustomTable::getEloquent($tableKey)->getValueModel($id, true);
                if (!isset($custom_value)) {
                    \DB::rollback();
                    return getAjaxResponse(false);
                }

                if (!$custom_value->trashed()) {
                    continue;
                }

                // the edit permission of the row (enableEdit() refuses a row in the trash)
                if (!$custom_value->custom_table->hasPermissionEditData($custom_value)) {
                    \DB::rollback();
                    return getAjaxResponse([
                        'result'  => false,
                        'message' => ErrorCode::PERMISSION_DENY()->getMessage(),
                    ]);
                }

                $custom_value->restore();
            }

            \DB::commit();
        } catch (\Exception $e) {
            \DB::rollback();
            return getAjaxResponse([
                'result'  => false,
                'message' => $e->getMessage(),
            ]);
        }

        return getAjaxResponse([
            'result'  => true,
            'message' => exmtrans('custom_value.message.restore_succeeded'),
        ]);
    }

    // @phpstan-ignore-next-line
    protected function getNotifyService($tableKey, $id)
    {
        $targetid = request()->get('mail_template_id');
        if (!isset($targetid)) {
            abort(404);
        }

        $notify = Notify::where('suuid', $targetid)->where('active_flg', 1)->first();
        if (!isset($notify)) {
            abort(404);
        }

        $service = new NotifyService($notify, $targetid, $tableKey, $id);
        return $service;
    }

    /**
     * Check whether user has edit permission
     */
    // @phpstan-ignore-next-line
    protected function redirectShow($id)
    {
        if (!$this->custom_table->hasPermissionEditData($id)) {
            return redirect(admin_url("data/{$this->custom_table->table_name}/$id"));
        }
        return null;
    }

    /**
     * First flow. check role and set form and view id etc.
     * different logic for new, update or show
     */
    // @phpstan-ignore-next-line
    protected function firstFlow(Request $request, $formActionType, $id = null)
    {
        // if this custom_table doesn't have custom_columns, redirect custom_column's page(admin) or back
        if (count($this->custom_table->custom_columns) == 0) {
            if ($this->custom_table->hasPermission(Permission::CUSTOM_TABLE)) {
                admin_toastr(exmtrans('custom_value.help.no_columns_admin'), 'error');
                return redirect(admin_urls('column', $this->custom_table->table_name));
            }

            admin_toastr(exmtrans('custom_value.help.no_columns_user'), 'error');
            return back();
        }

        $this->setFormViewInfo($request, $formActionType, $id);

        // id set, checking as update.
        // check for update
        $code = null;
        $trashed = boolval($request->get('trashed')) || isMatchString($request->get('_scope_'), 'trashed');
        if ($formActionType == CustomValuePageType::CREATE) {
            $code = $this->custom_table->enableCreate(true);
        } elseif ($formActionType == CustomValuePageType::EDIT) {
            $custom_value = $this->custom_table->getValueModel($id);
            $code = $custom_value ? $custom_value->enableEdit(true) : $this->custom_table->getNoDataErrorCode($id);
        } elseif ($formActionType == CustomValuePageType::SHOW) {
            $custom_value = $this->custom_table->getValueModel($id, $trashed && $this->custom_table->enableShowTrashed() === true);
            // @phpstan-ignore-next-line
            $code = $custom_value ? $custom_value->enableAccess(true) : $this->custom_table->getNoDataErrorCode($id);
        } elseif ($formActionType == CustomValuePageType::GRID) {
            $code = $this->custom_table->enableView();
        } elseif ($formActionType == CustomValuePageType::GRIDMODAL) {
            $code = $this->custom_table->enableAccess();
        } elseif ($formActionType == CustomValuePageType::DELETE) {
            $custom_value = $this->custom_table->getValueModel($id, $trashed);
            $code = $custom_value ? $custom_value->enableDelete(true) : $this->custom_table->getNoDataErrorCode($id);
        } elseif ($formActionType == CustomValuePageType::EXPORT) {
            $code = $this->custom_table->enableExport();
        } elseif ($formActionType == CustomValuePageType::IMPORT) {
            // if import, check has create permission(but not check "create" form action)
            $code = $this->custom_table->enableImport();
        }

        if ($code !== true) {
            // @phpstan-ignore-next-line
            Checker::error($code->getMessage());
            return false;
        }

        return true;
    }

    /**
     * validate before delete.
     */
    // @phpstan-ignore-next-line
    protected function validateDestroy($id)
    {
        return $this->custom_table->validateValueDestroy($id);
    }

    /**
     * set view and form info.
     * use session etc
     */
    // @phpstan-ignore-next-line
    protected function setFormViewInfo(Request $request, $formActionType, $id = null)
    {
        // set view. The third argument only decides whether the view is kept
        // as the user's choice, see $remember_view.
        $this->custom_view = CustomView::getDefault($this->custom_table, true, !$this->remember_view);

        // set form data type for form priority
        $form_data_type = CustomValuePageType::getFormDataType($formActionType);
        if (isset($form_data_type)) {
            System::setRequestSession(Define::SYSTEM_KEY_SESSION_FORM_DATA_TYPE, $form_data_type);
        }

        // set form. getPriorityForm() loads a record + evaluates form-priority conditions; it is
        // only needed for form pages (create/edit/show/delete/import) and for one-record-table grids
        // (which render a form). Skip it for plain list/export pages where custom_form is never
        // dereferenced — see the only $this->custom_form usages (show_item / form_item).
        $skipForm = in_array($formActionType, [
            CustomValuePageType::GRID,
            CustomValuePageType::GRIDMODAL,
            CustomValuePageType::EXPORT,
        ], true) && !$this->custom_table->isOneRecord();

        if (!$skipForm) {
            $this->custom_form = $this->custom_table->getPriorityForm($id);
        }
    }

    /**
     * delete file, image, autonumber column from customvalue
     *
     * @param CustomValue $custom_value
     * @return void
     */
    protected function filterCopyColumn(CustomValue $custom_value)
    {
        $custom_value->custom_table->custom_columns->filter(function($column) {
            $column_type = $column->column_type;
            return ColumnType::isAttachment($column_type) || $column_type == ColumnType::AUTO_NUMBER;
        })->each(function($column) use($custom_value) {
            $custom_value->setValue($column->column_name, null, true);
        });
    }

    /**
     * create qrcode form
     */
    // @phpstan-ignore-next-line
    protected function formCreateQrcode(Request $request, $table_id)
    {
        $form = new ModalForm();
        $form->action(route('exment.create_qrcode', ['tableKey' => $table_id]));

        // add form
        $form->number('qr_number', exmtrans("custom_table.qr_code.number_qr"))->default(1)->min(1);
        $form->setWidth(10, 2);
        return getAjaxResponse([
            'body'  => $form->render(),
            'script' => $form->getScript(),
            'title' => exmtrans("custom_table.qr_code.form_title"),
            'submitlabel' => exmtrans("common.save")
        ]);
    }

    /**
     * create qrcode and assign to data
     */
    // @phpstan-ignore-next-line
    protected function createQrCode(Request $request, $table_id)
    {
        $qr_number = $request->get('qr_number');
        if ($qr_number < 1) {
            return response()->json([
                'result'  => false,
                'message' => exmtrans("custom_table.qr_code.validate_qr_number"),
            ]);
        }

        $selected_custom_value_id = [];
        $table = CustomTable::getEloquent($table_id);
        DB::beginTransaction();
        try {
            for ($i = 0; $i < $qr_number; $i++) {
                $target_data = $table->getValueModel();
                $target_data->save();
                $selected_custom_value_id[] = $target_data->id;
            }
            [$tmpPath, $fileName] = $this->createPdf($selected_custom_value_id, $table_id);
            DB::commit();
        } catch (\Exception $exception) {
            //TODO:error handling
            DB::rollback();
            return response()->json([
                'result'  => false,
                'message' => exmtrans("common.message.error_execute"),
            ]);
        }
        $this->qrCreateOrDownloadResponse($tmpPath, $fileName, true, $table_id);
    }

    /**
     * download qrcode to pdf
     */
    // @phpstan-ignore-next-line
    protected function qrcodeDownload(Request $request, $table_id)
    {
        $selected_custom_value_id = $request->get('select_ids');
        if (is_null($selected_custom_value_id)) {
            return getAjaxResponse([
                'result'  => false,
                'message' => exmtrans("custom_table.no_selected"),
            ]);
        }
        [$tmpPath, $fileName] = $this->createPdf($selected_custom_value_id, $table_id);
        $this->qrCreateOrDownloadResponse($tmpPath, $fileName, false, $table_id);
    }

    /**
     * download qrcode response
     */
    // @phpstan-ignore-next-line
    protected function qrCreateOrDownloadResponse($tmpPath, $fileName, $isCreate = false, $table_id = null)
    {
        if (isset($tmpPath) && $table_id) {
            $table = CustomTable::getEloquent($table_id);
            if (!$table->getOption('qr_use')) {
                $table->setOption('qr_use', true);
                $table->save();
            }
            $response = getAjaxResponse([
                'fileBase64' => base64_encode(\File::get($tmpPath)),
                'fileContentType' => \File::mimeType($tmpPath),
                'fileName' => $fileName,
                'toastr' => $isCreate ? exmtrans("custom_table.qr_code.created") : exmtrans("custom_table.qr_code.download_complete"),
            ]);

            $response->send();

            $this->deleteTmpFile($tmpPath);
            exit;
        } else {
            return [
                'result' => false,
                'swaltext' => exmtrans("common.no_file_download"),
            ];
        }
    }

    /**
     * Create and download pdf file.
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function createPdf($selected_custom_value_id, $table_id)
    {
        $selected_custom_values = CustomTable::getEloquent($table_id)->getValueModel()->whereIn('id', $selected_custom_value_id)->get();

        $_img_width = $this->custom_table->getOption('cell_width') != null ? (float)$this->custom_table->getOption('cell_width') : 62;
        $_img_height = $this->custom_table->getOption('cell_height') != null ? (float)$this->custom_table->getOption('cell_height') : 31;
        $margin_left = $this->custom_table->getOption('margin_left') != null ? (float)$this->custom_table->getOption('margin_left') : 9;
        $margin_top =  $this->custom_table->getOption('margin_top') != null ? (float)$this->custom_table->getOption('margin_top') : 9;
        $col_spacing = $this->custom_table->getOption('col_spacing') != null ? (float)$this->custom_table->getOption('col_spacing') : 3;
        $col_per_page = $this->custom_table->getOption('col_per_page') != null ? (float)$this->custom_table->getOption('col_per_page') : 3;
        $row_spacing = $this->custom_table->getOption('row_spacing') != null ? (float)$this->custom_table->getOption('row_spacing') : 0;
        $row_per_page = $this->custom_table->getOption('row_per_page') != null ? (float)$this->custom_table->getOption('row_per_page') : 9;

        $img_width = $this->mmToPixel($_img_width);
        $img_height = $this->mmToPixel($_img_height);

        // null when the PDF could not be made (the callers check isset)
        $tmpPath = null;
        $fileName = null;

        DB::beginTransaction();
        try {
            $img_arr = [];
            $refer_column = $this->custom_table->getOption('refer_column');
            $target_column = $refer_column ? CustomColumn::getEloquent($refer_column) : null;
            $refer_column_name = $target_column ? $target_column->column_name : null;
            $selected_custom_values->each(function ($selected_custom_value)
            use (&$img_arr, $img_width, $img_height, $refer_column_name, $table_id, $refer_column) {
                $selected_id = strval($selected_custom_value->id);
                $refer_column_value = $refer_column_name ? $selected_custom_value->getValue($refer_column_name)
                    : ($refer_column === 'id' ? $selected_id : '');
                if (!$refer_column_value && $refer_column_name) {
                    $target_data = CustomTable::getEloquent($table_id)->getValueModel()->where('id', $selected_id)->first();
                    $target_data->updated_at = now();
                    $target_data->save();
                }
                [$qr_file_name, $qr_file_path] = $this->createStickerImg(
                    $selected_id,
                    $img_width,
                    $img_height,
                    $selected_custom_value,
                    $refer_column_value
                );

                array_push($img_arr, $qr_file_path);

            });
            // 一時ファイルの名前を生成する
            $fileName = '2D-barcode_' . Carbon::now()->format('YmdHis') . '.pdf';
            $tmpPath = getFullpath($fileName, Define::DISKNAME_ADMIN_TMP);
            $pdf = new TCPDF;
            $pdf::setAutoPageBreak(true, 0);
            // @phpstan-ignore-next-line
            $pdf::AddPage('P', 'mm', array(210, 297), true, 'UTF-8', false);

            $count = 0;
            $checkWidth = 0;
            foreach ($img_arr as $img) {
                if (($checkWidth + 1) * $_img_width <= (210 - $margin_left * 2 - ($col_per_page - 1) * $col_spacing)) {
                    $pos_x = ($margin_left + ($_img_width + $col_spacing) * $checkWidth);
                    $pos_y = ($margin_top + ($_img_height  + $row_spacing) * $count);
                    $pdf::Image($img, $pos_x, $pos_y, $_img_width, $_img_height);
                    $checkWidth++;
                } else {
                    $checkWidth = 1;
                    $count++;
                    if (($count + 1) * $_img_height > 297 - $margin_top * 2 - ($row_per_page - 1) * $row_spacing) {
                        $count = 0;
                        // @phpstan-ignore-next-line
                        $pdf::AddPage('P', 'mm', array(210, 297), true, 'UTF-8', false);
                    }
                    $pos_x = $margin_left;
                    $pos_y = ($margin_top + ($_img_height  + $row_spacing) * $count);
                    $pdf::Image($img, $pos_x, $pos_y, $_img_width, $_img_height);
                }
            }
            $pdf::Output($tmpPath, 'F');

            foreach ($img_arr as $value) {
                $this->deleteTmpFile($value);
            }
            DB::commit();
        } catch (\Exception $exception) {
            //TODO:error handling
            DB::rollback();
        }

        return [$tmpPath, $fileName];
    }

    /**
     * Create image of sticker/label for adding to exported excel file.
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function createStickerImg($selected_id, $sticker_img_width, $sticker_img_height, $selected_custom_value, $refer_column_value = null)
    {
        $qr_file_name = 'qrcode_id-' . $selected_id . '_' . Carbon::now()->format('YmdHis') . '.png';
        $qr_file_path = getFullpath($qr_file_name, Define::DISKNAME_ADMIN_TMP);
        $img_margin_top_right = ceil(0.092 * $sticker_img_height);
        $qr_img_height = $qr_img_width = $sticker_img_height - $img_margin_top_right * 2;
        QrCode::format('png')
            ->size(200)
            ->margin(0)
            ->generate(
                $this->createQRUrl($selected_id),
                $qr_file_path
            );
        $qr_img = imagecreatefrompng($qr_file_path);

        $sticker_file_name = 'qrsticker_id-' . $selected_id . '_' . Carbon::now()->format('YmdHis') . '.png';
        $sticker_file_path = getFullpath($sticker_file_name, Define::DISKNAME_ADMIN_TMP);
        $sticker_img = imagecreatetruecolor($sticker_img_width, $sticker_img_height);

        $white  = imagecolorallocate($sticker_img, 255, 255, 255);
        $black = imagecolorallocate($sticker_img, 0, 0, 0);
        $font = base_path('public/font/MS_Gothic.ttf');
        imagefilledrectangle(
            $sticker_img,
            0,
            0,
            $sticker_img_width,
            $sticker_img_height,
            // @phpstan-ignore-next-line
            $white
        );
        $text_center_x = $sticker_img_width - ($sticker_img_width - $qr_img_width - $img_margin_top_right) / 2;
        $space_ww = ($sticker_img_width - $qr_img_width - $img_margin_top_right);
        if ($space_ww >= 100) {
            $size_ww = 18;
        } else {
            $size_ww = floor($space_ww / 5.5);
        }
        $width_ww = ceil($size_ww * 4.8);
        $height_ww = ceil($size_ww * 0.6);
        $text_qr = $this->custom_table->getOption('text_qr');
        $x_cordinate = $text_center_x - $width_ww / 2;
        $font_size = ($sticker_img_width > 280) ? (floor($size_ww * 0.6)) : (floor($size_ww * 0.5));
        imagettftext(
            $sticker_img,
            $font_size,
            0,
            intval($x_cordinate),
            intval(($sticker_img_height + $height_ww) / 3),
            // @phpstan-ignore-next-line
            $black,
            $font,
            $text_qr
        );
        if ($refer_column_value) {
            $y_cordinate = ($sticker_img_height - $img_margin_top_right) / 3 * 2;
            $bbox = imagettfbbox($font_size, 0, $font, $refer_column_value);
            // @phpstan-ignore-next-line
            $text_width = floor(strlen($refer_column_value) / ($bbox[2] / ($sticker_img_width / 2)));
            $wrapped_text = wordwrap($refer_column_value, $text_width > 24 ? 24 : 15, "\n", true);
            $lines = explode("\n", $wrapped_text);
            foreach ($lines as $key => $line) {
                if ($key < 2) {
                    imagettftext(
                        $sticker_img,
                        $font_size,
                        0,
                        intval($x_cordinate),
                        intval($y_cordinate),
                        // @phpstan-ignore-next-line
                        $black,
                        $font,
                        $line
                    );
                    $y_cordinate += 20;
                }
            }
        }
        imagecopyresized(
            $sticker_img,
            // @phpstan-ignore-next-line
            $qr_img,
            intval($img_margin_top_right),
            intval($img_margin_top_right),
            0,
            0,
            intval($qr_img_width),
            intval($qr_img_height),
            200,
            200
        );
        imagepng($sticker_img, $sticker_file_path);

        imagedestroy($sticker_img);
        // @phpstan-ignore-next-line
        imagedestroy($qr_img);

        $this->deleteTmpFile($qr_file_path);

        return [$sticker_file_name, $sticker_file_path];
    }

    /**
     * Delete temporary file in admin_tmp folder.
     *
     * @return void
     */
    // @phpstan-ignore-next-line
    protected function deleteTmpFile($file_path)
    {
        if (\File::exists($file_path)) {
            try {
                \File::delete($file_path);
            } catch (\Exception $ex) {
            }
        }
    }

    /**
     * Create URL to transit to qr page.
     *
     * @return string
     */
    // @phpstan-ignore-next-line
    protected function createQRUrl($selected_id)
    {
        $url = admin_urls('qr-code', $this->custom_table->table_name, $selected_id);
        return $url;
    }

    /**
     * Convert Millimeter to Pixel
     *
     * @return float
     */
    // @phpstan-ignore-next-line
    protected function mmToPixel($mmVal)
    {
        $one_mm_to_pixel = 3.7795275591;
        return $mmVal * $one_mm_to_pixel;
    }

    /**
     * Set hidden element to content block
     *
     * @param Content $content
     */
    // @phpstan-ignore-next-line
    protected function setHiddens($content)
    {
        $gridrow_select_transition = $this->custom_table->getOption('gridrow_select_transition');

        if (is_nullorempty($gridrow_select_transition) || $gridrow_select_transition == 'default') {
            return;
        }

        $html = "<input type='hidden' id='gridrow_select_transition' value='{$gridrow_select_transition}' />";
        $row = new Row($html);
        $row->class('block_hidden');
        $content->row($row);
    }
}
