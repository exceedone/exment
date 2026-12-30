<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\UserApiKeys;

/**
 * The rows a column of a table may point to (the statuses, the people in charge...), or the rows that
 * may be its parent (the project): their ids and names, for an AI that writes in the table. A table
 * opened to AI with "Name only" cannot be searched, and its ids are what a row is written with. Only
 * the names, of the rows the user may see, of a table whose names are given to AI.
 */
class RowChoices
{
    /** In place of the name of a column: the parent of the row (one_to_many). */
    public const PARENT = 'parent_id';

    /**
     * @param array<string, mixed> $args column, q, parent_id
     * @return array{rows: array<int, array<string, mixed>>, next_offset: int|null}
     */
    public static function of(CustomTable $table, array $args, LoginUser $user, int $limit, int $offset): array
    {
        $name = strval($args['column']);
        $column = null;
        foreach (AiDataFilter::columns($table) as $one) {
            $column = strval($one->column_name) === $name && ColumnType::isSelectTable($one->column_type) ? $one : $column;
        }
        if (!isset($column) && $name !== static::PARENT) {
            throw new ToolError('"column" must be a column that points to the rows of a table (select_table, user or organization), or "' . static::PARENT . '".');
        }
        $target = isset($column) ? $column->select_target_table : RowBuilder::parentTable($table);
        if (!$target instanceof CustomTable) {
            throw new ToolError(isset($column) ? 'The column points to no table.' : 'The rows of this table have no parent.');
        }
        if (!static::given($target, $user)) {
            throw new ToolError('Not given to this AI: a person must choose it on the page of the data.');
        }

        $query = $target->getValueQuery();
        if (isset($column)) {
            // as the select box of the form: the users of the table, the rows of the view of the column
            $target->filterDisplayTable($query, $table, ['all' => $column->isGetAllUserOrganization()]);
            $column->select_target_view?->filterModel($query);
        }
        // the rows under a parent (the statuses of a project)
        $parents = RowBuilder::parentTable($target);
        $parents = isset($parents) && static::given($parents, $user) ? $parents : null;
        if (isset($args['parent_id'])) {
            if (!isset($parents)) {
                throw new ToolError('"parent_id": these rows have no parent.');
            }
            $query->where(getDBTableName($target) . '.parent_id', intval($args['parent_id']))->where(getDBTableName($target) . '.parent_type', $parents->table_name);
        }
        $q = trim(strval($args['q'] ?? ''));
        if ($q !== '') {
            static::search($query, $target, $q);
        }
        $found = $query->orderBy(getDBTableName($target) . '.id')->offset($offset)->limit($limit + 1)->get();
        $rows = [];
        foreach ($found->take($limit) as $row) {
            if ($row instanceof CustomValue) {
                $rows[] = ['id' => intval($row->id), 'label' => AiDataFilter::label($row)] + (isset($parents) ? ['parent' => static::parentOf($row, $user)] : []);
            }
        }
        return ['rows' => $rows, 'next_offset' => $found->count() > $limit ? $offset + $limit : null];
    }

    /**
     * The parent of a row (one_to_many) as an AI is given it, or null: none, or not given.
     *
     * @return array{id: int, label: string}|null
     */
    public static function parentOf(CustomValue $row, LoginUser $user): ?array
    {
        $table = is_nullorempty($row->parent_id) ? null : CustomTable::getEloquent($row->parent_type);
        if (!$table instanceof CustomTable || !static::given($table, $user)) {
            return null;
        }
        // null: the user may not see it
        $parent = $row->getParentValue();
        return $parent instanceof CustomValue ? ['id' => intval($parent->id), 'label' => AiDataFilter::label($parent)] : null;
    }

    /** Whether the names of the rows of a table are given to an AI, and the key may use it. */
    public static function given(CustomTable $table, LoginUser $user): bool
    {
        return AiDataFilter::namesGiven($table) && UserApiKeys::allowsTable($user, $table->table_name);
    }

    /**
     * Only in the columns the name is made of: another one would tell what it holds.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> $query
     */
    protected static function search($query, CustomTable $target, string $q): void
    {
        $columns = array_filter(AiDataFilter::nameColumns($target), fn (CustomColumn $column) => !ColumnType::isSelectTable($column->column_type));
        if (count($columns) === 0) {
            throw new ToolError('"q": these rows are not searched by words. Leave it out, and read on with offset.');
        }
        $like = '%' . addcslashes($q, '\\%_') . '%';
        $query->where(function ($query) use ($columns, $like) {
            foreach ($columns as $column) {
                $query->orWhere($column->getQueryKey(), 'like', $like);
            }
        });
    }
}
