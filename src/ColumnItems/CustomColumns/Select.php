<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\Validator\SelectRule;
use Exceedone\Exment\Enums\DatabaseDataType;
use Exceedone\Exment\Enums\FilterOption;
use ExmentAdminCore\Admin\Form;
use Exceedone\Exment\Form\Field\RadioButton;
use ExmentAdminCore\Admin\Form\Field;

class Select extends CustomItem
{
    use ImportValueTrait;
    use SelectTrait;

    protected function _value($v)
    {
        return $this->getResultForSelect($v, false);
    }

    // @phpstan-ignore-next-line
    protected function _text($v)
    {
        return $this->getResultForSelect($v, true);
    }

    // @phpstan-ignore-next-line
    protected function getResultForSelect($v, $label)
    {
        $select_options = $this->custom_column->createSelectOptions();
        // if $value is array
        $multiple = true;
        $v = $this->decodeSelectList($v, $select_options);
        if (!is_array($v)) {
            $val = [$v];
            $multiple = false;
        } else {
            $val = $v;
        }
        // switch column_type and get return value
        $returns = $this->getReturnsValue($select_options, $val, $label);

        if ($multiple) {
            return $label ? implode(exmtrans('common.separate_word'), $returns) : $returns;
        } else {
            return $returns[0];
        }
    }

    /**
     * A value kept as a JSON list ("[\"a\",\"b\"]") is read as that list.
     * Any other string stays as it is, even with "[" and "]" in it (#2992):
     * a choice such as "AAA[BBB]CCC" or "[東京]★Web" is not a JSON list.
     *
     * @param mixed $v
     * @param mixed $select_options the choices (an array, checked here)
     * @return mixed
     */
    protected function decodeSelectList($v, $select_options)
    {
        if (!is_string($v) || strpos($v, '[') === false || strpos($v, ']') === false) {
            return $v;
        }
        // one of the choices itself
        if (is_array($select_options) && array_key_exists($v, $select_options)) {
            return $v;
        }
        $decoded = json_decode_ex($v, true);
        if (is_array($decoded) && !empty($decoded) && is_vector($decoded)) {
            return $decoded;
        }
        return $v;
    }

    // @phpstan-ignore-next-line
    protected function getReturnsValue($select_options, $val, $label)
    {
        return $val;
    }

    // @phpstan-ignore-next-line
    protected function getAdminFieldClass()
    {
        if ($this->isMultipleEnabled()) {
            if (boolval($this->custom_column->getOption('check_radio_enabled', false))) {
                return Field\Checkbox::class;
            } else {
                return Field\MultipleSelect::class;
            }
        } else {
            if (boolval($this->custom_column->getOption('check_radio_enabled', false))) {
                return RadioButton::class;
            } else {
                return Field\Select::class;
            }
        }
    }

    /**
     * Get grid filter option. Use grid filter, Ex. LIKE search.
     *
     * @return string|null
     */
    protected function getGridFilterOption(): ?string
    {
        return (string)FilterOption::SELECT_EXISTS;
    }

    /**
     * get cast Options
     */
    // @phpstan-ignore-next-line
    protected function getCastOptions()
    {
        $type = $this->isMultipleEnabled() ? DatabaseDataType::TYPE_STRING_MULTIPLE : DatabaseDataType::TYPE_STRING;
        return [$type, false, []];
    }

    // @phpstan-ignore-next-line
    protected function setAdminOptions(&$field)
    {
        $options = $this->custom_column->createSelectOptions();

        if (boolval(array_get($this->options, 'as_modal'))) {
            $field->asModal();
        }

        if ($this->isFreeInput()) {
            $field->freeInput(true);

            if (isset($this->value)) {
                $array = $this->value;
                if (!is_array($array)) {
                    $array = [$array];
                }
                foreach ($array as $value) {
                    // as text: with the choice "01" the value "1" is another one, and stays what it is
                    if (!in_array(strval($value), array_map('strval', $options), true)) {
                        $options[$value] = $value;
                    }
                }
            }
        }

        $field->options($options);

        if ($field instanceof RadioButton && !$this->required()) {
            $field->addEmpty(true);
        }
    }

    // @phpstan-ignore-next-line
    protected function setValidates(&$validates)
    {
        if (!$this->isFreeInput()) {
            $select_options = $this->custom_column->createSelectOptions();
            $validates[] = new SelectRule(array_keys($select_options));
        }
    }

    // @phpstan-ignore-next-line
    protected function getRemoveValidates()
    {
        return [\ExmentAdminCore\Admin\Validator\HasOptionRule::class];
    }

    // @phpstan-ignore-next-line
    protected function setAdminFilterOptions(&$filter)
    {
        $options = $this->custom_column->createSelectOptions();
        $filter->multipleSelect($options);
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


    public function isMultipleEnabled()
    {
        return $this->isMultipleEnabledTrait();
    }

    // @phpstan-ignore-next-line
    public function isFreeInput()
    {
        if (boolval($this->custom_column->getOption('check_radio_enabled', false))) {
            return false;
        }
        if (boolval(array_get($this->options, 'changefield', false))) {
            return false;
        }

        return boolval($this->custom_column->getOption('free_input', false));
    }
    // @phpstan-ignore-next-line
    protected function getFilterFieldClass()
    {
        if ($this->isMultipleEnabled()) {
            return Field\MultipleSelect::class;
        } else {
            return Field\Select::class;
        }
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
        $form->textarea('select_item', exmtrans("custom_column.options.select_item"))
            ->required()
            ->help(exmtrans("custom_column.help.select_item"));

        $form->switchbool('multiple_enabled', exmtrans("custom_column.options.multiple_enabled"))
            ->attribute(['data-filtertrigger' =>true])
            ->help(exmtrans("custom_column.help.multiple_enabled") . $this->multipleToSingleHelp());

        $form->switchbool('check_radio_enabled', exmtrans("custom_column.options.check_radio_enabled"))
            ->attribute(['data-filtertrigger' =>true])
            ->help(exmtrans("custom_column.help.check_radio_enabled"));

        $form->switchbool('free_input', exmtrans("custom_column.options.free_input"))
            ->attribute(['data-filter' => json_encode(['parent' => 1, 'key' => 'options_check_radio_enabled', 'value' => '0'])])
            ->help(exmtrans("custom_column.help.free_input"));
    }

    /**
     * Convert filter value.
     * Ex. If value is decimal and Column Type is decimal, return floatval.
     *
     * The values are not escaped here for the stored list of a multiple column: the filter
     * that searches that list (ExistsBase) escapes them once, as json_list_item() — escaping
     * twice would escape the backslashes of the first time.
     *
     * @param mixed $value
     * @return mixed
     */
    public function convertFilterValue($value)
    {
        if (is_json($value)) {
            $value = json_decode_ex($value, true);
        }
        return $value;
    }
}
