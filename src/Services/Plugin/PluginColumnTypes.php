<?php

namespace Exceedone\Exment\Services\Plugin;

use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\Features;

/**
 * Column types added by plugins (ISS02874, GitHub #606): a plugin of the type "column" has a
 * class (Plugin, or PluginColumn when it has more types) that extends PluginColumnBase (a column
 * item, as the column types of Exment are: its field in the form, its text in the list, its
 * value in the search, the import and the export). Its column type is "plugin_<the plugin's
 * name in snake case>", named as the plugin.
 *
 * The classes of the active plugins are read the first time a request needs a column type that
 * Exment does not have (not while Exment starts: the database is not ready then), so the columns
 * made with them always show. New columns of them are made only while the feature "plugin_column_types" is
 * on (off at first): the column page lists them then, and refuses them otherwise.
 */
class PluginColumnTypes
{
    public const FEATURE = 'plugin_column_types';
    public const PREFIX = 'plugin_';
    public const DEFAULT_ICON = 'fa-puzzle-piece';

    /** @var array<string, array{class: string, label: string, icon: string, plugin: ?string}> */
    protected static $types = [];

    /** Whether the plugins were read in this request. */
    protected static bool $registered = false;

    /**
     * Register the column types of the active plugins of the type "column" (once a request).
     */
    public static function register(): void
    {
        if (static::$registered) {
            return;
        }
        static::$registered = true;
        try {
            if (!canConnection() || !hasTable('plugins')) {
                return;
            }
            $enum = PluginType::getEnum(PluginType::COLUMN);
            foreach (Plugin::getByPluginTypes(PluginType::COLUMN) as $plugin) {
                if (!$plugin instanceof Plugin || !boolval($plugin->active_flg)) {
                    continue;
                }
                try {
                    $class = PluginType::getPluginClassName($enum, $plugin);
                    if (!isset($class) || !is_subclass_of($class, PluginColumnBase::class)) {
                        continue;
                    }
                    $icon = defined("$class::ICON") ? strval(constant("$class::ICON")) : static::DEFAULT_ICON;
                    static::add(static::typeOf($plugin), $class, strval($plugin->plugin_view_name ?: $plugin->plugin_name), $icon, strval($plugin->plugin_name));
                } catch (\Throwable $e) {
                    \Log::warning('[Exment] the column type of the plugin ' . $plugin->plugin_name . ': ' . $e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            // no database yet (the installer)
        }
    }

    /**
     * Add a column type (register() for the plugins; also for a package that brings its own).
     */
    public static function add(string $type, string $class, string $label, string $icon = self::DEFAULT_ICON, ?string $plugin = null): void
    {
        static::$types[$type] = ['class' => $class, 'label' => $label, 'icon' => $icon, 'plugin' => $plugin];
        CustomItem::extend($type, $class);
    }

    /** The column type of a plugin. */
    public static function typeOf(Plugin $plugin): string
    {
        return static::PREFIX . snake_case(preg_replace('/\s+/', '', strval($plugin->plugin_name)) ?? '');
    }

    public static function exists(?string $type): bool
    {
        if (!isset($type) || !str_starts_with($type, static::PREFIX)) {
            return false;
        }
        static::register();
        return isset(static::$types[$type]);
    }

    public static function label(?string $type): ?string
    {
        return static::exists($type) ? static::$types[strval($type)]['label'] : null;
    }

    public static function icon(?string $type): ?string
    {
        return static::exists($type) ? static::$types[strval($type)]['icon'] : null;
    }

    /** Whether new columns of the added types may be made (Feature management). */
    public static function enabled(): bool
    {
        return Features::allowed(static::FEATURE);
    }

    /**
     * The added types the column page offers for a new column: none while the feature is off.
     *
     * @return array<int, string>
     */
    public static function selectable(): array
    {
        if (!static::enabled()) {
            return [];
        }
        static::register();
        return array_keys(static::$types);
    }

    /** For the tests: forget the added types. */
    public static function reset(): void
    {
        static::$types = [];
        static::$registered = false;
    }
}
