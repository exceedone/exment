<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use Exceedone\Exment\Validator;
use ExmentAdminCore\Admin\Form;

class SelectValtext extends Select
{
    use ImportValueTrait;

    // @phpstan-ignore-next-line
    protected function getReturnsValue($select_options, $val, $label)
    {
        // switch column_type and get return value
        $returns = [];
        // loop keyvalue
        foreach ($val as $v) {
            // set whether $label
            if (is_null($v)) {
                $returns[] = null;
            } else {
                $returns[] = $label ? array_get($select_options, $v) : $v;
            }
        }
        return $returns;
    }

    // @phpstan-ignore-next-line
    protected function setValidates(&$validates)
    {
        $select_options = $this->custom_column->createSelectOptions();
        $validates[] = new Validator\SelectValTextRule($select_options);
    }

    // @phpstan-ignore-next-line
    public function saving()
    {
        // a value that is a choice already stays, also when the label of another choice is the same text
        $options = $this->custom_column->createSelectOptions();
        if (!is_scalar($this->value) || self::hasKey($this->value, $options)) {
            return;
        }
        $v = static::matchOption($this->value, $options);
        if (!is_null($v)) {
            return $v;
        }
    }

    /**
     * The choice a value or a label stands for: the value of a choice as text, then a label as text. Last a label that is
     * the same number ("1", with the label "01"), if it is the only one and no other choice has that number as its value.
     *
     * In a search only the labels are looked at: what a user types is what is shown, and a search that finds no choice
     * here looks for the text in the values itself.
     *
     * @param mixed $value
     * @param array<int|string, mixed> $options the labels, by the value of the choice
     * @param bool $inSearch if true, for a search: the labels only, the first one that is the same number
     * @return int|string|null the value of the choice, null: none
     */
    public static function matchOption($value, array $options, bool $inSearch = false)
    {
        if (!is_scalar($value) || is_nullorempty($value)) {
            return null;
        }
        $text = strval($value);
        if (!$inSearch && self::hasKey($text, $options)) {
            return $text;
        }
        foreach ($options as $key => $label) {
            if (strval($label) === $text) {
                return $key;
            }
        }

        if (!is_numeric($text)) {
            return null;
        }
        // the choices with a label of the same number, and those with only a value of it
        $byLabel = [];
        $byValue = [];
        foreach ($options as $key => $label) {
            if (is_numeric($label) && $label == $text) {
                $byLabel[] = $key;
            } elseif (is_numeric($key) && $key == $text) {
                $byValue[] = $key;
            }
        }
        if ($inSearch) {
            return $byLabel[0] ?? null;
        }
        return count($byLabel) === 1 && count($byValue) === 0 ? $byLabel[0] : null;
    }

    /**
     * The values of choices that are the label of another choice too (or the same number as its label).
     *
     * @param array<int|string, mixed> $options the labels, by the value of the choice
     * @return array<int|string, int|string> by such a value, the value of the first choice with that label
     */
    public static function overlaps(array $options): array
    {
        $overlaps = [];
        foreach (array_keys($options) as $value) {
            foreach ($options as $key => $label) {
                // loose, as a save compared them before 8.0.0
                if (strval($value) == strval($label)) {
                    if (strval($key) !== strval($value)) {
                        $overlaps[$value] = $key;
                    }
                    break;
                }
            }
        }
        return $overlaps;
    }

    /**
     * @param int|float|string|bool $value
     * @param array<int|string, mixed> $options
     */
    private static function hasKey($value, array $options): bool
    {
        return array_key_exists(strval($value), $options);
    }

    /**
     * replace value for import
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function getImportValueOption()
    {
        return $this->custom_column->createSelectOptions();
    }

    /**
     * Get pure value. If you want to change the search value, change it with this function.
     *
     * @param string $label
     * @return int|string|null the option key (PHP stores a numeric key as int), null:not matched
     */
    public function getPureValue($label)
    {
        return static::matchOption($label, $this->custom_column->createSelectOptions(), true);
    }

    /**
     * The value given in the address of a new record: the value of a choice, or its label.
     *
     * @param string $default
     * @return mixed
     */
    protected function getPureValueByQuery($default)
    {
        return static::matchOption($default, $this->custom_column->createSelectOptions()) ?? $default;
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
        // define select-item
        $form->textarea('select_item_valtext', exmtrans("custom_column.options.select_item"))
            ->required()
            ->help(exmtrans("custom_column.help.select_item_valtext"))
            ->rules([new Validator\SelectValTextSettingRule()]);

        // enable multiple
        $form->switchbool('multiple_enabled', exmtrans("custom_column.options.multiple_enabled"))
            ->attribute(['data-filtertrigger' =>true])
            ->help(exmtrans("custom_column.help.multiple_enabled") . $this->multipleToSingleHelp());

        $form->switchbool('check_radio_enabled', exmtrans("custom_column.options.check_radio_enabled"))
            ->help(exmtrans("custom_column.help.check_radio_enabled"));
    }
}
