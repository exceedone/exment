<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use ExmentAdminCore\Admin\Form;
use Exceedone\Exment\Enums\CurrencySymbol;

class Currency extends Decimal
{
    // @phpstan-ignore-next-line
    protected function _text($v)
    {
        list($symbol, $value) = $this->getSymbolAndValue($v);
        if (!isset($symbol)) {
            return $value;
        }

        return getCurrencySymbolLabel($symbol, false, $value);
    }

    // @phpstan-ignore-next-line
    protected function _html($v)
    {
        list($symbol, $value) = $this->getSymbolAndValue($v);
        if (!isset($symbol)) {
            return $value;
        }

        return getCurrencySymbolLabel($symbol, true, $value);
    }

    // @phpstan-ignore-next-line
    protected function getSymbolAndValue($v)
    {
        if (is_null($v)) {
            return [null, null];
        }

        if (boolval(array_get($this->custom_column, 'options.number_format'))
        && is_numeric($v)
        && !boolval(array_get($this->options, 'disable_number_format'))) {
            $digit = $this->decimalDigit();
            if ($digit !== null) {
                // @phpstan-ignore-next-line
                $value = number_format($v, $digit);
            //$value = preg_replace("/\.?0+$/",'', $value);
            } else {
                // @phpstan-ignore-next-line
                $value = number_format($v);
            }
        } else {
            // the number without the exponent PHP writes a small or a large float in ("5.0E-5")
            $value = \Exceedone\Exment\Services\DecimalText::plain($v);
            $digit = $this->decimalDigit();
            if ($digit !== null) {
                if ($digit > 0) {
                    $value = sprintf('%.' . $digit . 'f', $v);
                }
            }
        }

        if (boolval(array_get($this->options, 'disable_currency_symbol'))) {
            return [null, $value];
        }
        // get symbol
        $symbol = array_get($this->custom_column, 'options.currency_symbol');
        return [$symbol, $value];
    }

    // @phpstan-ignore-next-line
    protected function setAdminOptions(&$field)
    {
        parent::setAdminOptions($field);

        $options = $this->custom_column->options;

        // get symbol
        $symbol = CurrencySymbol::getEnum(array_get($options, 'currency_symbol'));
        if (isset($symbol)) {
            $field->prepend(array_get($symbol->getOption(), 'html'));
        }
        $field->attribute(['style' => 'max-width: 200px']);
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

        $form->select('currency_symbol', exmtrans("custom_column.options.currency_symbol"))
            ->help(exmtrans("custom_column.help.currency_symbol"))
            ->required()
            ->options(function ($option) {
                // create options
                $options = [];
                $currencies = CurrencySymbol::values();
                foreach ($currencies as $currency) {
                    // make text
                    $options[$currency->getValue()] = getCurrencySymbolLabel($currency, true, '123,456.00');
                }
                return $options;
            });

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
