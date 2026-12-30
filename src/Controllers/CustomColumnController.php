<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Calc\CalcService;
use Exceedone\Exment\Services\Storage\AlterWaitNotice;
use Symfony\Component\HttpFoundation\Response;
use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\ColumnItems\GridCellStyle;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomColumnMulti;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewColumn;
use Exceedone\Exment\Model\CellStylePreset;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Form\Tools;
use Exceedone\Exment\ColumnItems\CustomColumns\SelectValtext;
use Exceedone\Exment\Enums\MultisettingType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Enums\TextAlignType;
use Exceedone\Exment\Enums\EditableUserInfoType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Validator;
use Exceedone\Exment\Jobs\EncryptColumnJob;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Illuminate\Validation\Rule;

class CustomColumnController extends AdminControllerTableBase
{
    /** form_type of columnTypeHtml(): the switch "freeword search target" of a new column */
    public const FORM_TYPE_FREEWORD = 'freeword';
    public const FORM_TYPE_ADD_VIEW = 'add_view';

    use HasResourceTableActions;

    public function __construct(?CustomTable $custom_table, Request $request)
    {
        parent::__construct($custom_table, $request);

        $title = exmtrans("custom_column.header") . ' : ' . ($custom_table ? $custom_table->table_view_name : null);
        $this->setPageInfo($title, $title, exmtrans("custom_column.description"), 'fa-list');
    }

    /**
     * Index interface.
     *
     * @return Content|void
     */
    public function index(Request $request, Content $content)
    {
        //Validation table value
        if (!$this->validateTable($this->custom_table, Permission::CUSTOM_TABLE)) {
            return;
        }
        $this->tellTheWait($content, true);
        return parent::index($request, $content);
    }

    /**
     * Edit
     *
     * @param Request $request
     * @param Content $content
     * @param $tableKey
     * @param $id
     * @return Content|void
     */
    public function edit(Request $request, Content $content, $tableKey, $id)
    {
        //Validation table value
        if (!$this->validateTable($this->custom_table, Permission::CUSTOM_TABLE)) {
            return;
        }
        if (!$this->validateTableAndId(CustomColumn::class, $id, 'column')) {
            return;
        }
        $this->tellTheWait($content, true);
        return parent::edit($request, $content, $tableKey, $id);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param int $id
     *
     * @return \Illuminate\Http\Response|void
     */
    // @phpstan-ignore-next-line
    public function update($tableKey, $id)
    {   
        //Validation table value
        if (!$this->validateTable($this->custom_table, Permission::CUSTOM_TABLE)) {
            return;
        }
        if (!$this->validateTableAndId(CustomColumn::class, $id, 'column')) {
            return;
        }
        if (request()->has('column_type')) {
            $column_type = request()->get('column_type');
            $column = $this->custom_columns->first(function ($value) use ($id) {
                return $value->id == $id;
            });
            if (!$this->validateEditColumnType($column, $column_type)) {
                return;
            }
        }

        return $this->form($id)->update($id);
    }

    /**
     * Create interface.
     *
     * @return Content|void
     */
    public function create(Request $request, Content $content)
    {
        //Validation table value
        if (!$this->validateTable($this->custom_table, Permission::CUSTOM_TABLE)) {
            return;
        }
        $this->tellTheWait($content, false);
        return parent::create($request, $content);
    }

    /**
     * A large table: the others wait with their saves while a column is deleted, and on MariaDB while one is added
     * (AlterWaitNotice). Said on the page and asked before: in the question of the delete buttons, or before the form of a new column is sent.
     */
    protected function tellTheWait(Content $content, bool $delete): void
    {
        $message = AlterWaitNotice::message($this->custom_table);
        if ($message !== null) {
            // the question before a new column is sent: public/vendor/exment/js/alter-wait.js, with the words of this page
            $content->row('<div class="callout callout-warning" id="exment-alter-wait" data-title="' . esc_html(exmtrans('storage_conversion.alter_wait_title'))
                . '" data-confirm="' . esc_html(trans('admin.confirm')) . '" data-cancel="' . esc_html(trans('admin.cancel')) . '">' . esc_html($message) . '</div>');
        }
        // in the question only: the page is opened for other work too
        $message = $delete ? ($message ?? AlterWaitNotice::deleteMessage($this->custom_table)) : null;
        if ($message === null) {
            return;
        }
        // The delete buttons of the page (the list, the form) ask with this text: the question, and below it, smaller, the
        // notice. It is the title of the box, which takes HTML (one element: the title is a flex box),
        // in a string between double quotes.
        $confirm = strval(trans('admin.delete_confirm'));
        app('translator')->addLines(['admin.delete_confirm' => '<span>' . $confirm . "<span style='display:block;margin-top:.8em;font-size:.5em;font-weight:normal;line-height:1.6'>"
            . str_replace(['\\', "\n"], '', esc_html($message)) . '</span></span>'], app()->getLocale());
    }

    /**
     * Make a grid builder.
     *
     * @return Grid
     */
    protected function grid()
    {
        $grid = new Grid(new CustomColumn());
        $grid->column('column_name', exmtrans("custom_column.column_name"))->sortable();
        $grid->column('column_view_name', exmtrans("custom_column.column_view_name"))->sortable();
        $grid->column('column_type', exmtrans("custom_column.column_type"))->sortable()->display(function ($val) {
            return array_get(ColumnType::transArray("custom_column.column_type_options"), $val);
        });
        $grid->column('required', exmtrans("common.required"))->display(function ($val) {
            return \Exment::getTrueMark($val);
        })->escape(false);
        \Exceedone\Exment\Services\ScreenExtensions::call('custom_column.grid', $grid, $this->custom_table);
        $grid->column('index_enabled', exmtrans("custom_column.options.index_enabled"))->display(function ($val) {
            return \Exment::getTrueMark($val);
        })->escape(false);
        $grid->column('options->freeword_search', exmtrans("custom_column.options.freeword_search"))->display(function ($val, $column, CustomColumn $custom_column) {
            // freeword search works only with the index (#2755)
            return \Exment::getTrueMark(boolval($val) && boolval($custom_column->index_enabled));
        })->escape(false);
        $grid->column('unique', exmtrans("custom_column.options.unique"))->display(function ($val) {
            return \Exment::getTrueMark($val);
        })->escape(false);
        $grid->column('order', exmtrans("custom_column.order"))->sortable()->text();

        if (isset($this->custom_table)) {
            $grid->model()->where('custom_table_id', $this->custom_table->id);
        }

        //  $grid->disableCreateButton();
        $grid->disableExport();
        $grid->actions(function (Grid\Displayers\Actions $actions) {
            if ($actions->row->disabled_delete) {
                $actions->disableDelete();
            }
            $actions->disableView();
        });

        $grid->tools(function (Grid\Tools $tools) {
            /** @phpstan-ignore-next-line append() expects ExmentAdminCore\Admin\Grid\Tools\AbstractTool|string, Exceedone\Exment\Form\Tools\CustomTableMenuButton given */
            $tools->append(new Tools\CustomTableMenuButton('column', $this->custom_table));
        });

        // filter
        $grid->filter(function ($filter) {
            // Remove the default id filter
            $filter->disableIdFilter();
            // Add a column filter
            $filter->like('column_name', exmtrans("custom_column.column_name"));
            $filter->like('column_view_name', exmtrans("custom_column.column_view_name"));
            $filter->equal('column_type', exmtrans("custom_column.column_type"))->select(ColumnType::transArray("custom_column.column_type_options"));

            $keys = ['required' => 'common', 'index_enabled' => 'custom_column.options', 'freeword_search' => 'custom_column.options', 'unique' => 'custom_column.options'];
            foreach ($keys as $key => $label) {
                $filter->exmwhere(function ($query, $input) use ($key) {
                    if (is_nullorempty($input)) {
                        return;
                    }
                    if (isMatchString($input, 0)) {
                        $query->where(function ($query) use ($key) {
                            $query->whereIn("options->$key", [0, '0'])
                                ->orWhereNull("options->$key");
                        });
                    } else {
                        $query->whereIn("options->$key", [1, '1']);
                    }
                }, exmtrans("$label.$key"))->radio(\Exment::getYesNoAllOption());
            }
        });
        return $grid;
    }

    /**
     * Make a form builder.
     *
     * @param $id
     * @return Form
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    // @phpstan-ignore-next-line
    protected function form($id = null)
    {
        $form = new Form(new CustomColumn());
        $request = request();

        // get custom_item for option
        $custom_column = CustomColumn::getEloquent($id);

        if (isset($custom_column)) {
            $column_type = $custom_column->column_type;
            $column_item = $custom_column->column_item;
        } elseif (!is_nullorempty($request->get('column_type'))) {
            $column_type = $request->get('column_type');
            $column_item = $this->getCustomItem(request(), $id, $column_type);
        } elseif (!is_nullorempty($request->old('column_type'))) {
            $column_type = $request->old('column_type');
            $column_item = $this->getCustomItem(request(), $id, $column_type);
        } else {
            $column_type = null;
            $column_item = null;
        }

        $form->internal('custom_table_id')->default($this->custom_table->id);
        $form->display('custom_table.table_view_name', exmtrans("custom_table.table"))->default($this->custom_table->table_view_name);

        if (!isset($id)) {
            $classname = CustomColumn::class;
            $form->text('column_name', exmtrans("custom_column.column_name"))
                ->required()
                ->rules([
                    "max:30",
                    "regex:/".Define::RULES_REGEX_SYSTEM_NAME."/",
                    "uniqueInTable:{$classname},{$this->custom_table->id}",
                    Rule::notIn(SystemColumn::arrays()),
                ])
                ->help(sprintf(exmtrans('common.help.max_length'), 30) . exmtrans('common.help_code'));
        } else {
            $form->display('column_name', exmtrans("custom_column.column_name"));
        }

        $form->text('column_view_name', exmtrans("custom_column.column_view_name"))
            ->required()
            ->rules("max:40")
            ->help(exmtrans('common.help.view_name'));

        if (!isset($id)) {
            $id = $form->model()->id;
        }
        $column_type = isset($id) ? CustomColumn::getEloquent($id)->column_type : null;
        if (!isset($id)) {
            $form->select('column_type', exmtrans("custom_column.column_type"))
                ->help(exmtrans("custom_column.help.column_type"))
                ->options(function () {
                    return collect(ColumnType::arrays())->filter(function ($arr) {
                        if (System::organization_available() || $arr != ColumnType::ORGANIZATION) {
                            return true;
                        } else {
                            return false;
                        }
                    })
                    // the column types of the plugins, while the feature is on (ISS02874)
                    ->merge(\Exceedone\Exment\Services\Plugin\PluginColumnTypes::selectable())
                    ->mapWithKeys(function ($column_type) {
                        return [$column_type => ColumnType::getHtml($column_type)];
                    })->toArray();
                })
                ->escapeMarkup(true)
                ->attribute(['data-filtertrigger' =>true,
                    'data-changehtml' => json_encode([
                        [
                            'url' => admin_urls('column', $this->custom_table->table_name, $id, 'columnTypeHtml'),
                            'target' => '.form_dynamic_options',
                            'response' => '.form_dynamic_options_response',
                            'form_type' => 'option',
                        ],
                        // "freeword search target" of a new column: offered on or off by the type
                        [
                            'url' => admin_urls('column', $this->custom_table->table_name, $id, 'columnTypeHtml'),
                            'target' => '.form_freeword_search',
                            'response' => '.form_freeword_search_response',
                            'form_type' => static::FORM_TYPE_FREEWORD,
                        ],
                        // "add to the default view" of a new column: offered on or off by the type
                        [
                            'url' => admin_urls('column', $this->custom_table->table_name, $id, 'columnTypeHtml'),
                            'target' => '.form_add_custom_view',
                            'response' => '.form_add_custom_view_response',
                            'form_type' => static::FORM_TYPE_ADD_VIEW,
                        ],
                    ]),
                ])
                ->required();
        } else {
            $form->display('column_type', exmtrans("custom_column.column_type"))
                ->displayText(function ($val) {
                    return ColumnType::getHtml($val);
                })->escape(false);
            $form->hidden('column_type')->default($column_type);
        }

        $form->embeds('options', exmtrans("custom_column.options.header"), function ($form) use ($column_item, $id, $custom_column) {
            \Exceedone\Exment\Services\ScreenExtensions::call('custom_column.options', $form, $this->custom_table, $id);
            $form->switchbool('required', exmtrans("common.required"));
            $form->switchbool('index_enabled', exmtrans("custom_column.options.index_enabled"))
                ->rules([
                    new Validator\CustomColumnIndexCountRule($this->custom_table, $id),
                    new Validator\CustomColumnUsingIndexRule($id),
                ])
                ->attribute(['data-filtertrigger' =>true])
                ->help(sprintf(exmtrans("custom_column.help.index_enabled"), getManualUrl('column?id=' . \Exment::getManualAnchor('custom_column.options.index_enabled'))));

            // "freeword search target". In its own area: for a new column the page takes the switch
            // again from the server when the column type is chosen (columnTypeHtml), because what it
            // is offered as depends on the type. An existing column shows what it has.
            $form->html('<div class="form_freeword_search">')->plain();
            $this->addFreewordSearchSwitch($form, isset($id) ? null : $this->newColumnTypeOfRequest());
            $form->html('</div>')->plain();

            $form->switchbool('unique', exmtrans("custom_column.options.unique"))
                ->help(exmtrans("custom_column.help.unique"));

            // kept encrypted in the database (ISS00148): while the feature is on, or for a column
            // already encrypted (so it can be turned off)
            if (EncryptedColumns::featureOn() || EncryptedColumns::isEncrypted($custom_column)) {
                $form->switchbool('encrypted', exmtrans("custom_column.options.encrypted"))
                    ->rules([new Validator\EncryptedColumnRule(isset($custom_column) && EncryptedColumns::isEncrypted($custom_column))])
                    ->attribute([
                        'data-filtertrigger' => true,
                        'data-filter' => json_encode(['parent' => 1, 'key' => 'column_type', 'value' => EncryptedColumns::TYPES]),
                    ])
                    ->help(exmtrans("custom_column.help.encrypted"));
                // the first time a column is encrypted: a copy of the key kept apart, said by the
                // person (ISS03002). A value whose key is lost cannot be read again.
                if (!(isset($custom_column) && EncryptedColumns::isEncrypted($custom_column))) {
                    $form->checkboxone('encrypted_key_backup', exmtrans("custom_column.options.encrypted_key_backup"))
                        ->option(['1' => exmtrans("custom_column.options.encrypted_key_backup_option")])
                        ->attribute(['data-filter' => json_encode(['parent' => 1, 'key' => 'options_encrypted', 'value' => '1'])])
                        ->help(exmtrans("custom_column.help.encrypted_key_backup"));
                }
                $form->select('encrypted_mask_visible', exmtrans("custom_column.options.encrypted_mask_visible"))
                    ->options([0 => '0', 1 => '1', 2 => '2', 3 => '3', 4 => '4'])
                    ->default(4)
                    ->disableClear()
                    ->attribute(['data-filter' => json_encode(['parent' => 1, 'key' => 'options_encrypted', 'value' => '1'])])
                    ->help(exmtrans("custom_column.help.encrypted_mask_visible"));
            }

            // what an AI does with the column ("Not given to AI", "Read only for AI"): shown while a
            // feature that uses them is on, or when one is set (so it can be turned off); kept either way
            $aiSettings = [AiDataFilter::COLUMN_OPTION, AiDataFilter::READONLY_OPTION];
            $aiShown = AiDataFilter::settingShown();
            if ($aiShown && !AiDataFilter::tableHidden($this->custom_table)) {
                // the one who adds a column to it may not know that an AI reads the table
                $form->descriptionHtml('<div class="alert alert-info" style="margin-bottom:0">' . esc_html(exmtrans('custom_column.ai_table_open')) . '</div>');
            }
            foreach ($aiSettings as $aiSetting) {
                $aiSet = isset($custom_column) && boolval($custom_column->getOption($aiSetting));
                if ($aiSet && !\Exment::user()->isAdministrator()) {
                    // turned off by a system administrator only (AiDataFilter::keepColumnLevel())
                    $form->hidden($aiSetting)->default('1');
                    $form->descriptionHtml(esc_html(exmtrans("custom_column.options.$aiSetting") . ': YES ' . exmtrans('custom_column.ai_admin_only')));
                } elseif ($aiShown || $aiSet) {
                    $form->switchbool($aiSetting, exmtrans("custom_column.options.$aiSetting"))
                        ->help(exmtrans("custom_column.help.$aiSetting") . ' ' . exmtrans('custom_column.ai_admin_only'));
                }
            }

            $form->switchbool('init_only', exmtrans("custom_column.options.init_only"))
                ->help(exmtrans("custom_column.help.init_only"));

            $form->text('placeholder', exmtrans("custom_column.options.placeholder"))
                ->help(exmtrans("custom_column.help.placeholder"));

            $form->text('dropzone_title', exmtrans("custom_column.options.dropzone_title"))
                ->attribute(['data-filter' => json_encode(['parent' => 1, 'key' => 'column_type', 'value' => ['file', 'image']])])
                ->help(exmtrans("custom_column.help.dropzone_title"));

            $form->text('help', exmtrans("custom_column.options.help"))->help(exmtrans("custom_column.help.help"));

            $form->numberRange('min_width', 'max_width', exmtrans("custom_column.options.min_max_width"))
                ->help(exmtrans("custom_column.help.min_max_width"))
            ;

            $form->select('text_align', exmtrans("custom_column.options.text_align"))
                ->help(exmtrans("custom_column.help.text_align"))
                ->options(TextAlignType::transArray('custom_column.align_type_options'));

            // ----------------------------------------- cell appearance ----
            // Only the data list is affected. A badge compares one record
            // against the others, which the detail screen and the form -
            // showing a single record - have nothing to compare against.
            $form->html('<hr /><h5>' . esc_html(exmtrans('custom_column.options.grid_style_header')) . '</h5>')->plain();

            // The preset is the whole look. There is no per-column tweaking
            // under it: a tweak becomes a preset of its own (the pencil in
            // the picker starts one), so every other column can pick it up
            // instead of the adjustment staying private to this column.
            // A column styled before presets existed carries its settings
            // raw, and showed an empty picker beside a preview full of
            // colored tags - the screen saying nothing while the column
            // plainly had a look. Naming the preset that means the same
            // thing puts the two back in agreement; saving only moves where
            // the answer is kept.
            $form->select('grid_preset', exmtrans("custom_column.options.grid_preset"))
                ->default(isset($custom_column) && is_nullorempty($custom_column->getOption('grid_preset'))
                    ? CellStylePreset::findMatchingKey($custom_column->options) : null)
                ->help(exmtrans("custom_column.help.grid_preset"))
                ->options(CellStylePreset::getPickerOptions())
                ->attribute([
                    'data-cellstyle-preset' => $this->custom_table->table_name,
                    'data-cellstyle-preset-label' => exmtrans('cell_style_preset.edit_preset'),
                    'data-cellstyle-preset-placeholder' => exmtrans('cell_style_preset.select_placeholder'),
                ]);

            // The raw fields of columns styled before presets existed pass
            // through unseen. They keep such a column painted until a preset
            // is picked, and they are what the pencil promotes into a new
            // preset - but the screen no longer edits them one by one.
            foreach (['grid_style', 'grid_color', 'grid_bg_color', 'grid_border_color', 'grid_font_weight', 'grid_icon', 'grid_nowrap'] as $legacy_grid_key) {
                $form->hidden($legacy_grid_key);
            }

            // Per-value colors stay on the column: the values they color are
            // this column's own choices, which no shared preset can know.
            // The script turns the textarea into a small table built from
            // those choices; the textarea itself stays the stored value, so
            // without the script the setting is still editable by hand.
            $form->textarea('grid_value_colors', exmtrans("custom_column.options.grid_value_colors"))
                ->rows(4)
                ->attribute([
                    'data-cellstyle-valuecolors' => '1',
                    'data-cellstyle-labels' => json_encode(GridCellStyle::valueColorLabels()),
                ])
                ->help(exmtrans("custom_column.help.grid_value_colors"));

            $form->html(view('exment::custom-column.cellstyle-preview')->render())->plain();

            if ($this->custom_table->table_name == SystemTableName::USER) {
                $form->select('editable_userinfo', exmtrans("custom_column.editable_userinfo"))
                    ->help(exmtrans("custom_column.help.editable_userinfo"))
                    ->options(EditableUserInfoType::transArray('custom_column.editable_userinfo_options'))
                    ->disableClear()
                    ->default(EditableUserInfoType::VIEW);
            }

            // setting for each settings of column_type. --------------------------------------------------
            // Form options area -- start
            $form->html('<div class="form_dynamic_options">')->plain();
            if (isset($column_item)) {
                $column_item->setCustomColumnForm($form);
            }
            // Form options area -- End
            $form->html('</div>')->plain();

            // the name in the other languages (ISS02859)
            \Exceedone\Exment\Services\NameLocales::addFields($form, exmtrans("custom_column.column_view_name"));
        })->disableHeader();

        $form->number('order', exmtrans("custom_column.order"))->rules("integer")
        ->help(sprintf(exmtrans("common.help.order"), exmtrans('common.custom_column')));

        // if create column, add custom form and view
        if (!isset($id)) {
            $form->exmheader(exmtrans('common.create_only_setting'))->hr();

            $form->switchbool('add_custom_form_flg', exmtrans("custom_column.add_custom_form_flg"))->help(exmtrans("custom_column.help.add_custom_form_flg"))
                ->default("1")
            ;
            // on while the list of the table still has the columns Exment gave it and shows only a
            // few of them (a new table), for a type that fits a list: the columns somebody adds come
            // to the list. Off for any other view and for long text, editor, file and image columns.
            // In its own area: the page takes the switch again when the column type is chosen.
            $form->html('<div class="form_add_custom_view">')->plain();
            $this->addCustomViewSwitch($form, $this->newColumnTypeOfRequest());
            $form->html('</div>')->plain();
            $form->switchbool('add_table_label_flg', exmtrans("custom_column.add_table_label_flg"))->help(exmtrans("custom_column.help.add_table_label_flg"))
                ->default("0")
            ;
            $form->ignore('add_custom_form_flg');
            $form->ignore('add_custom_view_flg');
            $form->ignore('add_table_label_flg');
        }

        // a new column of a column type of a plugin: only while the feature is on (ISS02874), as
        // the list offers it; a type no one registered is not made
        if (!isset($id)) {
            $form->saving(function (Form $form) {
                $type = strval(request()->input('column_type'));
                if (in_array($type, ColumnType::arrays(), true)) {
                    return;
                }
                if (!in_array($type, \Exceedone\Exment\Services\Plugin\PluginColumnTypes::selectable(), true)) {
                    return back()->withInput()->withErrors(['column_type' => exmtrans('custom_column.column_type_not_allowed')]);
                }
            });
        }

        // the values already there are encrypted (or decrypted) when the option changed (ISS00148)
        $wasEncrypted = isset($custom_column) && EncryptedColumns::isEncrypted($custom_column);
        $form->saved(function (Form $form) use ($wasEncrypted) {
            $model = $form->model();
            $this->addColumnAfterSaved($model);
            // a warning only: the choices are saved
            if ($model instanceof CustomColumn && $model->column_type == ColumnType::SELECT_VALTEXT
                && count($overlaps = SelectValtext::overlaps($model->createSelectOptions())) > 0) {
                admin_warning(exmtrans('custom_column.options.select_item'), exmtrans('custom_column.error.select_valtext_overlap', implode(exmtrans('common.separate_word'), array_keys($overlaps))));
            }
            if ($model instanceof CustomColumn && EncryptedColumns::isEncrypted($model) !== $wasEncrypted) {
                EncryptColumnJob::dispatch($model->id, !$wasEncrypted);
                // who said a copy of the key is kept apart, and when (ISS03002, the security check)
                if (!$wasEncrypted) {
                    \Exceedone\Exment\Model\System::data_key_backup_confirmed([
                        'user_id' => \Exment::getUserId(),
                        'at' => date('Y-m-d H:i:s'),
                        'column_id' => $model->id,
                    ]);
                }
            }
        });

        $form->disableCreatingCheck(false);
        $form->disableEditingCheck(false);
        $custom_table = $this->custom_table;
        $form->tools(function (Form\Tools $tools) use ($id, $custom_table) {
            if (isset($id) && boolval(CustomColumn::getEloquent($id)->disabled_delete)) {
                $tools->disableDelete();
            }
            // @phpstan-ignore-next-line
            $tools->add(new Tools\CustomTableMenuButton('column', $custom_table));
        });
        \Exceedone\Exment\Services\ScreenExtensions::call('custom_column.form', $form, $this->custom_table, $id);
        return $form;
    }

    // @phpstan-ignore-next-line
    public function calcModal(Request $request, $tableKey, $id = null)
    {
        // get other columns
        // return $id is null(calling create fuction) or not match $id and row id.
        $custom_column_options = CalcService::getCalcCustomColumnOptions($id, $this->custom_table);

        // get value
        $value = $request->get('options_calc_formula') ?? '';

        $render = view('exment::custom-column.calc_formula_modal', [
            'custom_columns' => $custom_column_options,
            'value' => $value,
            'symbols' => CalcService::getSymbols(),
        ]);
        return getAjaxResponse([
            'body'  => $render->render(),
            'showReset' => true,
            'title' => exmtrans("custom_column.options.calc_formula"),
            'contentname' => 'options_calc_formula',
            'submitlabel' => trans('admin.setting'),
            'disableSubmit' => true,
            'modalSize' => 'modal-xl',
        ]);
    }


    /**
     * add column form and view after saved
     */
    // @phpstan-ignore-next-line
    protected function addColumnAfterSaved($model)
    {
        // set custom form columns --------------------------------------------------
        $add_custom_form_flg = app('request')->input('add_custom_form_flg');
        if (boolval($add_custom_form_flg)) {
            $form = CustomForm::getDefault($this->custom_table);
            $form_block = $form->custom_form_blocks()->where('form_block_type', FormBlockType::DEFAULT)->first();

            // whether saved check (as index)
            $exists = $form_block->custom_form_columns()
                ->where('form_column_target_id', $model->id)
                ->where('form_column_type', FormColumnType::COLUMN)
                ->count() > 0;

            if (!$exists) {
                // get order
                $order = $form_block->custom_form_columns()
                    ->where('row_no', 1)
                    ->where('column_no', 1)
                    ->where('form_column_type', FormColumnType::COLUMN)
                    ->max('order') ?? 0;
                $order++;

                // get width
                // @phpstan-ignore-next-line
                $width = $form_block->custom_form_columns()
                    ->where('row_no', 1)
                    ->where('column_no', 1)
                    ->select('width')
                    ->pluck('width')
                    ->first() ?? 2;

                $custom_form_column = new CustomFormColumn();
                $custom_form_column->custom_form_block_id = $form_block->id;
                $custom_form_column->form_column_type = FormColumnType::COLUMN;
                $custom_form_column->form_column_target_id = $model->id;
                $custom_form_column->row_no = 1;
                $custom_form_column->column_no = 1;
                $custom_form_column->width = $width;
                $custom_form_column->order = $order;
                $custom_form_column->save();
            }
        }

        // set custom form columns --------------------------------------------------
        $add_custom_view_flg = app('request')->input('add_custom_view_flg');
        $view = boolval($add_custom_view_flg) ? CustomView::getDefault($this->custom_table, false) : null;
        // the view of all the data made just now (the first column of a new table) has the column
        // already when it is indexed (createDefaultViewColumns): not twice
        if (isset($view) && !$view->custom_view_columns()
            ->where('view_column_type', ConditionType::COLUMN)
            ->where('view_column_target_id', $model->id)
            ->exists()) {
            // get order
            if ($view->custom_view_columns()->count() == 0) {
                $order = 1;
            } else {
                // get order. ignore system column and footer
                $order = $view->custom_view_columns
                    ->filter(function ($custom_view_column) {
                        if ($custom_view_column->view_column_type != ConditionType::SYSTEM) {
                            return true;
                        }
                        $systemColumn = SystemColumn::getOption(['id' => $custom_view_column->view_column_target_id]);
                        if (!isset($systemColumn)) {
                            return false;
                        }

                        // check not footer
                        return !boolval(array_get($systemColumn, 'footer'));
                    })->max('order') ?? 1;
                $order++;
            }

            $custom_view_column = new CustomViewColumn();
            $custom_view_column->custom_view_id = $view->id;
            $custom_view_column->view_column_type = ConditionType::COLUMN;
            $custom_view_column->view_column_target = $model->id;
            $custom_view_column->order = $order;

            $custom_view_column->save();
        }


        // set table labels --------------------------------------------------
        $add_table_label_flg = app('request')->input('add_table_label_flg');
        if (boolval($add_table_label_flg)) {
            $priority = CustomColumnMulti::where('custom_table_id', $this->custom_table->id)->where('multisetting_type', MultisettingType::TABLE_LABELS)->max('priority') ?? 0;

            CustomColumnMulti::create([
                'custom_table_id' => $this->custom_table->id,
                'multisetting_type' => MultisettingType::TABLE_LABELS,
                'priority' => ++$priority,
                'options' => [
                    'table_label_id' => $model->id,
                ],
            ]);
        }
    }


    /**
     * Get column_type's option form
     *
     * @param Request $request
     * @return array
     */
    // @phpstan-ignore-next-line
    public function columnTypeHtml(Request $request)
    {
        $val = $request->get('val');
        $form_type = $request->get('form_type');
        $form_uniqueName = $request->get('form_uniqueName');
        $id = $request->route('id');

        // "add to the default view" of a new column, offered by the type chosen
        if ($form_type === static::FORM_TYPE_ADD_VIEW) {
            $form = new Form(new CustomColumn());
            $form->setUniqueName($form_uniqueName);
            $form->html('<div class="form_add_custom_view_response">')->plain();
            $this->addCustomViewSwitch($form, isset($id) || !is_string($val) ? null : $val);
            $form->html('</div>')->plain();
            return [
                'body'  => $form->render(),
                'script' => \Admin::purescript()->render(),
            ];
        }

        // "freeword search target" of a new column, offered by the type chosen
        if ($form_type === static::FORM_TYPE_FREEWORD) {
            $form = new Form(new CustomColumn());
            $form->setUniqueName($form_uniqueName)->embeds('options', exmtrans("custom_column.options.header"), function ($form) use ($id, $val) {
                $form->html('<div class="form_freeword_search_response">')->plain();
                $this->addFreewordSearchSwitch($form, isset($id) || !is_string($val) ? null : $val);
                $form->html('</div>')->plain();
            });
            return [
                'body'  => $form->render(),
                'script' => \Admin::purescript()->render(),
            ];
        }

        // get custom item
        $column_item = $this->getCustomItem($request, $id, $val);

        $form = new Form(new CustomColumn());
        $form->setUniqueName($form_uniqueName)->embeds('options', exmtrans("custom_column.options.header"), function ($form) use ($column_item) {
            // Form options area -- start
            $form->html('<div class="form_dynamic_options_response">')->plain();
            if (isset($column_item)) {
                $column_item->setCustomColumnForm($form);
            }
            $form->html('</div>')->plain();
        });

        $body = $form->render();
        $script = \Admin::purescript()->render();
        return [
            'body'  => $body,
            'script' => $script,
        ];
    }


    /**
     * The switch "freeword search target" of the column page.
     *
     * A new column of a type found by words (ColumnType::COLUMN_TYPE_FREEWORD_DEFAULT) is offered
     * the switch on: the search box of the data list and the box that selects a row of this table
     * look only at the columns with the search index and this switch both on, so a column made
     * with the index alone was not found by them. It is the default of the switch, shown to the
     * administrator (once the search index is on) and theirs to turn off; nothing is decided at
     * the save. Without the search index the save keeps it off (CustomColumn, saving).
     *
     * An existing column ($newColumnType null) has no default: it shows and keeps what it has.
     *
     * @param mixed $form the form of the options
     * @param string|null $newColumnType the type chosen for a new column; null: an existing column, or no type yet
     * @return void
     */
    protected function addFreewordSearchSwitch($form, ?string $newColumnType): void
    {
        $field = $form->switchbool('freeword_search', exmtrans("custom_column.options.freeword_search"))
            ->attribute(['data-filter' => json_encode(['parent' => 1, 'key' => 'options_index_enabled', 'value' => '1'])])
            ->help(exmtrans("custom_column.help.freeword_search"));
        if (!is_null($newColumnType) && in_array($newColumnType, ColumnType::COLUMN_TYPE_FREEWORD_DEFAULT(), true)) {
            $field->default('1');
        }
    }

    /**
     * The switch "add to the default view" of a new column. Offered on only when the list of the
     * table still has the columns Exment gave it and shows few of them, and the type fits a list
     * (not long text, editor, file or image: CustomView::addsNewColumnByDefault()).
     *
     * @param mixed $form
     * @param string|null $newColumnType the type chosen; null: no type yet
     * @return void
     */
    protected function addCustomViewSwitch($form, ?string $newColumnType): void
    {
        $form->switchbool('add_custom_view_flg', exmtrans("custom_column.add_custom_view_flg"))->help(exmtrans("custom_column.help.add_custom_view_flg"))
            ->default(CustomView::addsNewColumnByDefault($this->custom_table, $newColumnType) ? "1" : "0");
    }

    /**
     * The column type of the new column the request is about, when the page is shown again with
     * what was typed (an error of the form): the type sent before. Null on a first visit.
     *
     * @return string|null
     */
    protected function newColumnTypeOfRequest(): ?string
    {
        $type = old('column_type');
        return is_string($type) && $type !== '' ? $type : null;
    }

    // @phpstan-ignore-next-line
    protected function getCustomItem(Request $request, $id, $column_type)
    {
        return CustomItem::getItem(new CustomColumn([
            'custom_table_id' => $this->custom_table->id,
            'id' => $id,
            'column_type' => $column_type,
        ]));
    }

    /**
     * The rows update() and destroy() check to be of this table.
     *
     * @return array<mixed>
     */
    protected function resourceRowRule(): ?array
    {
        return [\Exceedone\Exment\Model\CustomColumn::class, \Exceedone\Exment\Enums\Permission::CUSTOM_TABLE];
    }
}
