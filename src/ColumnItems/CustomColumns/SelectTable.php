<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use Exceedone\Exment\Services\Storage\KeyLookup;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Validator;
use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\ColumnQueryKey;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Linkage;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\FilterSearchType;
use Exceedone\Exment\Enums\DatabaseDataType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\StorageMode;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Form\Field;
use ExmentAdminCore\Admin\Grid\Filter;
use Illuminate\Support\Collection;

/**
 *
 */
class SelectTable extends CustomItem
{
    use SelectTrait;

    // @phpstan-ignore-next-line
    protected $target_table;
    // @phpstan-ignore-next-line
    protected $target_view;

    // @phpstan-ignore-next-line
    public function __construct($custom_column, $custom_value, $view_column_target = null)
    {
        parent::__construct($custom_column, $custom_value, $view_column_target);

        $this->target_table = CustomTable::getEloquent(array_get($custom_column, 'options.select_target_table'));
        $this->target_view = CustomView::getEloquent(array_get($custom_column, 'options.select_target_view'));
    }

    // @phpstan-ignore-next-line
    public function saving()
    {
        if (is_nullorempty($this->value)) {
            return;
        }

        // convert array or not, using multiple_enabled
        $v = toArray($this->value);
        $v = array_map(function ($n) {
            return strval($n);
        }, $v);
        if ($this->isMultipleEnabled()) {
            return $v;
        }
        return count($v) == 0 ? null : $v[0];
    }

    /**
     * get cast Options
     */
    // @phpstan-ignore-next-line
    protected function getCastOptions()
    {
        $type = $this->isMultipleEnabled() ? DatabaseDataType::TYPE_STRING_MULTIPLE : DatabaseDataType::TYPE_INTEGER;
        return [$type, false, []];
    }

    // @phpstan-ignore-next-line
    public function getSelectTable()
    {
        return $this->target_table;
    }

    protected function _value($v)
    {
        return $this->getValue($v, false, false);
    }

    // @phpstan-ignore-next-line
    protected function _text($v)
    {
        return $this->getValue($v, true, false);
    }

    // @phpstan-ignore-next-line
    protected function _html($v)
    {
        return $this->getValue($v, true, true);
    }

    /**
     * A reference the viewer may not open is printed as "no permission"
     * (see getValue()), and its per-value color is keyed on the id of the
     * record it points at. Painting it would tell, color by color, which
     * record that is - so only a reference the viewer can open is painted.
     *
     * The lookup is the one getValue() just made for the label, answered
     * from the request cache. Anything but an id is not a reference the
     * viewer could open, so it is left plain without asking.
     *
     * @param mixed $v
     * @return bool
     */
    protected function isStyledValue($v): bool
    {
        if (!isset($this->target_table) || !is_numeric($v)) {
            return false;
        }

        return !is_null($this->target_table->getValueModel($v));
    }

    /** @return mixed */
    public function value()
    {
        return $this->withEveryId(fn () => parent::value());
    }

    /** @return mixed */
    public function text()
    {
        return $this->withEveryId(fn () => parent::text());
    }

    /** @return mixed */
    public function html()
    {
        return $this->withEveryId(fn () => parent::html());
    }

    /**
     * Read a column that takes several, when an element of its value is a text of ids separated by commas (["1,2"], given so
     * to the API or by a program), as if each id were an element: every record is shown, each with its own permission.
     * What is stored stays as it is, and so does pureValue().
     *
     * @param \Closure(): mixed $read
     * @return mixed
     */
    private function withEveryId(\Closure $read)
    {
        $kept = $this->value;
        $ids = $this->idsOfTexts($kept);
        if (is_null($ids)) {
            return $read();
        }
        $this->value = $ids;
        try {
            return $read();
        } finally {
            $this->value = $kept;
        }
    }

    /**
     * The ids of a value that has a text of ids (["1,2"]), or null: no such text, or a column that takes one.
     *
     * @param mixed $value
     * @return array<int, mixed>|null
     */
    private function idsOfTexts($value): ?array
    {
        $ids = [];
        $found = false;
        foreach (is_list($value) ? $value : [$value] as $v) {
            if (is_string($v) && str_contains($v, ',') && preg_match('/^\s*\d+(\s*,\s*\d+)+\s*$/', $v) === 1) {
                $found = true;
                array_push($ids, ...array_map('trim', explode(',', $v)));
            } else {
                $ids[] = $v;
            }
        }
        return $found && $this->isMultipleEnabled() ? $ids : null;
    }

    // @phpstan-ignore-next-line
    protected function getValue($v, $text, $html)
    {
        if (!isset($this->target_table)) {
            return;
        }

        // if $v is null, return null;
        if (is_null($v)) {
            return null;
        }

        if (!is_array($v) && preg_match('/\[.*\]/i', $v)) {
            $v = json_decode_ex($v);
        }

        $isArray = is_list($v);
        $value = $isArray ? $v : [$v];

        // set custom value cache
        $this->target_table->setCustomValueModels($value);

        $result = [];

        foreach ($value as $v) {
            if (!isset($v)) {
                continue;
            }

            $model = $this->target_table->getValueModel($v);
            if (is_null($model)) {
                // the same id in many cells of a list: asked once for the request
                if ($this->target_table->hasCustomValueInDBForDisplay($v)) {
                    $result[] = exmtrans('common.message.no_permission');
                }

                continue;
            }

            // if $model is array multiple, set as array
            if (!($model instanceof Collection)) {
                $model = [$model];
            }

            foreach ($model as $m) {
                if (is_null($m)) {
                    continue;
                }

                $result[] = $this->getResult($m, $text, $html);
            }
        }

        if ($text === false) {
            return count($result) > 0 && !$isArray ? $result[0] : $result;
        } else {
            return implode(exmtrans('common.separate_word'), $result);
        }
    }

    // @phpstan-ignore-next-line
    protected function getResult($model, $text, $html)
    {
        if ($text === false) {
            return $model;
        // get text column
        } elseif ($html && !$this->isPublicForm()) {
            return static::linkOf($model);
        } elseif ($html) {
            // a public form shows the label without a link; it is still text
            return esc_html($model->getLabel());
        } else {
            return $model->getLabel();
        }
    }

    /**
     * The link of a record pointed at, made once per record: a list shows the
     * same few records (a status, a user) on many rows, and the record is the
     * one kept for the request (CustomTable::getValueModel). Made again when
     * the record changed (saved since, or changed and not saved).
     *
     * @var \WeakMap<\Exceedone\Exment\Model\CustomValue, array{0: string, 1: mixed}>|null
     */
    protected static ?\WeakMap $links = null;

    /**
     * @param \Exceedone\Exment\Model\CustomValue $model
     * @return mixed
     */
    protected static function linkOf($model)
    {
        if ($model->isDirty()) {
            return $model->getUrl(true);
        }
        static::$links ??= new \WeakMap();
        $stamp = strval($model->updated_at);
        $kept = static::$links[$model] ?? null;
        if (isset($kept) && $kept[0] === $stamp) {
            return $kept[1];
        }
        $link = $model->getUrl(true);
        static::$links[$model] = [$stamp, $link];
        return $link;
    }

    // @phpstan-ignore-next-line
    protected function getAdminFieldClass()
    {
        if ($this->isMultipleEnabled()) {
            return Field\MultipleSelect::class;
        } else {
            return Field\Select::class;
        }
    }

    /**
     * Get grid filter option. Use grid filter, Ex. LIKE search.
     *
     * @return string|null
     */
    protected function getGridFilterOption(): ?string
    {
        return (string)FilterOption::SELECT_EXISTS;
    }

    // @phpstan-ignore-next-line
    protected function setAdminOptions(&$field)
    {
        if (!isset($this->target_table)) {
            return;
        }
        if ($field instanceof Field\Display) {
            return;
        }

        // if this method calls for only validate, return
        if (boolval(array_get($this->options, 'forValidate'))) {
            return;
        }

        $linkage = $this->getLinkage();
        $linkage_expand = !is_null($linkage) ? [
            'parent_select_table_id' => $linkage->parent_column->select_target_table->id,
            'child_select_table_id' => $linkage->child_column->select_target_table->id,
            'search_type' => $linkage->searchType,
            'linkage_value_id' => $linkage->getParentValueId($this->custom_value),
        ] : null;

        // If modal, set config as modal
        if (boolval(array_get($this->options, 'as_modal'))) {
            $field->asModal();
        }

        // set buttons
        $buttons = [];
        if ($this->isShowSearchButton($this->form_column_options)) {
            $buttons[] = [
                'label' => trans('admin.search'),
                'btn_class' => 'btn-info',
                'icon' => 'fa-search',
                'attributes' => [
                    'data-widgetmodal_url' => admin_urls_query('data', $this->target_table->table_name, ['modalframe' => 1]),
                    'data-widgetmodal_expand' => json_encode([
                        'target_column_class' => 'class_' . $this->uniqueName(),
                        'target_column_id' => $this->custom_column->id,
                        'target_view_id' => $this->custom_column->getOption('select_target_view'),
                        'display_table_id' => $this->custom_table->id,
                        'linkage' => $linkage_expand,
                        'target_column_multiple' => $field instanceof \ExmentAdminCore\Admin\Form\Field\MultipleSelect ? 1 : 0,
                    ]),
                    'data-widgetmodal_getdata_fieldsgroup' => json_encode(['selected_items' => 'class_' . $this->uniqueName()]),
                ],
            ];
        }

        // "assign to me", Backlog's 私が担当. Rides the same button strip the search
        // button uses, so it lands next to the field with no new markup. The user
        // id travels in the attribute rather than a JS global, because nothing
        // exposes the logged-in user to scripts today.
        if (isMatchString($this->custom_column->column_type, ColumnType::USER)
            && boolval($this->custom_column->getOption('assign_me_enabled'))
        ) {
            $assign_me_id = \Exment::getUserId();
            if (!is_nullorempty($assign_me_id)) {
                $login_user = \Exment::user();
                $buttons[] = [
                    'label' => exmtrans('custom_column.assign_me'),
                    'btn_class' => 'btn-default',
                    'icon' => 'fa-user',
                    'attributes' => [
                        'data-assign-me' => $assign_me_id,
                        'data-assign-me-label' => $login_user ? $login_user->user_name : $assign_me_id,
                    ],
                ];
            }
        }

        // Quick add, Backlog's + beside カテゴリー. Hidden unless this user could
        // create the record anyway, so the button never offers something the save
        // would then refuse.
        if (boolval($this->custom_column->getOption('quickadd_enabled'))
            && isMatchString($this->custom_column->column_type, ColumnType::SELECT_TABLE)
            && $this->target_table->enableCreate(true) === true
        ) {
            $buttons[] = [
                'label' => exmtrans('custom_column.quickadd'),
                'btn_class' => 'btn-default',
                'icon' => 'fa-plus',
                'attributes' => [
                    'data-quickadd-url' => admin_urls('webapi', $this->target_table->table_name, 'quickadd'),
                    'data-quickadd-title' => $this->label(),
                    'data-quickadd-ok' => trans('admin.submit'),
                    'data-quickadd-cancel' => trans('admin.cancel'),
                    'data-quickadd-error' => exmtrans('common.message.error_execute'),
                ],
            ];
        }

        $callback = $this->getRelationFilterCallback($linkage);
        $selectOption = $this->getSelectFieldOptions($callback);

        $this->target_table->setSelectTableField($field, [
            'custom_value' => $this->custom_value, // select custom value, if called custom value's select table
            'custom_column' => $this->custom_column, // target custom column
            'buttons' => $buttons, // append buttons for select field searching etc.
            'label' => $this->label(), // almost use 'data-add-select2'.
            'linkage' => $linkage, // linkage \Closure|null info
            'target_view' => $this->target_view,
            'select_option' => $selectOption, // select option's option
            'as_modal' => array_get($this->options, 'as_modal'),
            'chosen' => fn ($value) => $this->idsOfTexts($value), // every record of ["1,2"] is chosen in the form
        ]);
    }

    /**
     * A line under the box for a user who may change the target table, when typing in the box
     * can find nothing: the box asks the server as the user types (the target table has more
     * rows than a box loads), and the server searches the columns of the target table that have
     * both "search index" and "freeword search target" on (CustomValue::setSearchQueryOrWhere()).
     * With no such column every word finds nothing, without a reason.
     *
     * Nothing is added when the box loads its rows itself, when the target table has a column to
     * search, on a public form, or for a user who may not change the target table.
     *
     * @return string|null
     */
    protected function getAppendHelpText(): ?string
    {
        if (!isset($this->target_table) || boolval(array_get($this->options, 'public_form')) || is_null(\Exment::user())) {
            return null;
        }
        // once per target table and request: a form draws this box once per row of a child
        // table, and a table with no such column read every column again for each of them
        // (CustomColumn::allRecords() reads all again when nothing matches)
        $target_table = $this->target_table;
        $hasSearchColumn = System::requestSession('select_table_has_freeword_column_' . $target_table->id, function () use ($target_table) {
            return count($target_table->getFreewordSearchColumns()) > 0;
        });
        if ($hasSearchColumn) {
            return null;
        }
        // Meilisearch answers the box: another search
        if (boolval(config('meilisearch.select_table')) && boolval(config('meilisearch.global_search'))) {
            return null;
        }
        // the box has every row (few rows) and filters them itself
        if (is_null($this->target_table->getOptionAjaxPath($this->getSelectFieldOptions()))) {
            return null;
        }
        if (!$this->target_table->hasPermission(Permission::CUSTOM_TABLE)) {
            return null;
        }

        $message = e(exmtrans('custom_value.select_search_no_target', [
            'table' => $this->target_table->table_view_name,
            'index' => exmtrans('custom_column.options.index_enabled'),
            'freeword' => exmtrans('custom_column.options.freeword_search'),
        ]));
        $url = e(admin_urls('column', $this->target_table->table_name));
        $label = e(exmtrans('custom_value.search_no_target_setting'));
        return "<span class=\"exm-select-search-no-target text-warning\">{$message}&nbsp;<a href=\"{$url}\" target=\"_blank\" rel=\"noopener\">{$label}</a></span>";
    }

    // @phpstan-ignore-next-line
    public function getSelectOptions($value, $field, array $selectOption = [])
    {
        $selectOption = array_merge(
            $this->getSelectFieldOptions(),
            $selectOption
        );
        $selectOption['selected_value'] = (!empty($field) ? $field->getOld() : null) ?? $value;

        // get DB option value
        return $this->target_table->getSelectOptions($selectOption);
    }

    /**
     * Get select field option, for getting selectitem, and ajax.
     *
     * @param \Closure|null $callback
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function getSelectFieldOptions($callback = null)
    {
        return [
            'custom_column' => $this->custom_column,
            'display_table' => $this->custom_column->custom_table_cache,
            'filterCallback' => $callback,
            'target_view' => $this->target_view,
            'target_id' => isset($this->custom_value) ? $this->custom_value->id : null,
            'all' => $this->custom_column->isGetAllUserOrganization(),
        ];
    }

    /**
     * Get relation filter object
     *
     * @return Linkage|null|void
     */
    protected function getLinkage()
    {
        // if config "select_relation_linkage_disabled" is true, not callback
        if (boolval(config('exment.select_relation_linkage_disabled', false))) {
            return null;
        }

        $relation_filter_target_column_id = array_get($this->form_column_options, 'relation_filter_target_column_id');
        if (is_nullorempty($relation_filter_target_column_id)) {
            return null;
        }

        return Linkage::getLinkage($relation_filter_target_column_id, $this->custom_column);
    }

    /**
     * Whether showing Search modal button
     *
     * @param mixed $form_column_options
     * @return bool
     */
    protected function isShowSearchButton($form_column_options): bool
    {
        if ($this->isPublicForm()) {
            return false;
        }
        if ($this->disableEdit()) {
            return false;
        }
        if (boolval(config('exment.select_table_modal_search_disabled', false))) {
            return false;
        }
        if (boolval(array_get($this->options, 'as_modal'))) {
            return false;
        }
        if (isset($this->target_table) && $this->target_table->isOneRecord()) {
            return false;
        }

        return true;
    }

    /**
     * get relation filter callback
     *
     * @return \Closure|null|void
     */
    // @phpstan-ignore-next-line
    protected function getRelationFilterCallback($linkage)
    {
        if (!isset($linkage)) {
            return null;
        }

        // get callback
        $callback = function (&$query) use ($linkage) {
            return $linkage->setQueryFilter($query, $this->getRelationParentValue($linkage));
        };

        return $callback;
    }


    /**
     * Get relation parent value. Consider other form field's default.
     * (1)parent field's value.
     * (2)parent field's default value.
     * (3)null
     *
     * @param Linkage $linkage
     * @return mixed
     */
    protected function getRelationParentValue($linkage)
    {
        $value = $linkage->getParentValueId($this->custom_value);
        if (!is_nullorempty($value)) {
            return $value;
        }

        $parent_column = $linkage->parent_column;
        // get parent form column using column id
        $parent_form_column = collect($this->other_form_columns)->filter(function ($other_form_column) use ($parent_column) {
            return array_get($other_form_column, 'form_column_type') == FormColumnType::COLUMN && array_get($other_form_column, 'form_column_target_id') == $parent_column->id;
        })->first();
        // check has default value
        if (isset($parent_form_column) && !is_nullorempty($value = $parent_form_column->column_item->getDefaultValue())) {
            return $value;
        }

        return null;
    }

    // @phpstan-ignore-next-line
    protected function setAdminFilterOptions(&$filter)
    {
        if (!isset($this->target_table)) {
            return;
        }
        $target_table = $this->target_table;

        $selectOption = $this->getSelectFieldOptions();
        $ajax = $target_table->getOptionAjaxUrl($selectOption);

        $filter->multipleSelect(function ($value) use ($target_table, $selectOption) {
            $selectOption['selected_value'] = $value;
            // get DB option value
            return $target_table->getSelectOptions($selectOption);
        })->ajax($ajax);
    }

    // @phpstan-ignore-next-line
    protected function setValidates(&$validates)
    {
        $validates[] = new Validator\SelectTableNumericRule();
        if (!$this->isMultipleEnabled() && $this->isTyped()) {
            // the record of this validation only (the item is shared by the records of a request)
            $custom_value = $this->custom_value;
            $isOwn = $custom_value instanceof CustomValue && !is_nullorempty($this->id) && $custom_value->id == $this->id;
            $validates[] = new Validator\SingleReferenceRule($this->custom_column, $isOwn ? $custom_value : null);
        }
        $validates[] = new Validator\CustomValueRule($this->target_table, $this->custom_column->getOption('select_target_view'));
    }

    // @phpstan-ignore-next-line
    protected function getRemoveValidates()
    {
        return [\ExmentAdminCore\Admin\Validator\HasOptionRule::class];
    }

    /**
     * replace value for import
     *
     * @param mixed $value
     * @param array $setting
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getImportValue($value, $setting = [])
    {
        $result = true;
        $message = null;

        $isSingle = false;
        if (!is_array($value)) {
            $isSingle = true;
            $value = [$value];
        }

        foreach ($value as &$v) {
            // get id from datalist
            if (array_has($setting, 'datalist') && !is_null($target_column_name = array_get($setting, 'target_column_name'))) {
                $target_value = array_get($setting['datalist'], $v);

                if (!isset($target_value)) {
                    $result = false;
                } else {
                    $v = $target_value;
                }
            } elseif (!isset($this->target_table)) {
                $result = false;
            } elseif (is_null($target_column_name = array_get($setting, 'target_column_name'))) {
                // if get as id and not numeric, set error
                if (!is_numeric($v)) {
                    $result = false;
                    // @phpstan-ignore-next-line
                    $message = trans('validation.integer', ['attribute' => $this->label()]);
                }
            } else {
                // get target value
                $target_custom_column = CustomColumn::getEloquent($target_column_name, $this->target_table);
                if (isset($target_custom_column)) {
                    $target_value = KeyLookup::where($this->target_table->getValueModel()->newQuery(), $target_custom_column, $target_custom_column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_LOOKUP), $v)->select(['id'])->first();
                }

                if (!isset($target_value)) {
                    $result = false;
                } else {
                    $v = $target_value->id;
                }
            }
        }

        if ($isSingle && count($value) == 1) {
            $value = $value[0];
        }

        return [
            'result' => $result,
            'value' => $value,
            'message' => $message,
        ];
    }

    /**
     * Whether the reference is kept in a typed column (one id; nothing else fits), not in the JSON only.
     */
    protected function isTyped(): bool
    {
        $table = $this->custom_column->custom_table_cache;
        // the table before the storage columns exist (an update that is not finished): JSON
        return $table instanceof CustomTable && $table->getAttribute('storage_mode') === StorageMode::PHYSICAL
            && TableStorage::fromModel($table)->readsPhysical();
    }

    /**
     * Get Key and Id List
     *
     * @param array $datalist
     * @param string $key
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getKeyAndIdList($datalist, $key)
    {
        if (is_nullorempty($datalist) || is_nullorempty($key)) {
            return [];
        }

        // if has request session
        $sessionkey = sprintf(Define::SYSTEM_KEY_SESSION_IMPORT_KEY_VALUE, $this->custom_table->table_name, $this->custom_column->column_name, $key);
        return System::requestSession($sessionkey, function () use ($datalist, $key) {
            // get key and value list
            $keyValueList = collect($datalist)->map(function ($d) {
                $val = array_get($d, 'value.' . $this->custom_column->column_name);
                if (ColumnType::isMultipleEnabled($this->custom_column->column_type)
                    && $this->custom_column->getOption('multiple_enabled')) {
                    return explode(",", $val);
                } else {
                    return $val;
                }
            })->flatten()->filter()->toArray();

            $target_custom_column = CustomColumn::getEloquent($key, $this->target_table);
            $values = [];
            if ($target_custom_column) {
                // index column when index_enabled, else the JSON path of the given key
                $indexName = ($target_custom_column->index_enabled
                    ? ColumnQueryKey::index($target_custom_column)
                    : ValueKey::of($this->target_table, $key));
                $query = $this->target_table->getValueModel()->newQuery();
                KeyLookup::whereIn($query, $target_custom_column, $indexName, $keyValueList);
                $values = $query
                    // a table without the JSON copy of the single-valued columns: their typed columns too (ShadowlessQuery)
                    ->select(array_merge(['value', 'id'], \Exceedone\Exment\Services\Storage\ShadowlessQuery::valueSelectColumns($this->target_table)))
                    ->get()->mapWithKeys(function ($v) use ($key) {
                        return [array_get($v, "value.$key") => $v->id];
                    });
            }

            return $values;
        });
    }

    /**
     * Get pure value by query string
     *
     * @return mixed
     */
    protected function getPureValueByQuery($default)
    {
        if (boolval(config('exment.publicform_urlparam_suuid', false))) {
            $select_table = $this->custom_column->select_target_table ?? null;
            if (!isset($select_table)) {
                return null;
            }

            $query = $select_table->getValueModel()::query();
            $query->where('suuid', $default);

            $ids = $query->pluck('id');
            return is_nullorempty($ids) ? null : ($this->isMultipleEnabled() ? $ids->toArray() : $ids->first());
        } else {
            return parent::getPureValueByQuery($default);
        }
    }

    /**
     * Get pure value. If you want to change the search value, change it with this function.
     *
     * @param string $label
     * @return ?string string:matched, null:not matched
     */
    public function getPureValue($label)
    {
        $query = $this->getPureValueQuery($label);
        if (is_null($query)) {
            return null;
        }

        // get value
        $ids = $query->pluck('id');
        return is_nullorempty($ids) ? null : ($this->isMultipleEnabled() ? $ids->toArray() : $ids->first());
    }

    /**
     * The query of the referenced records whose label matches $label, as getPureValue() looks for them (with the
     * permission scope of the referenced table), or null when there is nothing to look for.
     *
     * @param string $label
     * @return \Illuminate\Database\Eloquent\Builder<CustomValue>|null
     */
    protected function getPureValueQuery($label)
    {
        $select_table = $this->custom_column->select_target_table ?? null;
        if (!isset($select_table)) {
            return null;
        }

        // get label columns
        $labelColumns = $select_table->getLabelColumns();

        // not support table_label_format
        if (is_string($labelColumns)) {
            return null;
        }

        $use_table_label_id = boolval($select_table->getOption('use_label_id_flg', false));

        // searching select table query
        $query = $select_table->getValueModel()::query();
        $executeSearch = false;


        // not has label column, get custom column's first.
        if (!$use_table_label_id && count($labelColumns) == 0) {
            if ($this->setSelectTableQuery($query, $select_table->custom_columns_cache->first(), $label)) {
                $executeSearch = true;
            }
        }
        // only single search column, search
        elseif (!$use_table_label_id && count($labelColumns) == 1) {
            if ($this->setSelectTableQuery($query, array_get($labelColumns->first(), 'table_label_id'), $label)) {
                $executeSearch = true;
            }
        } else {
            // split $label space. zen-han
            $label = str_replace('　', ' ', $label);
            $label = preg_replace('/\s+/', ' ', $label);
            $items = preg_split('/[\s|\x{3000}]+/u', $label);

            // @phpstan-ignore-next-line
            $searchAsId = $use_table_label_id && substr($items[0], 0, 1) == '#';

            if ($searchAsId) {
                $searchId = substr($items[0], 1);
                $query->where('id', $searchId);

                $executeSearch = true;
            }

            $labelColumnIndex = 0;
            // @phpstan-ignore-next-line
            for ($i = ($searchAsId ? 1 : 0); $i < count($items); $i++) {
                if (count($labelColumns) <= $labelColumnIndex) {
                    return null;
                }

                if ($this->setSelectTableQuery($query, array_get($labelColumns[$labelColumnIndex++], 'table_label_id'), $items[$i])) {
                    $executeSearch = true;
                }
            }
        }

        if (!$executeSearch) {
            return null;
        }

        return $query;
    }

    /**
     * The ids of all the referenced records whose label matches the searched word, as a sub query (the permission
     * scope of the referenced table applies), for the free word search and the search of the list. getPureValue()
     * gives one id only (the default of a form, an import): with it, the search found the records pointing to the
     * first match only. Null: search as before (no word, a search through a relation, no match at all).
     *
     * @param string|null $q
     * @param array<string, mixed> $options
     * @return \Illuminate\Database\Eloquent\Builder<CustomValue>|null
     */
    protected function getSearchTargetIdsQuery($q, array $options = [])
    {
        if ($this->isMultipleEnabled() || is_nullorempty($q) || boolval($options['relation'] ?? false)) {
            return null;
        }
        $query = $this->getPureValueQuery(strval($q));
        if (is_null($query)) {
            return null;
        }
        $query->select($query->getModel()->getQualifiedKeyName());
        // no match: as before (the word against the stored value)
        if (!(clone $query)->exists()) {
            return null;
        }
        return $query;
    }

    // @phpstan-ignore-next-line
    protected function setSelectTableQuery($query, $custom_column_id, $value)
    {
        $custom_column = CustomColumn::getEloquent($custom_column_id);
        if (!isset($custom_column)) {
            return false;
        }

        $column_item = $custom_column->column_item;
        if (!isset($column_item)) {
            return false;
        }

        $searchValue = $column_item->getPureValue($value);
        if (!isset($searchValue)) {
            $searchValue = $value;
        }

        if (System::filter_search_type() == FilterSearchType::ALL) {
            $searchValue = '%' . $searchValue . '%';
        } else {
            $searchValue = $searchValue . '%';
        }

        $name = $custom_column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL);
        $query->where($name, 'LIKE', $searchValue);

        return true;
    }

    /**
     * Get Search queries for free text search
     *
     * @param string $mark
     * @param mixed $value
     * @param int $takeCount
     * @param string $q
     * @param array $options
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getSearchQueries($mark, $value, $takeCount, $q, $options = [])
    {
        if (!$this->isMultipleEnabled()) {
            // all the referenced records that match, not only the first
            $ids = $this->getSearchTargetIdsQuery($q, $options);
            if (is_null($ids)) {
                return parent::getSearchQueries($mark, $value, $takeCount, $q, $options);
            }
            return $this->searchQueriesForIds($ids, $takeCount);
        }

        // If multiple enabled,
        $query = $this->custom_table->getValueQuery();
        $this->getAdminFilterWhereQuery($query, $value);

        $query->take($takeCount)->select('id');

        return [$query];
    }

    /** a stored id as a save writes it: the text the ids of the referenced records are compared with */
    protected const CANONICAL_ID = '^[1-9][0-9]*$';

    /**
     * The queries of the free word search for the records whose reference is one of $ids. Before, the stored value
     * was compared with one id as a number (`= 1`: every row read, "1.0", "01" and "1abc" found as 1). Now:
     * - a typed column (a number) is compared with the ids;
     * - on MySQL and MariaDB the text of the index column is compared with the ids as texts (its index is used), and a
     *   second query, on the values that are not written as a save writes an id (^[1-9][0-9]*$), compares them as
     *   numbers, as before: what was found is still found;
     * - elsewhere (SQL Server, a key that is no column of the table): as numbers, as before.
     *
     * @param \Illuminate\Database\Eloquent\Builder<CustomValue> $ids
     * @return array<int, \Illuminate\Database\Eloquent\Builder<CustomValue>>
     */
    protected function searchQueriesForIds($ids, int $takeCount): array
    {
        $key = ColumnQueryKey::index($this->custom_column)->expression();
        $make = function ($callback) use ($takeCount) {
            $query = $this->custom_table->getValueQuery();
            $callback($query);
            return $query->select('id')->take($takeCount);
        };
        $text = KeyLookup::typeOf($this->custom_column, $key) === null ? $this->textIdOf($key, $ids) : null;
        if (is_null($text)) {
            return [$make(fn ($query) => $query->whereIn($key, $ids))];
        }
        $legacy = clone $ids;
        return [
            $make(fn ($query) => $query->whereIn($key, $ids->select(\DB::raw($text)))),
            $make(fn ($query) => $query->whereRaw(\DB::getQueryGrammar()->wrap($key) . ' NOT REGEXP ?', [static::CANONICAL_ID])->whereIn($key, $legacy)),
        ];
    }

    /**
     * The id of the referenced table as a text in the character set and the collation of the column $key of the
     * table (MySQL, MariaDB), so that its index is used; null when it is not known (SQL Server, no such column).
     *
     * @param \Illuminate\Database\Eloquent\Builder<CustomValue> $ids
     */
    protected function textIdOf(string $key, $ids): ?string
    {
        $connection = \DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true) || !preg_match('/^[A-Za-z0-9_]+$/', $key)) {
            return null;
        }
        $table = getDBTableName($this->custom_table);
        $info = System::requestSession('select_table_search_collation.' . $table . '.' . $key, function () use ($connection, $table, $key) {
            return $connection->selectOne('SELECT CHARACTER_SET_NAME AS cs, COLLATION_NAME AS co FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $key]) ?? false;
        });
        if (!is_object($info) || !preg_match('/^[A-Za-z0-9_]+$/', strval($info->cs)) || !preg_match('/^[A-Za-z0-9_]+$/', strval($info->co))) {
            return null;
        }
        $id = \DB::getQueryGrammar()->wrap($ids->getModel()->getQualifiedKeyName());
        return "CAST($id AS CHAR CHARACTER SET {$info->cs}) COLLATE {$info->co}";
    }

    /**
     * Set Search orWhere for free text search: all the referenced records that match, not only the first.
     *
     * @param \Illuminate\Database\Eloquent\Builder<CustomValue> $query
     * @param string $mark
     * @param string $value
     * @param string|null $q
     * @return $this
     */
    public function setSearchOrWhere(&$query, $mark, $value, $q)
    {
        $ids = $this->getSearchTargetIdsQuery($q);
        if (is_null($ids)) {
            return parent::setSearchOrWhere($query, $mark, $value, $q);
        }
        // the search of the list puts every column in one condition with OR: no index is used there anyway, and the
        // value is compared with the ids as numbers, as before ("1.0", "01" found)
        $query->orWhereIn(ColumnQueryKey::index($this->custom_column)->expression(), $ids);
        return $this;
    }

    public function isMultipleEnabled()
    {
        return $this->isMultipleEnabledTrait();
    }
    // @phpstan-ignore-next-line
    protected function getFilterFieldClass()
    {
        if ($this->isMultipleEnabled()) {
            return Field\MultipleSelect::class;
        } else {
            return Field\Select::class;
        }
    }


    /**
     * Set Custom Column Option Form. Using laravel-admin form option
     * https://laravel-admin.org/docs/#/en/model-form-fields
     *
     * @param Form $form
     * @return void
     */
    public function setCustomColumnOptionForm(&$form)
    {
        $this->setCustomColumnOptionFormSelectTable($form);

        $form->switchbool('quickadd_enabled', exmtrans("custom_column.options.quickadd_enabled"))
            ->help(exmtrans("custom_column.help.quickadd_enabled"))
            ->default('0');
    }


    // @phpstan-ignore-next-line
    protected function setCustomColumnOptionFormSelectTable(&$form, ?string $user_org = null)
    {
        $id = request()->route('id');
        $column_type = isset($id) ? CustomColumn::getEloquent($id)->column_type : null;
        // define select-target table

        if (is_nullorempty($user_org)) {
            if (!isset($id)) {
                $form->select('select_target_table', exmtrans("custom_column.options.select_target_table"))
                ->help(exmtrans("custom_column.help.select_target_table"))
                ->required()
                ->options(function ($select_table) {
                    $options = CustomTable::filterList()->whereNotIn('table_name', [SystemTableName::USER, SystemTableName::ORGANIZATION])->pluck('table_view_name', 'id')->toArray();
                    return $options;
                })
                ->attribute([
                    'data-linkage' => json_encode([
                        'options_select_import_column_id' => [
                            'url' => admin_url('webapi/table/indexcolumns'),
                            'text' => 'column_view_name',
                        ],
                        'options_select_export_column_id' => [
                            'url' => admin_url('webapi/table/columns'),
                            'text' => 'column_view_name',
                        ],
                        'options_select_target_view' => [
                            'url' => admin_url('webapi/table/filterviews'),
                            'text' => 'view_view_name',
                        ]
                    ]),
                ]);
            } else {
                // if already set, display only
                $form->display('select_target_table', exmtrans("custom_column.options.select_target_table"))
                    ->displayText(function ($val) {
                        if (!isset($val)) {
                            return $val;
                        }
                        $custom_table = CustomTable::getEloquent($val);
                        if (!isset($custom_table)) {
                            return null;
                        }
                        return $custom_table->table_view_name;
                    });
                $form->hidden('select_target_table');
            }
        }

        // define select-target table view
        $form->select('select_target_view', exmtrans("custom_column.options.select_target_view"))
            ->help(exmtrans("custom_column.help.select_target_view"))
            ->options(function ($value, $field) use ($column_type) {
                if (is_nullorempty($field)) {
                    return [];
                }

                // check $value or $field->data()
                $custom_table = null;
                if (isset($value)) {
                    $custom_view = CustomView::getEloquent($value);
                    $custom_table = $custom_view ? $custom_view->custom_table : null;
                } elseif (!is_nullorempty($field->data())) {
                    $custom_table = CustomTable::getEloquent(array_get($field->data(), 'select_target_table'));
                }

                if (!isset($custom_table)) {
                    if (!ColumnType::isUserOrganization($column_type)) {
                        return [];
                    }
                    $custom_table = CustomTable::getEloquent($column_type);
                }

                if (!isset($custom_table)) {
                    return [];
                }

                return CustomTable::getEloquent($custom_table)->custom_views
                    ->filter(function ($value) {
                        return array_get($value, 'view_kind_type') == ViewKindType::FILTER;
                    })->pluck('view_view_name', 'id');
            });

        $custom_table = $this->custom_table;
        $manual_url = getManualUrl('data_import_export?id=' . \Exment::getManualAnchor('custom_column.help.select_import_column_id_key'));
        $form->select('select_import_column_id', exmtrans("custom_column.options.select_import_column_id"))
            ->help(exmtrans("custom_column.help.select_import_column_id", $manual_url))
            ->options(function ($select_table, $field) use ($id, $custom_table, $user_org) {
                return SelectTable::getImportExportColumnSelect($custom_table, $select_table, $field, $id, $user_org);
            });

        $form->select('select_export_column_id', exmtrans("custom_column.options.select_export_column_id"))
            ->help(exmtrans("custom_column.help.select_export_column_id"))
            ->options(function ($select_table, $field) use ($id, $custom_table, $user_org) {
                return SelectTable::getImportExportColumnSelect($custom_table, $select_table, $field, $id, $user_org, false);
            });

        $form->switchbool('select_load_ajax', exmtrans("custom_column.options.select_load_ajax"))
            ->help(exmtrans("custom_column.help.select_load_ajax", config('exment.select_table_limit_count', 100)))
            ->default("0");

        // enable multiple
        $form->switchbool('multiple_enabled', exmtrans("custom_column.options.multiple_enabled"))
            ->help($this->multipleToSingleHelp());
    }


    /**
     * Get import export select list
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    protected static function getImportExportColumnSelect($custom_table, $value, $field, $id, $column_type, $isImport = true)
    {
        if (is_nullorempty($field)) {
            return [];
        }

        // whether column_type is user or org
        if (!is_null(old('column_type'))) {
            $model = CustomColumn::getEloquent(old('column_type'), $custom_table);
        // @phpstan-ignore-next-line
        } elseif (isset($id) || old('column_type')) {
            $model = CustomColumn::getEloquent($id);
        }
        if (isset($model)) {
            $column_type = $model->column_type;
        }
        if (isset($column_type) && in_array($column_type, [ColumnType::USER, ColumnType::ORGANIZATION])) {
            return CustomTable::getEloquent($column_type)->getColumnsSelectOptions([
                'index_enabled_only' => $isImport,
                'include_system' => false,
            ]) ?? [];
        }

        // get seletct target table
        if (isset($value)) {
            $custom_column = CustomColumn::getEloquent($value);
            $custom_table = $custom_column ? CustomTable::getEloquent($custom_column) : null;
        } elseif (!is_nullorempty($field->data())) {
            $custom_table = CustomTable::getEloquent(array_get($field->data(), 'select_target_table'));
        }
        if (!isset($custom_table)) {
            return [];
        }

        return $custom_table->getColumnsSelectOptions([
            'index_enabled_only' => $isImport,
            'include_system' => false,
        ]) ?? [];
    }
}
