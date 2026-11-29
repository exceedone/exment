<?php

namespace Exceedone\Exment\Validator;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Services\Lookup\InvoiceCheck;
use Exceedone\Exment\Services\Lookup\Lookup;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\Rule;

/**
 * An invoice registration number in a text column with the option "check the invoice number"
 * (InvoiceCheck): "T" and 13 digits with a right check digit, registered now, and (when a name
 * column is chosen) as the name of the record. As the option says, a problem is a warning shown
 * after the save, or an error that stops it. When the Web-API cannot be asked, it is never an
 * error: a warning says the number was not checked.
 *
 * In a batch save (an import, a save of many records by the API, a batch of a plugin:
 * InvoiceCheck::inBatch() when the rule is made), the Web-API is asked only for a record whose
 * number changes; the others are checked offline (the form and the check digit). A save on the
 * screen always asks it (its answers are kept in the cache).
 */
class InvoiceNumberRule implements Rule, DataAwareRule
{
    /** @var array<mixed> */
    protected array $data = [];

    protected string $message = '';

    protected bool $batch;

    /**
     * @param mixed $original the number the record has now (null: a new record, or none)
     */
    public function __construct(protected CustomColumn $column, protected mixed $original = null, ?bool $batch = null)
    {
        $this->batch = $batch ?? InvoiceCheck::inBatch();
    }

    /**
     * Whether the Web-API is asked for the value: not in a batch save, or the number changed.
     */
    public function online(mixed $value): bool
    {
        if (!$this->batch) {
            return true;
        }
        if (is_nullorempty($this->original) || !is_scalar($this->original)) {
            return false;
        }
        $before = Lookup::normalizeInvoiceNumber(strval($this->original)) ?? strval($this->original);
        $after = Lookup::normalizeInvoiceNumber(strval($value)) ?? strval($value);
        return $before !== $after;
    }

    /**
     * @param array<mixed> $data
     * @return $this
     */
    public function setData(array $data)
    {
        $this->data = $data;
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
        $problem = InvoiceCheck::check(strval($value), $name, null, $this->online($value));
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
