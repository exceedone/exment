<?php

namespace Exceedone\Exment\Services\Plugin;

/**
 * The base of a plugin of the type "column" (ISS02874): it adds column types. Its class (Plugin.php,
 * or PluginColumn.php in a plugin of several types) gives them in columnTypes():
 *
 *   class Plugin extends PluginColumnBase
 *   {
 *       public function columnTypes(): array
 *       {
 *           return [
 *               'postal_code' => [
 *                   'class' => PostalCodeItem::class,   // a subclass of CustomItem in the plugin
 *                   'label' => ['ja' => '郵便番号', 'en' => 'Postal code'],
 *                   'icon' => 'fa-envelope',
 *               ],
 *           ];
 *       }
 *   }
 *
 * Exment registers them when it first needs the column types (CustomColumnTypes::boot()), with the
 * rules of CustomColumnTypes::register(). While the plugin is not active, or once it is removed, its
 * types are not offered and columns of them keep their values.
 */
abstract class PluginColumnBase
{
    use PluginBase;

    /**
     * @param \Exceedone\Exment\Model\Plugin $plugin
     */
    public function __construct($plugin)
    {
        $this->plugin = $plugin;
    }

    /**
     * The column types of the plugin: key => [class, label, icon].
     *
     * @return array<string, array<string, mixed>>
     */
    abstract public function columnTypes(): array;
}
