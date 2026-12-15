<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowValue;
use Exceedone\Exment\Services\Mcp\NotifyBuilder;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\System;

/**
 * The updates that add tables and columns from a template (ISS03036): the packs of Feature
 * management, and the plugins that bring their own tables (ExmentPM). The same three things for
 * every one of them:
 *
 * - before: what an update would add (pending(): the tables and the columns the site lacks);
 * - after: what an update added, kept for its owner (record(), last());
 * - undo: the last update taken back, only what holds no data (undoLast(): a column no row has a
 *   value in, a table without rows, its menus and notifies); what holds data stays, so no data is
 *   ever lost. What was removed is declined: an update by itself does not make it again.
 *
 * An owner is a name: a pack is its key ("sales_pack"), a plugin "plugin:<its name>". Changes of
 * the stored values (as the upgrade of ExmentPM makes) are not tables or columns, and are not
 * undone here.
 */
class SchemaUpdates
{
    /**
     * Where the updates and what an undo declined are kept: in the settings of Feature management,
     * by owner (the names of the first version, of the packs, kept).
     */
    public const UPDATES = '_pack_updates';
    public const DECLINED = '_pack_declined';

    /** The updates kept for each owner (the last ones). */
    public const KEPT = 5;

    /** The owner of the tables of a plugin. */
    public static function pluginOwner(string $pluginName): string
    {
        return 'plugin:' . $pluginName;
    }

    /**
     * What a template would add to the site: the tables it lacks and the columns its tables lack,
     * with their labels. A column that selects a table the site does not have yet is counted with
     * that table, not alone.
     *
     * @param array<string, mixed> $json a template (custom_tables)
     * @return array{tables: array<string, string>, columns: array<string, array<string, string>>} name => label; table name => (column name => label)
     */
    public static function pending(array $json): array
    {
        $out = ['tables' => [], 'columns' => []];
        $tables = static::tablesOf($json);
        $there = count($tables) === 0 ? [] : CustomTable::query()->whereIn('table_name', array_keys($tables))->pluck('table_name')->map(fn ($n) => strval($n))->all();
        foreach ($tables as $name => $table) {
            if (!in_array($name, $there, true)) {
                $out['tables'][$name] = strval(array_get($table, 'table_view_name') ?: $name);
            }
        }
        foreach (static::missingColumns($json, true) as $name => $columns) {
            $labels = array_column((array) array_get($tables[$name] ?? [], 'custom_columns', []), 'column_view_name', 'column_name');
            foreach ($columns as $column) {
                $out['columns'][$name][$column] = strval($labels[$column] ?? $column);
            }
        }
        return $out;
    }

    /**
     * The columns of a template that the tables of the site lack (the tables the site does not
     * have are not counted).
     *
     * @param array<string, mixed> $json the template
     * @param bool $targetsThere true: a column that selects a table the site does not have yet is
     *                           left for later (made after that table)
     * @return array<string, string[]> table name => column names
     */
    public static function missingColumns(array $json, bool $targetsThere = false): array
    {
        $missing = [];
        // the tables of the site, read once: their ids by name (a pack has many tables, and many
        // columns that select a table)
        $siteTables = CustomTable::query()->pluck('id', 'table_name')->all();
        foreach (static::tablesOf($json) as $name => $table) {
            $tableId = $siteTables[$name] ?? null;
            if (!isset($tableId)) {
                continue;
            }
            $there = CustomColumn::query()->where('custom_table_id', $tableId)->pluck('column_name')->map(fn ($n) => strval($n))->all();
            foreach ((array) array_get($table, 'custom_columns', []) as $column) {
                $columnName = is_array($column) ? strval(array_get($column, 'column_name')) : '';
                $target = is_array($column) ? array_get($column, 'options.select_target_table_name') : null;
                if ($targetsThere && is_string($target) && $target !== '' && !isset($siteTables[$target])) {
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
     * The difference of two pending(): what an update made (the tables and columns pending before
     * and not after), in the form record() keeps.
     *
     * @param array{tables: array<string, string>, columns: array<string, array<string, string>>} $before
     * @param array{tables: array<string, string>, columns: array<string, array<string, string>>} $after
     * @return array{tables: string[], columns: string[]}
     */
    public static function made(array $before, array $after): array
    {
        $tables = array_values(array_diff(array_keys($before['tables']), array_keys($after['tables'])));
        $columns = [];
        foreach ($before['columns'] as $table => $names) {
            foreach (array_keys($names) as $name) {
                if (!isset($after['columns'][$table][$name])) {
                    $columns[] = "$table.$name";
                }
            }
        }
        return ['tables' => $tables, 'columns' => $columns];
    }

    /**
     * Keep what an update made for its owner (only when it made something).
     *
     * @param array{from?: ?string, to?: ?string, tables?: string[], columns?: string[], menus?: string[], notifies?: string[], views?: string[], relations?: string[], workflows?: string[]} $made the views, the notifies and the workflows by suuid, the relations as "parent>child"
     */
    public static function record(string $owner, array $made): void
    {
        $owner = static::$redirects[$owner] ?? $owner;
        $made += ['from' => null, 'to' => null, 'tables' => [], 'columns' => [], 'menus' => [], 'notifies' => [], 'views' => [], 'relations' => [], 'workflows' => []];
        if (count($made['tables']) + count($made['columns']) + count($made['menus']) + count($made['notifies']) + count($made['views']) + count($made['relations']) + count($made['workflows']) === 0) {
            return;
        }
        $settings = Features::settings();
        $updates = is_array($settings[static::UPDATES] ?? null) ? $settings[static::UPDATES] : [];
        $list = is_array($updates[$owner] ?? null) ? $updates[$owner] : [];
        $list[] = $made + ['at' => now()->toDateTimeString()];
        $updates[$owner] = array_slice($list, intval(max(0, count($list) - intval(static::KEPT))));
        $settings[static::UPDATES] = $updates;
        System::features($settings);
        System::clearCache();
    }

    /**
     * The last update of an owner that can be undone, or null.
     *
     * @return array<string, mixed>|null
     *
     * @phpstan-impure
     */
    public static function last(string $owner): ?array
    {
        $updates = array_get(Features::settings(), static::UPDATES);
        $list = is_array($updates) && is_array($updates[$owner] ?? null) ? $updates[$owner] : [];
        $last = end($list);
        return is_array($last) ? $last : null;
    }

    /**
     * Take the updates of an owner off the settings (a change set keeps what it made itself,
     * ISS03149): the list of the owner, removed with what it declined.
     *
     * @return array<int, mixed>
     */
    public static function take(string $owner): array
    {
        $settings = Features::settings();
        $updates = is_array($settings[static::UPDATES] ?? null) ? $settings[static::UPDATES] : [];
        $list = is_array($updates[$owner] ?? null) ? array_values($updates[$owner]) : [];
        if (!array_key_exists($owner, $updates)) {
            return [];
        }
        unset($updates[$owner]);
        $settings[static::UPDATES] = $updates;
        System::features($settings);
        System::clearCache();
        static::setDeclined($owner, []);
        return $list;
    }

    /**
     * Put back an update taken off (take()), to undo it (undoLast()).
     *
     * @param array<mixed> $made
     */
    public static function put(string $owner, array $made): void
    {
        $settings = Features::settings();
        $updates = is_array($settings[static::UPDATES] ?? null) ? $settings[static::UPDATES] : [];
        $updates[$owner] = [$made];
        $settings[static::UPDATES] = $updates;
        System::features($settings);
        System::clearCache();
    }

    /**
     * Record what is made while a function runs for another owner than its own (the changes of a
     * change set: "change_set:<id>", not "mcp"), ISS03149.
     *
     * @template T
     * @param \Closure(): T $run
     * @return T
     */
    public static function recordingAs(string $owner, string $as, \Closure $run)
    {
        $before = static::$redirects;
        static::$redirects[$owner] = $as;
        try {
            return $run();
        } finally {
            static::$redirects = $before;
        }
    }

    /** @var array<string, string> owner => the owner it is recorded for (recordingAs()) */
    protected static array $redirects = [];

    /**
     * What an undo declined for an owner ("table" or "table.column").
     *
     * @return string[]
     *
     * @phpstan-impure
     */
    public static function declined(string $owner): array
    {
        $declined = array_get(Features::settings(), static::DECLINED);
        return is_array($declined) && is_array($declined[$owner] ?? null) ? array_values(array_map('strval', $declined[$owner])) : [];
    }

    /** @param string[] $items */
    public static function setDeclined(string $owner, array $items): void
    {
        $settings = Features::settings();
        $declined = is_array($settings[static::DECLINED] ?? null) ? $settings[static::DECLINED] : [];
        if (count($items) === 0) {
            if (!array_key_exists($owner, $declined)) {
                return;
            }
            unset($declined[$owner]);
        } else {
            $declined[$owner] = array_values(array_unique($items));
        }
        $settings[static::DECLINED] = $declined;
        System::features($settings);
        System::clearCache();
    }

    /**
     * Whether a table or a column is declined for an owner ("table" declines its columns too).
     *
     * @param string[] $declined
     */
    public static function isDeclined(array $declined, string $table, ?string $column = null): bool
    {
        return in_array($table, $declined, true) || (isset($column) && in_array("$table.$column", $declined, true));
    }

    /**
     * Undo the last update of an owner: what it made and holds no data is removed; what holds data
     * stays. The update goes off the list and what was removed is declined.
     *
     * @return array{removed: string[], kept: string[], update: array<string, mixed>|null} the update undone (its from: the version before it)
     */
    public static function undoLast(string $owner): array
    {
        $out = ['removed' => [], 'kept' => [], 'update' => null];
        $last = static::last($owner);
        if (!isset($last)) {
            return $out;
        }
        $out['update'] = $last;
        $declined = static::declined($owner);
        // the relations first (a table removed below takes its relations with it)
        foreach ((array) ($last['relations'] ?? []) as $item) {
            $result = static::undoRelation(strval($item));
            if (isset($result)) {
                $out[$result][] = strval($item);
                if ($result === 'removed') {
                    $declined[] = strval($item);
                }
            }
        }
        // the workflows: only one no row has gone through (no workflow value); a workflow of a
        // table removed below goes with it
        foreach ((array) ($last['workflows'] ?? []) as $suuid) {
            $workflow = Workflow::query()->where('suuid', strval($suuid))->first();
            if (!$workflow instanceof Workflow) {
                continue;
            }
            $name = strval($workflow->workflow_view_name);
            if (WorkflowValue::query()->where('workflow_id', $workflow->id)->exists()) {
                $out['kept'][] = $name;
                continue;
            }
            $workflow->forceDelete();
            $out['removed'][] = $name;
        }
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
        // views hold no data: they go (a view of a table removed above went with it)
        if (count((array) ($last['views'] ?? [])) > 0) {
            \Exceedone\Exment\Model\CustomView::query()->whereIn('suuid', (array) $last['views'])->get()->each(function ($view) use (&$out) {
                $out['removed'][] = strval($view->view_view_name);
                $view->delete();
            });
        }
        foreach ((array) ($last['menus'] ?? []) as $menu) {
            [$type, $name] = array_pad(explode(':', strval($menu), 2), 2, '');
            Menu::query()->where('menu_type', $type)->where('menu_name', $name)->get()->each(fn ($m) => $m->delete());
        }
        if (count((array) ($last['notifies'] ?? [])) > 0) {
            Notify::query()->whereIn('suuid', (array) $last['notifies'])->get()->each(function ($notify) {
                $mailTemplateId = $notify->mail_template_id;
                $notify->delete();
                static::removeMadeMailTemplate($mailTemplateId);
            });
        }

        $settings = Features::settings();
        $updates = is_array($settings[static::UPDATES] ?? null) ? $settings[static::UPDATES] : [];
        $list = is_array($updates[$owner] ?? null) ? $updates[$owner] : [];
        array_pop($list);
        $updates[$owner] = $list;
        $settings[static::UPDATES] = $updates;
        System::features($settings);
        System::clearCache();
        static::setDeclined($owner, $declined);
        return $out;
    }

    /**
     * Undo a relation ("parent>child") when it holds no data: no row of the child linked to a row
     * of the parent (one_to_many: parent_type, also in the trash; many_to_many: a row of its
     * pivot table). Null: the relation is not there.
     *
     * @return 'removed'|'kept'|null
     */
    protected static function undoRelation(string $item): ?string
    {
        [$parentName, $childName] = array_pad(explode('>', $item, 2), 2, '');
        $parent = CustomTable::getEloquent($parentName);
        $child = CustomTable::getEloquent($childName);
        if (!$parent instanceof CustomTable || !$child instanceof CustomTable) {
            return null;
        }
        $relation = CustomRelation::query()->where('parent_custom_table_id', $parent->id)->where('child_custom_table_id', $child->id)->first();
        if (!$relation instanceof CustomRelation) {
            return null;
        }
        if (intval($relation->relation_type) === RelationType::MANY_TO_MANY) {
            $pivot = strval($relation->getRelationName());
            if (\Schema::hasTable($pivot) && \DB::table($pivot)->exists()) {
                return 'kept';
            }
            $relation->delete();
            \Schema::dropIfExists($pivot);
            return 'removed';
        }
        if (\DB::table(getDBTableName($child))->where('parent_type', $parent->table_name)->exists()) {
            return 'kept';
        }
        $relation->delete();
        return 'removed';
    }

    /**
     * The mail template MCP made for a notify (its mail_key_name begins with
     * NotifyBuilder::MAIL_KEY_PREFIX), when no notify uses it any more.
     *
     * @param mixed $id
     */
    protected static function removeMadeMailTemplate($id): void
    {
        if (!is_numeric($id) || Notify::query()->where('mail_template_id', $id)->exists()) {
            return;
        }
        $template = getModelName(SystemTableName::MAIL_TEMPLATE)::find($id);
        if ($template instanceof CustomValue && str_starts_with(strval($template->getValue('mail_key_name')), NotifyBuilder::MAIL_KEY_PREFIX)) {
            $template->forceDelete();
        }
    }

    /**
     * The tables of a template by name.
     *
     * @param array<string, mixed> $json
     * @return array<string, array<string, mixed>>
     */
    protected static function tablesOf(array $json): array
    {
        $tables = [];
        foreach ((array) array_get($json, 'custom_tables', []) as $table) {
            if (is_array($table) && is_string(array_get($table, 'table_name')) && $table['table_name'] !== '') {
                $tables[strval($table['table_name'])] = $table;
            }
        }
        return $tables;
    }
}
