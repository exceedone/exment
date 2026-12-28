<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Database\Eloquent\ExtendedBuilder;
use Exceedone\Exment\Enums\CopyColumnType;
use Exceedone\Exment\Services\Calc\CalcEvaluator;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @phpstan-consistent-constructor
 * @property mixed $from_custom_table_id
 * @method static int count($columns = '*')
 * @method static ExtendedBuilder whereIn($column, $values, $boolean = 'and', $not = false)
 * @method static ExtendedBuilder orderBy($column, $direction = 'asc')
 * @method static ExtendedBuilder create(array<mixed> $attributes = [])
 */
class CustomCopy extends ModelBase implements Interfaces\TemplateImporterInterface
{
    use Traits\UseRequestSessionTrait;
    use Traits\AutoSUuidTrait;
    use Traits\DatabaseJsonOptionTrait;
    use Traits\TemplateTrait;

    protected $casts = ['options' => 'json'];

    /** What the brackets of the create-form button say (options.create_label_type) */
    public const CREATE_LABEL_AUTO = 'auto';
    public const CREATE_LABEL_TABLE = 'table';
    public const CREATE_LABEL_LABEL = 'label';

    /**
     * The label of the button in the language of the user, when one is given for it
     * (label_locale_<locale> in the options: the templates give them, TemplateNames); the stored
     * label otherwise, and always on the pages that edit or export it (NameLocales). Null when
     * there is no label.
     */
    public function label(): ?string
    {
        $options = $this->options;
        $options = is_array($options) ? $options : null;
        $stored = array_get($options ?? [], 'label');
        $label = \Exceedone\Exment\Services\NameLocales::pickField($options, 'label', $stored);
        return is_string($label) ? $label : null;
    }


    // @phpstan-ignore-next-line
    public static $templateItems = [
        'excepts' => ['from_custom_table', 'to_custom_table', 'target_copy_name'],
        'langs' => [
            'keys' => ['suuid'],
            'values' => ['options.label'],
        ],
        'uniqueKeys' => ['suuid'],
        'uniqueKeyReplaces' => [
            [
                'replaceNames' => [
                    [
                        'replacingName' => 'from_custom_table_id',
                        'replacedName' => [
                            'table_name' => 'from_custom_table_name',
                        ]
                    ],
                ],
                'uniqueKeyClassName' => CustomTable::class,
            ],
            [
                'replaceNames' => [
                    [
                        'replacingName' => 'to_custom_table_id',
                        'replacedName' => [
                            'table_name' => 'to_custom_table_name',
                        ]
                    ],
                ],
                'uniqueKeyClassName' => CustomTable::class,
            ],
        ],
        'children' =>[
            'custom_copy_columns' => CustomCopyColumn::class,
            'custom_copy_input_columns' => CustomCopyColumn::class,
        ],
    ];


    /**
     * The copy of the children (options.child_copy: its id; a template names it by its suuid,
     * options.child_copy_suuid, as an id is not the same on another site).
     */
    public function childCopy(): ?CustomCopy
    {
        $id = $this->getOption('child_copy');
        if (!is_nullorempty($id)) {
            /** @var CustomCopy|null $copy */
            $copy = static::query()->find($id);
            if (isset($copy)) {
                return $copy;
            }
        }
        $suuid = $this->getOption('child_copy_suuid');
        if (!is_nullorempty($suuid)) {
            /** @var CustomCopy|null $copy */
            $copy = static::query()->where('suuid', $suuid)->first();
            return $copy;
        }
        return null;
    }

    /**
     * A template names the copy of the children by its suuid (not its id).
     *
     * @param array<mixed> $array
     * @param-out array<mixed> $array
     * @return void
     */
    protected static function exportReplaceJson(&$array)
    {
        $id = array_get($array, 'options.child_copy');
        if (!is_nullorempty($id)) {
            /** @var CustomCopy|null $child */
            $child = static::query()->find($id);
            if (isset($child)) {
                $array['options']['child_copy_suuid'] = $child->suuid;
            }
            array_forget($array, 'options.child_copy');
        }
    }

    /**
     * The copy of the children named by its suuid: its id on this site (when it is there already;
     * otherwise it is found by its suuid when the copy runs).
     *
     * @param array<string, mixed> $json
     * @param array<string, mixed> $options
     * @return string
     */
    protected static function importReplaceJson(&$json, $options = [])
    {
        $suuid = array_get($json, 'options.child_copy_suuid');
        if (!is_nullorempty($suuid)) {
            $child = static::query()->where('suuid', $suuid)->first();
            if (isset($child)) {
                $json['options']['child_copy'] = $child->id;
            }
        }
        return \Exceedone\Exment\Enums\TemplateImportResult::SUCCESS;
    }

    /**
     * @return BelongsTo<CustomTable, $this>
     */
    public function from_custom_table(): BelongsTo
    {
        return $this->belongsTo(CustomTable::class, 'from_custom_table_id');
    }


    /**
     * @return BelongsTo<CustomTable, $this>
     */
    public function to_custom_table(): BelongsTo
    {
        return $this->belongsTo(CustomTable::class, 'to_custom_table_id');
    }


    /**
     * @return HasMany<CustomCopyColumn, $this>
     */
    public function custom_copy_columns(): HasMany
    {
        return $this->hasMany(CustomCopyColumn::class, 'custom_copy_id')
        ->where('copy_column_type', CopyColumnType::DEFAULT);
    }


    /**
     * @return HasMany<CustomCopyColumn, $this>
     */
    public function custom_copy_input_columns(): HasMany
    {
        return $this->hasMany(CustomCopyColumn::class, 'custom_copy_id')
        ->where('copy_column_type', CopyColumnType::INPUT);
    }

    /**
     * execute data copy with request parameter
     */

    // @phpstan-ignore-next-line
    public function executeRequest($from_custom_value, $request = null)
    {
        return $this->execute($from_custom_value, $request->all());
    }

    /**
     * execute data copy
     */

    // @phpstan-ignore-next-line
    public function execute($from_custom_value, $inputs = null)
    {
        $to_custom_value = null;
        $saved = false;
        try {
            $this->executeInTransaction($to_custom_value, $from_custom_value, $inputs);
            $saved = true;
        } finally {
            \Exceedone\Exment\Services\SharedFiles::finish($saved);
        }

        return [
            'result'  => true,
            'toastr' => sprintf(exmtrans('common.message.success_execute')),
            // set redirect url
            'redirect' => admin_urls('data', $this->to_custom_table->table_name, $to_custom_value->id)
        ];
    }

    /**
     * @param CustomValue|null $to_custom_value the record made
     * @param CustomValue $from_custom_value
     * @param array<string, mixed>|null $inputs
     * @return void
     */
    protected function executeInTransaction(&$to_custom_value, $from_custom_value, $inputs): void
    {
        \ExmentDB::transaction(function () use (&$to_custom_value, $from_custom_value, $inputs) {
            $to_custom_value = static::saveCopyModel(
                $this->custom_copy_columns,
                $this->custom_copy_input_columns,
                $this->to_custom_table,
                $from_custom_value,
                $inputs
            );

            $child_copy = $this->childCopy();
            if (isset($child_copy)) {

                // get from-children values
                $from_child_custom_values = $from_custom_value->getChildrenValues($child_copy->from_custom_table_id) ?? [];

                // loop children values
                foreach ($from_child_custom_values as $from_child_custom_value) {
                    // update parent_id to $to_custom_value->id
                    $from_child_custom_value->parent_id = $to_custom_value->id;
                    $from_child_custom_value->parent_type = $this->to_custom_table->table_name;
                    // execute copy
                    static::saveCopyModel(
                        $child_copy->custom_copy_columns,
                        $child_copy->custom_copy_input_columns,
                        $child_copy->to_custom_table,
                        $from_child_custom_value,
                        null,
                        true
                    );
                }

                // the sums and counts of the children copied (ISS02870)
                if (count(CalcEvaluator::recalculate($to_custom_value)) > 0) {
                    $to_custom_value->saveOrFail();
                }
            }

            return true;
        });
    }


    /**
     * The copy settings whose button is on the new-record form of this table.
     *
     * Only settings the admin turned on ("use_on_create"), and only those whose
     * source table the user may see, so the button never offers data the user
     * cannot open.
     *
     * @param CustomTable $to_custom_table
     * @return \Illuminate\Database\Eloquent\Collection<int, static>
     */
    public static function getCreateSources(CustomTable $to_custom_table)
    {
        return static::query()->where('to_custom_table_id', $to_custom_table->id)->get()->filter(function ($copy) {
            if (!boolval($copy->getOption('use_on_create'))) {
                return false;
            }
            $from = $copy->from_custom_table;
            return isset($from) && $from->hasPermission(\Exceedone\Exment\Enums\Permission::AVAILABLE_VIEW_CUSTOM_VALUE);
        })->values();
    }

    /**
     * The label of the button on the new-record form.
     *
     * The admin picks what the brackets say: the copy-from table, their own label,
     * or "auto" - nothing, or the copy-from table when the form has more than one
     * such button (and the button label of each, when two or more copy from the same
     * table, #2274).
     *
     * @param CustomCopy $copy
     * @param bool $several
     * @param iterable<CustomCopy>|null $copies the settings whose buttons are on the same form
     * @return string
     */
    public static function getCreateLabel(CustomCopy $copy, bool $several, ?iterable $copies = null): string
    {
        $type = $copy->getOption('create_label_type') ?? static::CREATE_LABEL_AUTO;
        $label = $copy->getOption('create_label');
        if ($type == static::CREATE_LABEL_LABEL && is_string($label) && trim($label) !== '') {
            return strval(exmtrans('custom_copy.copy_from.button_table', trim($label)));
        }
        // Auto, and other settings on the form copy from the same table: the table's name
        // would be the same on each, so the button label of the setting tells them apart,
        // unless it is empty or the default "コピー" (#2274).
        if ($type != static::CREATE_LABEL_TABLE && $several && isset($copies)) {
            $same = 0;
            foreach ($copies as $other) {
                if (intval($other->from_custom_table_id) === intval($copy->from_custom_table_id)) {
                    $same++;
                }
            }
            $button = $copy->label();
            if ($same > 1 && is_string($button) && trim($button) !== '' && trim($button) !== exmtrans('common.copy')) {
                return strval(exmtrans('custom_copy.copy_from.button_table', trim($button)));
            }
        }
        if ($type == static::CREATE_LABEL_TABLE || $several) {
            return strval(exmtrans('custom_copy.copy_from.button_table', $copy->from_custom_table->table_view_name));
        }
        return strval(exmtrans('custom_copy.copy_from.button'));
    }

    /**
     * Make a new record of the copy-to table from a record, without saving it.
     *
     * The new-record form starts from this model: the user sees the values,
     * changes what differs, and only then saves.
     *
     * @param CustomValue $from_custom_value
     * @return CustomValue
     */
    public function makeNewModel($from_custom_value)
    {
        $to_custom_value = static::makeCopyModel(
            $this->custom_copy_columns,
            $this->to_custom_table,
            $from_custom_value
        );
        // the calc columns from the values copied, as the form would show them (ISS02870)
        CalcEvaluator::recalculate($to_custom_value);
        return $to_custom_value;
    }

    // @phpstan-ignore-next-line
    protected static function saveCopyModel(
        $custom_copy_columns,
        $custom_copy_input_columns,
        $to_custom_table,
        $from_custom_value,
        $inputs = null,
        $skipParent = false
    ) {
        $to_custom_value = static::makeCopyModel($custom_copy_columns, $to_custom_table, $from_custom_value, $skipParent);

        // has input parameters, set value from input
        if (isset($inputs)) {
            foreach ($custom_copy_input_columns as $custom_copy_input_column) {
                $custom_column = $custom_copy_input_column->to_custom_column;
                if (is_nullorempty($custom_column)) {
                    continue;
                }
                // get input value
                $val = array_get($inputs, $custom_column->column_name);
                if (isset($val)) {
                    $to_custom_value->setValue($custom_column->column_name, $val);
                }
            }
        }
        // the calc columns from the values copied and typed in the dialog: the dialog has no
        // calc of the form (ISS02870)
        CalcEvaluator::recalculate($to_custom_value);
        // files of its own, not those of the record it is made from
        \Exceedone\Exment\Services\SharedFiles::own($to_custom_value);
        // save
        $to_custom_value->saveOrFail();
        return $to_custom_value;
    }

    // @phpstan-ignore-next-line
    protected static function makeCopyModel(
        $custom_copy_columns,
        $to_custom_table,
        $from_custom_value,
        $skipParent = false
    ) {
        // get to_custom_value model
        $to_modelname = getModelName($to_custom_table);
        $to_custom_value = new $to_modelname();

        // set system column
        $to_custom_value->parent_id = $from_custom_value->parent_id;
        $to_custom_value->parent_type = $from_custom_value->parent_type;

        // loop for custom_copy_columns
        foreach ($custom_copy_columns as $custom_copy_column) {
            $fromkey = static::getColumnValueKey(
                $custom_copy_column->from_condition_item,
                $custom_copy_column->from_column_target_id,
                $custom_copy_column->from_custom_column
            );
            $val = array_get($from_custom_value, $fromkey);

            $tokeys = static::getColumnValueKey(
                $custom_copy_column->to_condition_item,
                $custom_copy_column->to_column_target_id,
                $custom_copy_column->to_custom_column
            );

            if ($skipParent && $tokeys == Define::PARENT_ID_NAME) {
                continue;
            }

            $tokeys = explode('.', $tokeys);
            if (count($tokeys) > 1 && $tokeys[0] == 'value') {
                $to_custom_value->setValue($tokeys[1], $val);
            } else {
                $to_custom_value->{$tokeys[0]} = $val;
            }
        }

        return $to_custom_value;
    }


    // @phpstan-ignore-next-line
    protected static function getColumnValueKey($condition_item, $column_type_target, $custom_column)
    {
        return $condition_item ? $condition_item->getColumnValueKey($column_type_target, $custom_column) : null;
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


    // @phpstan-ignore-next-line
    public function deletingChildren()
    {
        $this->custom_copy_columns()->delete();
        $this->custom_copy_input_columns()->delete();
    }

    protected static function boot()
    {
        parent::boot();

        static::deleting(function ($model) {
            $model->deletingChildren();
        });
        static::saving(function ($model) {
            $model->forgetOldLabels();
        });
    }

    /**
     * When the label is changed (the settings of the copy), its labels in the other languages
     * were for the old one: they are removed, so every language shows the new label (as a name
     * changed on a settings page, NameLocales: the stored one is shown when there is none).
     */
    protected function forgetOldLabels(): void
    {
        if (!$this->exists) {
            return;
        }
        $old = $this->getOriginal('options');
        $old = is_string($old) ? json_decode($old, true) : $old;
        $new = $this->options;
        if (!is_array($new)) {
            return;
        }
        $before = is_array($old) ? array_get($old, 'label') : null;
        if (strval($before) === strval(array_get($new, 'label'))) {
            return;
        }
        // those given with the new label (a template imported again) are kept
        $prefix = 'label_locale_';
        $old = is_array($old) ? $old : [];
        $kept = array_filter($new, fn ($value, $key) => !str_starts_with(strval($key), $prefix) || ($old[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);
        if (count($kept) !== count($new)) {
            $this->options = $kept;
        }
    }
}
