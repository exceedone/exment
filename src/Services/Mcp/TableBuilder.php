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
        'select', 'select_valtext', 'select_table', 'yesno', 'user', 'organization', 'file', 'image',
    ];

    /**
     * The types of column made with a search index (the switch of the column page), so the views
     * and the filters of the pages can use them, as many as a table may have.
     */
    public const INDEXED_TYPES = ['select', 'select_valtext', 'select_table', 'date', 'datetime', 'yesno', 'user', 'organization'];

    /**
     * The types of column found by words (search_data, the query of the API, the search box):
     * made with a search index and the switch "freeword search" of the column page, which the
     * search by words needs both of, as many as a table may have.
     */
    public const SEARCHED_TYPES = ['text', 'email', 'url'];

    /** The owner of what MCP made in SchemaUpdates: its last one is taken back in Feature management. */
    public const OWNER = 'mcp';

    public const MAX_COLUMNS = 50;
    public const MAX_CHOICES = 100;

    /** The names a column may not have (the columns every table has). */
    public const RESERVED_COLUMNS = ['id', 'suuid', 'value', 'parent_id', 'parent_type', 'created_at', 'updated_at', 'deleted_at', 'created_user_id', 'updated_user_id', 'deleted_user_id', 'laravel_admin_escape'];

    /**
     * The request as a plan: checked and in a fixed form (a ToolError says what is wrong).
     *
     * @param array<string, mixed> $args
     * @return array{table: string, label: string, description: string, columns: array<int, array{name: string, label: string, type: string, required: bool, choices: array<int, string>, target: string|null, indexed: bool, why: string|null}>}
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
        return ['table' => $name, 'label' => $label, 'description' => mb_substr(trim(strval($args['description'] ?? '')), 0, 500), 'columns' => static::columns($args['columns'] ?? null)];
    }

    /**
     * The columns of a request, checked and in a fixed form.
     *
     * @param mixed $columns
     * @param array<int, string> $taken the names the table has already
     * @param int $indexed how many columns of the table have a search index already
     * @return array<int, array{name: string, label: string, type: string, required: bool, choices: array<int, string>, target: string|null, indexed: bool, why: string|null}>
     */
    public static function columns($columns, array $taken = [], int $indexed = 0): array
    {
        $limit = intval(config('exment.column_index_enabled_count', 20));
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
            if (in_array($columnName, $taken, true)) {
                throw new ToolError("columns[$i].name: the table has \"$columnName\" already: only new columns are added, a column that is there is not changed.");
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
            $target = null;
            if ($type === 'select_table') {
                $target = static::target($column['target'] ?? null, "columns[$i].target");
            }
            $columnLabel = trim(strval($column['label'] ?? ''));
            $out[] = [
                'name' => $columnName,
                'label' => $columnLabel !== '' ? mb_substr($columnLabel, 0, 40) : $columnName,
                'type' => $type,
                'required' => boolval($column['required'] ?? false),
                'choices' => $choices,
                'target' => $target,
            ];
        }
        // a search index, while the table may have one more (as the column page checks:
        // exment.column_index_enabled_count): first the first column found by words (the name of
        // a record, mostly), then the columns the views filter by, then the other columns found
        // by words
        $types = array_column($out, 'type');
        $searched = array_keys(array_filter($types, fn ($t) => in_array($t, static::SEARCHED_TYPES, true)));
        $filtered = array_keys(array_filter($types, fn ($t) => in_array($t, static::INDEXED_TYPES, true)));
        $with = [];
        $whys = [];
        foreach (array_merge(array_slice($searched, 0, 1), $filtered, array_slice($searched, 1)) as $i) {
            if ($indexed < $limit) {
                $with[$i] = true;
                $indexed++;
            } elseif (in_array($types[$i], static::SEARCHED_TYPES, true)) {
                $whys[$i] = "The table has $limit columns with a search index already (the most a table may have): this column is made without one, so a search by words does not find the records by it.";
            } else {
                $whys[$i] = "The table has $limit columns with a search index already (the most a table may have): this column is made without one, so the views cannot filter or sort by it quickly.";
            }
        }
        $planned = [];
        foreach ($out as $i => $column) {
            $planned[] = [
                'name' => $column['name'],
                'label' => $column['label'],
                'type' => $column['type'],
                'required' => $column['required'],
                'choices' => $column['choices'],
                'target' => $column['target'],
                'indexed' => isset($with[$i]),
                'why' => $whys[$i] ?? null,
            ];
        }
        return $planned;
    }

    /**
     * The table a select_table column points to: a table made by people that is there (the users
     * and the organizations have their own types, user and organization).
     *
     * @param mixed $target
     */
    public static function target($target, string $key): string
    {
        $name = is_string($target) ? trim($target) : '';
        if ($name === '') {
            throw new ToolError("$key: the name of the table the column points to (a select_table column needs it).");
        }
        if (in_array($name, SystemTableName::arrays(), true)) {
            throw new ToolError("$key: \"$name\" is a table of the system: a select_table column points to a table made by people (use the types user and organization for the users and the organizations).");
        }
        if (!CustomTable::getEloquent($name) instanceof CustomTable) {
            throw new ToolError("$key: there is no table \"$name\" (list_tables gives the tables).");
        }
        return $name;
    }

    /**
     * The request to add columns to a table that is there, as a plan: a custom table (not a
     * system table), new columns only.
     *
     * @param array<string, mixed> $args
     * @return array{table: string, columns: array<int, array{name: string, label: string, type: string, required: bool, choices: array<int, string>, target: string|null, indexed: bool, why: string|null}>}
     */
    public static function planColumns(CustomTable $table, array $args): array
    {
        if (in_array($table->table_name, SystemTableName::arrays(), true)) {
            throw new ToolError('Columns are added here to the tables made by people, not to the tables of the system.');
        }
        $taken = $table->custom_columns()->pluck('column_name')->map(fn ($n) => strval($n))->all();
        $indexed = \Exceedone\Exment\Model\CustomColumn::query()->where('custom_table_id', $table->id)->whereIn('options->index_enabled', [1, '1'])->count();
        return ['table' => strval($table->table_name), 'columns' => static::columns($args['columns'] ?? null, $taken, $indexed)];
    }

    /**
     * The options of a column of a plan (as the template importer and the column page keep them).
     *
     * @param array{name: string, label: string, type: string, required: bool, choices: array<int, string>, target: string|null, indexed: bool, why: string|null} $column
     * @return array<string, string>
     */
    protected static function options(array $column): array
    {
        $options = ['required' => $column['required'] ? '1' : '0', 'index_enabled' => $column['indexed'] ? '1' : '0'];
        if ($column['indexed'] && in_array($column['type'], static::SEARCHED_TYPES, true)) {
            // found by words: the search reads the columns with both switches
            $options['freeword_search'] = '1';
        }
        if ($column['type'] === 'select') {
            $options['select_item'] = implode("\n", $column['choices']);
        } elseif ($column['type'] === 'select_valtext') {
            $options['select_item_valtext'] = implode("\n", array_map(fn ($c, $k) => ($k + 1) . ',' . $c, $column['choices'], array_keys($column['choices'])));
        } elseif ($column['type'] === 'select_table' && isset($column['target'])) {
            // the option Exment keeps: the id of the table (ColumnItems\CustomColumns\SelectTable)
            $target = CustomTable::getEloquent($column['target']);
            if (!$target instanceof CustomTable) {
                throw new ToolError("There is no table \"{$column['target']}\" any more.");
            }
            $options['select_target_table'] = strval($target->id);
        }
        return $options;
    }

    /**
     * Add the columns of a plan to its table: each in the default form and the default view (as
     * the column page does when its switches are on), and keep it in the operation log.
     *
     * @param array{table: string, columns: array<int, array{name: string, label: string, type: string, required: bool, choices: array<int, string>, target: string|null, indexed: bool, why: string|null}>} $plan
     * @return array<int, string> the names of the columns added
     */
    public static function addColumns(CustomTable $table, array $plan, LoginUser $user): array
    {
        $added = [];
        \DB::transaction(function () use ($table, $plan, &$added) {
            $order = intval($table->custom_columns()->max('order'));
            $form = \Exceedone\Exment\Model\CustomForm::getDefault($table);
            $block = $form->custom_form_blocks()->where('form_block_type', \Exceedone\Exment\Enums\FormBlockType::DEFAULT)->first();
            $view = \Exceedone\Exment\Model\CustomView::getDefault($table, false);
            foreach ($plan['columns'] as $column) {
                $model = new \Exceedone\Exment\Model\CustomColumn();
                $model->custom_table_id = $table->id;
                $model->column_name = $column['name'];
                $model->column_view_name = $column['label'];
                $model->column_type = $column['type'];
                $model->order = ++$order;
                $model->options = static::options($column);
                $model->save();
                if (isset($block)) {
                    $formOrder = intval($block->custom_form_columns()->where('row_no', 1)->where('column_no', 1)->max('order')) + 1;
                    $width = $block->custom_form_columns()->where('row_no', 1)->where('column_no', 1)->value('width') ?? 2;
                    $formColumn = new \Exceedone\Exment\Model\CustomFormColumn();
                    $formColumn->custom_form_block_id = $block->id;
                    $formColumn->form_column_type = \Exceedone\Exment\Enums\FormColumnType::COLUMN;
                    $formColumn->form_column_target_id = $model->id;
                    $formColumn->row_no = 1;
                    $formColumn->column_no = 1;
                    $formColumn->width = $width;
                    $formColumn->order = $formOrder;
                    $formColumn->save();
                }
                static::viewColumn($view, $model);
                $added[] = $column['name'];
            }
        });
        \Exceedone\Exment\Model\System::clearCache();
        static::log('mcp/add_columns', ['table' => $plan['table'], 'columns' => $added], $user);
        \Exceedone\Exment\Services\SchemaUpdates::record(static::OWNER, ['columns' => array_map(fn ($name) => $plan['table'] . '.' . $name, $added)]);
        return $added;
    }

    /**
     * Put a column in a view, after its other columns and before the columns every view ends
     * with (the dates of a record), as the column page does.
     */
    protected static function viewColumn(\Exceedone\Exment\Model\CustomView $view, \Exceedone\Exment\Model\CustomColumn $column): void
    {
        $order = 0;
        foreach ($view->custom_view_columns()->get() as $viewColumn) {
            if (strval($viewColumn->view_column_type) === strval(\Exceedone\Exment\Enums\ConditionType::SYSTEM)) {
                $system = \Exceedone\Exment\Enums\SystemColumn::getOption(['id' => $viewColumn->view_column_target_id]);
                if (!isset($system) || boolval(array_get($system, 'footer'))) {
                    continue;
                }
            }
            $order = max($order, intval($viewColumn->order));
        }
        $viewColumn = new \Exceedone\Exment\Model\CustomViewColumn();
        $viewColumn->custom_view_id = $view->id;
        $viewColumn->view_column_type = \Exceedone\Exment\Enums\ConditionType::COLUMN;
        $viewColumn->view_column_target = $column->id;
        $viewColumn->order = $order + 1;
        $viewColumn->save();
    }

    /**
     * The view of all the data of a table made here, with each of its columns (left to itself,
     * Exment makes it at the first visit with the columns that have a search index only).
     */
    protected static function allDataView(CustomTable $table): void
    {
        if ($table->custom_views()->exists()) {
            return;
        }
        $view = \Exceedone\Exment\Model\CustomView::createDefaultView($table);
        $view->createDefaultViewColumns(false);
        foreach ($table->custom_columns()->orderBy('order')->orderBy('id')->get() as $column) {
            static::viewColumn($view, $column);
        }
        \Exceedone\Exment\Model\System::clearRequestSession('cvcols_' . $view->id);
    }

    /**
     * Keep what was made in the operation log; a record that cannot be written does not undo it.
     *
     * @param array<string, mixed> $input
     */
    public static function log(string $path, array $input, LoginUser $user): void
    {
        try {
            OperationLogModel::create([
                'user_id' => $user->id,
                'path' => $path,
                'method' => 'POST',
                'ip' => \Exceedone\Exment\Services\LogManagement\LogPrivacy::ip(request()->getClientIp()),
                'input' => json_encode($input),
            ]);
        } catch (\Exception $e) {
            // nothing: the columns or the table stay
        }
    }

    /**
     * The confirmation of a plan, for the user: create_table makes the table only with it, so only
     * as the plan was shown. Signed with the key of the site, so it is not made up.
     *
     * @param array<string, mixed> $plan
     * @param string $purpose what the plan is for (the confirmation of one tool is not one of another)
     */
    public static function confirmationOf(array $plan, LoginUser $user, string $purpose = 'create_table'): string
    {
        return substr(hash_hmac('sha256', strval(json_encode([$purpose, $plan, $user->id])), 'exment-mcp-table|' . strval(config('app.key'))), 0, 32);
    }

    /**
     * Make the table of a plan (its columns, as the template importer makes a table), and keep it
     * in the operation log.
     *
     * @param array{table: string, label: string, description: string, columns: array<int, array{name: string, label: string, type: string, required: bool, choices: array<int, string>, target: string|null, indexed: bool, why: string|null}>} $plan
     */
    public static function create(array $plan, LoginUser $user): CustomTable
    {
        $columns = [];
        foreach ($plan['columns'] as $i => $column) {
            $options = static::options($column);
            if (isset($column['target'])) {
                // the template importer reads the table by its name
                $options['select_target_table_name'] = $column['target'];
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
        // a table is closed to AI at first: this one is opened (its columns, views and rows are made
        // through MCP next), as the plan the administrator agreed to says
        $table->setOption(\Exceedone\Exment\Services\Ai\AiDataFilter::TABLE_OPTION, \Exceedone\Exment\Services\Ai\AiDataFilter::ACCESS_WRITE);
        $table->save();
        static::allDataView($table);
        \Exceedone\Exment\Model\System::clearCache();
        static::log('mcp/create_table', ['table' => $plan['table'], 'columns' => array_column($plan['columns'], 'name')], $user);
        \Exceedone\Exment\Services\SchemaUpdates::record(static::OWNER, ['tables' => [$plan['table']]]);
        return $table;
    }
}
