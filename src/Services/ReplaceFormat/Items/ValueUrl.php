<?php

namespace Exceedone\Exment\Services\ReplaceFormat\Items;

/**
 * replace value
 */
class ValueUrl extends ItemBase
{
    /**
     * @var bool whether the value is a tag of a link
     */
    protected $is_tag = false;

    /**
     * Replace value from format. ex. ${value:user_name} to user_name's value
     */
    // @phpstan-ignore-next-line
    public function replace($format, $options = [])
    {
        if (!isset($this->custom_value)) {
            return null;
        }

        //else, getting url
        $tag = array_key_value_exists('link', $this->matchOptions);
        $this->is_tag = $tag;
        $str = $this->custom_value->getUrl(['tag' => $tag, 'modal' => false]) ?? '';
        array_forget($this->matchOptions, 'link');

        return $str;
    }

    // @phpstan-ignore-next-line
    public function getLink($str)
    {
        return $str;
    }

    public function valueHtmlType(): string
    {
        // with "link" the tag is made (and escaped) by getUrl()
        return $this->is_tag ? static::VALUE_HTML : static::VALUE_TEXT;
    }
}
