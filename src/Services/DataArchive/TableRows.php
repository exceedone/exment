<?php

namespace Exceedone\Exment\Services\DataArchive;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\System;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Storage;

/**
 * The data archive of the rows of a custom table (ISS02970, part 2): the rows older than the days
 * of the table by a date (created, updated or a date column), only those the filters of a view
 * keep when one is chosen. With the rows go what belongs to them: their documents and comments
 * (rows of those system tables whose parent is the row), their files (the rows of "files" and the
 * files themselves). They come back with the rows.
 *
 * Never taken: a deleted row (the trash keeps it), a row with child rows (1:n), a row in a
 * relation n:n. Rows of other tables that select a row archived show it empty until it is back.
 *
 * The policy of a table: data_archive_policies["table:<table_name>"] =
 * {older_days, trash_days, date_column, view_id}.
 */
class TableRows
{
    public const PREFIX = 'table:';

    /** The system tables of what belongs to a row, by parent_type and parent_id. */
    public const RELATED = [SystemTableName::DOCUMENT, SystemTableName::COMMENT];

    /** The dates a row is old by: these, or a date or date-time column of the table. */
    public const BASE_DATES = ['created_at', 'updated_at'];

    public static function is(?string $source): bool
    {
        return is_string($source) && strpos($source, static::PREFIX) === 0;
    }

    public static function keyOf(CustomTable $table): string
    {
        return static::PREFIX . $table->table_name;
    }

    public static function tableOf(string $source): ?CustomTable
    {
        if (!static::is($source)) {
            return null;
        }
        $table = CustomTable::getEloquent(substr($source, strlen(static::PREFIX)));
        return $table instanceof CustomTable ? $table : null;
    }

    /**
     * The tables whose rows may be archived: not the system tables.
     *
     * @return array<int, CustomTable>
     */
    public static function tables(): array
    {
        return CustomTable::allRecords(function ($table) {
            return !boolval($table->system_flg) && !in_array($table->table_name, SystemTableName::SYSTEM_TABLE_NAME_IGNORE_SAVED_AUTHORITY(), true);
        })->sortBy('id')->values()->all();
    }

    /**
     * The dates of a table: key => label (the key is created_at, updated_at, or the column name).
     *
     * @return array<string, string>
     */
    public static function dates(CustomTable $table): array
    {
        $dates = [
            'created_at' => strval(exmtrans('common.created_at')),
            'updated_at' => strval(exmtrans('common.updated_at')),
        ];
        foreach ($table->custom_columns_cache as $column) {
            if (in_array($column->column_type, [ColumnType::DATE, ColumnType::DATETIME], true)) {
                $dates[$column->column_name] = strval($column->column_view_name);
            }
        }
        return $dates;
    }

    /**
     * The views whose filters may choose the rows (those of everyone, with filters).
     *
     * @return array<int|string, string>
     */
    public static function views(CustomTable $table): array
    {
        $views = [];
        foreach (CustomView::where('custom_table_id', $table->id)->orderBy('id')->get() as $view) {
            $views[$view->id] = strval($view->view_view_name);
        }
        return $views;
    }

    /**
     * The policy of a table.
     *
     * @return array{older_days: int, trash_days: int, date_column: string, view_id: int|null}
     */
    public static function policy(CustomTable $table): array
    {
        $all = (array)json_decode(strval(json_encode(System::data_archive_policies())), true);
        $row = (array)($all[static::keyOf($table)] ?? []);
        $date = strval($row['date_column'] ?? 'updated_at');
        return [
            'older_days' => max(0, intval($row['older_days'] ?? 0)),
            'trash_days' => max(1, intval($row['trash_days'] ?? DataArchiver::DEFAULT_TRASH_DAYS)),
            'date_column' => array_key_exists($date, static::dates($table)) ? $date : 'updated_at',
            'view_id' => isset($row['view_id']) && intval($row['view_id']) > 0 ? intval($row['view_id']) : null,
        ];
    }

    /**
     * Set (or, with null, remove) the policy of a table.
     *
     * @param array{older_days?: mixed, trash_days?: mixed, date_column?: mixed, view_id?: mixed}|null $policy
     */
    public static function savePolicy(CustomTable $table, ?array $policy): void
    {
        $all = (array)json_decode(strval(json_encode(System::data_archive_policies())), true);
        $key = static::keyOf($table);
        if (is_null($policy)) {
            unset($all[$key]);
        } else {
            $date = strval($policy['date_column'] ?? 'updated_at');
            $view = intval($policy['view_id'] ?? 0);
            $all[$key] = [
                'older_days' => max(0, min(36500, intval($policy['older_days'] ?? 0))),
                'trash_days' => max(1, min(36500, intval($policy['trash_days'] ?? DataArchiver::DEFAULT_TRASH_DAYS))),
                'date_column' => array_key_exists($date, static::dates($table)) ? $date : 'updated_at',
                'view_id' => $view > 0 && array_key_exists($view, static::views($table)) ? $view : null,
            ];
        }
        System::data_archive_policies($all);
    }

    /**
     * The tables with a policy.
     *
     * @return array<int, CustomTable>
     */
    public static function withPolicy(): array
    {
        $all = (array)json_decode(strval(json_encode(System::data_archive_policies())), true);
        $tables = [];
        foreach (array_keys($all) as $key) {
            $table = static::tableOf(strval($key));
            if (isset($table)) {
                $tables[] = $table;
            }
        }
        return $tables;
    }

    /**
     * The definition of the source of a table (see Sources).
     *
     * @return array<string, mixed>|null
     */
    public static function source(string $key): ?array
    {
        $table = static::tableOf($key);
        if (!isset($table)) {
            return null;
        }
        $policy = static::policy($table);
        $dbTable = getDBTableName($table);
        $date = $policy['date_column'];
        $dateKey = in_array($date, static::BASE_DATES, true) ? $dbTable . '.' . $date : static::columnKey($table, $date, $dbTable);
        return [
            'table' => $table->table_name, 'custom' => true, 'log' => false, 'date' => $dateKey,
            'kind' => \Exceedone\Exment\Model\DataArchive::KIND_TABLE_ROWS, 'custom_table_id' => $table->id,
            'label' => strval($table->table_view_name),
            'builder' => function (Carbon $before) use ($table, $policy, $dbTable, $dateKey): Builder {
                return static::query($table, $policy, $dbTable, $dateKey, $before);
            },
        ];
    }

    /** The key of a date column in a query: its index, or the value. */
    protected static function columnKey(CustomTable $table, string $column, string $dbTable): string
    {
        $custom = CustomColumn::getEloquent($column, $table);
        if (!isset($custom)) {
            return $dbTable . '.updated_at';
        }
        $key = $custom->getQueryKey();
        return $dbTable . '.' . $key;
    }

    /**
     * The rows of a table older than $before (by its date), kept by the filters of its view, without
     * the deleted rows, the rows with child rows and those in a relation n:n.
     *
     * @param array{older_days: int, trash_days: int, date_column: string, view_id: int|null} $policy
     */
    public static function query(CustomTable $table, array $policy, string $dbTable, string $dateKey, Carbon $before): Builder
    {
        $model = getModelName($table)::query()->withoutGlobalScopes();
        if (isset($policy['view_id'])) {
            $view = CustomView::find($policy['view_id']);
            if (isset($view) && intval($view->custom_table_id) === intval($table->id)) {
                $view->filterModel($model);
            }
        }
        $query = $model->toBase();
        $query->whereNull($dbTable . '.deleted_at')->where($dateKey, '<', $before);

        // the rows with child rows (1:n) stay
        foreach (CustomRelation::getRelationsByParent($table, RelationType::ONE_TO_MANY) as $relation) {
            $child = $relation->child_custom_table_cache;
            if (!isset($child)) {
                continue;
            }
            $childTable = getDBTableName($child);
            $query->whereNotExists(function ($sub) use ($childTable, $dbTable, $table) {
                $sub->from($childTable)->selectRaw('1')->whereColumn($childTable . '.parent_id', $dbTable . '.id')
                    ->where($childTable . '.parent_type', $table->table_name);
            });
        }
        // the rows in a relation n:n stay
        $relations = CustomRelation::getRelationsByParent($table, RelationType::MANY_TO_MANY)
            ->merge(CustomRelation::getRelationsByChild($table, RelationType::MANY_TO_MANY));
        foreach ($relations as $relation) {
            $pivot = $relation->getRelationName();
            $side = intval($relation->parent_custom_table_id) === intval($table->id) ? 'parent_id' : 'child_id';
            if (!\Schema::hasTable($pivot)) {
                continue;
            }
            $query->whereNotExists(function ($sub) use ($pivot, $side, $dbTable) {
                $sub->from($pivot)->selectRaw('1')->whereColumn($pivot . '.' . $side, $dbTable . '.id');
            });
        }
        return $query;
    }

    /**
     * Other tables whose columns select rows of this table (they show an archived row empty).
     *
     * @return array<int, string> "table: column"
     */
    public static function referencedBy(CustomTable $table): array
    {
        $out = [];
        foreach (CustomColumn::where('column_type', ColumnType::SELECT_TABLE)->get() as $column) {
            if (intval(array_get($column->options, 'select_target_table')) !== intval($table->id)) {
                continue;
            }
            $owner = $column->custom_table_cache;
            $out[] = (isset($owner) ? strval($owner->table_view_name) : '?') . ': ' . strval($column->column_view_name);
        }
        return $out;
    }

    // ============================================================ what belongs to the rows

    /**
     * The rows of the documents and comments, and the files, of the rows $ids.
     *
     * @param array<int, int|string> $ids
     * @return array{related: array<string, array<int, array<string, mixed>>>, files: array<int, array<string, mixed>>}
     */
    public static function belonging(CustomTable $table, array $ids): array
    {
        $related = [];
        // the columns of the values only (never the generated columns of the indexes)
        $columns = \Schema::getColumnListing('custom_values');
        foreach (static::RELATED as $name) {
            $related[$name] = [];
            $system = CustomTable::getEloquent($name);
            if (!isset($system)) {
                continue;
            }
            $rows = \DB::table(getDBTableName($system))->select($columns)->where('parent_type', $table->table_name)->whereIn('parent_id', $ids)->get();
            foreach ($rows as $row) {
                $related[$name][] = (array)$row;
            }
            // a system table whose JSON keeps no copy of the single-valued columns (CLEANED): the whole value
            if (count($related[$name]) > 0 && \Exceedone\Exment\Services\Storage\ShadowFreeRows::lackCopy($system)) {
                $related[$name] = \Exceedone\Exment\Services\Storage\ShadowFreeRows::withValues($system, getDBTableName($system), $related[$name]);
            }
        }
        $files = [];
        foreach (\DB::table('files')->where('parent_type', $table->table_name)->whereIn('parent_id', $ids)->get() as $row) {
            $files[] = (array)$row;
        }
        return ['related' => $related, 'files' => $files];
    }

    /** The disk of the files of the rows. */
    public static function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk(config('admin.upload.disk'));
    }

    /**
     * The path of a file (a row of "files") on its disk.
     *
     * @param array<string, mixed> $file
     */
    public static function pathOf(array $file): string
    {
        return path_join(strval($file['local_dirname'] ?? ''), strval($file['local_filename'] ?? ''));
    }

    /**
     * Delete what belonged to the rows $ids: the rows of the documents and comments, the rows of
     * "files" and the files themselves (those archived).
     *
     * @param array<int, int|string> $ids
     * @param array<string, true> $archivedFiles uuid => true
     */
    public static function deleteBelonging(CustomTable $table, array $ids, array $archivedFiles): void
    {
        foreach (static::RELATED as $name) {
            $system = CustomTable::getEloquent($name);
            if (isset($system)) {
                \DB::table(getDBTableName($system))->where('parent_type', $table->table_name)->whereIn('parent_id', $ids)->delete();
            }
        }
        $files = \DB::table('files')->where('parent_type', $table->table_name)->whereIn('parent_id', $ids)->get();
        foreach ($files as $file) {
            $file = (array)$file;
            if (!isset($archivedFiles[strval($file['uuid'])])) {
                continue;
            }
            \DB::table('files')->where('uuid', $file['uuid'])->delete();
            try {
                static::disk()->delete(static::pathOf($file));
            } catch (\Throwable $e) {
                \Log::warning('[Exment] data archive: a file was not deleted: ' . $e->getMessage());
            }
        }
    }
}
