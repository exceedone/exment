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
 *
 * A system table (users, organizations, mail templates, ...; ConversionEligibility::isSystemTable) is different: any
 * plugin may read it (the users of a login, the organizations of a tree), whatever its target_tables say. So for a
 * system table every ACTIVE plugin counts: notReady() lists every active plugin without READY_KEY, and
 * notColumnReady() (the conversion of a system table, SystemTableConversion) every active plugin that has declared
 * neither "storage_column_ready" nor READY_KEY. The tables of the site (user tables) are unchanged.
 */
final class PhysicalOnlyPlugins
{
    /** The key of the config.json of a plugin (kept in its options). */
    public const READY_KEY = 'storage_physical_only_ready';

    /**
     * The names of the active plugins that use the table and have not declared READY_KEY.
     *
     * @return array<int, string>
     * @phpstan-impure
     */
    public static function notReady(CustomTable $table): array
    {
        if (ConversionEligibility::isSystemTable($table)) {
            return static::activeWithout([self::READY_KEY]);
        }
        $creator = strval($table->getOption(PluginTableStorage::CREATOR_OPTION) ?? '');
        $names = [];
        try {
            $plugins = Plugin::query()->where('active_flg', 1)->get();
        } catch (\Throwable $ex) {
            return [];
        }
        foreach ($plugins as $plugin) {
            $options = (array)($plugin->options ?? []);
            $targets = $options['target_tables'] ?? [];
            $targets = is_array($targets) ? $targets : stringToArray($targets);
            $uses = in_array((string)$table->table_name, array_map('strval', $targets), true)
                || ($creator !== '' && strcasecmp($creator, strval($plugin->uuid)) === 0);
            if ($uses && !static::isReady($options)) {
                $names[] = strval($plugin->plugin_name);
            }
        }
        sort($names);
        return $names;
    }

    /**
     * The names of the active plugins that keep a SYSTEM table from going into its typed columns (the conversion of a
     * system table): every active plugin that has declared neither "storage_column_ready" nor READY_KEY (a plugin
     * ready for a table without the JSON copy is ready for the typed columns too). Another table: empty (the page of
     * the conversion only warns about the plugin that created a table, PluginTableStorage).
     *
     * @return array<int, string>
     * @phpstan-impure
     */
    public static function notColumnReady(CustomTable $table): array
    {
        if (!ConversionEligibility::isSystemTable($table)) {
            return [];
        }
        return static::activeWithout([NewTableStorage::PLUGIN_READY_KEY, self::READY_KEY]);
    }

    /**
     * Why the plugins refuse the step, with their names and what they must declare (the command and the exception say it).
     *
     * @param array<int, string> $names
     */
    public static function refusal(CustomTable $table, array $names, string $key = self::READY_KEY): string
    {
        if (ConversionEligibility::isSystemTable($table)) {
            return "every active plugin can read the system table {$table->table_name}; these have not declared \"{$key}\": true in their config.json"
                . ' (update them, or deactivate them while this runs): ' . implode(', ', $names);
        }
        return "plugins use this table and have not declared \"{$key}\": true in their config.json: " . implode(', ', $names);
    }

    /**
     * The names of the active plugins that declare none of these keys true.
     *
     * @param array<int, string> $keys
     * @return array<int, string>
     */
    private static function activeWithout(array $keys): array
    {
        $names = [];
        try {
            $plugins = Plugin::query()->where('active_flg', 1)->get();
        } catch (\Throwable $ex) {
            return [];
        }
        foreach ($plugins as $plugin) {
            $options = (array)($plugin->options ?? []);
            $ready = false;
            foreach ($keys as $key) {
                $ready = $ready || static::declares($options, $key);
            }
            if (!$ready) {
                $names[] = strval($plugin->plugin_name);
            }
        }
        sort($names);
        return $names;
    }

    /**
     * Whether the options (config.json) of a plugin declare it ready.
     *
     * @param array<string, mixed> $options
     */
    public static function isReady(array $options): bool
    {
        return static::declares($options, self::READY_KEY);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function declares(array $options, string $key): bool
    {
        $ready = $options[$key] ?? false;
        return is_bool($ready) ? $ready : filter_var($ready, FILTER_VALIDATE_BOOLEAN);
    }
}
