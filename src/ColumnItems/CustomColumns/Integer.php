<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use Exceedone\Exment\ColumnItems\CustomItem;
use ExmentAdminCore\Admin\Form;
use Exceedone\Exment\Form\Field;
use Exceedone\Exment\Validator;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Enums\DatabaseDataType;
use Exceedone\Exment\Grid\Filter as ExmFilter;

class Integer extends CustomItem
{
    use NumberTrait;

    // @phpstan-ignore-next-line
    protected function _text($v)
    {
        if (is_null($v)) {
            return null;
        }

        if (boolval(array_get($this->custom_column, 'options.number_format'))
            && is_numeric($v)
            && !boolval(array_get($this->options, 'disable_number_format'))) {
            // @phpstan-ignore-next-line
            return number_format($v);
        }
        return $v;
    }

    // @phpstan-ignore-next-line
    public function saving()
    {
        $rmv = rmcomma($this->value);
        if (!isset($rmv)) {
            return null;
        }
        return strval(intval($rmv));
    }

    /**
     * @param mixed $value
     * @param \Exceedone\Exment\Model\CustomValue|null $custom_value
     * @return mixed
     */
    public function savedForm($value, ?\Exceedone\Exment\Model\CustomValue $custom_value = null)
    {
        // the form IntegerCommaRule takes, up to the digits a number of PHP holds
        if ((!is_string($value) && !is_int($value)) || preg_match('/^-?[\d\s,]*\d[\d\s,]*$/', strval($value)) !== 1 || strlen(strval($value)) > 24) {
            return $value;
        }
        $number = rmcomma(strval($value));
        return strlen(ltrim(trim($number), '-0')) > 18 ? $value : strval(intval($number));
    }

    /**
     * {@inheritdoc}
     */
    protected function urlValueShown($value, \ExmentAdminCore\Admin\Form\Field $field)
    {
        return $this->urlNumberShown($value);
    }

    // @phpstan-ignore-next-line
    protected function getAdminFieldClass()
    {
        return Field\Number::class;
    }

    // @phpstan-ignore-next-line
    protected function setAdminOptions(&$field)
    {
        $options = $this->custom_column->options;

        if (!boolval(array_get($options, 'updown_button'))) {
            $field->disableUpdown();
            $field->defaultEmpty();
        }

        if (!is_null(array_get($options, 'number_min'))) {
            $field->attribute(['min' => array_get($options, 'number_min')]);
        }
        if (!is_null(array_get($options, 'number_max'))) {
            $field->attribute(['max' => array_get($options, 'number_max')]);
        }

        $field->attribute(['type' => 'number']);
        $field->callbackValue(function ($value) {
            return rmcomma($value);
        });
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

        $max_size_number = Define::MAX_SIZE_NUMBER;
        $min_size_number = -1 * $max_size_number;

        $number_min = max(array_get($options, 'number_min')?? $min_size_number, $min_size_number);
        $number_max = min(array_get($options, 'number_max')?? $max_size_number, $max_size_number);

        // value size
        $validates[] = new Validator\NumberMinRule($number_min);
        $validates[] = new Validator\NumberMaxRule($number_max);

        $validates[] = new Validator\IntegerCommaRule();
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
        return[DatabaseDataType::TYPE_INTEGER, true, []];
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
        // SQL Server reads the text of the column as an int to compare it with a number, and stops the whole query at the
        // first value over 2147483647: compared as the text a save writes (saving()) there
        return \Exment::isSqlServer() ? strval(intval($value)) : intval($value);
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

        $form->switchbool('updown_button', exmtrans("custom_column.options.updown_button"))
            ->help(exmtrans("custom_column.help.updown_button"))
        ;
    }
}
