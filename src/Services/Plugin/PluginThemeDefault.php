<?php

namespace Exceedone\Exment\Services\Plugin;

/**
 * A plugin of the type "theme" (ISS03011): no class of its own is needed. A theme is files:
 * theme.json, views/ (only the views of Services\Site\Theme::ALLOWED_VIEWS) and assets/.
 */
class PluginThemeDefault
{
    use PluginBase;

    // @phpstan-ignore-next-line
    public function __construct($plugin)
    {
        $this->plugin = $plugin;
    }
}
