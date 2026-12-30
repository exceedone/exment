<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ErrorCode;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ValidateCalledType;
use Exceedone\Exment\Grid\Tools\GridInlineEditor;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValueModelScope;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\SavedEffects;

/**
 * Rows added from the MCP server, to try an app made with the tools (sample data): first the plan
 * (plan_rows: each row checked as the API checks it, nothing saved), shown to the person; then
 * add_rows with the same request and the confirmation of the plan, all the rows in one
 * transaction (all or nothing). For the tables made by people, by a user who may add data to the
 * table; no files. The operation log keeps the table and how many rows, not the values.
 */
class RowBuilder
{
    /** The most rows one call adds. */
    public const MAX_ROWS = 20;

    /**
     * The request as a plan: the rows as they would be saved (with the default values), checked
     * (a ToolError lists what is wrong, by row), by the rules of the form of the table too.
     *
     * @param array<string, mixed> $args
     * @return array{table: string, rows: array<int, array{values: array<string, mixed>, parent_id: int|null}>}
     */
    public static function plan(CustomTable $table, array $args, LoginUser $user): array
    {
        if (in_array($table->table_name, SystemTableName::arrays(), true)) {
            throw new ToolError('Rows are added here to the tables made by people, not to the tables of the system.');
        }
        $code = $table->enableCreate(true);
        if ($code !== true) {
            throw new ToolError('Not allowed: ' . strval($code->getMessage()));
        }
        $rows = $args['rows'] ?? null;
        if (!is_array($rows) || count($rows) === 0 || count($rows) > static::MAX_ROWS) {
            throw new ToolError('rows: 1 to ' . static::MAX_ROWS . ' rows.');
        }
        // a table of one record: one at most, with what it has
        if ($table->isOneRecord() && count($rows) + $table->getValueModel()->query()->withoutGlobalScope(CustomValueModelScope::class)->count() > 1) {
            throw new ToolError(strval(ErrorCode::ONE_RECORD_ALREADY()->getMessage()));
        }

        // the columns "Not given to AI" (BYO AI) are as columns that are not there
        $columns = [];
        foreach (AiDataFilter::columns($table) as $column) {
            $columns[strval($column->column_name)] = $column;
        }
        $out = [];
        $errors = [];
        // the rows before each one: a unique value is not twice in one request either
        $siblings = [];
        foreach (array_values($rows) as $i => $row) {
            $row = is_array($row) ? $row : [];
            $values = $row['values'] ?? null;
            if (!is_array($values) || (count($values) > 0 && array_is_list($values))) {
                $errors[] = "rows[$i].values: an object of column name => value.";
                continue;
            }
            $bad = false;
            foreach (array_keys($values) as $name) {
                $name = strval($name);
                if (!array_key_exists($name, $columns)) {
                    $errors[] = "rows[$i].values: the table has no column \"$name\" (get_table gives them).";
                    $bad = true;
                } elseif (!AiDataFilter::columnWritable($columns[$name])) {
                    $errors[] = "rows[$i].values.$name: " . AiDataFilter::READONLY_MESSAGE;
                    $bad = true;
                } elseif (($error = StrictValues::error($columns[$name], $values[$name])) !== null) {
                    $errors[] = "rows[$i].values.$name: $error";
                    $bad = true;
                } elseif ($columns[$name]->column_type === ColumnType::EDITOR && is_string($values[$name])) {
                    $values[$name] = html_clean($values[$name]);
                }
            }
            foreach (!$bad ? GridInlineEditor::validateScreenWrite($table, null, $values) : [] as $name => $message) {
                // a column the AI does not know of (Not given to AI): not named
                $errors[] = isset($columns[$name]) ? "rows[$i].values.$name: " . AiDataFilter::message(strval($message), $table) : "rows[$i]: a column that is not given to AI must be filled in: a person must add the row on the page of the data.";
                $bad = true;
            }
            $parentId = null;
            if (array_key_exists('parent_id', $row) && $row['parent_id'] !== null) {
                $parentError = static::parentError($table, $row['parent_id'], $user);
                if (isset($parentError)) {
                    $errors[] = "rows[$i].parent_id: $parentError";
                    $bad = true;
                } else {
                    $parentId = intval($row['parent_id']);
                }
            }
            if ($bad) {
                continue;
            }

            // an empty text is no value (the check of the unique values compares them as they are)
            $values = array_map(fn ($value) => $value === '' ? null : $value, $table->setDefaultValue($values));
            $validate = ['value' => $values];
            if (isset($parentId)) {
                $validate['parent_id'] = $parentId;
                $validate['parent_type'] = static::parentTable($table)?->table_name;
            }
            // as the API checks a row (ApiDataController::saveData)
            $validator = $table->validateValue($validate, null, [
                'systemColumn' => true,
                'column_name_prefix' => 'value.',
                'appendKeyName' => false,
                'asApi' => true,
                'calledType' => ValidateCalledType::API,
                'batch' => true,
                'uniqueCheckSiblings' => $siblings,
            ]);
            $siblings[] = $validate;
            if ($validator->fails()) {
                // with the errors appended to it (unique values, the parent...)
                foreach ((array) $validator->getMessages() as $key => $messages) {
                    $name = strval($key);
                    if (str_starts_with($name, 'value.') && !isset($columns[explode('.', $name)[1]])) {
                        $errors[] = "rows[$i]: " . AiDataFilter::HIDDEN_MESSAGE;
                        continue;
                    }
                    $errors[] = "rows[$i]." . str_replace('value.', 'values.', $name) . ': ' . AiDataFilter::message(strval(is_array($messages) ? ($messages[0] ?? '') : $messages), $table);
                }
                continue;
            }
            $out[] = ['values' => $values, 'parent_id' => $parentId];
        }
        if (count($errors) > 0) {
            throw new ToolError("Nothing is added; the rows have errors:\n" . implode("\n", array_unique($errors)));
        }
        return ['table' => strval($table->table_name), 'rows' => $out];
    }

    /**
     * What the confirmation of a plan is for: the rows as asked.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function requestOf(array $args): array
    {
        return ['table' => $args['table'] ?? null, 'rows' => $args['rows'] ?? null];
    }

    /**
     * A plan as the AI is given it: without the default values of the columns "Not given to AI".
     *
     * @param array{table: string, rows: array<int, array{values: array<string, mixed>, parent_id: int|null}>} $plan
     * @return array{table: string, rows: array<int, array{values: array<string, mixed>, parent_id: int|null}>}
     */
    public static function shown(CustomTable $table, array $plan): array
    {
        $excluded = array_flip(AiDataFilter::excludedNames($table));
        foreach ($plan['rows'] as $i => $row) {
            $plan['rows'][$i]['values'] = array_diff_key($row['values'], $excluded);
        }
        return $plan;
    }

    /**
     * The parent table of a table (one_to_many), or null.
     */
    public static function parentTable(CustomTable $table): ?CustomTable
    {
        $relation = CustomRelation::getRelationByChild($table, RelationType::ONE_TO_MANY);
        $parent = isset($relation) ? CustomTable::getEloquent($relation->parent_custom_table_id) : null;
        return $parent instanceof CustomTable ? $parent : null;
    }

    /**
     * What is wrong with the parent of a row, or null: the table is the child of a one_to_many
     * relation, and the row of the parent is there and the user (and the key) may see it.
     *
     * @param mixed $parentId
     */
    protected static function parentError(CustomTable $table, $parentId, LoginUser $user): ?string
    {
        if (!is_numeric($parentId) || intval($parentId) != $parentId || intval($parentId) <= 0) {
            return 'the id of a row of the parent table.';
        }
        $parent = static::parentTable($table);
        if (!isset($parent)) {
            return "the table \"{$table->table_name}\" is not the child of a one_to_many relation: it has no parent.";
        }
        // the name of the parent is enough to choose it (RowChoices)
        if (!RowChoices::given($parent, $user)) {
            return 'the parent table is not given to this AI: a person must add the row on the page of the data.';
        }
        // the same answer for a row that is not there and one the user may not see
        if ($parent->hasPermissionData(intval($parentId)) !== true || $parent->getValueModel(intval($parentId)) === null) {
            return "no row $parentId of the parent table, or no permission for it (list_choices gives them).";
        }
        return null;
    }

    /**
     * Save the rows of a plan, in one transaction, and keep the table and how many in the
     * operation log (not the values).
     *
     * @param array{table: string, rows: array<int, array{values: array<string, mixed>, parent_id: int|null}>} $plan
     * @return array<int, int> the ids of the rows
     */
    public static function add(CustomTable $table, array $plan, LoginUser $user): array
    {
        $parent = static::parentTable($table);
        $ids = [];
        // the notifications and automations of the rows wait until all of them are kept
        SavedEffects::transaction(function () use ($table, $plan, $parent, &$ids) {
            foreach ($plan['rows'] as $row) {
                $model = $table->getValueModel();
                $model->setValue($row['values']);
                if (isset($row['parent_id']) && isset($parent)) {
                    $model->parent_id = $row['parent_id'];
                    $model->parent_type = $parent->table_name;
                }
                $model->saveOrFail();
                $ids[] = intval($model->id);
            }
        });
        TableBuilder::log('mcp/add_rows', ['table' => $plan['table'], 'count' => count($ids)], $user);
        return $ids;
    }
}
