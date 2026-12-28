<?php

namespace Exceedone\Exment\ColumnItems;

use ExmentAdminCore\Admin\Form\Field;
use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Grid\Filter;
use ExmentAdminCore\Admin\Form;
use Exceedone\Exment\Form\Field as ExmentField;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomColumnMulti;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Traits\ColumnOptionQueryTrait;
use Exceedone\Exment\Enums\FormLabelType;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FilterType;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\DatabaseDataType;
use Exceedone\Exment\Enums\TextAlignExType;
use Exceedone\Exment\ColumnItems\CustomColumns\AutoNumber;
use Exceedone\Exment\Validator;

abstract class CustomItem implements ItemInterface
{
    use ItemTrait;
    use SystemColumnItemTrait;
    use SummaryItemTrait;
    use ColumnOptionQueryTrait;

    // @phpstan-ignore-next-line
    protected $custom_column;

    // @phpstan-ignore-next-line
    protected $custom_value;

    /**
     * laravel-admin set required. if false, always not-set required
     */
    // @phpstan-ignore-next-line
    protected $required = true;

    /**
     * Cached cell styling. false until built, then GridCellStyle or null.
     *
     * @var GridCellStyle|null|false
     */
    protected $grid_cell_style = false;

    /**
     * Available fields.
     *
     * @var array
     */
    // @phpstan-ignore-next-line
    public static $availableFields = [];

    /**
     * Sanitized form help, scoped to the current PHP request.
     *
     * @var array<string, string|null>
     */
    protected static $cleanedHelpCache = [];


    // @phpstan-ignore-next-line
    public function __construct($custom_column, $custom_value, $view_column_target = null)
    {
        $this->custom_column = $custom_column;
        $this->custom_table = CustomTable::getEloquent($custom_column);
        $this->setCustomValue($custom_value);
        $this->options = [];

        $params = static::getOptionParams($view_column_target, $this->custom_table);
        // get label. check not match $this->custom_table and pivot table
        if (array_key_value_exists('view_pivot_table_id', $params) && $this->custom_table->id != $params['view_pivot_table_id']) {
            if ($params['view_pivot_column_id'] == SystemColumn::PARENT_ID) {
                $this->label = static::getViewColumnLabel($this->custom_column->column_view_name, $this->custom_table->table_view_name);
            } else {
                $pivot_column = CustomColumn::getEloquent($params['view_pivot_column_id'], $params['view_pivot_table_id']);
                $this->label = static::getViewColumnLabel($this->custom_column->column_view_name, $pivot_column->column_view_name);
            }
        } else {
            $this->label = $this->custom_column->column_view_name;
        }
    }

    /**
     * Register custom field.
     *
     * @param string $abstract
     * @param string $class
     *
     * @return void
     */
    public static function extend($abstract, $class)
    {
        static::$availableFields[$abstract] = $class;
    }

    /**
     * get column name
     */
    // @phpstan-ignore-next-line
    public function name()
    {
        return $this->custom_column->column_name;
    }

    /**
     * For sql column name.
     * Join table: false
     * Wrap: false
     */
    // @phpstan-ignore-next-line
    public function sqlname()
    {
        return $this->custom_column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL);
    }

    /**
     * get index name
     */
    // @phpstan-ignore-next-line
    public function index()
    {
        return $this->custom_column->getIndexColumnName();
    }

    /**
     * Get API column name
     *
     * @return string
     */
    public function apiName()
    {
        return $this->_apiName();
    }

    /**
     * get Text(for display)
     */
    // @phpstan-ignore-next-line
    protected function _text($v)
    {
        // an encrypted column is shown masked (ISS00148)
        if ($this->isEncryptedColumn()) {
            return EncryptedColumns::masked($this->custom_column, $v);
        }
        return $v;
    }

    /**
     * Whether the column is kept encrypted (ISS00148).
     */
    public function isEncryptedColumn(): bool
    {
        return EncryptedColumns::isEncrypted($this->custom_column ?? null);
    }

    /**
     * The masked value, with the button that shows it when the user may (ISS00148).
     */
    protected function encryptedHtml(): string
    {
        $masked = esc_html(EncryptedColumns::masked($this->custom_column, $this->value));
        if ($masked === '') {
            return '';
        }
        $table = $this->custom_column->custom_table_cache;
        if (!isset($this->id) || !isset($table) || !EncryptedColumns::canReveal($table, $this->id)) {
            return '<span class="exm-encrypted">' . $masked . '</span>';
        }
        EncryptedColumns::revealScript();
        $url = admin_urls('data', $table->table_name, $this->id, 'reveal', $this->custom_column->column_name);
        return '<span class="exm-encrypted">' . $masked . '</span> '
            . '<button type="button" class="btn btn-xs btn-outline-secondary exm-encrypted-reveal" data-url="' . esc_html($url) . '"'
            . ' title="' . esc_html(exmtrans('encrypted.reveal')) . '"><i class="fa fa-eye"></i></button>';
    }

    /**
     * get html(for display)
     */
    // @phpstan-ignore-next-line
    protected function _html($v)
    {
        // default escapes text
        $text = boolval(array_get($this->options, 'grid_column')) ? get_omitted_string($this->_text($v)) : $this->_text($v);
        return esc_html($text);
    }

    /**
     * get grid style
     */
    // @phpstan-ignore-next-line
    public function gridStyle()
    {
        $array = [
            'min-width' => $this->custom_column->getOption('min_width', config('exment.grid_min_width', 100)) . 'px',
            'max-width' => $this->custom_column->getOption('max_width', config('exment.grid_max_width', 300)) . 'px',
        ];
        $text_align = $this->custom_column->getOption('text_align');
        if (isset($text_align)) {
            $array['text-align'] = $text_align;
        }

        // Appended last so the cell setting wins over the defaults above -
        // getStyleString keeps insertion order and the browser takes the last
        // declaration of a property.
        $cell_style = $this->getGridCellStyle();
        if (isset($cell_style)) {
            $array = array_merge($array, $cell_style->tdStyle());
        }

        return $this->getStyleString($array);
    }

    /**
     * get html(for display)
     *
     * Overrides the trait to give each value the badge configured on the
     * column. The wrapping is applied value by value, not to the joined
     * string, so every value of a multi-value column gets its own badge.
     *
     * @return mixed
     */
    public function html()
    {
        if ($this->isEncryptedColumn()) {
            return $this->encryptedHtml();
        }
        $cell_style = $this->getGridCellStyle();

        $html = $this->_getMultipleValue(function ($v) use ($cell_style) {
            $inner = $this->_html($v);

            // An empty value must stay empty: _getMultipleValue drops empties
            // after this callback, and an empty badge would survive that.
            if (!isset($cell_style) || is_nullorempty($inner)) {
                return $inner;
            }

            // A stand-in for something the viewer may not see is printed
            // as it is - see isStyledValue().
            if (!$this->isStyledValue($v)) {
                return $inner;
            }

            return $cell_style->wrap($inner, $v, $this->_text($v));
        });

        if (!is_list($html)) {
            return $html;
        }

        // Values drawn as shapes are told apart by the shapes: the separator
        // is kept for the text of the cell, but hidden on the screen (#2159).
        $separator = $this->getSeparateWord();
        if (isset($cell_style) && $cell_style->isBlockStyle() && !is_nullorempty($separator)) {
            $separator = GridCellStyle::separatorHtml($separator);
        }

        return collect($html)->implode($separator);
    }

    /**
     * Every value with its own text, not joined, for a screen that draws
     * each value of a multi-value column by itself (the kanban card, #2159).
     *
     * `value` is the value as value() answers it, `text` what text() prints
     * for it, and `styled` whether the cell style may paint it - see
     * isStyledValue(). Empty texts are left out, as text() leaves them out.
     *
     * @return array<int, array{value: mixed, text: string, styled: bool}>
     */
    public function textParts(): array
    {
        $values = $this->value;
        if ($values instanceof \Illuminate\Support\Collection) {
            $values = $values->all();
        }
        if (!is_array($values)) {
            $values = [$values];
        }

        $parts = [];
        foreach ($values as $v) {
            $text = $this->_text($v);
            if (is_nullorempty($text)) {
                continue;
            }
            $parts[] = [
                'value' => $this->_value($v),
                'text' => strval($text),
                'styled' => $this->isStyledValue($v),
            ];
        }

        return $parts;
    }

    /**
     * Whether the cell style may paint this value.
     *
     * A value is painted by what it is: its per-value color is looked up
     * by the stored value. A column that prints a stand-in instead of the
     * value - because the viewer may not see what it points at - must not
     * have the stand-in painted, or the color would give the value away.
     *
     * @param mixed $v
     * @return bool
     */
    protected function isStyledValue($v): bool
    {
        return true;
    }

    /**
     * Cell styling of this column, or null when it is not styled.
     *
     * Only the grid asks for it. The detail screen and the form show one
     * record at a time, where a badge carries no comparison and would just
     * fight the field layout.
     *
     * @return GridCellStyle|null
     */
    protected function getGridCellStyle()
    {
        if (!boolval(array_get($this->options, 'grid_column'))) {
            return null;
        }

        // The grid reuses one item for every row, so this is built once per
        // column. false is the "not built yet" marker because null is a real
        // answer here - it means "this column is not styled".
        if ($this->grid_cell_style === false) {
            $this->grid_cell_style = GridCellStyle::make($this->custom_column, array_get($this->options, 'grid_preset'));
        }

        return $this->grid_cell_style;
    }

    /**
     * get grid header style
     */
    // @phpstan-ignore-next-line
    public function gridHeaderStyle()
    {
        $array = [];

        $header_align = array_get($this->options, 'header_align')?? TextAlignExType::LEFT;
        if ($header_align == TextAlignExType::INHERIT) {
            $text_align = $this->custom_column->getOption('text_align');
            if (isset($text_align)) {
                $array['text-align'] = $text_align;
            }
        }
        return $array;
    }

    /**
     * sortable for grid
     */
    // @phpstan-ignore-next-line
    public function sortable()
    {
        return $this->indexEnabled() && !$this->isMultipleEnabled();
    }

    /**
     * whether column is enabled index.
     *
     */
    // @phpstan-ignore-next-line
    public function indexEnabled()
    {
        return $this->custom_column->index_enabled;
    }

    // @phpstan-ignore-next-line
    public function setCustomValue($custom_value)
    {
        $this->custom_value = $this->getTargetCustomValue($custom_value);
        $this->value = $this->getTargetValue($custom_value);
        if (isset($custom_value)) {
            // a record: its id straight (array_get walks the model as an array, once per cell of a list)
            $this->id = $custom_value instanceof CustomValue ? $custom_value->id : array_get($custom_value, 'id');
        }

        $this->prepare();

        return $this;
    }

    // @phpstan-ignore-next-line
    public function getCustomColumn()
    {
        return $this->custom_column;
    }

    /**
     * Get relation.
     *
     * @return CustomRelation|null
     */
    public function getRelation()
    {
        return $this->getRelationTrait();
    }


    // @phpstan-ignore-next-line
    protected function getTargetValue($custom_value)
    {
        // if options has "summary" (for summary view)
        if (!empty($this->options['summary'])) {
            $v = array_get($custom_value, $this->sqlAsName());
            if (array_get($this->options, 'group_condition') == 'w') {
                return $this->getWeekdayFormat($v);
            }
            return $v;
        }
        // if options has "summary_child" (for not only summary view, but also default view)
        if (isset($custom_value) && !empty($this->options['summary_child'])) {
            return $custom_value->getSum($this->custom_column);
        }

        // if options has "view_pivot_column", get select_table's custom_value first
        if (isset($custom_value) && !is_nullorempty($this->options['view_pivot_column'] ?? null)) {
            return $this->getViewPivotValue($custom_value, $this->options);
        }

        // a record: its value straight (the same as array_get, without walking the model as an array)
        if ($custom_value instanceof CustomValue) {
            $values = $custom_value->decodedValue();
            return is_array($values) ? ($values[$this->custom_column->column_name] ?? null) : null;
        }
        return array_get($custom_value, 'value.'.$this->custom_column->column_name);
    }

    /**
     * Get help string.
     *
     * @return string|null
     */
    public function getHelp(): ?string
    {
        // if initonly is true and has value, not showing help
        if ($this->initonly()) {
            return null;
        }

        // set help string using result_options ----------------------------------------------------
        $help = null;
        if (array_key_value_exists('help', $this->form_column_options)) {
            $help = array_get($this->form_column_options, 'help');
        } elseif (array_key_value_exists('help', $this->custom_column->options)) {
            $help = array_get($this->custom_column->options, 'help');
        }

        // if initonly is true and now, showing help and cannot edit help
        elseif (!boolval(array_get($this->options, 'public_form')) && boolval(array_get($this->custom_column->options, 'init_only'))) {
            $help .= exmtrans('common.help.init_flg');
        }

        return $help;
    }


    /**
     * Get default value.
     *
     * @return mixed
     */
    public function getDefaultValue()
    {
        // If change field, return null
        if (boolval(array_get($this->options, 'changefield', false))) {
            return null;
        }

        // get request query
        $default = $this->getDefaultValueByQuery();
        if (!is_nullorempty($default)) {
            return $default;
        }

        // If initonly, not set default
        if ($this->initonly()) {
            return null;
        }

        // get each default value definition
        $default = $this->_getDefaultValue();
        if (!is_nullorempty($default)) {
            return $default;
        }

        // default
        list($default_type, $default) = $this->getDefaultSetting();
        $options = $this->custom_column->options;
        if (!is_nullorempty($default)) {
            return $default;
        }
        return null;
    }


    /**
     * Get default type and value
     *
     * @return array offset 0: type, 1: value
     */
    // @phpstan-ignore-next-line
    protected function getDefaultSetting()
    {
        $default_type = array_get($this->form_column_options, 'default_type');
        $default = array_get($this->form_column_options, 'default');
        if (is_nullorempty($default_type) && is_nullorempty($default)) {
            $default_type = array_get($this->custom_column->options, 'default_type');
            $default = array_get($this->custom_column->options, 'default');
        }

        return [$default_type, $default];
    }

    /**
     * Get default value by query string
     *
     * @return mixed
     */
    protected function getDefaultValueByQuery()
    {
        if (!is_nullorempty($this->id)) {
            return null;
        }

        if ($this->isDefferentFormTable()) {
            return null;
        }

        if (!boolval(array_get($this->options, 'enable_default_query'))) {
            return null;
        }

        // get request query
        $default = request()->query("value_" . $this->name());
        if (is_nullorempty($default)) {
            return null;
        }
        // a list (value_x[]=1&value_x[]=2) is for a column with several values only
        if (is_array($default)) {
            if (!$this->isMultipleEnabled()) {
                return null;
            }
            $values = [];
            foreach ($default as $d) {
                if (is_string($d) && !is_nullorempty($d)) {
                    $values = array_merge($values, array_values(toArray($this->getPureValueByQuery($d))));
                }
            }
            return count($values) > 0 ? $values : null;
        }
        return $this->getPureValueByQuery($default);
    }

    /**
     * The value a new form of this column starts with, as the page shows and sends it: the default
     * (getDefaultValue()), but a value of the URL only when the input of the page takes it and the
     * checks of the column accept it. null: the input is empty.
     *
     * @param \Exceedone\Exment\Model\CustomFormColumn $form_column
     * @return mixed
     */
    public function getDefaultValueShown($form_column)
    {
        $value = $this->getDefaultValueByQuery();
        if (is_nullorempty($value)) {
            return $this->getDefaultValue();
        }

        $field = $this->getAdminField($form_column);
        // a text, not an input (e.g. an automatic number or date)
        if ($field instanceof Field\Display) {
            return null;
        }
        $value = $this->urlValueShown($value, $field);
        if (is_nullorempty($value)) {
            return null;
        }

        $validator = $field->getValidator([$field->column() => $value]);
        return $validator && $validator->fails() ? null : $value;
    }

    /**
     * A value of the URL as the input of the page shows it; null when the input stays empty.
     *
     * @param mixed $value
     * @param Field $field the input
     * @return mixed
     */
    protected function urlValueShown($value, Field $field)
    {
        // a choice: only what is in the list of the page
        if ($field instanceof Field\Select || $field instanceof Field\Radio) {
            $keys = array_keys(toArray($field->getOptions($value)));
            $selected = array_map('strval', array_values(array_filter($keys, function ($key) use ($value) {
                // as the views select an option; a text with commas is one value
                return strval($key) !== '' && in_array($key, (array)$value);
            })));
            if ($field instanceof Field\MultipleSelect) {
                return $selected;
            }
            return $selected[0] ?? null;
        }
        return is_array($value) ? null : $value;
    }

    /**
     * A value of the URL in an input of numbers (type="number"): the browser leaves anything else
     * out, also a number with commas.
     *
     * @param mixed $value
     * @return string|null
     */
    protected function urlNumberShown($value): ?string
    {
        $value = is_scalar($value) ? trim(strval($value)) : '';
        return preg_match('/^-?(\d+(\.\d+)?|\.\d+)([eE][-+]?\d+)?$/D', $value) === 1 ? $value : null;
    }

    /**
     * Get pure value by query string
     *
     * @param string $default
     * @return mixed
     */
    protected function getPureValueByQuery($default)
    {
        return $this->getPureValue($default) ?? $default;
    }


    /**
     * Get default value(define each custom column)
     *
     * @return mixed
     */
    protected function _getDefaultValue()
    {
        return null;
    }


    // @phpstan-ignore-next-line
    public function getFilterField($value_type = null)
    {
        if (get_class($this) == AutoNumber::class) {
            $field = $this->getCustomField(Field\Text::class);
            return $field->default('');
        } else {
            switch ($value_type) {
                case FilterType::DAY:
                    $classname = Field\Date::class;
                    break;
                case FilterType::NUMBER:
                    $classname = Field\Number::class;
                    break;
                case FilterType::SELECT:
                    $classname = Field\MultipleSelect::class;
                    break;
                default:
                    $classname = $this->getFilterFieldClass();
                    break;
            }
        }

        // set disable_number_format
        $this->custom_column->setOption('number_format', false);
        $this->options['disable_number_format'] = true;

        $field = $this->getCustomField($classname);

        // For day-count filter (X日前/X日後の日付): default value 0, integer in [0, 99999].
        // - min 0: disallow negative input.
        // - max 99999 / maxlength 5: a larger value overflows the Carbon date math on the server
        //   (Carbon::today()->addDays(-x)) so the filter returns no rows; the spinner honours max
        //   and maxlength caps typed/pasted input. The client also strips non-digit characters.
        // - type text: the box stays a text input as in v6 (laravel-admin); the Number field of
        //   exment-admin-core renders type="number" unless the type is given.
        if ($value_type == FilterType::NUMBER) {
            $field->default(0)->attribute(['type' => 'text', 'min' => 0, 'max' => 99999, 'maxlength' => 5, 'data-day-count' => 1]);
        }

        return $field;
    }


    /**
     * Whether is show filter null check
     *
     * @return bool
     */
    public function isShowFilterNullCheck(): bool
    {
        return true;
    }

    // @phpstan-ignore-next-line
    protected function getFilterFieldClass()
    {
        return $this->getAdminFieldClass();
    }

    // @phpstan-ignore-next-line
    public function getAdminField($form_column = null, $column_name_prefix = null)
    {
        $form_column_options = $form_column->options ?? [];
        $this->form_column_options = array_merge($this->form_column_options, $form_column_options);

        // if hidden setting, add hidden field (array-safe for multi-value columns)
        if ($this->hidden()) {
            $classname = ExmentField\Hidden::class;
        } elseif ($this->initonly()) {
            $classname = ExmentField\InitOnly::class;
        } elseif ($this->viewonly()) {
            $classname = ExmentField\ViewOnly::class;
        } elseif ($this->internal()) {
            $classname = ExmentField\Internal::class;
        } else {
            // get field
            $classname = $this->getAdminFieldClass();
        }

        return $this->getCustomField($classname, $column_name_prefix);
    }

    /**
     * Get the display html of this column for the given stored value,
     * without changing the value this item currently holds.
     *
     * @param mixed $value stored value of this column
     * @return mixed escaped html, or null when there is nothing to show
     */
    public function htmlFromValue($value)
    {
        if (is_nullorempty($value)) {
            return null;
        }

        $original = $this->value;
        $this->value = $value;
        try {
            // same as setCustomValue(), so the value is formatted like on the main form (e.g. decimal digits)
            $this->prepare();
            return $this->html();
        } catch (\Throwable $ex) {
            // never break the form for one cell: report it, the caller falls back to the escaped raw value
            report($ex);
            return null;
        } finally {
            $this->value = $original;
        }
    }

    // @phpstan-ignore-next-line
    protected function getCustomField($classname, $column_name_prefix = null)
    {
        $options = $this->custom_column->options;
        // form column name. join $column_name_prefix and $column_name
        $form_column_name = $column_name_prefix.$this->name();

        $field = new $classname($form_column_name, [array_get($this->form_column_options, 'form_column_view_name') ?? $this->label()]);
        if ($this->isSetAdminOptions()) {
            $this->setAdminOptions($field);
        }

        if (!$this->hidden()) {
            if ($this->initonly()) {
                $field->displayText($this->html())->escape(false)->default($this->value)->prepareDefault();
            } elseif ($this->viewonly() && !isset($this->value)) {
                // The item has no value while the form is built: a create form (no id), a record whose
                // column is empty, or a row of a has-many table - there the row's value only reaches
                // the field when it is rendered.
                if (is_null($this->id)) {
                    // if view only and create (no id), set default value
                    $this->value = $this->getDefaultValue();
                }
                $emptyHtml = $this->html();
                $this->value = null;

                // So resolve the display html from the field's value at render time. Without a value,
                // show what the item shows for none (the default on a create form).
                // Display::render() runs the closure with Closure::call($field, $value), which rebinds
                // $this to the field: keep the item in a variable, and the closure must not be static.
                $item = $this;
                $field->displayText(function ($value) use ($item, $emptyHtml) {
                    return is_nullorempty($value) ? $emptyHtml : $item->htmlFromValue($value);
                })->escape(false);
            } elseif ($this->viewonly()) {
                $field->displayText($this->html())->escape(false);
            }
        }

        ///////// get common options
        if (array_key_value_exists('placeholder', $options)) {
            $field->placeholder(array_get($options, 'placeholder'));
        }

        // default
        if (is_null($this->id) && !is_null($default = $this->getDefaultValue())) {
            $field->default($default);
        }

        // readonly
        if ($this->readonly()) {
            $field->readonly();
        }

        // suggest input
        if (boolval(array_get($options, 'suggest_input'))) {
            $url = admin_urls('webapi/data', $this->custom_table->table_name, 'column', $this->name());
            $field->attribute(['suggest_url' => $url]);
        }

        // set label
        $this->setLabelType($field);

        // set validates
        $field->rules($this->getColumnValidates($field));

        // get help
        $help = $this->getHelp();
        if (isset($help)) {
            if (!array_key_exists($help, static::$cleanedHelpCache)) {
                static::$cleanedHelpCache[$help] = html_clean($help);
            }
            $field->help(static::$cleanedHelpCache[$help]);
        }
        // append help
        $this->appendHelp($field);
        // a field that only shows the value shows all of it
        if (!$this->viewonly() && !$this->initonly()) {
            \Exceedone\Exment\Services\SeveralToOne::showIn($field, $this, $this->custom_column);
        }

        $field->attribute(['data-column_type' => $this->custom_column->column_type]);

        $field->setElementClass("class_" . $this->uniqueName());

        // an encrypted column (ISS00148): the form never holds its value. The box is empty, its
        // placeholder the masked value; left empty it keeps the value (EncryptedColumns::encryptForSave)
        if ($this->isEncryptedColumn()) {
            $field->customFormat(function () {
                return '';
            });
            // a masked value typed in is refused (unless it is the one the record has)
            $field->rules([new \Exceedone\Exment\Validator\EncryptedMaskRule($this->custom_column, $this->id)]);
            if (isset($this->id) && !is_nullorempty($this->value)) {
                $field->placeholder(EncryptedColumns::masked($this->custom_column, $this->value));
                $field->removeRule('required');
                // the browser must not refuse the box left empty either
                $field->removeAttribute('required');
                $field->help(exmtrans('encrypted.form_help'));
            }
        }

        return $field;
    }


    /**
     * get view filter type
     */
    // @phpstan-ignore-next-line
    public function getViewFilterType()
    {
        // get column_type
        $database_column_type = $this->custom_column->column_type;
        switch ($database_column_type) {
            case ColumnType::INTEGER:
            case ColumnType::DECIMAL:
            case ColumnType::CURRENCY:
                return FilterType::NUMBER;
            case ColumnType::SELECT:
            case ColumnType::SELECT_VALTEXT:
            case ColumnType::SELECT_TABLE:
            case SystemTableName::ORGANIZATION:
                return FilterType::SELECT;
            case ColumnType::YESNO:
            case ColumnType::BOOLEAN:
                return FilterType::YESNO;
            case ColumnType::DATE:
            case ColumnType::DATETIME:
                return FilterType::DAY;
            case ColumnType::IMAGE:
            case ColumnType::FILE:
                return FilterType::FILE;
            case SystemTableName::USER:
                return FilterType::USER;
            default:
                return FilterType::DEFAULT;
        }
    }

    /**
     * get sort name
     */
    // @phpstan-ignore-next-line
    public function getSortName()
    {
        return $this->sqlUniqueTableName() .'.'. $this->custom_column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_SORT);
    }

    /**
     * Source column of getCastColumn() when no column name is given.
     * ItemTrait uses index() for an indexed item and sqlname() otherwise; for a custom column
     * both are getQueryKey() (index column with auto-DDL, or value->column).
     *
     * @return string
     */
    protected function getCastSourceColumnName()
    {
        return $this->custom_column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_CAST);
    }

    /**
     * A typed physical column (hybrid storage, table reading physical) whose type already equals the
     * cast needs no CAST: the expression stays sargable. Decided from the resolved storage/type
     * metadata, never from the name alone (see PhysicalQueryRouting::isCastRedundant).
     *
     * @param string $column_name
     * @return bool
     */
    protected function isCastRedundant(string $column_name): bool
    {
        list($type, , $options) = $this->getCastOptions();
        return \Exceedone\Exment\Services\Storage\PhysicalQueryRouting::isCastRedundant($this->custom_column, $column_name, (string)$type, (array)$options);
    }

    /**
     * The column to sort a view by. On a table reading the typed columns, a typed column whose cast only rounds
     * (a decimal with "decimal digits") is sorted by itself, so its index can be used
     * (PhysicalQueryRouting::isSortCastRedundant); otherwise the cast column, as before.
     *
     * @return string
     */
    public function getSortWrapTableColumn(): string
    {
        $sortKey = \Exceedone\Exment\Services\Storage\PhysicalTextSearch::sortKey($this->custom_column);
        if ($sortKey !== null) {
            return \Exment::wrapColumn($this->getTableColumn($sortKey));
        }
        $source = (string)$this->getCastSourceColumnName();
        list($type, , $options) = $this->getCastOptions();
        if ($this->getCastName() !== null
            && \Exceedone\Exment\Services\Storage\PhysicalQueryRouting::isSortCastRedundant($this->custom_column, $source, (string)$type, (array)$options)) {
            return \Exment::wrapColumn($this->getTableColumn($source));
        }
        // the source already resolved: resolving it again would run the index DDL of getQueryKeyFor() twice
        return $this->getCastWrapTableColumn($source === '' ? null : $source);
    }

    /**
     * Table-qualified column for the "empty" / "not empty" view filters
     * (same as getTableColumn() today).
     *
     * @return string
     */
    public function getNullCheckTableColumn(): string
    {
        return $this->getTableColumn($this->custom_column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_NULL_CHECK));
    }

    /**
     * Table-prefixed column for an element-by-element match (whereInArrayString) on a
     * multi-value column: "contains" / "user is in" view filters.
     * Today it is the same string as getTableColumn().
     *
     * @return string
     */
    public function getContainsTableColumn(): string
    {
        return $this->getTableColumn($this->custom_column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_CONTAINS));
    }

    /**
     * get cast name for sort
     */
    // @phpstan-ignore-next-line
    public function getCastName($is_summary = false)
    {
        list($type, $addOption, $options) = $this->getCastOptions();

        if ($is_summary && 
           !(isMatchString($type, DatabaseDataType::TYPE_INTEGER) || isMatchString($type, DatabaseDataType::TYPE_DECIMAL))) {
            return null;
        }

        // if DatabaseDataType::TYPE_STRING, return null
        if (isMatchString($type, DatabaseDataType::TYPE_STRING) ||
            isMatchString($type, DatabaseDataType::TYPE_STRING_MULTIPLE)) {
            return null;
        }

        $grammar = \DB::getQueryGrammar();
        return $grammar->getCastString($type, $addOption, $options);
    }

    /**
     * get cast name for virtual column database
     */
    // @phpstan-ignore-next-line
    public function getVirtualColumnTypeName()
    {
        list($type, $addOption, $options) = $this->getCastOptions();
        $grammar = \DB::getQueryGrammar();
        return $grammar->getColumnTypeString($type);
    }

    /**
     * Set label type to field
     *
     * @param Field $field
     * @return void
     */
    protected function setLabelType(&$field)
    {
        $field_label_type = $this->getLabelType();
        switch ($field_label_type) {
            case FormLabelType::HORIZONTAL:
                return;
            case FormLabelType::VERTICAL:
                $field->disableHorizontal();
                return;
            case FormLabelType::HIDDEN:
                $field->disableHorizontal();
                $field->disableLabel();
                return;
        }
    }

    /**
     * The value a save of $value stores ("01" and "1,000" of an integer column: "1" and "1000"), to compare it with the
     * values that are stored (CustomTable::validatorUniques). A value the rules of the column refuse: as it is.
     *
     * @param mixed $value
     * @param CustomValue|null $custom_value the record that is changed
     * @return mixed
     */
    public function savedForm($value, ?CustomValue $custom_value = null)
    {
        return $value;
    }

    /**
     * get original field value
     *
     * @return mixed
     */
    protected function getOriginalValue()
    {
        $name = $this->custom_column->column_name;
        // a table without the JSON copy of the single-valued columns: from its typed columns (CustomValue::loadedValue)
        if ($this->custom_value instanceof CustomValue && \Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($this->custom_value->custom_table)) {
            return array_get($this->custom_value->loadedValue(), $name);
        }
        return array_get($this->custom_value->getOriginal(), 'value.' . $name);
    }

    // @phpstan-ignore-next-line
    protected function getCastOptions()
    {
        return [DatabaseDataType::TYPE_STRING, false, []];
    }

    /**
     * get value before saving
     */
    // @phpstan-ignore-next-line
    public function saving()
    {
    }

    /**
     * get value after saving
     */
    // @phpstan-ignore-next-line
    public function saved()
    {
    }

    // @phpstan-ignore-next-line
    protected function disableEdit()
    {
        if ($this->initonly()) {
            return true;
        }

        if ($this->readonly()) {
            return true;
        }

        return false;
    }

    /**
     * replace value for import
     *
     * @param mixed $value
     * @param array $options
     * @return array
     *     result : import result is true or false.
     *     message : If error, showing error message
     *     skip :Iif true, skip import this column.
     *     value : Replaced value.
     */
    // @phpstan-ignore-next-line
    public function getImportValue($value, $options = [])
    {
        return [
            'result' => true,
            'value' => $value,
        ];
    }

    // @phpstan-ignore-next-line
    abstract protected function getAdminFieldClass();

    // @phpstan-ignore-next-line
    protected function setAdminOptions(&$field)
    {
    }

    // @phpstan-ignore-next-line
    protected function setAdminFilterOptions(&$filter)
    {
    }

    // @phpstan-ignore-next-line
    protected function setValidates(&$validates)
    {
    }

    protected function getAppendHelpText(): ?string
    {
        return null;
    }

    // @phpstan-ignore-next-line
    protected function appendHelp(Field $field)
    {
        $text = $this->getAppendHelpText();
        if (is_nullorempty($text)) {
            return;
        }

        $field->appendHelp($text);
    }

    // @phpstan-ignore-next-line
    public static function getItem(...$args)
    {
        list($custom_column, $custom_value, $view_column_target) = $args + [null, null, null];
        $column_type = $custom_column->column_type;

        if ($className = static::findItemClass($column_type)) {
            return new $className($custom_column, $custom_value, $view_column_target);
        }

        admin_error('Error', admin_html_message('Field type [' . e($column_type) . '] does not exist.'));

        return null;
    }

    /**
     * Get font awesome class
     *
     * @return string|null
     */
    public function getFontAwesomeClass(): ?string
    {
        return $this->custom_column->getFontAwesomeClass();
    }

    /**
     * Find item class.
     *
     * @param string $column_type
     *
     * @return bool|mixed
     */
    public static function findItemClass($column_type)
    {
        $class = array_get(static::$availableFields, $column_type);
        // a column type of a plugin: its class is read the first time (ISS02874)
        if (!isset($class) && \Exceedone\Exment\Services\Plugin\PluginColumnTypes::exists($column_type)) {
            $class = array_get(static::$availableFields, $column_type);
        }

        if (is_string($class) && class_exists($class)) {
            return $class;
        }

        return false;
    }

    /**
     * Get column validate array.
     * @param Field $field
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getColumnValidates(Field $field)
    {
        $options = array_get($this->custom_column, 'options');
        $validates = [];

        // setting options --------------------------------------------------
        // required
        if ($this->required()) {
            $field->required();
            $validates[] = 'required';
        } else {
            $validates[] = 'nullable';
        }

        ///// unique rule moves to validatorSaving logic

        // init_flg(for validation)
        if ($this->initonly()) {
            $validates[] = new Validator\InitOnlyRule($this->custom_column, $this->custom_value);
        } else {
            // set column's validates
            $this->setValidates($validates);
        }


        // get removing fields.
        $field->removeRules($this->getRemoveValidates());

        return $validates;
    }

    /**
     * Get remove validate array.
     * @return array if want to remove, append removing array.
     */
    // @phpstan-ignore-next-line
    protected function getRemoveValidates()
    {
        return [];
    }


    /**
     * Compare two values.
     */
    // @phpstan-ignore-next-line
    public function compareTwoValues(CustomColumnMulti $compare_column, $this_value, $target_value)
    {
        return true;
    }


    // @phpstan-ignore-next-line
    public function initonly()
    {
        $initOnly = boolval(array_get($this->custom_column->options, 'init_only'));

        return $initOnly && isset($this->value);
    }

    // @phpstan-ignore-next-line
    public function readonly()
    {
        return array_boolval($this->form_column_options, 'read_only') || array_get($this->form_column_options, 'field_showing_type') == 'read_only';
    }

    // @phpstan-ignore-next-line
    public function viewonly()
    {
        return array_boolval($this->form_column_options, 'view_only') || array_get($this->form_column_options, 'field_showing_type') == 'view_only';
    }

    // @phpstan-ignore-next-line
    public function hidden()
    {
        return array_boolval($this->form_column_options, 'hidden') || array_get($this->form_column_options, 'field_showing_type') == 'hidden';
    }

    // @phpstan-ignore-next-line
    public function internal()
    {
        return array_boolval($this->form_column_options, 'internal') || array_get($this->form_column_options, 'field_showing_type') == 'internal';
    }

    /**
     * Hide when showing display
     *
     * @return bool
     */
    public function disableDisplayWhenShow(): bool
    {
        if ($this->internal() || $this->hidden()) {
            return true;
        }

        // If config EXMENT_DISABLE_SHOW_READONLY AND EXMENT_DISABLE_SHOW_VIEWONLY
        if (boolval(config('exment.disable_show_field_readonly', false)) && $this->readonly()) {
            return true;
        }

        if (boolval(config('exment.disable_show_field_viewonly', false)) && $this->viewonly()) {
            return true;
        }

        return false;
    }

    // @phpstan-ignore-next-line
    public function required()
    {
        if ($this->initonly() || $this->viewonly() || $this->internal()) {
            return false;
        }
        if (boolval(array_get($this->options, 'is_operation'))) {
            return false;
        }
        if (!$this->required) {
            return false;
        }

        $options = array_get($this->custom_column, 'options');
        return boolval(array_get($options, 'required')) || boolval(array_get($this->form_column_options, 'required'));
    }

    protected function isSetAdminOptions(): bool
    {
        return !$this->hidden() &&
            !$this->initonly() &&
            !$this->viewonly() &&
            !$this->internal();
    }


    /**
     * Set Custom Column Form(defalut and form). Using laravel-admin form option
     * https://laravel-admin.org/docs/#/en/model-form-fields
     *
     * @param Form $form
     * @return void
     */
    public function setCustomColumnForm(&$form)
    {
        $this->setCustomColumnDefaultValueForm($form);
        $this->setCustomColumnOptionForm($form);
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
    }

    /**
     * Set Custom Column Option Form. Using laravel-admin form option
     * https://laravel-admin.org/docs/#/en/model-form-fields
     *
     * @param Form $form
     * @return void
     */
    public function setCustomColumnDefaultValueForm(&$form, bool $asCustomForm = false)
    {
        $form->text('default', exmtrans("custom_column.options.default"))
            ->help(exmtrans("custom_column.help.default"));
    }
}
