<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;

/**
 * The conversion of the SYSTEM tables of an existing site (users, organizations, mail templates, ...) into their typed
 * columns: off by default, an explicit action of the administrator.
 *
 *  - config exment.storage_system_tables_convertible (EXMENT_STORAGE_SYSTEM_TABLES_CONVERTIBLE, default false): off, a
 *    system table is never eligible (R6, ConversionEligibility: "system_table");
 *  - on, a system table is eligible only while no active plugin keeps it from it (PhysicalOnlyPlugins::notColumnReady:
 *    any plugin can read the users and the organizations; blocker "plugins_not_ready");
 *  - the steps are those of a user table (provision, dual write, backfill, verify, cutover: physical_read), run by
 *    exment:storage-convert-system only: the page of the conversion still refuses a system table. The JSON copy is
 *    kept; exment:storage-clean takes it out afterwards, as on a user table (refused while an active plugin lacks
 *    "storage_physical_only_ready", PhysicalOnlyPlugins::notReady).
 */
final class SystemTableConversion
{
    public const CONFIG = 'exment.storage_system_tables_convertible';

    /** The setting of the site: the system tables may be converted (by the command). */
    public static function enabled(): bool
    {
        $value = config(self::CONFIG, false);
        if (is_bool($value)) {
            return $value;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }

    /**
     * The blockers of a system table besides those of every table (the setting on): the active plugins not ready.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function blockers(CustomTable $table): array
    {
        $plugins = PhysicalOnlyPlugins::notColumnReady($table);
        if (count($plugins) === 0) {
            return [];
        }
        return [['code' => 'plugins_not_ready', 'plugins' => $plugins,
            'message' => PhysicalOnlyPlugins::refusal($table, $plugins, NewTableStorage::PLUGIN_READY_KEY)]];
    }

    /**
     * The system tables of the site, in the order of their ids.
     *
     * @return array<int, CustomTable>
     */
    public static function tables(): array
    {
        $tables = [];
        foreach (CustomTable::query()->orderBy('id')->get() as $table) {
            /** @var CustomTable $table */
            if (ConversionEligibility::isSystemTable($table)) {
                $tables[] = $table;
            }
        }
        return $tables;
    }
}
