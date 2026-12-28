<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\ColumnItems;
use Exceedone\Exment\Database\Eloquent\ExtendedBuilder;
use Exceedone\Exment\Services\Search\NumericIndexColumn;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\SystemTableName;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * @phpstan-consistent-constructor
 * @property mixed $id
 * @property mixed $system_flg
 * @property mixed $custom_table_id
 * @property mixed $column_type
 * @property mixed $column_name
 * @property mixed $column_view_name
 * @property mixed $options
 * @property mixed $index_enabled
 * @method static bool indexEnabled()
 * @method static int count($columns = '*')
 * @method static ExtendedBuilder whereIn($column, $values, $boolean = 'and', $not = false)
 * @method static ExtendedBuilder whereNotIn($column, $values, $boolean = 'and')
 * @method static ExtendedBuilder whereNotNull($columns, $boolean = 'and')
 * @method static ExtendedBuilder orderBy($column, $direction = 'asc')
 * @method static ExtendedBuilder create(array<mixed> $attributes = [])
 * @method static ExtendedBuilder where($column, $operator = null, $value = null, $boolean = 'and')
 */
class CustomColumn extends ModelBase implements Interfaces\TemplateImporterInterface
{
    use Traits\UseRequestSessionTrait;
    use Traits\ClearCacheTrait;
    use Traits\AutoSUuidTrait;
    use Traits\DatabaseJsonOptionTrait;
    use Traits\TemplateTrait;
    use Traits\UniqueKeyCustomColumnTrait;
    use Traits\NameLocalesTrait;

    protected $appends = ['required', 'index_enabled', 'unique', 'name_locales'];
    protected $casts = ['options' => 'json'];

    /**
     * The name in the language of the user, when one is given for it (ISS02859): the
     * stored name otherwise, and always on the pages and in the code that edit or export it
     * (NameLocales).
     *
     * @param mixed $value the stored name
     * @return mixed
     */
    public function getColumnViewNameAttribute($value)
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
    protected $guarded = ['id', 'suuid'];
    // protected $with = ['custom_table'];


    // @phpstan-ignore-next-line
    private $_column_item;


    /**
     * $custom available_characters
     * @var array
     */

    // @phpstan-ignore-next-line
    protected static $customAvailableCharacters = [];



    // @phpstan-ignore-next-line
    public static $templateItems = [
        'excepts' => ['suuid', 'required', 'index_enabled', 'unique', 'custom_table', 'name_locales'],
        'uniqueKeys' => [
            'export' => [
                'custom_table.table_name', 'column_name'
            ],
            'import' => [
                'custom_table_id', 'column_name'
            ],
        ],
        'langs' => [
            'keys' => ['column_name'],
            'values' => ['column_view_name', 'description', 'options.help', 'options.placeholder', 'options.select_item_valtext'],
        ],
        'parent' => 'custom_table_id',
        'uniqueKeyReplaces' => [
            [
                'replaceNames' => [
                    [
                        'replacingName' => 'options.select_target_table',
                        'replacedName' => [
                            'table_name' => 'options.select_target_table_name',
                        ],
                    ]
                ],
                'uniqueKeyClassName' => CustomTable::class,
            ],
            [
                'replaceNames' => [
                    [
                        'replacingName' => 'options.select_target_view',
                        'replacedName' => [
                            'suuid' => 'options.select_target_view_suuid',
                        ],
                    ]
                ],
                'uniqueKeyClassName' => CustomView::class,
            ],
            [
                'replaceNames' => [
                    [
                        'replacedName' => [
                            'table_name' => 'options.select_import_table_name',
                            'column_name' => 'options.select_import_column_name',
                        ]
                    ],
                    [
                        'replacedName' => [
                            'table_name' => 'options.select_export_table_name',
                            'column_name' => 'options.select_export_column_name',
                        ]
                    ],
                ],
                'uniqueKeyFunction' => 'getUniqueKeyValues',
                'uniqueKeyFunctionArgs' => ['options.select_import_column_id', 'options.select_export_column_id'],
            ],
        ]
    ];


    /**
     * @return BelongsTo<CustomTable, $this>
     */
    public function custom_table(): BelongsTo
    {
        return $this->belongsTo(CustomTable::class, 'custom_table_id');
    }


    /**
     * @return HasMany<CustomFormColumn, $this>
     */
    public function custom_form_columns(): HasMany
    {
        return $this->hasMany(CustomFormColumn::class, 'form_column_target_id')
            ->where('form_column_type', FormColumnType::COLUMN);
    }


    /**
     * @return HasMany<CustomViewColumn, $this>
     */
    public function custom_view_columns(): HasMany
    {
        return $this->hasMany(CustomViewColumn::class, 'view_column_target_id')
            ->where('view_column_type', ConditionType::COLUMN);
    }


    /**
     * @return HasMany<CustomViewSort, $this>
     */
    public function custom_view_sorts(): HasMany
    {
        return $this->hasMany(CustomViewSort::class, 'view_column_target_id')
            ->where('view_column_type', ConditionType::COLUMN);
    }


    /**
     * @return HasMany<CustomViewFilter, $this>
     */
    public function custom_view_filters(): HasMany
    {
        return $this->hasMany(CustomViewFilter::class, 'view_column_target_id')
            ->where('view_column_type', ConditionType::COLUMN);
    }


    /**
     * @return HasMany<CustomViewSummary, $this>
     */
    public function custom_view_summaries(): HasMany
    {
        return $this->hasMany(CustomViewSummary::class, 'view_column_target_id')
            ->where('view_column_type', ConditionType::COLUMN);
    }


    /**
     * @return HasMany<CustomViewGridFilter, $this>
     */
    public function custom_view_grid_filters(): HasMany
    {
        return $this->hasMany(CustomViewGridFilter::class, 'view_column_target_id')
            ->where('view_column_type', ConditionType::COLUMN);
    }


    /**
     * @return HasMany<CustomOperationColumn, $this>
     */
    public function custom_operation_columns(): HasMany
    {
        return $this->hasMany(CustomOperationColumn::class, 'view_column_target_id')
            ->where('view_column_type', ConditionType::COLUMN);
    }


    /**
     * @return HasMany<Condition, $this>
     */
    public function conditions(): HasMany
    {
        return $this->hasMany(Condition::class, 'target_column_id')
            ->where('condition_type', ConditionType::COLUMN);
    }


    // @phpstan-ignore-next-line
    public function scopeIndexEnabled($query)
    {
        return $query->whereIn('options->index_enabled', [1, "1", true]);
    }


    // @phpstan-ignore-next-line
    public function scopeRequired($query)
    {
        return $query->whereIn('options->required', [1, "1", true]);
    }


    // @phpstan-ignore-next-line
    public function scopeSelectTargetTable($query, $custom_table_id)
    {
        // check user or org table.
        $select_target_table = CustomTable::getEloquent($custom_table_id);
        if ($select_target_table && in_array($select_target_table->table_name, [SystemTableName::USER, SystemTableName::ORGANIZATION])) {
            // if target is user or org, set filter as column_type.
            return $query->where('column_type', $select_target_table->table_name);
        }

        return $query->whereIn('options->select_target_table', [$custom_table_id, strval($custom_table_id)]);
    }


    // @phpstan-ignore-next-line
    public function getCustomTableCacheAttribute()
    {
        return CustomTable::getEloquent($this);
    }


    // @phpstan-ignore-next-line
    public function getColumnItemAttribute()
    {
        if (isset($this->_column_item)) {
            return $this->_column_item;
        }

        $this->_column_item = ColumnItems\CustomItem::getItem($this);
        return $this->_column_item;
    }


    // @phpstan-ignore-next-line
    public function getSelectTargetTableAttribute()
    {
        if (ColumnType::isUserOrganization($this->column_type)) {
            return CustomTable::getEloquent($this->column_type);
        }
        return CustomTable::getEloquent($this->getOption('select_target_table'));
    }

    // @phpstan-ignore-next-line
    public function getSelectTargetViewAttribute()
    {
        return CustomView::getEloquent($this->getOption('select_target_view'));
    }


    // @phpstan-ignore-next-line
    public function getRequiredAttribute()
    {
        return $this->getOption('required', false);
    }


    // @phpstan-ignore-next-line
    public function getIndexEnabledAttribute()
    {
        return $this->getOption('index_enabled', false);
    }


    // @phpstan-ignore-next-line
    public function getUniqueAttribute()
    {
        return $this->getOption('unique', false);
    }


    // @phpstan-ignore-next-line
    public function setRequiredAttribute($value)
    {
        return $this->setOption('required', $value);
    }


    // @phpstan-ignore-next-line
    public function setIndexEnabledAttribute($value)
    {
        return $this->setOption('index_enabled', $value);
    }


    // @phpstan-ignore-next-line
    public function setUniqueAttribute($value)
    {
        return $this->setOption('unique', $value);
    }


    // @phpstan-ignore-next-line
    public function getSelectImportColumnAttribute()
    {
        return CustomColumn::getEloquent($this->getOption('select_import_column_id'));
    }

    /**
     * Whether this model disable delete
     *
     * @return boolean
     */
    public function getDisabledDeleteAttribute()
    {
        return boolval($this->system_flg);
    }


    // @phpstan-ignore-next-line
    public function deletingChildren()
    {
        $this->custom_form_columns()->delete();
        $this->custom_view_columns()->delete();
        $this->custom_view_filters()->delete();
        $this->custom_view_sorts()->delete();
        $this->custom_view_summaries()->delete();
        $this->custom_view_grid_filters()->delete();
        $this->custom_operation_columns()->delete();
        $this->conditions()->delete();

        // remove reference with pivot column
        $items = CustomViewColumn::where(function ($query) {
            $query->where('options->view_pivot_column_id', strval($this->id))
                ->where('options->view_pivot_table_id', $this->custom_table_id);
        })->get();
        $items->each(function ($item) {
            $item->delete();
        });
        $items = CustomViewSummary::where(function ($query) {
            $query->where('options->view_pivot_column_id', strval($this->id))
                ->where('options->view_pivot_table_id', $this->custom_table_id);
        })->get();
        $items->each(function ($item) {
            $item->delete();
        });
        $items = CustomViewFilter::where(function ($query) {
            $query->where('options->view_pivot_column_id', strval($this->id))
                ->where('options->view_pivot_table_id', $this->custom_table_id);
        })->get();
        $items->each(function ($item) {
            $item->delete();
        });
        $items = CustomViewSort::where(function ($query) {
            $query->where('options->view_pivot_column_id', strval($this->id))
                ->where('options->view_pivot_table_id', $this->custom_table_id);
        })->get();
        $items->each(function ($item) {
            $item->delete();
        });
        $items = CustomViewGridFilter::where(function ($query) {
            $query->where('options->view_pivot_column_id', strval($this->id))
                ->where('options->view_pivot_table_id', $this->custom_table_id);
        })->get();
        $items->each(function ($item) {
            $item->delete();
        });

        // remove multisettings
        $items = CustomColumnMulti::where(function ($query) {
            $query->where('options->table_label_id', strval($this->id))
                ->orWhere('options->unique1_id', strval($this->id))
                ->orWhere('options->unique2_id', strval($this->id))
                ->orWhere('options->unique3_id', strval($this->id));
        })->get();
        $items->each(function ($item) {
            $item->delete();
        });

        // Meilisearch filter settings name the column by column_name, with no
        // foreign key to it. Left behind, the column stays declared filterable,
        // is listed on the settings screen as if it existed, and a bookmarked
        // search using it returns nothing without a word. One by one, so each
        // delete reindexes the table and re-applies the index settings.
        // \Schema::hasTable, not the hasTable() helper: that one builds a DBAL
        // connection hardcoded to pdo_mysql, so on SQL Server it fails, caches an
        // empty table list and this cleanup would never run.
        if (\Schema::hasTable((new MeiliFilterSetting())->getTable())) {
            $items = MeiliFilterSetting::where('custom_table_id', $this->custom_table_id)
                ->where('column_name', $this->column_name)
                ->get();
            $items->each(function ($item) {
                $item->delete();
            });
        }
    }

    protected static function boot()
    {
        parent::boot();

        // add default order
        static::addGlobalScope(new OrderScope('order'));

        static::saving(function ($model) {
            if (!is_null($policy = \Exceedone\Exment\Services\TablePolicy::of($model->custom_table?->table_name))) {
                $policy->savingColumn($model);
            }
            // what an AI is given of the column: made wider by a system administrator only
            \Exceedone\Exment\Services\Ai\AiDataFilter::keepColumnLevel($model);
            // The name goes into SQL (JSON paths, generated index columns). The
            // screens check it; a template or an import saves without them, so
            // a new or changed name is checked here too.
            if ($model->isDirty('column_name') && !preg_match('/\A[a-zA-Z0-9_-]+\z/', (string)$model->column_name)) {
                throw new \InvalidArgumentException('Invalid column name: ' . json_encode((string)$model->column_name));
            }
            // hybrid storage: no column definition change while the table is not plain JSON
            \Exceedone\Exment\Services\Storage\StorageGuard::assertColumnChangeAllowed($model, $model->exists ? 'update' : 'create');

            $model->filterGridStyleOptions();
            // the description or the choices changed: their texts of the other languages were for the old ones
            if ($model->exists) {
                $options = $model->options;
                if (is_array($options)) {
                    $oldOptions = $model->getOriginal('options');
                    $oldOptionsArray = is_string($oldOptions) ? json_decode($oldOptions, true) : $oldOptions;
                    $options = \Exceedone\Exment\Services\NameLocales::forgetOld($oldOptions, $options, 'description', $model->getRawOriginal('description'), $model->getAttributes()['description'] ?? null);
                    $options = \Exceedone\Exment\Services\NameLocales::forgetOld($oldOptions, $options, 'select_item_valtext',
                        is_array($oldOptionsArray) ? ($oldOptionsArray['select_item_valtext'] ?? null) : null, $options['select_item_valtext'] ?? null);
                    if ($options !== $model->options) {
                        $model->options = $options;
                    }
                }
            }
            // freeword search uses the index: without the index it is off (#2755). The screen hides
            // the switch when the index is off but still sends its value.
            if (!boolval($model->getOption('index_enabled')) && boolval($model->getOption('freeword_search'))) {
                $model->setOption('freeword_search', '0');
            }
            $model->prepareJson('options');
        });

        static::saved(function ($model) {
            // create or drop index --------------------------------------------------
            $model->alterColumn();
            // hybrid storage: the typed column of a physical table (a column that became multi-valued)
            \Exceedone\Exment\Services\Storage\StorageGuard::columnSaved($model);
        });

        // delete event
        static::deleting(function ($model) {
            // hybrid storage: before anything is deleted or altered
            \Exceedone\Exment\Services\Storage\StorageGuard::assertColumnChangeAllowed($model, 'delete');

            // Delete items
            $model->deletingChildren();

            // execute alter column
            $model->alterColumn(true);
        });

        // deleted event
        static::deleted(function ($model) {
            // every row of the table (the value query's scopes are not applied) - ValueBulkWriter (C1)
            ValueBulkWriter::removeKey($model->custom_table_cache->getValueQuery(), $model->column_name);
            // hybrid storage: drop the typed column of a physical table (the metadata is gone already)
            \Exceedone\Exment\Services\Storage\StorageGuard::columnDeleted($model);
        });
    }

    /**
     * Keep the cell appearance settings of this column in the shape the
     * renderer accepts.
     *
     * The column setting screen still posts the raw `grid_*` fields of
     * columns styled before presets existed, and a template brings whatever
     * the installation it came from stored. Either way the values end up in
     * every list of the table, in front of people other than the one who
     * typed them, so a value the renderer would refuse is not stored at all.
     * The rules are a preset's, except that the per-value lines are not cut
     * short: they list this column's own choices, however many it has.
     *
     * A refused value is set to null rather than forgotten, so prepareJson()
     * drops the key instead of restoring the stored one. A key this save
     * does not carry is read from the stored options for the same reason:
     * prepareJson() would put it back exactly as it was stored.
     */
    protected function filterGridStyleOptions(): void
    {
        $options = $this->options;
        if ($options instanceof Collection) {
            $options = $options->toArray();
        }
        if (!is_array($options)) {
            return;
        }

        $original = json_decode_ex($this->getRawOriginal('options'), true);
        if (is_array($original)) {
            $options += $original;
        }

        $present = array_intersect_key($options, array_flip(ColumnItems\GridCellStyle::STYLE_KEYS));
        if (empty($present)) {
            return;
        }

        $filtered = CellStylePreset::filterOptions(array_except($present, ['grid_value_colors']));
        $filtered['grid_value_colors'] = ColumnItems\GridCellStyle::filterValueColors(array_get($present, 'grid_value_colors'));

        foreach ($present as $key => $value) {
            $accepted = array_get($filtered, $key);
            if ($value !== $accepted) {
                $this->setOption($key, $accepted);
            }
        }
    }

    /**
     * get custom column eloquent. (use table)
     */

    // @phpstan-ignore-next-line
    public static function getEloquent($column_obj, $table_obj = null)
    {
        if (!isset($column_obj)) {
            return null;
        }

        // get column eloquent model
        if ($column_obj instanceof CustomColumn) {
            return $column_obj;
        }

        if ($column_obj instanceof \stdClass) {
            $column_obj = array_get((array)$column_obj, 'id');
        }

        if (is_array($column_obj)) {
            $column_obj = array_get($column_obj, 'id');
        }

        if (is_numeric($column_obj)) {
            return static::firstRecordCacheBy(['id'], [$column_obj]);
        }
        // else,call $table_obj
        else {
            // get table Eloquent
            $table_obj = CustomTable::getEloquent($table_obj);
            // if not exists $table_obj, return null.
            if (!isset($table_obj)) {
                return null;
            }

            return static::firstRecordCacheBy(['column_name', 'custom_table_id'], [$column_obj, $table_obj->id]);
        }

        // @phpstan-ignore-next-line
        return null;
    }

    /**
     * Alter table column
     * For add table virtual column
     * When the search index column of a number column is newly made, its numeric index column is made
     * too (NumericIndexColumn), except where the index column is made again for a table that had it
     * (a read that finds it missing, a restore) or during an update (NumericIndexColumn::suspendAutoCreate).
     * @param bool $forceDropIndex drop index. calling when remove column.
     */

    // @phpstan-ignore-next-line
    public function alterColumn($forceDropIndex = false)
    {
        // Create index --------------------------------------------------
        $table = $this->custom_table_cache;
        $column_name = $this->column_name;
        // a column type Exment does not know (a template made for another version or a plugin not installed): refused
        // with what it is, not a call on nothing
        if (is_null($this->column_item)) {
            throw new \Exceedone\Exment\Exceptions\StorageConversionException('Field type [' . strval($this->column_type) . '] does not exist (column ' . strval($column_name) . ').', ['column' => $column_name, 'column_type' => $this->column_type]);
        }
        $column_type = $this->column_item->getVirtualColumnTypeName();

        //DB table name
        $db_table_name = getDBTableName($table);
        $db_column_name = $this->getIndexColumnName(false);

        // Create table
        $table->createTable();

        // get whether index_enabled column
        $index_enabled = $this->index_enabled;

        // check table column field exists.
        $exists = hasColumn($db_table_name, $db_column_name);

        $index_name = "index_$db_column_name";
        // the column is being deleted: drop the index column when it is there, never add or rebuild one
        // (a table that reads physical has dropped it already: PhysicalColumnLifecycle, with a short lock wait)
        if ($forceDropIndex) {
            // the numeric index column of a number column first (it is made after the index column)
            if (NumericIndexColumn::present($this)) {
                NumericIndexColumn::drop($this);
            }
            if ($exists) {
                \Schema::dropIndexColumn($db_table_name, $db_column_name, $index_name);
                System::clearCache();
            }
            return;
        }
        // a new column of several values always gets its index column, also without the search index (a filter reads it).
        // On a table with typed columns it was made before the row (PhysicalColumnLifecycle)
        $madeBefore = $exists && is_null($this->getOriginal('id'));
        //  if index_enabled = false, and exists, then drop index
        // if column exists and index_enabled = false (forceDropIndex returned above)
        if ($exists && !boolval($index_enabled) && !$madeBefore) {
            // the numeric index column of a number column first (it is made after the index column)
            if (NumericIndexColumn::present($this)) {
                NumericIndexColumn::drop($this);
            }
            \Schema::dropIndexColumn($db_table_name, $db_column_name, $index_name);
            System::clearCache();
        }
        // a table without the JSON copy: a single-valued column needs no index column (its typed column has the index)
        elseif (!$exists && \Exceedone\Exment\Services\Storage\PhysicalSchemaManager::needsNoIndexColumn($table, $this)) {
            return;
        }
        // if index_enabled = true, not exists, then create index
        elseif ($index_enabled && !$exists) {
            try {
                \Schema::alterIndexColumn($db_table_name, $db_column_name, $index_name, $column_name, $this);
            } catch (\Illuminate\Database\QueryException $ex) {
                $this->takeBackWithoutRoom($ex);
                throw $ex;
            }
            System::clearCache();
            // a new search index of a number column: its numeric index column too (a failure is logged, the save goes on)
            NumericIndexColumn::createAfterNewIndex($this);
        }
        // checking multiple enabled change
        else {
            $original = jsonToArray($this->getOriginal('options'));
            if (!$madeBefore && boolval(array_get($original, 'multiple_enabled')) !== boolval(array_get($this, 'options.multiple_enabled'))) {
                \Schema::dropIndexColumn($db_table_name, $db_column_name, $index_name);
                try {
                    \Schema::alterIndexColumn($db_table_name, $db_column_name, $index_name, $column_name, $this);
                } catch (\Illuminate\Database\QueryException $ex) {
                    $this->takeBackWithoutRoom($ex);
                    throw $ex;
                }
                System::clearCache();
            }
            // a numeric index column that is there and no longer fits the column (its type changed): dropped
            // or made again for the new type. Nothing is made for a column that has none.
            NumericIndexColumn::syncAfterSave($this);
        }
    }

    /**
     * A row of the table has no room for the index column (1118), or the table for one more index (1069; a table with typed columns finds it out before the save:
     * PhysicalColumnLifecycle): the saved change of this column is taken back, and it is said in words. A new column was
     * left half made before: its row was there, but no form and no view had it.
     *
     * @throws \Exceedone\Exment\Exceptions\StorageConversionException
     */
    private function takeBackWithoutRoom(\Illuminate\Database\QueryException $ex): void
    {
        $code = \Exceedone\Exment\Services\Storage\PhysicalSchemaManager::dbErrorCode($ex);
        if (!in_array($code, ['mysql:1118', 'mysql:1117', 'mysql:1069'], true)) {
            return;
        }
        // the index was refused after its column was made
        $name = $this->getIndexColumnName(false);
        if ($code === 'mysql:1069' && hasColumn(getDBTableName($this->custom_table_cache), $name)) {
            \Schema::dropIndexColumn(getDBTableName($this->custom_table_cache), $name, "index_$name");
        }
        $row = \DB::table('custom_columns')->where('id', $this->id);
        if (is_null($this->getOriginal('id'))) {
            $row->delete();
            $this->exists = false;
        } elseif ($this->isDirty('options')) {
            // everything this save changed, not only the options: the screen says that nothing was saved
            $row->update(array_intersect_key($this->getRawOriginal(), $this->getDirty()));
        } else {
            return; // nothing was changed: the index column is made again for a table that lost it
        }
        System::clearCache();
        throw new \Exceedone\Exment\Exceptions\StorageConversionException($code === 'mysql:1069' ? strval(exmtrans('storage_conversion.message_too_many_indexes')) : \Exceedone\Exment\Services\Storage\PhysicalSchemaManager::rowTooLarge($this->custom_table_cache), ['db_error' => $code, 'column' => $this->column_name]);
    }

    /**
     * Get index column column name. This function uses only search-enabled column.
     * @param boolean $alterColumn if not exists column on db, execute alter column. if false, only get name
     * @return string
     */
    public function getIndexColumnName($alterColumn = true)
    {
        $name = $this->getPureIndexColumnName();
        $db_table_name = getDBTableName($this->custom_table_cache);

        // if not exists, execute alter column
        if ($alterColumn) {
            $this->alterIndexColumnIfNotExists($db_table_name, $name);
        }
        return $name;
    }

    /**
     * Name of the index column ("column_<suuid>"). Only builds the name: no table lookup, no DDL.
     *
     * @return string
     */
    protected function getPureIndexColumnName(): string
    {
        return 'column_'.array_get($this, 'suuid');
    }

    /**
     * Create the index column (alterColumn, DDL) when the database table does not have it yet.
     *
     * @param string $db_table_name
     * @param string $name index column name
     * @return void
     */
    protected function alterIndexColumnIfNotExists(string $db_table_name, string $name): void
    {
        // hybrid storage: no read-time DDL on a table in conversion or reading physical
        if (!\Exceedone\Exment\Services\Storage\PhysicalQueryRouting::allowsReadTimeDdl($this->custom_table_cache)) {
            return;
        }
        if (!hasColumn($db_table_name, $name)) {
            // never the numeric index column on a read (a large table would be changed when a list is opened)
            $resume = NumericIndexColumn::suspendAutoCreate();
            try {
                $this->alterColumn();
            } catch (\Illuminate\Database\QueryException $ex) {
                // another request added it meanwhile (a list or an answer read the column just after an administrator
                // added it): the column is there, go on - a 500 here came after the save of the row was committed
                if (!static::isDuplicateSchemaObject($ex)) {
                    throw $ex;
                }
                if (!static::hasColumnReadAgain($db_table_name, $name)) {
                    throw $ex;
                }
            } finally {
                $resume();
            }
        }
    }

    /**
     * Whether the table has the column, read from the database again (what this request knew of the schema is
     * forgotten first): after another request may have added it.
     */
    protected static function hasColumnReadAgain(string $db_table_name, string $name): bool
    {
        \Exceedone\Exment\Services\SchemaColumns::changed();
        System::clearCache();
        return hasColumn($db_table_name, $name);
    }

    /**
     * Whether a statement failed because what it adds is there already: a column (MySQL / MariaDB 1060, SQL Server
     * 2705) or an index (1061, SQL Server 1913) - another request added it at the same time.
     */
    public static function isDuplicateSchemaObject(\Illuminate\Database\QueryException $ex): bool
    {
        $code = intval($ex->errorInfo[1] ?? 0);
        return in_array($code, [1060, 1061, 2705, 1913], true);
    }

    /**
     * Get where query. index name or value->XXXX
     * If the column is indexed and its index column does not exist yet, the index column is created (DDL).
     *
     * @return string database query key.
     */
    public function getQueryKey()
    {
        // a table without the JSON copy of the single-valued columns: the typed column, no DDL. By its plain name for a
        // column with the search index (as the index column, also an attribute of the row); a text without it compares
        // as `value->XXXX` does: `pcol_... COLLATE utf8mb4_bin`, which is valid wherever a column of a query is (where,
        // order by, group by, also in SQL written by hand), and as `value->XXXX` no name of an attribute
        return \Exceedone\Exment\Services\Storage\ShadowlessQuery::key($this, boolval($this->index_enabled))
            ?? ($this->index_enabled ? $this->getIndexColumnName() : $this->getJsonQueryKey());
    }

    /**
     * The index column to read (getIndexColumnName), or the typed column on a table without the JSON copy of the
     * single-valued columns, whose index column (generated from the JSON) is NULL for every row (ShadowlessQuery).
     * Not for the DDL of the index column itself (getIndexColumnName).
     *
     * @param bool $alterColumn create the index column when it is missing (getIndexColumnName); never on a table
     *     without the JSON copy
     * @return string
     */
    public function getIndexQueryKey($alterColumn = true): string
    {
        return \Exceedone\Exment\Services\Storage\ShadowlessQuery::key($this, true) ?? $this->getIndexColumnName($alterColumn);
    }

    /**
     * Query-key purposes for getQueryKeyFor().
     * Today (JSON storage) every purpose resolves to getQueryKey(); they are kept apart because
     * a physical-storage table will not resolve all of them the same way (e.g. the empty check).
     * The index column name (CustomItem::index(), getIndexColumnName()) is not a purpose:
     * it is returned whether or not the column is indexed.
     */
    /** CustomItem::sqlname(): select, where, group by, summary, join; KanbanGrid::columnKey() default; SelectTable label LIKE search; WorkflowTaskService keyword LIKE. */
    public const QUERY_PURPOSE_GENERAL = 'general';
    /** CustomItem::getSortName(): grid sort name; SearchService::orderBy() on a column of the searched table. */
    public const QUERY_PURPOSE_SORT = 'sort';
    /** Source column of ItemTrait::getCastColumn(): cast sort, number filters, summary; KanbanGrid::sqlNumeric() sums; CustomValue::getSum(). */
    public const QUERY_PURPOSE_CAST = 'cast';
    /** "Empty" / "not empty" view filters (NullBase, NotNullBase). */
    public const QUERY_PURPOSE_NULL_CHECK = 'null_check';
    /** Find one record by an equality on this column (CustomTable::findValue, SelectTable import, quick add). */
    public const QUERY_PURPOSE_LOOKUP = 'lookup';
    /**
     * Membership of a value in the stored text of this column, single value or list, matched
     * element by element by whereInArrayString() (KanbanGrid::lookupMyKeys(); "contains" /
     * "user is in" view filters on a multi-value column via CustomItem::getContainsTableColumn()).
     */
    public const QUERY_PURPOSE_CONTAINS = 'contains';
    /**
     * Uniqueness count over the stored values of a unique column or column set, whole table
     * without scope (CustomTable::validatorUniques()).
     */
    public const QUERY_PURPOSE_UNIQUE = 'unique';

    /**
     * Query key of this column for the given purpose (QUERY_PURPOSE_*).
     * Same key, and same auto-DDL, as getQueryKey() for every purpose.
     *
     * @param string $purpose
     * @return string database query key.
     */
    public function getQueryKeyFor(string $purpose): string
    {
        switch ($purpose) {
            case self::QUERY_PURPOSE_GENERAL:
            case self::QUERY_PURPOSE_SORT:
            case self::QUERY_PURPOSE_CAST:
            case self::QUERY_PURPOSE_NULL_CHECK:
            case self::QUERY_PURPOSE_LOOKUP:
            case self::QUERY_PURPOSE_CONTAINS:
            case self::QUERY_PURPOSE_UNIQUE:
                // hybrid storage: the typed column on a table reading physical, for the purposes
                // whose typed semantics are decided; otherwise the existing key (JSON shadow)
                return \Exceedone\Exment\Services\Storage\PhysicalQueryRouting::keyFor($this, $purpose) ?? $this->getQueryKey();
        }
        throw new \InvalidArgumentException("Unknown query key purpose: $purpose");
    }

    /**
     * Same key as getQueryKey(), but never runs DDL:
     * an indexed column returns its index column name even if that column was not created yet.
     *
     * @return string database query key.
     */
    public function getQueryKeyWithoutAlter(): string
    {
        return \Exceedone\Exment\Services\Storage\ShadowlessQuery::key($this, boolval($this->index_enabled))
            ?? ($this->index_enabled ? $this->getIndexColumnName(false) : $this->getJsonQueryKey());
    }

    /**
     * Query key of the column inside the JSON "value" field ("value-><column_name>").
     *
     * @return string
     */
    protected function getJsonQueryKey(): string
    {
        // a table without the JSON copy of the single-valued columns: the typed column (ShadowlessQuery)
        return \Exceedone\Exment\Services\Storage\ShadowlessQuery::key($this, false) ?? static::jsonValuePath($this->column_name);
    }

    /**
     * Explicit JSON path of a key inside the "value" field ("value-><key>"), for lookups that
     * read the JSON value whatever the column's index setting is.
     * Builds the string only: no column lookup, no index column, no DDL.
     *
     * @param string|int $key column name or a key given by a setting; not type-checked, so a key
     *     from a setting is concatenated exactly as before
     * @return string
     */
    public static function jsonValuePath($key): string
    {
        return 'value->' . $key;
    }

    /**
     * Get font awesome class
     *
     * @return string|null
     */
    public function getFontAwesomeClass(): ?string
    {
        return ColumnType::getFontAwesomeClass($this);
    }

    /**
     * Is get all user or org. Not filtering display table.
     *
     * @return boolean
     */
    public function isGetAllUserOrganization()
    {
        return ColumnType::isUserOrganization($this->column_type) && boolval($this->getOption('showing_all_user_organizations'));
    }


    /**
     * Whether this column is isMultipleEnabled
     *
     * @return boolean
     */
    public function isMultipleEnabled()
    {
        return ColumnType::isMultipleEnabled($this) && boolval($this->getOption('multiple_enabled'));
    }

    /**
     * Set customAvailableCharacters
     *
     * @param array $array
     * @return void
     */

    // @phpstan-ignore-next-line
    public static function customAvailableCharacters(array $array)
    {
        static::$customAvailableCharacters = array_merge($array, static::$customAvailableCharacters);
    }

    /**
     * Get AvailableCharacters Definitions.
     * Default and Append custom.
     *
     * @return \Illuminate\Support\Collection
     */

    // @phpstan-ignore-next-line
    public static function getAvailableCharacters()
    {
        ///// get system definitions
        $results = collect(Define::CUSTOM_COLUMN_AVAILABLE_CHARACTERS)->map(function ($val) {
            return [
                'key' => $val['key'],
                'regex' => $val['regex'],
                'label' => exmtrans("custom_column.available_characters.{$val['key']}"),
            ];
        });

        ///// add user definitions
        /** @var Collection $results */

        // @phpstan-ignore-next-line
        $results = $results->merge(
            collect(static::$customAvailableCharacters)->map(function ($val) {
                return [
                    'key' => $val['key'],
                    'regex' => $val['regex'],
                    'label' => $val['label'],
                ];
            })
        );
        return $results;
    }

    /**
     * Create laravel-admin select box options. for column_type "select", "select_valtext"
     *
     * @return array<int|string, string|null> value => label (null only when mbTrim() fails on an item that is not valid UTF-8)
     */
    public function createSelectOptions()
    {
        if (!is_null($policy = \Exceedone\Exment\Services\TablePolicy::of($this->custom_table?->table_name)) && !is_null($options = $policy->selectOptions($this))) {
            return $options;
        }
        // get value
        $column_type = array_get($this, 'column_type');
        $column_options = array_get($this, 'options');

        // get select item string
        $array_get_key = $column_type == 'select' ? 'select_item' : 'select_item_valtext';
        $select_item = array_get($column_options, $array_get_key);
        $isValueText = ($column_type == 'select_valtext');
        // the texts of the choices in the language of the page (a template gave them), when they
        // have the same values as the stored ones
        if ($isValueText && is_string($select_item) && is_array($column_options)) {
            $local = \Exceedone\Exment\Services\NameLocales::pickField($column_options, 'select_item_valtext', null);
            if (is_string($local) && static::valtextKeys($local) === static::valtextKeys($select_item)) {
                $select_item = $local;
            }
        }

        // the choices are read for every row of a list or a board: made once per
        // column object, again only when its choices or its type change
        $memoKey = $column_type . "
" . (is_string($select_item) ? $select_item : json_encode($select_item));
        if ($this->selectOptionsKey === $memoKey) {
            return $this->selectOptionsMemo;
        }
        $this->selectOptionsKey = $memoKey;
        $this->selectOptionsMemo = $this->makeSelectOptions($select_item, $isValueText);
        return $this->selectOptionsMemo;
    }

    /**
     * The values of the choices "value,text" per line, in their order.
     *
     * @return array<int, string>
     */
    public static function valtextKeys(string $raw): array
    {
        $keys = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            if (trim($line) !== '') {
                $keys[] = trim(explode(',', $line, 2)[0]);
            }
        }
        return $keys;
    }

    /** @var string|null the choices createSelectOptions() last made its list from */
    protected $selectOptionsKey;

    /** @var array<mixed> that list */
    protected $selectOptionsMemo = [];

    /**
     * @param mixed $select_item
     * @return array<mixed>
     */
    protected function makeSelectOptions($select_item, bool $isValueText): array
    {
        $options = [];
        if (is_null($select_item)) {
            return $options;
        }

        if (is_string($select_item)) {
            $str = str_replace(array("\r\n","\r","\n"), "\n", $select_item);
            if (!is_nullorempty($str) && mb_strlen($str) > 0) {
                // loop for split new line
                $array = explode("\n", $str);
                foreach ($array as $a) {
                    $this->setSelectOptionItem($a, $options, $isValueText);
                }
            }
        } elseif (is_array($select_item)) {
            foreach ($select_item as $key => $value) {
                $this->setSelectOptionItem($value, $options, $isValueText);
            }
        }

        return $options;
    }

    /**
     * Create laravel-admin select box option item.
     */

    // @phpstan-ignore-next-line
    protected function setSelectOptionItem($item, &$options, $isValueText)
    {
        if (is_string($item)) {
            // $isValueText is true(split comma)
            if ($isValueText) {
                $splits = explode(',', $item);
                $key = mbTrim($splits[0]);
                $val = count($splits) > 1 ? mbTrim($splits[1]) : mbTrim($splits[0]);
            } else {
                $key = mbTrim($item);
                $val = mbTrim($item);
            }

            $options[$key] = $val;
        }
    }


    // @phpstan-ignore-next-line
    protected function importSetValue(&$json, $options = [])
    {
        // set characters
        if (array_key_value_exists('options.available_characters', $json)) {
            $available_characters = array_get($json, 'options.available_characters');
            // if string, convert to array
            if (is_string($available_characters)) {
                $this->setOption('available_characters', explode(",", $available_characters));
            }
        }

        //return expects array
        return ['options.available_characters'];
    }


    // @phpstan-ignore-next-line
    public function importSaved($json, $options = [])
    {
        if (!$this->index_enabled) {
            return $this;
        }
        $this->alterColumn();

        return $this;
    }

    /**
     * import template (for setting other custom column id)
     */

    // @phpstan-ignore-next-line
    public static function importTemplateLinkage($json, $is_update, $options = [])
    {
        $custom_table = array_get($options, 'parent');
        $column_name = array_get($json, 'column_name');

        $obj_column = CustomColumn::firstOrNew([
            'custom_table_id' => $custom_table->id,
            'column_name' => $column_name
        ]);

        // importReplaceJsonCustomColumn using import and update column
        $update_flg = false;
        if (static::importReplaceJsonCustomColumn($json, 'options.select_import_column_id', 'options.select_import_column_name', 'options.select_import_table_name', $options)) {
            $update_flg = true;
            $obj_column->setOption('select_import_column_id', array_get($json, 'options.select_import_column_id'));
        }
        if (static::importReplaceJsonCustomColumn($json, 'options.select_export_column_id', 'options.select_export_column_name', 'options.select_export_table_name', $options)) {
            $update_flg = true;
            $obj_column->setOption('select_export_column_id', array_get($json, 'options.select_export_column_id'));
        }
        if ($update_flg) {
            $obj_column->save();
        }

        return $obj_column;
    }

    /**
     * import template (for setting other custom view id)
     */

    // @phpstan-ignore-next-line
    public static function importTemplateTargetView($json, $is_update, $options = [])
    {
        $custom_table = array_get($options, 'parent');
        $column_name = array_get($json, 'column_name');

        $obj_column = CustomColumn::firstOrNew([
            'custom_table_id' => $custom_table->id,
            'column_name' => $column_name
        ]);

        // if record is already exists skip process, when update
        if ($is_update && $obj_column->exists) {
            return $obj_column;
        }

        ///// set view
        $update_flg = false;
        if (!is_null(array_get($json, 'options.select_target_view_suuid'))) {
            $view = CustomView::where('suuid', \Exceedone\Exment\Services\TemplateImportExport\TemplateSuuids::get(CustomView::class, array_get($json, 'options.select_target_view_suuid')))->first();
            if (isset($view)) {
                $obj_column->setOption('select_target_view', $view->id);
                $update_flg = true;
            }
        }

        if ($update_flg) {
            $obj_column->save();
        }
        return $obj_column;
    }
}
