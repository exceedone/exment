<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use ExmentAdminCore\Admin\Auth\Database\OperationLog as OperationLogModel;

/**
 * A table made from the MCP server (ISS02962): the AI asks for a table and its columns; first the
 * plan (plan_table: what would be made, nothing made), shown to the person; then create_table
 * with the same request and the confirmation the plan gave, so a table is made only as it was
 * shown. A new table only (a table that is there is not changed), columns of the usual types
 * only. What was made is kept in the operation log.
 */
class TableBuilder
{
    /** The types of column a table made here may have. */
    public const TYPES = [
        'text', 'textarea', 'editor', 'url', 'email', 'integer', 'decimal', 'currency', 'date', 'time', 'datetime',
        'select', 'select_valtext', 'yesno', 'user', 'organization', 'file', 'image',
    ];

    public const MAX_COLUMNS = 50;
    public const MAX_CHOICES = 100;

    /** The names a column may not have (the columns every table has). */
    public const RESERVED_COLUMNS = ['id', 'suuid', 'value', 'parent_id', 'parent_type', 'created_at', 'updated_at', 'deleted_at', 'created_user_id', 'updated_user_id', 'deleted_user_id', 'laravel_admin_escape'];

    /**
     * The request as a plan: checked and in a fixed form (a ToolError says what is wrong).
     *
     * @param array<string, mixed> $args
     * @return array{table: string, label: string, description: string, columns: array<int, array{name: string, label: string, type: string, required: bool, choices: array<int, string>}>}
     */
    public static function plan(array $args): array
    {
        $name = strval($args['table'] ?? '');
        if (preg_match('/\A[a-z][a-z0-9_]{1,39}\z/', $name) !== 1) {
            throw new ToolError('table: 2 to 40 letters a-z, digits and "_", beginning with a letter.');
        }
        if (in_array($name, SystemTableName::arrays(), true) || CustomTable::getEloquent($name) instanceof CustomTable) {
            throw new ToolError("The table \"$name\" is there already: only a new table is made here.");
        }
        $label = trim(strval($args['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 40) {
            throw new ToolError('label: 1 to 40 characters.');
        }
        $columns = $args['columns'] ?? null;
        if (!is_array($columns) || count($columns) === 0 || count($columns) > static::MAX_COLUMNS) {
            throw new ToolError('columns: 1 to ' . static::MAX_COLUMNS . ' columns.');
        }
        $out = [];
        foreach (array_values($columns) as $i => $column) {
            $column = is_array($column) ? $column : [];
            $columnName = strval($column['name'] ?? '');
            if (preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $columnName) !== 1 || in_array($columnName, static::RESERVED_COLUMNS, true)) {
                throw new ToolError("columns[$i].name: 1 to 40 letters a-z, digits and \"_\", beginning with a letter, not a name every table has.");
            }
            if (in_array($columnName, array_column($out, 'name'), true)) {
                throw new ToolError("columns[$i].name: \"$columnName\" twice.");
            }
            $type = strval($column['type'] ?? '');
            if (!in_array($type, static::TYPES, true)) {
                throw new ToolError("columns[$i].type: one of " . implode(', ', static::TYPES) . '.');
            }
            $choices = [];
            if (in_array($type, ['select', 'select_valtext'], true)) {
                $choices = array_values(array_filter(array_map(fn ($c) => trim(str_replace(["\r", "\n", ','], ' ', strval($c))), (array) ($column['choices'] ?? [])), fn ($c) => $c !== ''));
                if (count($choices) === 0 || count($choices) > static::MAX_CHOICES) {
                    throw new ToolError("columns[$i].choices: 1 to " . static::MAX_CHOICES . ' choices for a select column.');
                }
            }
            $columnLabel = trim(strval($column['label'] ?? ''));
            $out[] = [
                'name' => $columnName,
                'label' => $columnLabel !== '' ? mb_substr($columnLabel, 0, 40) : $columnName,
                'type' => $type,
                'required' => boolval($column['required'] ?? false),
                'choices' => $choices,
            ];
        }
        return ['table' => $name, 'label' => $label, 'description' => mb_substr(trim(strval($args['description'] ?? '')), 0, 500), 'columns' => $out];
    }

    /**
     * The confirmation of a plan, for the user: create_table makes the table only with it, so only
     * as the plan was shown. Signed with the key of the site, so it is not made up.
     *
     * @param array<string, mixed> $plan
     */
    public static function confirmationOf(array $plan, LoginUser $user): string
    {
        return substr(hash_hmac('sha256', strval(json_encode([$plan, $user->id])), 'exment-mcp-table|' . strval(config('app.key'))), 0, 32);
    }

    /**
     * Make the table of a plan (its columns, as the template importer makes a table), and keep it
     * in the operation log.
     *
     * @param array{table: string, label: string, description: string, columns: array<int, array{name: string, label: string, type: string, required: bool, choices: array<int, string>}>} $plan
     */
    public static function create(array $plan, LoginUser $user): CustomTable
    {
        $columns = [];
        foreach ($plan['columns'] as $i => $column) {
            $options = ['required' => $column['required'] ? '1' : '0', 'index_enabled' => '0'];
            if ($column['type'] === 'select') {
                $options['select_item'] = implode("\n", $column['choices']);
            } elseif ($column['type'] === 'select_valtext') {
                $options['select_item_valtext'] = implode("\n", array_map(fn ($c, $k) => ($k + 1) . ',' . $c, $column['choices'], array_keys($column['choices'])));
            }
            $columns[] = ['column_name' => $column['name'], 'column_view_name' => $column['label'], 'column_type' => $column['type'], 'order' => strval($i + 1), 'options' => $options];
        }
        app(TemplateImporter::class)->import(['custom_tables' => [[
            'table_name' => $plan['table'],
            'table_view_name' => $plan['label'],
            'description' => $plan['description'],
            'options' => ['icon' => 'fa-table', 'search_enabled' => '1'],
            'custom_columns' => $columns,
        ]]], false, true);
        \Exceedone\Exment\Model\System::clearCache();
        $table = CustomTable::getEloquent($plan['table']);
        if (!$table instanceof CustomTable) {
            throw new ToolError('The table could not be made.');
        }
        try {
            OperationLogModel::create([
                'user_id' => $user->id,
                'path' => 'mcp/create_table',
                'method' => 'POST',
                'ip' => \Exceedone\Exment\Services\LogManagement\LogPrivacy::ip(request()->getClientIp()),
                'input' => json_encode(['table' => $plan['table'], 'columns' => array_column($plan['columns'], 'name')]),
            ]);
        } catch (\Exception $e) {
            // a record that cannot be written does not undo the table
        }
        return $table;
    }
}
