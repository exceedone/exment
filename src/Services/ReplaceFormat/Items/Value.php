<?php

namespace Exceedone\Exment\Services\ReplaceFormat\Items;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;

/**
 * replace value
 */
class Value extends ItemBase
{
    /**
     * @var bool whether the value is the label of the record
     */
    protected $is_label = false;

    /**
     * Replace value from format. ex. ${value:user_name} to user_name's value
     */
    // @phpstan-ignore-next-line
    public function replace($format, $options = [])
    {
        if ($this->key == "value") {
            $target_value = $this->custom_value;
        } else {
            $target_value = getModelName(SystemTableName::BASEINFO)::first();
        }
        if (!isset($target_value)) {
            $str = '';
        }
        // get value from model
        elseif (count($this->length_array) <= 1) {
            $this->is_label = true;
            $str = $target_value->getLabel();
        } else {
            // get comma string from index 1.
            $this->length_array = array_slice($this->length_array, 1);

            $str = $target_value->getValue(implode(',', $this->length_array), true, $this->matchOptions) ?? '';
        }

        return $str;
    }

    public function valueHtmlType(): string
    {
        // replace() took the first key away; none is left for the label
        $table = $this->key == 'value' ? ($this->custom_value->custom_table ?? null) : SystemTableName::BASEINFO;

        return $this->is_label ? static::VALUE_TEXT : static::columnHtmlType(CustomTable::getEloquent($table), implode(',', $this->length_array));
    }
}
