<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Services\Sales\SalesConversions;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\DashboardBox;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Illuminate\Support\Facades\File;

/**
 * The features that install a set of tables (a "pack"): a row of Feature management whose
 * definition has a "pack", a folder of templates/ (Features::core(): 'pack' => 'sales_pack').
 * Turning the feature on (Feature management, or the checkbox of /initialize) installs the
 * pack: its tables, columns, forms, views, dashboards, menus, notifies and role groups.
 *
 * The install may run any number of times and changes only what is missing:
 *
 * - a table, column, form, view, dashboard, menu, relation or role group the site has
 *   already (by its name, or the suuid of the template) is left as it is, with what the
 *   users changed in it; only what is not there is made
 * - the labels of a table that is there already, and a notify that is there already, are
 *   left as they are too (the importer would set them again)
 * - a role group that is there already gets the permissions of the tables made now (only
 *   those: its other permissions stay as they are)
 * - no data is imported (the data/ of a template is for the template page only)
 *
 * Turning the feature off removes nothing: the tables and their data stay, as on the other
 * rows of Feature management.
 *
 * The packs of the other areas (assets, HR, general affairs, expenses) are rows of the same
 * kind: a definition with its "pack", its label and help in the 7 languages, and the folder.
 */
class FeaturePacks
{
    /**
     * The features that have a pack.
     *
     * @return string[]
     */
    public static function keys(): array
    {
        $keys = [];
        foreach (Features::definitions() as $key => $definition) {
            if (is_string($definition['pack'] ?? null) && static::exists(strval($key))) {
                $keys[] = strval($key);
            }
        }
        return $keys;
    }

    /**
     * Whether the feature has a pack, and its folder is there.
     */
    public static function exists(string $key): bool
    {
        $path = static::path($key);
        return isset($path) && File::exists("$path/config.json");
    }

    /**
     * The folder of the pack of a feature (null: it has none).
     */
    public static function path(string $key): ?string
    {
        $pack = Features::pack($key);
        return isset($pack) ? exment_package_path("templates/$pack") : null;
    }

    /**
     * The pack of a feature in the language of the page (with the names in the other languages).
     *
     * @return array<string, mixed>
     */
    public static function config(string $key): array
    {
        $path = static::path($key);
        if (!isset($path) || !File::exists("$path/config.json")) {
            throw new \RuntimeException("The feature $key has no pack.");
        }
        $json = (new TemplateImporter())->getMergeJson(File::get("$path/config.json"), ['basePath' => $path]);
        if (!is_array($json)) {
            throw new \RuntimeException("The pack of the feature $key cannot be read.");
        }
        return $json;
    }

    /**
     * Turn the feature on (its other settings are kept) and install its pack.
     */
    public static function turnOn(string $key): void
    {
        if (!static::exists($key) || Features::locked($key)) {
            return;
        }
        $setting = Features::setting($key);
        Features::save([$key => ['enabled' => true, 'role_groups' => $setting['role_groups'], 'menu' => $setting['menu']]]);
        System::clearCache();
        static::install($key);
    }

    /**
     * Install the pack of a feature: what the site does not have yet (see the class).
     *
     * It makes tables (DDL), so it runs outside of a transaction: call it after the
     * transaction of the settings is committed.
     *
     * One install of a pack at a time: two at once (the button pressed twice, two tabs, a retry
     * of a slow request) both found no menu and made it, so a site had the parent of the menu
     * twice and its items twice. The second waits for the first, then finds what it made.
     */
    public static function install(string $key): void
    {
        $lock = \Cache::lock(static::LOCK_PREFIX . $key, static::LOCK_SECONDS);
        try {
            $lock->block(static::$lockWaitSeconds, function () use ($key) {
                static::installNow($key);
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            throw new \RuntimeException('another install of the pack "' . $key . '" goes on', 0, $e);
        }
    }

    /** The lock of an install of a pack (one at a time), how long it may last, how long to wait. */
    public const LOCK_PREFIX = 'exment_feature_pack_install_';
    public const LOCK_SECONDS = 900;

    /** @var int how long a second install waits for the first (a test makes it short) */
    public static $lockWaitSeconds = 600;

    protected static function installNow(string $key): void
    {
        $json = static::config($key);
        $tableNames = array_values(array_filter(array_map(function ($table) {
            return is_array($table) ? array_get($table, 'table_name') : null;
        }, (array) array_get($json, 'custom_tables', []))));
        $existingTables = CustomTable::query()->whereIn('table_name', $tableNames)->pluck('table_name')->map('strval')->all();

        foreach ((array) array_get($json, 'custom_tables', []) as $index => $table) {
            // the labels of a table that is there are the site's (the importer would delete and make them again)
            if (is_array($table) && in_array(array_get($table, 'table_name'), $existingTables, true)) {
                unset($json['custom_tables'][$index]['custom_column_multisettings']);
            }
        }

        // a notify that is there is the site's (the importer would write it again)
        $json['notifies'] = array_values(array_filter((array) array_get($json, 'notifies', []), function ($notify) {
            $suuid = is_array($notify) ? array_get($notify, 'suuid') : null;
            return is_array($notify) && (is_nullorempty($suuid) || !Notify::query()->where('suuid', $suuid)->exists());
        }));

        // the role groups that are there: they get the permissions of the tables made now (below)
        $roles = array_merge((array) array_get($json, 'roles', []), (array) array_get($json, 'role_groups', []));
        $existingGroups = RoleGroup::query()->whereIn('role_group_name', array_filter(array_column($roles, 'role_group_name')))
            ->get()->keyBy('role_group_name');

        // the columns that a table there lacks: made by the import, then put in the form (below)
        $missingColumns = static::missingColumns($json);

        // the menus that are there (a menu made now is placed below)
        $menusBefore = Menu::query()->whereIn('menu_name', array_filter(array_column((array) array_get($json, 'admin_menu', []), 'menu_name')))
            ->get(['menu_type', 'menu_name'])->map(function ($menu) {
                return $menu->menu_type . ':' . $menu->menu_name;
            })->all();

        // what this install makes over a pack the site has (an update): kept, to undo it
        $fromVersion = static::installedVersion($key);
        $newNotifies = array_values(array_filter(array_map(fn ($notify) => is_array($notify) ? array_get($notify, 'suuid') : null, $json['notifies'])));

        // true: what is there is left as it is (only what is missing is made)
        // (from the container: a test may give one that fails)
        app(TemplateImporter::class)->import($json, false, true);

        static::placeNewMenus($json, $menusBefore);
        static::refreshDashboardLinks($json);
        static::addColumnsToForms($missingColumns);

        // an install stopped on the way (an error, a timeout) may have left a view or a dashboard
        // of the pack without its parts: they are made again
        static::repairParts($json);

        $newTables = array_values(array_diff($tableNames, $existingTables));
        if (count($newTables) > 0 && $existingGroups->isNotEmpty()) {
            static::addPermissions($roles, $existingGroups, $newTables);
        }

        // all done: the pack is installed (Feature management does not install it again by itself)
        static::markInstalled($key);

        // an update (the site had the pack): what it made, to undo it; an install asked for by a
        // person takes back what an undo declined
        if (count($existingTables) > 0) {
            $menusAfter = Menu::query()->whereIn('menu_name', array_filter(array_column((array) array_get($json, 'admin_menu', []), 'menu_name')))
                ->get(['menu_type', 'menu_name'])->map(fn ($menu) => $menu->menu_type . ':' . $menu->menu_name)->all();
            $columns = [];
            foreach ($missingColumns as $table => $names) {
                foreach ($names as $name) {
                    $columns[] = "$table.$name";
                }
            }
            static::recordUpdate($key, [
                'from' => $fromVersion, 'to' => static::version($key),
                'tables' => $newTables, 'columns' => $columns,
                'menus' => array_values(array_diff($menusAfter, $menusBefore)), 'notifies' => $newNotifies,
            ]);
        }
        static::setDeclined($key, []);
        System::clearCache();
    }

    /** The setting of the updates of the packs (what each made), and of what an undo declined. */
    public const UPDATES = '_pack_updates';
    public const DECLINED = '_pack_declined';

    /** The updates kept for each pack (the last ones). */
    public const UPDATES_KEPT = 5;

    /**
     * Keep what an update of a pack made (only when it made something).
     *
     * @param array{from: ?string, to: ?string, tables: string[], columns: string[], menus: string[], notifies: string[]} $made
     */
    protected static function recordUpdate(string $key, array $made): void
    {
        if (count($made['tables']) + count($made['columns']) + count($made['menus']) + count($made['notifies']) === 0) {
            return;
        }
        $settings = Features::settings();
        $updates = array_get($settings, static::UPDATES);
        $updates = is_array($updates) ? $updates : [];
        $list = is_array($updates[$key] ?? null) ? $updates[$key] : [];
        $list[] = $made + ['at' => now()->toDateTimeString()];
        $updates[$key] = array_slice($list, intval(max(0, count($list) - intval(static::UPDATES_KEPT))));
        $settings[static::UPDATES] = $updates;
        System::features($settings);
        System::clearCache();
    }

    /**
     * The last update of a pack that can be undone, or null.
     *
     * @return array<string, mixed>|null
     *
     * @phpstan-impure
     */
    public static function lastUpdate(string $key): ?array
    {
        $updates = array_get(Features::settings(), static::UPDATES);
        $list = is_array($updates) && is_array($updates[$key] ?? null) ? $updates[$key] : [];
        $last = end($list);
        return is_array($last) ? $last : null;
    }

    /**
     * What an undo declined for a pack ("table" or "table.column"): the update of Exment does not
     * make them again by itself; an update asked for in Feature management does.
     *
     * @return string[]
     *
     * @phpstan-impure
     */
    public static function declined(string $key): array
    {
        $declined = array_get(Features::settings(), static::DECLINED);
        return is_array($declined) && is_array($declined[$key] ?? null) ? array_values(array_map('strval', $declined[$key])) : [];
    }

    /** @param string[] $items */
    protected static function setDeclined(string $key, array $items): void
    {
        $settings = Features::settings();
        $declined = array_get($settings, static::DECLINED);
        $declined = is_array($declined) ? $declined : [];
        if (count($items) === 0) {
            if (!array_key_exists($key, $declined)) {
                return;
            }
            unset($declined[$key]);
        } else {
            $declined[$key] = array_values(array_unique($items));
        }
        $settings[static::DECLINED] = $declined;
        System::features($settings);
        System::clearCache();
    }

    /**
     * Undo the last update of a pack: what it made and that holds no data is removed (a column no
     * row has a value in, a table without rows, its menus and notifies); what holds data stays, so
     * no data is ever lost. The version goes back, and what was removed is declined: the update of
     * Exment does not make it again by itself.
     *
     * @return array{removed: string[], kept: string[]}
     */
    public static function undoLastUpdate(string $key): array
    {
        $out = ['removed' => [], 'kept' => []];
        $last = static::lastUpdate($key);
        if (!isset($last)) {
            return $out;
        }
        $declined = static::declined($key);
        foreach ((array) ($last['columns'] ?? []) as $item) {
            [$tableName, $columnName] = array_pad(explode('.', strval($item), 2), 2, '');
            $table = CustomTable::getEloquent($tableName);
            $column = $table instanceof CustomTable ? CustomColumn::getEloquent($columnName, $table) : null;
            if (!$column instanceof CustomColumn) {
                continue;
            }
            // a value in any row (also in the trash): kept
            if (\DB::table(getDBTableName($table))->whereNotNull('value->' . $columnName)->exists()) {
                $out['kept'][] = strval($item);
                continue;
            }
            $column->delete();
            $out['removed'][] = strval($item);
            $declined[] = strval($item);
        }
        foreach ((array) ($last['tables'] ?? []) as $tableName) {
            $table = CustomTable::getEloquent(strval($tableName));
            if (!$table instanceof CustomTable) {
                continue;
            }
            if (\DB::table(getDBTableName($table))->exists()) {
                $out['kept'][] = strval($tableName);
                continue;
            }
            $table->delete();
            $out['removed'][] = strval($tableName);
            $declined[] = strval($tableName);
        }
        foreach ((array) ($last['menus'] ?? []) as $menu) {
            [$type, $name] = array_pad(explode(':', strval($menu), 2), 2, '');
            Menu::query()->where('menu_type', $type)->where('menu_name', $name)->get()->each(fn ($m) => $m->delete());
        }
        if (count((array) ($last['notifies'] ?? [])) > 0) {
            Notify::query()->whereIn('suuid', (array) $last['notifies'])->get()->each(fn ($n) => $n->delete());
        }

        // the update is undone: off the list; the version back; what was removed declined
        $settings = Features::settings();
        $updates = is_array($settings[static::UPDATES] ?? null) ? $settings[static::UPDATES] : [];
        $list = is_array($updates[$key] ?? null) ? $updates[$key] : [];
        array_pop($list);
        $updates[$key] = $list;
        $settings[static::UPDATES] = $updates;
        $versions = is_array($settings[static::VERSIONS] ?? null) ? $settings[static::VERSIONS] : [];
        if (is_string($last['from'] ?? null) && $last['from'] !== '') {
            $versions[$key] = $last['from'];
        } else {
            unset($versions[$key]);
        }
        $settings[static::VERSIONS] = $versions;
        System::features($settings);
        System::clearCache();
        static::setDeclined($key, $declined);
        return $out;
    }

    /**
     * The columns a newer version of the pack has and a site that installed it before lacks
     * (7.3.1: the date a deal was won, why it was lost, the next action, where it came from, the
     * status of an activity and whom it was with, the tax rate of a quote line): they are made in
     * the tables of the pack the site has, and put in the form of the table.
     *
     * Only what is missing is made: a column the site has under the same name (whatever its type
     * or settings) is left as it is, a table the site does not have is not made (that is the
     * install's), and running it again makes nothing. The views and the dashboard are not changed.
     *
     * @return string[] the columns made ("table.column")
     */
    public static function addMissingColumns(string $key, bool $automatic = false): array
    {
        if (!static::exists($key)) {
            return [];
        }
        $json = static::config($key);
        $missing = static::missingColumns($json, true);
        // by itself (the update of Exment): not what an undo declined
        if ($automatic) {
            $declined = static::declined($key);
            foreach ($missing as $table => $columns) {
                $missing[$table] = array_values(array_filter($columns, fn ($column) => !in_array("$table.$column", $declined, true) && !in_array($table, $declined, true)));
                if (count($missing[$table]) === 0) {
                    unset($missing[$table]);
                }
            }
        }
        if (count($missing) === 0) {
            return [];
        }

        // only the tables there and their missing columns: no table, label, form or view is touched
        $tables = [];
        foreach ((array) array_get($json, 'custom_tables', []) as $table) {
            $name = is_array($table) ? strval(array_get($table, 'table_name')) : '';
            if (!array_key_exists($name, $missing)) {
                continue;
            }
            $table = array_except($table, ['custom_column_multisettings']);
            $table['custom_columns'] = array_values(array_filter((array) array_get($table, 'custom_columns', []), function ($column) use ($missing, $name) {
                return is_array($column) && in_array(strval(array_get($column, 'column_name')), $missing[$name], true);
            }));
            $tables[] = $table;
        }
        app(TemplateImporter::class)->import(['custom_tables' => $tables], false, true);
        System::clearCache();

        static::addColumnsToForms($missing);
        System::clearCache();

        $made = [];
        foreach ($missing as $table => $columns) {
            foreach ($columns as $column) {
                $made[] = "$table.$column";
            }
        }
        return $made;
    }

    /**
     * addMissingColumns() for every pack the site installed (or whose feature is on): the update
     * of Exment (a migration) calls it. A pack that fails is logged and does not stop the others.
     *
     * @return string[] the columns made ("table.column")
     */
    public static function addMissingColumnsOfInstalled(): array
    {
        $made = [];
        foreach (static::keys() as $key) {
            try {
                if (static::installedAt($key) === null && !Features::setting($key)['enabled']) {
                    continue;
                }
                $made = array_merge($made, static::addMissingColumns($key, true));
            } catch (\Throwable $e) {
                \Log::warning('[Exment] the new columns of the pack of ' . $key . ': ' . $e->getMessage());
            }
        }
        return $made;
    }

    /**
     * The columns of the pack that the tables of the site lack (the tables the site does not have
     * are not counted).
     *
     * @param array<string, mixed> $json the pack
     * @return array<string, string[]> table name => column names
     */
    protected static function missingColumns(array $json, bool $targetsThere = false): array
    {
        $missing = [];
        foreach ((array) array_get($json, 'custom_tables', []) as $table) {
            $name = is_array($table) ? strval(array_get($table, 'table_name')) : '';
            $tableId = $name === '' ? null : CustomTable::query()->where('table_name', $name)->value('id');
            if (!isset($tableId)) {
                continue;
            }
            $there = CustomColumn::query()->where('custom_table_id', $tableId)->pluck('column_name')->map('strval')->all();
            foreach ((array) array_get($table, 'custom_columns', []) as $column) {
                $columnName = is_array($column) ? strval(array_get($column, 'column_name')) : '';
                // a column that selects a table the site does not have yet (a table a newer version
                // added): made later, after that table (addNewTables, then this again)
                $target = is_array($column) ? array_get($column, 'options.select_target_table_name') : null;
                if ($targetsThere && is_string($target) && $target !== '' && !CustomTable::query()->where('table_name', $target)->exists()) {
                    continue;
                }
                if ($columnName !== '' && !in_array($columnName, $there, true)) {
                    $missing[$name][] = $columnName;
                }
            }
        }
        return $missing;
    }

    /**
     * The columns made now in a table that was there go at the end of its form: the block of the
     * table in its default form (or its first one), and the block of its lines in the form of its
     * parent (the lines of a quote). A block that has the column already is left as it is.
     *
     * @param array<string, string[]> $columns table name => column names
     */
    protected static function addColumnsToForms(array $columns): void
    {
        if (count($columns) === 0) {
            return;
        }
        System::clearCache();
        \ExmentDB::transaction(function () use ($columns) {
            foreach ($columns as $tableName => $names) {
                $table = CustomTable::query()->where('table_name', $tableName)->first();
                if (!isset($table)) {
                    continue;
                }
                $owners = array_merge([$table->id], CustomRelation::query()->where('child_custom_table_id', $table->id)->pluck('parent_custom_table_id')->all());
                foreach ($owners as $ownerId) {
                    $form = CustomForm::query()->where('custom_table_id', $ownerId)->orderByDesc('default_flg')->orderBy('id')->first();
                    $block = isset($form) ? CustomFormBlock::query()->where('custom_form_id', $form->id)->where('form_block_target_table_id', $table->id)->orderBy('id')->first() : null;
                    if (!isset($block)) {
                        continue;
                    }
                    foreach ($names as $name) {
                        $column = CustomColumn::query()->where('custom_table_id', $table->id)->where('column_name', $name)->first();
                        if (!isset($column) || CustomFormColumn::query()->where('custom_form_block_id', $block->id)
                            ->where('form_column_type', FormColumnType::COLUMN)->where('form_column_target_id', $column->id)->exists()) {
                            continue;
                        }
                        // the last of the block
                        $maxOrder = CustomFormColumn::query()->where('custom_form_block_id', $block->id)->max('order');
                        $last = isset($maxOrder) ? CustomFormColumn::query()->where('custom_form_block_id', $block->id)->where('order', $maxOrder)->orderByDesc('id')->first() : null;
                        $formColumn = new CustomFormColumn();
                        $formColumn->custom_form_block_id = $block->id;
                        $formColumn->form_column_type = FormColumnType::COLUMN;
                        $formColumn->form_column_target_id = $column->id;
                        $formColumn->row_no = isset($last) ? $last->row_no : 1;
                        $formColumn->column_no = isset($last) ? $last->column_no : 1;
                        $formColumn->width = isset($last) ? $last->width : 2;
                        $formColumn->order = isset($last) ? intval($last->order) + 1 : 1;
                        $formColumn->save();
                    }
                }
            }
        });
    }

    /**
     * A role group that was there gets the permissions of the tables made now (only those).
     *
     * @param array<int, mixed> $roles the role groups of the pack
     * @param \Illuminate\Support\Collection<string, RoleGroup> $existingGroups
     * @param string[] $newTables
     */
    protected static function addPermissions(array $roles, $existingGroups, array $newTables): void
    {
        \ExmentDB::transaction(function () use ($roles, $existingGroups, $newTables) {
            foreach ($roles as $role) {
                $group = $existingGroups->get(array_get($role, 'role_group_name'));
                if (!isset($group)) {
                    continue;
                }
                foreach ((array) array_get($role, 'role_group_permissions', []) as $permission) {
                    if (is_array($permission) && in_array(array_get($permission, 'role_group_target_name'), $newTables, true)) {
                        RoleGroupPermission::importTemplate($permission, true, ['parent' => $group]);
                    }
                }
            }
        });
    }

    /**
     * A menu of the pack that links to a dashboard of the pack (options.menu_target_dashboard_name)
     * and that is there: its link follows the dashboard when the dashboard was made again (a new
     * suuid). A link the site changed to something else than a dashboard stays.
     *
     * @param array<string, mixed> $json the pack
     */
    protected static function refreshDashboardLinks(array $json): void
    {
        foreach ((array) array_get($json, 'admin_menu', []) as $item) {
            $name = is_array($item) ? array_get($item, 'options.menu_target_dashboard_name') : null;
            if (!is_string($name) || $name === '') {
                continue;
            }
            $dashboard = Dashboard::query()->where('dashboard_name', $name)->first();
            $menu = Menu::query()->where('menu_type', array_get($item, 'menu_type'))->where('menu_name', array_get($item, 'menu_name'))->first();
            if (!isset($dashboard) || !isset($menu)) {
                continue;
            }
            $uri = '?dashboard=' . $dashboard->suuid;
            $current = strval($menu->uri);
            if ($current !== $uri && ($current === '' || str_starts_with($current, '?dashboard='))) {
                $menu->uri = $uri;
                $menu->save();
            }
        }
    }

    /**
     * The setting of when the packs were installed: {"<feature>": "<date and time>"}, kept in
     * the setting of Feature management (under "_packs", which the page does not write).
     */
    public const INSTALLED = '_packs';

    /** The setting of the versions of the packs as installed: feature => version (config.json "version"). */
    public const VERSIONS = '_pack_versions';

    /** The version of the pack of now (its config.json), or null. */
    public static function version(string $key): ?string
    {
        $path = static::path($key);
        if (!isset($path) || !File::exists("$path/config.json")) {
            return null;
        }
        $json = json_decode_ex(File::get("$path/config.json"), true);
        $version = is_array($json) ? array_get($json, 'version') : null;
        return is_string($version) && $version !== '' ? $version : null;
    }

    /** The version of the pack the site installed last (null: before the versions were kept, or from a template). */
    public static function installedVersion(string $key): ?string
    {
        $versions = array_get(Features::settings(), static::VERSIONS);
        $version = is_array($versions) ? ($versions[$key] ?? null) : null;
        return is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * What turning the feature on would add to the pack the site has: the tables it lacks and the
     * columns its tables lack, by the names of the language of the page. Empty when the site has
     * none of the tables (it is an install, not an update).
     *
     * @return array{tables: string[], columns: array<string, string[]>}
     */
    public static function pendingChanges(string $key): array
    {
        $out = ['tables' => [], 'columns' => []];
        if (!static::exists($key)) {
            return $out;
        }
        $json = static::config($key);
        $tables = [];
        foreach ((array) array_get($json, 'custom_tables', []) as $table) {
            if (is_array($table) && is_string(array_get($table, 'table_name'))) {
                $tables[strval($table['table_name'])] = $table;
            }
        }
        $there = CustomTable::query()->whereIn('table_name', array_keys($tables))->pluck('table_name')->map('strval')->all();
        if (count($there) === 0) {
            return $out;
        }
        foreach ($tables as $name => $table) {
            if (!in_array($name, $there, true)) {
                $out['tables'][] = strval(array_get($table, 'table_view_name') ?: $name);
            }
        }
        foreach (static::missingColumns($json, true) as $name => $columns) {
            $labels = array_column((array) array_get($tables[$name] ?? [], 'custom_columns', []), 'column_view_name', 'column_name');
            $tableLabel = strval(array_get($tables[$name] ?? [], 'table_view_name') ?: $name);
            $out['columns'][$tableLabel] = array_map(fn ($column) => strval($labels[$column] ?? $column), $columns);
        }
        return $out;
    }

    /**
     * When the pack of a feature was installed completely (null: not yet, or an install stopped
     * on the way).
     */
    public static function installedAt(string $key): ?string
    {
        $installed = array_get(Features::settings(), static::INSTALLED);
        $at = is_array($installed) ? ($installed[$key] ?? null) : null;
        return is_string($at) && $at !== '' ? $at : null;
    }

    /**
     * Write that the pack of a feature is installed completely. The tables the versions of the
     * pack added (ADDED_TABLES) came with it: they are not added again (addNewTables).
     */
    public static function markInstalled(string $key): void
    {
        $settings = Features::settings();
        $installed = array_get($settings, static::INSTALLED);
        $installed = is_array($installed) ? $installed : [];
        $installed[$key] = now()->toDateTimeString();
        $settings[static::INSTALLED] = $installed;
        $added = array_get($settings, static::ADDED);
        $added = is_array($added) ? $added : [];
        $added[$key] = array_values(array_unique(array_merge((array) ($added[$key] ?? []), array_keys(static::ADDED_TABLES[$key] ?? []))));
        $settings[static::ADDED] = $added;
        $version = static::version($key);
        if (isset($version)) {
            $versions = array_get($settings, static::VERSIONS);
            $versions = is_array($versions) ? $versions : [];
            $versions[$key] = $version;
            $settings[static::VERSIONS] = $versions;
        }
        System::features($settings);
        System::clearCache();
    }

    /**
     * The tables a version of a pack added (a site that installed the pack before gets them once,
     * addNewTables): the sales documents of 7.3.0 (ISS02990).
     *
     * @var array<string, array<string, string[]>> feature => version => table names
     */
    public const ADDED_TABLES = [
        Features::SALES => [
            '7.3.0' => ['sales_item', 'sales_order', 'sales_delivery', 'sales_invoice', 'sales_receipt',
                'sales_order_detail', 'sales_delivery_detail', 'sales_invoice_detail'],
            // the invoices made every month (ISS02990, S6)
            '7.3.1' => ['sales_invoice_schedule', 'sales_invoice_schedule_detail'],
        ],
    ];

    /**
     * The copies (custom_copies of the pack, by suuid) a version of a pack added: a site that has
     * the pack gets them with addNewTables, once (the conversions of the sales documents of 7.3.1).
     *
     * @var array<string, array<string, string[]>> feature => version => suuids
     */
    public const ADDED_COPIES = [
        Features::SALES => [
            '7.3.1' => SalesConversions::SUUIDS,
        ],
    ];

    /** The setting of the versions whose tables a site has got: {"<feature>": ["7.3.0"]}, under "_pack_added". */
    public const ADDED = '_pack_added';

    /**
     * The versions of a pack whose tables the site has got (with the install, or addNewTables).
     *
     * @return string[]
     */
    public static function addedVersions(string $key): array
    {
        $added = array_get(Features::settings(), static::ADDED);
        return is_array($added) ? array_values(array_map('strval', (array) ($added[$key] ?? []))) : [];
    }

    /**
     * The tables a newer version of the pack added, for a site that installed the pack before:
     * made once, with their columns, relations, forms, views and menus, and the permission of the
     * role groups of the pack the site has (a role group it removed is not made again). Then the
     * version is written down: a table the site removes later does not come back, and a table the
     * site has under the same name is left as it is.
     *
     * @return string[] the tables made
     */
    public static function addNewTables(string $key): array
    {
        if (!static::exists($key)) {
            return [];
        }
        $done = static::addedVersions($key);
        $versions = array_diff(array_unique(array_merge(array_keys(static::ADDED_TABLES[$key] ?? []), array_keys(static::ADDED_COPIES[$key] ?? []))), $done);
        if (count($versions) === 0) {
            return [];
        }
        $names = [];
        $copySuuids = [];
        foreach ($versions as $version) {
            $names = array_merge($names, static::ADDED_TABLES[$key][$version] ?? []);
            $copySuuids = array_merge($copySuuids, static::ADDED_COPIES[$key][$version] ?? []);
        }
        $existing = CustomTable::query()->whereIn('table_name', $names)->pluck('table_name')->map('strval')->all();
        $newTables = array_values(array_diff($names, $existing));

        $json = static::config($key);
        $of = function (string $list, string $name) use ($json, $newTables): array {
            return array_values(array_filter((array) array_get($json, $list, []), function ($item) use ($name, $newTables) {
                return is_array($item) && in_array(array_get($item, $name), $newTables, true);
            }));
        };
        $part = [
            'custom_tables' => $of('custom_tables', 'table_name'),
            'custom_relations' => $of('custom_relations', 'child_custom_table_name'),
            'custom_forms' => $of('custom_forms', 'table_name'),
            'custom_views' => $of('custom_views', 'table_name'),
            'admin_menu' => array_values(array_filter((array) array_get($json, 'admin_menu', []), function ($menu) use ($newTables) {
                return is_array($menu) && array_get($menu, 'menu_type') === 'table' && in_array(array_get($menu, 'menu_name'), $newTables, true);
            })),
        ];

        // the copies a version added (those not on the site yet), after the tables they copy to
        $existingCopies = CustomCopy::query()->whereIn('suuid', $copySuuids)->pluck('suuid')->map('strval')->all();
        $newCopies = array_values(array_filter((array) array_get($json, 'custom_copies', []), function ($copy) use ($copySuuids, $existingCopies) {
            return is_array($copy) && in_array(array_get($copy, 'suuid'), $copySuuids, true) && !in_array(array_get($copy, 'suuid'), $existingCopies, true);
        }));

        if (count($newTables) > 0) {
            $menusBefore = Menu::query()->whereIn('menu_name', $newTables)->get(['menu_type', 'menu_name'])->map(function ($menu) {
                return $menu->menu_type . ':' . $menu->menu_name;
            })->all();
            app(TemplateImporter::class)->import($part, false, true);
            static::placeNewMenus($part, $menusBefore);
            System::clearCache();

            $roles = array_merge((array) array_get($json, 'roles', []), (array) array_get($json, 'role_groups', []));
            $groups = RoleGroup::query()->whereIn('role_group_name', array_filter(array_column($roles, 'role_group_name')))
                ->get()->keyBy('role_group_name');
            if ($groups->isNotEmpty()) {
                static::addPermissions($roles, $groups, $newTables);
            }
        }

        if (count($newCopies) > 0) {
            app(TemplateImporter::class)->import(['custom_copies' => $newCopies], false, true);
            // the labels of their buttons in the other languages of the pack
            $path = static::path($key);
            if (isset($path)) {
                \Exceedone\Exment\Services\TemplateImportExport\TemplateNames::applyCopies($path);
            }
            System::clearCache();
        }

        $settings = Features::settings();
        $added = array_get($settings, static::ADDED);
        $added = is_array($added) ? $added : [];
        $added[$key] = array_values(array_unique(array_merge($done, $versions)));
        $settings[static::ADDED] = $added;
        System::features($settings);
        System::clearCache();
        return $newTables;
    }

    /**
     * The formulas of the totals the sales pack had until 7.3.0 rc3 (the sum of the amounts of the
     * lines, without the tax). The server computes the totals with the tax now (DocumentAutoValues).
     *
     * @var array<string, string> "table.column" => the formula of the pack
     */
    public const OLD_FORMULAS = [
        'sales_quote.total' => '${sum:sales_quote_detail.amount}',
    ];

    /**
     * Remove the old formulas of the totals (OLD_FORMULAS) a site has as the pack made them: the
     * screen then shows the total the server writes. A formula the site changed stays (and is
     * written to the log: its total is still written by the server when it is saved).
     *
     * @return string[] the columns whose formula was removed ("table.column")
     */
    public static function removeOldFormulas(): array
    {
        $removed = [];
        foreach (static::OLD_FORMULAS as $name => $formula) {
            [$tableName, $columnName] = explode('.', $name, 2);
            $table = CustomTable::getEloquent($tableName);
            $column = isset($table) ? CustomColumn::getEloquent($columnName, $table) : null;
            if (!$column instanceof CustomColumn) {
                continue;
            }
            $current = $column->getOption('calc_formula');
            if ($current === null || $current === '') {
                continue;
            }
            if ($current !== $formula) {
                \Log::warning('[Exment] the formula of ' . $name . ' was changed by the site and stays: ' . json_encode($current)
                    . '. The server writes the total with the tax when a document is saved.');
                static::addNotice('formula:' . $name);
                continue;
            }
            // null, not forgotten: the saving of a column puts back an option that is not there (prepareJson)
            $column->setOption('calc_formula', null);
            $column->save();
            $removed[] = $name;
        }
        System::clearCache();
        return $removed;
    }

    /** The notices of the packs to the system administrators (the dashboard): ["formula:sales_quote.total"], under "_pack_notices". */
    public const NOTICES = '_pack_notices';

    /**
     * The notices of the packs not closed yet.
     *
     * @return string[]
     */
    public static function notices(): array
    {
        $notices = array_get(Features::settings(), static::NOTICES);
        return is_array($notices) ? array_values(array_map('strval', $notices)) : [];
    }

    public static function addNotice(string $notice): void
    {
        $settings = Features::settings();
        $settings[static::NOTICES] = array_values(array_unique(array_merge(static::notices(), [$notice])));
        System::features($settings);
        System::clearCache();
    }

    /**
     * The administrator closed the notices.
     */
    public static function clearNotices(): void
    {
        if (static::notices() === []) {
            return;
        }
        $settings = Features::settings();
        unset($settings[static::NOTICES]);
        System::features($settings);
        System::clearCache();
    }

    /** The bundled packs whose blocks of lines are a table in their forms (templates/<name>). */
    public const LINE_TABLE_PACKS = ['sales_pack', 'request_pack', 'asset_pack', 'hr_pack'];

    /**
     * The blocks of lines of the bundled packs as a table (one line a row), on a site that
     * installed a pack before its template had them so (the lines of a quote, of an expense...).
     * Only a block whose "table form" was never set is changed: one set either way by a person
     * stays as it is. The column the lines are kept in order by is set too, when the block has
     * none and the table has it. The update of Exment (a migration) calls it.
     *
     * @return string[] the blocks changed ("parent > lines")
     */
    public static function lineBlocksAsTables(): array
    {
        $changed = [];
        foreach (static::LINE_TABLE_PACKS as $pack) {
            try {
                $file = exment_package_path("templates/$pack/config.json");
                $json = File::exists($file) ? json_decode((string) File::get($file), true) : null;
                if (!is_array($json)) {
                    continue;
                }
                foreach ((array) array_get($json, 'custom_forms', []) as $form) {
                    $parentName = strval(array_get($form, 'table_name'));
                    foreach ((array) array_get($form, 'custom_form_blocks', []) as $block) {
                        if (strval(array_get($block, 'form_block_type')) !== '1' || strval(array_get($block, 'options.hasmany_type')) !== '1') {
                            continue;
                        }
                        $childName = strval(array_get($block, 'form_block_target_table_name'));
                        $changed = array_merge($changed, static::lineBlockAsTable($parentName, $childName, array_get($block, 'options.sort_column')));
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning('[Exment] the blocks of lines of ' . $pack . ' as a table: ' . $e->getMessage());
            }
        }
        if (count($changed) > 0) {
            System::clearCache();
        }
        return $changed;
    }

    /**
     * The blocks of the lines of a child table in the forms of its parent, as a table.
     *
     * @param mixed $sortColumn
     * @return string[]
     */
    protected static function lineBlockAsTable(string $parentName, string $childName, $sortColumn): array
    {
        $parent = CustomTable::query()->where('table_name', $parentName)->first();
        $child = CustomTable::query()->where('table_name', $childName)->first();
        if (!isset($parent) || !isset($child)) {
            return [];
        }
        $sortThere = is_string($sortColumn) && $sortColumn !== ''
            && CustomColumn::query()->where('custom_table_id', $child->id)->where('column_name', $sortColumn)->exists();
        $changed = [];
        $formIds = CustomForm::query()->where('custom_table_id', $parent->id)->pluck('id')->all();
        $blocks = CustomFormBlock::query()->whereIn('custom_form_id', $formIds)->where('form_block_target_table_id', $child->id)->get();
        foreach ($blocks as $block) {
            $options = is_array($block->options) ? $block->options : [];
            if (array_key_exists('hasmany_type', $options) && !is_null($options['hasmany_type'])) {
                continue;
            }
            $options['hasmany_type'] = '1';
            if ($sortThere && is_nullorempty(array_get($options, 'sort_column'))) {
                $options['sort_column'] = $sortColumn;
            }
            $block->options = $options;
            $block->save();
            $changed[] = "$parentName > $childName";
        }
        return $changed;
    }

    /**
     * addNewTables() for every pack the site installed (or whose feature is on): the update of
     * Exment (a migration) calls it. A pack that fails is logged and does not stop the others.
     *
     * @return string[] the tables made
     */
    public static function addNewTablesOfInstalled(): array
    {
        $made = [];
        foreach (static::keys() as $key) {
            try {
                if (static::installedAt($key) === null && !Features::setting($key)['enabled']) {
                    continue;
                }
                $made = array_merge($made, static::addNewTables($key));
            } catch (\Throwable $e) {
                \Log::warning('[Exment] the new tables of the pack of ' . $key . ': ' . $e->getMessage());
            }
        }
        return $made;
    }

    /**
     * A menu made now that is the first of its group in the pack (as the link to the sales
     * dashboard) is first in the group of the site too: a group that was there (a site that
     * imported the pack before) has its items from 1, so they are moved down by one (their order
     * among them stays). A menu of order 0 comes last in Exment, so 1 is the first place.
     *
     * @param array<string, mixed> $json the pack
     * @param string[] $menusBefore "menu_type:menu_name" of the menus that were there
     */
    protected static function placeNewMenus(array $json, array $menusBefore): void
    {
        $menus = array_values(array_filter((array) array_get($json, 'admin_menu', []), 'is_array'));
        foreach ($menus as $item) {
            $parentName = array_get($item, 'parent_name');
            $key = array_get($item, 'menu_type') . ':' . array_get($item, 'menu_name');
            if (is_nullorempty($parentName) || in_array($key, $menusBefore, true)) {
                continue;
            }
            $orders = array_map('intval', array_column(array_filter($menus, function ($other) use ($parentName, $item) {
                return array_get($other, 'parent_name') === $parentName && array_get($other, 'menu_name') !== array_get($item, 'menu_name');
            }), 'order'));
            $order = intval(array_get($item, 'order'));
            if ($order < 1 || (count($orders) > 0 && $order >= min($orders))) {
                continue;
            }
            $menu = Menu::query()->where('menu_type', array_get($item, 'menu_type'))->where('menu_name', array_get($item, 'menu_name'))->first();
            if (!isset($menu) || intval($menu->parent_id) === 0) {
                continue;
            }
            $siblings = Menu::query()->where('parent_id', $menu->parent_id)->where('id', '<>', $menu->id)->where('order', '>', 0);
            $first = (clone $siblings)->min('order');
            if (!isset($first) || intval($first) > 1) {
                if (intval($menu->order) !== 1) {
                    $menu->order = 1;
                    $menu->save();
                }
                continue;
            }
            \ExmentDB::transaction(function () use ($siblings, $menu) {
                foreach ($siblings->orderBy('order')->get() as $sibling) {
                    $sibling->order = intval($sibling->order) + 1;
                    $sibling->save();
                }
                $menu->order = 1;
                $menu->save();
            });
        }
    }

    /**
     * The parts of the views and the dashboards of the pack that the site has, when an install
     * stopped on the way left them out (the importer leaves a view or a dashboard that is there
     * as it is, its parts too):
     *
     * - a dashboard: the boxes of the pack at the places (row, column) where it has none
     * - a view: its columns (and groups), filters, sorts or totals when it has none of that kind.
     *   One kind at a time, so that a view the site changed (a column taken out) stays as it is.
     *
     * @param array<string, mixed> $json the pack
     */
    protected static function repairParts(array $json): void
    {
        \ExmentDB::transaction(function () use ($json) {
            foreach ((array) array_get($json, 'dashboards', []) as $item) {
                $dashboard = is_array($item) ? Dashboard::query()->where('dashboard_name', array_get($item, 'dashboard_name'))->first() : null;
                if (!isset($dashboard)) {
                    continue;
                }
                foreach ((array) array_get($item, 'dashboard_boxes', []) as $box) {
                    if (!is_array($box) || DashboardBox::query()->where('dashboard_id', $dashboard->id)
                        ->where('row_no', array_get($box, 'row_no'))->where('column_no', array_get($box, 'column_no'))->exists()) {
                        continue;
                    }
                    DashboardBox::importTemplate($box, true, ['parent' => $dashboard]);
                }
            }

            $kinds = (array) array_get(CustomView::$templateItems, 'children', []);
            foreach ((array) array_get($json, 'custom_views', []) as $item) {
                $suuid = is_array($item) ? array_get($item, 'suuid') : null;
                $view = is_nullorempty($suuid) ? null : CustomView::query()->withoutGlobalScopes()->where('suuid', $suuid)->first();
                if (!isset($view)) {
                    continue;
                }
                foreach ($kinds as $kind => $class) {
                    $parts = (array) array_get($item, $kind, []);
                    if (count($parts) === 0 || $view->{$kind}()->exists()) {
                        continue;
                    }
                    foreach ($parts as $part) {
                        if (is_array($part)) {
                            $class::importTemplate($part, true, ['parent' => $view]);
                        }
                    }
                }
            }
        });
    }

    /**
     * Whether the pack of a feature is not all there: an install of it has not finished (it
     * stopped on the way, as by a timeout: no mark of a finished install, FeaturePacks::markInstalled)
     * and a table or a dashboard of the pack is missing. Feature management installs it again
     * when the feature is on and its pack is not all there. Once an install has finished, what
     * the site removes later (a table, the dashboard) is the site's choice: it does not come back
     * by itself.
     *
     * A site that installed the pack before the mark existed has all its tables and dashboards:
     * the mark is written then, so they too do not come back once removed.
     */
    /**
     * The site has some tables of the pack but lacks tables or columns of the version of now (a
     * pack put in by a template, or by an older version, while the feature is off): turning the
     * feature on adds them (the install), nothing adds them by itself. For the notices of the
     * feature management and of the page of the document layouts.
     */
    public static function outdated(string $key): bool
    {
        // only while the feature is off: turned on, the install adds what is missing
        if (!static::exists($key) || Features::setting($key)['enabled']) {
            return false;
        }
        try {
            $json = static::config($key);
            $tables = array_values(array_filter(array_map(fn ($t) => is_array($t) ? strval(array_get($t, 'table_name')) : '', (array) array_get($json, 'custom_tables', []))));
            $there = CustomTable::query()->whereIn('table_name', $tables)->count();
            if ($there === 0) {
                // the pack was never put in: nothing old
                return false;
            }
            return $there < count($tables) || count(static::missingColumns($json, true)) > 0;
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the pack of ' . $key . ': ' . $e->getMessage());
            return false;
        }
    }

    public static function incomplete(string $key): bool
    {
        if (static::installedAt($key) !== null) {
            return false;
        }
        $path = static::path($key);
        if (!isset($path) || !File::exists("$path/config.json")) {
            return false;
        }
        $json = json_decode_ex(File::get("$path/config.json"), true);
        if (!is_array($json)) {
            return false;
        }
        $names = function (string $list, string $name) use ($json): array {
            return array_values(array_unique(array_filter(array_map(function ($item) use ($name) {
                return is_array($item) ? array_get($item, $name) : null;
            }, (array) array_get($json, $list, [])))));
        };
        $tables = $names('custom_tables', 'table_name');
        $dashboards = $names('dashboards', 'dashboard_name');
        $missing = CustomTable::query()->whereIn('table_name', $tables)->count() < count($tables)
            || Dashboard::query()->whereIn('dashboard_name', $dashboards)->count() < count($dashboards);
        if (!$missing && Features::setting($key)['enabled']) {
            try {
                static::markInstalled($key);
            } catch (\Throwable $e) {
                \Log::warning('[Exment] the mark of the pack of ' . $key . ': ' . $e->getMessage());
            }
        }
        return $missing;
    }

    /**
     * The features chosen on /initialize: turned on and installed. A pack that fails does not
     * stop the setup (it is logged and told); it can be turned on later in Feature management.
     *
     * @param mixed $chosen the keys of the features
     * @return string[] the labels of the features that could not be installed
     */
    public static function installChosen($chosen): array
    {
        $failed = [];
        foreach (array_unique(array_map('strval', array_filter((array) $chosen, 'is_scalar'))) as $key) {
            if (!in_array($key, static::keys(), true)) {
                continue;
            }
            try {
                static::turnOn($key);
            } catch (\Throwable $e) {
                \Log::error($e);
                static::turnOff($key);
                $failed[] = Features::label($key);
            }
        }
        return $failed;
    }

    /**
     * Back to off (an install that failed): the next time it is turned on, it installs again.
     */
    public static function turnOff(string $key): void
    {
        try {
            $setting = Features::setting($key);
            Features::save([$key => ['enabled' => false, 'role_groups' => $setting['role_groups'], 'menu' => $setting['menu']]]);
            System::clearCache();
        } catch (\Throwable $e) {
            \Log::error($e);
        }
    }
}
