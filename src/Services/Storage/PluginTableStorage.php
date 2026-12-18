<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Plugin;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The tables a plugin created, and whether that plugin said it is ready for the typed columns.
 *
 * When a template import creates tables for a plugin (the templates in its zip, or a template its code imports: its
 * setup, its upgrade), the uuid of the plugin is kept in the options of each new table (created_by_plugin). The page
 * of the conversion warns about a table whose plugin has not declared "storage_column_ready": true: a plugin that
 * writes the JSON of its tables straight would leave the typed columns wrong. It only warns: the administrator may
 * know the plugin, and the attestation of the conversion (no_raw_or_plugin_value_writers) is asked anyway.
 * Tables created before 8.0 have no record: nothing is said about them.
 */
final class PluginTableStorage
{
    /** The key of the options of a custom table: the uuid of the plugin that created it. */
    public const CREATOR_OPTION = 'created_by_plugin';

    /**
     * The installed plugin whose class called the code that runs now (NewTableStorage::callingPluginNamespace), or null.
     */
    public static function callingPlugin(): ?Plugin
    {
        $namespace = NewTableStorage::callingPluginNamespace();
        if (is_null($namespace)) {
            return null;
        }
        try {
            // fresh: the options are those the installer has just written
            foreach (Plugin::query()->get() as $plugin) {
                if (strcasecmp(pascalize(strval($plugin->plugin_name)), $namespace) === 0) {
                    return $plugin;
                }
            }
        } catch (\Throwable $ex) {
            // the plugins cannot be read
        }
        return null;
    }

    /**
     * Keep the plugin that created these tables (they have just been created by a template import).
     *
     * @param array<int, string> $tableNames
     */
    public static function recordCreator(array $tableNames, ?string $pluginUuid): void
    {
        if (is_nullorempty($pluginUuid) || empty($tableNames)) {
            return;
        }
        foreach (array_unique($tableNames) as $name) {
            $row = DB::table('custom_tables')->where('table_name', $name)->first(['id', 'options']);
            if (!$row) {
                continue;
            }
            $options = json_decode(strval($row->options ?? ''), true);
            $options = is_array($options) ? $options : [];
            $options[self::CREATOR_OPTION] = strval($pluginUuid);
            // straight: no event of the table runs again for one key of its options
            DB::table('custom_tables')->where('id', $row->id)->update(['options' => json_encode($options)]);
        }
        \Exceedone\Exment\Model\System::clearCache();
    }

    /**
     * The warning of the page of the conversion for a table created by a plugin that has not declared it is ready for the
     * typed columns, or null.
     *
     * @param Collection<int, Plugin>|null $plugins the installed plugins (one query for a list of tables)
     */
    public static function warning(CustomTable $table, ?Collection $plugins = null): ?string
    {
        $uuid = $table->getOption(self::CREATOR_OPTION);
        if (is_nullorempty($uuid)) {
            return null;
        }
        $plugins = $plugins ?? static::plugins();
        $plugin = $plugins->first(function ($plugin) use ($uuid) {
            return strcasecmp(strval($plugin->uuid), strval($uuid)) === 0;
        });
        if ($plugin instanceof Plugin && NewTableStorage::forPluginConfig((array)($plugin->options ?? [])) === NewTableStorage::SITE_DEFAULT) {
            return null;
        }
        $name = $plugin instanceof Plugin ? strval($plugin->plugin_view_name ?: $plugin->plugin_name) : strval($uuid);
        return strval(exmtrans('storage_conversion.plugin_not_ready', ['plugin' => $name]));
    }

    /**
     * @return Collection<int, Plugin>
     */
    public static function plugins(): Collection
    {
        try {
            return Plugin::query()->get()->toBase();
        } catch (\Throwable $ex) {
            return collect();
        }
    }
}
