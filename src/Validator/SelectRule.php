<?php

namespace Exceedone\Exment\Validator;

use Illuminate\Contracts\Validation\Rule;
use Illuminate\Support\Collection;

/**
 * Select Rule.
 * numeric or array.
 * *not consider allow multiple.
 */
class SelectRule implements Rule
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

        // a list read back from the record comes as a Collection, which can't be compared with a number
        if ($value instanceof Collection) {
            $value = $value->toArray();
        }

        if (!is_array($value) && in_array($value, $this->keys)) {
            return true;
        }

        $value = stringToArray($value);
        $value = array_filter($value);

        foreach ($value as $v) {
            if (!in_array($v, $this->keys)) {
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
