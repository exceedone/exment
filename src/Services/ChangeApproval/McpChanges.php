<?php

namespace Exceedone\Exment\Services\ChangeApproval;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Services\Mcp\MenuBuilder;
use Exceedone\Exment\Services\Mcp\NotifyBuilder;
use Exceedone\Exment\Services\Mcp\RelationBuilder;
use Exceedone\Exment\Services\Mcp\TableBuilder;
use Exceedone\Exment\Services\Mcp\ToolError;
use Exceedone\Exment\Services\Mcp\ViewBuilder;
use Exceedone\Exment\Services\Mcp\WorkflowBuilder;

/**
 * The changes the tools of MCP make (ISS03149), as change sets: what each tool changes (the items
 * of the set), what it depends on (the fingerprint: when it changed after the draft, the set is in
 * conflict), its plan made again from the request, and the change made when it is approved. The
 * tools only add: a new table, new columns, a new view... never a change of what is there.
 */
class McpChanges
{
    /** The tools that change the settings, and the kind of thing each one makes. */
    public const TOOLS = [
        'create_table' => 'table',
        'add_columns' => 'column',
        'create_view' => 'view',
        'add_menu' => 'menu',
        'add_relation' => 'relation',
        'add_workflow' => 'workflow',
        'add_notify' => 'notify',
    ];

    public static function isTool(string $tool): bool
    {
        return array_key_exists($tool, static::TOOLS);
    }

    /**
     * The plan of a request, made again (as the tool makes it): a ToolError when it cannot be made
     * any more (the table is there now, a column went away...).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function plan(string $tool, array $args): array
    {
        switch ($tool) {
            case 'create_table':
                $plan = TableBuilder::plan($args);
                foreach ($plan['columns'] as $column) {
                    if (isset($column['target'])) {
                        static::table($column['target']);
                    }
                }
                return $plan;
            case 'add_columns':
                return TableBuilder::planColumns(static::table($args['table'] ?? null), $args);
            case 'create_view':
                return ViewBuilder::plan(static::table($args['table'] ?? null), $args);
            case 'add_menu':
                return MenuBuilder::plan(static::table($args['table'] ?? null), $args);
            case 'add_relation':
                return RelationBuilder::plan(static::table($args['parent'] ?? null), static::table($args['child'] ?? null), $args);
            case 'add_workflow':
                return WorkflowBuilder::plan(static::table($args['table'] ?? null), $args);
            case 'add_notify':
                return NotifyBuilder::plan(static::table($args['table'] ?? null), $args);
        }
        throw new ToolError("Unknown change: $tool");
    }

    /**
     * Make the change of a plan (the user: the one who approved it), as the tool would have.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $plan
     * @return array<string, mixed> what was made, with its URL
     */
    public static function apply(string $tool, array $args, array $plan, LoginUser $user): array
    {
        switch ($tool) {
            case 'create_table':
                /** @phpstan-ignore-next-line the plan was made by TableBuilder::plan */
                $table = TableBuilder::create($plan, $user);
                return ['table' => $table->table_name, 'label' => $table->table_view_name, 'url' => admin_urls('data', $table->table_name)];
            case 'add_columns':
                $table = static::table($args['table'] ?? null);
                /** @phpstan-ignore-next-line the plan was made by TableBuilder::planColumns */
                $added = TableBuilder::addColumns($table, $plan, $user);
                return ['table' => $table->table_name, 'columns' => $added, 'url' => admin_urls('column', $table->table_name)];
            case 'create_view':
                $table = static::table($args['table'] ?? null);
                /** @phpstan-ignore-next-line the plan was made by ViewBuilder::plan */
                $view = ViewBuilder::create($table, $plan, $user);
                return ['table' => $table->table_name, 'view' => $view->view_view_name, 'url' => admin_urls('data', $table->table_name) . '?view=' . $view->suuid];
            case 'add_menu':
                $table = static::table($args['table'] ?? null);
                /** @phpstan-ignore-next-line the plan was made by MenuBuilder::plan */
                MenuBuilder::add($table, $plan, $user);
                return ['table' => $table->table_name, 'folder' => $plan['folder'] ?? null, 'url' => admin_urls('data', $table->table_name)];
            case 'add_relation':
                $parent = static::table($args['parent'] ?? null);
                $child = static::table($args['child'] ?? null);
                /** @phpstan-ignore-next-line the plan was made by RelationBuilder::plan */
                RelationBuilder::add($parent, $child, $plan, $user);
                return $plan + ['url' => admin_urls('relation', $parent->table_name)];
            case 'add_workflow':
                $table = static::table($args['table'] ?? null);
                /** @phpstan-ignore-next-line the plan was made by WorkflowBuilder::plan */
                $workflow = WorkflowBuilder::add($table, $plan, $user);
                return ['table' => $table->table_name, 'workflow' => $workflow->workflow_view_name, 'url' => admin_urls('workflow', $workflow->id, 'edit')];
            case 'add_notify':
                $table = static::table($args['table'] ?? null);
                /** @phpstan-ignore-next-line the plan was made by NotifyBuilder::plan */
                $notify = NotifyBuilder::add($table, $plan, $user);
                return ['table' => $table->table_name, 'notify' => $notify->notify_view_name, 'url' => admin_urls('notify', $table->table_name, $notify->id, 'edit')];
        }
        throw new ToolError("Unknown change: $tool");
    }

    /**
     * The items of a plan: one for each thing it makes (all new: nothing before).
     *
     * @param array<string, mixed> $plan
     * @return array<int, array{kind: string, op: string, target: string, table_name: string|null, before: null, after: array<string, mixed>, risk: string}>
     */
    public static function items(string $tool, array $plan): array
    {
        $item = fn (string $kind, string $target, ?string $table, array $after) => ['kind' => $kind, 'op' => 'create', 'target' => mb_substr($target, 0, 300), 'table_name' => $table, 'before' => null, 'after' => $after, 'risk' => 'normal'];
        $table = isset($plan['table']) ? strval($plan['table']) : null;
        $items = [];
        switch ($tool) {
            case 'create_table':
                $items[] = $item('table', strval($table), $table, ['table' => $table, 'label' => $plan['label'] ?? '', 'description' => $plan['description'] ?? '']);
                // no break
            case 'add_columns':
                foreach ((array) ($plan['columns'] ?? []) as $column) {
                    $items[] = $item('column', $table . '.' . strval($column['name'] ?? ''), $table, (array) $column);
                }
                break;
            case 'create_view':
                $items[] = $item('view', $table . ':' . strval($plan['name'] ?? ''), $table, $plan);
                break;
            case 'add_menu':
                $items[] = $item('menu', strval($table), $table, $plan);
                break;
            case 'add_relation':
                $items[] = $item('relation', RelationBuilder::item(strval($plan['parent'] ?? ''), strval($plan['child'] ?? '')), strval($plan['child'] ?? ''), $plan);
                break;
            case 'add_workflow':
                $items[] = $item('workflow', $table . ':' . strval($plan['name'] ?? ''), $table, $plan);
                break;
            case 'add_notify':
                $items[] = $item('notify', $table . ':' . strval($plan['name'] ?? ''), $table, $plan);
                break;
        }
        return $items;
    }

    /**
     * What the change depends on, by thing: a hash of each (the table of a new table is not
     * there, the columns of the table of new columns, the views of a new view...). When one is not
     * the same when the change is approved, someone changed it in between: a conflict.
     *
     * @param array<string, mixed> $plan
     * @return array<string, string>
     */
    public static function fingerprint(string $tool, array $plan): array
    {
        $parts = [];
        $table = isset($plan['table']) ? strval($plan['table']) : '';
        switch ($tool) {
            case 'create_table':
                $parts['table:' . $table] = static::tableId($table);
                foreach ((array) ($plan['columns'] ?? []) as $column) {
                    if (isset($column['target'])) {
                        $parts['table:' . $column['target']] = static::tableId(strval($column['target']));
                    }
                }
                break;
            case 'add_columns':
                $parts['columns:' . $table] = static::names($table, fn (CustomTable $t) => $t->custom_columns()->pluck('column_name')->all());
                break;
            case 'create_view':
                $parts['views:' . $table] = static::names($table, fn (CustomTable $t) => $t->custom_views()->pluck('view_view_name')->all());
                $parts['columns:' . $table] = static::names($table, fn (CustomTable $t) => $t->custom_columns()->pluck('column_name')->all());
                break;
            case 'add_menu':
                $parts['menu:' . $table] = static::names($table, fn (CustomTable $t) => Menu::query()->where('menu_type', MenuType::TABLE)->where('menu_target', $t->id)->pluck('id')->all());
                $parts['folders'] = Menu::query()->where('menu_type', MenuType::PARENT_NODE)->pluck('menu_name')->sort()->implode("\n");
                break;
            case 'add_relation':
                foreach (['parent', 'child'] as $key) {
                    $name = strval($plan[$key] ?? '');
                    $parts['relations:' . $name] = static::names($name, fn (CustomTable $t) => CustomRelation::query()
                        ->where('parent_custom_table_id', $t->id)->orWhere('child_custom_table_id', $t->id)
                        ->get()->map(fn ($r) => $r->parent_custom_table_id . '>' . $r->child_custom_table_id . ':' . $r->relation_type)->all());
                }
                break;
            case 'add_workflow':
                $parts['workflow:' . $table] = static::names($table, function (CustomTable $t) {
                    $workflow = Workflow::getWorkflowByTable($t);
                    return isset($workflow) ? [strval($workflow->id)] : [];
                });
                break;
            case 'add_notify':
                $parts['notifies:' . $table] = static::names($table, fn (CustomTable $t) => Notify::query()->where('target_id', $t->id)->pluck('notify_view_name')->all());
                $parts['columns:' . $table] = static::names($table, fn (CustomTable $t) => $t->custom_columns()->pluck('column_name')->all());
                break;
        }
        return array_map(fn ($value) => substr(hash('sha256', strval($value)), 0, 32), $parts);
    }

    /**
     * A short title of a change, in the language of the site.
     *
     * @param array<string, mixed> $plan
     */
    public static function title(string $tool, array $plan): string
    {
        $table = strval($plan['label'] ?? $plan['table'] ?? '');
        if (in_array($tool, ['add_columns', 'create_view', 'add_menu', 'add_workflow', 'add_notify'], true)) {
            $found = CustomTable::getEloquent(strval($plan['table'] ?? ''));
            $table = $found instanceof CustomTable ? strval($found->table_view_name) : strval($plan['table'] ?? '');
        }
        return mb_substr(strval(exmtrans('change_set.titles.' . $tool, [
            'table' => $table,
            'count' => count((array) ($plan['columns'] ?? [])),
            'name' => strval($plan['name'] ?? ''),
            'parent' => strval($plan['parent'] ?? ''),
            'child' => strval($plan['child'] ?? ''),
        ])), 0, 500);
    }

    /**
     * The table of a name, when it is there (a ToolError otherwise).
     *
     * @param mixed $name
     */
    protected static function table($name): CustomTable
    {
        $table = is_string($name) && $name !== '' ? CustomTable::getEloquent($name) : null;
        if (!$table instanceof CustomTable) {
            throw new ToolError('No such table: ' . (is_string($name) ? $name : '') . '.');
        }
        return $table;
    }

    protected static function tableId(string $name): string
    {
        $table = $name !== '' ? CustomTable::getEloquent($name) : null;
        return $table instanceof CustomTable ? strval($table->id) : '-';
    }

    /**
     * The names of something of a table, sorted, as one text ("-": the table is not there).
     *
     * @param \Closure(CustomTable): array<int, mixed> $of
     */
    protected static function names(string $name, \Closure $of): string
    {
        $table = $name !== '' ? CustomTable::getEloquent($name) : null;
        if (!$table instanceof CustomTable) {
            return '-';
        }
        $names = array_map('strval', $of($table));
        sort($names);
        return $table->id . "\n" . implode("\n", $names);
    }
}
