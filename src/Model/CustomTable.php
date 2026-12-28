<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Database\Eloquent\ExtendedBuilder;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\ValidateCalledType;
use Exceedone\Exment\Services\Lookup\InvoiceCheck;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Enums\SearchType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ConditionTypeDetail;
use Exceedone\Exment\Enums\ErrorCode;
use Exceedone\Exment\Enums\FormActionType;
use Exceedone\Exment\Enums\MultisettingType;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\ValueType;
use Exceedone\Exment\Enums\ShowPositionType;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Revisionable\Revision;
use Exceedone\Exment\Services\AuthUserOrgHelper;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\FormHelper;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\ImportUniqueCheckIndex;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\ImportValidationDescriptors;
use Exceedone\Exment\Services\Storage\ReferenceId;
use Exceedone\Exment\Services\Storage\KeyLookup;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Validator\EmptyRule;
use Exceedone\Exment\Validator\CustomValueRule;
use Exceedone\Exment\ColumnItems\WorkflowItem;
use ExmentAdminCore\Admin\Facades\Admin;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Validator\ExmentCustomValidator;
use Exception;
use Exceedone\Exment\Model\File as ExmentFile;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Request;

/**
 * Custom Table Class
 *
 * @phpstan-consistent-constructor
 * @property mixed $suuid
 * @property mixed $table_name
 * @property mixed $system_flg
 * @property mixed $showlist_flg
 * @property mixed $table_view_name
 * @property mixed $options
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomColumn> $custom_columns
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomColumn> $custom_columns_cache
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomView> $custom_views
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomForm> $custom_forms
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomCopy> $from_custom_copies
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomCopy> $to_custom_copies
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomFormBlock> $custom_form_block_target_tables
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomOperation> $operations
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomFormPriority> $custom_form_priorities
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomColumnMulti> $table_labels
 * @method static int count($columns = '*')
 * @method static ExtendedBuilder orderBy($column, $direction = 'asc')
 * @method static ExtendedBuilder whereNotIn($column, $values, $boolean = 'and')
 * @method static ExtendedBuilder join($table, $first, $operator = null, $second = null, $type = 'inner', $where = false)
 * @method static ExtendedBuilder create(array<mixed> $attributes = [])
 */
class CustomTable extends ModelBase implements Interfaces\TemplateImporterInterface
{
    use Traits\UseRequestSessionTrait;
    use Traits\ClearCacheTrait;
    use Traits\DatabaseJsonOptionTrait;
    use Traits\AutoSUuidTrait;
    use Traits\TemplateTrait;
    use Traits\ColumnOptionQueryTrait;
    use Traits\NameLocalesTrait;

    /** the names in the other languages, read only for the API (ISS02859) */
    protected $appends = ['name_locales'];

    protected $casts = ['options' => 'json'];

    /**
     * The name in the language of the user, when one is given for it (ISS02859): the
     * stored name otherwise, and always on the pages and in the code that edit or export it
     * (NameLocales).
     *
     * @param mixed $value the stored name
     * @return mixed
     */
    public function getTableViewNameAttribute($value)
    {
        $options = $this->getAttributeValue('options');
        return \Exceedone\Exment\Services\NameLocales::pick(is_array($options) ? $options : null, $value);
    }

    /**
     * The description in the language of the user, when a template gave it (TemplateNames): the
     * stored one otherwise, and always on the pages and in the code that edit or export it.
     *
     * @param mixed $value the stored description
     * @return mixed
     */
    public function getDescriptionAttribute($value)
    {
        $options = $this->getAttributeValue('options');
        return \Exceedone\Exment\Services\NameLocales::pickField(is_array($options) ? $options : null, 'description', $value);
    }
    // storage_*: hybrid storage metadata, changed only by Services\Storage\TableStorage
    // (compare-and-set), never by the table form, copy or template import (=> 'json' default)
    protected $guarded = ['id', 'suuid', 'system_flg', 'storage_mode', 'storage_state', 'storage_generation'];


    // @phpstan-ignore-next-line
    public static $templateItems = [
        // storage_*: per-installation storage metadata; neither exported nor imported (the import
        // assigns attributes directly, bypassing $guarded) - an imported table is JSON
        // options.created_by_plugin: the plugin that created the table on this site (PluginTableStorage), not exported
        // options.ai_access: the administrator of each site opens its tables to AI; a template never does
        'excepts' => ['suuid', 'name_locales', 'storage_mode', 'storage_state', 'storage_generation', 'options.created_by_plugin', 'options.' . \Exceedone\Exment\Services\Ai\AiDataFilter::TABLE_OPTION],
        'uniqueKeys' => ['table_name'],
        'langs' => [
            'keys' => ['table_name'],
            'values' => ['table_view_name', 'description'],
        ],
        'children' =>[
            'custom_columns' => CustomColumn::class,
            'custom_column_multisettings' => CustomColumnMulti::class,
        ],
        'ignoreImportChildren' => ['custom_columns', 'custom_column_multisettings'],
    ];

    /**
     * Table option keys that reference CustomForm IDs and their exported suuid keys.
     *
     * @var array<int, string>
     */
    protected static $templateFormOptionMap = [
        'form_after_read',
        'form_after_create_jan_code',
        'form_after_read_jan_code',
    ];

    /**
     * Getted custom columns. if call attributes "custom_columns_cache", already called, return this value.
     */

    // @phpstan-ignore-next-line
    protected $cached_custom_columns = [];


    /**
     * @return HasMany<CustomColumn, $this>
     */
    public function custom_columns(): HasMany
    {
        return $this->hasMany(CustomColumn::class, 'custom_table_id');
    }


    /**
     * @return HasMany<CustomView, $this>
     */
    public function custom_views(): HasMany
    {
        return $this->hasMany(CustomView::class, 'custom_table_id')
            ->orderBy('view_type')
            ->orderBy('id');
    }


    /**
     * @return HasMany<CustomForm, $this>
     */
    public function custom_forms(): HasMany
    {
        return $this->hasMany(CustomForm::class, 'custom_table_id');
    }


    /**
     * @return HasMany<CustomOperation, $this>
     */
    public function custom_operations(): HasMany
    {
        return $this->hasMany(CustomOperation::class, 'custom_table_id');
    }


    /**
     * @return HasMany<CustomRelation, $this>
     */
    public function custom_relations(): HasMany
    {
        return $this->hasMany(CustomRelation::class, 'parent_custom_table_id');
    }


    /**
     * @return HasMany<CustomRelation, $this>
     */
    public function child_custom_relations(): HasMany
    {
        return $this->hasMany(CustomRelation::class, 'child_custom_table_id');
    }


    /**
     * @return HasMany<CustomCopy, $this>
     */
    public function from_custom_copies(): HasMany
    {
        return $this->hasMany(CustomCopy::class, 'from_custom_table_id');
    }


    /**
     * @return HasMany<CustomCopy, $this>
     */
    public function to_custom_copies(): HasMany
    {
        return $this->hasMany(CustomCopy::class, 'to_custom_table_id');
    }


    /**
     * @return HasMany<Notify, $this>
     */
    public function notifies(): HasMany
    {
        return $this->hasMany(Notify::class, 'target_id')
            ->whereIn('notify_trigger', NotifyTrigger::CUSTOM_TABLES())
            ->where('active_flg', 1);
    }

    /**
     * @return HasMany<Notify, $this>
     */
    public function notify_all()
    {
        return $this->hasMany(Notify::class, 'target_id')
            ->whereIn('notify_trigger', NotifyTrigger::CUSTOM_TABLES());
}


    /**
     * @return HasMany<CustomOperation, $this>
     */
    public function operations(): HasMany
    {
        return $this->hasMany(CustomOperation::class, 'custom_table_id');
    }


    /**
     * @return HasMany<CustomFormBlock, $this>
     */
    public function custom_form_block_target_tables(): HasMany
    {
        return $this->hasMany(CustomFormBlock::class, 'form_block_target_table_id');
    }


    /**
     * @return HasMany<CustomColumnMulti, $this>
     */
    public function custom_column_multisettings(): HasMany
    {
        return $this->hasMany(CustomColumnMulti::class, 'custom_table_id');
    }


    /**
     * @return HasManyThrough<CustomFormPriority, CustomForm, $this>
     */
    public function custom_form_priorities(): HasManyThrough
    {
        return $this->hasManyThrough(CustomFormPriority::class, CustomForm::class, 'custom_table_id', 'custom_form_id');
    }


    /**
     * @return HasMany<WorkflowTable, $this>
     */
    public function workflow_tables(): HasMany
    {
        return $this->hasMany(WorkflowTable::class, 'custom_table_id');
    }


    /**
     * @return HasMany<CustomColumnMulti, $this>
     */
    public function multi_uniques(): HasMany
    {
        return $this->hasMany(CustomColumnMulti::class, 'custom_table_id')
            ->where('multisetting_type', MultisettingType::MULTI_UNIQUES);
    }


    /**
     * @return HasMany<CustomColumnMulti, $this>
     */
    public function table_labels(): HasMany
    {
        return $this->hasMany(CustomColumnMulti::class, 'custom_table_id')
            ->where('multisetting_type', MultisettingType::TABLE_LABELS);
    }


    /**
     * @return HasMany<CustomColumnMulti, $this>
     */
    public function compare_columns(): HasMany
    {
        return $this->hasMany(CustomColumnMulti::class, 'custom_table_id')
            ->where('multisetting_type', MultisettingType::COMPARE_COLUMNS);
    }


    /**
     * @return HasMany<CustomColumnMulti, $this>
     */
    public function share_settings(): HasMany
    {
        return $this->hasMany(CustomColumnMulti::class, 'custom_table_id')
            ->where('multisetting_type', MultisettingType::SHARE_SETTINGS);
    }

    /**
     * Whether this model disables delete
     *
     * @return boolean if true, cannot delete.
     */
    public function getDisabledDeleteAttribute()
    {
        if (boolval($this->system_flg)) {
            return true;
        }
        return !empty(self::validateDestroy($this->id));
    }

    /**
     * check if target id table can be deleted
     * @param int|string $id
     * @return array [boolean, string] status, error message.
     */

    // @phpstan-ignore-next-line
    public static function validateDestroy($id)
    {
        // check select_table
        $child_count = CustomRelation::where('parent_custom_table_id', $id)
            ->count();

        if ($child_count > 0) {
            return [
                'status'  => false,
                'message' => exmtrans('custom_value.help.relation_error'),
            ];
        }
        // check select_table
        $column_count = CustomColumn::whereIn('options->select_target_table', [strval($id), intval($id)])
            ->where('custom_table_id', '<>', $id)
            ->count();

        if ($column_count > 0) {
            return [
                'status'  => false,
                'message' => exmtrans('custom_value.help.reference_error'),
            ];
        }
        return [];
    }

    /**
     * get Custom columns using cache
     *
     * @return \Illuminate\Support\Collection<int, CustomColumn>
     */
    public function getCustomColumnsCacheAttribute()
    {
        if (!empty($this->cached_custom_columns)) {
            return $this->cached_custom_columns;
        }

        $this->cached_custom_columns = $this->hasManyCache(CustomColumn::class, 'custom_table_id');
        return $this->cached_custom_columns;
    }


    /**
     * Get Filterd type columns.
     *
     * @param string|array|Collection $column_types
     * @return Collection
     */

    // @phpstan-ignore-next-line
    public function getFilteredTypeColumns($column_types)
    {
        return $this->custom_columns_cache->filter(function (CustomColumn $custom_column) use ($column_types) {
            if (is_string($column_types)) {
                $column_types = [$column_types];
            }
            foreach ($column_types as $column_type) {
                if (isMatchString($column_type, $custom_column->column_type)) {
                    return true;
                }
            }

            return false;
        });
    }


    /**
     * Get Columns where select_target_table's id is this table.
     */

    // @phpstan-ignore-next-line
    public function getSelectedItems()
    {
        return CustomColumn::where('options->select_target_table', $this->id)
            ->get();
    }


    // @phpstan-ignore-next-line
    public function scopeSearchEnabled($query)
    {
        return $query->whereIn('options->search_enabled', [1, "1", true]);
    }


    // @phpstan-ignore-next-line
    public function getSelectTables()
    {
        $list = $this->custom_columns_cache->mapWithKeys(function ($item) {
            $key = $item->getIndexColumnName();
            $select_target_table = $item->select_target_table;
            return [$key => (!is_null($select_target_table) ? $select_target_table->id : null)];
        });
        $list = $list->filter()->toArray();
        return $list;
    }

    /**
     * Get priority form using condition
     *
     * @param int|string $id
     * @return CustomForm $custom_form
     */
    public function getPriorityForm($id = null)
    {
        // get request
        $request = request();
        if (!is_null($request->input('formid'))) {
            $suuid = $request->input('formid');
            // if query has form id, set form.
            return CustomForm::findBySuuid($suuid);
        }

        $custom_value = $this->getValueModel($id);
        if (isset($custom_value)) {
            $custom_form_priorities = $this->custom_form_priorities->sortBy('order');
            foreach ($custom_form_priorities as $custom_form_priority) {
                /** @var CustomFormPriority $custom_form_priority */
                if ($custom_form_priority->isMatchCondition($custom_value)) {
                    return $custom_form_priority->custom_form;
                }
            }
        }
        return CustomForm::getDefault($this);
    }

    /**
     * Get custom columns, filtering "references" "users" "organizations", in this table.
     * Value is custom column.
     * Filter is select_target_table
     *
     * @param int|string|CustomTable|null $select_target_table if filter select target table, set value.
     * @param bool $skipSelf if true, skip column for relation target is self.
     * @return Collection
     */

    // @phpstan-ignore-next-line
    public function getSelectTableColumns($select_target_table = null, bool $skipSelf = false)
    {
        return $this->custom_columns_cache->filter(function ($custom_column) use ($skipSelf, $select_target_table) {
            if (!ColumnType::isSelectTable($custom_column->column_type)) {
                return false;
            }

            $custom_column_target_table = $custom_column->select_target_table;
            if (!isset($custom_column_target_table)) {
                return false;
            }
            // skip if $this->custom_table_id and $this->id (Self relation), return false.
            if ($skipSelf && isMatchString($custom_column_target_table->id, $this->id)) {
                return false;
            }

            // if not filter, return true.
            if (is_null($select_target_table)) {
                return true;
            }
            // filtering select_target_table if set
            $select_target_table = CustomTable::getEloquent($select_target_table);
            if (!isset($select_target_table)) {
                return false;
            }

            return $select_target_table->id == $custom_column_target_table->id;
        });
    }

    /**
     * Get Label Columns.
     *
        * @return Collection<int, CustomColumnMulti>|string
     */
    public function getLabelColumns()
    {
        $key = 'custom_table_use_label_flg_' . $this->table_name;
        return System::requestSession($key, function () {
            $table_label_format = $this->getOption('table_label_format');
            if (boolval(config('exment.expart_mode', false)) && isset($table_label_format)) {
                return $table_label_format;
            }
            $labelColumns = CustomColumnMulti::allRecords(function ($labelColumn) {
                return $labelColumn->custom_table_id == $this->id
                    && $labelColumn->multisetting_type == MultisettingType::TABLE_LABELS;
            }, false);
            return $labelColumns->values();
        });
    }

    /**
     * Get key-value items.
     * Key is column index name.
     * Value is select_target_table's table id.
     *
     * @return array
     */

    // @phpstan-ignore-next-line
    public function getSelectedTables()
    {
        return $this->getSelectedTableColumns()->mapWithKeys(function ($custom_column, $key) {
            return [$key => $custom_column->custom_table_id];
        })->toArray();
    }

    /**
     * Get key-value items.
     * Key is column index name.
     * Value is custom column.
     * *Ignore self selection*
     *
     * @param bool $skipSelf if true, skip column for relation target is self.
     * @return Collection
     */

    // @phpstan-ignore-next-line
    public function getSelectedTableColumns(bool $skipSelf = true, bool $index_enabled_only = false)
    {
        return CustomColumn::allRecords(function ($custom_column) use ($skipSelf, $index_enabled_only) {
            if (!ColumnType::isSelectTable($custom_column->column_type)) {
                return false;
            }
            if ($index_enabled_only && !$custom_column->index_enabled) {
                return false;
            }
            // skip if $this->custom_table_id and $this->id (Self relation), return false.
            if ($skipSelf && isMatchString($custom_column->custom_table_id, $this->id)) {
                return false;
            }

            $select_target_table = $custom_column->select_target_table;
            return !empty($select_target_table) && isMatchString($select_target_table->id, $this->id);
        })->mapWithKeys(function ($custom_column) {
            $key = $custom_column->getIndexColumnName();
            return [$key => $custom_column];
        })->filter();
    }


    /**
     * Get unique keys. Contains simple and multiple column settings
     *
     * @return \Illuminate\Support\Collection
     */

    // @phpstan-ignore-next-line
    protected function getUniqueColumns()
    {
        $results = collect();
        // First, single column setting ----------------------------------------------------
        $this->custom_columns_cache->filter(function ($custom_column) {
            return boolval(array_get($custom_column->options, 'unique')) && !boolval(array_get($custom_column->options, 'multiple_enabled'));
        })->each(function ($custom_column) use ($results) {
            $results->push([
                // set as "unique1" array
                'unique1' => $custom_column,
            ]);
        });

        // second, multi column setting ----------------------------------------------------
        CustomColumnMulti::allRecords(function ($val) {
            if (array_get($val, 'custom_table_id') != $this->id) {
                return false;
            }

            if ($val->multisetting_type != MultisettingType::MULTI_UNIQUES) {
                return false;
            }

            return true;
        }, false)->each(function ($custom_column_multi) use ($results) {
            $i = [];
            foreach ([1,2,3] as $key) {
                $value = $custom_column_multi->{"unique{$key}"};
                if (is_nullorempty($value)) {
                    continue;
                }
                $custom_column = $value;
                if ($value != SystemColumn::PARENT_ID) {
                    $custom_column = CustomColumn::getEloquent($value);
                    if (boolval(array_get($custom_column->options, 'multiple_enabled'))) {
                        return;
                    }
                }
                $i["unique{$key}"] = $custom_column;
            }

            if (is_nullorempty($i)) {
                return;
            }

            $results->push($i);
        });

        return $results;
    }


    // @phpstan-ignore-next-line
    public function getCompareColumns()
    {
        return CustomColumnMulti::allRecords(function ($val) {
            if (array_get($val, 'custom_table_id') != $this->id) {
                return false;
            }

            if ($val->multisetting_type != MultisettingType::COMPARE_COLUMNS) {
                return false;
            }

            return true;
        }, false);
    }


    /**
     * Delete children items
     */

    // @phpstan-ignore-next-line
    public function deletingChildren()
    {
        foreach ($this->custom_columns as $item) {
            $item->deletingChildren();
        }
        foreach ($this->custom_forms as $item) {
            $item->deletingChildren();
        }
        foreach ($this->custom_views()->withoutGlobalScope('showableViews')->get() as $item) {
            $item->deletingChildren();
        }
        foreach ($this->from_custom_copies as $item) {
            $item->deletingChildren();
        }
        foreach ($this->to_custom_copies as $item) {
            $item->deletingChildren();
        }
        foreach ($this->custom_form_block_target_tables as $item) {
            $item->deletingChildren();
        }
        foreach ($this->operations as $item) {
            $item->deletingChildren();
        }

        /** @var WorkflowValue $item */
        foreach (WorkflowValue::where('morph_type', $this->table_name)->get() as $item) {
            $item->deletingChildren();
            $item->delete();
        }

        // the task list marks of this table's records, of every user: nothing reads them once the
        // table is gone, and a later table given the same id would inherit them.
        // Guarded by hasTable(): migrate:reset rolls migrations back newest-first, so the
        // 2026_07_01 workflow_task_reads table is already dropped when an older migration
        // (e.g. 2026_06_29 line_flex_template) deletes its custom table through this hook.
        $readsTable = (new WorkflowTaskRead())->getTable();
        if (\Illuminate\Support\Facades\Schema::hasTable($readsTable)) {
            WorkflowTaskRead::withoutGlobalScopes()
                ->where('custom_table_id', $this->id)
                ->delete();
        }
    }

    protected static function boot()
    {
        parent::boot();

        // add default order
        static::addGlobalScope(new OrderScope('order'));

        static::saving(function ($model) {
            // the name becomes a table name in SQL; a template or an import
            // saves without the screen's check, so a new or changed name is checked here
            if ($model->isDirty('table_name') && !preg_match('/\A[a-zA-Z0-9_-]+\z/', (string)$model->table_name)) {
                throw new \InvalidArgumentException('Invalid table name: ' . json_encode((string)$model->table_name));
            }
            // the description changed: its texts of the other languages were for the old one
            if ($model->exists && $model->isDirty('description')) {
                $options = $model->options;
                if (is_array($options)) {
                    $model->options = \Exceedone\Exment\Services\NameLocales::forgetOld($model->getOriginal('options'), $options, 'description', $model->getRawOriginal('description'), $model->getAttributes()['description'] ?? null);
                }
            }
            $model->prepareJson('options');
            // what an AI is given of the table: chosen by a system administrator only
            \Exceedone\Exment\Services\Ai\AiDataFilter::keepTableLevel($model);
        });

        // a new table to be made physical: inserted closed to its data until it is initialized (NewTableStorage::claimNewRows)
        static::creating(function ($model) {
            \Exceedone\Exment\Services\Storage\NewTableStorage::creatingRow($model);
        });
        static::created(function ($model) {
            \Exceedone\Exment\Services\Storage\NewTableStorage::createdRow($model);
        });

        // delete event
        static::deleting(function ($model) {
            // Delete items
            $model->deletingChildren();

            $model->workflow_tables()->delete();
            $model->custom_form_block_target_tables()->delete();
            $model->child_custom_relations()->delete();
            $model->custom_views()->withoutGlobalScope('showableViews')->delete();
            $model->custom_forms()->delete();
            $model->custom_columns()->delete();
            $model->custom_relations()->delete();
            $model->from_custom_copies()->delete();
            $model->to_custom_copies()->delete();
            $model->operations()->delete();
            $model->notify_all()->delete();

            // delete items
            Menu::where('menu_type', MenuType::TABLE)->where('menu_target', $model->id)->delete();
            Revision::where('revisionable_type', $model->table_name)->delete();

            // delete custom values table
            $model->dropTable();
        });
    }

    /**
     * validation custom_value using each column setting.
     * *If use this function, Please check appendMessages.
     *
     * @param array $value input value
     * @param ?CustomValue $custom_value matched custom_value
     * @return mixed
     */

    // @phpstan-ignore-next-line
    public function validateValue($value, $custom_value = null, array $options = [])
    {
        $options = array_merge([
            'systemColumn' => false,  // whether checking system column
            'column_name_prefix' => null,  // appending error key's prefix, and value prefix
            'appendKeyName' => true, // whether appending key name if eror
            'checkCustomValueExists' => true, // whether checking require custom column
            'checkUnnecessaryColumn' => false, // check unnecessaly column contains
            'asApi' => false, // calling as api
            'appendErrorAllColumn' => false, // if error, append error message for all column
            'validateLock' => true, // whether validate update lock
            'calledType' => null, // Whether this validation is called.
            'validationDescriptors' => null, // (import) ImportValidationDescriptors. If set, immutable rule descriptors are reused between rows.
            'batch' => false, // one of many records saved together (an import, a save of many by the API)
        ], $options);
        $systemColumn = $options['systemColumn'];
        $column_name_prefix = $options['column_name_prefix'];
        $appendKeyName = $options['appendKeyName'];
        $checkCustomValueExists = $options['checkCustomValueExists'];
        $checkUnnecessaryColumn = $options['checkUnnecessaryColumn'];
        $asApi = $options['asApi'];
        $appendErrorAllColumn = $options['appendErrorAllColumn'];
        $validateLock = $options['validateLock'];


        // set required column's name for validation.
        $this->setColumnsName($value, $custom_value, $options);

        // get rules for validation (in a batch save, the rules do not ask the Web-APIs for each record)
        if (boolval($options['batch']) || $options['calledType'] === ValidateCalledType::IMPORT) {
            $rules = InvoiceCheck::batch(function () use ($value, $custom_value, $options) {
                return $this->getValidateRules($value, $custom_value, $options);
            });
        } else {
            $rules = $this->getValidateRules($value, $custom_value, $options);
        }

        // get custom attributes
        if ($options['validationDescriptors'] instanceof ImportValidationDescriptors) {
            $customAttributes = $options['validationDescriptors']->customAttributes($this, $systemColumn, $column_name_prefix, $appendKeyName);
        } else {
            $customAttributes = $this->getValidateCustomAttributes($systemColumn, $column_name_prefix, $appendKeyName);
        }

        // execute validation
        /** @var ExmentCustomValidator $validator */
        $validator = \Validator::make(array_dot_reverse($value), $rules, [], $customAttributes);

        $errors = $this->validatorUniques($value, $custom_value, $options);

        $errors = array_merge(
            $this->validatorUnnecessaryColumn($value, $options),
            $errors
        );

        $errors = array_merge(
            $this->validatorCompareColumns($value, $custom_value, $options),
            $errors
        );

        $errors = array_merge(
            $this->validatorPlugin($value, $custom_value, ['called_type' => $options['calledType']]),
            $errors
        );

        // demo mode: the login ID of a user who can log in stays
        $errors = array_merge(
            DemoMode::userLoginErrors($this, $value, $custom_value, $options),
            $errors
        );

        // an encrypted column given a masked value that is not the one it has (ISS00148)
        $errors = array_merge(
            \Exceedone\Exment\Services\Encryption\EncryptedColumns::maskErrors($this, $value, $custom_value, $options),
            $errors
        );

        // a parent that has its one child already (a relation of one child per parent, ISS02875)
        $errors = array_merge(
            \Exceedone\Exment\Services\Relation\OneChild::childErrors($this, (array) $value, $custom_value, $options),
            $errors
        );

        if ($validateLock) {
            $errors = array_merge(
                $this->validatorLock($value, $custom_value, $asApi),
                $errors
            );
        }

        if (count($errors) > 0) {
            $validator->appendMessages($errors);
        }

        return $validator;
    }

    /**
     * get validation custom attribute
     */

    // @phpstan-ignore-next-line
    public function getValidateCustomAttributes($systemColumn = false, $column_name_prefix = null, $appendKeyName = true)
    {
        $customAttributes = [];

        foreach ($this->custom_columns_cache as $custom_column) {
            $customAttributes[$column_name_prefix . $custom_column->column_name] = "{$custom_column->column_view_name}" . ($appendKeyName ? "({$custom_column->column_name})" : "");

            if ($systemColumn) {
                $rules = [
                    'id',
                    'parent_id',
                    'parent_type',
                    'suuid',
                    'created_at',
                    'updated_at',
                    'deleted_at',
                ];

                foreach ($rules as $rule) {
                    $customAttributes[$rule] = exmtrans("common.$rule") . ($appendKeyName ? "($rule)" : "");
                }
            }
        }

        return $customAttributes;
    }

    /**
     * Set required column
     *
     * @param array $value
     * @param CustomValue|null $custom_value
     * @param array $options
     * @return void
     */

    // @phpstan-ignore-next-line
    protected function setColumnsName(&$value, ?CustomValue $custom_value = null, array $options = [])
    {
        $options = array_merge([
            'column_name_prefix' => null,  // appending error key's prefix, and value prefix
            'checkCustomValueExists' => true, // whether checking require custom column
        ], $options);

        if (!boolval($options['checkCustomValueExists'])) {
            return;
        }
        $column_name_prefix = $options['column_name_prefix'];

        foreach ($this->custom_columns_cache as $custom_column) {
            if (!$custom_column->required) {
                continue;
            }

            // if not contains $value[$custom_column->column_name], set as null.
            // if not set, we cannot validate null check because $field->getValidator returns false.
            $isNew = (is_null($custom_value) || !$custom_value->exists);
            if ($isNew && !array_has($value, $column_name_prefix.$custom_column->column_name)) {
                array_set($value, $column_name_prefix.$custom_column->column_name, null);
            }
        }
    }

    /**
     * get validation rules
     */

    // @phpstan-ignore-next-line
    public function getValidateRules($value, $custom_value = null, array $options = [])
    {
        $options = array_merge([
            'systemColumn' => false,  // whether checking system column
            'column_name_prefix' => null,  // appending error key's prefix, and value prefix
            'appendKeyName' => true, // whether appending key name if eror
            'checkCustomValueExists' => true, // whether checking require custom column
            'validationDescriptors' => null, // (import) ImportValidationDescriptors
        ], $options);
        $systemColumn = $options['systemColumn'];
        $column_name_prefix = $options['column_name_prefix'];
        $appendKeyName = $options['appendKeyName'];
        $checkCustomValueExists = $options['checkCustomValueExists'];

        if ($options['validationDescriptors'] instanceof ImportValidationDescriptors) {
            return $this->getValidateRulesByDescriptors($options['validationDescriptors'], $value, $custom_value, $options);
        }

        // get fields for validation
        $rules = [];
        $fields = [];

        // get custom attributes
        $customAttributes = $this->getValidateCustomAttributes($systemColumn, $column_name_prefix, $appendKeyName);

        // set required column's name for validation.
        $this->setColumnsName($value, $custom_value, $options);

        foreach ($this->custom_columns_cache as $custom_column) {
            $fields[] = FormHelper::getFormField($this, $custom_column, $custom_value, null, $column_name_prefix, true);
        }

        // create parent type validation array
        if ($systemColumn) {
            $custom_relation_parent = CustomRelation::getRelationByChild($this, RelationType::ONE_TO_MANY);
            $custom_table_parent = ($custom_relation_parent ? $custom_relation_parent->parent_custom_table : null);

            if (!isset($custom_table_parent)) {
                $parent_id_rules = [new EmptyRule()];
            } elseif (!$checkCustomValueExists) {
                $parent_id_rules = ['nullable', 'numeric'];
            } else {
                $parent_id_rules = ['nullable', 'numeric', new CustomValueRule($custom_table_parent)];
            }
            $parent_type_rules = isset($custom_table_parent) ? ['nullable', "in:". $custom_table_parent->table_name] : [new EmptyRule()];

            // create common validate rules.
            $rules = array_merge([
                'id' => $this->getIdRules($options),
                'parent_id' => $parent_id_rules,
                'parent_type' => $parent_type_rules,
                'suuid' => ['nullable', 'regex:/^[a-z0-9]{20}$/'],
                'created_at' => ['nullable', 'date'],
                'updated_at' => ['nullable', 'date'],
                'deleted_at' => ['nullable', 'date'],
            ], $rules);
        }

        // foreach for field validation rules
        foreach ($fields as $field) {
            // get field validator
            $field_validator = $field->getValidator($value);
            if (!$field_validator) {
                continue;
            }
            // get field rules
            $field_rules = $field_validator->getRules($value);

            // merge rules
            $rules = array_merge($field_rules, $rules);
        }

        return $rules;
    }

    /**
     * Same result as getValidateRules(), reusing immutable per-column descriptors (import path, see ImportValidationDescriptors).
     * Columns that cannot be described are built per row exactly as getValidateRules() does.
     *
     * @param ImportValidationDescriptors $descriptors
     * @param array $value
     * @param CustomValue|null $custom_value
     * @param array $options
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function getValidateRulesByDescriptors(ImportValidationDescriptors $descriptors, $value, $custom_value, array $options)
    {
        $systemColumn = $options['systemColumn'];
        $column_name_prefix = $options['column_name_prefix'];
        $checkCustomValueExists = $options['checkCustomValueExists'];

        // set required column's name for validation.
        $this->setColumnsName($value, $custom_value, $options);

        $rules = [];

        // create parent type validation array
        if ($systemColumn) {
            $custom_table_parent = $descriptors->remember(
                $descriptors->key($this, 'parent_table'),
                function () {
                    $custom_relation_parent = CustomRelation::getRelationByChild($this, RelationType::ONE_TO_MANY);
                    return $custom_relation_parent ? $custom_relation_parent->parent_custom_table : null;
                }
            );

            if (!isset($custom_table_parent)) {
                $parent_id_rules = [new EmptyRule()];
            } elseif (!$checkCustomValueExists) {
                $parent_id_rules = ['nullable', 'numeric'];
            } else {
                $parent_id_rules = ['nullable', 'numeric', new CustomValueRule($custom_table_parent)];
            }
            $parent_type_rules = isset($custom_table_parent) ? ['nullable', "in:". $custom_table_parent->table_name] : [new EmptyRule()];

            // create common validate rules.
            $rules = array_merge([
                'id' => $this->getIdRules($options),
                'parent_id' => $parent_id_rules,
                'parent_type' => $parent_type_rules,
                'suuid' => ['nullable', 'regex:/^[a-z0-9]{20}$/'],
                'created_at' => ['nullable', 'date'],
                'updated_at' => ['nullable', 'date'],
                'deleted_at' => ['nullable', 'date'],
            ], $rules);
        }

        foreach ($descriptors->columns($this, $column_name_prefix) as $descriptor) {
            if (!is_null($descriptor['rules'])) {
                // the field has no validator when the key is missing from the input
                if (!Arr::has($value, $descriptor['key'])) {
                    continue;
                }
                $field_rules = ImportValidationDescriptors::freshRules($descriptor['rules']);
            } else {
                $field = FormHelper::getFormField($this, $descriptor['column'], $custom_value, null, $column_name_prefix, true);
                $field_validator = $field->getValidator($value);
                if (!$field_validator) {
                    continue;
                }
                $field_rules = $field_validator->getRules($value);
            }

            $rules = array_merge($field_rules, $rules);
        }

        return $rules;
    }

    /**
     * Validation whether input contains unnecessary column
     *
     * @param array $input
     * @return array error messages
     */

    // @phpstan-ignore-next-line
    public function validatorUnnecessaryColumn($input, array $options = [])
    {
        $options = array_merge([
            'column_name_prefix' => null,  // appending error key's prefix, and value prefix
            'checkUnnecessaryColumn' => false, // whether checking unnecessary custom column
        ], $options);

        if (!$options['checkUnnecessaryColumn']) {
            return [];
        }

        $errors = [];
        if( isset($input['value']) ) $input = $input['value'];

        $custom_column_names = $this->custom_columns_cache->map(function ($custom_column) {
            return $custom_column->column_name;
        });

        foreach ($input as $key => $value) {
            if (!$custom_column_names->contains($key)) {
                $errors[$options['column_name_prefix'] . $key][] = exmtrans('error.not_contains_column');
            }
        }

        return $errors;
    }


    /** @var array<string, array<string, mixed>> column id and its decimal places => value given => the form a save stores (uniqueForm) */
    protected static $uniqueForms = [];

    /**
     * A value of a unique column in the form a save stores it (CustomItem::savedForm): a number typed as "01" or "1,000" is
     * saved as "1" and "1000", so it is compared as that; so is the id of a reference; a date in another spelling (2026/01/12) as 2026-01-12
     * (storedDateForm()). Every other type: the value as it is.
     *
     * @param mixed $value
     * @return mixed
     */
    public function uniqueForm(CustomColumn $column, $value, ?CustomValue $custom_value = null)
    {
        if (!is_null($stored = $this->storedDateForm($column, $value))) {
            return $stored;
        }
        if (is_scalar($value) && ReferenceId::takesOne($column)) {
            return ReferenceId::of($value) ?? $value;
        }
        if (is_null($value) || !in_array((string)$column->column_type, [ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::CURRENCY], true)) {
            return $value;
        }
        $item = $column->column_item;
        if (!($item instanceof \Exceedone\Exment\ColumnItems\CustomItem)) {
            return $value;
        }
        if (!is_string($value) || $custom_value !== null) {
            return $item->savedForm($value, $custom_value);
        }
        // an import compares each row with the others: each text is worked out once
        $id = $column->id . ':' . json_encode($column->getOption('decimal_digit'));
        if (!isset(static::$uniqueForms[$id]) || count(static::$uniqueForms[$id]) > 50000) {
            static::$uniqueForms[$id] = [];
        }
        $key = 's' . $value;
        return static::$uniqueForms[$id][$key] ?? (static::$uniqueForms[$id][$key] = $item->savedForm($value));
    }

    /**
     * Validate unique single and multiple.
     *
     * @param array $input
     * @param CustomValue|null $custom_value
     * @param array $options
     * @return array
     */

    // @phpstan-ignore-next-line
    public function validatorUniques($input, ?CustomValue $custom_value = null, array $options = [])
    {
        $options = array_merge([
            'column_name_prefix' => null,  // appending error key's prefix, and value prefix
            'asApi' => false, // calling as api
            'addValue' => true, // add value. to column name
            'appendErrorAllColumn' => false, // if error, append error message for all column
            'uniqueCheckSiblings' => [], // unique validation Siblings. Please mremove myself values.
            'uniqueCheckIgnoreIds' => [], // ignore ids.
            'uniqueCheckIndex' => null, // (import) ImportUniqueCheckIndex. If set, siblings are checked by the index instead of 'uniqueCheckSiblings'.
            'uniqueCheckRowKey' => null, // (import) current row's key in 'uniqueCheckIndex'.
        ], $options);

        $errors = [];
        $prefix = $options['addValue'] ? 'value.' : '';

        // getting custom_table's unique columns(contains simgle, multiple)
        $unique_columns = $this->getUniqueColumns();

        if (is_nullorempty($unique_columns) || count($unique_columns) == 0) {
            return $errors;
        }

        foreach ($unique_columns as $unique_column) {
            // check input data
            if ($options['uniqueCheckIndex'] instanceof ImportUniqueCheckIndex) {
                list($is_duplicate, $column_keys) = $options['uniqueCheckIndex']->findDuplicate(
                    $this->getUniqueSiblingNames($unique_column, $prefix),
                    $input,
                    $options['uniqueCheckRowKey'],
                    function ($siblings) use ($input, $unique_column, $prefix) {
                        return $this->scanUniqueSiblings($siblings, $input, $unique_column, $prefix);
                    },
                    $this->getUniqueSiblingForms($unique_column, $prefix)
                );
            } else {
                list($is_duplicate, $column_keys) = $this->scanUniqueSiblings($options['uniqueCheckSiblings'], $input, $unique_column, $prefix);
            }

            if (!$is_duplicate) {
                $column_keys = [];
                // a record that keeps its values: only the same text is a duplicate, as before (another record may have
                // the number in another spelling already, and the other columns can still be changed)
                $unchanged = $this->keepsUniqueValues($unique_column, $input, $custom_value, $prefix);
                $query = \DB::table(getDBTableName($this->table_name));
                foreach ([1,2,3] as $key) {
                    if (is_null($column_id = array_get($unique_column, "unique{$key}"))) {
                        continue;
                    }

                    if ($column_id == SystemColumn::PARENT_ID) {
                        // get parent_id
                        $value = null;
                        if (array_has($input, SystemColumn::PARENT_ID)) {
                            $value = array_get($input, SystemColumn::PARENT_ID);
                        } elseif (isset($custom_value)) {
                            $value = $custom_value->{SystemColumn::PARENT_ID};
                        }
                        $query->where(SystemColumn::PARENT_ID, $value);

                        $column_keys[] = SystemColumn::PARENT_ID;

                    } else {

                        $column = CustomColumn::getEloquent($column_id);
                        if (is_null($column)) {
                            continue;
                        }
    
                        // get value
                        $value = null;
                        if (array_has($input, $prefix . $column->column_name)) {
                            $value = array_get($input, $prefix . $column->column_name);
                        } elseif (isset($custom_value)) {
                            $value = $custom_value->getValue($column->column_name, ValueType::PURE_VALUE);
                        }
                        if (is_array($value)) {
                            $value = json_encode(array_filter($value));
                        }
    
                        // as it will be saved ("01" is 1), and as it is given (a value a plugin stored so)
                        $key_name = $column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_UNIQUE);
                        $form = $this->uniqueForm($column, $value, $custom_value);
                        // a typed column has the number itself
                        $typed = str_contains($key_name, \Exceedone\Exment\Services\Storage\PhysicalNaming::STAGING_PREFIX);
                        // a number too large for the typed column is found where its text is kept
                        $kept = $typed && KeyLookup::whereNumberNotHeld($query, $column, $key_name, [$form, $value]);
                        if ($typed && $unchanged && ReferenceId::takesOne($column)) {
                            // as on a JSON table: a record with "1.0" beside one with "1" (from before) can still be saved
                            KeyLookup::whereSameText($query, $column, $key_name, $value);
                        } elseif (!$kept && ($typed || !$unchanged) && is_scalar($form) && strval($form) !== strval($value)) {
                            $query->whereIn($key_name, $typed ? [strval($form)] : [strval($form), strval($value)]);
                        } elseif (!$kept) {
                            $query->where($key_name, $value);
                        }
    
                        $column_keys[] = $column;
                    }
                }

                if (empty($column_keys)) {
                    continue;
                }

                // if all column's value is empty, continue.
                if (collect($column_keys)->filter(function ($column) use ($input, $prefix) {
                    if ($column == SystemColumn::PARENT_ID) {
                        $value = array_get($input, $column);
                    } else {
                        $value = array_get($input, $prefix . $column->column_name);
                    }
                    return !is_nullorempty($value);
                })->count() == 0) {
                    continue;
                }

                if (isset($custom_value) && isset($custom_value->id)) {
                    $query->where('id', '<>', $custom_value->id);
                }

                if (!empty($options['uniqueCheckIgnoreIds'])) {
                    $query->whereNotIn('id', $options['uniqueCheckIgnoreIds']);
                }

                $query->whereNull('deleted_at');

                $is_duplicate = $query->count() > 0;
            }

            if ($is_duplicate) {
                $errorTexts = collect($column_keys)->map(function ($column_key) {
                    if ($column_key == SystemColumn::PARENT_ID) {
                        return exmtrans("custom_relation.parent_custom_table");
                    } else {
                        return $column_key->column_view_name;
                    }
                });
                $errorText = implode(exmtrans('common.separate_word'), $errorTexts->toArray());

                // append error message
                foreach ($column_keys as $column_key) {
                    $errMsg = exmtrans('custom_value.help.multiple_uniques', $errorText);
                    if ($column_key == SystemColumn::PARENT_ID) {
                        $errors[$column_key] = [$errMsg];
                    } else {
                        $errors[$options['column_name_prefix'] . $column_key->column_name] = [$errMsg];
                    }
                    if (!$options['appendErrorAllColumn']) {
                        break;
                    }
                }
            }
        }
        return $errors;
    }

    /**
     * Whether a save gives a record the values of a unique definition it has already (the number written in another way
     * is the same).
     *
     * @param array<string, mixed> $unique_column
     * @param array<string, mixed> $input
     */
    protected function keepsUniqueValues($unique_column, $input, ?CustomValue $custom_value, string $prefix): bool
    {
        if (is_null($custom_value) || !$custom_value->exists) {
            return false;
        }
        foreach ([1,2,3] as $key) {
            if (is_null($column_id = array_get($unique_column, "unique{$key}"))) {
                continue;
            }
            if ($column_id == SystemColumn::PARENT_ID) {
                if (array_has($input, SystemColumn::PARENT_ID) && array_get($input, SystemColumn::PARENT_ID) != $custom_value->{SystemColumn::PARENT_ID}) {
                    return false;
                }
                continue;
            }
            $column = CustomColumn::getEloquent($column_id);
            if (is_null($column) || !array_has($input, $prefix . $column->column_name)) {
                continue;
            }
            $value = array_get($input, $prefix . $column->column_name);
            $stored = $custom_value->getValue($column->column_name, ValueType::PURE_VALUE);
            if ($value != $stored && $this->uniqueForm($column, $value) != $this->uniqueForm($column, $stored)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Get value names (e.g. "value.code", "parent_id") of the unique definition, in the same order and
     * with the same skipping rules as scanUniqueSiblings.
     *
     * @param array<string, mixed> $unique_column
     * @param string $prefix
     * @return array<int, string>
     */
    protected function getUniqueSiblingNames($unique_column, string $prefix): array
    {
        $names = [];
        foreach ([1,2,3] as $key) {
            if (is_null($column_id = array_get($unique_column, "unique{$key}"))) {
                continue;
            }
            if ($column_id == SystemColumn::PARENT_ID) {
                $names[] = SystemColumn::PARENT_ID;
                continue;
            }
            $column = CustomColumn::getEloquent($column_id);
            if (is_null($column)) {
                continue;
            }
            $names[] = $prefix . $column->column_name;
        }
        return $names;
    }

    /**
     * The number and date columns of the unique definition: value name => the form a save stores (uniqueForm).
     *
     * @param array<string, mixed> $unique_column
     * @param string $prefix
     * @return array<string, \Closure(mixed): mixed>
     */
    protected function getUniqueSiblingForms($unique_column, string $prefix): array
    {
        $forms = [];
        foreach ([1,2,3] as $key) {
            $column_id = array_get($unique_column, "unique{$key}");
            $column = is_null($column_id) || $column_id == SystemColumn::PARENT_ID ? null : CustomColumn::getEloquent($column_id);
            if ($column instanceof CustomColumn && (ReferenceId::takesOne($column) || in_array((string)$column->column_type, [ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::CURRENCY], true))) {
                $forms[$prefix . $column->column_name] = function ($value) use ($column) {
                    return $this->uniqueForm($column, $value);
                };
            } elseif ($column instanceof CustomColumn && in_array((string)$column->column_type, [ColumnType::DATE, ColumnType::DATETIME, ColumnType::TIME], true)) {
                $forms[$prefix . $column->column_name] = function ($value) use ($column) {
                    $form = is_string($value) ? $this->uniqueForm($column, $value) : $value;
                    // a number equals the digits of a date (20260112), and not its form: false, not to be hashed
                    return is_null($form) || (is_string($form) && !is_numeric($form)) ? $form : false;
                };
            }
        }
        return $forms;
    }

    /**
     * Scan siblings in order and find the first duplicated one, by loose comparison.
     * $column_keys intentionally accumulates across siblings (legacy behavior, reflected in the error text).
     *
     * @param iterable<mixed> $siblings
     * @param array<string, mixed> $input
     * @param array<string, mixed> $unique_column
     * @param string $prefix
     * @return array{0: bool, 1: array<int, mixed>} [is duplicate, matched columns]
     */
    protected function scanUniqueSiblings($siblings, $input, $unique_column, string $prefix): array
    {
        $column_keys = [];

        foreach ($siblings as $row) {
            foreach ([1,2,3] as $key) {
                if (is_null($column_id = array_get($unique_column, "unique{$key}"))) {
                    continue;
                }
                $column = null;
                if ($column_id == SystemColumn::PARENT_ID) {
                    $column_name = SystemColumn::PARENT_ID;
                } else {
                    $column = CustomColumn::getEloquent($column_id);
                    if (is_null($column)) {
                        continue;
                    }
                    $column_name = $prefix . $column->column_name;
                }
                // get input value
                $value = array_get($input, $column_name);
                $other = array_get($row, $column_name);
                if (is_null($value) && is_null($other)) {
                    continue;
                }
                if ($value != $other && (is_null($column) || $this->uniqueForm($column, $value) != $this->uniqueForm($column, $other))) {
                    continue 2;
                }
                $column_keys[] = $column ?? $column_name;
            }

            if (!empty($column_keys)) {
                return [true, $column_keys];
            }
        }

        return [false, $column_keys];
    }

    /**
     * Validation comparing 2 columns
     */

    // @phpstan-ignore-next-line
    public function validatorCompareColumns($input, $custom_value = null, array $options = [])
    {
        $options = array_merge([
            'asApi' => false, // calling as api
        ], $options);

        $errors = [];

        // getting custom_table's custom_column_multi_uniques
        $compare_columns = $this->getCompareColumns();

        if (!isset($compare_columns) || count($compare_columns) == 0) {
            return $errors;
        }

        foreach ($compare_columns as $compare_column) {
            // get two values
            $compareResult = $compare_column->compareValue($input, $custom_value, $options);
            if ($compareResult === true) {
                continue;
            }

            $errors["value.{$compare_column->compare_column1->column_name}"][] = $compareResult;
        }
        return $errors;
    }


    // @phpstan-ignore-next-line
    public function validatorLock($input, $custom_value = null, bool $asApi = false)
    {
        // the system setting "data_optimistic_lock" (on at first) turns it off (ISS02991)
        if (is_nullorempty($custom_value) || !\Exceedone\Exment\Services\EditConflict::enabled()) {
            return [];
        }

        // the version the edit page opened (ISS02991): the values too, so two saves in the same
        // second are told apart, and the child rows of the form
        $version = array_get($input, \Exceedone\Exment\Services\EditConflict::FIELD);
        if (!is_nullorempty($version)) {
            // "overwrite anyway", chosen on the page after it was told: kept in the log
            if (!$asApi && boolval(array_get($input, \Exceedone\Exment\Services\EditConflict::OVERWRITE))) {
                \Exceedone\Exment\Services\EditConflict::recordOverwrite($custom_value, 'form');
                return [];
            }
            $fresh = $this->getValueModel()->find($custom_value->id);
            $fresh = $fresh instanceof CustomValue ? $fresh : null;
            // the child tables of the form the page showed (null: a page opened before, all of them)
            $childTableIds = \Exceedone\Exment\Services\EditConflict::childTableIdsFrom(array_get($input, \Exceedone\Exment\Services\EditConflict::CHILDREN_FIELD));
            $conflict = isset($fresh) ? \Exceedone\Exment\Services\EditConflict::conflictOf($fresh, strval($version), true, $childTableIds) : null;
            if (!isset($conflict)) {
                return [];
            }
            if (!$asApi) {
                \Exceedone\Exment\Services\EditConflict::tellThePage($fresh, $conflict);
            }
            return ['updated_at' => [$asApi ? exmtrans('custom_value.help.lock_error_api') : exmtrans('custom_value.help.lock_error')]];
        }

        // as before: the time it was updated (to the second), sent by the kanban, the API
        if (!array_key_value_exists('updated_at', $input)) {
            return [];
        }
        $display_updated_at = \Carbon\Carbon::parse($input['updated_at']);
        // re-get updated_at value
        $data_updated_at = $this->getValueQuery()->select(['updated_at'])->find($custom_value->id)->updated_at ?? null;
        if (!isset($data_updated_at)) {
            return [];
        }

        $errors = [];
        if (!isMatchString($display_updated_at->format('Y-m-d H:i:s'), $data_updated_at->format('Y-m-d H:i:s'))) {
            $errors["updated_at"] = [$asApi ? exmtrans('custom_value.help.lock_error_api') : exmtrans('custom_value.help.lock_error')];

            if (!$asApi) {
                admin_warning(exmtrans('error.header'), exmtrans('custom_value.help.lock_error'));
            }
        }

        return $errors;
    }

    /**
     * validator using plugin
     */

    // @phpstan-ignore-next-line
    public function validatorPlugin($input, $custom_value = null, array $options = [])
    {
        return Plugin::pluginValidator($this, [
            'custom_table' => $this,
            'custom_value' => $custom_value,
            'input_value' => array_get($input, 'value'),
            'called_type' => array_get($options, 'called_type'),
        ]);
    }


    /**
     * Set default value from custom column info
     *
     * @param array $value input value
     * @return array Value after assigning default value
     */

    // @phpstan-ignore-next-line
    public function setDefaultValue($value)
    {
        // get fields for validation
        $fields = [];
        foreach ($this->custom_columns_cache as $custom_column) {
            // get default value
            $default = $custom_column->getOption('default');

            // if not key in value, set default value
            if (!array_has($value, $custom_column->column_name) && isset($default)) {
                $value[$custom_column->column_name] = $default;
            }
        }

        return $value;
    }

    /**
     * get CustomTable by url
     */

    // @phpstan-ignore-next-line
    public static function findByEndpoint($endpoint = null, $withs = [])
    {
        // get table info
        if (!isset($endpoint)) {
            // for command execute
            if (is_null(app('request')->route())) {
                return null;
            }

            $tableKey = app('request')->route()->parameter('tableKey');
            if (!isset($tableKey)) {
                return null;
            }
        } else {
            $tableKey = explode('/', $endpoint)[0];
            $tableKey = explode('?', $tableKey)[0];
        }

        $custom_table = static::getEloquent($tableKey);
        if (!isset($custom_table)) {
            return null;
        }

        return $custom_table;
    }

    /**
     * The first part of the cache key of the list state of the tables (ISS00363), see
     * gridStateCacheKey().
     */
    public const GRID_STATE_SESSION_KEY = 'exment.grid_state';

    /**
     * The query keys that are not the state of a list: kept out of the remembered list.
     */
    public const GRID_STATE_EXCEPT_KEYS = [
        'view',
        '_pjax',
        '_token',
        '_method',
        '_previous_',
        '_export_',
        'format',
        'group_key',
        'group_view',
        'modal',
        'modalframe',
        'formframe',
        'filter_ajax',
        'lazy_grid_rows',
    ];

    /**
     * The url of the data list of this table.
     *
     * With $addFilter, the list as the user last saw it in this session (ISS00363): the view,
     * the filter, the sort, the page, ... (see saveGridState). A view given in $options that is
     * not the remembered one opens that view as it is, without the remembered query.
     *
     * @param bool $addFilter append filter url
     * @param array|null $options Options to execute this function. "view": the suuid of a view.
     */

    // @phpstan-ignore-next-line
    public function getGridUrl($addFilter = false, $options = [])
    {
        $path = 'data/' . $this->table_name;

        if ($addFilter) {
            $options = is_array($options) ? $options : [];
            $parameters = $options;

            $view = array_get($options, 'view');
            $state = $this->getGridState();
            if (isset($state) && (is_null($view) || isMatchString($view, $state['view']))) {
                $parameters = array_merge($options, ['view' => $state['view']], $state['query']);
            }
        }

        if (isset($parameters) && count($parameters) > 0) {
            return admin_url($path).'?'.http_build_query($parameters);
        } else {
            return admin_url($path);
        }
    }

    /**
     * The list state of this table remembered in this session: ['view' => suuid, 'query' => [...]],
     * or null.
     *
     * @return array{view: string, query: array<mixed>}|null
     */
    public function getGridState(): ?array
    {
        $key = $this->gridStateCacheKey();
        if (is_null($key)) {
            return null;
        }
        $state = \Cache::get($key);
        if (!is_array($state) || !is_string(array_get($state, 'view')) || array_get($state, 'view') === '') {
            return null;
        }
        $query = array_get($state, 'query');
        return [
            'view' => $state['view'],
            'query' => is_array($query) ? $query : [],
        ];
    }

    /**
     * Remember in the session the list of this table as it is shown now: the view and the query
     * of the list (filter, sort, page, per page, columns, free word, ...). Each table has its own.
     *
     * @param CustomView|null $custom_view the view shown. Default: the view of the request.
     * @param array<mixed>|null $query the query of the list. Default: the query of the request.
     * @return void
     */
    public function saveGridState($custom_view = null, ?array $query = null): void
    {
        $key = $this->gridStateCacheKey();
        if (is_null($key)) {
            return;
        }
        if (is_null($custom_view)) {
            $custom_view = CustomView::getDefault($this);
        }
        if (is_null($custom_view) || is_nullorempty($custom_view->suuid)) {
            return;
        }

        $query = Arr::except($query ?? Request::query(), static::GRID_STATE_EXCEPT_KEYS);

        \Exceedone\Exment\Services\PlainCache::put($key, [
            'view' => $custom_view->suuid,
            'query' => $query,
        ], now()->addMinutes(max(1, intval(config('session.lifetime', 120)))));
    }

    /**
     * The cache key of the list state of this table: of this session, this user and this table.
     *
     * Not in the session itself: a request writes back the whole session when it ends, so a
     * request that began before the list was opened (a box of the dashboard, loaded at the same
     * time) would put back the session without the state. In the cache each table has its own
     * key, written only when its list is opened. It lives as long as a session; a new login has a
     * new session id, so a new state.
     *
     * @return string|null null without a session
     */
    protected function gridStateCacheKey(): ?string
    {
        if (!app()->bound('session')) {
            return null;
        }
        $sessionId = strval(session()->getId());
        if ($sessionId === '') {
            return null;
        }
        $user = \Exment::user();
        return implode(':', [
            static::GRID_STATE_SESSION_KEY,
            hash('sha256', $sessionId),
            isset($user) ? strval($user->base_user_id) : '0',
            $this->table_name,
        ]);
    }

    /**
     * Save filter and sort order of the list. Kept for the callers of before: it remembers the
     * list in the session now (saveGridState), not in the user setting of the database.
     *
     * @param string $path. (not used: the list is of this table)
     * @return void
     */
    public function saveGridParameter($path)
    {
        $this->saveGridState();
    }

    /**
     * Get custom table eloquent. key is id, table_name, etc.
     * Since the results are kept in memory, access to the database is minimized.
     *
     * @param mixed $obj id table_name CustomTable_object CustomValue_object.
     * @return null|CustomTable matched custom_table.
     */

    // @phpstan-ignore-next-line
    public static function getEloquent($obj, $withs = [])
    {
        if ($obj instanceof CustomTable) {
            return static::withLoad($obj, $withs);
        } elseif ($obj instanceof CustomColumn) {
            return static::withLoad(static::getEloquent($obj->custom_table_id), $withs);
        } elseif ($obj instanceof CustomValue) {
            return static::withLoad($obj->custom_table, $withs);
        }

        if ($obj instanceof \stdClass) {
            $obj = (array)$obj;
        }
        // get id or array value
        if (is_array($obj)) {
            // get id or table_name
            if (array_key_value_exists('id', $obj)) {
                $obj = array_get($obj, 'id');
            } elseif (array_key_value_exists('table_name', $obj)) {
                $obj = array_get($obj, 'table_name');
            } else {
                return null;
            }
        }

        // get eloquent model
        if (is_numeric($obj)) {
            $query_key = 'id';
        } elseif (is_string($obj)) {
            $query_key = 'table_name';
        }
        if (isset($query_key)) {
            // get table
            $obj = static::firstRecordCacheBy([$query_key], [$obj]);
            if (!isset($obj)) {
                return null;
            }
        }

        return static::withLoad($obj, $withs);
    }

    /**
     * get table list.
     * But filter these:
     *     Get only has role
     *     showlist_flg is true
     */

    // @phpstan-ignore-next-line
    public static function filterList($model = null, $options = [])
    {
        $options = array_merge(
            [
                'getModel' => true,
                'permissions' => Permission::CUSTOM_TABLE,
                'with' => null,
                'filter' => null,
                'checkPermission' => true,
            ],
            $options
        );
        if (!isset($model)) {
            $model = new self();
        }
        $model = $model->where('showlist_flg', true);

        // if not exists, filter model using permission
        if ($options['checkPermission'] && !\Exment::user()->hasPermission(Permission::CUSTOM_TABLE)) {
            // get tables has custom_table permission.
            $permission_tables = \Exment::user()->allHasPermissionTables($options['permissions']);
            $permission_table_ids = $permission_tables->map(function ($permission_table) {
                return array_get($permission_table, 'id');
            });
            // filter id;
            $model = $model->whereIn('id', $permission_table_ids);
        }

        if (isset($options['with'])) {
            $with = is_array($options['with']) ? $options['with'] : [$options['with']];
            $model->with($with);
        }

        if (isset($options['filter'])) {
            $model = $options['filter']($model);
        }

        if ($options['getModel']) {
            return $model->get();
        }
        return $model;
    }

    /**
     * get 'with' array for get eloquent
     */

    // @phpstan-ignore-next-line
    protected static function getWiths($withs)
    {
        if (is_array($withs)) {
            return $withs;
        }
        if ($withs === true) {
            return ['custom_columns'];
        }
        return [];
    }

    /**
     * set lazy load and return
     */

    // @phpstan-ignore-next-line
    protected static function withLoad($obj, $withs = [])
    {
        $withs = static::getWiths($withs);
        if (count($withs) > 0) {
            $obj->load($withs);
        }
        return $obj;
    }

    /**
     * @param array<string, mixed> $json
     * @return void
     */
    protected static function exportReplaceJson(&$json)
    {
        foreach (static::$templateFormOptionMap as $optionKey) {
            $suuidKey = 'options.' . $optionKey . '_suuid';
            $formId = array_get($json, 'options.' . $optionKey);
            if (is_null($formId)) {
                continue;
            }

            $customForm = CustomForm::getEloquent($formId);
            if ($customForm) {
                array_set($json, $suuidKey, $customForm->suuid);
            }
        }

        // If refer_column holds a numeric column ID, also export the column name so it can
        // be resolved correctly when imported into another environment where IDs differ.
        $referColumn = array_get($json, 'options.refer_column');
        if (isset($referColumn) && is_numeric($referColumn)) {
            $column = CustomColumn::getEloquent((int)$referColumn);
            if ($column) {
                array_set($json, 'options.refer_column_name', $column->column_name);
            }
        }
    }

    /**
     * @param array<string, mixed> $json
     * @param array<string, mixed> $options
     * @return void
     */
    protected static function importReplaceJson(&$json, $options = [])
    {
        // These keys are helper metadata for template import and should not be persisted as table options.
        foreach (static::$templateFormOptionMap as $optionKey) {
            array_forget($json, 'options.' . $optionKey . '_suuid');
        }

        // refer_column_name is a helper key added during export; strip it so it is never stored in options.
        // A template made by hand does not open a table to AI either.
        array_forget($json, ['options.refer_column_name', 'options.' . \Exceedone\Exment\Services\Ai\AiDataFilter::TABLE_OPTION]);
    }


    // @phpstan-ignore-next-line
    protected function importSetValue(&$json, $options = [])
    {
        $system_flg = array_get($options, 'system_flg', false);
        $table_system_flg = array_get($json, 'system_flg');
        $this->system_flg = ($system_flg && (is_null($table_system_flg) || $table_system_flg != 0));

        // set showlist_flg
        if (!array_has($json, 'showlist_flg')) {
            $this->showlist_flg = true;
        } elseif (boolval(array_get($json, 'showlist_flg'))) {
            $this->showlist_flg = true;
        } else {
            $this->showlist_flg = false;
        }

        // return expects array
        return ['system_flg', 'showlist_flg'];
    }


    // @phpstan-ignore-next-line
    public function importSaved($json, $options = [])
    {
        $updated = false;
        foreach (static::$templateFormOptionMap as $optionKey) {
            $suuidKey = 'options.' . $optionKey . '_suuid';
            $formSuuid = \Exceedone\Exment\Services\TemplateImportExport\TemplateSuuids::get(CustomForm::class, array_get($json, $suuidKey));
            if (is_nullorempty($formSuuid)) {
                continue;
            }

            // Mark as updated whenever suuid metadata is present so the cleanup save always runs,
            // even when the form cannot be located (ensures suuid is stripped from options via the saving event).
            $updated = true;

            $customForm = CustomForm::where('custom_table_id', $this->id)
                ->where('suuid', $formSuuid)
                ->first();
            if ($customForm) {
                $this->setOption($optionKey, strval($customForm->id));
            }
        }

        // Resolve refer_column: if a helper column name was exported, find the matching column
        // in this environment and update refer_column to that column's ID.
        $referColumnName = array_get($json, 'options.refer_column_name');
        if (!is_nullorempty($referColumnName)) {
            $column = $this->custom_columns()
                ->where('column_name', $referColumnName)
                ->first();
            if ($column) {
                $this->setOption('refer_column', strval($column->id));
                $updated = true;
            }
        }

        if ($updated) {
            $this->save();
        }

        $this->createTable();

        return $this;
    }

    /**
     * search value
     */

    // @phpstan-ignore-next-line
    public function searchValue($q, $options = [])
    {
        $options = array_merge(
            [
                'isLike' => true, // search as "like"
                'maxCount' => 5, // result max count
                'paginate' => false, // if return as paginate, set true.
                'simplePaginate' => false, // with paginate: without counting all (no total)
                'makeHidden' => false,
                'searchColumns' => null, // if select search columns, set them. If null search for index_enabled columns.
                'relation' => false, // if relation search, set true
                'target_view' => null, // filtering view if select
                'getLabel' => false,
                'executeSearch' => true, // if true, search $q . If false,  not filter.
                'relationColumn' => null, // Linkage object. if has, filtering value.
                'searchDocument' => false, // is search document.
                'isApi' => false, // called from API
                'withChildren' => null, // If has value, set "with" to query.
                'stableOrder' => false, // with paginate: one order, each match once on its page (searchValuePageInOrder)
            ],
            $options
        );
        $target_view = $options['target_view'];
        $maxCount = $options['maxCount'];

        if (boolval($options['paginate']) && boolval($options['stableOrder'])) {
            return $this->searchValuePageInOrder($q, $options);
        }

        $data = [];

        $subQuery = $this->getValueModel()->getSearchQuery($q, $options);
        if (is_nullorempty($subQuery)) {
            return null;
        }
        $dbTableName = getDBTableName($this);

        $mainQuery = $this->getValueQuery()
            ->joinSub($subQuery, 'sub', function ($join) use ($dbTableName) {
                $join->on('sub.id', '=', $dbTableName . '.id');
            });

        // return as paginate
        if ($options['paginate']) {
            // set custom view, sort
            if (isset($target_view)) {
                $target_view->setValueSort($subQuery);
            }

            // get data(only id)
            $mainQuery->select("$dbTableName.id");
            $paginates = boolval($options['simplePaginate']) ? $mainQuery->simplePaginate($maxCount) : $mainQuery->paginate($maxCount);

            // set eloquent data using ids
            $ids = collect($paginates->items())->map(function ($item) {
                /** @var mixed $item */
                return $item->id;
            });

            // set pager items
            $query = getModelName($this)::whereIn("$dbTableName.id", $ids->toArray());

            // set custom view, sort again.
            if (isset($target_view)) {
                $target_view->resetSearchService();
                $target_view->setValueSort($query);
            }

            // set with
            $this->setQueryWith($query, $target_view);

            // set with relation
            if (isset($options['withChildren'])) {
                $this->setQueryWithRelation($query, $options['withChildren']);
            }

            $paginates->setCollection($query->get());

            if (boolval($options['makeHidden'])) {

                // @phpstan-ignore-next-line
                $data = $paginates->makeHidden($this->getMakeHiddenArray());

                // @phpstan-ignore-next-line
                $paginates->data = $data;
            }

            // append label
            if (boolval($options['getLabel'])) {
                $paginates->map(function ($model) {
                    $model->append('label');
                });
            }

            return $paginates;
        }

        // set custom view, sort.
        if (isset($target_view)) {
            $target_view->setValueSort($mainQuery);
        }

        // return default
        $ids = $mainQuery->select("$dbTableName.id")->take($maxCount)->get()->pluck('id');

        $query = getModelName($this)::whereIn("$dbTableName.id", $ids);

        // set custom view, sort again
        if (isset($target_view)) {
            $target_view->resetSearchService();
            $target_view->setValueSort($query);
        }

        // set with
        $this->setQueryWith($query, $target_view);

        // set with relation
        if (isset($options['withChildren'])) {
            $this->setQueryWithRelation($query, $options['withChildren']);
        }

        return $query->take($maxCount)->get();
    }

    /**
     * A page of a search by words in one order (ISS02907): the query of the search box of the
     * data list (setSearchQueryOrWhere, the columns the table searches by words), the sort of the
     * view and then the id. The search of searchValue takes up to keyword_search_count matches
     * of each column in no order, so its pages could repeat and skip records, and it never read
     * past that count.
     *
     * @param string|null $q
     * @param array<string, mixed> $options the options of searchValue
     * @return mixed the page (a paginator of CustomValue)
     */
    protected function searchValuePageInOrder($q, array $options)
    {
        $target_view = $options['target_view'];
        $dbTableName = getDBTableName($this);

        $query = $this->getValueQuery();
        if (boolval($options['executeSearch'])) {
            $this->getValueModel()->setSearchQueryOrWhere($query, $q, [
                'isLike' => $options['isLike'],
                'searchColumns' => $options['searchColumns'],
                'relation' => $options['relation'],
                'searchDocument' => $options['searchDocument'],
            ]);
        }

        // the same filters as the search of searchValue
        if (isset($options['relationColumn'])) {
            $options['relationColumn']->setQueryFilter($query, array_get($options, 'relationColumnValue'));
        }
        if (isset($options['display_table'])) {
            $this->filterDisplayTable($query, $options['display_table'], $options);
        }
        if (isset($target_view)) {
            $target_view->filterModel($query);
            $target_view->setValueSort($query);
        }
        // the id last: records the sort of the view does not tell apart stay in one order
        $query->orderBy("$dbTableName.id");

        $this->setQueryWith($query, $target_view);
        if (isset($options['withChildren'])) {
            $this->setQueryWithRelation($query, $options['withChildren']);
        }

        $paginates = boolval($options['simplePaginate'] ?? false) ? $query->simplePaginate($options['maxCount']) : $query->paginate($options['maxCount']);

        if (boolval($options['makeHidden'])) {
            $data = $paginates->makeHidden($this->getMakeHiddenArray());
            $paginates->data = $data;
        }
        if (boolval($options['getLabel'])) {
            $paginates->map(function ($model) {
                $model->append('label');
            });
        }

        return $paginates;
    }

    /**
     * search relation value
     */

    // @phpstan-ignore-next-line
    public function searchRelationValue($search_type, $parent_value_id, $child_table, &$options = [])
    {
        $options = array_merge(
            [
                'paginate' => false,
                'maxCount' => 5,
                'searchColumns' => null, // if search_type is SELECT_TABLE, and selecting target, set columns collection
                'target_view' => null, // filtering view if select
                'display_table' => null,
            ],
            $options
        );
        $paginate = $options['paginate'];
        $maxCount = $options['maxCount'];
        $searchColumns = $options['searchColumns'];
        $target_view = $options['target_view'];
        $display_table = $options['display_table'];


        $child_table = static::getEloquent($child_table);

        switch ($search_type) {
            // self table
            case SearchType::SELF:
                // set query info
                $options['listQuery'] = [
                    'id' => $parent_value_id,
                ];

                return [$this->getValueModel($parent_value_id)];
                // select_table(select box)
            case SearchType::SELECT_TABLE:
                // get columns for relation child to parent
                if (!isset($searchColumns)) {
                    $searchColumns = $child_table->getSelectTableColumns($this->id);
                }

                // set query info
                if ($searchColumns->count() > 0) {
                    $options['listQuery'] = [
                        $searchColumns->first()->getIndexColumnName() => $parent_value_id,
                    ];
                }

                return $child_table->searchValue($parent_value_id, [
                    'isLike' => false,
                    'paginate' => $paginate,
                    'relation' => true,
                    'searchColumns' => $searchColumns,
                    'maxCount' => $maxCount,
                    'target_view' => $target_view,
                ]);

                // one_to_many
            case SearchType::ONE_TO_MANY:
                $query = $child_table->getValueQuery();
                RelationTable::setQueryOneMany($query, $this, $child_table, $parent_value_id);

                // set query info
                $options['listQuery'] = [
                    'parent_id' => $parent_value_id,
                ];

                ///// if has display table, filter display table and $child_table
                if (isset($display_table)) {
                    $child_table->filterDisplayTable($query, $display_table, $options);
                }

                // target view
                if (isset($target_view)) {
                    $target_view->filterSortModel($query);
                }

                return $paginate ? $query->paginate($maxCount) : $query->get();
                // many_to_many
            case SearchType::MANY_TO_MANY:
                $query = $child_table->getValueQuery();
                RelationTable::setQueryManyMany($query, $this, $child_table, $parent_value_id);

                ///// if has display table, filter display table
                if (isset($display_table)) {
                    $child_table->filterDisplayTable($query, $display_table, $options);
                }

                // target view
                if (isset($target_view)) {
                    $target_view->filterSortModel($query);
                }

                return $paginate ? $query->paginate($maxCount) : $query->get();
        }

        return null;
    }

    /**
     * Set with query
     *
     * @return void
     */

    // @phpstan-ignore-next-line
    public function setQueryWith($query, $custom_view = null)
    {
        if (!method_exists($query, 'with')) {
            return;
        }

        // set query workflow
        if (!is_null(Workflow::getWorkflowByTable($this))) {
            //WorkflowItem::getStatusSubquery($query, $this);

            // @phpstan-ignore-next-line
            $query->with(['workflow_value', 'workflow_value.workflow_status']);
        }

        // @phpstan-ignore-next-line
        $this->appendSubQuery($query, $custom_view);
    }

    /**
     * Set with query using relation
     *
     * @return void
     */

    // @phpstan-ignore-next-line
    protected function setQueryWithRelation($query, $relations)
    {
        if (!method_exists($query, 'with') || !$relations) {
            return;
        }

        if (!is_list($relations)) {
            $relations = [$relations];
        }

        foreach ($relations as $relation) {

            // @phpstan-ignore-next-line
            $query->with($relation->getRelationName());
        }
    }

    /**
     * Append to query for filtering workflow
     *
     * @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
     * @param CustomView|null $custom_view
     * @return void
     */

    // @phpstan-ignore-next-line
    public function appendSubQuery($query, ?CustomView $custom_view)
    {
        $this->appendWorkflowSubQuery($query, $custom_view);

        // if has relations, set with
        if (!is_nullorempty($custom_view)) {
            $relations = $custom_view->custom_view_columns_cache->map(function ($custom_view_column) {
                $column_item = $custom_view_column->column_item;
                if (empty($column_item)) {
                    return null;
                }

                return $column_item->options([
                    'view_pivot_column' => $custom_view_column->view_pivot_column_id ?? null,
                    'view_pivot_table' => $custom_view_column->view_pivot_table_id ?? null,
                ])->getRelation();
            })->filter()->unique();

            if ($relations->count() > 0) {
                $relations->each(function ($r) use ($query) {
                    if ($r->relation_type == RelationType::MANY_TO_MANY) {

                        // @phpstan-ignore-next-line
                        $query->with($r->getRelationName());
                    }
                });
            }
        }
    }


    /**
     * Append to query for filtering workflow
     *
     * @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
     * @param CustomView|null $custom_view
     * @return void
     */

    // @phpstan-ignore-next-line
    public function appendWorkflowSubQuery($query, ?CustomView $custom_view)
    {
        if ($custom_view && System::requestSession(Define::SYSTEM_KEY_SESSION_WORLFLOW_STATUS_CHECK) === true) {
            // add query
            $custom_view->getSearchService()->setRelationJoinWorkflow(SystemColumn::WORKFLOW_STATUS);
        }
        // if contains custom_view_filters workflow query
        if ($custom_view && System::requestSession(Define::SYSTEM_KEY_SESSION_WORLFLOW_FILTER_CHECK) === true) {
            // add query
            $custom_view->getSearchService()->setRelationJoinWorkflow(SystemColumn::WORKFLOW_WORK_USERS);
        }
    }

    /**
     * Set selectTable value's and relations. for after calling from select_table object
     */

    // @phpstan-ignore-next-line
    public function setSelectRelationValues(?\Illuminate\Database\Eloquent\Collection $customValueCollection)
    {
        $this->setSelectTableValues($customValueCollection);
        $this->setRelationValues($customValueCollection);
    }


    /**
     * Set selectTable value's. for after calling from select_table object
     *
     * @param \Illuminate\Support\Collection|null $customValueCollection
     * @return void
     */

    // @phpstan-ignore-next-line
    public function setSelectTableValues(\Illuminate\Support\Collection|\Tightenco\Collect\Support\Collection|null $customValueCollection)
    {
        if (empty($customValueCollection)) {
            return;
        }

        //// for select table
        $this->getSelectTableColumns()->each(function ($column) use ($customValueCollection) {
            $target_table = $column->select_target_table;

            // get searching value
            $values = $customValueCollection->map(function ($custom_value) use ($column) {
                return array_get($custom_value, "value.{$column->column_name}");
            })->filter()->toArray();
            if (empty($values)) {
                return;
            }

            // value sometimes array, so flatten value. maybe has best way..
            $target_table->setCustomValueModels($values);
        });
    }


    /**
     * Set relation value's. for after calling from select_table object
     */

    // @phpstan-ignore-next-line
    public function setRelationValues(?\Illuminate\Database\Eloquent\Collection $customValueCollection)
    {
        if (empty($customValueCollection)) {
            return;
        }

        //// for parent relation
        $relation = CustomRelation::getRelationByChild($this, RelationType::ONE_TO_MANY);
        if (!empty($relation)) {
            // get searching value
            $parent_custom_table = $relation->parent_custom_table;
            $relationName = $relation->getRelationName();
            $customValueCollection->load($relationName);

            $customValueCollection->map(function ($custom_value) use ($relationName) {
                return $custom_value->{$relationName};
            })->filter()->each(function ($custom_value) {
                $custom_value->setValueModel();
            });
        }
    }


    /**
     * query and set custom value's model
     *
     * @param array|Collection $ids
     * @return void
     */

    // @phpstan-ignore-next-line
    public function setCustomValueModels($ids)
    {
        System::syncModelCacheUser();

        // value sometimes array, so flatten value. maybe has best way..
        $finds = [];
        foreach (collect($ids)->filter() as $id) {
            foreach (toArray($id) as $v) {
                $v = static::idToFind($v);
                if (System::hasRequestSession(sprintf(Define::SYSTEM_KEY_SESSION_CUSTOM_VALUE_VALUE, $this->table_name, $v))) {
                    continue;
                }
                $finds[] = $v;
            }
        }

        $finds = collect($finds)->filter(function ($find) {
            return is_numeric($find) && !static::isImpossibleId($find);
        })->toArray();

        if (empty($finds)) {
            return;
        }

        $this->getValueQuery()->whereIn('id', array_unique($finds))->chunk(1000, function ($target_values) {
            $target_values->each(function ($target_value) {
                // set request settion
                $target_value->setValueModel();
            });
        });
    }


    /**
     * Get CustomValues using key. for performance
     *
     * @param array $values
     * @param string $keyName database key name
     * @return array key-value's. "key" is value, "value" matched custom_value.
     */

    // @phpstan-ignore-next-line
    public function getMatchedCustomValues($values, $keyName = 'id', $withTrashed = false)
    {
        $result = [];

        $values = array_filter($values);

        // the ids: "1.0" is the record 1; what cannot be an id finds nothing (SQL Server would refuse the whole query)
        $ids = [];
        if ($keyName === 'id') {
            foreach ($values as $value) {
                if (is_scalar($value) && !static::isImpossibleId(strval($value))) {
                    $ids[strval($value)] = strval(static::idToFind(strval($value)));
                }
            }
            $values = array_values(array_unique($ids));
        }

        // the dates written in another way (2026/01/12), by the form a save stores (2026-01-12)
        $dates = [];
        if (preg_match('/^value\.([a-zA-Z0-9_-]+)$/i', $keyName, $matches)) {
            $date_column = CustomColumn::getEloquent($matches[1], $this);
            foreach ($values as $value) {
                if (!is_null($stored = $this->storedDateForm($date_column, $value))) {
                    $dates[strval($value)] = $stored;
                }
            }
            $values = array_merge(array_values($values), array_values($dates));
        }

        foreach (collect($values)->chunk(100) as $chunk) {
            $query = $this->getValueQuery();

            if (preg_match("/value\.([a-zA-Z0-9_-]+)/i", $keyName, $matches)) {
                // get custom_column
                $custom_column = CustomColumn::getEloquent($matches[1], $this);
                // index column when index_enabled, else the JSON path of the key; index_enabled is
                // read first, so an unknown column still fails as before
                if ($custom_column->index_enabled) {
                    $databaseKeyName = ColumnQueryKey::index($custom_column)->expression();
                } else {
                    $databaseKeyName = ValueKey::of($this, $matches[1]);
                }
            } else {
                $databaseKeyName = $keyName;
            }
            // the rows are matched by their text below ($matchedKey)
            KeyLookup::whereIn($query, $custom_column ?? null, $databaseKeyName, $chunk);

            if ($withTrashed) {

                // @phpstan-ignore-next-line
                $query->withTrashed();
            }

            $records = $query->get();

            $records->each(function ($record) use ($keyName, &$result) {
                $matchedKey = array_get($record, $keyName);
                $result[$matchedKey] = $record;

                if ($record instanceof CustomValue) {
                    $record->setValueModel();
                }
            });
        }

        // a record with the text as it is given comes first
        foreach ($ids + $dates as $value => $stored) {
            if (!isset($result[$value]) && isset($result[$stored])) {
                $result[$value] = $result[$stored];
            }
        }
        // a reference is named by its id: "1.0" in the file is the record with 1, as a save stores it (ReferenceId)
        if (isset($custom_column) && ReferenceId::takesOne($custom_column)) {
            $byId = [];
            foreach ($result as $text => $record) {
                if (!is_null($id = ReferenceId::of(strval($text)))) {
                    $byId['id' . $id] ??= $record;
                }
            }
            foreach ($values as $value) {
                if (is_scalar($value) && !isset($result[strval($value)]) && isset($byId['id' . ReferenceId::of($value)])) {
                    $result[strval($value)] = $byId['id' . ReferenceId::of($value)];
                }
            }
        }

        return $result;
    }

    /**
     * A date, a date with a time or a time written in another way as a save of the column stores it, or null.
     *
     * @param CustomColumn|null $column
     * @param mixed $value
     */
    protected function storedDateForm(?CustomColumn $column, $value): ?string
    {
        $item = is_string($value) && isset($column) && in_array($column->column_type, [ColumnType::DATE, ColumnType::DATETIME, ColumnType::TIME]) ? $column->column_item : null;
        return $item instanceof \Exceedone\Exment\ColumnItems\CustomColumns\Date ? $item->storedForm($value) : null;
    }

    /**
     * Get search-enabled columns.
     */

    // @phpstan-ignore-next-line
    public function getSearchEnabledColumns()
    {
        return CustomColumn::allRecords(function ($custom_column) {
            if ($custom_column->custom_table_id != $this->id) {
                return false;
            }

            if (!$custom_column->index_enabled) {
                return false;
            }

            return true;
        });
    }

    /**
     * Get freeword-search columns.
     */

    // @phpstan-ignore-next-line
    public function getFreewordSearchColumns()
    {
        return CustomColumn::allRecords(function ($custom_column) {
            if ($custom_column->custom_table_id != $this->id) {
                return false;
            }

            if (!boolval($custom_column->index_enabled) || !boolval($custom_column->getOption('freeword_search'))) {
                return false;
            }

            return true;
        });
    }

    /**
     * Create Table on Database.
     *
     * @return void
     */
    public function createTable()
    {
        $table_name = getDBTableName($this);
        // if not null
        if (is_nullorempty($table_name)) {
            throw new \Exception('table name is not found. please tell system administrator.');
        }

        // CREATE TABLE from custom value table.
        if (hasTable($table_name)) {
            return;
        }

        \Schema::createValueTable($table_name);

        System::clearCache();

        // tests only (EXMENT_TEST_FORCE_PHYSICAL_ONLY): every table the tests create is physical only
        \Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forceNewValueTable($this);
    }


    // @phpstan-ignore-next-line
    public function dropTable()
    {
        $table_name = getDBTableName($this);
        if (!\Schema::hasTable($table_name)) {
            return;
        }
        \Schema::dropIfExists($table_name);

        System::clearCache();
    }

    /**
     * Get index column name
     * @param string|CustomColumn $column_name
     * @return string
     */
    public function getIndexColumnName($column_name)
    {
        // get column eloquent
        $column = CustomColumn::getEloquent($column_name, $this);
        // return column name
        return $column->getIndexColumnName();
    }

    /**
     * get options for select, multipleselect.
     * But if options count > 100, use ajax, so only one record.
     *
     * @param array $options
     */

    // @phpstan-ignore-next-line
    public function isGetOptions($options = [])
    {
        $options = array_merge(
            [
                'target_view' => null,
                'custom_column' => null,
                'notAjax' => false,
                'callQuery' => true,
            ],
            $options
        );

        // if not ajax, return true
        if (boolval($options['notAjax'])) {
            return true;
        }
        // if custom table option's select_load_ajax is true, return false (as ajax).
        elseif (isset($options['custom_column'])) {
            $customColumn = $options['custom_column'];
            $selectLoadAjax = $customColumn instanceof CustomColumn
                ? $customColumn->getOption('select_load_ajax')
                : array_get($customColumn, 'options.select_load_ajax');
            if (boolval($selectLoadAjax)) {
                return false;
            }
        }

        // get count table. get Database value directly
        if (boolval($options['callQuery'])) {
            $key = sprintf(Define::SYSTEM_KEY_SESSION_CUSTOM_VALUE_COUNT, $this->id);
            $count = System::requestSession($key, function () {
                return $this->getValueModel()->withoutGlobalScopes([CustomValueModelScope::class])->count();
            });
            // when count > 0, create option only value.
            return $count <= config('exment.select_table_limit_count', 100);
        }

        return true;
    }

    /**
     * Get all accessible users on this table. (only get id, consider performance)
     * *Not check "loginuser"'s permission.
     */

    // @phpstan-ignore-next-line
    public function getAccessibleUserIds()
    {
        return $this->getAccessibleUserOrganizationIds(SystemTableName::USER);
    }

    /**
     * Get all accessible users on this table. (get model)
     * *Not check "loginuser"'s permission.
     */

    // @phpstan-ignore-next-line
    public function getAccessibleUsers()
    {
        $target_ids = $this->getAccessibleUserOrganizationIds(SystemTableName::USER);
        return CustomTable::getEloquent(SystemTableName::USER)->getValueModel()->find($target_ids);
    }

    /**
     * Filter all accessible users on this table.
     */

    // @phpstan-ignore-next-line
    public function filterAccessibleUsers($userIds): \Illuminate\Support\Collection
    {
        if (is_nullorempty($userIds)) {
            return collect();
        }

        $accessibleUsers = $this->getAccessibleUserIds();

        $result = collect();
        foreach ($userIds as $user) {
            if ($accessibleUsers->contains(function ($accessibleUser) use ($user) {
                return $accessibleUser == $user;
            })) {
                $result->push($user);
            }
        }

        return $result;
    }

    /**
     * Filter all accessible orgs on this table.
     */

    // @phpstan-ignore-next-line
    public function filterAccessibleOrganizations($organizationIds): \Illuminate\Support\Collection
    {
        if (is_nullorempty($organizationIds)) {
            return collect();
        }

        $accessibleOrganizations = $this->getAccessibleOrganizationIds();

        $result = collect();
        foreach ($organizationIds as $org) {
            if ($accessibleOrganizations->contains(function ($accessibleOrganization) use ($org) {
                return $accessibleOrganization == $org;
            })) {
                $result->push($org);
            }
        }

        return $result;
    }

    /**
     * Get all accessible organizations on this table. (only get id, consider performance)
     * *Not check "loginuser"'s permission.
     */

    // @phpstan-ignore-next-line
    public function getAccessibleOrganizationIds()
    {
        return $this->getAccessibleUserOrganizationIds(SystemTableName::ORGANIZATION);
    }

    /**
     * Get all accessible organizations. (only get id, consider performance)
     */

    // @phpstan-ignore-next-line
    protected function getAccessibleUserOrganizationIds($target_table)
    {
        $key = sprintf(Define::SYSTEM_KEY_SESSION_ACCESSIBLE_TABLE, $target_table, $this->table_name);
        $userId = \Exment::getUserId();
        $key .= '.user.' . md5((string) ($userId ?? 'guest'));
        $resolver = function () use ($target_table) {
            // $target_table : user or org
            $table = CustomTable::getEloquent($target_table);
            $query = $table->getValueQuery();
            $table->filterDisplayTable($query, $this);

            return $query->select(['id'])->pluck('id');
        };

        return isset($userId) ? System::cache($key, $resolver) : System::requestSession($key, $resolver);
    }


    /**
     * Set select table's field info.
     *
     * @param \ExmentAdminCore\Admin\Form\Field $field
     * @param array<mixed> $options
     * @return \ExmentAdminCore\Admin\Form\Field
     */
    public function setSelectTableField(\ExmentAdminCore\Admin\Form\Field $field, array $options = []): \ExmentAdminCore\Admin\Form\Field
    {
        $options = array_merge([
            'custom_value' => null, // select custom value, if called custom value's select table
            'custom_column' => null, // target custom column
            'buttons' => [], // append buttons for select field searching etc.
            'label' => null, // almost use 'data-add-select2'.
            'linkage' => null, // linkage \Closure|null info
            'target_view' => null, // target view for filter
            'select_option' => [], // select option's option
            'as_modal' => false, // If true, this select is as modal.
            'chosen' => null, // \Closure|null the ids chosen for a value ["1,2"], null: the value as it is
        ], $options);
        $selectOption = $options['select_option'];
        $chosen = $options['chosen'];
        $thisObj = $this;

        // add table info
        $field->attribute(['data-target_table_name' => array_get($this, 'table_name')]);
        $field->buttons($options['buttons']);

        // @phpstan-ignore-next-line
        $field->options(function ($value, $field) use ($thisObj, $selectOption, $chosen) {
            if (isset($chosen) && !empty($field) && !is_null($ids = $chosen($field->value()))) {
                $value = $ids;
                $field->value($ids);
            }
            $selectOption['selected_value'] = (!empty($field) ? $field->getOld() : null) ?? $value;
            return $thisObj->getSelectOptions($selectOption);
        });

        $ajax = $this->getOptionAjaxPath($selectOption);
        if (isset($ajax)) {
            // set select2_expand data
            $select2_expand = [];
            if (isset($options['target_view'])) {
                $select2_expand['target_view_id'] = array_get($options['target_view'], 'id');
            }
            if (isset($options['linkage'])) {
                $select2_expand['linkage_column_id'] = $options['linkage']->parent_column->id;
                $select2_expand['column_id'] = $options['linkage']->child_column->id;
                $select2_expand['linkage_value_id'] = $options['linkage']->getParentValueId($options['custom_value']);
            }

            $field->attribute([
                'data-add-select2' => $options['label'],
                'data-add-select2-as-modal' => boolval($options['as_modal']),
                'data-add-select2-ajax' => $ajax,
                'data-add-select2-ajax-webapi' => url_join('data', $thisObj->table_name), // called by changedata
                'data-add-select2-expand' => json_encode($select2_expand),
            ]);
        }

        return $field;
    }


    /**
     * get options for select, multipleselect.
     * But if options count > 100, use ajax, so only one record.
     *
     * *"$this" is the table targeted on options.
     * *"$display_table" is the table user shows on display.
     *
     * @param array $options
     * @return Collection
     */

    // @phpstan-ignore-next-line
    public function getSelectOptions($options = []): Collection
    {
        $options = array_merge(
            [
                'selected_value' => null, // the value that already selected.
                'display_table' => null, // Information on the table displayed on the screen
                'all' => false, // is show all data. for system role, it's true
                'showMessage_ifDeny' => null,
                'filterCallback' => null,
                'target_id' => null,
                'target_view' => null,
                'permission' => null,
                'notAjax' => false, // If not ajax(For getting all value), set true.
                'custom_column' => null,
            ],
            $options
        );
        $selected_value = $options['selected_value'];
        // if ajax, return []. (set callQuery is false)
        if (!$this->isGetOptions(array_merge(['callQuery' => false], $options))) {
            return $this->getSelectedOptionDefault($selected_value);
        }

        // get query
        $query = $this->getOptionsQuery($options);

        // when count > 100, create option only value.
        if (!$this->isGetOptions($options)) {
            return $this->getSelectedOptionDefault($selected_value);
        }

        $items = $this->getRequestCachedSelectOptions($options, function () use ($query) {
            $models = $query->get();

            return $models->mapWithKeys(function ($model) {
                return [$model->id => $model->label];
            });
        });

        return $this->putSelectedValue($items, $selected_value, $options);
    }

    /**
     * Reuse an unfiltered select option list while rendering one request.
     *
     * Filtered options may depend on arbitrary closures or view state, so they
     * deliberately bypass this cache.
     *
     * @param array<string, mixed> $options
     * @param \Closure $resolver
     * @return Collection<int|string, mixed>
     */
    protected function getRequestCachedSelectOptions(array $options, \Closure $resolver): Collection
    {
        if (isset($options['filterCallback']) || isset($options['target_view']) || isset($options['target_id'])) {
            return $resolver();
        }

        $displayTable = array_get($options, 'display_table');
        $displayTable = $displayTable instanceof CustomTable ? $displayTable->id : $displayTable;
        $key = 'select_options.' . $this->id . '.' . md5(json_encode([
            'display_table' => $displayTable,
            'all' => boolval(array_get($options, 'all')),
            'permission' => array_get($options, 'permission'),
        ]) ?: '');

        /** @var Collection<int|string, mixed> $cached */
        $cached = System::requestSession($key, $resolver);
        return clone $cached;
    }
    /**
     * get ajax uri for options for select, multipleselect.
     *
     * @param array $options
     * @return string|null url
     */

    // @phpstan-ignore-next-line
    public function getOptionAjaxPath($options = [])
    {
        // if use options, return null
        if ($this->isGetOptions($options)) {
            return null;
        }

        $display_table = array_get($options, 'display_table');
        $custom_column = array_get($options, 'custom_column');
        return url_join('data', array_get($this, 'table_name'), "select") . '?' . http_build_query(['column_id' => $custom_column ? $custom_column->id : null, 'display_table_id' => $display_table ? $display_table->id : null]);
    }

    /**
     * get ajax url for options for select, multipleselect.
     *
     * @param array $options
     * @return string|null url
     */

    // @phpstan-ignore-next-line
    public function getOptionAjaxUrl($options = [])
    {
        $path = $this->getOptionAjaxPath($options);
        if (!$path) {
            return null;
        }
        return admin_urls('webapi', $path);
    }

    /**
     * get options for select and ajax url
     *
     * @param array $options
     * @return array offset 0 is select options, 1 is ajax url
     */

    // @phpstan-ignore-next-line
    public function getSelectOptionsAndAjaxUrl($options = [])
    {
        return [
            $this->getSelectOptions($options),
            $this->getOptionAjaxUrl($options)
        ];
    }

    /**
     * put selected value
     */

    // @phpstan-ignore-next-line
    protected function putSelectedValue(Collection $items, $selected_value, $options = []): Collection
    {
        // if display_table and $this is same, and contains target_id, remove selects
        if (!is_null(array_get($options, 'display_table')) && $this->id == array_get($options, 'display_table.id')
            && !is_null(array_get($options, 'target_id'))) {
            array_forget($items, $options['target_id']);
        }

        if (is_nullorempty($selected_value)) {
            return $items;
        }

        ///// if not contains $selected_value, add
        if ($items->contains(function ($value, $key) use ($selected_value) {
            return $key == $selected_value;
        })) {
            return $items;
        }

        // checking id
        $isId = !collect(toArray($selected_value))->filter()->contains(function ($s) {
            return !is_numeric($s);
        });
        if (!$isId) {
            return $items;
        }

        $ids = static::idsToFind($selected_value);
        $selected_custom_values = $ids === [] ? null : $this->getValueModel()->find($ids);
        if (is_nullorempty($selected_custom_values)) {
            return $items;
        }

        $selected_custom_values->each(function ($selected_custom_value) use (&$items) {
            /** @var mixed $selected_custom_value */
            $items->put($selected_custom_value->id, $selected_custom_value->label);
        });

        return $items->unique(function ($item, $key) {
            return $key;
        });
    }

    /**
     * getOptionsQuery. this function uses for count, get, ...
     */

    // @phpstan-ignore-next-line
    protected function getOptionsQuery($options = [])
    {
        $options = array_merge(
            [
                'selected_value' => null,
                'display_table' => null,
                'all' => false,
                'showMessage_ifDeny' => null,
                'filterCallback' => null,
                'target_view' => null,
                'permission' => null,
                'notAjax' => false,
                'custom_column' => null,
            ],
            $options
        );
        $display_table = $options['display_table'];
        $target_view = $options['target_view'];
        $filterCallback = $options['filterCallback'];


        if (is_null($display_table)) {
            $display_table = $this;
        } else {
            $display_table = self::getEloquent($display_table);
        }

        // get query.
        $query = $this->getValueQuery();

        ///// filter display table
        $this->filterDisplayTable($query, $display_table, $options);

        // filter model using view
        if (isset($target_view)) {
            $target_view->filterSortModel($query);
        }

        if (isset($filterCallback)) {
            $filterCallback($query);
        }

        return $query;
    }

    /**
     * Filtering display table. if $this table is user or org, filtering.
     */

    // @phpstan-ignore-next-line
    public function filterDisplayTable($query, $display_table, $options = [])
    {
        $options = array_merge([
            'all' => false,
            'permission' => null,
        ], $options);
        $all = $options['all'];
        $permission = $options['permission'];

        $display_table = CustomTable::getEloquent($display_table);

        $table_name = $this->table_name;
        if (isset($display_table) && in_array($table_name, [SystemTableName::USER, SystemTableName::ORGANIZATION]) && in_array($display_table->table_name, [SystemTableName::USER, SystemTableName::ORGANIZATION])) {
            return $query;
        }
        // a guest sees, of the users, only those in the same place (ISS02980)
        if ($table_name == SystemTableName::USER && !is_null($visible = \Exceedone\Exment\Services\Guest\GuestPolicy::visibleUserIds())) {
            $query->whereIn(getDBTableName(SystemTableName::USER) . '.id', $visible);
        }
        // a guest sees, of the organizations, only its own (ISS02980)
        if ($table_name == SystemTableName::ORGANIZATION && !is_null($visibleOrgs = \Exceedone\Exment\Services\Guest\GuestPolicy::visibleOrganizationIds())) {
            $query->whereIn(getDBTableName(SystemTableName::ORGANIZATION) . '.id', $visibleOrgs);
        }
        // if $table_name is user or organization, get from getRoleUserOrOrg
        if ($table_name == SystemTableName::USER && !$all) {
            return AuthUserOrgHelper::getRoleUserAndOrgBelongsUserQueryTable($display_table, $permission, $query);
        }
        if ($table_name == SystemTableName::ORGANIZATION && !$all) {
            return AuthUserOrgHelper::getRoleOrganizationQueryTable($display_table, $permission, $query);
        }

        return $query;
    }

    /**
     * Get selected option default.
     * If ajax etc, and not set default list, call this function.
     *
     * @param int|string|array<int|string, mixed>|Collection<int|string, mixed>|null $selected_value
     * @return \Illuminate\Support\Collection
     */

    // @phpstan-ignore-next-line
    protected function getSelectedOptionDefault($selected_value): Collection
    {
        if (!isset($selected_value)) {
            return collect([]);
        }
        $ids = static::idsToFind($selected_value);
        if ($ids === []) {
            return collect([]);
        }
        $item = getModelName($this)::find(is_scalar($selected_value) ? $ids[0] : $ids);

        if ($item) {
            // check whether $item is multiple value.
            if ($item instanceof Collection) {
                $ret = [];
                foreach ($item as $i) {
                    $ret[$i->id] = $i->label;
                }
                /** @var Collection $collection */

                // @phpstan-ignore-next-line
                $collection =  collect($ret);
                return $collection;
            }
            /** @var Collection $collection */

            // @phpstan-ignore-next-line
            $collection = collect([$item->id => $item->label]);
            return $collection;
        } else {
            return collect([]);
        }
    }

    /**
     * get columns select options.
     * 'append_table': whether appending custom table id in options value
     * 'index_enabled_only': only getting index column
     * 'include_parent': whether getting parent table's column and select table's column
     * 'include_child': whether getting child table's column
     * 'include_system': whether getting system column
     * 'include_workflow': whether getting workflow column
     * 'include_form_type': whether getting form type(show, create, edit)
     * @param array $selectOptions
     * @return array|null option items
     */
    //public function getColumnsSelectOptions($append_table = false, $index_enabled_only = false, $include_parent = false, $include_child = false, $include_system = true)

    // @phpstan-ignore-next-line
    public function getColumnsSelectOptions($selectOptions = [])
    {
        $selectOptions = array_merge(
            [
                'append_table' => false,
                'index_enabled_only' => false,
                'include_parent' => false,
                'include_child' => false,
                'include_column' => true,
                'include_system' => true,
                'include_workflow' => false,
                'include_workflow_work_users' => false,
                'include_comment' => false,
                'include_condition' => false,
                'include_form_type' => false,
                'include_parent_id' => false,
                'ignore_attachment' => false,
                'ignore_autonumber' => false,
                'ignore_multiple' => false,
                'ignore_multiple_refer' => false,
                'ignore_many_to_many' => false,
                'only_system_grid_filter' => false,
                'is_aggregate' => false,
                'column_type_filter' => null,
            ],
            $selectOptions
        );
        $append_table = $selectOptions['append_table'];
        $index_enabled_only = $selectOptions['index_enabled_only'];
        $include_parent = $selectOptions['include_parent'];
        $include_child = $selectOptions['include_child'];
        $include_column = $selectOptions['include_column'];
        $include_system = $selectOptions['include_system'];
        $include_workflow = $selectOptions['include_workflow'];
        $include_workflow_work_users = $selectOptions['include_workflow_work_users'];
        $include_comment = $selectOptions['include_comment'];
        $include_condition = $selectOptions['include_condition'];
        $include_form_type = $selectOptions['include_form_type'];
        $include_parent_id = $selectOptions['include_parent_id'];
        $ignore_attachment = $selectOptions['ignore_attachment'];
        $ignore_autonumber = $selectOptions['ignore_autonumber'];
        $ignore_multiple = $selectOptions['ignore_multiple'];
        $ignore_multiple_refer = $ignore_multiple || $selectOptions['ignore_multiple_refer'];
        $ignore_many_to_many = $selectOptions['ignore_many_to_many'];
        $only_system_grid_filter = $selectOptions['only_system_grid_filter'];
        $column_type_filter = $selectOptions['column_type_filter'];
        $is_aggregate = $selectOptions['is_aggregate'];

        $options = [];

        if ($include_form_type) {
            $this->setColumnOptions(
                $options,
                [],
                null,
                [
                    'include_system' => false,
                    'include_form_type' => true,
                ]
            );
        }
        if ($include_condition) {
            $this->setColumnOptions(
                $options,
                [],
                null,
                [
                    'include_system' => false,
                    'include_condition' => true,
                ]
            );
        }
        // getting this table's column options
        if ($include_column) {
            $this->setColumnOptions(
                $options,
                $this->custom_columns_cache,
                $this->id,
                [
                    'append_table' => $append_table,
                    'index_enabled_only' => $index_enabled_only,
                    'include_parent' => $include_parent || $include_parent_id,
                    'include_system' => $include_system,
                    'include_workflow' => $include_workflow,
                    'include_workflow_work_users' => $include_workflow_work_users,
                    'include_comment' => $include_comment,
                    'ignore_attachment' => $ignore_attachment,
                    'ignore_autonumber' => $ignore_autonumber,
                    'ignore_multiple' => $ignore_multiple,
                    'ignore_many_to_many' => $ignore_many_to_many || $is_aggregate,
                    'only_system_grid_filter' => $only_system_grid_filter,
                    'column_type_filter' => $column_type_filter,
                ]
            );
        }

        if ($include_parent) {
            ///// get child table columns
            $relations = CustomRelation::with('parent_custom_table')->where('child_custom_table_id', $this->id)->get();
            foreach ($relations as $rel) {
                if ($ignore_many_to_many && $rel->relation_type == RelationType::MANY_TO_MANY) {
                    continue;
                }
                $parent = array_get($rel, 'parent_custom_table');
                $parent_id = array_get($rel, 'parent_custom_table_id');
                $tablename = array_get($parent, 'table_view_name');
                $this->setColumnOptions(
                    $options,
                    $parent->custom_columns_cache,
                    $parent_id,
                    [
                        'append_table' => $append_table,
                        'index_enabled_only' => $index_enabled_only,
                        'include_parent' => false,
                        'include_system' => $include_system,
                        'table_view_name' => $tablename,
                        'view_pivot_column' => SystemColumn::PARENT_ID,
                        'view_pivot_table' => $this,
                        'ignore_attachment' => $ignore_attachment,
                        'ignore_autonumber' => $ignore_autonumber,
                        'ignore_multiple' => $ignore_multiple,
                        'ignore_many_to_many' => $ignore_many_to_many,
                        'only_system_grid_filter' => $only_system_grid_filter,
                        'column_type_filter' => $column_type_filter,
                    ]
                );
            }
            ///// get select table columns
            $select_table_columns = $this->getSelectTableColumns(null, true);
            foreach ($select_table_columns as $select_table_column) {
                if ($index_enabled_only && !$select_table_column->index_enabled) {
                    continue;
                }
                if ($ignore_multiple_refer && $select_table_column->isMultipleEnabled()) {
                    continue;
                }
                $select_table = $select_table_column->column_item->getSelectTable();
                $column_name = array_get($select_table_column, 'column_view_name');
                $this->setColumnOptions(
                    $options,
                    $select_table->custom_columns_cache,
                    $select_table->id,
                    [
                        'append_table' => $append_table,
                        'index_enabled_only' => $index_enabled_only,
                        'include_parent' => false,
                        'include_system' => $include_system,
                        'table_view_name' => $column_name,
                        'view_pivot_column' => $select_table_column,
                        'view_pivot_table' => $this,
                        'ignore_attachment' => $ignore_attachment,
                        'ignore_autonumber' => $ignore_autonumber,
                        'ignore_multiple' => $ignore_multiple,
                        'ignore_many_to_many' => $ignore_many_to_many,
                        'only_system_grid_filter' => $only_system_grid_filter,
                        'column_type_filter' => $column_type_filter,
                    ]
                );
            }
        }

        if ($include_child) {
            ///// get child table columns
            $relations = CustomRelation::with('child_custom_table')->where('parent_custom_table_id', $this->id)->get();
            foreach ($relations as $rel) {
                $child = array_get($rel, 'child_custom_table');
                $child_id = array_get($rel, 'child_custom_table_id');
                $tablename = array_get($child, 'table_view_name');
                $this->setColumnOptions(
                    $options,
                    $child->custom_columns_cache,
                    $child_id,
                    [
                        'append_table' => $append_table,
                        'index_enabled_only' => $index_enabled_only,
                        'include_parent' => false,
                        'include_system' => true,
                        'table_view_name' => $tablename,
                        'ignore_attachment' => $ignore_attachment,
                        'ignore_autonumber' => $ignore_autonumber,
                        'ignore_multiple' => $ignore_multiple,
                        'ignore_many_to_many' => $ignore_many_to_many,
                        'only_system_grid_filter' => $only_system_grid_filter,
                        'column_type_filter' => $column_type_filter,
                    ]
                );
            }
            ///// get selected table columns
            $selected_table_columns = $this->getSelectedTableColumns(true, true);
            foreach ($selected_table_columns as $selected_table_column) {
                $custom_table = $selected_table_column->custom_table;
                $tablename = array_get($selected_table_column, 'column_view_name');
                $this->setColumnOptions(
                    $options,
                    $custom_table->custom_columns_cache,
                    $custom_table->id,
                    [
                        'append_table' => $append_table,
                        'index_enabled_only' => $index_enabled_only,
                        'include_parent' => true,
                        'include_system' => true,
                        'table_view_name' => $tablename,
                        'ignore_attachment' => $ignore_attachment,
                        'ignore_autonumber' => $ignore_autonumber,
                        'ignore_multiple' => $ignore_multiple,
                        'ignore_many_to_many' => $ignore_many_to_many,
                        'view_pivot_column' => $selected_table_column,
                        'view_pivot_table' => $this,
                        'only_system_grid_filter' => $only_system_grid_filter,
                        'column_type_filter' => $column_type_filter,
                    ]
                );
            }
        }

        return $options;
    }


    // @phpstan-ignore-next-line
    protected function setColumnOptions(&$options, $custom_columns, $table_id, $selectOptions = [])
    {
        $selectOptions = array_merge(
            [
                'append_table' => false,
                'index_enabled_only' => false,
                'include_parent' => false,
                'include_column' => true,
                'include_system' => true,
                'include_workflow' => false,
                'include_workflow_work_users' => false,
                'include_comment' => false,
                'include_condition' => false,
                'include_form_type' => false,
                'table_view_name' => null,
                'view_pivot_column' => null,
                'view_pivot_table' => null,
                'ignore_attachment' => false,
                'ignore_autonumber' => false,
                'ignore_multiple' => false,
                'ignore_many_to_many' => false,
                'only_system_grid_filter' => false,
                'column_type_filter' => null,
            ],
            $selectOptions
        );
        $append_table = $selectOptions['append_table'];
        $index_enabled_only = $selectOptions['index_enabled_only'];
        $include_parent = $selectOptions['include_parent'];
        $include_column = $selectOptions['include_column'];
        $include_system = $selectOptions['include_system'];
        $include_workflow = $selectOptions['include_workflow'];
        $include_workflow_work_users = $selectOptions['include_workflow_work_users'];
        $include_comment = $selectOptions['include_comment'];
        $include_condition = $selectOptions['include_condition'];
        $include_form_type = $selectOptions['include_form_type'];
        $table_view_name = $selectOptions['table_view_name'];
        $view_pivot_column = $selectOptions['view_pivot_column'];
        $view_pivot_table = $selectOptions['view_pivot_table'];
        $ignore_attachment = $selectOptions['ignore_attachment'];
        $ignore_autonumber = $selectOptions['ignore_autonumber'];
        $ignore_multiple = $selectOptions['ignore_multiple'];
        $ignore_many_to_many = $selectOptions['ignore_many_to_many'];
        $only_system_grid_filter = $selectOptions['only_system_grid_filter'];
        $column_type_filter = $selectOptions['column_type_filter'];


        // get option key
        $optionKeyParams = [
            'view_pivot_column' => $view_pivot_column,
            'view_pivot_table' => $view_pivot_table,
        ];

        /// get system columns
        $setSystemColumn = function ($filter) use (&$options, $table_view_name, $append_table, $table_id, $optionKeyParams, $only_system_grid_filter, $column_type_filter) {
            foreach (SystemColumn::getOptions($filter) as $option) {
                if ($only_system_grid_filter && !array_boolval($option, 'grid_filter')) {
                    continue;
                }
                if ($column_type_filter && !$column_type_filter($option)) {
                    continue;
                }
                $key = static::getOptionKey(array_get($option, 'name'), $append_table, $table_id, $optionKeyParams);
                $value = exmtrans('common.'.array_get($option, 'name'));
                static::setKeyValueOption($options, $key, $value, $table_view_name);
            }
        };

        if ($include_system) {
            $setSystemColumn(['header' => true]);
        }

        if ($include_parent) {
            if (!$column_type_filter || $column_type_filter('parent_id')) {
                $relation = CustomRelation::with('parent_custom_table')->where('child_custom_table_id', $table_id)->first();
                ///// if this table is child relation(1:n), add parent table
                if (isset($relation)) {
                    if (!$ignore_many_to_many || $relation->relation_type != RelationType::MANY_TO_MANY) {
                        $key = static::getOptionKey('parent_id', $append_table, $table_id);
                        $value = array_get($relation, 'parent_custom_table.table_view_name');
                        static::setKeyValueOption($options, $key, $value, $table_view_name);
                    }
                }
            }
        }

        if ($include_condition) {
            $array = [];
            foreach (ConditionTypeDetail::CONDITION_OPTIONS() as $key => $enum) {
                $array[$enum->getKey()] = $enum->lowerKey();
            }
            $options = array_merge(getTransArrayValue($array, 'condition.condition_type_options'), $options);
        }
        if ($include_form_type) {
            $options = array_merge([ConditionTypeDetail::FORM()->getKey() => exmtrans('condition.condition_type_options.form')], $options);
        }

        if ($include_column) {
            foreach ($custom_columns as $custom_column) {
                // if $index_enabled_only = true and options.index_enabled_only is false, continue
                if ($index_enabled_only && !$custom_column->index_enabled) {
                    continue;
                }
                if ($ignore_multiple && $custom_column->isMultipleEnabled()) {
                    continue;
                }
                if ($ignore_attachment && ColumnType::isAttachment($custom_column->column_type)) {
                    continue;
                }
                if ($ignore_autonumber && $custom_column->column_type == ColumnType::AUTO_NUMBER) {
                    continue;
                }
                if ($column_type_filter && !$column_type_filter($custom_column)) {
                    continue;
                }
                $key = static::getOptionKey(array_get($custom_column, 'id'), $append_table, $table_id, $optionKeyParams);
                $value = array_get($custom_column, 'column_view_name');
                static::setKeyValueOption($options, $key, $value, $table_view_name);
            }
        }

        if ($include_system) {
            $setSystemColumn(['footer' => true]);
        }

        if ($include_workflow && !is_null(Workflow::getWorkflowByTable($this))) {
            // check contains workflow in table
            $setSystemColumn(['name' => 'workflow_status']);
        }
        if ($include_workflow_work_users && !is_null(Workflow::getWorkflowByTable($this))) {
            // check contains workflow in table
            $setSystemColumn(['name' => 'workflow_work_users']);
        }

        if ($include_comment && boolval($this->getOption('comment_flg')?? true)) {
            // check contains comment in table
            $setSystemColumn(['name' => 'comment']);
        }
    }

    /**
     * get number columns select options. It contains integer, decimal, currency columns.
     *
     * @return array options
     */

    // @phpstan-ignore-next-line
    public function getSummaryColumnsSelectOptions()
    {
        $options = [];

        /// get system columns for summary
        foreach (SystemColumn::getOptions(['summary' => true]) as $option) {
            $key = static::getOptionKey(array_get($option, 'name'), true, $this->id);
            $options[$key] = exmtrans('common.'.array_get($option, 'name'));
        }

        ///// get table columns
        $custom_columns = $this->custom_columns_cache;
        foreach ($custom_columns as $option) {
            $column_type = array_get($option, 'column_type');
            if (ColumnType::isCalc($column_type) || ColumnType::isDateTime($column_type)) {
                $key = static::getOptionKey(array_get($option, 'id'), true, $this->id);
                $options[$key] = array_get($option, 'column_view_name');
            }
        }

        ///// get parent table columns for summary
        $relations = CustomRelation::with('parent_custom_table')->where('child_custom_table_id', $this->id)->get();
        foreach ($relations as $rel) {
            $parent_custom_table = array_get($rel, 'parent_custom_table');
            $optionKeyParams = [
                'view_pivot_column' => SystemColumn::PARENT_ID,
                'view_pivot_table' => $this,
            ];
            $this->setSummarySelectOptionItem($options, $parent_custom_table, $parent_custom_table->custom_columns_cache, $parent_custom_table->table_view_name, $optionKeyParams);
        }

        ///// get child table columns for summary
        $relations = CustomRelation::with('child_custom_table')->where('parent_custom_table_id', $this->id)->get();
        foreach ($relations as $rel) {
            $child_custom_table = array_get($rel, 'child_custom_table');
            $this->setSummarySelectOptionItem($options, $child_custom_table, $child_custom_table->custom_columns_cache, $child_custom_table->table_view_name);
        }

        ///// get selected table columns
        $selected_table_columns = $this->getSelectedTableColumns(true, true);
        foreach ($selected_table_columns as $selected_table_column) {
            $custom_table = $selected_table_column->custom_table;
            $optionKeyParams = [
                'view_pivot_column' => $selected_table_column,
                'view_pivot_table' => $this,
            ];
            $this->setSummarySelectOptionItem($options, $custom_table, $custom_table->custom_columns_cache, $selected_table_column->column_view_name, $optionKeyParams);
        }

        return $options;
    }



    // @phpstan-ignore-next-line
    protected function setSummarySelectOptionItem(&$options, $custom_table, $custom_columns, ?string $view_name, $optionKeyParams = [])
    {

        /// get system columns for summary
        foreach (SystemColumn::getOptions(['summary' => true]) as $option) {
            $key = static::getOptionKey(array_get($option, 'name'), true, $custom_table->id, $optionKeyParams);
            $value = exmtrans('common.'.array_get($option, 'name'));
            static::setKeyValueOption($options, $key, $value, $view_name);
        }
        foreach ($custom_columns as $custom_column) {
            $column_type = array_get($custom_column, 'column_type');
            if (ColumnType::isCalc($column_type) || ColumnType::isDateTime($column_type)) {
                $key = static::getOptionKey(array_get($custom_column, 'id'), true, $custom_table->id, $optionKeyParams);
                $value = array_get($custom_column, 'column_view_name');
                static::setKeyValueOption($options, $key, $value, $view_name);
            }
        }
    }

    /**
     * get date columns select options. It contains date, datetime.
     *
     */

    // @phpstan-ignore-next-line
    public function getDateColumnsSelectOptions()
    {
        $options = [];

        ///// get table columns
        $custom_columns = $this->custom_columns_cache;
        foreach ($custom_columns as $option) {
            if (!$option->index_enabled) {
                continue;
            }
            $column_type = array_get($option, 'column_type');
            if (ColumnType::isDate($column_type)) {
                $options[static::getOptionKey(array_get($option, 'id'), true, $this->id)] = array_get($option, 'column_view_name');
            }
        }

        /// get system date columns
        foreach (SystemColumn::getOptions(['type' => 'datetime']) as $option) {
            $options[static::getOptionKey(array_get($option, 'name'), true, $this->id)] = exmtrans('common.'.array_get($option, 'name'));
        }

        return $options;
    }

    /**
     * get user and organization columns select options.
     *
     */

    // @phpstan-ignore-next-line
    public function getUserOrgColumnsSelectOptions($options = [])
    {
        $options = array_merge(
            [
                'append_table' => false,
                'index_enabled_only' => true,
            ],
            $options
        );

        $results = [];

        ///// get table columns
        $custom_columns = $this->custom_columns_cache;
        foreach ($custom_columns as $option) {
            if ($options['index_enabled_only'] && !$option->index_enabled) {
                continue;
            }
            $column_type = array_get($option, 'column_type');
            if (ColumnType::isUserOrganization($column_type)) {
                $results[static::getOptionKey(array_get($option, 'id'), $options['append_table'], $this->id)] = array_get($option, 'column_view_name');
            }
        }

        return $results;
    }

    /**
     * Get relation tables list.
     * It contains search_type(select_table, one_to_many, many_to_many)
     */

    // @phpstan-ignore-next-line
    public function getRelationTables($checkPermission = true, $options = [])
    {
        return RelationTable::getRelationTables($this, $checkPermission, $options);
    }

    /**
     * Whether a value can never be the id of a row: a string that is not a number and, on SQL Server, a number that is not
     * a 32-bit whole number. SQL Server raises a conversion or overflow error where MySQL compares and finds nothing.
     * (ISS00064: an import value of 12345678901 or 1.5 for a select-table column was a 500 error on SQL Server.)
     *
     * @param mixed $id
     * @return bool
     */
    public static function isImpossibleId($id): bool
    {
        if (!is_string($id)) {
            return false;
        }
        if (!is_numeric($id)) {
            return true;
        }
        // MySQL compares any number with the id (1.0 is the row 1, 12345678901234567890 matches nothing): no error
        if (\DB::connection()->getDriverName() !== 'sqlsrv') {
            return false;
        }
        // SQL Server converts the text to the 32-bit integer id (the value table is a copy of custom_values): a whole number
        // outside the range overflows it, 1.5 cannot be converted; 1.0 is asked for as 1 (idToFind)
        $trimmed = trim(static::idToFind($id));
        if (preg_match('/^[+-]?\d+$/', $trimmed) === 1) {
            return filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => -2147483648, 'max_range' => 2147483647]]) === false;
        }
        return true;
    }

    /**
     * The id a query asks for: "1.0" is the row 1 (ReferenceId). MySQL compares both the same way; SQL Server cannot convert
     * the text. Every other value as it is.
     *
     * @param mixed $id
     * @return mixed
     */
    protected static function idToFind($id)
    {
        return is_string($id) ? (ReferenceId::of($id) ?? $id) : $id;
    }

    /**
     * The ids of the values selected in a field, one or a list: "1.0" is 1. What is no id ("1.5", "abc") names no record: it is
     * left out, never rounded (Eloquent reads "1.5" as 1 in a list) and never sent to SQL Server, which cannot convert it.
     *
     * @param mixed $values
     * @return array<int, string>
     */
    protected static function idsToFind($values): array
    {
        $ids = [];
        foreach (toArray($values) ?? [] as $value) {
            $id = is_scalar($value) ? ReferenceId::of($value) : null;
            if ($id !== null && !static::isImpossibleId($id)) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * The rules of the ID of a row. In an import, an ID the database cannot hold is refused with the number of its row: saved,
     * it would stop the import.
     *
     * @param array<string, mixed> $options
     * @return array<int, string>
     */
    protected function getIdRules(array $options): array
    {
        if (array_get($options, 'calledType') !== ValidateCalledType::IMPORT) {
            return ['nullable', 'numeric'];
        }
        return ['bail', 'nullable', 'numeric', 'integer', 'min:0', 'max:' . (\Exment::isSqlServer() ? 2147483647 : 4294967295)];
    }

    /**
     * Get CustomValue's model.
     *
     * @param null|int|string|CustomValue $id CustomValue's id
     * @param bool $withTrashed if true, get already trashed value.
     * @return CustomValue|null CustomValue's model.
     */
    public function getValueModel($id = null, $withTrashed = false): ?CustomValue
    {
        if ($id instanceof CustomValue) {
            return $id;
        }

        $modelname = getModelName($this);
        if (isset($id)) {
            // the id column is an integer: a value that cannot be one matches no row (SQL Server would raise a conversion error)
            if (static::isImpossibleId($id)) {
                return null;
            }
            $id = static::idToFind($id);
            System::syncModelCacheUser();
            $key = sprintf(Define::SYSTEM_KEY_SESSION_CUSTOM_VALUE_VALUE, $this->table_name, $id);
            $model = System::requestSession($key, function () use ($id) {
                return getModelName($this->table_name)::find($id);
            });

            if (!isset($model) && $withTrashed) {
                $model = getModelName($this->table_name)::withTrashed()->find($id);
            }
        } else {
            $model = new $modelname();
        }

        return $model;
    }

    /**
     * Get CustomValue's query.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */

    // @phpstan-ignore-next-line
    public function getValueQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return $this->getValueModel()->query();
    }

    /**
     * Find CustomValue, using only one key.
     *
     * @param string|CustomColumn $column
     * @param mixed $value filtering value
     * @return CustomValue|null
     */
    public function findValue($column, $value): ?CustomValue
    {
        if (is_string($column)) {
            $column = CustomColumn::getEloquent($column, $this);
        }

        /** @var CustomValue|null $result */
        $result = KeyLookup::where($this->getValueQuery(), $column, $column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_LOOKUP), $value)->first();
        return $result;
    }


    /**
     * get array for "makeHidden" function: the columns of the database that are not values of the
     * data (the API, the select of the screens): the index column of each column with the search
     * index (column_<suuid>), and the numeric index column of a number column (column_<suuid>_n,
     * NumericIndexColumn). A name the table does not have is hidden for nothing.
     */

    // @phpstan-ignore-next-line
    public function getMakeHiddenArray()
    {
        $hidden = [];
        foreach ($this->getSearchEnabledColumns() as $column) {
            $hidden[] = $column->getIndexColumnName();
            if (\Exceedone\Exment\Services\Search\NumericIndexColumn::kind($column) !== null) {
                $hidden[] = \Exceedone\Exment\Services\Search\NumericIndexColumn::name($column);
            }
        }
        return $hidden;
    }

    // --------------------------------------------------
    // Permission
    // --------------------------------------------------
    /**
     * whether login user has permission. target is table
     */

    // @phpstan-ignore-next-line
    public function hasPermission($role_key = Permission::AVAILABLE_VIEW_CUSTOM_VALUE)
    {
        // the rule of an application for this table (TablePolicy)
        if (!is_null($policy = \Exceedone\Exment\Services\TablePolicy::of($this->table_name)) && !is_null($decided = $policy->hasPermission($this, $role_key))) {
            return $decided;
        }
        // if system doesn't use role, return true
        if (!System::permission_available()) {
            return true;
        }

        $table_name = $this->table_name;
        $role_key = (array)$role_key;

        $user = \Exment::user();
        if (!isset($user)) {
            return false;
        }

        $permissions = $user->allPermissions();

        foreach ($permissions as $permission) {
            $role_type = $permission->getRoleType();
            $permission_details = $permission->getPermissionDetails();

            // check system permission
            if (RoleType::SYSTEM == $role_type
                && array_key_exists(Permission::SYSTEM, $permission_details)) {
                return true;
            }

            // check custom table permission(system and table)
            elseif (RoleType::SYSTEM == $role_type
                && array_key_exists(Permission::CUSTOM_TABLE, $permission_details)) {
                return true;
            }

            // if role type is system, and has key
            elseif (RoleType::SYSTEM == $role_type
                && array_keys_exists($role_key, $permission_details)) {
                return true;
            }

            // if role key is import or export, and has system custom_value_edit_all permisson
            elseif (RoleType::SYSTEM == $role_type
                && array_keys_exists(Permission::CUSTOM_VALUE_EDIT_ALL, $permission_details)
                && array_intersect($role_key, Permission::IMPORT_EXPORT)) {
                return true;
            }

            // if role type is table, and match table name
            elseif (RoleType::TABLE == $role_type && $permission->getTableName() == $table_name) {
                // if user has role
                if (array_keys_exists($role_key, $permission_details)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether login user has permission about view.
     */

    /**
     * Whether user views are used for this table: the system setting, and not one of the tables
     * of config exment.userview_unavailable_table.
     */
    public function userViewAvailable(): bool
    {
        $userview_unavailable_table = config('exment.userview_unavailable_table', '');
        if (!is_nullorempty($userview_unavailable_table) && in_array($this->table_name, explode(',', $userview_unavailable_table))) {
            return false;
        }
        return boolval(System::userview_available());
    }

    // @phpstan-ignore-next-line
    public function hasViewPermission()
    {
        $userview_unavailable_table = config('exment.userview_unavailable_table', '');
        if ( !is_nullorempty($userview_unavailable_table) && in_array($this->table_name, explode(',', $userview_unavailable_table)) ){
            return $this->hasSystemViewPermission();
        }
        return System::userview_available() || $this->hasSystemViewPermission();
    }

    /**
     * Whether login user has system permission about view.
     */

    // @phpstan-ignore-next-line
    public function hasSystemViewPermission()
    {
        return $this->hasPermission([Permission::CUSTOM_TABLE, Permission::CUSTOM_VIEW]);
    }

    /**
     * Whether login user has permission about target id data.
     */

    // @phpstan-ignore-next-line
    public function hasPermissionData($id)
    {
        if (!is_null($policy = \Exceedone\Exment\Services\TablePolicy::of($this->table_name)) && !is_null($decided = $policy->hasPermissionData($this, $id))) {
            return $decided;
        }
        $result = $this->_hasPermissionData($id, Permission::AVAILABLE_ACCESS_CUSTOM_VALUE, Permission::AVAILABLE_ALL_CUSTOM_VALUE, Permission::AVAILABLE_ACCESS_CUSTOM_VALUE);

        // check parent data permission
        if ($result !== true && isset($id) && boolval($this->getOption('inherit_parent_permission'))) {
            $relation = CustomRelation::getRelationByChild($this, RelationType::ONE_TO_MANY);
            if (!empty($relation)) {
                $parent_table = $relation->parent_custom_table;
                if (isset($parent_table)) {
                    if (is_numeric($id)) {

                        // @phpstan-ignore-next-line
                        $model = $this->getValueModel($id);
                    } else {
                        $model = $id;
                    }
                    if ($model instanceof CustomValue && $parent_value = $model->getParentValue(null, true)) {
                        $result = $parent_table->hasPermissionData($parent_value);
                    }
                }
            }
        }
        return $result;
    }

    /**
     * Whether login user has edit permission about target id data.
     */

    // @phpstan-ignore-next-line
    public function hasPermissionEditData($id)
    {
        if (!is_null($policy = \Exceedone\Exment\Services\TablePolicy::of($this->table_name)) && !is_null($decided = $policy->hasPermissionEditData($this, $id))) {
            return $decided;
        }
        return $this->_hasPermissionData($id, Permission::AVAILABLE_ACCESS_CUSTOM_VALUE, Permission::AVAILABLE_ALL_EDIT_CUSTOM_VALUE, Permission::AVAILABLE_EDIT_CUSTOM_VALUE);
    }

    /**
     * Whether login user has permission about target id data. (protected function)
     *
     * @$tableRole if user doesn't have these permission, return false
     * @$tableRoleTrue if user has these permission, return true
     */

    // @phpstan-ignore-next-line
    protected function _hasPermissionData($id, $tableRole, $tableRoleTrue, $dataRole)
    {
        // if system doesn't use role, return true
        if (!System::permission_available()) {
            return true;
        }

        // if user doesn't have all permissons about target table, return false.
        if (!$this->hasPermission($tableRole)) {
            return false;
        }

        // if user has all edit table, return true.
        if ($this->hasPermission($tableRoleTrue)) {
            return true;
        }

        // if id is null(for create), return true
        if (!isset($id)) {
            return true;
        }

        if (is_numeric($id)) {

            // @phpstan-ignore-next-line
            $model = $this->getValueModel($id);
        } else {
            $model = $id;
        }

        if (!isset($model)) {
            return false;
        }

        // else, get model using value_authoritable.
        // if count > 0, return true.
        $rows = $model->getAuthoritable(SystemTableName::USER);
        if ($this->checkPermissionWithPivot($rows, $dataRole)) {
            return true;
        }

        // else, get model using value_authoritable. (only that system uses organization.)
        // if count > 0, return true.
        if (System::organization_available()) {
            $rows = $model->getAuthoritable(SystemTableName::ORGANIZATION);
            if ($this->checkPermissionWithPivot($rows, $dataRole)) {
                return true;
            }
        }

        // else, return false.
        return false;
    }

    /**
     * getValueModel($id, true), for a screen to show: the record the user cannot see through
     * the default scopes (a deleted user, for one) is read once for the request, not once per
     * cell of a list - getValueModel() keeps only what the scopes find.
     *
     * Only for showing: a write, or a check after one, asks getValueModel() itself.
     *
     * @param mixed $id
     * @return CustomValue|null
     */
    public function getValueModelWithTrashedForDisplay($id): ?CustomValue
    {
        $model = $this->getValueModel($id);
        if (isset($model) || static::isImpossibleId($id)) {
            return $model;
        }
        $id = static::idToFind($id);
        // with the prefix of the records kept for the request: forgotten when the login user changes
        System::syncModelCacheUser();
        $key = sprintf(Define::SYSTEM_KEY_SESSION_CUSTOM_VALUE_VALUE, $this->table_name, $id) . '.with_trashed';
        $model = System::requestSession($key, function () use ($id) {
            return getModelName($this->table_name)::withTrashed()->find($id) ?? false;
        });
        return $model instanceof CustomValue ? $model : null;
    }

    /**
     * hasCustomValueInDB(), for a screen to show: kept for the request. A list asks it for each
     * cell that shows a record the user may not see; the answer is the same for the same id.
     *
     * Only for showing: a write, or a check after one, asks hasCustomValueInDB() itself.
     *
     * @param mixed $custom_value_id
     * @return bool
     */
    public function hasCustomValueInDBForDisplay($custom_value_id): bool
    {
        if (static::isImpossibleId($custom_value_id)) {
            return false;
        }
        // with the prefix of the records kept for the request: forgotten when the login user changes
        System::syncModelCacheUser();
        $key = sprintf(Define::SYSTEM_KEY_SESSION_CUSTOM_VALUE_VALUE, $this->table_name, $custom_value_id) . '.in_db';
        return boolval(System::requestSession($key, function () use ($custom_value_id) {
            return $this->hasCustomValueInDB($custom_value_id);
        }));
    }

    /**
     * This custom value in DB.
     * *Remove permission global scope. Only check has or not
     *
     * @return bool if true, has in database.
     */

    // @phpstan-ignore-next-line
    public function hasCustomValueInDB($custom_value_id)
    {
        // the id column is an integer: a value that cannot be one matches no row
        if (static::isImpossibleId($custom_value_id)) {
            return false;
        }
        return $this->getValueModel()->withoutGlobalScopes([CustomValueModelScope::class])->where('id', static::idToFind($custom_value_id))->count() > 0;
    }

    /**
     * Get not data error code.
     * If not database, return NO_DATA. If has database, return PERMISSION_DENY
       *
     * @return ErrorCode
     */

    // @phpstan-ignore-next-line
    public function getNoDataErrorCode($custom_value_id)
    {
        if ($this->hasCustomValueInDB($custom_value_id)) {
            return ErrorCode::PERMISSION_DENY();
        } else {
            return ErrorCode::DATA_NOT_FOUND();
        }
    }

    /**
     * check permission with pivot
     */

    // @phpstan-ignore-next-line
    protected function checkPermissionWithPivot($rows, $role_key)
    {
        if (!isset($rows) || count($rows) == 0) {
            return false;
        }

        if (is_string($role_key)) {
            $role_key = [$role_key];
        }

        foreach ($rows as $row) {
            // check role permissions
            $r = toArray($row);
            $authoritable_type = array_get($r, 'pivot.authoritable_type') ?? array_get($r, 'authoritable_type');
            if (in_array($authoritable_type, $role_key)) {
                return true;
            }
        }

        return false;
    }

    /**
     *
     */

    // @phpstan-ignore-next-line
    public function allUserAccessable()
    {
        return !System::permission_available()
            || boolval($this->getOption('all_user_editable_flg'))
            || boolval($this->getOption('all_user_viewable_flg'))
            || boolval($this->getOption('all_user_accessable_flg'));
    }

    /**
     * Set Authoritable for grid. (For performance)
     *
     * @return void
     */

    // @phpstan-ignore-next-line
    public function setGridAuthoritable(Collection $custom_values)
    {
        $key = sprintf(Define::SYSTEM_KEY_SESSION_GRID_AUTHORITABLE, $this->id);

        System::requestSession($key, function () use ($custom_values) {
            // get custom_values_authoritable
            $values = \DB::table('custom_value_authoritables')
                ->where('parent_type', $this->table_name)
                ->whereIn('parent_id', $custom_values->pluck('id')->toArray())
                ->get(['authoritable_user_org_type', 'authoritable_target_id', 'authoritable_type', 'parent_id']);

            return $values;
        });
    }

    /**
     * @param $action_type
     * @return bool
     */

    // @phpstan-ignore-next-line
    public function formActionDisable($action_type)
    {
        $disable_actions = $this->getOption('form_action_disable_flg', []);
        return in_array($action_type, $disable_actions);
    }

    /**
     * @param $action_type
     * @return bool
     */

    // @phpstan-ignore-next-line
    public function gridFilterDisable($action_type)
    {
        $grid_filter_disable_flg = System::grid_filter_disable_flg() ?? [];
        return in_array($action_type, $grid_filter_disable_flg);
    }

    /**
     * User can access this custom value
     *
     * @return bool|ErrorCode
     */
    public function enableAccess()
    {
        if (!$this->hasPermission(Permission::AVAILABLE_ACCESS_CUSTOM_VALUE)) {
            return ErrorCode::PERMISSION_DENY();
        }

        return true;
    }

    /**
     * User can view this custom value
     *
     * @return ErrorCode|true
     */
    public function enableView()
    {
        if (!$this->hasPermission(Permission::AVAILABLE_VIEW_CUSTOM_VALUE)) {
            return ErrorCode::PERMISSION_DENY();
        }

        return true;
    }

    /**
     * User can create value custom value
     *
     * @param $checkFormAction
     * @return ErrorCode|true
     */

    // @phpstan-ignore-next-line
    public function enableCreate($checkFormAction = false)
    {
        if (!$this->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
            return ErrorCode::PERMISSION_DENY();
        }

        if ($checkFormAction && $this->formActionDisable(FormActionType::CREATE)) {
            return ErrorCode::FORM_ACTION_DISABLED();
        }

        if ($this->isOneRecord() && $this->getValueModel()->query()
                ->withoutGlobalScope(CustomValueModelScope::class)->exists()) {
            return ErrorCode::ONE_RECORD_ALREADY();
        }

        return true;
    }

    /**
     * User can edit value custom value
     * This function checks as table. If have to check as data, please call $custom_value->enableEdit().
     *
     * @param $checkFormAction
     * @return ErrorCode|true
     */

    // @phpstan-ignore-next-line
    public function enableEdit($checkFormAction = false)
    {
        if (!$this->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
            return ErrorCode::PERMISSION_DENY();
        }

        if ($checkFormAction && $this->formActionDisable(FormActionType::EDIT)) {
            return ErrorCode::FORM_ACTION_DISABLED();
        }

        return true;
    }

    /**
     * User can export this custom value
     *
     * @return ErrorCode|true
     */
    public function enableExport()
    {
        if (!$this->hasPermission(Permission::AVAILABLE_VIEW_CUSTOM_VALUE)) {
            return ErrorCode::PERMISSION_DENY();
        }

        if (!$this->hasPermission([Permission::CUSTOM_TABLE, Permission::CUSTOM_VALUE_EXPORT])) {
            return ErrorCode::PERMISSION_DENY();
        }

        if ($this->formActionDisable(FormActionType::EXPORT)) {
            return ErrorCode::FORM_ACTION_DISABLED();
        }

        return true;
    }

    /**
     * User can import this custom value
     *
     * @return ErrorCode|true
     */
    public function enableImport()
    {
        if (!$this->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
            return ErrorCode::PERMISSION_DENY();
        }

        if (!$this->hasPermission([Permission::CUSTOM_TABLE, Permission::CUSTOM_VALUE_IMPORT])) {
            return ErrorCode::PERMISSION_DENY();
        }

        if ($this->formActionDisable(FormActionType::IMPORT)) {
            return ErrorCode::FORM_ACTION_DISABLED();
        }

        return true;
    }

    /**
     * User can show trashed value
     *
     * @return ErrorCode|true
     */
    public function enableShowTrashed()
    {
        if (!$this->hasPermission([Permission::CUSTOM_TABLE, Permission::CUSTOM_VALUE_VIEW_TRASHED])) {
            return ErrorCode::PERMISSION_DENY();
        }

        return true;
    }

    /**
     * User can view customtable menu button
     *
     * @return bool
     */
    public function enableTableMenuButton()
    {
        if (boolval(config('exment.datalist_table_button_disabled', false))) {
            return false;
        }

        if (boolval(config('exment.datalist_table_button_disabled_user', false))) {
            return $this->hasPermission([Permission::CUSTOM_TABLE]);
        }

        return true;
    }

    /**
     * User can view customview menu button
     */

    // @phpstan-ignore-next-line
    public function enableViewMenuButton()
    {
        if (boolval(config('exment.datalist_view_button_disabled', false))) {
            return false;
        }

        if (boolval(config('exment.datalist_view_button_disabled_user', false))) {
            return $this->hasPermission([Permission::CUSTOM_TABLE]);
        }

        return true;
    }

    /**
     *
     */

    // @phpstan-ignore-next-line
    public function isOneRecord()
    {
        return $this->getOption('one_record_flg', false);
    }

    /**
     * get show positon for system values
     */

    // @phpstan-ignore-next-line
    public function getSystemValuesPosition()
    {
        $positon = $this->getOption('system_values_pos', ShowPositionType::DEFAULT);
        if ($positon == ShowPositionType::DEFAULT) {
            $positon = System::system_values_pos() ?? ShowPositionType::TOP;
        }
        return $positon;
    }

    /**
     * Barcode-related option keys that should be excluded when copying a table.
     *
     * @var array<int, string>
     */
    protected static $barcodeOptionKeys = [
        // QR code settings
        'active_qr_flg',
        'qr_use',
        'text_qr',
        'refer_column',
        'cell_width',
        'cell_height',
        'margin_left',
        'margin_top',
        'col_per_page',
        'row_per_page',
        'col_spacing',
        'row_spacing',
        'form_after_read',
        'action_after_read',
        // JAN code settings
        'active_jan_flg',
        'jan_use',
        'form_after_create_jan_code',
        'action_after_create_jan_code',
        'form_after_read_jan_code',
        'action_after_read_jan_code',
    ];

    /**
     * copy this table
     */

    // @phpstan-ignore-next-line
    public function copyTable($inputs = null, bool $include_view = false, bool $include_form = false)
    {
        \ExmentDB::transaction(function ($connect) use ($inputs, $include_view, $include_form) {
            // a copy starts as a JSON table: the storage metadata is not copied (O-2: default json)
            $new_table = $this->replicate(['suuid', 'storage_mode', 'storage_state', 'storage_generation'])->setRelations([]);
            foreach($inputs as $key => $input) {
                $new_table->{$key} = $input;
            }

            // Remove barcode-related options from the copied table
            foreach (static::$barcodeOptionKeys as $optionKey) {
                $new_table->setOption($optionKey, null);
            }
            // a copy is a new table: closed to AI until a system administrator opens it
            $new_table->setOption(\Exceedone\Exment\Services\Ai\AiDataFilter::TABLE_OPTION, null);

            $new_table->save();

            $replaceColumns = [];
            foreach ($this->custom_columns as $custom_column) {
                $new_column = $custom_column->replicate(['suuid']);
                $new_column->custom_table_id = $new_table->id;
                $new_column->save();
                // stack old column id => new column id
                $replaceColumns[$custom_column->id] = $new_column->id;
            }

            $targetOptions = ['unique1_id', 'unique2_id', 'unique3_id', 'compare_column1_id', 'compare_column2_id', 'table_label_id', 'share_column_id'];

            foreach($this->custom_column_multisettings as $custom_column_multi) {
                $new_setting = $custom_column_multi->replicate(['suuid']);
                $new_setting->custom_table_id = $new_table->id;

                // convert column id
                foreach ($targetOptions as $targetOption) {
                    $oldval = $custom_column_multi->getOption($targetOption);
                    if (isset($oldval) && array_key_exists($oldval, $replaceColumns)) {
                        $new_setting->setOption($targetOption, array_get($replaceColumns, $oldval));
                    }
                }
                $new_setting->save();
            }
            $custom_view_column_copy = function($custom_view_column, $new_view_id) use($new_table, $replaceColumns) {
                $new_view_column = $custom_view_column->replicate(['suuid']);
                $new_view_column->custom_view_id = $new_view_id;
                if ($custom_view_column->view_column_table_id == $this->id) {
                    $new_view_column->view_column_table_id = $new_table->id;
                } else {
                    $view_pivot_table_id = $custom_view_column->getOption('view_pivot_table_id');
                    $view_pivot_column_id = $custom_view_column->getOption('view_pivot_column_id');
                    if ($view_pivot_table_id == $this->id) {
                        $new_view_column->setOption('view_pivot_table_id', $new_table->id);
                        $new_view_column->setOption('view_pivot_column_id', array_get($replaceColumns, $view_pivot_column_id));
                    }
                }
                if ($custom_view_column->view_column_type == ConditionType::COLUMN) {
                    if ($custom_view_column->view_column_table_id == $this->id) {
                        $new_view_column->view_column_target_id = array_get($replaceColumns, $custom_view_column->view_column_target_id);
                    }
                }
                $new_view_column->save();
                return $new_view_column;
            };
 
            if ($include_view) {
                foreach($this->custom_views as $custom_view) {
                    if (!$this->isCopyTargetView($custom_view)) {
                        continue;
                    }
                    $new_view = $custom_view->replicate(['suuid']);
                    $new_view->custom_table_id = $new_table->id;
                    $new_view->save();

                    // copy custom_view_columns
                    foreach ($custom_view->custom_view_columns_cache as $custom_view_column) {
                        $custom_view_column_copy($custom_view_column, $new_view->id);
                    }
                    // copy custom_view_summaries
                    foreach ($custom_view->custom_view_summaries_cache as $custom_view_summary) {
                        $custom_view_column_copy($custom_view_summary, $new_view->id);
                    }
                    // copy custom_view_filters
                    foreach ($custom_view->custom_view_filters_cache as $custom_view_filter) {
                        $custom_view_column_copy($custom_view_filter, $new_view->id);
                    }
                    // copy custom_view_sorts
                    foreach ($custom_view->custom_view_sorts_cache as $custom_view_sort) {
                        $custom_view_column_copy($custom_view_sort, $new_view->id);
                    }
                    // copy custom_view_sorts
                    foreach ($custom_view->custom_view_grid_filters as $custom_view_grid_filter) {
                        $custom_view_column_copy($custom_view_grid_filter, $new_view->id);
                    }
                }
            }
 
            if ($include_form) {
                foreach($this->custom_forms as $custom_form) {
                    $new_form = $custom_form->replicate(['suuid']);
                    $new_form->custom_table_id = $new_table->id;
                    $new_form->save();

                    // copy custom_form_blocks
                    foreach ($custom_form->custom_form_blocks as $custom_form_block) {
                        if ($custom_form_block->form_block_type != FormBlockType::DEFAULT) {
                            continue;
                        }
                        $new_block = $custom_form_block->replicate();
                        $new_block->custom_form_id = $new_form->id;
                        $new_block->form_block_target_table_id = $new_table->id;
                        $new_block->save();
                        foreach ($custom_form_block->custom_form_columns as $custom_form_column) {
                            $new_form_column = $custom_form_column->replicate(['suuid']);
                            $new_form_column->custom_form_block_id = $new_block->id;
                            if ($custom_form_column->form_column_type == FormColumnType::COLUMN) {
                                $new_form_column->form_column_target_id = array_get($replaceColumns, $custom_form_column->form_column_target_id);
                            }
                            $new_form_column->save();

                            // copy file data when image tag
                            if ($custom_form_column->form_column_type == FormColumnType::OTHER) {
                                $column_form_column_name = FormColumnType::getOption(['id' => array_get($custom_form_column, 'form_column_target_id')])['column_name'] ?? null;
                                if ($column_form_column_name && $column_form_column_name == 'image') {
                                    $file = ExmentFile::getFileFromFormColumn($custom_form_column->id);
                                    if (isset($file)) {
                                        $new_file = $file->replicate(['uuid']);
                                        $new_file->custom_form_column_id = $new_form_column->id;
                                        $new_file->save();
                                    }
                                }
                            }
                        }
                    }
                }
            }

            return true;
        });

        return [
            'result'  => true,
            'toastr' => sprintf(exmtrans('common.message.success_execute')),
            'redirect' => admin_url('table'),
        ];
    }

    /**
     * check if copy target view.
     */

    // @phpstan-ignore-next-line
    protected function isCopyTargetView($custom_view): bool
    {
        if ($custom_view->view_type == ViewType::USER) {
            return false;
        }

        $custom_view_column_check = function($custom_view_column) {
            if ($custom_view_column->view_column_type != ConditionType::COLUMN &&
                $custom_view_column->view_column_type != ConditionType::SYSTEM &&
                $custom_view_column->view_column_type != ConditionType::COMMENT) {
                return false;
            }
            if ($custom_view_column->view_column_table_id != $this->id) {
                $view_pivot_table_id = $custom_view_column->getOption('view_pivot_table_id');
                if ($view_pivot_table_id != $this->id) {
                    return false;
                }
                $view_pivot_column_id = $custom_view_column->getOption('view_pivot_column_id');
                $view_pivot_column = CustomColumn::getEloquent($view_pivot_column_id);
                if (!$view_pivot_column || $view_pivot_column->custom_table_id != $this->id) {
                    return false;
                }
            }
            return true;
        };

        foreach ($custom_view->custom_view_columns_cache as $custom_view_column) {
            if (!$custom_view_column_check($custom_view_column)) {
                return false;
            }
        }
        foreach ($custom_view->custom_view_summaries_cache as $custom_view_summary) {
            if (!$custom_view_column_check($custom_view_summary)) {
                return false;
            }
        }
        foreach ($custom_view->custom_view_filters_cache as $custom_view_filters) {
            if (!$custom_view_column_check($custom_view_filters)) {
                return false;
            }
        }
        foreach ($custom_view->custom_view_sorts_cache as $custom_view_sorts) {
            if (!$custom_view_column_check($custom_view_sorts)) {
                return false;
            }
        }
        foreach ($custom_view->custom_view_grid_filters as $custom_view_grid_filter) {
            if (!$custom_view_column_check($custom_view_grid_filter)) {
                return false;
            }
        }
        return true;
    }

    /**
     * validate before value delete.
     */

    // @phpstan-ignore-next-line
    public function validateValueDestroy($id)
    {
        $ids = stringToArray($id);

        // demo mode: a user who can log in is not deleted
        if (!is_null($res = DemoMode::userDestroyError($this, $ids))) {
            return $res;
        }

        // check if data referenced
        if ($this->checkReferenced($this, $ids)) {
            return [
                'status'  => false,
                'message' => exmtrans('custom_value.help.reference_error'),
            ];
        }

        $relations = CustomRelation::getRelationsByParent($this, RelationType::ONE_TO_MANY);
        // check if child data referenced
        foreach ($relations as $relation) {
            $child_table = $relation->child_custom_table;
            // the integrity check sees every row, also the ones the deleting user may not view
            $list = getModelName($child_table)::withoutGlobalScope(CustomValueModelScope::class)->whereIn('parent_id', $ids)
                ->where('parent_type', $this->table_name)
                ->pluck('id')->all();
            if ($this->checkReferenced($child_table, $list)) {
                return [
                    'status'  => false,
                    'message' => exmtrans('custom_value.help.reference_error'),
                ];
            }
        }

        foreach ($ids as $target_id) {
            $custom_value = $this->getValueModel($target_id, true);
            if ($custom_value) {
                $res = Plugin::pluginValidateDestroy($custom_value);
                if (!empty($res)) {
                    return $res;
                }
                $custom_value->setValidationDestroy(true);
            }
        }
    }

    /**
     * check if data is referenced.
     */

    // @phpstan-ignore-next-line
    protected function checkReferenced($custom_table, $list)
    {
        if (is_nullorempty($list)) {
            return false;
        }
        foreach ($custom_table->getSelectedItems() as $item) {
            $model = getModelName(array_get($item, 'custom_table_id'));
            $column_name = array_get($item, 'column_name');
            // ignore mail_template reference from mail_send_log
            if ($custom_table->table_name == SystemTableName::MAIL_TEMPLATE &&
                $item->custom_table->table_name == SystemTableName::MAIL_SEND_LOG) {
                continue;
            }
            // $item is the referencing CustomColumn; its table is not looked up here
            $key = ValueKey::of(null, $item instanceof CustomColumn ? $item : (string)$column_name);
            // a multi-value column holds a list: match each element, not the list text
            // referencing rows count whoever may view them: the answer is only a yes/no, no row detail is returned
            $query = $model::withoutGlobalScope(CustomValueModelScope::class);
            if ($item instanceof CustomColumn && boolval($item->getOption('multiple_enabled'))) {
                if ($query->whereInArrayString($key, array_map('strval', toArray($list)))->exists()) {
                    return true;
                }
                continue;
            }
            if ($query->whereIn($key, $list)->exists()) {
                return true;
            }
        }
        return false;
    }
}
