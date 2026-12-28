<?php

namespace Exceedone\Exment\Services\ReplaceFormat\Items;

use Exceedone\Exment\Model\CustomTable;

/**
 * replace value
 */
class Child extends ItemBase
{
    /**
     * Replace value from format. ex. ${value:user_name} to user_name's value
     */
    // @phpstan-ignore-next-line
    public function replace($format, $options = [])
    {
        if (!isset($this->custom_value)) {
            return null;
        }

        // get sum value from children model
        elseif (count($this->length_array) <= 3) {
            return null;
        }
        //else, getting value using cihldren
        else {
            // get children values
            $children = $this->custom_value->getChildrenValues($this->length_array[1]) ?? [];
            // get length
            $index = intval($this->length_array[3]);
            // get value
            if (count($children) <= $index) {
                $str = '';
            } else {
                $str = $children[$index]->getValue($this->length_array[2], true, $this->matchOptions) ?? '';
            }

            return $str;
        }
    }

    public function valueHtmlType(): string
    {
        return count($this->length_array) <= 3 ? static::VALUE_TEXT : static::columnHtmlType(CustomTable::getEloquent($this->length_array[1]), $this->length_array[2]);
    }
}
