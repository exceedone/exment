<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Database\Eloquent\ExtendedBuilder;
use Illuminate\Database\Eloquent\Builder;
use ExmentAdminCore\Admin\Facades\Admin;
use ExmentAdminCore\Admin\Grid\Linker;
use Exceedone\Exment\Services\Search\SearchService;
use Exceedone\Exment\Enums\ValueType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\UserSetting;
use Exceedone\Exment\Enums\TemplateImportResult;
use Exceedone\Exment\Enums\SummaryCondition;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\JoinedOrgFilterType;
use Exceedone\Exment\Enums\SearchType;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @phpstan-consistent-constructor
 * @property mixed $suuid
 * @property mixed $view_type
 * @property mixed $view_kind_type
 * @property mixed $view_view_name
 * @property mixed $default_flg
 * @property mixed $custom_table_id
 * @property mixed $created_user_id
 * @method static int count($columns = '*')
 * @method static ExtendedBuilder orderBy($column, $direction = 'asc')
 * @method static static create(array<mixed> $attributes = [])
 */
class CustomView extends ModelBase implements Interfaces\TemplateImporterInterface
{
    use Traits\ClearCacheTrait;
    use Traits\UseRequestSessionTrait;
    use Traits\AutoSUuidTrait;
    use Traits\DefaultFlgTrait;
    use Traits\TemplateTrait;
    use Traits\TemplateColumnRefTrait;
    use Traits\DatabaseJsonOptionTrait;
    use Traits\NameLocalesTrait;

    /** the names in the other languages (ISS02859): read by the API, written by the form */
    protected $appends = ['name_locales'];

    //protected $appends = ['view_calendar_target', 'pager_count'];
    //protected $appends = ['pager_count', 'condition_join'];
    protected $guarded = ['id', 'suuid'];
    protected $casts = ['options' => 'json', 'custom_options' => 'json'];

    /**
     * Option of a view of all the data: 1 while its columns are the ones Exment gave it (the view was
     * made by createDefaultView() of this version or later, and nobody saved it on the view page).
     * Views made before, views of templates and views a person saved do not have it.
     */
    public const OPTION_AUTO_COLUMNS = 'auto_columns';

    /** How many columns of its table a new list starts with when no column has the search index. */
    public const AUTO_COLUMN_COUNT = 6;

    /**
     * The name in the language of the user, when one is given for it (ISS02859): the
     * stored name otherwise, and always on the pages and in the code that edit or export it
     * (NameLocales).
     *
     * @param mixed $value the stored name
     * @return mixed
     */
    public function getViewViewNameAttribute($value)
    {
        $options = $this->getAttributeValue('options');
        return \Exceedone\Exment\Services\NameLocales::pick(is_array($options) ? $options : null, $value);
    }
    //protected $with = ['custom_table', 'custom_view_columns'];


    // @phpstan-ignore-next-line
    private $_grid_item;

    /**
     * Custom Value search service.
     *
     * @var SearchService|null
     */
    private $_search_service;


    // @phpstan-ignore-next-line
    public static $templateItems = [
        'excepts' => ['custom_table', 'target_view_name', 'view_calendar_target', 'pager_count', 'name_locales'],
        'uniqueKeys' => ['suuid'],
        'langs' => [
            'keys' => ['suuid'],
            'values' => ['view_view_name'],
        ],
        'uniqueKeyReplaces' => [
            [
                'replaceNames' => [
                    [
                        'replacingName' => 'custom_table_id',
                        'replacedName' => [
                            'table_name' => 'table_name',
                        ]
                    ]
                ],
                'uniqueKeyClassName' => CustomTable::class,
            ],
        ],
        'defaults' => [
            'view_type' => ViewType::SYSTEM,
            'view_kind_type' => ViewKindType::DEFAULT,
        ],
        'enums' => [
            'view_type' => ViewType::class,
            'view_kind_type' => ViewKindType::class,
        ],
        'children' =>[
            'custom_view_columns' => CustomViewColumn::class,
            'custom_view_filters' => CustomViewFilter::class,
            'custom_view_sorts' => CustomViewSort::class,
            'custom_view_summaries' => CustomViewSummary::class,
            'custom_view_grid_filters' => CustomViewGridFilter::class,
        ],
    ];


    /**
     * Kanban and gantt settings point at columns by numeric id, which is only
     * meaningful on the system that produced them. Swap those ids for
     * "table_name.column_name" so the view survives an import elsewhere.
     *
     * @param array<string, mixed> $array
     * @return void
     */
    protected static function exportReplaceJson(&$array)
    {
        $options = array_get($array, 'options');
        if (is_array($options)) {
            // a view of a template is a view somebody chose the columns of
            unset($options[static::OPTION_AUTO_COLUMNS]);
            $array['options'] = static::templateExportColumnRefs($options);
        }
    }


    /**
     * @param array<string, mixed> $json
     * @param array<string, mixed> $options
     * @return string
     */
    protected static function importReplaceJson(&$json, $options = [])
    {
        $viewOptions = array_get($json, 'options');
        if (is_array($viewOptions)) {
            $json['options'] = static::templateImportColumnRefs($viewOptions);
        }

        return TemplateImportResult::SUCCESS;
    }


    //public function custom_table()

    // @phpstan-ignore-next-line
    public function getCustomTableAttribute()
    {
        return CustomTable::getEloquent($this->custom_table_id);
        //return $this->belongsTo(CustomTable::class, 'custom_table_id');
    }


    /**
     * @return HasMany<CustomViewColumn, $this>
     */
    public function custom_view_columns(): HasMany
    {
        return $this->hasMany(CustomViewColumn::class, 'custom_view_id');
    }


    /**
     * @return HasMany<CustomViewFilter, $this>
     */
    public function custom_view_filters(): HasMany
    {
        return $this->hasMany(CustomViewFilter::class, 'custom_view_id');
    }


    /**
     * @return HasMany<CustomViewSort, $this>
     */
    public function custom_view_sorts(): HasMany
    {
        return $this->hasMany(CustomViewSort::class, 'custom_view_id');
    }


    /**
     * @return HasMany<CustomViewSummary, $this>
     */
    public function custom_view_summaries(): HasMany
    {
        return $this->hasMany(CustomViewSummary::class, 'custom_view_id');
    }


    /**
     * @return HasMany<CustomViewGridFilter, $this>
     */
    public function custom_view_grid_filters(): HasMany
    {
        return $this->hasMany(CustomViewGridFilter::class, 'custom_view_id');
    }


    /**
     * @return HasMany<DataShareAuthoritable, $this>
     */
    public function data_share_authoritables(): HasMany
    {
        return $this->hasMany(DataShareAuthoritable::class, 'parent_id')
            ->where('parent_type', '_custom_view');
    }

    /**
     * Children set on this instance by hand, or null to read them the usual way.
     *
     * The cached readers below look children up by custom_view_id, so a view
     * built in memory - the preview of settings that were never saved - would
     * find none of them, or worse, find the ones still saved under the same id.
     * Whatever was put on the relation is what this view is made of.
     *
     * @param string $relation
     * @return \Illuminate\Support\Collection<int, mixed>|null
     */
    protected function getSetRelationCache(string $relation)
    {
        if (!$this->relationLoaded($relation)) {
            return null;
        }

        return collect($this->getRelation($relation));
    }

    /**
     * get Custom columns using cache
     *
     * @return \Illuminate\Support\Collection<int, CustomViewColumn>
     */
    public function getCustomViewColumnsCacheAttribute()
    {
        if (!is_null($set = $this->getSetRelationCache('custom_view_columns'))) {
            return $set;
        }

        // PERF-EXPERIMENT: load only THIS view's columns (scoped, ~9 rows) instead of
        // hydrating ALL custom_view_columns in the system (~1549 rows) via hasManyCache.
        if (is_null($this->id)) {
            return $this->hasManyCache(CustomViewColumn::class, 'custom_view_id');
        }
        // Persistent cache (request memo + file cache) for this view's columns. Invalidated by the
        // model-save full-flush (CustomViewColumn extends ModelBase => add/remove/reorder a column
        // fires ClearCacheTrait::clearCacheTrait => System::clearCache()).
        return \Exceedone\Exment\Model\System::cache('cvcols_' . $this->id, function () {
            return $this->custom_view_columns()->get();
        });
    }

    /**
     * get Custom filters using cache
     *
     * @return \Illuminate\Support\Collection<int, CustomViewFilter>
     */
    public function getCustomViewFiltersCacheAttribute()
    {
        if (!is_null($set = $this->getSetRelationCache('custom_view_filters'))) {
            return $set;
        }

        return $this->hasManyCache(CustomViewFilter::class, 'custom_view_id');
    }

    /**
     * get Custom Sorts using cache
     *
     * @return \Illuminate\Support\Collection<int, CustomViewSort>
     */
    public function getCustomViewSortsCacheAttribute()
    {
        if (!is_null($set = $this->getSetRelationCache('custom_view_sorts'))) {
            return $set;
        }

        return $this->hasManyCache(CustomViewSort::class, 'custom_view_id');
    }

    /**
     * get Custom summaries using cache
     *
     * @return \Illuminate\Support\Collection<int, CustomViewSummary>
     */
    public function getCustomViewSummariesCacheAttribute()
    {
        return $this->hasManyCache(CustomViewSummary::class, 'custom_view_id');
    }


    // @phpstan-ignore-next-line
    public function getTableNameAttribute()
    {
        return $this->custom_table->table_name;
    }


    // @phpstan-ignore-next-line
    public function getFilterIsOrAttribute()
    {
        return $this->condition_join == 'or';
    }


    // @phpstan-ignore-next-line
    public function getGridItemAttribute()
    {
        if (isset($this->_grid_item)) {
            return $this->_grid_item;
        }

        $classname = ViewKindType::getGridItemClassName($this->view_kind_type);
        $this->_grid_item = $classname::getItem($this->custom_table, $this);

        return $this->_grid_item;
    }


    // @phpstan-ignore-next-line
    public function getCustomOption($key, $default = null)
    {
        return $this->getJson('custom_options', $key, $default);
    }

    // @phpstan-ignore-next-line
    public function setCustomOption($key, $val = null)
    {
        return $this->setJson('custom_options', $key, $val);
    }


    // @phpstan-ignore-next-line
    public function deletingChildren()
    {
        $this->custom_view_columns()->delete();
        $this->custom_view_filters()->delete();
        $this->custom_view_sorts()->delete();
        $this->custom_view_summaries()->delete();
        $this->custom_view_grid_filters()->delete();
        // delete data_share_authoritables
        DataShareAuthoritable::deleteDataAuthoritable($this);
    }

    protected static function boot()
    {
        parent::boot();

        static::saving(function ($model) {
            $model->prepareJson('options');
        });

        static::creating(function ($model) {
            $model->setDefaultFlgInTable('setDefaultFlgFilter', 'setDefaultFlgSet');
        });
        static::updating(function ($model) {
            $model->setDefaultFlgInTable('setDefaultFlgFilter', 'setDefaultFlgSet');
        });

        // delete event
        static::deleting(function ($model) {
            // Delete items
            $model->deletingChildren();
        });

        static::created(function ($model) {
            if ($model->view_type == ViewType::USER) {
                // save Authoritable
                DataShareAuthoritable::setDataAuthoritable($model);
            }
        });

        // add global scope
        static::addGlobalScope('showableViews', function (Builder $builder) {
            return static::showableViews($builder);
        });
    }


    // @phpstan-ignore-next-line
    protected function setDefaultFlgFilter($query)
    {
        $query->where('view_type', $this->view_type);

        if ($this->view_type == ViewType::USER) {
            $query->where('created_user_id', \Exment::getUserId());
        }
    }


    // @phpstan-ignore-next-line
    protected function setDefaultFlgSet()
    {
        // set if only this flg is system
        if ($this->view_type == ViewType::SYSTEM) {
            $this->default_flg = true;
        }
    }

    // custom function --------------------------------------------------

    /**
     * get search service.
     */
    public function getSearchService(): SearchService
    {
        if (!$this->_search_service) {
            $this->_search_service = new SearchService($this->custom_table);
        }
        return $this->_search_service;
    }

    /**
     * reset search service.
     */

    // @phpstan-ignore-next-line
    public function resetSearchService()
    {
        $this->_search_service = null;
    }

    /**
     * set search service.
     */

    // @phpstan-ignore-next-line
    public function setSearchService(SearchService $service)
    {
        $this->_search_service = $service;
    }


    /**
     * get eloquent using request settion.
     * now only support only id.
     */

    // @phpstan-ignore-next-line
    public static function getEloquent($id, $withs = [])
    {
        if (strlen_ex($id) == 20) {
            return static::getEloquentDefault($id, $withs, 'suuid');
        }

        return static::getEloquentDefault($id, $withs, 'id');
    }


    /**
     * Get database query
     *
     * @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
     * @param array $options
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */

    // @phpstan-ignore-next-line
    public function getQuery($query, array $options = [])
    {
        return $this->grid_item->getQuery($query, $options);
    }


    /**
     * set laravel-admin grid using custom_view
     */

    // @phpstan-ignore-next-line
    public function setGrid($grid)
    {
        return $this->grid_item->setGrid($grid);
    }


    /**
     * Get data paginate. default or summary
     */

    // @phpstan-ignore-next-line
    public function getDataPaginate($options = [])
    {
        $options = array_merge([
            'paginate' => true,
            'maxCount' => System::datalist_pager_count() ?? 5,
            'target_view' => $this,
            'query' => null,
            'grid' => null,
            'isApi' => false,
        ], $options);

        if ($this->view_kind_type == ViewKindType::AGGREGATE) {
            $query = $options['query'] ?? $this->custom_table->getValueQuery();
            $query = $this->getQuery($query, $options);
            return boolval($options['simplePaginate'] ?? false) ? $query->simplePaginate($options['maxCount']) : $query->paginate($options['maxCount']);
        }

        // search all data using index --------------------------------------------------
        $paginate = $this->custom_table->searchValue(null, $options);
        return $paginate;
    }


    /**
     * set DataTable using custom_view
     * @return array $headers : header items, $bodies : body items.
     */

    // @phpstan-ignore-next-line
    public function convertDataTable($datalist, $options = [])
    {
        $options = array_merge(
            [
                'action_callback' => null,
                'appendLink' => true,
                'valueType' => ValueType::HTML,
            ],
            $options
        );
        $custom_table = $this->custom_table;
        // get custom view columns and custom view summaries
        $view_column_items = $this->getSummaryIndexAndViewColumns();

        // create headers and column_styles
        $headers = [];
        $columnStyles = [];
        $columnClasses = [];
        $columnItems = [];

        foreach ($view_column_items as $view_column_item) {
            $item = array_get($view_column_item, 'item');
            $headers[] = $item
                ->column_item
                ->label(array_get($item, 'view_column_name'))
                ->label();

            $columnStyles[] = $item->column_item->gridStyle();
            $columnClasses[] = 'column-' . esc_html($item->column_item->name()) . ($item->column_item->indexEnabled() ? ' column-' . $item->column_item->index() : '');
            $columnItems[] = $item->column_item;
        }
        if (boolval($options['appendLink']) && $this->view_kind_type != ViewKindType::AGGREGATE) {
            $headers[] = trans('admin.action');
        }

        // get table bodies
        $bodies = [];
        if (isset($datalist)) {
            // What each column sets on its item is the same for every row: read once (the
            // options of a view column are decoded on every read), set on every cell as before.
            $valueType = ValueType::getEnum($options['valueType']);
            $cellColumns = [];
            foreach ($view_column_items as $view_column_item) {
                $column = array_get($view_column_item, 'item');
                $cellOptions = [];
                if ($this->view_kind_type == ViewKindType::AGGREGATE) {
                    $summary_condition = array_get($column, 'view_summary_condition');
                    $cellOptions[] = [
                        'summary' => true,
                        'summary_index' => array_get($view_column_item, 'index'),
                        'summary_condition' => $summary_condition,
                        'group_condition' => array_get($column, 'view_group_condition'),
                        'disable_currency_symbol' => ($summary_condition == SummaryCondition::COUNT),
                    ];
                }
                $cellOptions[] = [
                    'view_pivot_column' => $column->view_pivot_column_id ?? null,
                    'view_pivot_table' => $column->view_pivot_table_id ?? null,
                    'grid_column' => true,
                    'grid_preset' => $column->getOption('grid_preset'),
                ];
                $cellColumns[] = [$column->column_item, $cellOptions];
            }

            foreach ($datalist as $data) {
                $body_items = [];
                foreach ($cellColumns as [$item, $cellOptions]) {
                    foreach ($cellOptions as $cellOption) {
                        $item->options($cellOption);
                    }
                    $body_items[] = isset($valueType) ? $valueType->getCustomValue($item, $data) : null;
                }

                $link = '';
                if (isset($options['action_callback'])) {
                    $options['action_callback']($link, $custom_table, $data);
                }

                ///// add show and edit link
                if (boolval($options['appendLink']) && $this->view_kind_type != ViewKindType::AGGREGATE) {
                    // using role
                    $link .= (new Linker())
                        ->url(admin_urls('data', array_get($custom_table, 'table_name'), array_get($data, 'id')))
                        //->linkattributes(['style' => "margin:0 3px;"])
                        ->icon('fa-eye')
                        ->tooltip(trans('admin.show'))
                        ->render();
                    if ($data->enableEdit(true) === true) {
                        $link .= (new Linker())
                            ->url(admin_urls('data', array_get($custom_table, 'table_name'), array_get($data, 'id'), 'edit'))
                            ->icon('fa-edit')
                            ->tooltip(trans('admin.edit'))
                            ->render();
                    }
                    // add hidden item about data id
                    $link .= '<input type="hidden" data-id="'.array_get($data, 'id').'" />';
                    $body_items[] = $link;
                }

                // add items to body
                $bodies[] = $body_items;
            }
        }

        //return headers, bodies
        return [$headers, $bodies, $columnStyles, $columnClasses, $columnItems];
    }

    /**
     * get alldata view using table
     *
     * @param mixed $tableObj table_name, object or id eic
     * @return CustomView
     */
    public static function getAllData($tableObj)
    {
        $tableObj = CustomTable::getEloquent($tableObj);

        // get all data view
        $view = $tableObj->custom_views()->where('view_kind_type', ViewKindType::ALLDATA)->first();

        // if all data view is not exists, create view
        if (!isset($view)) {
            $view = static::createDefaultView($tableObj);
        }

        // if target form doesn't have columns, add columns for has_index_columns columns.
        if (is_null($view->custom_view_columns_cache) || count($view->custom_view_columns_cache) == 0) {
            // copy default view
            $fromview = $tableObj->custom_views()
                ->where('view_kind_type', ViewKindType::DEFAULT)
                ->where('default_flg', true)
                ->first();

            // get view id for after
            if (isset($fromview)) {
                $view->copyFromDefaultViewColumns($fromview);
            }
            // not fromview, create index columns
            else {
                $view->createDefaultViewColumns(true);
            }

            // re-get view (reload view_columns)
            $view = static::find($view->id);
        }

        return $view;
    }

    /**
     * get default view using table
     *
     * @param mixed $tableObj table_name, object or id eic
     * @param boolean $getSettingValue if true, getting from UserSetting table
     * @param boolean $is_dashboard call by dashboard
     * @return CustomView|null
     */
    public static function getDefault($tableObj, $getSettingValue = true, $is_dashboard = false)
    {
        $user = Admin::user();
        $tableObj = CustomTable::getEloquent($tableObj);

        // get request
        $request = request();

        // get view using query
        if (!is_null($request->input('view'))) {
            $suuid = $request->input('view');
            // if query has view id, set view.
            $view = static::findBySuuid($suuid);

            // not match table id, reset view
            if (isset($view) && !isMatchString($view->custom_table_id, $tableObj->id)) {
                $view = null;
            }

            // set user_setting
            if (isset($view) && !is_null($user) && !$is_dashboard) {
                $user->setSettingValue(implode(".", [UserSetting::VIEW, $tableObj->table_name]), $suuid);
            }
        }
        // if url doesn't contain view query, get view user setting.
        if (!isset($view) && !is_null($user) && $getSettingValue) {
            // get suuid
            $suuid = $user->getSettingValue(implode(".", [UserSetting::VIEW, $tableObj->table_name]));
            $view = CustomView::findBySuuid($suuid);

            // not match table id, reset view
            if (isset($view) && !isMatchString($view->custom_table_id, $tableObj->id)) {
                $view = null;
            }
        }
        // if url doesn't contain view query, get custom view. first
        if (!isset($view)) {
            $view = static::allRecordsCache(function ($record) use ($tableObj) {
                return array_get($record, 'custom_table_id') == $tableObj->id
                    && array_get($record, 'default_flg') == true
                    && array_get($record, 'view_type') == ViewType::SYSTEM
                    && array_get($record, 'view_kind_type') != ViewKindType::FILTER;
            })->first();
        }

        // if default view is not setting, show all data view
        if (!isset($view)) {
            // get all data view
            $alldata = static::allRecordsCache(function ($record) use ($tableObj) {
                return array_get($record, 'custom_table_id') == $tableObj->id
                    && array_get($record, 'view_kind_type') == ViewKindType::ALLDATA;
            })->first();
            // if all data view is not exists, create view and column
            if (!isset($alldata)) {
                $alldata = static::createDefaultView($tableObj);
                // with the indexed columns, as getAllData does: the list must not depend on which page opened the table first
                $alldata->createDefaultViewColumns(true);
            }
            $view = $alldata;
        }

        // if target form doesn't have columns, add columns for has_index_columns columns.
        if (is_null($view->custom_view_columns_cache) || count($view->custom_view_columns_cache) == 0) {
            // get view id for after
            $view->createDefaultViewColumns();

            // re-get view (reload view_columns)
            $view = static::find($view->id);
        }

        return $view;
    }


    // @phpstan-ignore-next-line
    protected static function showableViews($query)
    {
        $query->where('view_type', ViewType::SYSTEM);

        $user = \Exment::user();
        if (!isset($user)) {
            return;
        }

        if (!hasTable(getDBTableName(SystemTableName::USER, false)) || !hasTable(getDBTableName(SystemTableName::ORGANIZATION, false))) {
            return;
        }

        $query->orWhere(function ($query) use ($user) {
            $query->where('view_type', ViewType::USER);

            // filtered created_user, and shared others.
            $query->where(function ($query) use ($user) {
                $query->where('created_user_id', $user->getUserId())
                    ->orWhereHas('data_share_authoritables', function ($query) use ($user) {
                        $enum = JoinedOrgFilterType::getEnum(System::org_joined_type_custom_value(), JoinedOrgFilterType::ONLY_JOIN);
                        $query->whereInMultiple(
                            ['authoritable_user_org_type', 'authoritable_target_id'],
                            $user->getUserAndOrganizationIds($enum),
                            true
                        );
                    });
            });
        });
    }


    // @phpstan-ignore-next-line
    public static function createDefaultView($tableObj)
    {
        $tableObj = CustomTable::getEloquent($tableObj);

        $view = new CustomView();
        $view->custom_table_id = $tableObj->id;
        $view->view_type = ViewType::SYSTEM;
        $view->view_kind_type = ViewKindType::ALLDATA;
        $view->view_view_name = exmtrans('custom_view.alldata_view_name');
        // its name in the other languages (ISS02998): a name of Exment, not one somebody wrote
        $options = is_array($view->options) ? $view->options : [];
        // its columns are the ones Exment gives it, until somebody saves it on the view page
        $options[static::OPTION_AUTO_COLUMNS] = 1;
        $view->options = $options + static::alldataNameLocales(strval($view->view_view_name));
        $view->saveOrFail();

        return $view;
    }

    /**
     * Whether the columns of this view are still the ones Exment gave it (OPTION_AUTO_COLUMNS).
     */
    public function hasAutoColumns(): bool
    {
        return $this->view_kind_type == ViewKindType::ALLDATA && boolval($this->getOption(static::OPTION_AUTO_COLUMNS));
    }

    /**
     * Somebody saved this view on the view page: its columns are theirs from now on.
     */
    public function endAutoColumns(): void
    {
        if (!boolval($this->getOption(static::OPTION_AUTO_COLUMNS))) {
            return;
        }
        // 0, not forgotten: a key that is missing is put back from the stored value (prepareJson)
        $this->setOption(static::OPTION_AUTO_COLUMNS, 0);
        $this->save();
    }

    /**
     * A workflow starts on the table: the views of all the data of the table whose columns are still
     * the ones Exment gave them show its status (addWorkflowStatusColumn()).
     *
     * @param mixed $custom_table_id
     */
    public static function showWorkflowStatus($custom_table_id): void
    {
        $views = static::query()
            ->where('custom_table_id', $custom_table_id)
            ->where('view_kind_type', ViewKindType::ALLDATA)
            ->get();
        foreach ($views as $view) {
            $view->addWorkflowStatusColumn();
        }
    }

    /**
     * A view column of this view for the status of the workflow, not saved yet.
     */
    protected function newWorkflowStatusColumn(int $order): CustomViewColumn
    {
        $view_column = new CustomViewColumn();
        $view_column->custom_view_id = $this->id;
        $view_column->view_column_target = SystemColumn::WORKFLOW_STATUS;
        $view_column->order = $order;
        return $view_column;
    }

    /**
     * Add the status of the workflow to this view, right after the first column of the table in it
     * (the columns after it move one place; without a column of the table: before the dates at its
     * end). Only a view of all the data whose columns are still the ones Exment gave it
     * (hasAutoColumns()), that has its columns already, and once.
     *
     * @return bool whether the column was added
     */
    public function addWorkflowStatusColumn(): bool
    {
        if (!$this->hasAutoColumns()) {
            return false;
        }
        $columns = $this->custom_view_columns()->get();
        // not filled yet: createDefaultViewColumns() adds the status when it fills the view
        if ($columns->count() == 0) {
            return false;
        }
        $statusId = array_get(SystemColumn::getOption(['name' => SystemColumn::WORKFLOW_STATUS]), 'id');
        foreach ($columns as $column) {
            if ($column->view_column_type == ConditionType::WORKFLOW && $column->view_column_target_id == $statusId) {
                return false;
            }
        }

        // in the order the list shows them
        $sorted = $columns->all();
        usort($sorted, function ($a, $b) {
            return [intval($a->order), intval($a->id)] <=> [intval($b->order), intval($b->id)];
        });

        // the dates at the end of the list (the footer of the system columns)
        $footerIds = [];
        foreach (SystemColumn::getOptions(['footer' => true]) as $option) {
            $footerIds[] = array_get($option, 'id');
        }

        // after the first column of the table; without one, after the last column that is not a date
        $after = null;
        foreach ($sorted as $index => $column) {
            if ($column->view_column_type == ConditionType::COLUMN && $column->view_column_table_id == $this->custom_table_id) {
                $after = $index;
                break;
            }
        }
        if (is_null($after)) {
            foreach ($sorted as $index => $column) {
                if (!($column->view_column_type == ConditionType::SYSTEM && in_array($column->view_column_target_id, $footerIds))) {
                    $after = $index;
                }
            }
        }

        $order = is_null($after) ? 1 : intval($sorted[$after]->order) + 1;
        $this->newWorkflowStatusColumn($order)->save();

        // the columns after it keep their order: each moves only as far as it has to
        foreach ($sorted as $index => $column) {
            if (!is_null($after) && $index <= $after) {
                continue;
            }
            if (intval($column->order) <= $order) {
                $column->order = ++$order;
                $column->save();
            } else {
                $order = intval($column->order);
            }
        }

        \Exceedone\Exment\Model\System::clearRequestSession('cvcols_' . $this->id);
        return true;
    }

    /**
     * The first columns of the table, for a new list of a table none of whose columns has the search
     * index: in the order of the column page, without the types that are long or are files.
     *
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    protected function firstColumnsOfTable(): \Illuminate\Support\Collection
    {
        $tableId = $this->custom_table_id;
        return CustomColumn::query()
            ->where('custom_table_id', $tableId)
            ->whereNotIn('column_type', static::notAutoColumnTypes())
            ->orderBy('order')
            ->orderBy('id')
            ->take(static::AUTO_COLUMN_COUNT)
            ->get();
    }

    /**
     * The column types that do not fit a list: never given to a list by Exment (long text, editor,
     * file, image).
     *
     * @return string[]
     */
    public static function notAutoColumnTypes(): array
    {
        return [
            \Exceedone\Exment\Enums\ColumnType::TEXTAREA,
            \Exceedone\Exment\Enums\ColumnType::EDITOR,
            \Exceedone\Exment\Enums\ColumnType::FILE,
            \Exceedone\Exment\Enums\ColumnType::IMAGE,
        ];
    }

    /**
     * Whether the column page offers "add to the default view" switched on for a new column of the
     * table: only while the list of the table is a view of all the data whose columns are still the
     * ones Exment gave it (or is not made yet), and it shows fewer than AUTO_COLUMN_COUNT columns of
     * the table. Any other view: off, as before. A column of a type that does not fit a list (long
     * text, editor, file, image) is always offered off.
     *
     * @param mixed $tableObj table_name, object or id
     * @param string|null $columnType the type of the new column; null: not chosen yet
     */
    public static function addsNewColumnByDefault($tableObj, ?string $columnType = null): bool
    {
        if (!is_null($columnType) && in_array($columnType, static::notAutoColumnTypes(), true)) {
            return false;
        }
        $tableObj = CustomTable::getEloquent($tableObj);
        if (!isset($tableObj)) {
            return false;
        }
        // the view the column page adds the column to: getDefault() without the setting of the user
        $view = static::query()
            ->where('custom_table_id', $tableObj->id)
            ->where('default_flg', true)
            ->where('view_type', ViewType::SYSTEM)
            ->where('view_kind_type', '<>', ViewKindType::FILTER)
            ->orderBy('id')
            ->first();
        if (!($view instanceof CustomView)) {
            $view = static::query()
                ->where('custom_table_id', $tableObj->id)
                ->where('view_kind_type', ViewKindType::ALLDATA)
                ->orderBy('id')
                ->first();
        }
        if (!($view instanceof CustomView)) {
            // made when the column is saved, with the first columns of the table
            return CustomColumn::query()->where('custom_table_id', $tableObj->id)->count() < static::AUTO_COLUMN_COUNT;
        }
        if (!$view->hasAutoColumns()) {
            return false;
        }
        return $view->custom_view_columns()->where('view_column_type', ConditionType::COLUMN)->count() < static::AUTO_COLUMN_COUNT;
    }

    /**
     * The name of the view of all the data in each language of Exment (locale => name).
     *
     * @return array<string, string>
     */
    public static function alldataNames(): array
    {
        $names = [];
        foreach (glob(exment_package_path('resources/lang/*'), GLOB_ONLYDIR) ?: [] as $dir) {
            $locale = basename($dir);
            $name = trans('exment::exment.custom_view.alldata_view_name', [], $locale);
            if (is_string($name) && $name !== '' && $name !== 'exment::exment.custom_view.alldata_view_name') {
                $names[$locale] = $name;
            }
        }
        return $names;
    }

    /**
     * The other languages of a view of all the data still named as Exment names it ($stored, in one
     * of its languages): name_locale_<locale> => the name in that language. Nothing for a name
     * somebody changed.
     *
     * @return array<string, string>
     */
    public static function alldataNameLocales(string $stored): array
    {
        $names = static::alldataNames();
        if (!in_array(trim($stored), array_map('trim', $names), true)) {
            return [];
        }
        $out = [];
        foreach ($names as $locale => $name) {
            if (trim($name) !== trim($stored)) {
                $out[\Exceedone\Exment\Services\NameLocales::key($locale)] = $name;
            }
        }
        return $out;
    }

    /**
     * filter target model
     */

    // @phpstan-ignore-next-line
    public function filterModel($model, $options = [])
    {
        $options = array_merge([
            'sort' => false, // v4.0.0, default is false
            'callback' => null,
        ], $options);

        // if simple eloquent, throw
        if ($model instanceof \Illuminate\Database\Eloquent\Model) {
            throw new \Exception();
        }

        // view filter setting --------------------------------------------------
        // has $custom_view, filter
        if ($options['callback'] instanceof \Closure) {
            call_user_func($options['callback'], $model);
        } else {
            $this->setValueFilters($model);
        }

        if (boolval($options['sort'])) {
            $this->setValueSort($model);
        }

        // Append query
        $this->custom_table->appendSubQuery($model, $this);

        ///// We don't need filter using role here because filter auto using global scope.

        return $model;
    }


    /**
     * filter and sort target model
     */

    // @phpstan-ignore-next-line
    public function filterSortModel($query, $options = [])
    {
        $options = array_merge([
            'sort' => true,
        ], $options);
        return $this->filterModel($query, $options);
    }


    /**
     * Create default columns
     *
     * @param boolean $appendIndexColumn if true, append custom column has index
     */

    // @phpstan-ignore-next-line
    public function createDefaultViewColumns($appendIndexColumn = false)
    {
        $view_columns = [];

        // append system column function
        $systemColumnFunc = function ($isHeader, &$view_columns) {
            $filter = ['default' => true, ($isHeader ? 'header' : 'footer') => true];
            // set default view_column
            foreach (SystemColumn::getOptions($filter) as $view_column_system) {
                $view_column = new CustomViewColumn();
                $view_column->custom_view_id = $this->id;
                $view_column->view_column_target = array_get($view_column_system, 'name');
                $view_column->order = array_get($view_column_system, 'order');
                $view_columns[] = $view_column;
            }
        };

        // append system header
        $systemColumnFunc(true, $view_columns);

        // if $appendIndexColumn is true, append index column
        if ($appendIndexColumn) {
            $custom_columns = $this->custom_table->getSearchEnabledColumns();
            // no column has the search index: a new list starts with the first columns of the table
            // (only a view made as OPTION_AUTO_COLUMNS says; any other view as before)
            if (count($custom_columns) == 0 && $this->hasAutoColumns()) {
                $custom_columns = $this->firstColumnsOfTable();
            }
            // a table with a workflow: its status right after the first column of the table, so that
            // a narrow screen shows it without scrolling sideways (only a view made as
            // OPTION_AUTO_COLUMNS says; any other view as before)
            $statusWaits = $this->hasAutoColumns() && !is_null(Workflow::getWorkflowByTable($this->custom_table));
            $order = 20;
            foreach ($custom_columns as $custom_column) {
                $view_column = new CustomViewColumn();
                $view_column->custom_view_id = $this->id;
                $view_column->view_column_type = ConditionType::COLUMN;
                $view_column->view_column_table_id = $custom_column->custom_table_id;
                $view_column->view_column_target_id = array_get($custom_column, 'id');
                $view_column->order = $order++;
                $view_columns[] = $view_column;

                if ($statusWaits) {
                    $view_columns[] = $this->newWorkflowStatusColumn($order++);
                    $statusWaits = false;
                }
            }
            // no column of the table in the list: the status alone, before the dates
            if ($statusWaits) {
                $view_columns[] = $this->newWorkflowStatusColumn($order++);
            }
        }

        // append system footer
        $systemColumnFunc(false, $view_columns);

        $this->custom_view_columns()->saveMany($view_columns);
        // invalidate the per-view scoped cache (see getCustomViewColumnsCacheAttribute)
        \Exceedone\Exment\Model\System::clearRequestSession('cvcols_' . $this->id);
        return $view_columns;
    }

    /**
     * copy from default view columns
     *
     * @param CustomView|null $fromView copied target view
     */

    // @phpstan-ignore-next-line
    public function copyFromDefaultViewColumns(?CustomView $fromView)
    {
        $view_columns = [];

        if (!isset($fromView)) {
            return [];
        }

        // set from view column
        foreach ($fromView->custom_view_columns_cache as $from_view_column) {
            $view_column = new CustomViewColumn();
            $view_column->custom_view_id = $this->id;
            $view_column->view_column_target = array_get($from_view_column, 'view_column_target');
            $view_column->order = array_get($from_view_column, 'order');
            $view_column->options = array_get($from_view_column, 'options');
            $view_columns[] = $view_column;
        }

        $this->custom_view_columns()->saveMany($view_columns);
        // invalidate the per-view scoped cache (see getCustomViewColumnsCacheAttribute)
        \Exceedone\Exment\Model\System::clearRequestSession('cvcols_' . $this->id);
        return $view_columns;
    }

    /**
     * set value filters
     */

    // @phpstan-ignore-next-line
    public function setValueFilters($query)
    {
        // If summary, call setSummaryValueFilters.
        if ($this->view_kind_type == ViewKindType::AGGREGATE) {
            return $this->setSummaryValueFilters($query);
        }

        // Cannot use $custom_view_filters_cache because summary to grid, use custom_view_filters directly.
        $custom_view_filters = $this->custom_view_filters;

        if ($custom_view_filters->count() > 0) {
            $service = $this->getSearchService()->setQuery($query);
            foreach ($custom_view_filters as $filter) {
                $service->setRelationJoin($filter);
            }

            $func = boolval($this->condition_reverse)? 'whereNot': 'where';
            $query->{$func}(function ($query) use ($custom_view_filters, $service) {
                foreach ($custom_view_filters as $filter) {
                    $service->whereCustomViewFilter($filter, $this->filter_is_or, $query);
                }
            });
        }

        return $query;
    }


    /**
     * set summary value filters
     */

    // @phpstan-ignore-next-line
    protected function setSummaryValueFilters($query)
    {
        // Cannot use $custom_view_filters_cache because summary to grid, use custom_view_filters directly.
        $custom_view_filters = $this->custom_view_filters;

        if ($custom_view_filters->count() > 0) {
            $service = $this->getSearchService()->setQuery($query);

            // Get $relationTables.
            // If summary sub query, set filter to sub query.
            $relationTables = [];
            foreach ($custom_view_filters as $filter) {
                $relationTable = $service->setRelationJoin($filter, [
                    'asSummary' => true,
                ]);
                $relationTables[] = $relationTable;

                // if has sub query(for child relation), set filter to sub query
                if ($relationTable && SearchType::isSummarySearchType($relationTable->searchType)) {
                    $relationTable->subQueryCallbacks[] = function ($subquery, $relationTable) use ($service, $filter) {
                        $service->whereCustomViewFilter($filter, $this->filter_is_or, $subquery);
                    };
                }
            }

            $query->where(function ($query) use ($relationTables, $custom_view_filters, $service) {
                foreach ($custom_view_filters as $index => $filter) {
                    $relationTable = $relationTables[$index];
                    // If filter is not already setted, call.
                    if (!$relationTable || !SearchType::isSummarySearchType($relationTable->searchType)) {
                        $service->whereCustomViewFilter($filter, $this->filter_is_or, $query);
                    }
                }
            });
        }

        return $query;
    }

    /**
     * set value sort
     *
     * @deprecated Please use sortModel func.
     */

    // @phpstan-ignore-next-line
    public function setValueSort($model)
    {
        return $this->sortModel($model);
    }

    /**
     * set value sort
     */

    // @phpstan-ignore-next-line
    public function sortModel($query)
    {
        // if request has "_sort", not executing
        if (request()->has('_sort')) {
            return $query;
        }

        $service = $this->getSearchService()->setQuery($query);
        $service->addSelect();

        foreach ($this->custom_view_sorts_cache as $custom_view_sort) {
            $service->orderByCustomViewSort($custom_view_sort);
        }

        return $query;
    }


    /**
     * Get arrays about Summary Column and custom_view_columns and custom_view_summaries
     *
     * @return array
     */

    // @phpstan-ignore-next-line
    public function getSummaryIndexAndViewColumns()
    {
        $results = [];
        // set grouping columns
        foreach ($this->custom_view_columns_cache as $custom_view_column) {
            $results[] = [
                'index' => ViewKindType::DEFAULT . '_' . $custom_view_column->id,
                'item' => $custom_view_column,
            ];
        }
        // set summary columns
        foreach ($this->custom_view_summaries_cache as $custom_view_summary) {
            $results[] = [
                'index' => ViewKindType::AGGREGATE . '_' . $custom_view_summary->id,
                'item' => $custom_view_summary,
            ];
            $item = $custom_view_summary->column_item;
        }

        return $results;
    }

    /**
     * get view columns select options. It contains system column(ex. id, suuid, created_at, updated_at), and table columns.
     * @param bool $is_y
     */

    // @phpstan-ignore-next-line
    public function getViewColumnsSelectOptions(bool $is_y): array
    {
        $options = [];

        // is summary view
        if ($this->view_kind_type == ViewKindType::AGGREGATE) {
            // if x column, set x as chart column
            if (!$is_y) {
                $options[] = ['id' => Define::CHARTITEM_LABEL, 'text' => exmtrans('chart.chartitem_label')];
            }
            // set as y
            else {
                foreach ($this->custom_view_columns_cache as $custom_view_column) {
                    $this->setViewColumnsOptions($options, ViewKindType::DEFAULT, $custom_view_column, true);
                }

                foreach ($this->custom_view_summaries_cache as $custom_view_summary) {
                    $this->setViewColumnsOptions($options, ViewKindType::AGGREGATE, $custom_view_summary, true);
                }
            }
        } else {
            // set as default view
            if (!$is_y) {
                $options[] = ['id' => Define::CHARTITEM_LABEL, 'text' => exmtrans('chart.chartitem_label')];
            }

            foreach ($this->custom_view_columns_cache as $custom_view_column) {
                $this->setViewColumnsOptions($options, ViewKindType::DEFAULT, $custom_view_column, $is_y ? true : null);
            }
        }

        return $options;
    }


    // @phpstan-ignore-next-line
    protected function setViewColumnsOptions(&$options, $view_kind_type, $custom_view_column, ?bool $is_number)
    {
        $option = $this->getSelectColumn($view_kind_type, $custom_view_column);
        if (is_null($is_number) || array_get($option, 'is_number') === $is_number) {
            $options[] = $option;
        }
    }


    // @phpstan-ignore-next-line
    protected function getSelectColumn($column_type, $custom_view_column)
    {
        $condition_item = $custom_view_column->condition_item;
        $view_column_id = $column_type . '_' . array_get($custom_view_column, 'id');

        $column_view_name = $condition_item ? $condition_item->getSelectColumnText($custom_view_column, $this->custom_table) : null;
        $is_number = $condition_item ? $condition_item->isSelectColumnNumber($custom_view_column) : false;

        if (array_get($custom_view_column, 'view_summary_condition') == SummaryCondition::COUNT) {
            $is_number = true;
        }
        return ['id' => $view_column_id, 'text' => $column_view_name, 'is_number' => $is_number];
    }


    // @phpstan-ignore-next-line
    public function getViewCalendarTargetAttribute()
    {
        $custom_view_columns = $this->custom_view_columns_cache;
        if (count($custom_view_columns) > 0) {
            return $custom_view_columns[0]->view_column_target;
        }
        return null;
    }


    // @phpstan-ignore-next-line
    public function setViewCalendarTargetAttribute($view_calendar_target)
    {
        $custom_view_columns = $this->custom_view_columns_cache;
        if (count($custom_view_columns) == 0) {
            $this->custom_view_columns[] = new CustomViewColumn();
        }
        $custom_view_columns[0]->view_column_target = $view_calendar_target;
    }


    // @phpstan-ignore-next-line
    public function getPagerCountAttribute()
    {
        return $this->getOption('pager_count');
    }


    // @phpstan-ignore-next-line
    public function setPagerCountAttribute($val)
    {
        $this->setOption('pager_count', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getConditionJoinAttribute()
    {
        return $this->getOption('condition_join');
    }


    // @phpstan-ignore-next-line
    public function setConditionJoinAttribute($val)
    {
        $this->setOption('condition_join', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getConditionReverseAttribute()
    {
        return $this->getOption('condition_reverse');
    }


    // @phpstan-ignore-next-line
    public function setConditionReverseAttribute($val)
    {
        $this->setOption('condition_reverse', $val);

        return $this;
    }


    ///// kanban view options -----------------------------------------------
    // Stored in the "options" json column, so no migration is needed.

    // @phpstan-ignore-next-line
    public function getKanbanGroupColumnIdAttribute()
    {
        return $this->getOption('kanban_group_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanGroupColumnIdAttribute($val)
    {
        $this->setOption('kanban_group_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanSwimlaneColumnIdAttribute()
    {
        return $this->getOption('kanban_swimlane_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanSwimlaneColumnIdAttribute($val)
    {
        $this->setOption('kanban_swimlane_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanEditableAttribute()
    {
        return $this->getOption('kanban_editable');
    }


    // @phpstan-ignore-next-line
    public function setKanbanEditableAttribute($val)
    {
        $this->setOption('kanban_editable', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanMaxCountAttribute()
    {
        return $this->getOption('kanban_max_count');
    }


    // @phpstan-ignore-next-line
    public function setKanbanMaxCountAttribute($val)
    {
        $this->setOption('kanban_max_count', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanTitleColumnIdAttribute()
    {
        return $this->getOption('kanban_title_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanTitleColumnIdAttribute($val)
    {
        $this->setOption('kanban_title_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanAssigneeColumnIdAttribute()
    {
        return $this->getOption('kanban_assignee_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanAssigneeColumnIdAttribute($val)
    {
        $this->setOption('kanban_assignee_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanMineColumnIdAttribute()
    {
        return $this->getOption('kanban_mine_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanMineColumnIdAttribute($val)
    {
        $this->setOption('kanban_mine_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanFilterColumnIdsAttribute()
    {
        return $this->getOption('kanban_filter_column_ids');
    }


    // @phpstan-ignore-next-line
    public function setKanbanFilterColumnIdsAttribute($val)
    {
        $this->setOption('kanban_filter_column_ids', $val);

        return $this;
    }


    /**
     * Board state a kanban view opens with: the filter panel, the keyword, the
     * grouping and the checkboxes, exactly as they stood when the view was
     * saved from the board. Written by the board, not by the settings screen.
     */
    // @phpstan-ignore-next-line
    public function getKanbanPresetAttribute()
    {
        return $this->getOption('kanban_preset');
    }


    // @phpstan-ignore-next-line
    public function setKanbanPresetAttribute($val)
    {
        $this->setOption('kanban_preset', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanLimitColumnIdAttribute()
    {
        return $this->getOption('kanban_limit_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanLimitColumnIdAttribute($val)
    {
        $this->setOption('kanban_limit_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanAgeColumnIdAttribute()
    {
        return $this->getOption('kanban_age_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanAgeColumnIdAttribute($val)
    {
        $this->setOption('kanban_age_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanAiColumnIdAttribute()
    {
        return $this->getOption('kanban_ai_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanAiColumnIdAttribute($val)
    {
        $this->setOption('kanban_ai_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getGanttStartColumnIdAttribute()
    {
        return $this->getOption('gantt_start_column_id');
    }


    // @phpstan-ignore-next-line
    public function setGanttStartColumnIdAttribute($val)
    {
        $this->setOption('gantt_start_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getGanttEndColumnIdAttribute()
    {
        return $this->getOption('gantt_end_column_id');
    }


    // @phpstan-ignore-next-line
    public function setGanttEndColumnIdAttribute($val)
    {
        $this->setOption('gantt_end_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getGanttColorColumnIdAttribute()
    {
        return $this->getOption('gantt_color_column_id');
    }


    // @phpstan-ignore-next-line
    public function setGanttColorColumnIdAttribute($val)
    {
        $this->setOption('gantt_color_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getGanttProgressColumnIdAttribute()
    {
        return $this->getOption('gantt_progress_column_id');
    }


    // @phpstan-ignore-next-line
    public function setGanttProgressColumnIdAttribute($val)
    {
        $this->setOption('gantt_progress_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getGanttGroupColumnIdAttribute()
    {
        return $this->getOption('gantt_group_column_id');
    }


    // @phpstan-ignore-next-line
    public function setGanttGroupColumnIdAttribute($val)
    {
        $this->setOption('gantt_group_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getGanttParentColumnIdAttribute()
    {
        return $this->getOption('gantt_parent_column_id');
    }


    // @phpstan-ignore-next-line
    public function setGanttParentColumnIdAttribute($val)
    {
        $this->setOption('gantt_parent_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getGanttAssigneeColumnIdAttribute()
    {
        return $this->getOption('gantt_assignee_column_id');
    }


    // @phpstan-ignore-next-line
    public function setGanttAssigneeColumnIdAttribute($val)
    {
        $this->setOption('gantt_assignee_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getGanttMaxCountAttribute()
    {
        return $this->getOption('gantt_max_count');
    }


    // @phpstan-ignore-next-line
    public function setGanttMaxCountAttribute($val)
    {
        $this->setOption('gantt_max_count', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getGanttEditableAttribute()
    {
        return $this->getOption('gantt_editable');
    }


    // @phpstan-ignore-next-line
    public function setGanttEditableAttribute($val)
    {
        $this->setOption('gantt_editable', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanSourceAttribute()
    {
        return $this->getOption('kanban_source');
    }


    // @phpstan-ignore-next-line
    public function setKanbanSourceAttribute($val)
    {
        $this->setOption('kanban_source', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanWipColumnIdAttribute()
    {
        return $this->getOption('kanban_wip_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanWipColumnIdAttribute($val)
    {
        $this->setOption('kanban_wip_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanLimitWarnAttribute()
    {
        return $this->getOption('kanban_limit_warn');
    }


    // @phpstan-ignore-next-line
    public function setKanbanLimitWarnAttribute($val)
    {
        $this->setOption('kanban_limit_warn', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanAgeStepsAttribute()
    {
        return $this->getOption('kanban_age_steps');
    }


    // @phpstan-ignore-next-line
    public function setKanbanAgeStepsAttribute($val)
    {
        $this->setOption('kanban_age_steps', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanWipsAttribute()
    {
        return $this->getOption('kanban_wips');
    }


    // @phpstan-ignore-next-line
    public function setKanbanWipsAttribute($val)
    {
        $this->setOption('kanban_wips', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanDoneKeysAttribute()
    {
        return $this->getOption('kanban_done_keys');
    }


    // @phpstan-ignore-next-line
    public function setKanbanDoneKeysAttribute($val)
    {
        $this->setOption('kanban_done_keys', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanHideKeysAttribute()
    {
        return $this->getOption('kanban_hide_keys');
    }


    // @phpstan-ignore-next-line
    public function setKanbanHideKeysAttribute($val)
    {
        $this->setOption('kanban_hide_keys', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanColCountAttribute()
    {
        return $this->getOption('kanban_col_count');
    }


    // @phpstan-ignore-next-line
    public function setKanbanColCountAttribute($val)
    {
        $this->setOption('kanban_col_count', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanKpiAttribute()
    {
        return $this->getOption('kanban_kpi');
    }


    // @phpstan-ignore-next-line
    public function setKanbanKpiAttribute($val)
    {
        $this->setOption('kanban_kpi', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanQuickaddAttribute()
    {
        return $this->getOption('kanban_quickadd');
    }


    // @phpstan-ignore-next-line
    public function setKanbanQuickaddAttribute($val)
    {
        $this->setOption('kanban_quickadd', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanBulkAttribute()
    {
        return $this->getOption('kanban_bulk');
    }


    // @phpstan-ignore-next-line
    public function setKanbanBulkAttribute($val)
    {
        $this->setOption('kanban_bulk', $val);

        return $this;
    }


    /**
     * @return mixed
     */
    public function getKanbanEditformAttribute()
    {
        return $this->getOption('kanban_editform');
    }


    /**
     * @param mixed $val
     * @return $this
     */
    public function setKanbanEditformAttribute($val)
    {
        $this->setOption('kanban_editform', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanDrawerAttribute()
    {
        return $this->getOption('kanban_drawer');
    }


    // @phpstan-ignore-next-line
    public function setKanbanDrawerAttribute($val)
    {
        $this->setOption('kanban_drawer', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanCoverColumnIdAttribute()
    {
        return $this->getOption('kanban_cover_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanCoverColumnIdAttribute($val)
    {
        $this->setOption('kanban_cover_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanCoverFitAttribute()
    {
        return $this->getOption('kanban_cover_fit');
    }


    // @phpstan-ignore-next-line
    public function setKanbanCoverFitAttribute($val)
    {
        $this->setOption('kanban_cover_fit', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanLabelsColumnIdAttribute()
    {
        return $this->getOption('kanban_labels_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanLabelsColumnIdAttribute($val)
    {
        $this->setOption('kanban_labels_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanLabelsStyleAttribute()
    {
        return $this->getOption('kanban_labels_style');
    }


    // @phpstan-ignore-next-line
    public function setKanbanLabelsStyleAttribute($val)
    {
        $this->setOption('kanban_labels_style', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanBadgeColumnIdAttribute()
    {
        return $this->getOption('kanban_badge_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanBadgeColumnIdAttribute($val)
    {
        $this->setOption('kanban_badge_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanSumColumnIdAttribute()
    {
        return $this->getOption('kanban_sum_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanSumColumnIdAttribute($val)
    {
        $this->setOption('kanban_sum_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanColAgeAttribute()
    {
        return $this->getOption('kanban_col_age');
    }


    // @phpstan-ignore-next-line
    public function setKanbanColAgeAttribute($val)
    {
        $this->setOption('kanban_col_age', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanHistoryAttribute()
    {
        return $this->getOption('kanban_history');
    }


    // @phpstan-ignore-next-line
    public function setKanbanHistoryAttribute($val)
    {
        $this->setOption('kanban_history', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanProgressColumnIdAttribute()
    {
        return $this->getOption('kanban_progress_column_id');
    }


    // @phpstan-ignore-next-line
    public function setKanbanProgressColumnIdAttribute($val)
    {
        $this->setOption('kanban_progress_column_id', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanProgressMaxAttribute()
    {
        return $this->getOption('kanban_progress_max');
    }


    // @phpstan-ignore-next-line
    public function setKanbanProgressMaxAttribute($val)
    {
        $this->setOption('kanban_progress_max', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanBlockedKeysAttribute()
    {
        return $this->getOption('kanban_blocked_keys');
    }


    // @phpstan-ignore-next-line
    public function setKanbanBlockedKeysAttribute($val)
    {
        $this->setOption('kanban_blocked_keys', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanExpediteKeysAttribute()
    {
        return $this->getOption('kanban_expedite_keys');
    }


    // @phpstan-ignore-next-line
    public function setKanbanExpediteKeysAttribute($val)
    {
        $this->setOption('kanban_expedite_keys', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanWipEnforceAttribute()
    {
        return $this->getOption('kanban_wip_enforce');
    }


    // @phpstan-ignore-next-line
    public function setKanbanWipEnforceAttribute($val)
    {
        $this->setOption('kanban_wip_enforce', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getKanbanPoliciesAttribute()
    {
        return $this->getOption('kanban_policies');
    }


    // @phpstan-ignore-next-line
    public function setKanbanPoliciesAttribute($val)
    {
        $this->setOption('kanban_policies', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getUseViewInfoboxAttribute()
    {
        return $this->getOption('use_view_infobox');
    }


    // @phpstan-ignore-next-line
    public function setUseViewInfoboxAttribute($val)
    {
        $this->setOption('use_view_infobox', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getViewInfoboxTitleAttribute()
    {
        return $this->getOption('view_infobox_title');
    }

    // @phpstan-ignore-next-line
    public function setViewInfoboxTitleAttribute($val)
    {
        $this->setOption('view_infobox_title', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getViewInfoboxAttribute()
    {
        return $this->getOption('view_infobox');
    }

    // @phpstan-ignore-next-line
    public function setViewInfoboxAttribute($val)
    {
        $this->setOption('view_infobox', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getHeaderAlignAttribute()
    {
        return $this->getOption('header_align');
    }


    // @phpstan-ignore-next-line
    public function setHeaderAlignAttribute($val)
    {
        $this->setOption('header_align', $val);

        return $this;
    }


    /**
     * Whether the data list of this view allows inline edit (#2163). A view
     * saved before the setting existed has no value: on, as before.
     *
     * @return bool
     */
    public function getInlineEditEnabledAttribute()
    {
        $val = $this->getOption('inline_edit_enabled');
        return is_null($val) || boolval($val);
    }


    // @phpstan-ignore-next-line
    public function setInlineEditEnabledAttribute($val)
    {
        $this->setOption('inline_edit_enabled', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function getHeaderOptions()
    {
        $attributes = [];
        switch ($this->header_align) {
            case 'center':
            case 'right':
                $attributes['class'] = 'header-' . $this->header_align;
                break;
        }
        return $attributes;
    }

    /**
     * Whether this model disable delete
     *
     * @return boolean
     */
    public function getDisabledDeleteAttribute()
    {
        return boolval($this->view_kind_type == ViewKindType::ALLDATA);
    }

    /**
     * Whether login user has edit permission about this view.
     */

    // @phpstan-ignore-next-line
    public function hasEditPermission()
    {
        $login_user = \Exment::user();
        if ($this->view_type == ViewType::SYSTEM) {
            return $this->custom_table->hasSystemViewPermission();
        } elseif ($this->created_user_id == $login_user->getUserId()) {
            return true;
        };

        // check if editable user exists
        $enum = JoinedOrgFilterType::getEnum(System::org_joined_type_custom_value(), JoinedOrgFilterType::ONLY_JOIN);
        $hasEdit = $this->data_share_authoritables()
            ->where('authoritable_type', 'data_share_edit')
            ->whereInMultiple(['authoritable_user_org_type', 'authoritable_target_id'], $login_user->getUserAndOrganizationIds($enum), true)
            ->exists();

        return $hasEdit;
    }

    /**
     * Get custom view data
     *
     * @return array
     */

    // @phpstan-ignore-next-line
    public function getQueryData()
    {
        $query = $this->custom_table->getValueQuery();
        $this->filterSortModel($query);
        return $query->get();
    }

    /**
     * check if target id view can be deleted
     * @param int|string $id
     * @return array [boolean, string] status, error message.
     */

    // @phpstan-ignore-next-line
    public static function validateDestroy($id)
    {
        // check notify target view
        $notify_count = Notify::where('custom_view_id', $id)
            ->count();

        if ($notify_count > 0) {
            return [
                'status'  => false,
                'message' => exmtrans('custom_view.message.used_notify_error'),
            ];
        }
        // check select_table
        $column_count = CustomColumn::whereIn('options->select_target_view', [strval($id), intval($id)])
            ->count();

        if ($column_count > 0) {
            return [
                'status'  => false,
                'message' => exmtrans('custom_view.message.used_column_error'),
            ];
        }
        return [];
    }
}
