<?php

namespace Exceedone\Exment\Validator;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Services\Lookup\InvoiceCheck;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\Rule;

/**
 * An invoice registration number in a text column with the option "check the invoice number"
 * (InvoiceCheck): "T" and 13 digits with a right check digit, registered now, and (when a name
 * column is chosen) as the name of the record. As the option says, a problem is a warning shown
 * after the save, or an error that stops it. When the Web-API cannot be asked, it is never an
 * error: a warning says the number was not checked.
 */
class InvoiceNumberRule implements Rule, DataAwareRule
{
    /** @var array<mixed> */
    protected array $data = [];

    protected string $message = '';

    public function __construct(protected CustomColumn $column)
    {
    }

    /**
     * @param array<mixed> $data
     * @return $this
     */
    public function setData($data)
    {
        $this->data = is_array($data) ? $data : [];
        return $this;
    }

    /**
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value)
    {
        if (is_nullorempty($value) || !is_scalar($value)) {
            return true;
        }
        $nameColumn = strval($this->column->getOption('invoice_name_column') ?? '');
        $name = null;
        if ($nameColumn !== '') {
            $name = array_get($this->data, 'value.' . $nameColumn) ?? array_get($this->data, $nameColumn);
            $name = is_scalar($name) ? strval($name) : null;
        }
        $problem = InvoiceCheck::check(strval($value), $name);
        if ($problem === null) {
            return true;
        }
        [$message, $certain] = $problem;
        if ($certain && InvoiceCheck::blocks($this->column)) {
            $this->message = $message;
            return false;
        }
        InvoiceCheck::warn($this->column, $message);
        return true;
    }

    /**
     * @return string
     */
    public function message()
    {
        return $this->message;
    }
}
