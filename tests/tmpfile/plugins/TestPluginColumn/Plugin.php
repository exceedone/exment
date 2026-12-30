<?php

namespace App\Plugins\TestPluginColumn;

use Exceedone\Exment\Services\Plugin\PluginColumnBase;

/**
 * A column type of a plugin (the tests of PluginColumnTypes): a color as #rrggbb; the list and the
 * page of a record show it with a swatch.
 */
class Plugin extends PluginColumnBase
{
    public const ICON = 'fa-paint-brush';

    /**
     * @param array<int|string, mixed> $validates
     * @return void
     */
    protected function setValidates(&$validates)
    {
        parent::setValidates($validates);
        $validates[] = 'regex:/\A#[0-9a-fA-F]{6}\z/';
    }

    /**
     * @return string
     */
    public function html()
    {
        $value = strval($this->value());
        if (preg_match('/\A#[0-9a-fA-F]{6}\z/', $value) !== 1) {
            return esc_html($value);
        }
        return '<span class="test-plugin-color" style="display:inline-block;width:1em;height:1em;background:' . $value . '"></span> ' . esc_html($value);
    }
}
