<?php

namespace Exceedone\Exment\Model;

use ExmentAdminCore\Admin\Facades\Admin;
use Exceedone\Exment\Enums\DashboardType;
use Exceedone\Exment\Enums\UserSetting;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\JoinedOrgFilterType;
use Exceedone\Exment\Enums\SystemTableName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @phpstan-consistent-constructor
 * @property mixed $suuid
 * @property mixed $default_flg
 * @property mixed $dashboard_type
 * @property mixed $dashboard_name
 * @property mixed $dashboard_view_name
 * @property mixed $created_user_id
 * @property mixed $options
 * @method static int count($columns = '*')
 * @method static \Illuminate\Database\Query\Builder orderBy($column, $direction = 'asc')
 */
class Dashboard extends ModelBase implements Interfaces\TemplateImporterInterface
{
    use Traits\AutoSUuidTrait;
    use Traits\DatabaseJsonOptionTrait;
    use Traits\NameLocalesTrait;

    /** the names in the other languages (ISS02859): read by the API, written by the form */
    protected $appends = ['name_locales'];
    use Traits\DefaultFlgTrait;
    use Traits\TemplateTrait {
        getTemplateExportItems as protected templateExportItems;
        importTemplate as protected templateImport;
    }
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
    public function getDashboardViewNameAttribute($value)
    {
        $options = $this->getAttributeValue('options');
        return \Exceedone\Exment\Services\NameLocales::pick(is_array($options) ? $options : null, $value);
    }


    // @phpstan-ignore-next-line
    public static $templateItems = [
        'excepts' => ['suuid', 'name_locales'],
        'uniqueKeys' => ['dashboard_name'],
        'langs' => [
            'keys' => ['dashboard_name'],
            'values' => ['dashboard_view_name'],
        ],
        'enums' => [
            'dashboard_type' => DashboardType::class,
        ],
        'defaults' => [
            'options.row1' => 1,
            'options.row2' => 2,
            'options.row3' => 0,
            'options.row4' => 0,
        ],
        'children' =>[
            'dashboard_boxes' => DashboardBox::class,
        ],
    ];


    /**
     * @return HasMany<DashboardBox, $this>
     */
    public function dashboard_boxes(): HasMany
    {
        return $this->hasMany(DashboardBox::class, 'dashboard_id')
        ->orderBy('row_no')
        ->orderBy('column_no');
    }

    /**
     * Get dashboard items selecting row
     *
     * @param int $row_no
     * @return \Illuminate\Support\Collection
     */

    // @phpstan-ignore-next-line
    public function dashboard_row_boxes($row_no)
    {
        return DashboardBox::allRecords(function ($record) use ($row_no) {
            if ($record->dashboard_id != $this->id) {
                return false;
            }
            if ($record->row_no != $row_no) {
                return false;
            }
            return true;
        }, false)->sortBy('column_no');
    }

    // Form virtual attributes -------------------------------------------------------
    // The setting form binds these instead of the raw `options` JSON: each mutator merges
    // into options, so keys no form field manages survive a save.

    // @phpstan-ignore-next-line
    public function getRowSettingAttribute()
    {
        return $this->options;
    }

    // @phpstan-ignore-next-line
    public function setRowSettingAttribute(?array $options)
    {
        $this->setOption($options);
        return $this;
    }

    /**
     * Filter bar source table (options.filter_bar.source_table).
     */
    // @phpstan-ignore-next-line
    public function getFilterBarTableAttribute()
    {
        return $this->getOption('filter_bar.source_table');
    }

    // @phpstan-ignore-next-line
    public function setFilterBarTableAttribute($value)
    {
        return $this->setFilterBarOption('source_table', is_scalar($value) && !is_nullorempty($value) ? strval($value) : null);
    }

    /**
     * Filter bar items (options.filter_bar.dims) as form rows: column / label / targets / default.
     *
     * @return array<int, array{column:?string, label:?string, targets:string[], default:string}>
     */
    public function getFilterBarDimsAttribute()
    {
        $dims = $this->getOption('filter_bar.dims');
        return collect(is_array($dims) ? $dims : [])->map(function ($dim) {
            return [
                'column' => array_get($dim, 'column'),
                'label' => array_get($dim, 'label'),
                'targets' => array_values(array_filter((array) array_get($dim, 'targets', []), 'is_string')),
                'default' => static::textOf(array_get($dim, 'default')),
            ];
        })->values()->toArray();
    }

    // @phpstan-ignore-next-line
    public function setFilterBarDimsAttribute($value)
    {
        // "style" (the item's control) is set in the option JSON, not on the form: an item
        // keeps the one stored under its column, or the form's save would drop it
        $stored = [];
        $current = $this->getOption('filter_bar.dims');
        foreach (is_array($current) ? $current : [] as $dim) {
            if (is_array($dim) && is_string(array_get($dim, 'column'))) {
                $stored[$dim['column']] = $dim;
            }
        }
        $dims = [];
        foreach (is_array($value) ? $value : [] as $row) {
            $column = trim(static::textOf(array_get($row, 'column')));
            if ($column === '') {
                continue; // a row left blank is not a filter item
            }
            $label = trim(static::textOf(array_get($row, 'label')));
            $dim = ['column' => $column, 'label' => $label !== '' ? $label : $column];
            // target boxes: an empty multi-select posts nothing = every box
            $targets = array_values(array_filter((array) array_get($row, 'targets', []), function ($v) {
                return is_string($v) && $v !== '';
            }));
            if (count($targets)) {
                $dim['targets'] = $targets;
            }
            // initial selection (stored values; "min~max" for range items) — empty = none
            $default = trim(static::textOf(array_get($row, 'default')));
            if ($default !== '') {
                $dim['default'] = $default;
            }
            $style = $stored[$column]['style'] ?? null;
            if (in_array($style, ['select', 'range'], true)) {
                $dim['style'] = $style;
            }
            $dims[] = $dim;
        }
        return $this->setFilterBarOption('dims', count($dims) ? $dims : null);
    }

    /**
     * A posted or imported value as text: '' for one that is no scalar (an array where a
     * text is expected), which strval() would fail on.
     *
     * @param mixed $value
     */
    protected static function textOf($value): string
    {
        return is_scalar($value) ? strval($value) : '';
    }

    /**
     * Write one key inside options.filter_bar (null = remove it).
     *
     * @param string $key
     * @param mixed $value
     * @return $this
     */
    protected function setFilterBarOption($key, $value)
    {
        $bar = $this->getOption('filter_bar');
        $bar = is_array($bar) ? $bar : [];
        if (is_null($value)) {
            unset($bar[$key]);
        } else {
            $bar[$key] = $value;
        }
        return $this->setOption('filter_bar', $bar);
    }

    /**
     * Forgets deleted boxes among the filter items' target boxes (filter_bar.dims[].targets),
     * in one save: boxes deleted together each hold their own copy of the dashboard, a save
     * per box would write back the targets the one before removed.
     * An item left without a target narrows every box again — what its setting form shows for
     * it, and what the form's next save would make of a target it cannot list anyway.
     *
     * @param string[] $suuids
     */
    public function forgetFilterBarTargets(array $suuids): void
    {
        $dims = $this->getOption('filter_bar.dims');
        if (!is_array($dims) || empty($suuids)) {
            return;
        }
        $changed = false;
        foreach ($dims as $i => $dim) {
            $targets = is_array($dim) ? array_get($dim, 'targets') : null;
            if (!is_array($targets) || empty(array_intersect($targets, $suuids))) {
                continue;
            }
            $targets = array_values(array_diff($targets, $suuids));
            if (empty($targets)) {
                unset($dims[$i]['targets']);
            } else {
                $dims[$i]['targets'] = $targets;
            }
            $changed = true;
        }
        if ($changed) {
            $this->setFilterBarOption('dims', $dims);
            $this->save();
        }
    }

    // Template export / import -----------------------------------------------------------
    // A box does not keep its suuid through a template import (DashboardBox excepts it), so
    // the filter bar's target boxes (filter_bar.dims[].targets) are exported by POSITION,
    // "{row}-{column}" (DashboardBox::positionKey), and once the boxes are imported under the
    // dashboard each position is replaced by the suuid of the box now standing there
    // (resolveFilterBarTargets — a box created on a fresh system, or the existing box of that
    // position when the import overwrites an existing dashboard; an update import skips an
    // existing dashboard altogether, boxes included, so the pass then finds nothing to rename).

    /**
     * @param bool $is_lang
     * @return array<string, mixed>
     */
    public function getTemplateExportItems($is_lang = false)
    {
        $array = $this->templateExportItems($is_lang);
        $dims = array_get($array, 'options.filter_bar.dims');
        if (is_array($dims)) {
            $positions = [];
            foreach ($this->dashboard_boxes as $box) {
                $positions[(string) $box->suuid] = $box->positionKey();
            }
            array_set($array, 'options.filter_bar.dims', static::renameFilterBarTargets($dims, $positions));
        }
        return $array;
    }

    /**
     * The trait's import (the dashboard, then its boxes), followed by one pass over the
     * filter bar's position targets.
     *
     * @param array<string, mixed> $array
     * @param bool $is_update
     * @param array<string, mixed> $options
     * @return \Illuminate\Database\Eloquent\Model|null  the trait's result (TemplateTrait::importTemplate)
     */
    public static function importTemplate($array, $is_update, $options = [])
    {
        $dashboard = static::templateImport($array, $is_update, $options);
        if ($dashboard instanceof self) {
            $dashboard->resolveFilterBarTargets();
        }
        return $dashboard;
    }

    /**
     * Put each box's suuid where its position "{row}-{column}" stands in
     * filter_bar.dims[].targets; saves only when something was replaced.
     *
     * @return void
     */
    public function resolveFilterBarTargets()
    {
        $bar = $this->getOption('filter_bar');
        $dims = is_array($bar) ? array_get($bar, 'dims') : null;
        if (!is_array($dims)) {
            return;
        }
        $suuids = [];
        foreach ($this->dashboard_boxes as $box) {
            $suuids[$box->positionKey()] = (string) $box->suuid;
        }
        $renamed = static::renameFilterBarTargets($dims, $suuids);
        if ($renamed !== $dims) {
            // the whole bar is written back: setOption takes a plain key, not a dot path
            $bar['dims'] = $renamed;
            $this->setOption('filter_bar', $bar);
            $this->save();
        }
    }

    /**
     * The filter bar items with every target found in $map renamed to its value; a target
     * $map does not know is kept as it is.
     *
     * @param array<int, mixed> $dims  filter_bar.dims
     * @param array<string, string> $map  target => replacement
     * @return array<int, mixed>
     */
    public static function renameFilterBarTargets(array $dims, array $map): array
    {
        foreach ($dims as $i => $dim) {
            if (!is_array($dim) || !is_array(array_get($dim, 'targets'))) {
                continue;
            }
            foreach ($dim['targets'] as $j => $target) {
                if (is_string($target) && isset($map[$target])) {
                    $dims[$i]['targets'][$j] = $map[$target];
                }
            }
        }
        return $dims;
    }

    /**
     * Keep options.filter_bar consistent whatever wrote it: drop a half-configured bar
     * (no source table or no items) and duplicate columns (one item per column).
     *
     * @return void
     */
    protected function normalizeFilterBarOption()
    {
        $bar = $this->getOption('filter_bar');
        if (!is_array($bar)) {
            return;
        }
        $dims = [];
        foreach ((array) array_get($bar, 'dims', []) as $dim) {
            $column = array_get($dim, 'column');
            $key = is_scalar($column) ? strval($column) : '';
            if ($key !== '' && !isset($dims[$key])) {
                $dims[$key] = $dim;
            }
        }
        $source = array_get($bar, 'source_table');
        if (!is_scalar($source) || is_nullorempty($source) || empty($dims)) {
            $this->forgetOption('filter_bar');
            return;
        }
        $bar['dims'] = array_values($dims);
        $this->setOption('filter_bar', $bar);
    }


    /**
     * @return HasMany<DataShareAuthoritable, $this>
     */
    public function data_share_authoritables(): HasMany
    {
        return $this->hasMany(DataShareAuthoritable::class, 'parent_id')
            ->where('parent_type', '_dashboard');
    }

    /**
     * get default dashboard
     */

    // @phpstan-ignore-next-line
    public static function getDefault()
    {
        $user = Admin::user();
        // get request
        $request = request();

        // get dashboard using query
        if (!is_null($request->input('dashboard'))) {
            $suuid = $request->input('dashboard');
            // if query has view id, set form.
            $dashboard = static::findBySuuid($suuid);
            // set suuid
            if (isset($user)) {
                $user->setSettingValue(UserSetting::DASHBOARD, $suuid);
            }
        }
        // if url doesn't contain dashboard query, get dashboard user setting.
        if (!isset($dashboard) && isset($user)) {
            // get suuid
            $suuid = $user->getSettingValue(UserSetting::DASHBOARD);
            $dashboard = static::findBySuuid($suuid);
        }
        // if null, get dashboard first.
        if (!isset($dashboard)) {
            $dashboard = static::where('default_flg', true)->first();
        }
        if (!isset($dashboard)) {
            $dashboard = static::first();
        }

        // create new dashboard
        if (!isset($dashboard)) {
            $dashboard = new Dashboard();
            $dashboard->dashboard_type = DashboardType::SYSTEM;
            $dashboard->dashboard_name = 'system_default_dashboard';
            $dashboard->dashboard_view_name = exmtrans('dashboard.default_dashboard_name');
            $dashboard->options = ['row1' => 1, 'row2' => 2, 'row3' => 0, 'row4' => 0];
            $dashboard->save();
        }

        return $dashboard;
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

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            $model->setDefaultFlg(null, 'setDefaultFlgFilter', 'setDefaultFlgSet');
        });
        static::updating(function ($model) {
            $model->setDefaultFlg(null, 'setDefaultFlgFilter', 'setDefaultFlgSet');
        });

        static::saving(function ($model) {
            $model->normalizeFilterBarOption();
        });

        static::created(function ($model) {
            if ($model->dashboard_type == DashboardType::USER) {
                // save Authoritable
                DataShareAuthoritable::setDataAuthoritable($model);
            }
        });

        // delete event
        static::deleting(function ($model) {
            // Delete items
            $model->deletingChildren();
        });

        // add global scope
        static::addGlobalScope('showableDashboards', function (Builder $builder) {
            static::showableDashboards($builder);
        });
    }


    // @phpstan-ignore-next-line
    protected function setDefaultFlgFilter($query)
    {
        $query->where('dashboard_type', $this->dashboard_type);

        if ($this->dashboard_type == DashboardType::USER) {
            // the dashboard owner's, not the saving user's: a user it is shared with for
            // editing saves it too (setting form, a box deleted), and must reach the owner's
            // dashboards not shared with them as well
            $query->withoutGlobalScope('showableDashboards');
            $owner = $this->created_user_id;
            if (!isset($owner)) {
                $login_user = \Exment::user();
                $owner = isset($login_user) ? $login_user->getUserId() : null;
            }
            $query->where('created_user_id', $owner);
        }
    }


    // @phpstan-ignore-next-line
    protected function setDefaultFlgSet()
    {
        // set if only this flg is system
        if ($this->dashboard_type == DashboardType::SYSTEM) {
            $this->default_flg = true;
        }
    }

    /**
     * scope user showable Dashboards
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */

    // @phpstan-ignore-next-line
    protected static function showableDashboards($query)
    {
        $user = \Exment::user();
        // a guest sees only the dashboards shared with them, not the system ones (ISS02980)
        if (\Exceedone\Exment\Services\Guest\GuestPolicy::is($user)) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('dashboard_type', DashboardType::SYSTEM);
        }

        if (!isset($user)) {
            return;
        }

        if (!hasTable(getDBTableName(SystemTableName::USER, false)) || !hasTable(getDBTableName(SystemTableName::ORGANIZATION, false))) {
            return;
        }

        $query->orWhere(function ($query) use ($user) {
            $query->where('dashboard_type', DashboardType::USER);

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

    /**
     * Check this login user has edit permission this dashboard
     *
     * @return boolean
     */
    public function hasEditPermission()
    {
        $login_user = \Exment::user();
        if ($this->dashboard_type == DashboardType::SYSTEM) {
            return static::hasSystemPermission();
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


    // @phpstan-ignore-next-line
    public static function hasSystemPermission()
    {

        return \Admin::user()->hasPermission(Permission::SYSTEM);
    }


    // @phpstan-ignore-next-line
    public static function hasPermission()
    {
        return System::userdashboard_available() || static::hasSystemPermission();
    }


    // @phpstan-ignore-next-line
    public function deletingChildren()
    {
        $this->dashboard_boxes()->delete();
        // delete data_share_authoritables
        DataShareAuthoritable::deleteDataAuthoritable($this);
    }
}
