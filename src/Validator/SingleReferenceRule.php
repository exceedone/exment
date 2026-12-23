<?php

namespace Exceedone\Exment\Validator;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Illuminate\Contracts\Validation\Rule;

/**
 * A column that refers to one record (a row of another table, a user, an organization, without "allow multiple select")
 * takes one id. In a typed column a text of several ("1,2") refers to nothing (no list or filter finds the record), so it
 * is refused there; a table that keeps its values in JSON takes it as before. The value the record has already is let
 * through: it is saved again unchanged.
 */
class SingleReferenceRule implements Rule
{
    /** @var CustomColumn */
    protected $custom_column;

    /** @var CustomValue|null */
    protected $custom_value;

    /** @var string */
    protected $value = '';

    public function __construct(CustomColumn $custom_column, ?CustomValue $custom_value = null)
    {
        $this->custom_column = $custom_column;
        $this->custom_value = $custom_value;
    }

    /**
     * @param string $attribute
     * @param mixed $value
     * @return bool
     */
    public function passes($attribute, $value)
    {
        if (!is_string($value) || count(array_filter(explode(',', $value), fn ($id) => trim($id) !== '')) < 2) {
            return true;
        }
        if ($this->custom_value !== null && $this->custom_value->exists) {
            // as saved, not as this save has set it already
            $saved = array_get($this->custom_value->loadedValue(), $this->custom_column->column_name);
            if (is_scalar($saved) && strval($saved) === $value) {
                return true;
            }
        }
        $this->value = $value;
        return false;
    }

    /**
     * @return string
     */
    public function message()
    {
        return strval(exmtrans('validation.single_reference', ['value' => $this->value]));
    }
}
