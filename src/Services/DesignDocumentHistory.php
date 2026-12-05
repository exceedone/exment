<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Illuminate\Support\Facades\Storage;

/**
 * The design documents kept, and what changed between two of them (ISS02953, PR 3).
 *
 * - Each time a design document is made (the page, the command) its contents are kept as JSON in
 *   the disk of the admin (design_documents/, S3 on a SaaS): the newest KEEP_COUNT, none older than
 *   KEEP_DAYS. Every night too, when the feature FEATURE_NIGHTLY is on (off at first).
 * - The same secrets are masked before it is kept (DesignDocument::mask(), the default of an
 *   encrypted column): a file kept holds no password, key, token nor webhook address.
 * - Things are compared by their keys, not their ids (the ids differ between two sites): a table
 *   by its table_name, a column by table_name and column_name, a form, a view and a notice by
 *   their suuid, a workflow and a role group by their name, a plugin by its name, a feature by
 *   its key. So two sites can be compared too (a test site and the site in use).
 */
class DesignDocumentHistory extends DesignDocument
{
    public const FEATURE_NIGHTLY = 'design_document_nightly';
    public const DIR = 'design_documents';
    public const KEEP_COUNT = 20;
    public const KEEP_DAYS = 365;

    /** the parts compared, in their order in the result */
    public const PARTS = ['tables', 'columns', 'relations', 'forms', 'views', 'workflows', 'notifies', 'role_groups', 'menu', 'plugins', 'features'];

    public static function nightlyEnabled(): bool
    {
        return static::enabled() && Features::enabled(static::FEATURE_NIGHTLY);
    }

    protected static function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk(Define::DISKNAME_ADMIN);
    }

    // ------------------------------------------------------------------ what is kept

    /**
     * The contents of the site now, by their keys (the secrets masked).
     *
     * @return array<string, mixed>
     */
    public static function snapshot(?string $by = null): array
    {
        $tables = static::tables();
        $data = ['meta' => [
            'at' => now()->format('Y-m-d H:i:s'),
            'by' => strval($by ?? ''),
            'site' => strval(System::site_name()),
            'version' => strval(\Exment::getExmentCurrentVersion()),
        ]];
        foreach (static::PARTS as $part) {
            $data[$part] = [];
        }
        foreach ($tables as $table) {
            $data['tables'][$table->table_name] = ['view_name' => strval($table->table_view_name), 'description' => strval($table->description ?? '')];
            foreach ($table->custom_columns()->orderBy('order')->orderBy('id')->get() as $column) {
                $data['columns'][$table->table_name . '.' . $column->column_name] = [
                    'view_name' => strval($column->column_view_name),
                    'type' => strval($column->column_type),
                    'required' => boolval($column->getOption('required')),
                    'unique' => boolval($column->getOption('unique')),
                    'index' => boolval($column->getOption('index_enabled')),
                    'detail' => static::columnDetail($column),
                ];
            }
            foreach ($table->custom_forms as $form) {
                $items = [];
                foreach ($form->custom_form_blocks as $block) {
                    if (!boolval($block->available)) {
                        continue;
                    }
                    foreach ($block->custom_form_columns()->orderBy('row_no')->orderBy('column_no')->orderBy('order')->get() as $formColumn) {
                        $items[] = static::formColumnLabel($formColumn);
                    }
                }
                $data['forms'][strval($form->suuid)] = ['name' => strval($form->form_view_name), 'table' => $table->table_name, 'items' => implode(' / ', $items)];
            }
            foreach ($table->custom_views as $view) {
                $data['views'][strval($view->suuid)] = [
                    'name' => strval($view->view_view_name),
                    'table' => $table->table_name,
                    'columns' => implode(', ', $view->custom_view_columns->map(fn ($c) => static::viewTargetLabel($c->view_column_type, $c->view_column_target_id, $table))->filter()->all()),
                    'filters' => implode(' / ', $view->custom_view_filters->map(fn ($f) => static::viewTargetLabel($f->view_column_type, $f->view_column_target_id, $table) . ' ' . strval(\Exceedone\Exment\Enums\FilterOption::getFilterOptionText($f->view_filter_condition) ?? $f->view_filter_condition) . (is_nullorempty($f->view_filter_condition_value_text) ? '' : ' ' . static::scalarText($f->view_filter_condition_value_text)))->all()),
                    'sorts' => implode(', ', $view->custom_view_sorts->map(fn ($s) => static::viewTargetLabel($s->view_column_type, $s->view_column_target_id, $table) . (intval($s->sort) < 0 ? ' ↓' : ' ↑'))->all()),
                ];
            }
        }
        foreach (\Exceedone\Exment\Model\CustomRelation::query()->get() as $relation) {
            $parent = CustomTable::getEloquent($relation->parent_custom_table_id);
            $child = CustomTable::getEloquent($relation->child_custom_table_id);
            if (isset($parent, $child)) {
                $data['relations'][$parent->table_name . ' > ' . $child->table_name] = ['type' => intval($relation->relation_type) === \Exceedone\Exment\Enums\RelationType::MANY_TO_MANY ? 'n:n' : '1:n'];
            }
        }
        foreach (Workflow::query()->orderBy('id')->get() as $workflow) {
            $statuses = ['start' => strval($workflow->start_status_name)];
            foreach ($workflow->workflow_statuses()->orderBy('order')->get() as $status) {
                $statuses[strval($status->id)] = strval($status->status_name);
            }
            $moves = [];
            foreach ($workflow->workflow_actions as $action) {
                $from = strval($action->status_from);
                $headers = $action->workflow_condition_headers;
                foreach ((is_iterable($headers) ? $headers : []) as $header) {
                    $to = strval(array_get($header, 'status_to'));
                    $moves[] = ($statuses[$from] ?? $from) . ' → ' . ($statuses[$to] ?? $to) . ' (' . strval($action->action_name) . ')';
                }
            }
            sort($moves);
            $data['workflows'][strval($workflow->workflow_view_name)] = [
                'tables' => implode(', ', $workflow->workflow_tables->map(fn ($t) => optional(CustomTable::getEloquent($t->custom_table_id))->table_name)->filter()->sort()->values()->all()),
                'statuses' => implode(', ', array_values($statuses)),
                'moves' => implode(' / ', $moves),
            ];
        }
        foreach (Notify::query()->orderBy('id')->get() as $notify) {
            $actions = [];
            foreach ((array)($notify->action_settings ?? []) as $setting) {
                $actions[] = static::scalarText(static::mask((array)$setting));
            }
            $tableId = in_array($notify->notify_trigger, \Exceedone\Exment\Enums\NotifyTrigger::CUSTOM_TABLES()) ? intval($notify->target_id) : 0;
            $data['notifies'][strval($notify->suuid ?: $notify->notify_view_name)] = [
                'name' => strval($notify->notify_view_name),
                'trigger' => strval($notify->notify_trigger),
                'table' => $tableId > 0 ? strval(optional(CustomTable::getEloquent($tableId))->table_name) : '',
                'actions' => implode(' / ', $actions),
            ];
        }
        foreach (RoleGroup::query()->orderBy('id')->get() as $group) {
            $permissions = [];
            foreach ($group->role_group_permissions as $permission) {
                $type = strval($permission->role_group_permission_type);
                $target = $type === \Exceedone\Exment\Enums\RoleGroupType::TABLE ? strval(optional(CustomTable::getEloquent($permission->role_group_target_id))->table_name) : $type;
                $list = $permission->permissions;
                $list = array_map('strval', is_array($list) ? $list : stringToArray($list));
                sort($list);
                $permissions[$target] = implode(', ', $list);
            }
            ksort($permissions);
            $data['role_groups'][strval($group->role_group_view_name)] = $permissions;
        }
        $menu = \DB::table(strval(config('admin.database.menu_table', 'admin_menu')))->orderBy('parent_id')->orderBy('order')->orderBy('id')->get(['id', 'parent_id', 'title', 'menu_type']);
        $titles = $menu->pluck('title', 'id');
        foreach ($menu as $row) {
            $path = (intval($row->parent_id) > 0 ? strval($titles[$row->parent_id] ?? '') . ' > ' : '') . strval($row->title);
            $data['menu'][$path] = ['type' => strval($row->menu_type)];
        }
        foreach (Plugin::query()->orderBy('id')->get() as $plugin) {
            $data['plugins'][strval($plugin->plugin_name)] = ['version' => strval($plugin->version), 'active' => boolval($plugin->active_flg)];
        }
        foreach (array_keys(Features::definitions()) as $key) {
            $key = strval($key);
            if (!str_starts_with($key, Features::PLUGIN_PREFIX)) {
                $data['features'][$key] = ['used' => Features::enabled($key)];
            }
        }
        // the secrets were masked where they are read (the settings of the notices, the default of an
        // encrypted column, any array written as text); the names of things (a column "api_key") stay
        return $data;
    }

    /**
     * Keep the contents of the site now, then drop the old ones; the name of the file kept.
     */
    public static function keep(?string $by = null): string
    {
        $name = now()->format('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.json';
        static::disk()->put(static::DIR . '/' . $name, strval(json_encode(static::snapshot($by), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)));
        static::prune();
        return $name;
    }

    /**
     * The newest KEEP_COUNT, none older than KEEP_DAYS (whichever leaves fewer).
     */
    public static function prune(): void
    {
        $limit = now()->subDays(static::KEEP_DAYS)->format('Ymd-His');
        foreach (array_values(static::names()) as $i => $name) {
            if ($i >= static::KEEP_COUNT || substr($name, 0, 15) < $limit) {
                static::disk()->delete(static::DIR . '/' . $name);
            }
        }
    }

    /**
     * The files kept, the newest first.
     *
     * @return string[]
     */
    public static function names(): array
    {
        $names = [];
        foreach (static::disk()->files(static::DIR) as $path) {
            $name = basename($path);
            if (static::validName($name)) {
                $names[] = $name;
            }
        }
        rsort($names, SORT_STRING);
        return $names;
    }

    /**
     * The files kept with when and by whom, for the page.
     *
     * @return array<int, array{name: string, at: string, by: string}>
     */
    public static function list(): array
    {
        $out = [];
        foreach (static::names() as $name) {
            $meta = (array)(static::load($name)['meta'] ?? []);
            $out[] = ['name' => $name, 'at' => strval($meta['at'] ?? ''), 'by' => strval($meta['by'] ?? '')];
        }
        return $out;
    }

    public static function validName(string $name): bool
    {
        return preg_match('/\A\d{8}-\d{6}-[0-9a-f]{8}\.json\z/', $name) === 1;
    }

    /**
     * The contents of a file kept (null: no such file, or not one of ours).
     *
     * @return array<string, mixed>|null
     */
    public static function load(string $name): ?array
    {
        if (!static::validName($name) || !static::disk()->exists(static::DIR . '/' . $name)) {
            return null;
        }
        $data = json_decode(strval(static::disk()->get(static::DIR . '/' . $name)), true);
        return is_array($data) ? $data : null;
    }

    // ------------------------------------------------------------------ what changed

    /**
     * What changed from $before to $after: for each part, the things added, removed and changed
     * (field by field).
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array<int, array{change: string, key: string, field: string, before: string, after: string}>>
     */
    public static function diff(array $before, array $after): array
    {
        $out = [];
        foreach (static::PARTS as $part) {
            $old = (array)($before[$part] ?? []);
            $new = (array)($after[$part] ?? []);
            $rows = [];
            foreach ($new as $key => $value) {
                if (!array_key_exists($key, $old)) {
                    $rows[] = ['change' => 'added', 'key' => strval($key), 'field' => '', 'before' => '', 'after' => static::text($value)];
                    continue;
                }
                $was = $old[$key];
                if (is_array($value) && is_array($was)) {
                    foreach (array_unique(array_merge(array_keys($was), array_keys($value))) as $field) {
                        $a = static::text($was[$field] ?? '');
                        $b = static::text($value[$field] ?? '');
                        if ($a !== $b) {
                            $rows[] = ['change' => 'changed', 'key' => strval($key), 'field' => strval($field), 'before' => $a, 'after' => $b];
                        }
                    }
                } elseif (static::text($was) !== static::text($value)) {
                    $rows[] = ['change' => 'changed', 'key' => strval($key), 'field' => '', 'before' => static::text($was), 'after' => static::text($value)];
                }
            }
            foreach ($old as $key => $value) {
                if (!array_key_exists($key, $new)) {
                    $rows[] = ['change' => 'removed', 'key' => strval($key), 'field' => '', 'before' => static::text($value), 'after' => ''];
                }
            }
            $out[$part] = $rows;
        }
        return $out;
    }

    /**
     * @param mixed $value
     */
    protected static function text($value): string
    {
        if (is_bool($value)) {
            return $value ? '✓' : '';
        }
        if (is_array($value)) {
            return strval(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        return strval($value);
    }

    /**
     * The changes as Markdown.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public static function diffMarkdown(array $before, array $after): string
    {
        $diff = static::diff($before, $after);
        $out = ['# ' . static::cell(exmtrans('design_document.diff_title')), ''];
        $out[] = '| | |';
        $out[] = '|---|---|';
        $out[] = '| ' . exmtrans('design_document.diff_before') . ' | ' . static::cell(static::describe($before)) . ' |';
        $out[] = '| ' . exmtrans('design_document.diff_after') . ' | ' . static::cell(static::describe($after)) . ' |';
        $out[] = '';
        $total = 0;
        foreach ($diff as $part => $rows) {
            if (!$rows) {
                continue;
            }
            $total += count($rows);
            $out[] = '## ' . exmtrans('design_document.diff_parts.' . $part) . ' (' . count($rows) . ')';
            $out[] = '';
            $out[] = '| ' . implode(' | ', [exmtrans('design_document.diff_change'), exmtrans('design_document.diff_key'), exmtrans('design_document.diff_field'), exmtrans('design_document.diff_before'), exmtrans('design_document.diff_after')]) . ' |';
            $out[] = '|---|---|---|---|---|';
            foreach ($rows as $row) {
                $out[] = '| ' . implode(' | ', [exmtrans('design_document.diff_changes.' . $row['change']), static::cell($row['key']), static::cell($row['field']), static::cell($row['before']), static::cell($row['after'])]) . ' |';
            }
            $out[] = '';
        }
        if ($total === 0) {
            $out[] = exmtrans('design_document.diff_none');
            $out[] = '';
        }
        return implode("\n", $out);
    }

    /**
     * The changes as an Excel book: a sheet per part that changed. The path of the file.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public static function diffXlsx(array $before, array $after, ?string $path = null): string
    {
        $sheets = [exmtrans('design_document.diff_title') => [['', ''], [
            [exmtrans('design_document.diff_before'), static::describe($before)],
            [exmtrans('design_document.diff_after'), static::describe($after)],
        ]]];
        foreach (static::diff($before, $after) as $part => $rows) {
            if (!$rows) {
                continue;
            }
            $sheets[exmtrans('design_document.diff_parts.' . $part)] = [
                [exmtrans('design_document.diff_change'), exmtrans('design_document.diff_key'), exmtrans('design_document.diff_field'), exmtrans('design_document.diff_before'), exmtrans('design_document.diff_after')],
                array_map(fn ($r) => [exmtrans('design_document.diff_changes.' . $r['change']), $r['key'], $r['field'], $r['before'], $r['after']], $rows),
            ];
        }
        return DesignDocumentSheets::write($sheets, $path);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected static function describe(array $data): string
    {
        $meta = (array)($data['meta'] ?? []);
        return trim(strval($meta['at'] ?? '') . ' ' . strval($meta['by'] ?? '') . ' (' . strval($meta['site'] ?? '') . ', ' . strval($meta['version'] ?? '') . ')');
    }
}
