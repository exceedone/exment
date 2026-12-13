<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\DashboardBoxSystemPage;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ViewKindType;

/**
 * @phpstan-consistent-constructor
 * @property mixed $suuid
 * @property mixed $row_no
 * @property mixed $dashboard_box_view_name
 * @property mixed $dashboard_box_type
 * @property mixed $column_no
 * @property mixed $options
 * @method static \Illuminate\Database\Query\Builder whereNotNull($columns, $boolean = 'and')
 * @method static int count($columns = '*')
 * @method static \Illuminate\Database\Query\Builder orderBy($column, $direction = 'asc')
 */
class DashboardBox extends ModelBase implements Interfaces\TemplateImporterInterface
{
    use Traits\AutoSUuidTrait;
    use Traits\DatabaseJsonOptionTrait;
    use Traits\NameLocalesTrait;

    /** the names in the other languages (ISS02859): read by the API, written by the form */
    protected $appends = ['name_locales'];
    use Traits\TemplateTrait;
    use Traits\UseRequestSessionTrait;

    protected $guarded = ['id'];
    protected $casts = ['options' => 'json'];

    /**
     * The name in the language of the user, when one is given for it (ISS02859, phase 2):
     * the stored name otherwise, and always on the pages that edit it (NameLocales).
     *
     * @param mixed $value the stored name
     * @return mixed
     */
    public function getDashboardBoxViewNameAttribute($value)
    {
        $options = $this->getAttributeValue('options');
        return \Exceedone\Exment\Services\NameLocales::pick(is_array($options) ? $options : null, $value);
    }


    // @phpstan-ignore-next-line
    public static $templateItems = [
        'excepts' => ['suuid', 'name_locales'],
        'langs' => [
            'keys' => ['row_no', 'column_no'],
            'values' => ['dashboard_box_view_name'],
        ],
        'parent' => 'dashboard_id',
        'uniqueKeys' => ['dashboard_id', 'row_no', 'column_no'],
        'enums' => [
            'dashboard_box_type' => DashboardBoxType::class,
        ],
        'uniqueKeyReplaces' => [
            [
                'replaceNames' => [
                    [
                        'replacingName' => 'options.target_table_id',
                        'replacedName' => [
                            'table_name' => 'options.target_table_name',
                        ]
                    ]
                ],
                'uniqueKeyClassName' => CustomTable::class,
            ],
            [
                'replaceNames' => [
                    [
                        'replacingName' => 'options.target_view_id',
                        'replacedName' => [
                            'suuid' => 'options.target_view_suuid',
                        ]
                    ]
                ],
                'uniqueKeyClassName' => CustomView::class,
            ],
            [
                'replaceNames' => [
                    [
                        'replacingName' => 'options.target_system_id',
                        'replacedName' => [
                            'name' => 'options.target_system_name',
                        ]
                    ]
                ],
                'uniqueKeySystemEnum' => DashboardBoxSystemPage::class,
            ],
            [
                'replaceNames' => [
                    [
                        'replacedName' => [
                            'table_name' => 'options.chart_axisx_table_name',
                            'column_name' => 'options.chart_axisx_column_name',
                            'view_column_type' => 'options.chart_axisx_view_column_type',
                            'view_kind_type' => 'options.chart_axisx_type',
                        ]
                    ]
                ],
                'uniqueKeyFunction' => 'getUniqueKeyValues',
                'uniqueKeyFunctionArgs' => ['options.chart_axisx'],
            ],
            [
                'replaceNames' => [
                    [
                        'replacedName' => [
                            'table_name' => 'options.chart_axisy_table_name',
                            'column_name' => 'options.chart_axisy_column_name',
                            'view_column_type' => 'options.chart_axisy_view_column_type',
                            'view_kind_type' => 'options.chart_axisy_type',
                        ]
                    ]
                ],
                'uniqueKeyFunction' => 'getUniqueKeyValues',
                'uniqueKeyFunctionArgs' => ['options.chart_axisy'],
            ],
            // series column of a multi-series chart: a view column reference like the axes
            [
                'replaceNames' => [
                    [
                        'replacedName' => [
                            'table_name' => 'options.chart_series_table_name',
                            'column_name' => 'options.chart_series_column_name',
                            'view_column_type' => 'options.chart_series_view_column_type',
                            'view_kind_type' => 'options.chart_series_type',
                        ]
                    ]
                ],
                'uniqueKeyFunction' => 'getUniqueKeyValues',
                'uniqueKeyFunctionArgs' => ['options.chart_series'],
            ],
        ],
    ];


    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Dashboard, $this>
     */
    public function dashboard()
    {
        return $this->belongsTo(Dashboard::class, 'dashboard_id');
    }

    /**
     * The box's place on its dashboard, "{row}-{column}": what a template names it by
     * (Dashboard::getTemplateExportItems / resolveFilterBarTargets), since the suuid is not
     * carried over, and how the filter bar setting form labels it.
     */
    public function positionKey(): string
    {
        return $this->row_no . '-' . $this->column_no;
    }


    // @phpstan-ignore-next-line
    public function getDashboardBoxItemAttribute()
    {
        // an unknown box type (a removed plugin) has no enum: null lets one stray box
        // degrade instead of taking the whole dashboard down
        $enum = DashboardBoxType::getEnum($this->dashboard_box_type);
        if (is_null($enum)) {
            return null;
        }
        $enum_class = $enum->getDashboardBoxItemClass();
        return $enum_class::getItem($this) ?? null;
    }

    /**
     * get eloquent using request settion.
     * now only support only id.
     */

    // @phpstan-ignore-next-line
    public static function getEloquent($id, $withs = [])
    {
        return static::getEloquentDefault($id, $withs);
    }

    /**
     * Get box html arrtibute. For
     *
     * @return array
     */

    // @phpstan-ignore-next-line
    public function getBoxHtmlAttr(): array
    {
        $attributes = [
            'row_no' => $this->row_no,
            'column_no' => $this->column_no,
            'dashboard_box_view_name' => $this->dashboard_box_view_name,
            'dashboard_box_type' => $this->dashboard_box_type,
        ];
        $item = $this->dashboard_box_item;
        $attributes = array_merge($item ? $item->attributes() : [], $attributes);

        return collect($attributes)->mapWithKeys(function ($attr, $key) {
            return ["data-$key" => $attr];
        })->toArray();
    }


    // @phpstan-ignore-next-line
    protected function getUniqueKeyValues($key)
    {
        if (is_array($key) && count($key) > 0) {
            $key = $key[0];
        }

        // an option the box does not carry (chart_series on a single-series chart) is not exported
        if (is_nullorempty(array_get($this, $key))) {
            return null;
        }

        // get dashboard value
        $view_column = CustomViewSummary::getSummaryViewColumn(array_get($this, $key));
        if (is_nullorempty($view_column)) {
            return [
                'table_name' => null,
                'column_name' => null,
                'view_column_type' => null,
                'view_kind_type' => null,
            ];
        } elseif ($view_column == Define::CHARTITEM_LABEL) {
            // get table name and view name
            $custom_table = CustomTable::getEloquent($this->getOption('target_table_id'));
            $custom_view = CustomView::getEloquent($this->getOption('target_view_id'));
            return [
                'table_name' => array_get($custom_table, 'table_name'),
                'column_name' => $view_column,
                'view_column_type' => $view_column,
                'view_kind_type' => array_get($custom_view, 'view_kind_type'),
            ];
        }

        $items = $view_column->getUniqueKeyValues();
        return [
            'table_name' => array_get($items, 'table_name'),
            'column_name' => array_get($items, 'column_name'),
            'view_column_type' => array_get($items, 'column_type'),
            'view_kind_type' => $view_column instanceof CustomViewSummary ? ViewKindType::AGGREGATE : ViewKindType::DEFAULT,
        ];
    }


    // @phpstan-ignore-next-line
    protected static function importReplaceJson(&$json, $options = [])
    {
        // switch dashboard_box_type
        $dashboard_box_type = DashboardBoxType::getEnumValue(array_get($json, 'dashboard_box_type'));
        switch ($dashboard_box_type) {
            // system box
            case DashboardBoxType::SYSTEM:
                $id = collect(DashboardBoxSystemPage::options())->first(function ($value) use ($json) {
                    return array_get($value, 'name') == array_get($json, 'options.target_system_name');
                })['id'] ?? null;
                array_set($json, 'options.target_system_id', $id);
                break;

                // list
            case DashboardBoxType::LIST:
            case DashboardBoxType::CALENDAR:
            case DashboardBoxType::CHART:
                // get target table
                array_set($json, 'options.target_table_id', CustomTable::getEloquent(array_get($json, 'options.target_table_name'))->id ?? null);
                // get target view using suuid
                array_set($json, 'options.target_view_id', CustomView::findBySuuid(\Exceedone\Exment\Services\TemplateImportExport\TemplateSuuids::get(CustomView::class, array_get($json, 'options.target_view_suuid')))->id ?? null);
                break;
        }

        // replace chartx and y
        static::importReplaceJsonCustomColumn('chart_axisx', $json);
        static::importReplaceJsonCustomColumn('chart_axisy', $json);
        static::importReplaceJsonCustomColumn('chart_series', $json);
    }


    // @phpstan-ignore-next-line
    protected static function importReplaceJsonCustomColumn($key, &$json)
    {
        $custom_column_key = "options.{$key}_column_name";
        $custom_table_key = "options.{$key}_table_name";
        $view_column_type_key = "options.{$key}_view_column_type";
        $table_type_key = "options.{$key}_type";

        $table_name = array_get($json, $custom_table_key);
        $column_name = array_get($json, $custom_column_key);
        $view_column_type = array_get($json, $view_column_type_key);

        switch ($view_column_type) {
            case Define::CHARTITEM_LABEL:
                $id = $view_column_type;
                break;
            case ConditionType::COLUMN:
                $custom_column = CustomColumn::getEloquent($column_name, $table_name);
                $id = array_get($custom_column, 'id');
                break;
            case ConditionType::SYSTEM:
                $custom_column = SystemColumn::getOption(['name' => $column_name]);
                $id = array_get($custom_column, 'id');
                break;
            case ConditionType::PARENT_ID:
                $id = Define::CUSTOM_COLUMN_TYPE_PARENT_ID;
                break;
        }

        /** @var mixed $id */
        if (isset($id) && \is_numeric($id)) {
            $table_type = array_get($json, $table_type_key);
            if ($table_type == ViewKindType::AGGREGATE) {
                /** @var CustomViewColumn|null $view_column */
                $view_column = CustomViewSummary::where('custom_view_id', array_get($json, 'options.target_view_id'))
                    ->where('view_column_type', $view_column_type)
                    ->where('view_column_target_id', $id)->first();
            } else {
                /** @var CustomViewColumn|null $view_column */
                $view_column = CustomViewColumn::where('custom_view_id', array_get($json, 'options.target_view_id'))
                    ->where('view_column_type', $view_column_type)
                    ->where('view_column_target_id', $id)->first();
            }
            if (isset($view_column)) {
                array_set($json, "options.{$key}", $table_type.'_'.$view_column->id);
            }
        }
        // Define::CHARTITEM_LABEL
        elseif (isset($id) && is_string($id)) {
            array_set($json, "options.{$key}", $id);
        }

        array_forget($json, $custom_column_key);
        array_forget($json, $custom_table_key);
        array_forget($json, $view_column_type_key);
        array_forget($json, $table_type_key);
    }
}
