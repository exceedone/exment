<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;

/**
 * The design document of the site (ISS02953, PR 1: Markdown): what the site is made of, for a
 * handover, an audit or before a rebuild. Settings only, never the data. Secrets are never written:
 * every value of a key that names a password, a secret, a token, a key or a webhook is masked
 * (mask()), and the default value of an encrypted column too.
 *
 * The system administrators make it, from the page (DesignDocumentController) or the command
 * (exment:design-doc), while the feature is on.
 */
class DesignDocument
{
    public const FEATURE = 'design_document';

    /** what a masked value is written as */
    public const MASKED = '***';

    /**
     * The parts of the document; the tables are always there.
     */
    public const SECTIONS = ['tables', 'forms', 'views', 'workflows', 'notifies', 'role_groups', 'menu', 'plugins', 'features'];

    /**
     * Whether the feature is used.
     */
    public static function enabled(): bool
    {
        return Features::enabled(static::FEATURE);
    }

    /**
     * The Markdown of the document.
     *
     * @param string[]|null $tableNames only these tables (and their forms, views, notices), null: all
     * @param string[]|null $sections the parts (SECTIONS), null: all
     */
    public static function markdown(?array $tableNames = null, ?array $sections = null, ?string $by = null): string
    {
        $sections = $sections === null ? static::SECTIONS : array_values(array_intersect(static::SECTIONS, $sections));
        $tables = static::tables($tableNames);
        $out = [];
        $out[] = '# ' . static::cell(exmtrans('design_document.title')) . ' — ' . static::cell(strval(System::site_name()));
        $out[] = '';
        $out[] = '| | |';
        $out[] = '|---|---|';
        $out[] = '| ' . exmtrans('design_document.cover_site') . ' | ' . static::cell(strval(System::site_name())) . ' |';
        $out[] = '| ' . exmtrans('design_document.cover_version') . ' | ' . static::cell(strval(\Exment::getExmentCurrentVersion())) . ' |';
        $out[] = '| ' . exmtrans('design_document.cover_at') . ' | ' . now()->format('Y-m-d H:i') . ' |';
        $out[] = '| ' . exmtrans('design_document.cover_by') . ' | ' . static::cell(strval($by ?? '')) . ' |';
        $out[] = '| ' . exmtrans('design_document.cover_scope') . ' | ' . static::cell($tableNames === null ? exmtrans('design_document.scope_all') : implode(', ', $tables->pluck('table_name')->all())) . ' |';
        $out[] = '';
        $out[] = '> ' . exmtrans('design_document.secrets_note');
        $out[] = '';

        $parts = [
            'tables' => fn () => static::tablesPart($tables),
            'forms' => fn () => static::formsPart($tables),
            'views' => fn () => static::viewsPart($tables),
            'workflows' => fn () => static::workflowsPart($tables, $tableNames === null),
            'notifies' => fn () => static::notifiesPart($tables, $tableNames === null),
            'role_groups' => fn () => static::roleGroupsPart($tables),
            'menu' => fn () => static::menuPart(),
            'plugins' => fn () => static::pluginsPart(),
            'features' => fn () => static::featuresPart(),
        ];
        foreach ($sections as $section) {
            $out[] = '## ' . exmtrans('design_document.sections.' . $section);
            $out[] = '';
            try {
                foreach ($parts[$section]() as $line) {
                    $out[] = $line;
                }
            } catch (\Throwable $e) {
                // one part that cannot be read does not stop the others
                \Log::warning('design document: a part could not be made', ['section' => $section, 'exception' => $e]);
                $out[] = '> ' . exmtrans('design_document.part_failed');
            }
            $out[] = '';
        }
        return implode("\n", $out) . "\n";
    }

    /**
     * The tables of the document: the custom tables (not the system ones, but users and
     * organizations), all or those named.
     *
     * @param string[]|null $tableNames
     * @return \Illuminate\Support\Collection<int, CustomTable>
     */
    public static function tables(?array $tableNames = null): \Illuminate\Support\Collection
    {
        $query = CustomTable::query()->orderBy('order')->orderBy('id');
        if ($tableNames !== null) {
            $query->whereIn('table_name', $tableNames);
        }
        return $query->get()->values();
    }

    // ------------------------------------------------------------------ the parts

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return string[]
     */
    protected static function tablesPart(\Illuminate\Support\Collection $tables): array
    {
        $out = [];
        // the relations, as a figure (Mermaid)
        $ids = $tables->pluck('id')->all();
        $relations = \Exceedone\Exment\Model\CustomRelation::query()
            ->where(fn ($q) => $q->whereIn('parent_custom_table_id', $ids)->orWhereIn('child_custom_table_id', $ids))->get();
        if ($relations->isNotEmpty()) {
            $out[] = '### ' . exmtrans('design_document.relations');
            $out[] = '';
            $out[] = '```mermaid';
            $out[] = 'erDiagram';
            foreach ($relations as $relation) {
                $parent = CustomTable::getEloquent($relation->parent_custom_table_id);
                $child = CustomTable::getEloquent($relation->child_custom_table_id);
                if (!isset($parent, $child)) {
                    continue;
                }
                $many = intval($relation->relation_type) === \Exceedone\Exment\Enums\RelationType::MANY_TO_MANY;
                $out[] = '    ' . static::mermaidId($parent->table_name) . ($many ? ' }o--o{ ' : ' ||--o{ ') . static::mermaidId($child->table_name)
                    . ' : "' . str_replace('"', "'", $many ? 'n:n' : '1:n') . '"';
            }
            $out[] = '```';
            $out[] = '';
        }
        foreach ($tables as $table) {
            $out[] = '### ' . static::cell($table->table_view_name) . ' (`' . $table->table_name . '`)';
            $out[] = '';
            if (!is_nullorempty($table->description)) {
                $out[] = static::cell(strval($table->description));
                $out[] = '';
            }
            $out[] = '| ' . implode(' | ', [
                exmtrans('design_document.column_name'), exmtrans('design_document.column_view_name'), exmtrans('design_document.column_type'),
                exmtrans('common.required'), exmtrans('custom_column.options.unique'), exmtrans('custom_column.options.index_enabled'), exmtrans('design_document.column_detail'),
            ]) . ' |';
            $out[] = '|---|---|---|---|---|---|---|';
            foreach ($table->custom_columns()->orderBy('order')->orderBy('id')->get() as $column) {
                $out[] = '| ' . implode(' | ', [
                    '`' . $column->column_name . '`',
                    static::cell($column->column_view_name),
                    static::cell(static::columnTypeLabel(strval($column->column_type))),
                    boolval($column->getOption('required')) ? '✓' : '',
                    boolval($column->getOption('unique')) ? '✓' : '',
                    boolval($column->getOption('index_enabled')) ? '✓' : '',
                    static::cell(static::columnDetail($column)),
                ]) . ' |';
            }
            $out[] = '';
        }
        return $out;
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return string[]
     */
    protected static function formsPart(\Illuminate\Support\Collection $tables): array
    {
        $out = [];
        foreach ($tables as $table) {
            foreach ($table->custom_forms as $form) {
                $out[] = '### ' . static::cell($table->table_view_name) . ' — ' . static::cell($form->form_view_name);
                $out[] = '';
                foreach ($form->custom_form_blocks as $block) {
                    if (!boolval($block->available)) {
                        continue;
                    }
                    $out[] = '- ' . static::cell(strval($block->form_block_view_name ?: $table->table_view_name));
                    foreach ($block->custom_form_columns()->orderBy('row_no')->orderBy('column_no')->orderBy('order')->get() as $formColumn) {
                        $out[] = '  - ' . static::cell(static::formColumnLabel($formColumn));
                    }
                }
                $out[] = '';
            }
        }
        return $out ?: ['- ' . exmtrans('design_document.none')];
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return string[]
     */
    protected static function viewsPart(\Illuminate\Support\Collection $tables): array
    {
        $out = [];
        foreach ($tables as $table) {
            foreach ($table->custom_views as $view) {
                $out[] = '### ' . static::cell($table->table_view_name) . ' — ' . static::cell($view->view_view_name);
                $out[] = '';
                $columns = $view->custom_view_columns->map(fn ($c) => static::viewTargetLabel($c->view_column_type, $c->view_column_target_id, $table))->filter()->all();
                $filters = $view->custom_view_filters->map(fn ($f) => static::viewTargetLabel($f->view_column_type, $f->view_column_target_id, $table) . ' ' . strval(\Exceedone\Exment\Enums\FilterOption::getFilterOptionText($f->view_filter_condition) ?? $f->view_filter_condition) . (is_nullorempty($f->view_filter_condition_value_text) ? '' : ' ' . static::scalarText($f->view_filter_condition_value_text)))->all();
                $sorts = $view->custom_view_sorts->map(fn ($s) => static::viewTargetLabel($s->view_column_type, $s->view_column_target_id, $table) . (intval($s->sort) < 0 ? ' ↓' : ' ↑'))->all();
                $summaries = $view->custom_view_summaries->map(fn ($s) => static::viewTargetLabel($s->view_column_type, $s->view_column_target_id, $table) . ' (' . strval($s->view_summary_condition) . ')')->all();
                $out[] = '- ' . exmtrans('design_document.view_columns') . ': ' . static::cell(implode(', ', $columns));
                if ($filters) {
                    $out[] = '- ' . exmtrans('design_document.view_filters') . ': ' . static::cell(implode(' / ', $filters));
                }
                if ($sorts) {
                    $out[] = '- ' . exmtrans('design_document.view_sorts') . ': ' . static::cell(implode(', ', $sorts));
                }
                if ($summaries) {
                    $out[] = '- ' . exmtrans('design_document.view_summaries') . ': ' . static::cell(implode(', ', $summaries));
                }
                $out[] = '';
            }
        }
        return $out ?: ['- ' . exmtrans('design_document.none')];
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return string[]
     */
    protected static function workflowsPart(\Illuminate\Support\Collection $tables, bool $all): array
    {
        $out = [];
        $tableIds = $tables->pluck('id')->all();
        foreach (Workflow::query()->orderBy('id')->get() as $workflow) {
            $used = $workflow->workflow_tables->pluck('custom_table_id')->map('intval')->all();
            if (!$all && !array_intersect($used, $tableIds)) {
                continue;
            }
            $out[] = '### ' . static::cell($workflow->workflow_view_name);
            $out[] = '';
            $names = $workflow->workflow_tables->map(fn ($t) => optional(CustomTable::getEloquent($t->custom_table_id))->table_view_name)->filter()->all();
            $out[] = '- ' . exmtrans('design_document.workflow_tables') . ': ' . static::cell(implode(', ', $names));
            $statuses = ['start' => strval($workflow->start_status_name)];
            foreach ($workflow->workflow_statuses()->orderBy('order')->get() as $status) {
                $statuses[strval($status->id)] = strval($status->status_name);
            }
            $out[] = '';
            $out[] = '```mermaid';
            $out[] = 'stateDiagram-v2';
            $out[] = '    [*] --> s_start';
            foreach ($statuses as $id => $name) {
                $out[] = '    s_' . $id . ' : ' . static::mermaidText($name);
            }
            foreach ($workflow->workflow_actions as $action) {
                $from = strval($action->status_from);
                $headers = $action->workflow_condition_headers;
                foreach ((is_iterable($headers) ? $headers : []) as $header) {
                    $to = strval(array_get($header, 'status_to'));
                    if (isset($statuses[$from], $statuses[$to])) {
                        $out[] = '    s_' . $from . ' --> s_' . $to . ' : ' . static::mermaidText(strval($action->action_name));
                    }
                }
            }
            $out[] = '```';
            $out[] = '';
        }
        return $out ?: ['- ' . exmtrans('design_document.none')];
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return string[]
     */
    protected static function notifiesPart(\Illuminate\Support\Collection $tables, bool $all): array
    {
        $out = [];
        $tableIds = $tables->pluck('id')->map('intval')->all();
        $out[] = '| ' . implode(' | ', [exmtrans('design_document.notify_name'), exmtrans('design_document.notify_trigger'), exmtrans('design_document.notify_target'), exmtrans('design_document.notify_actions')]) . ' |';
        $out[] = '|---|---|---|---|';
        $count = 0;
        foreach (Notify::query()->orderBy('id')->get() as $notify) {
            // the table of a notice on the data (a notice of a workflow has the workflow as its target)
            $tableId = in_array($notify->notify_trigger, \Exceedone\Exment\Enums\NotifyTrigger::CUSTOM_TABLES()) ? intval($notify->target_id) : 0;
            if (!$all && $tableId > 0 && !in_array($tableId, $tableIds, true)) {
                continue;
            }
            $actions = [];
            foreach ((array)($notify->action_settings ?? []) as $setting) {
                $actions[] = static::scalarText(static::mask((array)$setting));
            }
            $target = $tableId > 0 ? optional(CustomTable::getEloquent($tableId))->table_view_name : '';
            $out[] = '| ' . implode(' | ', [static::cell($notify->notify_view_name), static::cell(strval($notify->notify_trigger)), static::cell(strval($target)), static::cell(implode(' / ', $actions))]) . ' |';
            $count++;
        }
        return $count ? $out : ['- ' . exmtrans('design_document.none')];
    }

    /**
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return string[]
     */
    protected static function roleGroupsPart(\Illuminate\Support\Collection $tables): array
    {
        $out = [];
        $tableIds = $tables->pluck('id')->map('intval')->all();
        foreach (RoleGroup::query()->orderBy('id')->get() as $group) {
            $out[] = '### ' . static::cell($group->role_group_view_name);
            $out[] = '';
            $members = $group->role_group_user_organizations;
            $out[] = '- ' . exmtrans('design_document.role_members', ['users' => $members->where('role_group_user_org_type', 'user')->count(), 'organizations' => $members->where('role_group_user_org_type', 'organization')->count()]);
            $out[] = '';
            $out[] = '| ' . exmtrans('design_document.role_target') . ' | ' . exmtrans('design_document.role_permissions') . ' |';
            $out[] = '|---|---|';
            foreach ($group->role_group_permissions as $permission) {
                $type = strval($permission->role_group_permission_type);
                $target = $type;
                if ($type === \Exceedone\Exment\Enums\RoleGroupType::TABLE) {
                    if (!in_array(intval($permission->role_group_target_id), $tableIds, true)) {
                        continue;
                    }
                    $target = strval(optional(CustomTable::getEloquent($permission->role_group_target_id))->table_view_name);
                }
                $permissions = $permission->permissions;
                $out[] = '| ' . static::cell($target) . ' | ' . static::cell(implode(', ', array_map('strval', is_array($permissions) ? $permissions : stringToArray($permissions)))) . ' |';
            }
            $out[] = '';
        }
        return $out ?: ['- ' . exmtrans('design_document.none')];
    }

    /**
     * @return string[]
     */
    protected static function menuPart(): array
    {
        $rows = \DB::table(strval(config('admin.database.menu_table', 'admin_menu')))->orderBy('parent_id')->orderBy('order')->orderBy('id')->get(['id', 'parent_id', 'title', 'menu_type', 'menu_name']);
        $children = $rows->groupBy('parent_id');
        $out = [];
        $walk = function ($parent, int $depth) use (&$walk, &$out, $children) {
            foreach ($children->get($parent, collect()) as $row) {
                $out[] = str_repeat('  ', $depth) . '- ' . static::cell(strval($row->title)) . ' (' . static::cell(strval($row->menu_type)) . ')';
                if ($depth < 5) {
                    $walk($row->id, $depth + 1);
                }
            }
        };
        $walk(0, 0);
        return $out ?: ['- ' . exmtrans('design_document.none')];
    }

    /**
     * @return string[]
     */
    protected static function pluginsPart(): array
    {
        $out = ['| ' . exmtrans('design_document.plugin_name') . ' | ' . exmtrans('design_document.plugin_version') . ' | ' . exmtrans('design_document.plugin_types') . ' | ' . exmtrans('design_document.plugin_active') . ' |', '|---|---|---|---|'];
        $plugins = Plugin::query()->orderBy('id')->get();
        foreach ($plugins as $plugin) {
            // the options of a plugin can hold its secrets: never written
            $types = $plugin->plugin_types;
            $out[] = '| ' . implode(' | ', [
                static::cell(strval($plugin->plugin_view_name ?: $plugin->plugin_name)),
                static::cell(strval($plugin->version)),
                static::cell(is_array($types) ? implode(', ', array_map('strval', $types)) : strval($types)),
                boolval($plugin->active_flg) ? '✓' : '',
            ]) . ' |';
        }
        return $plugins->isEmpty() ? ['- ' . exmtrans('design_document.none')] : $out;
    }

    /**
     * @return string[]
     */
    protected static function featuresPart(): array
    {
        $out = ['| ' . exmtrans('design_document.feature_name') . ' | ' . exmtrans('design_document.feature_used') . ' |', '|---|---|'];
        foreach (Features::definitions() as $key => $definition) {
            $key = strval($key);
            if (str_starts_with($key, Features::PLUGIN_PREFIX)) {
                continue;
            }
            $label = array_get($definition, 'label');
            $out[] = '| ' . static::cell(is_string($label) && $label !== '' ? strval(trans($label)) : $key) . ' (`' . $key . '`) | ' . (Features::enabled($key) ? '✓' : '') . ' |';
        }
        return $out;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * A copy of the settings with every secret masked: the value of a key that names a password, a
     * secret, a token, a key, a webhook, a credential or a private thing, at any depth.
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    public static function mask(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && static::secretKey($key)) {
                $out[$key] = is_nullorempty($value) ? $value : static::MASKED;
            } elseif (is_array($value)) {
                $out[$key] = static::mask($value);
            } elseif (is_string($value) && static::secretValue($value)) {
                $out[$key] = static::MASKED;
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Whether a key names a secret.
     */
    public static function secretKey(string $key): bool
    {
        return preg_match('/pass(word)?|secret|token|api_?key|access_?key|private|credential|webhook|hook_url|_key$|^key$/i', $key) === 1;
    }

    /**
     * Whether a value looks like a secret whatever its key: an address of a webhook, or a key of
     * Exment's API.
     */
    protected static function secretValue(string $value): bool
    {
        return preg_match('#https?://[^\s]*(hooks?|webhook|workflows?/|logic\.azure\.com|/services/T)#i', $value) === 1
            || preg_match('/^exk_[A-Za-z0-9_\-]{8,}/', $value) === 1;
    }

    /**
     * The details of a column for the table: the choices, the formula, the table it refers to, the
     * default value (masked for an encrypted column), encrypted.
     */
    protected static function columnDetail(CustomColumn $column): string
    {
        $parts = [];
        $options = (array)($column->options ?? []);
        $encrypted = false;
        try {
            $encrypted = EncryptedColumns::isEncrypted($column);
        } catch (\Throwable $e) {
            $encrypted = boolval(array_get($options, 'encrypted'));
        }
        if ($encrypted) {
            $parts[] = exmtrans('design_document.encrypted');
        }
        foreach (['select_item', 'select_item_valtext'] as $key) {
            $items = array_get($options, $key);
            if (!is_nullorempty($items)) {
                $list = is_array($items) ? $items : preg_split('/\r\n|\r|\n|,/', strval($items));
                $parts[] = exmtrans('design_document.choices') . ': ' . implode(', ', array_filter(array_map('trim', array_map('strval', (array)$list))));
            }
        }
        $formula = array_get($options, 'calc_formula');
        if (!is_nullorempty($formula)) {
            $parts[] = exmtrans('design_document.formula') . ': ' . static::scalarText($formula);
        }
        $target = array_get($options, 'select_target_table');
        if (!is_nullorempty($target)) {
            $parts[] = exmtrans('design_document.refers_to') . ': ' . strval(optional(CustomTable::getEloquent($target))->table_view_name ?? $target);
        }
        $default = array_get($options, 'default');
        if (!is_nullorempty($default)) {
            $parts[] = exmtrans('design_document.default') . ': ' . ($encrypted ? static::MASKED : static::scalarText($default));
        }
        return implode(' / ', $parts);
    }

    protected static function columnTypeLabel(string $type): string
    {
        $key = 'custom_column.column_type_options.' . $type;
        $label = exmtrans($key);
        return $label === $key || str_ends_with(strval($label), $key) ? $type : $label . ' (' . $type . ')';
    }

    /**
     * @param mixed $formColumn
     */
    protected static function formColumnLabel($formColumn): string
    {
        $type = intval($formColumn->form_column_type);
        if ($type === \Exceedone\Exment\Enums\FormColumnType::COLUMN) {
            $column = CustomColumn::getEloquent($formColumn->form_column_target_id);
            $label = isset($column) ? $column->column_view_name . ' (`' . $column->column_name . '`)' : strval($formColumn->form_column_target_id);
            if (boolval(array_get($formColumn->options, 'view_only'))) {
                $label .= ' — ' . exmtrans('design_document.view_only');
            }
            return $label;
        }
        // headers, texts, HTML, images: their kind and their text (not the HTML)
        $text = strip_tags(strval(array_get($formColumn->options, 'text', '')));
        return exmtrans('design_document.form_other', ['type' => strval($formColumn->form_column_target_id)]) . ($text === '' ? '' : ': ' . mb_strimwidth($text, 0, 80, '…'));
    }

    /**
     * The name of what a column of a view points at.
     *
     * @param mixed $type
     * @param mixed $targetId
     */
    protected static function viewTargetLabel($type, $targetId, CustomTable $table): string
    {
        if (strval($type) === strval(\Exceedone\Exment\Enums\ConditionType::COLUMN)) {
            $column = CustomColumn::getEloquent($targetId);
            return isset($column) ? strval($column->column_view_name) : strval($targetId);
        }
        // a column of the system (id, created at...): its name on the screens
        if (strval($type) === strval(\Exceedone\Exment\Enums\ConditionType::SYSTEM)) {
            $enum = \Exceedone\Exment\Enums\SystemColumn::getEnum($targetId);
            if (isset($enum)) {
                $key = 'common.' . $enum->getValue();
                $label = exmtrans($key);
                return $label === $key || str_ends_with(strval($label), $key) ? strval($enum->getValue()) : strval($label);
            }
        }
        return strval($targetId);
    }

    /**
     * A value for one line: an array as JSON (masked), anything else as text.
     *
     * @param mixed $value
     */
    protected static function scalarText($value): string
    {
        if (is_array($value) || is_object($value)) {
            return strval(json_encode(static::mask((array)$value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        return strval($value);
    }

    /**
     * Text for a cell of a Markdown table: one line, the pipes escaped.
     *
     * @param mixed $value
     */
    protected static function cell($value): string
    {
        $text = preg_replace('/\s*[\r\n]+\s*/', ' ', strval($value)) ?? '';
        return str_replace('|', '\\|', $text);
    }

    protected static function mermaidId(string $name): string
    {
        return 't_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name);
    }

    protected static function mermaidText(string $text): string
    {
        return str_replace(['"', ':', "\n", "\r", ';'], ["'", ' ', ' ', ' ', ' '], $text);
    }

    /**
     * Write that the document was made, in the operation log (who, which tables, which parts).
     *
     * @param string[]|null $tableNames
     * @param string[]|null $sections
     */
    public static function log(?array $tableNames, ?array $sections, ?int $userId, string $format = 'md'): void
    {
        $detail = ['tables' => $tableNames ?? 'all', 'sections' => $sections ?? 'all', 'format' => $format];
        \Log::info('[design document]', $detail);
        try {
            $request = app()->runningInConsole() ? null : request();
            \ExmentAdminCore\Admin\Auth\Database\OperationLog::create([
                'user_id' => intval($userId ?? 0),
                'path' => 'design_document',
                'method' => isset($request) ? substr($request->method(), 0, 10) : 'CLI',
                'ip' => isset($request) ? strval(\Exceedone\Exment\Services\LogManagement\LogPrivacy::ip($request->getClientIp())) : '127.0.0.1',
                'input' => json_encode($detail, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            // the log file has it
        }
    }
}
