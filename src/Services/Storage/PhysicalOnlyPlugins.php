<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Plugin;

/**
 * The plugins that may read or write the JSON `value` of a table straight (not through the model), and whether they
 * said they work on a table that keeps no JSON copy of its single-valued columns (physical-only storage).
 *
 * A plugin declares it in its config.json: "storage_physical_only_ready": true (kept in its options by the installer).
 * Missing, or anything else than true: not ready. A plugin uses a table when the table is one of its target_tables, or
 * when the plugin created it (PluginTableStorage::CREATOR_OPTION). The copy of such a table is not taken out
 * (StorageTransitions::startCleanup, exment:storage-clean) while an active plugin that uses it is not ready: a plugin
 * that reads `value->` would see the single-valued columns empty, one that writes them there would have its saves
 * refused.
 */
final class PhysicalOnlyPlugins
{
    /** The key of the config.json of a plugin (kept in its options). */
    public const READY_KEY = 'storage_physical_only_ready';

    /**
     * The names of the active plugins that use the table and have not declared READY_KEY.
     *
     * @return array<int, string>
     */
    public static function notReady(CustomTable $table): array
    {
        $names = [];
        try {
            $plugins = Plugin::query()->where('active_flg', 1)->get();
        } catch (\Throwable $ex) {
            return [];
        }
        foreach ($plugins as $plugin) {
            if (static::usesTable($plugin, $table) && !static::isReady((array)($plugin->options ?? []))) {
                $names[] = strval($plugin->plugin_name);
            }
        }
        sort($names);
        return $names;
    }

    /** Whether the table is one of the target tables of the plugin, or the plugin created it. */
    public static function usesTable(Plugin $plugin, CustomTable $table): bool
    {
        $targets = ((array)($plugin->options ?? []))['target_tables'] ?? [];
        $targets = is_array($targets) ? $targets : stringToArray($targets);
        $creator = strval($table->getOption(PluginTableStorage::CREATOR_OPTION) ?? '');
        return in_array((string)$table->table_name, array_map('strval', $targets), true)
            || ($creator !== '' && strcasecmp($creator, strval($plugin->uuid)) === 0);
    }

    /**
     * Whether the options (config.json) of a plugin declare it ready.
     *
     * @param array<string, mixed> $options
     */
    public static function isReady(array $options): bool
    {
        $ready = $options[self::READY_KEY] ?? false;
        return is_bool($ready) ? $ready : filter_var($ready, FILTER_VALIDATE_BOOLEAN);
    }
}
