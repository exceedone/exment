<?php

namespace Exceedone\Exment\Model;

use ExmentAdminCore\Admin\Facades\Admin;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormLabelType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\ShowGridType;
use Exceedone\Exment\DataItems\Show as ShowItem;
use Exceedone\Exment\DataItems\Form as FormItem;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * @phpstan-consistent-constructor
 * @property mixed $default_flg
 * @property mixed $custom_table_id
 * @property mixed $form_view_name
 * @method static int count($columns = '*')
 * @method static \Illuminate\Database\Query\Builder orderBy($column, $direction = 'asc')
 */
class CustomForm extends ModelBase implements Interfaces\TemplateImporterInterface
{
    use Traits\UseRequestSessionTrait;
    use Traits\ClearCacheTrait;
    use Traits\AutoSUuidTrait;
    use Traits\DefaultFlgTrait;
    use Traits\TemplateTrait;
    use Traits\DatabaseJsonOptionTrait;
    use Traits\NameLocalesTrait;

    /** the names in the other languages (ISS02859): read by the API, written by the form */
    protected $appends = ['name_locales'];

    protected $casts = ['options' => 'json'];

    /**
     * The name in the language of the user, when one is given for it (ISS02859, phase 2):
     * the stored name otherwise, and always on the pages that edit it (NameLocales).
     *
     * @param mixed $value the stored name
     * @return mixed
     */
    public function getFormViewNameAttribute($value)
    {
        $options = $this->getAttributeValue('options');
        return \Exceedone\Exment\Services\NameLocales::pick(is_array($options) ? $options : null, $value);
    }


    // @phpstan-ignore-next-line
    public static $templateItems = [
        'excepts' => ['custom_table', 'form_name', 'name_locales'],
        'langs' => [
            'keys' => ['suuid'],
            'values' => ['form_view_name'],
        ],

        'uniqueKeys' => [
            'suuid'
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
        'children' =>[
            'custom_form_blocks' => CustomFormBlock::class,
            'custom_form_priorities' => CustomFormPriority::class
        ],
    ];

    /**
     * Form item
     *
     * @var FormItem\FormBase|null
     */
    private $_form_item;

    /**
     * Show Item for data detail
     *
     * @var ShowItem\ShowBase|null
     */
    private $_show_item;


    /**
     * @return BelongsTo<CustomTable, $this>
     */
    public function custom_table(): BelongsTo
    {
        return $this->belongsTo(CustomTable::class, 'custom_table_id');
    }


    /**
     * @return HasMany<CustomFormBlock, $this>
     */
    public function custom_form_blocks(): HasMany
    {
        return $this->hasMany(CustomFormBlock::class, 'custom_form_id');
    }


    /**
     * @return HasMany<CustomFormPriority, $this>
     */
    public function custom_form_priorities(): HasMany
    {
        return $this->hasMany(CustomFormPriority::class, 'custom_form_id');
    }


    /**
     * @return HasMany<PublicForm, $this>
     */
    public function public_forms(): HasMany
    {
        return $this->hasMany(PublicForm::class, 'custom_form_id');
    }


    /**
     * @return HasManyThrough<CustomFormColumn, CustomFormBlock, $this>
     */
    public function custom_form_columns(): HasManyThrough
    {
        return $this->hasManyThrough(CustomFormColumn::class, CustomFormBlock::class, 'custom_form_id', 'custom_form_block_id');
    }


    // @phpstan-ignore-next-line
    public function getCustomTableCacheAttribute()
    {
        return CustomTable::getEloquent($this->custom_table_id);
    }


    /**
     * @return \Illuminate\Support\Collection<int, CustomFormBlock>
     */
    public function getCustomFormBlocksCacheAttribute()
    {
        return $this->hasManyCache(CustomFormBlock::class, 'custom_form_id');
    }

    /**
     * Show Item for data detail
     *
     * @return ShowItem\ShowBase
     */
    public function getShowItemAttribute()
    {
        if (isset($this->_show_item)) {
            return $this->_show_item;
        }

        $this->_show_item = ShowItem\DefaultShow::getItem($this->custom_table, $this);

        return $this->_show_item;
    }

    /**
     * Form Item for data detail
     *
     * @return FormItem\FormBase
     */
    public function getFormItemAttribute()
    {
        if (isset($this->_form_item)) {
            return $this->_form_item;
        }

        $this->_form_item = FormItem\DefaultForm::getItem($this->custom_table, $this);

        return $this->_form_item;
    }


    // @phpstan-ignore-next-line
    public function getFormLabelTypeAttribute()
    {
        return $this->getOption('form_label_type', FormLabelType::HORIZONTAL);
    }

    // @phpstan-ignore-next-line
    public function setFormLabelTypeAttribute($form_label_type)
    {
        $this->setOption('form_label_type', $form_label_type);
        return $this;
    }

    /**
     * Whether a new record of this form is refused while a required column the form does not have
     * is empty (ISS00374). Off: saved as before (a form of a part of the columns on purpose).
     */
    // @phpstan-ignore-next-line
    public function getCheckMissingRequiredAttribute()
    {
        return boolval($this->getOption('check_missing_required', false));
    }

    // @phpstan-ignore-next-line
    public function setCheckMissingRequiredAttribute($check_missing_required)
    {
        $this->setOption('check_missing_required', boolval($check_missing_required));
        return $this;
    }

    /**
     * The required columns of the table that the default block of this form does not have. The
     * required rule is checked only on the columns of the form, so a record made with it has these
     * empty unless check_missing_required is on.
     *
     * @return \Illuminate\Support\Collection<int, CustomColumn>
     */
    public function missingRequiredColumns()
    {
        $block = $this->custom_form_blocks()->where('form_block_type', \Exceedone\Exment\Enums\FormBlockType::DEFAULT)->first();
        $placed = isset($block)
            ? $block->custom_form_columns()->where('form_column_type', \Exceedone\Exment\Enums\FormColumnType::COLUMN)->pluck('form_column_target_id')->map(function ($id) {
                return intval($id);
            })->all()
            : [];

        $table = $this->custom_table_cache ?? $this->custom_table;
        $missing = [];
        foreach (isset($table) ? $table->custom_columns : [] as $column) {
            if (boolval($column->getOption('required')) && !in_array(intval($column->id), $placed, true)) {
                $missing[] = $column;
            }
        }
        return collect($missing);
    }

    // @phpstan-ignore-next-line
    public function getShowGridTypeAttribute()
    {
        return $this->getOption('show_grid_type', ShowGridType::GRID);
    }

    // @phpstan-ignore-next-line
    public function setShowGridTypeAttribute($form_label_type)
    {
        $this->setOption('show_grid_type', $form_label_type);
        return $this;
    }

    /**
     * Whether this form shows the column of its own table without letting the user change it.
     */
    public function keepsColumn(CustomColumn $column): bool
    {
        return $this->columnsShown($column, FormBlockType::DEFAULT)->contains(function (CustomFormColumn $formColumn) {
            return $formColumn->keepsValue();
        });
    }

    /**
     * Whether the user changes the column in the child rows (1:n) of this form.
     */
    public function editsColumnOfRows(CustomColumn $column): bool
    {
        $shown = $this->columnsShown($column, FormBlockType::ONE_TO_MANY);
        return $shown->isNotEmpty() && !$shown->contains(function (CustomFormColumn $formColumn) {
            return $formColumn->keepsValue();
        });
    }

    /**
     * @param int|string $blockType
     * @return \Illuminate\Support\Collection<int, CustomFormColumn>
     */
    protected function columnsShown(CustomColumn $column, $blockType)
    {
        $result = collect();
        foreach ($this->custom_form_blocks as $block) {
            if (!isMatchString($block->form_block_type, $blockType) || !$block->available
                || !isMatchString($block->form_block_target_table_id, $column->custom_table_id)) {
                continue;
            }
            foreach ($block->custom_form_columns as $formColumn) {
                if ($formColumn->form_column_type == FormColumnType::COLUMN && isMatchString($formColumn->form_column_target_id, $column->id)) {
                    $result->push($formColumn);
                }
            }
        }
        return $result;
    }

    /**
     * get default form using table
     *
     * @param mixed $tableObj table_name, object or id eic
     * @return CustomForm
     */
    public static function getDefault($tableObj)
    {
        $user = Admin::user();
        $tableObj = CustomTable::getEloquent($tableObj);

        // get default form.
        $form = $tableObj->custom_forms()->where('default_flg', true)->first();

        // if not exists, get first.
        if (!isset($form)) {
            $form = $tableObj->custom_forms()->first();
        }

        // if form doesn't contain for target table, create form.
        if (!isset($form)) {
            $form = new CustomForm();
            $form->custom_table_id = $tableObj->id;
            $form->form_view_name = exmtrans('custom_form.default_form_name');
            $form->saveOrFail();
            $form = $form;

            // re-get form
            $form = static::find($form->id);
        }

        // get form block

        // @phpstan-ignore-next-line
        $form_block = $form->custom_form_blocks()
            ->where('form_block_type', FormBlockType::DEFAULT)
            ->first();
        if (!isset($form_block)) {
            // Create CustomFormBlock as default
            $form_block = new CustomFormBlock();
            $form_block->form_block_type = FormBlockType::DEFAULT;
            $form_block->form_block_target_table_id = $tableObj->id;
            $form_block->available = true;

            // @phpstan-ignore-next-line
            $form->custom_form_blocks()->save($form_block);

            // add columns.
            $form_columns = [];

            // get target block as default.

            // @phpstan-ignore-next-line
            $form_block = $form->custom_form_blocks()
                ->where('form_block_type', FormBlockType::DEFAULT)
                ->first();
            // loop for index_enabled columns, and add form.
            foreach ($tableObj->custom_columns_cache as $index => $custom_column) {
                $form_column = new CustomFormColumn();
                $form_column->custom_form_block_id = $form_block->id;
                $form_column->form_column_type = FormColumnType::COLUMN;
                $form_column->form_column_target_id = array_get($custom_column, 'id');
                $form_column->order = $index + 1;
                $form_column->row_no = 1;
                $form_column->column_no = 1;
                $form_column->width = 2;
                $form_columns[] = $form_column;
            }
            $form_block->custom_form_columns()->saveMany($form_columns);

            // re-get form

            // @phpstan-ignore-next-line
            $form = static::find($form->id);
        }


        // @phpstan-ignore-next-line
        return $form;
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
        foreach ($this->custom_form_blocks as $item) {
            $item->deletingChildren();
        }
        foreach ($this->custom_form_priorities as $item) {
            $item->deletingChildren();
        }
        $this->custom_form_blocks()->delete();
        $this->custom_form_priorities()->delete();
        $this->public_forms()->delete();
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            $model->setDefaultFlgInTable();
        });
        static::updating(function ($model) {
            $model->setDefaultFlgInTable();
        });
        static::saving(function ($model) {
            $model->setDefaultFlgInTable();
        });

        static::deleting(function ($model) {
            $model->deletingChildren();
        });
    }
}
