<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Database\Eloquent\ExtendedBuilder;
use Exceedone\Exment\Enums;
use Exceedone\Exment\Enums\CopyColumnType;
use Exceedone\Exment\Enums\CustomOperationType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-consistent-constructor
 * @property mixed $operation_type
 * @property mixed $operation_name
 * @property mixed $custom_table_id
 * @method static int count($columns = '*')
 * @method static ExtendedBuilder whereNull($columns, $boolean = 'and', $not = false)
 * @method static ExtendedBuilder orderBy($column, $direction = 'asc')
 * @method static ExtendedBuilder create(array<mixed> $attributes = [])
 */
class CustomOperation extends ModelBase
{
    use Traits\UseRequestSessionTrait;
    use Traits\ClearCacheTrait;
    use Traits\AutoSUuidTrait;
    use Traits\DatabaseJsonOptionTrait;

    protected $casts = ['options' => 'json', 'operation_type' => 'array'];
    protected $appends = ['condition_join', 'active_flg', 'condition_reverse'];



    /**
     * @return BelongsTo<CustomTable, $this>
     */
    public function custom_table(): BelongsTo
    {
        return $this->belongsTo(CustomTable::class, 'custom_table_id');
    }


    /**
     * @return HasMany<CustomOperationColumn, $this>
     */
    public function custom_operation_columns(): HasMany
    {
        return $this->hasMany(CustomOperationColumn::class, 'custom_operation_id')
            ->where('operation_column_type', CopyColumnType::DEFAULT);
    }


    /**
     * @return HasMany<CustomOperationColumn, $this>
     */
    public function custom_operation_input_columns(): HasMany
    {
        return $this->hasMany(CustomOperationColumn::class, 'custom_operation_id')
            ->where('operation_column_type', CopyColumnType::INPUT);
    }


    /**
     * @return MorphMany<Condition, $this>
     */
    public function custom_operation_conditions(): MorphMany
    {
        return $this->morphMany(Condition::class, 'morph', 'morph_type', 'morph_id');
    }


    // @phpstan-ignore-next-line
    public function getCustomTableCacheAttribute()
    {
        return CustomTable::getEloquent($this->custom_table_id);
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


    // @phpstan-ignore-next-line
    public function getActiveFlgAttribute()
    {
        $active_flg = $this->getOption('active_flg');
        return is_null($active_flg) || $active_flg;
    }


    // @phpstan-ignore-next-line
    public function setActiveFlgAttribute($val)
    {
        $this->setOption('active_flg', $val);

        return $this;
    }


    // @phpstan-ignore-next-line
    public function deletingChildren()
    {
        $this->custom_operation_columns()->delete();
        $this->custom_operation_input_columns()->delete();
        $this->custom_operation_conditions()->delete();
    }

    protected static function boot()
    {
        parent::boot();

        static::deleting(function ($model) {
            $model->deletingChildren();
        });
    }

    /**
     * check if operation target data
     *
     * @param CustomValue $custom_value
     * @param CustomOperationType|array $operation_types
     * @return boolean is match operation type and conditions.
     */

    // @phpstan-ignore-next-line
    public function isOperationTarget($custom_value, $operation_types)
    {
        if (!$this->matchOperationType($operation_types)) {
            return false;
        }
        return $this->isMatchCondition($custom_value);
    }

    /**
     * Match(contain) operation type.
     *
     * @param CustomOperationType|array $operation_types
     * @return bool is match operation type. if $operation_types is multiple, whether contains.
     */

    // @phpstan-ignore-next-line
    public function matchOperationType($operation_types)
    {
        $operation_types = toArray($operation_types);

        // if contains setting's $this->operation_type
        return collect($operation_types)->contains(function ($value, $key) {
            return collect($this->operation_type)->contains(function ($o) use ($value) {
                return isMatchString($value, $o);
            });
        });
    }

    /**
     * check if custom_value is match for conditions(with reverse option).
     * @param CustomValue $custom_value
     * @return bool is match condition.
     */
    public function isMatchCondition($custom_value)
    {
        $result = $this->_isMatchCondition($custom_value);
        if (boolval($this->condition_reverse)) {
            $result = !$result;
        }
        return $result;
    }

    /**
     * check if custom_value is match for conditions.
     * @param CustomValue $custom_value
     * @return bool is match condition.
     */
    public function _isMatchCondition($custom_value)
    {
        $is_or = $this->condition_join == 'or';
        foreach ($this->custom_operation_conditions as $condition) {
            if ($is_or) {
                if ($condition->isMatchCondition($custom_value)) {
                    return true;
                }
            } else {
                if (!$condition->isMatchCondition($custom_value)) {
                    return false;
                }
            }
        }
        return !$is_or;
    }

    /**
     * Check all operations related to custom-table
     * If operation type and filter is matched, then update target column's value
     *
     * @param CustomOperationType|array|string $operation_types
     * @param CustomValue $custom_value
     * @param boolean $is_save
     */

    // @phpstan-ignore-next-line
    public static function operationExecuteEvent($operation_types, &$custom_value, $is_save = false)
    {
        $custom_table = $custom_value->custom_table;
        $operations = $custom_table->operations;
        $update_flg = false;

        if (count($operations) > 0) {
            foreach ($operations as $operation) {
                // if $operation_type is trigger and custom-value is match for conditions, execute
                if ($operation->active_flg && $operation->isOperationTarget($custom_value, $operation_types)) {
                    $updates = $operation->getUpdateValues($custom_value);
                    $custom_value->setValue($updates);
                    $update_flg = true;
                }
            }
        }

        if ($is_save && $update_flg) {
            $custom_value->save();
        }
    }

    /**
     * Whether the button of this operation is shown on the record's page and may run there.
     *
     * The user has to be allowed to edit the record (its permission, its parent, an
     * administrator's user record), as CustomValue::enableEdit() answers, but:
     * - "Disable on screen" of the table (options.form_action_disable_flg, edit) only hides the
     *   [Edit] button: the buttons of the data update settings are updates the administrator
     *   defined, and they are shown and run as on v4 (#2171).
     * - A data the workflow locks has the button only when the setting says so
     *   (options.button_workflow_locked, #1623).
     *
     * @param CustomValue $custom_value
     * @return bool|\Exceedone\Exment\Enums\ErrorCode true, or why not
     */
    public function enableButton($custom_value)
    {
        return $custom_value->enableEdit(false, true, !boolval($this->getOption('button_workflow_locked')));
    }

    /**
     * execute update operation
     *
     * @param CustomTable $custom_table
     * @param int|string $id signle id or id string
     * @param array $inputs input from dialog form
     * @param bool $checkFormAction if true, the button of the record's page: checked as the button is shown (enableButton)
     * @return bool success or not
     */

    // @phpstan-ignore-next-line
    public function execute($custom_table, $id, $inputs = null, $checkFormAction = false)
    {
        $ids = stringToArray($id);
        $custom_values = $custom_table->getValueModel()->find($ids);

        // The button is only shown to those who can edit the record, and the
        // request has to hold to the same: the edit permission of each record,
        // its workflow lock and its parent, as CustomValue::enableEdit() answers.
        // That includes UserTrait::disabled_edit_trait: only an administrator
        // changes an administrator's user record. The button of the record's
        // page is checked as it is shown (enableButton).
        foreach ($custom_values as $custom_value) {
            $code = $checkFormAction ? $this->enableButton($custom_value) : $custom_value->enableEdit(false);
            if ($code !== true) {
                return ($code instanceof \Exceedone\Exment\Enums\ErrorCode ? $code : \Exceedone\Exment\Enums\ErrorCode::PERMISSION_DENY())->getMessage();
            }
        }

        // check isMatchCondition
        $notMatchConditions = $custom_values->filter(function ($custom_value) {
            return !$this->isMatchCondition($custom_value);
        });
        if ($notMatchConditions->count() > 0) {
            $label = $notMatchConditions->map(function ($notMatchCondition) {
                return $notMatchCondition->getLabel();
            })->implode(exmtrans('common.separate_word'));

            return exmtrans('custom_value.message.operation_contains_notmatch_condition', $label);
        }

        // Update value
        \DB::beginTransaction();
        try {
            foreach ($custom_values as $custom_value) {
                $updates = $this->getUpdateValues($custom_value, $inputs);
                $original = $custom_value->value;
                $custom_value->setValueStrictly($updates);
                // what a person enters in the dialog: the references this person may not see stay (HiddenReferences). The values
                // of the button itself are written as they are set
                $entered = array_intersect_key($updates, array_flip($this->inputColumnNames()));
                $custom_value->setValue(\Exceedone\Exment\Services\HiddenReferences::keepOnScreen($custom_table, $entered, $original));
                $custom_value->save();
            }
            \DB::commit();
        } catch (\Exception $ex) {
            \DB::rollback();
            if ($ex instanceof ValidationException) {

                // @phpstan-ignore-next-line
                return \Illuminate\Support\Arr::first(array_flatten($ex->validator->getMessages()));
            }
            throw $ex;
        }

        return true;
    }

    /**
     * The columns a person enters in the dialog of the button.
     *
     * @return array<int, string>
     */
    protected function inputColumnNames(): array
    {
        $names = [];
        foreach ($this->custom_operation_input_columns as $operation_column) {
            $custom_column = $operation_column->custom_column;
            if ($custom_column instanceof CustomColumn) {
                $names[] = strval($custom_column->column_name);
            }
        }
        return $names;
    }

    /**
     * Get update values. Convert update_value, or set system value.
     *
     * @param CustomValue $model
     * @param array $inputs
     * @return array "value"'s array.
     */

    // @phpstan-ignore-next-line
    protected function getUpdateValues($model, $inputs = null)
    {

        $updates = collect($this->custom_operation_columns)->mapWithKeys(function ($operation_column) use ($model) {
            $custom_column = $operation_column->custom_column;
            if (is_nullorempty($custom_column)) {
                return [];
            }

            $column_name = $custom_column->column_name;
            // if update as system value, set system
            if (Enums\ColumnType::isOperationEnableSystem($custom_column->column_type) && isMatchString($operation_column->operation_update_type, Enums\OperationUpdateType::SYSTEM)) {
                return [$column_name => Enums\OperationValueType::getOperationValue($custom_column, $operation_column['update_value_text'], $model)];
            }

            $update_value_text = $operation_column->update_value_text;
            if (is_nullorempty($update_value_text)) {
                $update_value_text = null;
            }
            return [$column_name => $update_value_text];
        });

        $input_updates = [];
        foreach ($this->custom_operation_input_columns as $operation_column) {
            $custom_column = $operation_column->custom_column;
            $column_name = $custom_column->column_name;
            // get input value
            $val = array_get($inputs, $column_name);
            if (isset($val)) {
                $input_updates[$column_name] = $val;
            }
        }

        return $updates->merge($input_updates)->toArray();
    }
}
