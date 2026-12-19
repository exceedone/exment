<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use Exceedone\Exment\ColumnItems\CustomItem;
use ExmentAdminCore\Admin\Form;
use Exceedone\Exment\Form\Field;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Validator;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Services\Lookup\Lookup;
use Exceedone\Exment\Services\Lookup\LookupColumnOptions;

class Text extends CustomItem
{
    use TextTrait;

    // @phpstan-ignore-next-line
    public function saving()
    {
        if (is_nullorempty($this->value)) {
            return;
        }
        return strval($this->value);
    }

    // @phpstan-ignore-next-line
    protected function getAdminFieldClass()
    {
        return Field\Text::class;
    }

    // @phpstan-ignore-next-line
    protected function setAdminOptions(&$field)
    {
        // value size
        $field->attribute(['maxlength' => $this->getMaxLength()]);

        // regex
        $regex = $this->getAvailableCharactersInfo();
        if (isset($regex['regex']) && !is_nullorempty($regex['regex'])) {
            $field->attribute(['pattern' => $regex['regex']]);
        }

        // a postal code, a company to search (Services\Lookup): what to fill, for the script
        $lookup = LookupColumnOptions::fieldAttributes($this->custom_column);
        if (count($lookup) > 0) {
            $field->attribute($lookup);
        }
    }

    // @phpstan-ignore-next-line
    protected function setValidates(&$validates)
    {
        // value size
        $validates[] = 'max:'.$this->getMaxLength();

        // value type
        $validates[] = new Validator\StringNumericRule();

        // set regex rule
        $info = $this->getAvailableCharactersInfo();
        foreach ($info['validates'] as $v) {
            $validates[] = $v;
        }

        // an invoice registration number, checked when it is saved (Services\Lookup\InvoiceCheck)
        if (boolval($this->custom_column->getOption(Lookup::OPTION_INVOICE)) && Lookup::invoiceEnabled()) {
            $validates[] = new Validator\InvoiceNumberRule($this->custom_column, $this->savedValue());
        }
    }

    /**
     * The value of the column the record has now in the database (null: a new record).
     */
    protected function savedValue(): mixed
    {
        $custom_value = $this->custom_value;
        // the item is kept by the column: a record of a call before is not this one (id() set it again)
        if (!($custom_value instanceof \Exceedone\Exment\Model\CustomValue) || !$custom_value->exists
            || is_null($this->id) || strval($custom_value->id) !== strval($this->id)) {
            return null;
        }
        $saved = $custom_value->getOriginal('value');
        if (is_string($saved)) {
            $saved = json_decode($saved, true);
        }
        // a table without the JSON copy of the single-valued columns: the saved value is in the typed column
        if (\Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($custom_value->custom_table)) {
            $saved = $custom_value->loadedValue();
        }
        return is_array($saved) ? array_get($saved, $this->custom_column->column_name) : null;
    }

    protected function getAppendHelpText(): ?string
    {
        if ($this->initonly() && isset($this->value)) {
            return null;
        }

        $info = $this->getAvailableCharactersInfo();
        return array_get($info, 'help');
    }


    // @phpstan-ignore-next-line
    protected function getAvailableCharactersInfo()
    {
        // // regex rules
        $validates = [];
        $regex = null;
        $help_regexes = [];
        $options = $this->custom_column->options;

        if (boolval(config('exment.expart_mode', false)) && array_key_value_exists('regex_validate', $options)) {
            $regex_validate = array_get($options, 'regex_validate');
            $validates[] = 'regex:/'.$regex_validate.'/u';
            $regex = $regex_validate;
        } elseif (array_key_value_exists('available_characters', $options)) {
            $difinitions = CustomColumn::getAvailableCharacters();

            $available_characters = stringToArray(array_get($options, 'available_characters') ?? []);
            $regexes = [];
            // add regexes using loop
            foreach ($available_characters as $available_character) {
                // get available_character define
                $define = collect($difinitions)->first(function ($d) use ($available_character) {
                    return array_get($d, 'key') == $available_character;
                });
                if (!isset($define)) {
                    continue;
                }

                $regexes[] = array_get($define, 'regex');
                $help_regexes[] = array_get($define, 'label');
            }
            if (count($regexes) > 0) {
                $validates[] = 'regex:/^['.implode("", $regexes).']*$/u';
                $regex = "^[" . implode("", $regexes) . "]*$";
            }
        }

        return [
            'regex' => $regex,
            'validates' => $validates,
            'help' => count($help_regexes) ? sprintf(exmtrans('common.help.input_available_characters'), implode(exmtrans('common.separate_word'), $help_regexes)) : null,
        ];
    }


    /**
     * Get grid filter option. Use grid filter, Ex. LIKE search.
     *
     * @return string|null
     */
    protected function getGridFilterOption(): ?string
    {
        return (string)FilterOption::LIKE;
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
        // text
        // string length
        $form->number('string_length', exmtrans("custom_column.options.string_length"))
            ->default(256)
            ->max(config('exment.char_length_limit', 63999));

        $form->checkbox('available_characters', exmtrans("custom_column.options.available_characters"))
            ->options(CustomColumn::getAvailableCharacters()->pluck('label', 'key'))
            ->help(exmtrans("custom_column.help.available_characters"))
        ;

        $form->switchbool('suggest_input', exmtrans("custom_column.options.suggest_input"))
            ->help(exmtrans("custom_column.help.suggest_input"));

        if (boolval(config('exment.expart_mode', false))) {
            $manual_url = getManualUrl('column?id=' . \Exment::getManualAnchor('custom_column.options.regex_validate'));
            $form->text('regex_validate', exmtrans("custom_column.options.regex_validate"))
                ->rules('regularExpression')
                ->help(sprintf(exmtrans("custom_column.help.regex_validate"), $manual_url));
        }

        // the postal code, the company, the invoice number (Services\Lookup), while they are used
        LookupColumnOptions::setOptionForm($form, $this->custom_column);
    }
}
