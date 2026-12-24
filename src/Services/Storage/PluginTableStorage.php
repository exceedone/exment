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
 * Tables created before 8.0 have no record: the files of the plugins say which one uses them (PluginTableNames).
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
        $plugins = $plugins ?? static::plugins();
        if (is_nullorempty($uuid)) {
            foreach ($plugins as $plugin) {
                if (boolval($plugin->active_flg) && !static::declaresColumns((array)($plugin->options ?? [])) && ($place = PluginTableNames::place($plugin, $table)) !== null) {
                    return strval(exmtrans('storage_conversion.plugin_names_table', ['plugin' => strval($plugin->plugin_view_name ?: $plugin->plugin_name), 'place' => $place]));
                }
            }
            return null;
        }
        $plugin = $plugins->first(function ($plugin) use ($uuid) {
            return strcasecmp(strval($plugin->uuid), strval($uuid)) === 0;
        });
        if ($plugin instanceof Plugin && static::declaresColumns((array)($plugin->options ?? []))) {
            return null;
        }
        $name = $plugin instanceof Plugin ? strval($plugin->plugin_view_name ?: $plugin->plugin_name) : strval($uuid);
        return strval(exmtrans('storage_conversion.plugin_not_ready', ['plugin' => $name]));
    }

    /**
     * The words for the plugins of whose tables nothing can be said, on the page of one table, or null: none, or the table
     * has the record of its plugin.
     */
    public static function unknownWarning(CustomTable $table): ?string
    {
        $names = PhysicalOnlyPlugins::maybeNotReady($table, fn (array $options): bool => static::declaresColumns($options))['unknown'];
        return count($names) === 0 ? null : strval(exmtrans('storage_conversion.plugins_unknown_tables', ['plugins' => implode(', ', $names)]));
    }

    /** Whether an active plugin that has not declared it is ready for the typed columns uses the table, or may use it. */
    public static function mayBeOfAPluginNotReady(CustomTable $table): bool
    {
        if (static::warning($table) !== null) {
            return true;
        }
        $maybe = PhysicalOnlyPlugins::maybeNotReady($table, fn (array $options): bool => static::declaresColumns($options));
        return count($maybe['named']) > 0 || count($maybe['unknown']) > 0;
    }

    /** @param array<string, mixed> $options the options of a plugin */
    private static function declaresColumns(array $options): bool
    {
        return NewTableStorage::forPluginConfig($options) === NewTableStorage::SITE_DEFAULT;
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
