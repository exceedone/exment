<?php

namespace Exceedone\Exment\Services\SiteSpec;

use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\Features;

/**
 * The design document of the site (ISS02953): what the site is made of, read from its settings
 * (tables and columns, relations, forms, views, workflows, notifies, permissions, menus,
 * plugins, Feature management and the system settings), for a handover, an audit or a check
 * before a change. Nothing secret is in it: the values of passwords, keys and tokens are not
 * read (only whether they are set), and a URL of a webhook keeps only its host.
 *
 * Each part is read on its own: a part that cannot be read says so, and the others are there.
 */
class SiteSpec
{
    /** The sections, in their order. */
    public const SECTIONS = ['tables', 'relations', 'forms', 'views', 'workflows', 'notifies', 'permissions', 'menus', 'plugins', 'features', 'settings'];

    /** The words in the name of a setting that tell a secret (its value is never read). */
    public const SECRET_WORDS = ['password', 'secret', 'token', 'key', 'private', 'credential'];

    /** The settings that hold webhooks (name => url, ...): only their names and hosts are shown. */
    public const WEBHOOK_SETTINGS = ['automation_webhooks'];

    /**
     * The document: its cover, and the sections asked for (all; tables only; the tables given).
     *
     * @param string[]|null $tableNames the tables (null: every table of the site)
     * @param string[]|null $sections the sections (null: all)
     * @return array<string, mixed>
     */
    public static function build(?array $tableNames = null, ?array $sections = null): array
    {
        $sections = $sections ?? static::SECTIONS;
        $tables = static::tables($tableNames);
        $user = \Exment::user();
        $out = [
            'cover' => [
                'site_name' => strval(System::site_name()),
                // composer.lock only (no question to packagist)
                'version' => strval(\Exment::getVersionFromComposerLock() ?? ''),
                'at' => now()->format('Y-m-d H:i'),
                'by' => isset($user) ? strval($user->user_name) : '',
                'tables' => count($tables),
            ],
            'sections' => [],
        ];
        foreach (static::SECTIONS as $section) {
            if (!in_array($section, $sections, true)) {
                continue;
            }
            try {
                $out['sections'][$section] = static::{'section' . ucfirst($section)}($tables);
            } catch (\Throwable $e) {
                \Log::warning('[Exment] the design document, ' . $section . ': ' . $e->getMessage());
                $out['sections'][$section] = ['error' => true];
            }
        }
        return $out;
    }

    /**
     * The custom tables of the document (the system tables user and organization are not).
     *
     * @param string[]|null $names
     * @return \Illuminate\Support\Collection<int, CustomTable>
     */
    public static function tables(?array $names = null)
    {
        $query = CustomTable::query()->where('system_flg', '<>', 1)->orderBy('order')->orderBy('id');
        if (is_array($names)) {
            $query->whereIn('table_name', $names);
        }
        return $query->get();
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<int, array<string, mixed>>
     */
    protected static function sectionTables($tables): array
    {
        $out = [];
        foreach ($tables as $table) {
            $columns = [];
            foreach (CustomColumn::query()->where('custom_table_id', $table->id)->orderBy('order')->orderBy('id')->get() as $column) {
                $columns[] = static::column($column);
            }
            $out[] = [
                'name' => strval($table->table_name),
                'label' => strval($table->table_view_name),
                'description' => strval($table->description ?? ''),
                'columns' => $columns,
            ];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    protected static function column(CustomColumn $column): array
    {
        $options = (array) ($column->options ?? []);
        $type = strval($column->column_type);
        $choices = '';
        if (isset($options['select_item_valtext'])) {
            $choices = static::text($options['select_item_valtext']);
        } elseif (isset($options['select_item'])) {
            $choices = static::text($options['select_item']);
        } elseif (isset($options['select_target_table'])) {
            $target = CustomTable::getEloquent($options['select_target_table']);
            $choices = $target instanceof CustomTable ? strval($target->table_view_name) . ' (' . $target->table_name . ')' : '';
        }
        return [
            'name' => strval($column->column_name),
            'label' => strval($column->column_view_name),
            'type' => $type,
            'type_label' => static::typeLabel($type),
            'required' => boolval($options['required'] ?? false),
            'unique' => boolval($options['unique'] ?? false),
            'index' => boolval($options['index_enabled'] ?? false),
            'multiple' => boolval($options['multiple_enabled'] ?? false),
            'choices' => $choices,
            'formula' => static::text($options['calc_formula'] ?? ''),
            'encrypted' => boolval($options['encrypted'] ?? false),
            'description' => static::text($column->description ?? ''),
        ];
    }

    /** A value of a setting as one line of text (a list joined, anything else as JSON). */
    protected static function text(mixed $value): string
    {
        if (is_null($value)) {
            return '';
        }
        if (is_scalar($value)) {
            return str_replace(["\r\n", "\n", "\r"], ' / ', strval($value));
        }
        if (is_array($value) && array_is_list($value) && count(array_filter($value, fn ($v) => !is_scalar($v))) === 0) {
            return implode(' / ', array_map('strval', $value));
        }
        return strval(json_encode($value, JSON_UNESCAPED_UNICODE));
    }

    protected static function typeLabel(string $type): string
    {
        $label = exmtrans('custom_column.column_type_options.' . $type);
        return is_string($label) && !str_starts_with($label, 'exment::') ? $label : $type;
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<string, mixed>
     */
    protected static function sectionRelations($tables): array
    {
        $ids = $tables->pluck('id')->all();
        $rows = [];
        foreach (CustomRelation::query()->get() as $relation) {
            if (!in_array($relation->parent_custom_table_id, $ids) && !in_array($relation->child_custom_table_id, $ids)) {
                continue;
            }
            $parent = CustomTable::getEloquent($relation->parent_custom_table_id);
            $child = CustomTable::getEloquent($relation->child_custom_table_id);
            if (!isset($parent, $child)) {
                continue;
            }
            $rows[] = [
                'parent' => strval($parent->table_name), 'parent_label' => strval($parent->table_view_name),
                'child' => strval($child->table_name), 'child_label' => strval($child->table_view_name),
                'type' => intval($relation->relation_type) === RelationType::MANY_TO_MANY ? 'many_to_many' : 'one_to_many',
            ];
        }
        // the columns that select another table: also a link between tables
        $links = [];
        foreach ($tables as $table) {
            foreach (CustomColumn::query()->where('custom_table_id', $table->id)->get() as $column) {
                $target = $column->getOption('select_target_table');
                if (!isset($target)) {
                    continue;
                }
                $to = CustomTable::getEloquent($target);
                if ($to instanceof CustomTable) {
                    $links[] = ['from' => strval($table->table_name), 'column' => strval($column->column_name), 'to' => strval($to->table_name)];
                }
            }
        }
        return ['relations' => $rows, 'links' => $links];
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<int, array<string, mixed>>
     */
    protected static function sectionForms($tables): array
    {
        $out = [];
        foreach ($tables as $table) {
            foreach (CustomForm::query()->where('custom_table_id', $table->id)->orderBy('id')->get() as $form) {
                $blocks = [];
                foreach ($form->custom_form_blocks()->orderBy('id')->get() as $block) {
                    $items = [];
                    foreach ($block->custom_form_columns()->orderBy('row_no')->orderBy('column_no')->orderBy('order')->get() as $formColumn) {
                        $column = isset($formColumn->form_column_target_id) && intval($formColumn->form_column_type) === 0 ? CustomColumn::getEloquent($formColumn->form_column_target_id) : null;
                        $items[] = $column instanceof CustomColumn ? strval($column->column_view_name) . ' (' . $column->column_name . ')' : '(' . strval(exmtrans('site_spec.form_other')) . ')';
                    }
                    $target = CustomTable::getEloquent($block->form_block_target_table_id);
                    $blocks[] = [
                        'label' => strval($block->form_block_view_name ?? ''),
                        'table' => $target instanceof CustomTable ? strval($target->table_view_name) : '',
                        'available' => boolval($block->available ?? true),
                        'items' => $items,
                    ];
                }
                $out[] = ['table' => strval($table->table_view_name), 'name' => strval($form->form_view_name), 'default' => boolval($form->default_flg), 'blocks' => $blocks];
            }
        }
        return $out;
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<int, array<string, mixed>>
     */
    protected static function sectionViews($tables): array
    {
        $out = [];
        foreach ($tables as $table) {
            foreach (CustomView::query()->where('custom_table_id', $table->id)->orderBy('id')->get() as $view) {
                $name = fn ($id) => ($c = CustomColumn::getEloquent($id)) instanceof CustomColumn ? strval($c->column_view_name) : strval($id);
                $out[] = [
                    'table' => strval($table->table_view_name),
                    'name' => strval($view->view_view_name),
                    'kind' => strval(exmtrans('custom_view.custom_view_kind_type_options.' . \Exceedone\Exment\Enums\ViewKindType::getEnum($view->view_kind_type)?->lowerKey())),
                    'default' => boolval($view->default_flg),
                    'columns' => $view->custom_view_columns()->orderBy('order')->get()->map(fn ($c) => $name($c->view_column_target_id))->all(),
                    'filters' => $view->custom_view_filters()->get()->map(fn ($f) => $name($f->view_column_target_id) . ' ' . strval($f->view_filter_condition) . ' ' . strval($f->view_filter_condition_value_text))->all(),
                    'sorts' => $view->custom_view_sorts()->orderBy('priority')->get()->map(fn ($s) => $name($s->view_column_target_id) . (intval($s->sort) === -1 ? ' ↓' : ' ↑'))->all(),
                ];
            }
        }
        return $out;
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<int, array<string, mixed>>
     */
    protected static function sectionWorkflows($tables): array
    {
        $ids = $tables->pluck('id')->all();
        $out = [];
        foreach (Workflow::query()->orderBy('id')->get() as $workflow) {
            $tableIds = $workflow->workflow_tables()->pluck('custom_table_id')->all();
            if (count($tableIds) > 0 && count(array_intersect($tableIds, $ids)) === 0) {
                continue;
            }
            $statuses = [Define::WORKFLOW_START_KEYNAME => strval($workflow->start_status_name)];
            foreach ($workflow->workflow_statuses()->orderBy('order')->get() as $status) {
                $statuses[strval($status->id)] = strval($status->status_name);
            }
            $actions = [];
            foreach (\Exceedone\Exment\Model\WorkflowAction::query()->where('workflow_id', $workflow->id)->orderBy('id')->get() as $action) {
                $to = $action->workflow_condition_headers()->value('status_to');
                $actions[] = [
                    'name' => strval($action->action_name),
                    'from' => $statuses[strval($action->status_from)] ?? strval($action->status_from),
                    'to' => $statuses[strval($to)] ?? strval($to),
                ];
            }
            $out[] = [
                'name' => strval($workflow->workflow_view_name),
                'tables' => CustomTable::query()->whereIn('id', $tableIds)->pluck('table_view_name')->map('strval')->all(),
                'statuses' => array_values($statuses),
                'actions' => $actions,
            ];
        }
        return $out;
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<int, array<string, mixed>>
     */
    protected static function sectionNotifies($tables): array
    {
        $ids = $tables->pluck('id')->all();
        $out = [];
        foreach (Notify::query()->orderBy('id')->get() as $notify) {
            if (isset($notify->target_id) && !in_array($notify->target_id, $ids) && in_array(strval($notify->notify_trigger), ['1', '2', '3'], true)) {
                continue;
            }
            $actions = [];
            foreach ((array) ($notify->action_settings ?? []) as $setting) {
                $setting = (array) $setting;
                $action = strval($setting['notify_action'] ?? '');
                $label = exmtrans('notify.notify_action_options.' . strtolower(strval(\Exceedone\Exment\Enums\NotifyAction::getEnum($action)?->lowerKey())));
                $targets = array_map('strval', (array) ($setting['notify_action_target'] ?? []));
                $url = strval($setting['webhook_url'] ?? '');
                $actions[] = trim((is_string($label) && !str_starts_with($label, 'exment::') ? $label : $action)
                    . (count($targets) > 0 ? ' → ' . implode(', ', $targets) : '')
                    . ($url !== '' ? ' (' . static::hostOf($url) . ')' : ''));
            }
            $table = isset($notify->target_id) ? CustomTable::getEloquent($notify->target_id) : null;
            $trigger = exmtrans('notify.notify_trigger_options.' . strtolower(strval(\Exceedone\Exment\Enums\NotifyTrigger::getEnum($notify->notify_trigger)?->lowerKey())));
            $out[] = [
                'name' => strval($notify->notify_view_name),
                'trigger' => is_string($trigger) && !str_starts_with($trigger, 'exment::') ? $trigger : strval($notify->notify_trigger),
                'table' => $table instanceof CustomTable ? strval($table->table_view_name) : '',
                'active' => boolval($notify->active_flg ?? true),
                'actions' => $actions,
            ];
        }
        return $out;
    }

    /** The host of a URL only: the path and the query of a webhook may be its secret. */
    public static function hostOf(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $host : strval(exmtrans('site_spec.set'));
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<int, array<string, mixed>>
     */
    protected static function sectionPermissions($tables): array
    {
        $ids = $tables->pluck('id')->all();
        $out = [];
        foreach (RoleGroup::query()->orderBy('role_group_order')->orderBy('id')->get() as $group) {
            $system = [];
            $byTable = [];
            foreach ($group->role_group_permissions()->get() as $permission) {
                // the permissions: a list of keys (or keys with a value, as some sites keep them)
                $permissions = (array) ($permission->permissions ?? []);
                $keys = array_map('strval', array_is_list($permissions) ? $permissions : array_keys($permissions));
                $kind = strval($permission->role_group_permission_type) === RoleType::SYSTEM ? 'system' : 'table';
                $labels = array_map(fn ($key) => static::permissionLabel($key, $kind), $keys);
                if (strval($permission->role_group_permission_type) === RoleType::SYSTEM) {
                    $system = array_merge($system, $labels);
                } elseif (strval($permission->role_group_permission_type) === RoleType::TABLE && in_array($permission->role_group_target_id, $ids)) {
                    $table = CustomTable::getEloquent($permission->role_group_target_id);
                    if ($table instanceof CustomTable) {
                        $byTable[strval($table->table_view_name)] = $labels;
                    }
                }
            }
            $out[] = [
                'name' => strval($group->role_group_view_name),
                'members' => \Exceedone\Exment\Model\RoleGroupUserOrganization::query()->where('role_group_id', $group->id)->count(),
                'system' => array_values(array_unique($system)),
                'tables' => $byTable,
            ];
        }
        return $out;
    }

    protected static function permissionLabel(string $key, string $kind): string
    {
        $label = exmtrans('role_group.role_type_option_' . $kind . '.' . $key . '.label');
        return is_string($label) && !str_starts_with($label, 'exment::') ? $label : $key;
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<int, array<string, mixed>>
     */
    protected static function sectionMenus($tables): array
    {
        $menus = Menu::query()->orderBy('order')->orderBy('id')->get(['id', 'parent_id', 'title', 'menu_type', 'uri']);
        $out = [];
        $walk = function ($parentId, int $depth) use (&$walk, $menus, &$out) {
            foreach ($menus->where('parent_id', $parentId) as $menu) {
                $out[] = ['depth' => $depth, 'title' => strval($menu->title), 'type' => strval($menu->menu_type)];
                if ($depth < 5) {
                    $walk($menu->id, $depth + 1);
                }
            }
        };
        $walk(0, 0);
        return $out;
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<int, array<string, mixed>>
     */
    protected static function sectionPlugins($tables): array
    {
        return Plugin::query()->orderBy('plugin_name')->get()->map(fn ($plugin) => [
            'name' => strval($plugin->plugin_view_name), 'version' => strval($plugin->version), 'active' => boolval($plugin->active_flg),
        ])->all();
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<int, array<string, mixed>>
     */
    protected static function sectionFeatures($tables): array
    {
        $out = [];
        foreach (Features::definitions() as $key => $definition) {
            if (!empty($definition['plugin']) || !empty($definition['hidden'])) {
                continue;
            }
            $out[] = ['key' => strval($key), 'label' => Features::label(strval($key)), 'enabled' => Features::enabled(strval($key))];
        }
        return $out;
    }

    /**
     * The system settings: a secret (a password type, a key named as a secret, or one Exment keeps
     * from the demo mode) is "set" or not, never its value.
     *
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<int, array<string, mixed>>
     */
    protected static function sectionSettings($tables): array
    {
        $out = [];
        foreach (Define::SYSTEM_SETTING_NAME_VALUE as $name => $setting) {
            $secret = static::isSecretSetting(strval($name), (array) $setting);
            if (in_array(strval($name), static::WEBHOOK_SETTINGS, true)) {
                $value = static::webhookHosts(\Exceedone\Exment\Model\System::{$name}());
            } elseif ($secret) {
                $raw = \DB::table(\Exceedone\Exment\Enums\SystemTableName::SYSTEM)->where('system_name', $name)->value('system_value');
                $value = is_null($raw) || $raw === '' ? '' : strval(exmtrans('site_spec.set'));
            } else {
                $value = \Exceedone\Exment\Model\System::{$name}();
                $value = is_scalar($value) || is_null($value) ? strval($value) : strval(json_encode($value, JSON_UNESCAPED_UNICODE));
            }
            if ($value === '') {
                continue;
            }
            $out[] = ['name' => strval($name), 'group' => strval($setting['group'] ?? ''), 'value' => mb_strimwidth($value, 0, 200, '…'), 'secret' => $secret];
        }
        return $out;
    }

    /**
     * The webhooks of a setting (name => ['url' => ..., ...]) as "name (host)": not their paths, queries or secrets.
     *
     * @param mixed $value
     */
    public static function webhookHosts($value): string
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        } elseif (is_object($value)) {
            $value = json_decode(strval(json_encode($value)), true);
        }
        if (!is_array($value)) {
            return '';
        }
        $out = [];
        foreach ($value as $name => $destination) {
            $url = is_array($destination) && is_string($destination['url'] ?? null) ? $destination['url'] : '';
            $out[] = strval($name) . ($url !== '' ? ' (' . static::hostOf($url) . ')' : '');
        }
        return implode(', ', $out);
    }

    /** @param array<string, mixed> $setting */
    public static function isSecretSetting(string $name, array $setting): bool
    {
        if (strval($setting['type'] ?? '') === 'password' || in_array($name, DemoMode::SECRET_SYSTEM_KEYS, true)) {
            return true;
        }
        foreach (static::SECRET_WORDS as $word) {
            if (str_contains(strtolower($name), $word)) {
                return true;
            }
        }
        return false;
    }
}
