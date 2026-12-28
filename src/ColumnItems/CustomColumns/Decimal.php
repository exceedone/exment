<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use Exceedone\Exment\ColumnItems\CustomItem;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Form\Field;
use Exceedone\Exment\Validator;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\DecimalText;
use Exceedone\Exment\Enums\DatabaseDataType;
use Exceedone\Exment\Grid\Filter as ExmFilter;

class Decimal extends CustomItem
{
    use NumberTrait;

    /**
     * The value as it was given, before prepare() read it as a float: saving() writes its digits (DecimalText).
     *
     * @var mixed
     */
    protected $givenValue;

    public function prepare()
    {
        $this->givenValue = $this->value;
        if (!is_null($this->value)) {
            if (is_list($this->value)) {
                $this->value = collect($this->value)->map(function ($v) {
                    return $this->_format($v);
                });
            } else {
                $this->value = $this->_format($this->value);
            }
        }
        // @phpstan-ignore-next-line
        return $this;
    }

    /**
     * The decimal places of the column, or null when they are not set (no option, null or empty): the digits of a
     * value are then never cut, as the form already does (no step).
     */
    protected function decimalDigit(): ?int
    {
        $digit = array_get($this->custom_column, 'options.decimal_digit');
        return is_nullorempty($digit) ? null : intval($digit);
    }

    // @phpstan-ignore-next-line
    protected function _format($v)
    {
        $v = parseFloat($v);
        $digit = $this->decimalDigit();
        if ($digit !== null) {
            $v = floorDigit($v, $digit);
        }
        return $v;
    }

    /**
     * get html(for display)
     */
    // @phpstan-ignore-next-line
    protected function _html($v)
    {
        // default escapes text
        $text = boolval(array_get($this->options, 'grid_column')) ? get_omitted_string($this->_text($v)) : $this->_text($v);
        // display number as percent
        if (array_has($this->custom_column, 'options.percent_format')) {
            if (boolval(array_get($this->custom_column, 'options.percent_format')) && isset($text)) {
                $text = DecimalText::plain(parseFloat($text) * 100) . '%';
            }
        }
        return esc_html($text);
    }

    // @phpstan-ignore-next-line
    protected function _text($v)
    {
        if (is_null($v)) {
            return null;
        }
        if (boolval(array_get($this->custom_column, 'options.number_format'))
        && is_numeric($v)
        && !boolval(array_get($this->options, 'disable_number_format'))) {
            $digit = $this->decimalDigit();
            if ($digit !== null) {
                // @phpstan-ignore-next-line
                $number = number_format($v, $digit);
                if ($digit > 0 && strpos($number, '.') !== false) {
                    $number = rtrim(rtrim($number, '0'), '.');
                }
                return $number;
            } else {
                // @phpstan-ignore-next-line
                return number_format($v);
            }
        }
        // the number without the exponent PHP writes a small or a large float in ("5.0E-5")
        return DecimalText::plain($this->_value($v));
    }
    // @phpstan-ignore-next-line
    public function saving()
    {
        $rmv = rmcomma($this->value);
        if (!isset($rmv)) {
            return null;
        }
        // plain decimal text, never the exponent form of strval() ("5.0E-5"): the digits as they were given (a form,
        // an import, the API), cut after decimal_digit as prepare() does; a float as PHP writes it, without the exponent
        if (is_scalar($this->givenValue) && is_scalar($rmv)) {
            // the value as it is stored, when this save does not change it: kept with all its digits (in plain text). A
            // value stored with more decimal places than the column has now (an earlier version kept "1.5E-7" of a
            // 5-place column as it was; the places of the column changed) was cut by any later save of the row, also
            // one that changed another column: 0.0000015 became 0.
            $kept = $this->storedValueIfUnchanged();
            if ($kept !== null) {
                return $kept;
            }
            $digit = $this->decimalDigit();
            $plain = DecimalText::plain($this->givenValue, $digit);
            if (!is_string($plain) || !is_numeric($plain)) {
                $plain = DecimalText::plain($rmv);
            }
            if (is_string($plain) && is_numeric($plain)) {
                return $plain;
            }
        }
        return strval($rmv);
    }

    /**
     * As saving() writes it: plain digits, cut after the decimal places of the column.
     *
     * @param mixed $value
     * @param \Exceedone\Exment\Model\CustomValue|null $custom_value
     * @return mixed
     */
    public function savedForm($value, ?\Exceedone\Exment\Model\CustomValue $custom_value = null)
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value)) || $value === '') {
            return $value;
        }
        $all = DecimalText::plain($value);
        // the value the record has already keeps all its digits (storedValueIfUnchanged)
        if ($custom_value !== null && $custom_value->exists) {
            $stored = DecimalText::plain(array_get($custom_value->value, $this->custom_column->column_name));
            if (is_string($stored) && $stored === $all) {
                return $stored;
            }
        }
        if (!is_string($all) || !is_numeric($all)) {
            // the form DecimalCommaRule takes, with a space in it: saved as the number it begins with
            if (preg_match('/^-?[\d\s,\.]*\d[\d\s,\.]*$/', strval($value)) !== 1) {
                return $value;
            }
            $all = DecimalText::plain($this->_format($value));
        }
        $plain = DecimalText::plain($all, $this->decimalDigit());
        return is_string($plain) && is_numeric($plain) ? $plain : $value;
    }

    /**
     * The stored value of this column in plain text with all its digits, when the value given to this save is the same
     * number (the row as it was loaded); null when it is a new row, a changed value or not one number.
     */
    protected function storedValueIfUnchanged(): ?string
    {
        $model = $this->custom_value;
        if (!($model instanceof \Exceedone\Exment\Model\CustomValue) || !$model->exists) {
            return null;
        }
        $stored = array_get($this->storedValueOf($model), $this->custom_column->column_name);
        if (!is_scalar($stored) || is_bool($stored)) {
            return null;
        }
        $stored = DecimalText::plain($stored);
        $given = DecimalText::plain($this->givenValue);
        if (!is_string($stored) || !is_numeric($stored) || $stored !== $given) {
            return null;
        }
        return $stored;
    }

    /**
     * The value of the row as it was loaded (column name => value).
     *
     * @return array<string, mixed>|null
     */
    protected function storedValueOf(\Exceedone\Exment\Model\CustomValue $model): ?array
    {
        $stored = json_decode_ex($model->getRawOriginal('value'), true);
        return is_array($stored) ? $stored : null;
    }

    /**
     * {@inheritdoc}
     */
    protected function urlValueShown($value, \ExmentAdminCore\Admin\Form\Field $field)
    {
        // the input takes numbers only when the digits are set (setAdminOptions())
        if (array_key_value_exists('decimal_digit', $this->custom_column->options)) {
            return $this->urlNumberShown($value);
        }
        return is_array($value) ? null : $value;
    }

    // @phpstan-ignore-next-line
    protected function getAdminFieldClass()
    {
        return Field\Text::class;
    }

    // @phpstan-ignore-next-line
    protected function setAdminOptions(&$field)
    {
        $options = $this->custom_column->options;

        if (!is_null(array_get($options, 'number_min'))) {
            $field->attribute(['min' => array_get($options, 'number_min')]);
        }
        if (!is_null(array_get($options, 'number_max'))) {
            $field->attribute(['max' => array_get($options, 'number_max')]);
        }
        if ($this->decimalDigit() !== null) {
            $field->attribute(['decimal_digit' => array_get($options, 'decimal_digit')]);
        }

        $field->attribute(['style' => 'max-width: 200px']);

        // a value stored by an earlier version in the exponent form ("5.0E-5") is in the box as plain text ("0.00005")
        $field->customFormat(function ($value) {
            return DecimalText::plainIfExponent($value);
        });

        if (array_key_value_exists('decimal_digit', $options)) {
            $digit = intval(array_get($options, 'decimal_digit'));

            // convert $digit digit. if $digit is 2, 0.01
            $step = ($digit <= 0 ? "0" : "0." . str_repeat("0", $digit - 1) . "1");
            $field->attribute(['type' => 'number', 'step' => $step]);
        }
    }

    // @phpstan-ignore-next-line
    protected function getAdminFilterClass()
    {
        return ExmFilter\Between::class;
    }

    /**
     * Set where query for grid filter. If class is "ExmWhere".
     *
     * @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Schema\Builder $query
     * @param mixed $input
     * @return void
     */
    public function getAdminFilterWhereQuery($query, $input)
    {
        $this->getAdminFilterWhereQueryNumber($query, $input);
    }

    // @phpstan-ignore-next-line
    protected function setValidates(&$validates)
    {
        $options = $this->custom_column->options;
        $decimal_digit = intval(array_get($options, 'decimal_digit')?? 2);
        $integer_digit =  Define::MAX_FLOAT_PRECISION - $decimal_digit;
        // @phpstan-ignore-next-line
        $max_size_number = floatval(str_repeat(9, $integer_digit) . '.' . str_repeat(9, $decimal_digit));
        $min_size_number = -1 * $max_size_number;

        $number_min = max(array_get($options, 'number_min')?? $min_size_number, $min_size_number);
        $number_max = min(array_get($options, 'number_max')?? $max_size_number, $max_size_number);

        // value size
        $validates[] = new Validator\NumberMinRule($number_min);
        $validates[] = new Validator\NumberMaxRule($number_max);

        $validates[] = new Validator\DecimalCommaRule();
    }

    // @phpstan-ignore-next-line
    protected function getRemoveValidates()
    {
        return ['integer', 'numeric'];
    }

    /**
     * The column to sort a view by: the numeric index column where the table has it (its index
     * is used: a number, NULL for no value or a text that is not a number), else the CAST.
     *
     * @return string
     */
    public function getSortWrapTableColumn(): string
    {
        return $this->getNumericIndexColumn() ?? parent::getSortWrapTableColumn();
    }

    /**
     * get cast Options
     */
    // @phpstan-ignore-next-line
    protected function getCastOptions()
    {
        $digit = $this->decimalDigit();
        if ($digit !== null) {
            return [DatabaseDataType::TYPE_DECIMAL, true, [
                'length' => 50,
                'decimal_digit' => $digit,
            ]];
        } else {
            return [DatabaseDataType::TYPE_DECIMAL, true, []];
        }
    }


    /**
     * Convert filter value.
     * Ex. If value is decimal and Column Type is decimal, return floatval.
     *
     * @param mixed $value
     * @return mixed
     */
    public function convertFilterValue($value)
    {
        if (is_null($value)) {
            return null;
        }
        return floatval($value);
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
        $this->setCustomColumnOptionFormNumber($form);

        $form->switchbool('percent_format', exmtrans("custom_column.options.percent_format"))
            ->help(exmtrans("custom_column.help.percent_format"));

        $field = $form->number('decimal_digit', exmtrans("custom_column.options.decimal_digit"))
            ->min(0)
            ->max(8);
        // 2 for a new column only: a column saved with no decimal places set keeps none (its values are not cut)
        // (the number field shows 0 when it has no default: an existing column without places shows an empty field)
        if (!$this->custom_column->exists) {
            $field->default(2);
        } else {
            $field->defaultEmpty();
        }
    }
}
