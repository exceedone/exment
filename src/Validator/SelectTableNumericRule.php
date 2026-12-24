<?php

namespace Exceedone\Exment\Validator;

use Illuminate\Contracts\Validation\Rule;

/**
 * SelectTableRule.
 * numeric or array.
 * *not consider allow multiple.
 */
class SelectTableNumericRule implements Rule
{
    /** @var bool a number, but not a whole one ("1.5"): no record has such an id */
    protected $isFraction = false;

    public function __construct()
    {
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
        $this->isFraction = false;
        if (is_nullorempty($value)) {
            return true;
        }

        // if numeric, return true
        if (!is_list($value) && is_numeric($value)) {
            return $this->isWhole($value);
        }

        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if ($value instanceof \Exceedone\Exment\Model\CustomValue) {
            return true;
        }

        if (is_list($value)) {
            $value = array_filter(toArray($value));
            foreach ($value as $v) {
                if (!is_numeric($v) || !$this->isWhole($v)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * get validation error message
     *
     * @return string
     */
    public function message()
    {
        return trans($this->isFraction ? 'validation.integer' : 'validation.numeric');
    }

    /** @param int|float|string $value a number */
    protected function isWhole($value): bool
    {
        $number = (float)$value;
        $this->isFraction = floor($number) !== $number;
        return !$this->isFraction;
    }
}
