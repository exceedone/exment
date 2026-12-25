<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Plugin;

/**
 * The plugins that may read or write the JSON `value` of a table straight (not through the model), and whether they
 * said they work on a table that keeps no JSON copy of its single-valued columns (physical-only storage).
 *
 * A plugin declares it in its config.json: "storage_physical_only_ready": true (kept in its options by the installer).
 * Missing, or anything else than true: not ready. A plugin uses a table when the table is one of its target_tables, when
 * the plugin created it (PluginTableStorage::CREATOR_OPTION), or when it is in a template of the plugin (PluginTableNames:
 * the tables of a site from 7.3 have no record of their plugin). The copy of such a table is not taken out
 * (StorageTransitions::startCleanup, exment:storage-clean) while an active plugin that uses it is not ready: a plugin
 * that reads `value->` would see the single-valued columns empty, one that writes them there would have its saves
 * refused.
 *
 * Where a plugin that is not ready only names the table in its code, or nothing can be said about its tables (maybeNotReady()),
 * exment:storage-clean stops too, and goes on with --force.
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
            if (!static::isReady((array)($plugin->options ?? [])) && static::usesTable($plugin, $table)) {
                $names[] = strval($plugin->plugin_name);
            }
        }
        sort($names);
        return $names;
    }

    /**
     * The active plugins that have not declared a key of their config.json, are not known to use the table (usesTable()), and
     * may use it: the ones that name it, with the place (a file, "options"), and the ones of whose tables nothing can be said
     * (with the files that were not read).
     * Of these none, when the plugin that created the table is recorded: it is the table of that one.
     *
     * @param \Closure(array<string, mixed>): bool|null $declared by the options of a plugin (null: READY_KEY)
     * @param \Illuminate\Support\Collection<int, Plugin>|null $plugins the plugins of the site (one query for a list of tables)
     * @return array{named: array<string, string>, unknown: array<int, string>}
     */
    public static function maybeNotReady(CustomTable $table, ?\Closure $declared = null, ?\Illuminate\Support\Collection $plugins = null): array
    {
        $declared ??= fn (array $options): bool => static::isReady($options);
        $found = ['named' => [], 'unknown' => []];
        $recorded = !is_nullorempty($table->getOption(PluginTableStorage::CREATOR_OPTION));
        foreach ($plugins ?? PluginTableStorage::plugins() as $plugin) {
            if (!boolval($plugin->active_flg) || $declared((array)($plugin->options ?? [])) || static::usesTable($plugin, $table)) {
                continue;
            }
            $place = PluginTableNames::place($plugin, $table);
            if ($place !== null) {
                $found['named'][strval($plugin->plugin_name)] = $place;
            } elseif (!$recorded && PluginTableNames::unknown($plugin)) {
                $unread = PluginTableNames::unread($plugin);
                $found['unknown'][] = strval($plugin->plugin_name) . ($unread === null ? '' : " ($unread)");
            }
        }
        ksort($found['named']);
        sort($found['unknown']);
        return $found;
    }

    /**
     * The plugins that are switched off (nothing of them runs now) and have not declared READY_KEY: the ones that use the table
     * or name it, and the ones with a file that was not read, when the plugin that created the table is not recorded.
     *
     * @return array{named: array<int, string>, unknown: array<int, string>}
     */
    public static function switchedOff(CustomTable $table): array
    {
        $found = ['named' => [], 'unknown' => []];
        $recorded = !is_nullorempty($table->getOption(PluginTableStorage::CREATOR_OPTION));
        foreach (PluginTableStorage::plugins() as $plugin) {
            if (boolval($plugin->active_flg) || static::isReady((array)($plugin->options ?? []))) {
                continue;
            }
            if (static::usesTable($plugin, $table) || PluginTableNames::place($plugin, $table) !== null) {
                $found['named'][] = strval($plugin->plugin_name);
            } elseif (!$recorded && PluginTableNames::hasUnread($plugin)) {
                $found['unknown'][] = strval($plugin->plugin_name) . ' (' . PluginTableNames::unread($plugin) . ')';
            }
        }
        sort($found['named']);
        sort($found['unknown']);
        return $found;
    }

    /** Whether the table is one of the target tables of the plugin, the plugin created it, or a template of the plugin has it. */
    public static function usesTable(Plugin $plugin, CustomTable $table): bool
    {
        $targets = ((array)($plugin->options ?? []))['target_tables'] ?? [];
        $targets = is_array($targets) ? $targets : stringToArray($targets);
        $creator = strval($table->getOption(PluginTableStorage::CREATOR_OPTION) ?? '');
        return in_array((string)$table->table_name, array_map('strval', $targets), true)
            || ($creator !== '' ? strcasecmp($creator, strval($plugin->uuid)) === 0 : PluginTableNames::template($plugin, $table) !== null);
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
