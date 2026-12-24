<?php

namespace Exceedone\Exment\Validator;

use Exceedone\Exment\ColumnItems\CustomColumns\SelectValtext;
use Illuminate\Contracts\Validation\Rule;

/**
 * Select_valtext Rule.
 * numeric or array.
 * *not consider allow multiple.
 */
class SelectValTextRule implements Rule
{
    /** @var mixed */
    protected $keys;

    /**
     * @param mixed $parameters
     */
    public function __construct($parameters)
    {
        $this->keys = $parameters;
    }

    /**
    * Check Validation
    *
    * @param  string  $attribute
    * @param  mixed  $value
    * @return bool
    */
    public function passes($attribute, $value)
    {
        if (is_nullorempty($value) || is_nullorempty($this->keys)) {
            return true;
        }

        // the same way as the save finds the choice
        if (!is_null(SelectValtext::matchOption($value, $this->keys))) {
            return true;
        }

        $value = stringToArray($value);
        $value = array_filter($value);

        foreach ($value as $v) {
            if (is_null(SelectValtext::matchOption($v, $this->keys))) {
                return false;
            }
        }

        return true;
    }

    /**
     * get validation error message
     *
     * @return string
     */
    public function message()
    {
        return trans('validation.in', ['values' => implode(exmtrans('common.separate_word'), $this->keys)]);
    }
}
