<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

trait ImportValueTrait
{
    /**
     * replace value for import
     *
     * @param $value
     * @param array $setting
     * @return array
     */
    // @phpstan-ignore-next-line
    public function getImportValue($value, $setting = [])
    {
        $isMultiple = is_array($value) || boolval(array_get($this->custom_column, 'options.multiple_enabled'));
        $result = true;
        $options = $this->getImportValueOption();

        ///// not default value check
        // to array
        /** @phpstan-ignore-next-line */
        $value = stringToArray($value);

        // replace value
        $list = [];
        foreach ($value as $v) {
            if (method_exists($this, 'isFreeInput') && $this->isFreeInput()) {
                $k = $v;
            } else {
                $k = $this->matchValue($v, $options);
            }
            if ($k === null) {
                break;
            }
            $list[] = $k;
        }

        if (count($value) == count($list)) {
            $value = $isMultiple ? $list : (count($list) > 0 ? $list[0] : null);
        } else {
            $result = false;
        }

        return [
            'result' => $result,
            'value' =>  $value,
            /** @phpstan-ignore-next-line */
            'message' => !$result ? exmtrans('custom_value.import.message.select_item_not_found', [
                'column_view_name' => $this->label(),
                'value_options' => implode(exmtrans('common.separate_word'), collect($options)->keys()->toArray())
            ]) : null
        ];
    }

    /**
     * Match options with key
     *
     * @param string $v search target string
     * @param array $options target options
     * @return string|null
     */
    // @phpstan-ignore-next-line
    protected function matchValue($v, $options)
    {
        // the values of all choices first: the label of a choice before can be the same text as the value of a later one
        foreach ($options as $key => $option) {
            if (strcmp_ex($v, $key) == 0) {
                return $key;
            }
        }
        foreach ($options as $key => $option) {
            if (strcmp_ex($v, $option) == 0) {
                return $key;
            }
        }

        return null;
    }
}
