<?php

namespace Exceedone\Exment\DataItems\Form;

use Exceedone\Exment\Model\CustomFormColumn;
use Symfony\Component\HttpFoundation\Response;
use ExmentAdminCore\Admin\Facades\Admin;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Form\Field;
use ExmentAdminCore\Admin\Form\Field\Hidden;
use Exceedone\Exment\Form\Tools;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\Linkage;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Services\UserTimezone;
use Exceedone\Exment\Enums\ValidateCalledType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\PluginEventTrigger;
use Exceedone\Exment\Enums\ShowPositionType;
use Exceedone\Exment\Enums\DataSubmitRedirectEx;
use Exceedone\Exment\Services\InputCut;
use Exceedone\Exment\Services\PartialCrudService;
use Exceedone\Exment\Services\Calc\CalcService;
use Exceedone\Exment\Services\Calc\CalcEvaluator;
use Exceedone\Exment\ColumnItems\CustomColumns\File as FileItem;
use Exceedone\Exment\ColumnItems\ItemInterface;

class DefaultForm extends FormBase
{
    /**
     * The hidden inputs of a new-record form that starts from another record: a copy
     * (create?copy_id=) or "copy from" (#1828). Its read-only columns keep those values.
     */
    public const READ_ONLY_START_KEYS = ['readonly_copy_id', 'readonly_copy_from', 'readonly_copy_from_id'];

    // @phpstan-ignore-next-line
    public function __construct($custom_table, $custom_form)
    {
        $this->custom_table = $custom_table;
        $this->custom_form = $custom_form;
    }


    /**
     * Make a form builder.
     * @param $id if edit mode, set model id
     * @return Form
     */
    public function form()
    {
        $request = request();

        $classname = getModelName($this->custom_table);
        $form = new Form(new $classname());

        $form->setHorizontal(boolval($this->custom_form->getOption('form_label_type') ?? true));

        // the first and the last field: a form that arrives without the last one was cut (max_input_vars)
        $form->html(InputCut::beginHtml())->plain();
        $form->builder()->addHiddenField((new Hidden(InputCut::END))->value('1'));

        $system_values_pos = $this->custom_table->getSystemValuesPosition();

        if (isset($this->id) && $system_values_pos == ShowPositionType::TOP) {
            $form->systemValues()->setWidth(12, 0);
        }

        //TODO: escape laravel-admin bug.
        //https://github.com/z-song/laravel-admin/issues/1998
        $form->hidden('laravel_admin_escape');

        // for lock data
        $form->hidden('updated_at');
        // the version this page opened (ISS02991): a save stops when another one came since
        if (isset($this->id) && isset($this->custom_value) && $this->custom_value->exists && \Exceedone\Exment\Services\EditConflict::enabled()) {
            // from the database, not from a record kept in memory (a cache of the request may hold
            // the values before a save made in the same process)
            $opened = $this->custom_table->getValueModel()->query()->find($this->id);
            $opened = $opened instanceof \Exceedone\Exment\Model\CustomValue ? $opened : $this->custom_value;
            // only the child tables this form shows: a row added to another child table does not stop the save
            $childTableIds = \Exceedone\Exment\Services\EditConflict::formChildTableIds($this->custom_form);
            $form->hidden(\Exceedone\Exment\Services\EditConflict::FIELD)->default(\Exceedone\Exment\Services\EditConflict::versionOf($opened, true, $childTableIds));
            $form->hidden(\Exceedone\Exment\Services\EditConflict::CHILDREN_FIELD)->default(\Exceedone\Exment\Services\EditConflict::childrenFieldValue($childTableIds));
            // a save that was stopped: who changed what, and "overwrite anyway"
            $told = \Exceedone\Exment\Services\EditConflict::toldFor($this->custom_table->table_name, $this->id);
            if (isset($told)) {
                $form->html(\Exceedone\Exment\Services\EditConflict::boxHtml($told, admin_urls('data', $this->custom_table->table_name, $this->id)));
            }
        }

        // an application adds its own to the form (ScreenExtensions data_form.form)
        \Exceedone\Exment\Services\ScreenExtensions::call('data_form.form', $form, $this->custom_table, $this->id);

        // get select_parent
        $select_parent = $request->has('select_parent') ? intval($request->get('select_parent')) : null;
        // set one:many select
        $this->setParentSelect($request, $form, $select_parent);

        $calc_formula_array = [];
        $changedata_array = [];
        $relatedlinkage_array = [];
        $force_caculate_column = [];
        $this->setCustomFormEvents($calc_formula_array, $changedata_array, $relatedlinkage_array, $force_caculate_column);

        $custom_form_blocks = $this->custom_form->custom_form_blocks->sortBy(function ($item, $key) {
            return $item->getOption('form_block_order')?? -1;
        });
        // loop for custom form blocks
        foreach ($custom_form_blocks as $custom_form_block) {
            // if available is false, continue
            if (!$custom_form_block->available) {
                continue;
            }
            // when default block, set as normal form columns.
            if ($custom_form_block->form_block_type == FormBlockType::DEFAULT) {
                $form->embeds('value', exmtrans("common.input"), $this->getCustomFormColumns($form, $custom_form_block, $this->custom_value))
                    ->disableHeader()
                    ->gridEmbeds();
            }
            // one_to_many or manytomany
            else {
                list($relation, $relation_name, $block_label) = $custom_form_block->getRelationInfo($this->custom_table);
                $target_table = $custom_form_block->target_table_cache;
                // if user doesn't have edit permission, hide child block
                if ($target_table->enableEdit() !== true) {
                    continue;
                }
                // 1:n
                if ($custom_form_block->form_block_type == FormBlockType::ONE_TO_MANY) {
                    // get form columns count
                    $form_block_options = array_get($custom_form_block, 'options', []);
                    // if form_block_options.hasmany_type is 1, hasmanytable
                    if (boolval(array_get($form_block_options, 'hasmany_type'))) {
                        $lazyLoadUrl = isset($this->id) && is_null(old($relation_name)) && boolval(array_get($form_block_options, 'lazy_load_enabled'))
                            ? admin_urls_query('data', $this->custom_table->table_name, $this->id, 'lazy-relation', $custom_form_block->id, ['formid' => $this->custom_form->suuid])
                            : null;
                        $this->addHasManyTable($form, $custom_form_block, $relation_name, $block_label, $lazyLoadUrl);
                    }
                    // default,hasmany
                    else {
                        $hasmany = $form->hasMany(
                            $relation_name,
                            $block_label,
                            function ($form, $model = null) use ($custom_form_block, $relation, $relation_name) {
                                $columns = $this->getCustomFormColumns($form, $custom_form_block, $model, $relation);
                                $form->nestedEmbeds('value', $form->getKey(), $this->custom_form->form_view_name, function ($form) use ($columns, $custom_form_block) {
                                    $columns($form);
                                    $this->addSortColumnField($form, $custom_form_block);
                                })
                                    ->disableHeader()
                                    ->setRelationName($relation_name)
                                    ->gridEmbeds();
                            }
                        )->rowCopy();
                        $this->setRowOrder($hasmany, $custom_form_block);
                        $this->setMaxRows($hasmany, $custom_form_block);
                    }
                }
                // n:n
                else {
                    // get select classname
                    $isListbox = $target_table->isGetOptions();
                    if ($isListbox) {
                        $class = Field\Listbox::class;
                    } else {
                        $class = Field\MultipleSelect::class;
                    }

                    $field = new $class(
                        CustomRelation::getRelationNameByTables($this->custom_table, $target_table),
                        [$target_table->table_view_name]
                    );
                    $custom_table = $this->custom_table;
                    $field->options(function ($select) use ($custom_table, $target_table, $isListbox) {
                        return $target_table->getSelectOptions(
                            [
                                'selected_value' => $select,
                                'display_table' => $custom_table,
                                'notAjax' => $isListbox,
                            ]
                        );
                    });
                    if (!$isListbox) {
                        $field->ajax($target_table->getOptionAjaxUrl());
                    } else {
                        $field->settings(['nonSelectedListLabel' => exmtrans('common.bootstrap_duallistbox_container.nonSelectedListLabel'), 'selectedListLabel' => exmtrans('common.bootstrap_duallistbox_container.selectedListLabel')]);
                        $field->help(exmtrans('common.bootstrap_duallistbox_container.help'));
                    }
                    $form->pushField($field);
                }
            }
        }

        PartialCrudService::setAdminFormOptions($this->custom_table, $form, $this->id);

        if (isset($this->id) && $system_values_pos == ShowPositionType::BOTTOM) {
            $form->systemValues()->setWidth(12, 0);
        }

        // add calc_formula_array and changedata_array info

        if (count($calc_formula_array) > 0) {
            $json = json_encode($calc_formula_array);
            $columns = json_encode($force_caculate_column);
            $not_ended = json_encode(strval(exmtrans('error.calc_not_ended')), JSON_HEX_TAG | JSON_HEX_AMP);
            $no_answer = json_encode(strval(exmtrans('error.calc_no_answer')), JSON_HEX_TAG | JSON_HEX_AMP);
            $script = <<<EOT
            var json = $json;
            var columns = $columns;
            Exment.CalcEvent.setCalcEvent(json, columns, $not_ended, $no_answer);
EOT;
            Admin::script($script);
        }
        if (count($changedata_array) > 0) {
            $json = json_encode($changedata_array);
            $script = <<<EOT
            var json = $json;
            Exment.CommonEvent.setChangedataEvent(json);
EOT;
            Admin::script($script);
        }
        if (count($relatedlinkage_array) > 0) {
            $json = json_encode($relatedlinkage_array);
            $script = <<<EOT
            var json = $json;
            Exment.CommonEvent.setRelatedLinkageEvent(json);
EOT;
            Admin::script($script);
        }

        // the conditions items are shown on (Studio, ScreenCondition)
        $this->setVisibleIfScript();

        // ignore select_parent
        $form->ignore('select_parent');
        // what a new record starts from (a copy): read by keepReadOnlyValues, not saved
        $form->ignore(static::READ_ONLY_START_KEYS);

        // add form saving and saved event
        $this->manageFormSaving($form);
        $this->manageFormSaved($form, $select_parent);

        $form->disableReset();

        $custom_table = $this->custom_table;
        $custom_form = $this->custom_form;

        $this->manageFormToolButton($form, $custom_table, $custom_form);
        return $form;
    }

    /**
     * Add a table-style one-to-many relation field.
     *
     * @param Form $form
     * @param CustomFormBlock $customFormBlock
     * @param string $relationName
     * @param string $blockLabel
     * @param string|null $lazyLoadUrl
     * @return \Exceedone\Exment\Form\Field\HasManyTable
     */
    protected function addHasManyTable($form, $customFormBlock, $relationName, $blockLabel, $lazyLoadUrl = null)
    {
        $customFormColumns = $customFormBlock->custom_form_columns;
        $hasmany = $form->hasManyTable(
            $relationName,
            $blockLabel,
            function ($form) use ($customFormColumns, $relationName, $customFormBlock) {
                $form->nestedEmbeds('value', $form->getKey(), $this->custom_form->form_view_name, function (Form\EmbeddedForm $form) use ($customFormColumns, $relationName, $customFormBlock) {
                    $this->setCustomFormColumns($form, $customFormColumns, $relationName);
                    $this->addSortColumnField($form, $customFormBlock);
                })->setRelationName($relationName);
            }
        )->setTableWidth(12, 0)->rowCopy();
        $this->setRowOrder($hasmany, $customFormBlock);
        $this->setMaxRows($hasmany, $customFormBlock);

        // the lines typed like a spreadsheet (the option of the child table; grid-input.js)
        $targetTable = $customFormBlock->target_table_cache;
        if (isset($targetTable) && boolval($targetTable->getOption('grid_input'))) {
            $hasmany->attribute('data-grid-input', '1')
                ->description(exmtrans('custom_table.grid_input_hint'));
        }

        if (isset($lazyLoadUrl)) {
            $hasmany->lazyLoad($lazyLoadUrl);
        }

        return $hasmany;
    }

    /**
     * The rows of a 1:n block in the order of its sort column (#1595): the up
     * and down buttons, and 1, 2, 3... written into the column on saving.
     *
     * @param \Exceedone\Exment\Form\Field\HasMany|\Exceedone\Exment\Form\Field\HasManyTable $hasmany
     * @param CustomFormBlock $customFormBlock
     * @return void
     */
    protected function setRowOrder($hasmany, $customFormBlock): void
    {
        $sortColumn = $customFormBlock->getSortColumn();
        if (!isset($sortColumn)) {
            return;
        }
        $hasmany->rowUpDown('value.' . $sortColumn->column_name, 1, true);
    }

    /**
     * One row at most in the block of a relation of one child per parent (ISS02875).
     *
     * @param \Exceedone\Exment\Form\Field\HasMany|\Exceedone\Exment\Form\Field\HasManyTable $hasmany
     * @param CustomFormBlock $customFormBlock
     */
    protected function setMaxRows($hasmany, $customFormBlock): void
    {
        list($relation) = $customFormBlock->getRelationInfo($this->custom_table);
        if (\Exceedone\Exment\Services\Relation\OneChild::enabled($relation)) {
            $hasmany->maxRows(1);
        }
    }

    /**
     * The sort column of a 1:n block as a hidden input of each row, when the
     * block does not show it: what saving writes into it has to be part of
     * the row, or it is dropped with every other value the row does not hold.
     *
     * @param \ExmentAdminCore\Admin\Form\EmbeddedForm $form
     * @param CustomFormBlock $customFormBlock
     * @return void
     */
    protected function addSortColumnField($form, $customFormBlock): void
    {
        $sortColumn = $customFormBlock->getSortColumn();
        if (!isset($sortColumn)) {
            return;
        }
        foreach ($customFormBlock->custom_form_columns as $formColumn) {
            if ($formColumn->form_column_type == FormColumnType::COLUMN
                && strval($formColumn->form_column_target_id) === strval($sortColumn->id)) {
                return;
            }
        }
        $form->hidden($sortColumn->column_name);
    }

    /**
     * Render a single configured relation block for the lazy-load endpoint.
     *
     * @param int|string $blockId
     * @return array<string, mixed>
     */
    public function renderLazyRelationBlock($blockId)
    {
        $customFormBlock = $this->custom_form->custom_form_blocks->firstWhere('id', $blockId);
        if (!isset($customFormBlock) || !$customFormBlock->available || $customFormBlock->form_block_type != FormBlockType::ONE_TO_MANY) {
            abort(404);
        }

        $formBlockOptions = array_get($customFormBlock, 'options', []);
        if (!boolval(array_get($formBlockOptions, 'hasmany_type')) || !boolval(array_get($formBlockOptions, 'lazy_load_enabled'))) {
            abort(404);
        }

        list($relation, $relationName, $blockLabel) = $customFormBlock->getRelationInfo($this->custom_table);
        $targetTable = $customFormBlock->target_table_cache;
        if ($targetTable->enableEdit() !== true) {
            abort(403);
        }

        $classname = getModelName($this->custom_table);
        $form = new Form(new $classname());
        $form->setHorizontal(boolval($this->custom_form->getOption('form_label_type') ?? true));

        $scriptCount = count(\ExmentAdminCore\Admin\Admin::$script);
        $hasmany = $this->addHasManyTable($form, $customFormBlock, $relationName, $blockLabel);
        $form->edit($this->id);

        return [
            'html' => (string) $hasmany->render(),
            'scripts' => array_values(array_slice(\ExmentAdminCore\Admin\Admin::$script, $scriptCount)),
        ];
    }

    /**
     * Hide an item of the default block while the condition it is shown on does
     * not hold (Studio: "show the memo when the status is paused"). The value of
     * a hidden item is kept as it is.
     */
    protected function setVisibleIfScript(): void
    {
        $rules = [];
        foreach ($this->custom_form->custom_form_blocks as $custom_form_block) {
            if (intval($custom_form_block->form_block_type) !== FormBlockType::DEFAULT) {
                continue;
            }
            $rules = array_merge($rules, \Exceedone\Exment\Services\Studio\ScreenCondition::rulesOf($custom_form_block));
        }
        if (count($rules) === 0) {
            return;
        }
        $json = json_encode($rules, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
        $script = <<<EOT
(function (rules) {
    function inputs(name) {
        return $('[name="value[' + name + ']"], [name="value[' + name + '][]"]');
    }
    function valuesOf(name) {
        var values = [];
        inputs(name).each(function () {
            if ((this.type === 'checkbox' || this.type === 'radio') && !this.checked) { return; }
            var v = $(this).val();
            (Array.isArray(v) ? v : [v]).forEach(function (x) { if (x !== null && x !== undefined && String(x) !== '') { values.push(String(x)); } });
        });
        return values;
    }
    function holds(c) {
        var values = valuesOf(c.column);
        switch (c.operator) {
            case 'eq': return values.indexOf(String(c.value)) !== -1;
            case 'ne': return values.indexOf(String(c.value)) === -1;
            case 'empty': return values.length === 0;
            case 'not_empty': return values.length > 0;
        }
        return true;
    }
    function apply() {
        rules.forEach(function (rule) {
            var show = rule.all.every(holds);
            inputs(rule.name).first().closest('.form-group').toggle(show);
        });
    }
    $(document).off('change.exmVisibleIf input.exmVisibleIf switchChange.bootstrapSwitch.exmVisibleIf')
        .on('change.exmVisibleIf input.exmVisibleIf switchChange.bootstrapSwitch.exmVisibleIf', ':input', apply);
    apply();
})($json);
EOT;
        Admin::script($script);
    }

    /**
     * set custom form columns
     */
    // @phpstan-ignore-next-line
    protected function setCustomFormColumns($form, $custom_form_columns, ?string $relation_name = null)
    {
        // $target_id = $this->id;
        if (method_exists($form, 'getDataKey')) {
            // @phpstan-ignore-next-line
            $data_key = $form->getDataKey();
            if (is_numeric($data_key)) {
                $target_id = $data_key;
            }
        }
        $stored_row = $this->getStoredRow($relation_name, $target_id ?? null);
        foreach ($custom_form_columns as $form_column) {
            if (!\Exceedone\Exment\Services\ScreenExtensions::allows('data_form.column', $form_column, $this->custom_table)) {
                continue;
            }
            // exclusion header and html
            if ($form_column->form_column_type == FormColumnType::OTHER) {
                continue;
            }

            $item = $form_column->column_item;
            if (isset($target_id)) {
                $item->id($target_id);
            }
            if ($item instanceof FileItem && !is_nullorempty(old())) {
                // also for a row without one: the item is the same for every row
                $item->setCustomValue($stored_row);
            }

            $this->setColumnItemOption($item, $custom_form_columns);

            $field = $item->getAdminField($form_column);
            // the width of the column in the table of the lines (the form setting "table_width"; grid-input.js)
            $width = array_get($form_column->options, 'table_width');
            if (in_array($width, static::TABLE_WIDTHS, true) && is_object($field) && method_exists($field, 'attribute')) {
                $field->attribute('data-table-width', $width);
            }
            $form->pushField($field);
        }
    }

    /**
     * The row of a child table as it is saved, when the form is shown again after a refused save: what was typed (old())
     * has no files, so the file columns show the ones of this row. Only a row of the record that is edited, else null.
     *
     * @param string|null $relation_name
     * @param mixed $id
     * @return CustomValue|null
     */
    protected function getStoredRow(?string $relation_name, $id): ?CustomValue
    {
        if (is_null($relation_name) || !is_numeric($id) || !($this->custom_value instanceof CustomValue) || is_null(old($relation_name))) {
            return null;
        }
        return $this->custom_value->{$relation_name}->firstWhere('id', intval($id));
    }

    /** The widths a column of the table of the lines may have (besides "auto"). */
    public const TABLE_WIDTHS = ['narrow', 'normal', 'wide'];

    /**
     * set custom form columns
     *
     * @param Form $form
     * @param CustomFormBlock $custom_form_block
     * @param CustomValue|number|null $target_custom_value
     * @param CustomRelation|null $relation
     * @return \Closure
     */
    protected function getCustomFormColumns($form, $custom_form_block, $target_custom_value = null, ?CustomRelation $relation = null)
    {
        if (is_numeric($target_custom_value)) {
            $target_custom_value = $this->custom_table->getValueModel($target_custom_value);
        }

        return function ($form) use ($custom_form_block, $target_custom_value, $relation) {
            $custom_form_columns = $custom_form_block->custom_form_columns;
            $stored_row = $this->getStoredRow(isset($relation) ? $relation->getRelationName() : null, $target_custom_value?->getKey());
            // setting fields.
            foreach ($custom_form_columns as $form_column) {
                if (!\Exceedone\Exment\Services\ScreenExtensions::allows('data_form.column', $form_column, $this->custom_table)) {
                    continue;
                }
                if (!isset($target_custom_value) && $form_column->form_column_type == FormColumnType::SYSTEM) {
                    continue;
                }

                $column_item = $form_column->column_item;
                if (is_null($column_item)) {
                    continue;
                }
                $this->setColumnItemOption($column_item, $custom_form_columns);

                $field = $column_item
                    ->setCustomValue($column_item instanceof FileItem ? ($stored_row ?? $target_custom_value) : $target_custom_value)
                    ->getAdminField($form_column);

                // set $closures using $form_column->column_no
                if (!isset($field)) {
                    continue;
                }

                $field->setWidth(8, 2);

                // the options of the column, for the scripts of the field
                if (method_exists($field, 'setCustomOptions')) {
                    // @phpstan-ignore-next-line
                    $field->setCustomOptions($form_column->custom_column->options ?? []);
                }
                // push field to form
                $form->pushFieldAndOption($field, [
                    'row' => $form_column->row_no,
                    'column' => $form_column->column_no,
                    'width' => $form_column->width ?? 4,
                ]);
            }
            $this->appendEmbedFields($form, $custom_form_block);
        };
    }

    /**
     * Fields a form adds to a block, after its columns (not shown: internal fields). The fields of
     * the block are the only values of it that are kept (EmbeddedForm::prepare).
     *
     * @param mixed $form the form of the block
     * @param mixed $custom_form_block
     */
    protected function appendEmbedFields($form, $custom_form_block): void
    {
    }

    /**
     * set custom form columns
     */
    // @phpstan-ignore-next-line
    protected function setCustomFormEvents(&$calc_formula_array, &$changedata_array, &$relatedlinkage_array, &$force_caculate_column)
    {
        foreach ($this->custom_form->custom_form_blocks as $custom_form_block) {
            // set calc rule for javascript
            $relation = $custom_form_block->getRelationInfo($this->custom_table)[0];
            $calc_formula_key = $relation ? $relation->getRelationName() : '';
            $force_caculate_column_key = $relation ? $relation->getRelationName() : 'default';
            $force_caculate_column[$force_caculate_column_key] = [];
            $calc_formula_array[$calc_formula_key] = CalcService::getCalcFormArray($this->custom_table, $custom_form_block);
            /** @var CustomFormColumn $form_column */
            foreach ($custom_form_block->custom_form_columns as $form_column) {
                if ($form_column->form_column_type != FormColumnType::COLUMN) {
                    continue;
                }
                if (!isset($form_column->custom_column)) {
                    continue;
                }
                /** @var CustomColumn $column */
                $column = $form_column->custom_column;
                if(array_get($column->options, 'force_caculate')) {
                    $force_caculate_column[$force_caculate_column_key][]  = $column->column_name;
                }
                $form_column_options = $form_column->options;
                $options = $column->options;

                // data changedata
                // if set form_column_options changedata_target_column_id, and changedata_column_id
                if (array_key_value_exists('changedata_target_column_id', $form_column_options) && array_key_value_exists('changedata_column_id', $form_column_options)) {
                    ///// set changedata info
                    $this->setChangeDataArray($column, $custom_form_block, $form_column_options, $options, $changedata_array);
                }

                // set relatedlinkage_array
                // if set form_column_options relation_filter_target_column_id
                if (array_key_value_exists('relation_filter_target_column_id', $form_column_options)) {
                    $this->setRelatedLinkageArray($custom_form_block, $form_column, $relatedlinkage_array);
                }
            }
        }
    }


    /**
     * The columns this form shows as read-only: their values are the record's (an edit) or the
     * default (a new record), not the ones sent. A column filled by the data linkage of another
     * column (changedata) is left as sent, as its value comes from the page. A column with a calc
     * formula is worked out here when the page does so (readOnlyCalcValues).
     *
     * @param Form $form
     * @param array<mixed> $input
     * @return array<mixed>
     */
    protected function keepReadOnlyValues($form, array $input): array
    {
        if (!isset($this->custom_form)) {
            return $input;
        }
        $model = $form->model();
        $calc_columns = [];
        /** @var array<int, string> $totals_by_page the totals of rows saved as sent (readOnlyTotals) */
        $totals_by_page = [];
        /** @var array<string, mixed>|false|null $start the values a new record starts from (readOnlyStartValues) */
        $start = null;
        foreach ($this->custom_form->custom_form_blocks as $custom_form_block) {
            if (intval($custom_form_block->form_block_type) !== FormBlockType::DEFAULT) {
                continue;
            }
            foreach ($custom_form_block->custom_form_columns as $form_column) {
                if ($form_column->form_column_type != FormColumnType::COLUMN) {
                    continue;
                }
                $options = $form_column->options ?? [];
                $readOnly = array_boolval($options, 'read_only') || array_get($options, 'field_showing_type') == 'read_only';
                if (!$readOnly) {
                    continue;
                }
                if (array_key_value_exists('changedata_target_column_id', $options) && array_key_value_exists('changedata_column_id', $options)) {
                    continue;
                }
                $column = CustomColumn::getEloquent($form_column->form_column_target_id);
                if (!isset($column)) {
                    continue;
                }
                // a calc column: its value comes from the other columns (below)
                if (CalcEvaluator::hasFormula($column)) {
                    $calc_columns[] = $column;
                    if (CalcEvaluator::readsChildren($column, $this->custom_table) && !CalcService::isWorkedOutByServer($form_column, $custom_form_block)) {
                        $totals_by_page[] = $column->column_name;
                    }
                    continue;
                }
                $name = $column->column_name;
                // a file or an image: nothing sent is used, and the file the record has stays as
                // it is (the input of a file takes an upload, not the path of the stored file)
                if (ColumnType::isAttachment($column->column_type)) {
                    array_forget($input, 'value.' . $name);
                    continue;
                }
                if ($model->exists) {
                    $value = $this->readOnlyRecordValue($column, $model);
                } else {
                    $item = $column->column_item;
                    if (!isset($item)) {
                        continue;
                    }
                    $item->setFormColumnOptions($form_column);
                    // a public form with "use URL values as defaults": the values of the URL,
                    // which the form keeps in the address it sends to (PublicForm::getDefaultQuery),
                    // as the page showed them
                    if ($this->enableDefaultQuery) {
                        $this->setColumnItemOption($item, $custom_form_block->custom_form_columns);
                        $value = $item->getDefaultValueShown($form_column);
                    } else {
                        $value = $item->getDefaultValue();
                    }

                    // a new record that starts from other values: the form showed those
                    if (!isset($start)) {
                        $start = $this->readOnlyStartValues();
                    }
                    if (is_array($start) && $column->column_type !== ColumnType::AUTO_NUMBER) {
                        // a copy: the value of the record it was made from (the default when
                        // that is empty, as the form shows it)
                        $from = array_get($start, $name);
                        if (!is_null($from)) {
                            $value = $column->column_type === ColumnType::DATETIME && !is_array($from) ? UserTimezone::formatToUser($from) : $from;
                        }
                    }
                }
                array_set($input, 'value.' . $name, $value);
            }
        }
        $sent = $input;
        if (count($calc_columns) > 0) {
            $input = $this->readOnlyCalcValues($model, $input, $calc_columns);
        }
        $input = $this->keepReadOnlyChildValues($model, $input);
        return $this->readOnlyTotals($model, $input, $calc_columns, $totals_by_page, $sent);
    }

    /**
     * The rows of this record that a form sends, read with one query.
     *
     * @param \Illuminate\Database\Eloquent\Model $model the record of the form
     * @param array<mixed> $rows the rows as sent
     * @return \Illuminate\Support\Collection<int|string, mixed> id => row
     */
    protected function storedRows($model, string $relation_name, array $rows, string $key_name = 'id')
    {
        $ids = array_filter(array_map(function ($row) use ($key_name) {
            return is_array($row) ? array_get($row, $key_name) : null;
        }, $rows), function ($id) {
            return is_int($id) || (is_string($id) && ctype_digit($id));
        });
        return $model->exists && count($ids) > 0 ? $model->$relation_name()->findMany(array_values($ids))->keyBy($key_name) : collect();
    }

    /**
     * The read-only columns with a formula over the rows of child tables (sum, count), when the values
     * of the rows are known: worked out from all the rows the record has after this save (also rows the
     * user does not see, or the form does not show), when a row was added or removed or a value summed
     * is another one now. Otherwise the stored total stays, as the other read-only calc columns do. A
     * new record (also a copy) always has the total of the rows it gets. The columns that read a total
     * are worked out with it. A total the server does not sum, or that a column only the page works out
     * is calculated from (CalcService::isWorkedOutByServer), is left as sent.
     *
     * @param \Illuminate\Database\Eloquent\Model $model the record of the form
     * @param array<mixed> $input the values with the other read-only columns and the rows worked out
     * @param array<int, CustomColumn> $calc_columns
     * @param array<int, string> $totals_by_page the names of the totals left as sent
     * @param array<mixed> $sent the values as the page sent them
     * @return array<mixed>
     */
    protected function readOnlyTotals($model, array $input, array $calc_columns, array $totals_by_page, array $sent): array
    {
        $tables = [];
        foreach ($calc_columns as $column) {
            if (in_array($column->column_name, $totals_by_page, true)) {
                continue;
            }
            foreach (CalcEvaluator::childrenRead($column, $this->custom_table) as [$child_table]) {
                $tables[$child_table] = $child_table;
            }
        }
        if (count($tables) === 0) {
            return $input;
        }

        $children = [];
        foreach ($tables as $child_table) {
            $children[$child_table] = $this->readOnlyChildRows($model, $input, $child_table);
        }
        // the page's own results again, to tell what it worked out
        foreach ($calc_columns as $column) {
            $key = 'value.' . $column->column_name;
            if (array_has($sent, $key)) {
                array_set($input, $key, array_get($sent, $key));
            } else {
                array_forget($input, $key);
            }
        }
        $calc_columns = array_filter($calc_columns, function (CustomColumn $column) use ($totals_by_page) {
            return !in_array($column->column_name, $totals_by_page, true);
        });
        return $this->readOnlyCalcValues($model, $input, $calc_columns, null, null, null, null, $children);
    }

    /**
     * The values of the rows of a child table (1:n) before and after this save (a new record: none
     * before). When the form does not send rows of the table, both are the same.
     *
     * @param \Illuminate\Database\Eloquent\Model $model the record of the form
     * @param array<mixed> $input
     * @return array{before: array<int, array<string, mixed>>, after: array<int, array<string, mixed>>}
     */
    protected function readOnlyChildRows($model, array $input, string $child_table): array
    {
        $relation_name = CustomRelation::getRelationNameByTables($this->custom_table, $child_table);
        $stored = [];
        if ($model->exists) {
            // every row, not only the ones the user may see: the total is the one of the record
            $rows = getModelName($child_table)::query()->withoutGlobalScopes()->whereNull('deleted_at')
                ->where('parent_type', $this->custom_table->table_name)->where('parent_id', $model->getKey())->orderBy('id')->get();
            foreach ($rows as $row) {
                $stored[intval($row->id)] = is_array($row->value) ? $row->value : [];
            }
        }
        $before = array_values($stored);
        $sent = isset($relation_name) ? array_get($input, $relation_name) : null;
        if (!is_array($sent)) {
            return ['before' => $before, 'after' => $before];
        }

        $after = $stored;
        foreach ($sent as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = array_get($row, 'id');
            $id = is_numeric($id) && array_key_exists(intval($id), $stored) ? intval($id) : null;
            if (array_get($row, Form::REMOVE_FLAG_NAME) == 1) {
                if (isset($id)) {
                    unset($after[$id]);
                }
                continue;
            }
            $value = array_get($row, 'value');
            $value = is_array($value) ? $value : [];
            if (isset($id)) {
                $after[$id] = array_merge($after[$id] ?? [], $value);
            } else {
                $after[] = $value;
            }
        }
        return ['before' => $before, 'after' => array_values($after)];
    }

    /**
     * Whether a formula reads only the rows of child tables, and there are none.
     *
     * @param array<string, array<int, array<string, mixed>>> $rows
     */
    protected function isEmptyTotal(CustomColumn $column, array $rows): bool
    {
        foreach (CalcEvaluator::childrenRead($column, $this->custom_table) as [$child_table]) {
            if (count($rows[$child_table] ?? []) > 0) {
                return false;
            }
        }
        return count(CalcEvaluator::columnsRead($column, $this->custom_table)) === 0 && count(CalcEvaluator::parentColumnsRead($column, $this->custom_table)) === 0;
    }

    /**
     * Whether a formula over the rows of child tables reads other values after this save: another
     * number of rows, or other values in the column it sums.
     *
     * @param array<string, array{before: array<int, array<string, mixed>>, after: array<int, array<string, mixed>>}> $children
     */
    protected function isChildrenTouched(CustomColumn $column, array $children): bool
    {
        foreach (CalcEvaluator::childrenRead($column, $this->custom_table) as [$child_table, $name]) {
            $before = $children[$child_table]['before'] ?? [];
            $after = $children[$child_table]['after'] ?? [];
            if (count($before) !== count($after)) {
                return true;
            }
            if (is_null($name)) {
                continue;
            }
            // the same values in another order are the same
            $values = function (array $rows) use ($name): array {
                $values = [];
                foreach ($rows as $row) {
                    $value = array_get($row, $name);
                    $value = is_scalar($value) ? str_replace(',', '', trim(strval($value))) : '';
                    $values[] = is_numeric($value) ? (string)(0 + $value) : $value;
                }
                sort($values, SORT_STRING);
                return $values;
            };
            if ($values($before) !== $values($after)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The value a record has for a read-only column, as the form shows it.
     *
     * @param CustomColumn $column
     * @param \Illuminate\Database\Eloquent\Model $record
     * @return mixed
     */
    protected function readOnlyRecordValue(CustomColumn $column, $record)
    {
        $value = array_get($record->value, $column->column_name);
        // a date and time: the input is in the time zone of the user and is turned
        // into the one of the site when it is saved, so the record's value is given
        // in the time zone of the user (as the form shows it)
        if ($column->column_type === ColumnType::DATETIME && !$this->isDatetimeSetBySaving($column) && !is_array($value)) {
            $value = UserTimezone::formatToUser($value);
        }
        return $value;
    }

    /**
     * The rows of a child table (1:n) in the form, as on the parent: a column the block shows as
     * read-only keeps the value the row has; in a new row it has the default (on a copy, the
     * value of a row of the record copied, as the form shows it). A column with a calc formula
     * is worked out from the values of the row, and for a file or an image nothing sent is used.
     * A column filled by the data linkage is left as sent. A row sent with an id that is not of
     * a row of this record is a new row.
     *
     * @param \Illuminate\Database\Eloquent\Model $model the record of the form
     * @param array<mixed> $input
     * @return array<mixed>
     */
    protected function keepReadOnlyChildValues($model, array $input): array
    {
        /** @var CustomValue|null $parent_record */
        $parent_record = null;
        foreach ($this->custom_form->custom_form_blocks as $custom_form_block) {
            if (!isMatchString($custom_form_block->form_block_type, FormBlockType::ONE_TO_MANY) || !$custom_form_block->available) {
                continue;
            }
            list($custom_relation, $relation_name) = $custom_form_block->getRelationInfo();
            if (!$custom_relation || !is_string($relation_name) || !method_exists($model, $relation_name)) {
                continue;
            }
            $rows = array_get($input, $relation_name);
            if (!is_array($rows)) {
                continue;
            }
            $child_table = $custom_form_block->target_table_cache;

            $plain = [];
            $calc = [];
            $files = [];
            foreach ($custom_form_block->custom_form_columns as $form_column) {
                if ($form_column->form_column_type != FormColumnType::COLUMN) {
                    continue;
                }
                $options = $form_column->options ?? [];
                if (!array_boolval($options, 'read_only') && array_get($options, 'field_showing_type') != 'read_only') {
                    continue;
                }
                if (array_key_value_exists('changedata_target_column_id', $options) && array_key_value_exists('changedata_column_id', $options)) {
                    continue;
                }
                $column = CustomColumn::getEloquent($form_column->form_column_target_id);
                if (!isset($column)) {
                    continue;
                }
                if (CalcEvaluator::hasFormula($column)) {
                    $calc[] = $column;
                } elseif (ColumnType::isAttachment($column->column_type)) {
                    $files[] = $column;
                } else {
                    $plain[] = [$column, $form_column];
                }
            }

            $stored = $this->storedRows($model, $relation_name, $rows);

            /** @var array<int, CustomValue>|null $copied the rows of the record copied */
            $copied = null;
            foreach ($rows as $key => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = array_get($row, 'id');
                $child = null;
                if (is_int($id) || (is_string($id) && $id !== '')) {
                    // a row of this record only
                    $child = $stored->get(intval($id));
                    if (!isset($child)) {
                        if (array_get($row, Form::REMOVE_FLAG_NAME) == 1) {
                            unset($rows[$key]);
                            continue;
                        }
                        array_forget($row, 'id');
                    }
                }
                if (array_get($row, Form::REMOVE_FLAG_NAME) == 1) {
                    $rows[$key] = $row;
                    continue;
                }

                // a file or an image: the file the row has stays as it is
                foreach ($files as $column) {
                    array_forget($row, 'value.' . $column->column_name);
                }

                foreach ($plain as [$column, $form_column]) {
                    $name = $column->column_name;
                    if (isset($child)) {
                        $value = $this->readOnlyRecordValue($column, $child);
                    } else {
                        if (!isset($copied)) {
                            $copied = $this->readOnlyCopiedRows($model, $relation_name);
                        }
                        $value = $this->readOnlyNewRowValue($column, $form_column, array_get($row, 'value.' . $name), $copied);
                    }
                    array_set($row, 'value.' . $name, $value);
                }

                if (count($calc) > 0 && isset($child_table)) {
                    // a row of a copy has the id of the row it was copied from (a row added on the
                    // page has none)
                    $copied_row = null;
                    if (!isset($child) && is_scalar($id) && strval($id) !== '') {
                        $copied = $copied ?? $this->readOnlyCopiedRows($model, $relation_name);
                        foreach ($copied as $source_row) {
                            $copied_row = strval($source_row->id) === strval($id) ? $source_row : $copied_row;
                        }
                    }
                    if (!isset($parent_record)) {
                        $parent_record = $this->readOnlyParentRecord($model, $input);
                    }
                    $row = $this->readOnlyCalcValues($child ?? $child_table->getValueModel(), $row, $calc, $child_table, $parent_record, $model->exists ? $model : $this->readOnlyCopySource($model), $copied_row);
                }
                $rows[$key] = $row;
            }
            $input[$relation_name] = $rows;
        }
        return $input;
    }

    /**
     * The value of a read-only column in a new row of a child table: its default, or on a copy
     * the value sent when it is the one of a row of the record copied.
     *
     * @param CustomColumn $column
     * @param CustomFormColumn $form_column
     * @param mixed $sent
     * @param array<int, CustomValue> $copied
     * @return mixed
     */
    protected function readOnlyNewRowValue(CustomColumn $column, $form_column, $sent, array $copied)
    {
        if ($column->column_type !== ColumnType::AUTO_NUMBER) {
            foreach ($copied as $copied_row) {
                if ($this->isSameReadOnlyValue($sent, $this->readOnlyRecordValue($column, $copied_row))) {
                    return $sent;
                }
            }
        }
        $item = $column->column_item;
        if (!isset($item)) {
            return null;
        }
        $item->setFormColumnOptions($form_column);
        return $item->getDefaultValue();
    }

    /**
     * The rows of a child table of the record copied (create?copy_id=), for a new record the
     * user may make from it; none otherwise.
     *
     * @param \Illuminate\Database\Eloquent\Model $model the record of the form
     * @param string $relation_name
     * @return array<int, CustomValue>
     */
    protected function readOnlyCopiedRows($model, string $relation_name): array
    {
        $source = $this->readOnlyCopySource($model);
        if (!isset($source) || !method_exists($source, $relation_name)) {
            return [];
        }
        return $source->$relation_name()->get()->all();
    }

    /**
     * The record copied (create?copy_id=), when the form makes a new record from it and the user
     * may see it.
     *
     * @param \Illuminate\Database\Eloquent\Model $model the record of the form
     */
    protected function readOnlyCopySource($model): ?CustomValue
    {
        if ($model->exists || $this->isPublicForm()) {
            return null;
        }
        $copy_id = request()->input('readonly_copy_id');
        if (!is_string($copy_id) && !is_int($copy_id)) {
            return null;
        }
        $source = getModelName($this->custom_table)::find($copy_id);
        return isset($source) && $source->enableAccess() === true ? $source : null;
    }

    /**
     * Whether a value sent is the same as a value of a record (both empty, the same text, or
     * the same items).
     *
     * @param mixed $a
     * @param mixed $b
     */
    protected function isSameReadOnlyValue($a, $b): bool
    {
        if (is_nullorempty($a) || is_nullorempty($b)) {
            return is_nullorempty($a) && is_nullorempty($b);
        }
        if (is_array($a) || is_array($b)) {
            if (!is_array($a) || !is_array($b)) {
                return false;
            }
            $a = array_map('strval', array_filter(array_values($a), 'is_scalar'));
            $b = array_map('strval', array_filter(array_values($b), 'is_scalar'));
            sort($a);
            sort($b);
            return $a === $b;
        }
        if (!is_scalar($a) || !is_scalar($b)) {
            return false;
        }
        return strval($a) === strval($b);
    }

    /**
     * The values of the record of the form as it is saved, for a formula of a child row that
     * reads the parent (${parent:...}).
     *
     * @param \Illuminate\Database\Eloquent\Model $model the record of the form
     * @param array<mixed> $input
     */
    protected function readOnlyParentRecord($model, array $input): CustomValue
    {
        $record = $this->custom_table->getValueModel();
        $record->setRawAttributes($model->getAttributes(), true);
        $record->exists = $model->exists;
        $sent = array_get($input, 'value');
        if (is_array($sent)) {
            $record->setValue(array_filter($sent, function ($value) {
                return !is_array($value);
            }));
        }
        return $record;
    }

    /**
     * The read-only columns with a calc formula: the page works them out and shows the result,
     * so they are worked out here again from the values sent (the record's values for the
     * columns not sent), not taken as sent; an empty value counts as 0 when the column has
     * "force_caculate", as on the page.
     *
     * The page works a column out when a value it reads is changed, not when it is opened. So a
     * column that has a value keeps it as long as nothing its formula reads in this record is
     * changed (isCalcTouched): a price changed in another table does not change the records
     * saved before. In a child row this is so for each row, and a value of the parent changed in
     * the same save counts as changed too. Otherwise:
     * - a formula the page leaves empty (a value it reads is empty, a division by zero) is empty
     *   when the page sent it empty (it worked it out), and keeps the record's value when the
     *   page sent something else (it did not work it out);
     * - a formula with something the server does not read (%, a function such as round(),
     *   which math.js on the page reads) takes the number the page sent;
     * - a formula with the rows of a child table (sum, count) is left as sent here, until the rows are
     *   known ($children, readOnlyTotals).
     *
     * @param \Illuminate\Database\Eloquent\Model $model the record of the form (or the row of a child table)
     * @param array<mixed> $input
     * @param array<int, CustomColumn> $calc_columns
     * @param CustomTable|null $table the table of the record, when it is not the one of the form (a child row)
     * @param CustomValue|null $parent the values of the parent, for a child row
     * @param \Illuminate\Database\Eloquent\Model|null $parent_before the parent before this save, for a child row
     *   (a copy: the record copied)
     * @param CustomValue|null $copied the row a new child row was copied from
     * @param array<string, array{before: array<int, array<string, mixed>>, after: array<int, array<string, mixed>>}> $children the rows of the child tables (readOnlyChildRows)
     * @return array<mixed>
     */
    protected function readOnlyCalcValues($model, array $input, array $calc_columns, ?CustomTable $table = null, ?CustomValue $parent = null, $parent_before = null, ?CustomValue $copied = null, array $children = []): array
    {
        $table = $table ?? $this->custom_table;
        $record = $table->getValueModel();
        $record->setRawAttributes($model->getAttributes(), true);
        $record->exists = $model->exists;
        foreach (['parent_id', 'parent_type'] as $key) {
            if (array_key_exists($key, $input) && !is_array($input[$key])) {
                $record->{$key} = $input[$key];
            }
        }
        $sent = array_get($input, 'value');
        if (is_array($sent)) {
            $record->setValue(array_filter($sent, function ($value) {
                return !is_array($value);
            }));
        }

        // the values the page showed when it was opened: the record's, or for a copy the ones of
        // the record (or the row) copied. Another new record has none
        if ($model->exists) {
            $start = $model->value;
        } else {
            $start = isset($parent) ? ($copied->value ?? []) : $this->readOnlyStartValues();
        }
        $start = is_array($start) ? $start : [];

        $columns = [];
        $kept = [];
        $sent_values = [];
        // the columns whose rows are other ones after this save
        $children_changed = [];
        $rows = array_map(function ($child) {
            return $child['after'];
        }, $children);
        foreach ($calc_columns as $column) {
            $reads_children = CalcEvaluator::readsChildren($column, $table);
            if ($reads_children && count($children) === 0) {
                continue;
            }
            $name = $column->column_name;
            // a total of no rows that is empty on the page stays empty, not 0
            if ($reads_children && is_nullorempty(array_get($start, $name)) && is_nullorempty(array_get($input, 'value.' . $name)) && $this->isEmptyTotal($column, $rows)) {
                continue;
            }
            $columns[] = $column;
            if ($reads_children && (!$model->exists || $this->isChildrenTouched($column, $children))) {
                $children_changed[] = $name;
            }
            // a column not sent (or not a value) counts as one the page did not work out
            $sent_value = array_has($input, 'value.' . $name) ? array_get($input, 'value.' . $name) : $this;
            $sent_values[$name] = is_array($sent_value) ? $this : $sent_value;
            // the record's value until it is worked out
            $kept[$name] = array_get($start, $name);
            $record->setValue($name, $kept[$name]);
            array_set($input, 'value.' . $name, $kept[$name]);
        }
        // the values of the parent changed in the same save, for a child row
        $parent_changed = [];
        if (isset($parent, $parent_before)) {
            foreach (is_array($parent->value) ? $parent->value : [] as $name => $value) {
                if (!$this->isSameCalcValue($value, array_get($parent_before->value, $name))) {
                    $parent_changed[] = $name;
                }
            }
        }
        // a formula may read the result of another one: again until nothing changes
        for ($pass = 0; $pass <= count($columns); $pass++) {
            $changed = false;
            foreach ($columns as $column) {
                $name = $column->column_name;
                [$state, $result] = CalcEvaluator::outcome($column, $record, $parent, $rows);
                if ($state === CalcEvaluator::EMPTY) {
                    // the page leaves it empty when it works it out
                    $result = !is_object($sent_values[$name]) && is_nullorempty($sent_values[$name]) ? null : $kept[$name];
                } elseif ($state === CalcEvaluator::UNSUPPORTED) {
                    // worked out by the page only: the number it sent
                    $result = $this->sentCalcNumber($sent_values[$name], $kept[$name]);
                }
                $now = array_get($input, 'value.' . $name);
                $other_touched = in_array($name, $children_changed, true) || count(array_intersect(CalcEvaluator::parentColumnsRead($column, $table), $parent_changed)) > 0;
                if ($this->isSameCalcValue($now, $result) || (!$other_touched && !$this->isCalcTouched($column, $record, $model, $input, $start, $sent_values[$name]))) {
                    continue;
                }
                $record->setValue($name, $result);
                array_set($input, 'value.' . $name, $result);
                $changed = true;
            }
            if (!$changed) {
                break;
            }
        }
        return $input;
    }

    /**
     * Whether a read-only calc column is worked out in this save: it is empty, the page worked it
     * out (it sent another value than the one it showed first), or a value its formula reads in
     * this record is another one now (also the choice of the record it reads in another table,
     * the parent, and the result of another formula).
     *
     * @param CustomValue $record the record as it is saved
     * @param \Illuminate\Database\Eloquent\Model $model the record before this save
     * @param array<mixed> $input
     * @param array<string, mixed> $start the values the page showed when it was opened
     * @param mixed $sent the value sent for the column (an object: none)
     */
    protected function isCalcTouched(CustomColumn $column, CustomValue $record, $model, array $input, array $start, $sent): bool
    {
        $value = array_get($start, $column->column_name);
        if (is_nullorempty($value)) {
            return true;
        }
        if (!is_object($sent) && !$this->isSameCalcValue($sent, $value, $column)) {
            return true;
        }
        foreach (CalcEvaluator::columnsRead($column, $record->custom_table) as $name) {
            if (array_has($input, 'value.' . $name) && !$this->isSameCalcValue(array_get($input, 'value.' . $name), array_get($start, $name))) {
                return true;
            }
        }
        if ($model->exists && count(CalcEvaluator::parentColumnsRead($column, $record->custom_table)) > 0) {
            foreach (['parent_id', 'parent_type'] as $key) {
                if (array_key_exists($key, $input) && !$this->isSameCalcValue($input[$key], $model->getAttribute($key))) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The values a new record starts from, for its read-only columns:
     * - the values of the record copied (create?copy_id=) or of the record a "copy from" setting
     *   copies (#1828), when the form that was sent says so (READ_ONLY_START_KEYS) and the user
     *   may see that record;
     * - false: none (the defaults).
     *
     * @return array<string, mixed>|false
     */
    protected function readOnlyStartValues()
    {
        if ($this->isPublicForm()) {
            return false;
        }
        $request = request();

        $copy_id = $request->input('readonly_copy_id');
        if (is_string($copy_id) || is_int($copy_id)) {
            $source = getModelName($this->custom_table)::find($copy_id);
            if (!isset($source) || $source->enableAccess() !== true) {
                return false;
            }
            return is_array($source->value) ? $source->value : [];
        }

        $uuid = $request->input('readonly_copy_from');
        $from_id = $request->input('readonly_copy_from_id');
        if (is_string($uuid) && (is_string($from_id) || is_int($from_id))) {
            /** @var \Exceedone\Exment\Model\CustomCopy|null $copy */
            $copy = \Exceedone\Exment\Model\CustomCopy::getCreateSources($this->custom_table)->first(function ($copy) use ($uuid) {
                return $copy->suuid === $uuid;
            });
            if (!isset($copy) || !isset($copy->from_custom_table)) {
                return false;
            }
            $from = getModelName($copy->from_custom_table)::find($from_id);
            if (!isset($from) || $from->enableAccess() !== true) {
                return false;
            }
            $made = $copy->makeNewModel($from);
            return is_array($made->value) ? $made->value : [];
        }
        return false;
    }

    /**
     * Whether a date and time column is set when it is saved (datetime_now_saving or
     * datetime_now_creating): the form shows it as text, not as an input in the time zone of
     * the user.
     */
    protected function isDatetimeSetBySaving(CustomColumn $column): bool
    {
        return boolval($column->getOption('datetime_now_saving')) || boolval($column->getOption('datetime_now_creating'));
    }

    /**
     * The value the page sent for a calc column the server does not work out: empty, or a
     * number (commas allowed); anything else keeps the record's value.
     *
     * @param mixed $sent
     * @param mixed $kept
     * @return mixed
     */
    protected function sentCalcNumber($sent, $kept)
    {
        if (is_object($sent)) {
            return $kept;
        }
        if (is_nullorempty($sent)) {
            return null;
        }
        if (!is_scalar($sent) || !is_numeric(str_replace(',', '', trim(strval($sent))))) {
            return $kept;
        }
        return $sent;
    }

    /**
     * Whether two values are the same for a formula (both empty, the same number or the same text).
     *
     * @param mixed $a
     * @param mixed $b
     * @param CustomColumn|null $column compare the numbers with the decimal digits this column shows
     */
    protected function isSameCalcValue($a, $b, ?CustomColumn $column = null): bool
    {
        if (is_nullorempty($a) || is_nullorempty($b)) {
            return is_nullorempty($a) && is_nullorempty($b);
        }
        if (!is_scalar($a) || !is_scalar($b)) {
            return false;
        }
        $a = str_replace(',', '', trim(strval($a)));
        $b = str_replace(',', '', trim(strval($b)));
        if (!is_numeric($a) || !is_numeric($b)) {
            return $a === $b;
        }
        $digits = isset($column) ? $column->getOption('decimal_digit') : null;
        if (is_numeric($digits)) {
            return round(floatval($a), intval($digits)) === round(floatval($b), intval($digits));
        }
        return (string)(0 + $a) === (string)(0 + $b);
    }

    // @phpstan-ignore-next-line
    protected function manageFormSaving($form)
    {
        // before saving
        $id = $this->id;
        $form->saving(function ($form) use ($id) {
            $result = PartialCrudService::saving($this->custom_table, $form, $id);
            if ($result instanceof Response) {
                return $result;
            }
        });

        // form validation saving event
        $form->validatorSavingCallback(function ($input, $message, $form) {
            $model = $form->model();
            if (!$model) {
                return;
            }

            if (is_array($validateResult = $model->validateSaving($input, [
                'column_name_prefix' => 'value.',
                'calledType' => ValidateCalledType::FORM,
            ]))) {
                $message = $message->merge($validateResult);
            }

            // a new record: the required columns this form does not have, when the form asks (ISS00374)
            if (!$model->exists && isset($this->custom_form) && $this->custom_form->check_missing_required) {
                $empty = $this->custom_form->missingRequiredColumns()->filter(function ($column) use ($input) {
                    return is_nullorempty(array_get($input, 'value.' . $column->column_name));
                });
                if ($empty->count() > 0) {
                    $names = $empty->map(function ($column) {
                        return strval($column->column_view_name);
                    })->implode(exmtrans('custom_form.name_separator'));
                    $text = exmtrans('custom_form.message.missing_required_empty', ['names' => $names]);
                    foreach ($empty as $column) {
                        $message = $message->merge(['value.' . $column->column_name => [$text]]);
                    }
                    // the columns are not on the form: said at the top of the page (as HTML, the names escaped)
                    $html = exmtrans('custom_form.message.missing_required_empty', ['names' => $empty->map(function ($column) {
                        return esc_html(strval($column->column_view_name));
                    })->implode(esc_html(exmtrans('custom_form.name_separator')))]);
                    admin_error(exmtrans('error.header'), admin_html_message($html));
                }
            }

            // validation relations ----------------------------------------------------
            foreach ($this->custom_form->custom_form_blocks as $custom_form_block) {
                // if available is false, continue
                if (!$custom_form_block->available) {
                    continue;
                }
                // Only one-to-many blocks submit nested rows for validation.
                if (!isMatchString($custom_form_block->form_block_type, FormBlockType::ONE_TO_MANY)) {
                    continue;
                }
                list($custom_relation, $relation_name, $block_label) = $custom_form_block->getRelationInfo();
                if (!$custom_relation) {
                    continue;
                }
                if (!method_exists($model, $relation_name)) {
                    continue;
                }
                // get relation value
                $relation = $model->$relation_name();
                $relationValues = array_get($input, $relation_name, []);
                $keyName = $relation->getRelated()->getKeyName();
                $ignoreIds = collect($relationValues)->filter(function ($val, $key) {
                    return is_int($key);
                })->map(function ($val) {
                    return array_get($val, 'id');
                })->values()->toArray();

                // skip _remove_ flg
                $relationValues = array_filter($relationValues, function ($val) {
                    if (array_get($val, Form::REMOVE_FLAG_NAME) == 1) {
                        return false;
                    }
                    return true;
                });

                // one child per parent: one row at most (ISS02875)
                $message = $message->merge(\Exceedone\Exment\Services\Relation\OneChild::rowsErrors($custom_relation, $relationValues, $relation_name));

                // the rows of this record, read at once
                $stored = $this->storedRows($model, $relation_name, $relationValues, $keyName);

                // loop input's value
                foreach ($relationValues as $relationK => $relationV) {
                    // get the relation again for every row: findOrNew() adds "where id = ?" to the
                    // relation's query, so a reused relation finds only the first row.
                    $id = array_get($relationV, $keyName);
                    $instance = (is_numeric($id) ? $stored->get(intval($id)) : null) ?? $model->$relation_name()->findOrNew($id);
                    // remove self item
                    $uniqueCheckSiblings = array_filter($relationValues, function ($relationValue, $key) use ($relationK) {
                        return !isMatchString($relationK, $key);
                    }, ARRAY_FILTER_USE_BOTH);

                    if (is_array($validateResult = $instance->validateSaving($relationV, [
                        'column_name_prefix' => "$relation_name.$relationK.value.",
                        'uniqueCheckSiblings' => array_values($uniqueCheckSiblings),
                        'uniqueCheckIgnoreIds' => $ignoreIds,
                        'calledType' => ValidateCalledType::FORM,
                        // the rows of the parent's form are counted instead (OneChild::rowsErrors): a child
                        // removed and another added in one save is one child
                        'skipOneChild' => true,
                    ]))) {
                        $message = $message->merge($validateResult);
                    }
                }
            }
        });

        // form prepare callback event
        $form->prepareCallback(function ($input) use ($form) {
            array_forget($input, 'updated_at');
            array_forget($input, \Exceedone\Exment\Services\EditConflict::FIELD);
            array_forget($input, \Exceedone\Exment\Services\EditConflict::CHILDREN_FIELD);
            array_forget($input, \Exceedone\Exment\Services\EditConflict::OVERWRITE);
            // a column this form shows as read-only keeps the value it has (or its default on a
            // new record): what was sent for it is not used
            return CalcEvaluator::withRecords(function () use ($form, $input) {
                return $this->keepReadOnlyValues($form, $input);
            });
        });
    }

    // @phpstan-ignore-next-line
    protected function manageFormSaved($form, $select_parent = null)
    {
        // after saving
        $form->savedInTransaction(function ($form) {
            PartialCrudService::saved($this->custom_table, $form, $form->model()->id);
        });

        if (!$this->disableDefaultSavedRedirect) {
            $form->saved(function ($form) use ($select_parent) {
                // if $one_record_flg, redirect
                $one_record_flg = boolval(array_get($this->custom_table->options, 'one_record_flg'));
                if ($one_record_flg) {
                    admin_toastr(trans('admin.save_succeeded'));
                    return redirect(admin_urls('data', $this->custom_table->table_name));
                } elseif (!empty($select_parent)) {
                    admin_toastr(trans('admin.save_succeeded'));
                    return redirect(admin_url('data/'.$form->model()->parent_type.'/'. $form->model()->parent_id));
                } elseif (empty(request('after-save'))) {
                    admin_toastr(trans('admin.save_succeeded'));
                    return redirect($this->custom_table->getGridUrl(true));
                }
            });
        }
    }

    /**
     * Manage form tools button
     *
     * @param Form $form
     * @param CustomTable $custom_table
     * @param CustomForm $custom_form
     * @return void
     */
    protected function manageFormToolButton($form, $custom_table, $custom_form)
    {
        if (!$this->disableSavingButton) {
            if (!$this->disableSavedRedirectCheck) {
                $data_submit_redirect = $custom_table->getOption('data_submit_redirect');
                if (empty($data_submit_redirect) || $data_submit_redirect == DataSubmitRedirectEx::INHERIT) {
                    $data_submit_redirect = System::data_submit_redirect();
                }
                $checkboxes = collect([
                    [
                        'key' => 'continue_editing',
                        'value' => 1,
                    ],
                    [
                        'key' => 'continue_creating',
                        'value' => 2,
                    ],
                    [
                        'key' => 'view',
                        'value' => 3,
                    ],
                    [
                        'key' => 'list',
                        'value' => 4,
                        'redirect' => admin_urls('data', $this->custom_table->table_name),
                    ],
                ])->map(function ($checkbox) use($data_submit_redirect) {
                    return array_merge([
                        'label' => trans('admin.' . $checkbox['key']),
                        'default' => isMatchString($data_submit_redirect, $checkbox['value']),
                    ], $checkbox);
                })->each(function ($checkbox) use ($form) {
                    $form->submitRedirect($checkbox);
                });
            }
        } else {
            $form->disableSubmit();
        }


        $id = $this->id;
        $disableToolsButton = $this->disableToolsButton;
        $form->tools(function (Form\Tools $tools) use ($id, $custom_table, $disableToolsButton) {
            $custom_value = $custom_table->getValueModel($id);

            // create
            if (!isset($id)) {
                $isButtonCreate = true;
                $listButtons = Plugin::pluginPreparingButton(PluginEventTrigger::FORM_MENUBUTTON_CREATE, $custom_table);
            }
            // edit
            else {
                $isButtonCreate = false;
                $listButtons = Plugin::pluginPreparingButton(PluginEventTrigger::FORM_MENUBUTTON_EDIT, $custom_table);
            }

            $tools->disableView(false);
            $tools->setListPath($custom_table->getGridUrl(true));

            // if one_record_flg, disable list
            if (array_get($custom_table->options, 'one_record_flg')) {
                $tools->disableListButton();
                $tools->disableDelete();
                $tools->disableView();
            }

            // if user only view, disable delete and view
            elseif (!$custom_table->hasPermissionEditData($id)) {
                $tools->disableDelete();
            }

            if (boolval(array_get($custom_value, 'disabled_delete'))) {
                $tools->disableDelete();
            }

            // if all disable tools button
            if ($disableToolsButton) {
                $tools->disableListButton();
                $tools->disableDelete();
                $tools->disableView();
            }

            // add plugin button
            if (!$disableToolsButton && $listButtons !== null && count($listButtons) > 0) {
                foreach ($listButtons as $listButton) {
                    $tools->append(new Tools\PluginMenuButton($listButton, $custom_table, $id));
                }
            }

            // Preview before saving. [data-preview] is handled by preview.js, which
            // already runs on every admin page: it retargets this form at the url
            // below in a second window, so what is shown is the form as it stands.
            //
            // New-record screen only. An edit screen already carries the record's
            // own View button, and a second eye icon beside it reads as the same
            // thing twice - the preview endpoint itself is left in place.
            if (!$disableToolsButton && !isset($id)) {
                $tools->append(view('exment::tools.button', [
                    'href' => 'javascript:void(0);',
                    'label' => exmtrans('common.preview'),
                    'icon' => 'fa-eye',
                    'btn_class' => 'btn-warning',
                    'attributes' => [
                        'data-preview' => true,
                        'data-preview-url' => admin_urls('data', $custom_table->table_name, 'preview'),
                        'data-preview-error-title' => '',
                        'data-preview-error-text' => '',
                    ],
                ]));
            }

            // AI-OCR: read a document into the fields (ISS03119)
            if (!$disableToolsButton && !isset($id)) {
                $ocrButton = Tools\ByoAiOcrButton::render($custom_table);
                if (!is_null($ocrButton)) {
                    $tools->append($ocrButton);
                }
            }

            // Start the new record from a record of another table (#1828): one
            // button for each copy setting the admin put on this form.
            if (!$disableToolsButton && !isset($id)) {
                $copies = \Exceedone\Exment\Model\CustomCopy::getCreateSources($custom_table);
                foreach ($copies as $copy) {
                    $from_table = $copy->from_custom_table;
                    $target_class = 'copy_from_target_' . $copy->suuid;
                    $tools->append(view('exment::tools.copy-from-button', [
                        // one source: just "Copy from"; several: say which table
                        'label' => \Exceedone\Exment\Model\CustomCopy::getCreateLabel($copy, count($copies) > 1, $copies),
                        'target_class' => $target_class,
                        // the picked record id is put after this
                        'url' => admin_urls_query('data', $custom_table->table_name, 'create', ['copy_from' => $copy->suuid]) . '&copy_from_id=',
                        // the search dialog of the copy-from table
                        'modal_url' => admin_urls_query('data', $from_table->table_name, ['modalframe' => 1]),
                        'expand' => json_encode([
                            'target_column_class' => $target_class,
                            'target_column_multiple' => 0,
                            'display_table_id' => $custom_table->id,
                        ]),
                    ])->render());
                }
                if (count($copies) > 0) {
                    Admin::script(<<<'EOT'
$(document).off('change.exment_copy_from').on('change.exment_copy_from', 'select[data-copy-from-url]', function () {
    var value = $(this).val();
    if (value) {
        window.location.href = $(this).data('copy-from-url') + encodeURIComponent(value);
    }
});
EOT);
                }
            }

            if (!$disableToolsButton) {
                PartialCrudService::setAdminFormTools($custom_table, $tools, $id);
            }

            if (!$disableToolsButton && $custom_table->enableTableMenuButton()) {
                $tools->add((new Tools\CustomTableMenuButton('data', $custom_table)));
                \Exceedone\Exment\Services\ScreenExtensions::call('data_form.tools', $tools, $custom_table, $id);
            }
        });
    }


    /**
     * set change data array.
     * "change data": When selecting a list, paste the value of that item into another form item.
     * "changedata_target_column_id" : trigger column when user select
     * "changedata_column_id" : set column when getting selected value
     */
    // @phpstan-ignore-next-line
    protected function setChangeDataArray(CustomColumn $column, CustomFormBlock $custom_form_block, array $form_column_options, $options, &$changedata_array)
    {
        // get this table
        $column_table = $column->custom_table_cache;

        // get getting target model name
        $changedata_target_column_id = array_get($form_column_options, 'changedata_target_column_id');
        $changedata_target_column = CustomColumn::getEloquent($changedata_target_column_id);
        if (is_nullorempty($changedata_target_column)) {
            return;
        }

        $changedata_target_table = $changedata_target_column->custom_table_cache;
        if (is_nullorempty($changedata_target_table)) {
            return;
        }

        // get table column. It's that when get model data, copied from column
        $changedata_column_id = array_get($form_column_options, 'changedata_column_id');
        $changedata_column = CustomColumn::getEloquent($changedata_column_id);
        if (is_nullorempty($changedata_column)) {
            return;
        }

        $changedata_table = $changedata_column->custom_table_cache;
        if (is_nullorempty($changedata_table)) {
            return;
        }

        // get select target table
        $select_target_table = $changedata_target_column->select_target_table;
        if (is_nullorempty($select_target_table)) {
            return;
        }

        // if different $column_table and changedata_target_table, get to_target block name using relation
        if ($column_table->id != $changedata_target_table->id) {
            $to_block_name = CustomRelation::getRelationNameByTables($changedata_target_table, $column_table);
        } else {
            $to_block_name = null;
        }

        //// get from block name.
        // if not match form block's and $changedata_target_table. from block is default
        if (!isMatchString($custom_form_block->form_block_target_table_id, $changedata_target_table->id)) {
            $from_block_name = 'default';
        //$from_block_name = CustomRelation::getRelationNameByTables($changedata_target_table->id, $custom_form_block->form_block_target_table_id);
        }
        // if child form
        elseif ($custom_form_block->form_block_type != FormBlockType::DEFAULT) {
            $from_block_name = $custom_form_block->getRelationInfo()[1];
        } else {
            $from_block_name = null;
        }

        // get group key for changedata trigger
        $group_key = "{$from_block_name}/{$changedata_target_column->column_name}";

        // if not exists $changedata_target_column->column_name in $changedata_array
        if (!array_has($changedata_array, $group_key)) {
            $changedata_array[$group_key] = [];
        }
        if (!array_has($changedata_array[$group_key], $select_target_table->table_name)) {
            $changedata_array[$group_key][$select_target_table->table_name] = [];
        }
        // push changedata column from and to column name
        $changedata_array[$group_key][$select_target_table->table_name][] = [
            'from' => $changedata_column->column_name, // target_table's column
            'from_block' => $from_block_name, // target_table's block
            'to' => $column->column_name, // set data
            'to_block' => is_null($to_block_name) ? null : '.has-many-' . $to_block_name . ',.has-many-table-' . $to_block_name,
            'to_block_form' => is_null($to_block_name) ? null : '.has-many-' . $to_block_name . '-form,.has-many-table-' . $to_block_name.'-form',
        ];
    }

    /**
     * set related linkage array.
     * "related linkage": When selecting a value, change the choices of other list. It's for 1:n relation.
     */
    // @phpstan-ignore-next-line
    protected function setRelatedLinkageArray($custom_form_block, $form_column, &$relatedlinkage_array)
    {
        // if config "select_relation_linkage_disabled" is true, return
        if (boolval(config('exment.select_relation_linkage_disabled', false))) {
            return;
        }

        // if available is false, continue
        if (!$custom_form_block->available || !isset($custom_form_block->target_table)) {
            return;
        }

        $relation_filter_target_column_id = array_get($form_column, 'options.relation_filter_target_column_id');
        if (!isset($relation_filter_target_column_id)) {
            return;
        }

        $custom_column = $form_column->custom_column_cache;
        if (!isset($custom_column)) {
            return;
        }

        // get relation columns
        $linkages = Linkage::getLinkages($relation_filter_target_column_id, $custom_column);

        foreach ($linkages as $linkage) {
            $parent_column = $linkage->parent_column;
            $parent_column_name = array_get($parent_column, 'column_name');
            $parent_select_table = $parent_column->select_target_table;

            $child_column = $linkage->child_column;
            $child_select_table = $child_column->select_target_table;

            // skip same table
            if ($parent_select_table->id == $child_select_table->id) {
                continue;
            }

            // if not exists $column_name in $relatedlinkage_array
            if (!array_has($relatedlinkage_array, $parent_column_name)) {
                $relatedlinkage_array[$parent_column_name] = [];
            }

            // add array. key is column name.
            $relatedlinkage_array[$parent_column_name][] = [
                'uri' => url_join('data', $parent_select_table->table_name ?? null, 'relatedLinkage'),
                'expand' => [
                    'child_column_id' => $child_column->id ?? null,
                    'parent_select_table_id' => $parent_select_table->id ?? null,
                    'child_select_table_id' => $child_select_table->id ?? null,
                    'search_type' => $linkage->searchType,
                    'display_table_id' => $this->custom_table->id,
                ],
                'to' => array_get($child_column, 'column_name'),
            ];
        }
    }

    // @phpstan-ignore-next-line
    protected function setParentSelect($request, $form, $select_parent)
    {
        // add parent select
        $relations = CustomRelation::getRelationsByChild($this->custom_table);
        if (!isset($relations)) {
            return;
        }

        foreach ($relations as $relation) {
            if ($relation->relation_type == RelationType::ONE_TO_MANY) {
                // set one:many select
                $this->setParentSelectOneToMany($request, $form, $select_parent, $relation);
            } else {
                // set many:many select
                $this->setParentSelectManyToMany($request, $form, $relation);
            }
        }
    }

    // @phpstan-ignore-next-line
    protected function setParentSelectOneToMany($request, $form, $select_parent, $relation)
    {
        $parent_custom_table = $relation->parent_custom_table;

        $form->hidden('select_parent')->default($select_parent);
        $form->hidden('parent_type')->default($parent_custom_table->table_name);

        // get parentId, parentValue
        if ($request->has('parent_id')) {
            $parent_id = $request->get('parent_id');
        } elseif (isset($select_parent)) {
            $parent_id = $select_parent;
        } else {
            $custom_value = getModelName($this->custom_table)::find($this->id);
            $parent_id = $custom_value ? $custom_value->parent_id : null;
        }
        $parent_value = $parent_custom_table->getValueModel($parent_id);

        // if create data and not has $select_parent, select item
        // or if edit data and not have parent record
        if ((!isset($this->id) && !isset($select_parent)) || (isset($this->id) && !isset($parent_id))) {
            $select = $form->select('parent_id', $parent_custom_table->table_view_name)
                ->options(function ($value) use ($parent_custom_table) {
                    return $parent_custom_table->getSelectOptions([
                        'selected_value' => $value,
                        'showMessage_ifDeny' => true,
                    ]);
                })
                ->required()
                ->ajax($parent_custom_table->getOptionAjaxUrl())
                ->attribute(['data-target_table_name' => array_get($parent_custom_table, 'table_name'), 'data-parent_id' => true]);

            // set buttons
            if (!$this->isPublicForm()) {
                $select->buttons([
                    [
                        'label' => trans('admin.search'),
                        'btn_class' => 'btn-info',
                        'icon' => 'fa-search',
                        'attributes' => [
                            'data-widgetmodal_url' => admin_urls_query('data', $parent_custom_table->table_name, ['modalframe' => 1]),
                            'data-widgetmodal_expand' => json_encode(['target_column_class' => 'parent_id']),
                            'data-widgetmodal_getdata_fieldsgroup' => json_encode(['selected_items' => 'parent_id']),
                        ],
                    ],
                ]);
            }
        }
        // if edit data or has $select_parent, only display
        else {
            if (isset($parent_id) && isset($parent_value) && isset($parent_custom_table)) {
                $form->hidden('parent_id')->default($parent_id)->attribute(['data-target_table_name' => array_get($parent_custom_table, 'table_name'), 'data-parent_id' => true]);
                $form->display('parent_id_display', $parent_custom_table->table_view_name)->default($parent_value->label);
            }
        }
    }

    // @phpstan-ignore-next-line
    protected function setParentSelectManyToMany($request, $form, $relation)
    {
        $parent_custom_table = $relation->parent_custom_table;

        if ($parent_custom_table->table_name == SystemTableName::ORGANIZATION &&
            $this->custom_table->table_name == SystemTableName::USER) {
            return;
        }

        $pivot_name = $relation->getRelationName();

        $select = $form->multipleSelect($pivot_name, $parent_custom_table->table_view_name)
            ->options(function ($value) use ($parent_custom_table) {
                return $parent_custom_table->getSelectOptions([
                    'selected_value' => $value,
                    'showMessage_ifDeny' => true,
                ]);
            });

        // set select options
        $select->ajax($parent_custom_table->getOptionAjaxUrl());

        // set buttons
        if (!$this->isPublicForm()) {
            $select->buttons([
                [
                    'label' => trans('admin.search'),
                    'btn_class' => 'btn-info',
                    'icon' => 'fa-search',
                    'attributes' => [
                        'data-widgetmodal_url' => admin_urls_query('data', $parent_custom_table->table_name, ['modalframe' => 1]),
                        'data-widgetmodal_expand' => json_encode(['target_column_class' => $pivot_name, 'target_column_multiple' => true]),
                        'data-widgetmodal_getdata_fieldsgroup' => json_encode(['selected_items' => $pivot_name]),
                    ],
                ],
            ]);
        }
    }


    /**
     * Set ColumnItem's option to column item
     *
     * @param ItemInterface $column_item
     * @return void
     */
    // @phpstan-ignore-next-line
    protected function setColumnItemOption(ItemInterface $column_item, $custom_form_columns)
    {
        $column_item->setCustomForm($this->custom_form);
        $column_item->setOtherFormColumns($custom_form_columns);

        if ($this->enableDefaultQuery) {
            $column_item->options(['enable_default_query' => true]);
        }
        if ($this->asConfirm) {
            $column_item->options(['as_confirm' => true]);
        }
    }

    /**
     * Whether this form is publicform
     *
     * @return boolean
     */
    protected function isPublicForm(): bool
    {
        return $this instanceof PublicFormForm;
    }
}
