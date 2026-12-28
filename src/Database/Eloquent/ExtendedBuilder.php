<?php

namespace Exceedone\Exment\Database\Eloquent;

use Closure;
use Exceedone\Exment\Database\ExtendedBuilderTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator;

/**
 * @template TModelClass of \Illuminate\Database\Eloquent\Model
 * @extends Builder<TModelClass>
 */
class ExtendedBuilder extends Builder
{
    use ExtendedBuilderTrait;

    /**
     * The query under the model, taken out of it: its rows are not models, so their `value` is read whole as with
     * DB::table() (Query\ReadsWholeValue).
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public function toBase()
    {
        $query = parent::toBase();
        if ($query instanceof \Exceedone\Exment\Database\Query\ExtendedBuilder && $query->ofModel) {
            $query = clone $query;
            $query->ofModel = false;
        }
        return $query;
    }

    /**
     * `pluck('value')` of a table whose JSON keeps no copy of the single-valued columns: the values of the models, each made
     * of its typed columns. Laravel makes a model of `value` alone.
     *
     * @param mixed $column
     * @param string|null $key
     * @return \Illuminate\Support\Collection<array-key, mixed>
     */
    public function pluck($column, $key = null)
    {
        $model = $this->model;
        if (!is_string($column) || \Illuminate\Support\Str::afterLast(str_replace('`', '', $column), '.') !== 'value' || !($model instanceof \Exceedone\Exment\Model\CustomValue)
            || !\Exceedone\Exment\Services\Storage\ShadowlessQuery::appliesTo($model->custom_table)) {
            return parent::pluck($column, $key);
        }
        $rows = $this->get($key === null ? [$column] : [$column, $key . ' as exment_pluck_key'])->toBase();
        return $key === null ? $rows->map(fn ($row) => $row->value)
            : $rows->mapWithKeys(fn ($row) => [strval($row->getAttributes()['exment_pluck_key'] ?? '') => $row->value]);
    }

    /**
     * A count for the page links that took so long (ms) marks its table as slow to count: the
     * counts of that table are then kept KEPT_COUNT_SECONDS for the same query (the next pages,
     * the next opening). A table quick to count is counted each time, as before.
     *
     * @var int
     */
    public static $slowCountMs = 100;

    /** How long a count of a table slow to count is kept (seconds). */
    public const KEPT_COUNT_SECONDS = 60;

    /** How long a table is known as slow to count (seconds). */
    public const SLOW_TABLE_SECONDS = 86400;

    /**
     * The count for the page links. For a table slow to count (a count took $slowCountMs), the
     * count is kept for the same query (its SQL with its values: the filters and the permission
     * of the user) and the same last id of the table (a row added: counted again), on this site.
     * A row deleted or changed can be counted a minute late: only the numbers of the page links.
     */
    protected function countForPagination(): int
    {
        $base = $this->toBase();
        $site = substr(hash('sha256', strval(config('app.key'))), 0, 16);
        $slowKey = 'exment_slow_count:' . $site . ':' . strval($this->model->getTable());
        $keyOf = function () use ($base, $site): string {
            $last = $this->model->newQueryWithoutScopes()->toBase()->max($this->model->getQualifiedKeyName());
            return 'exment_kept_count:' . $site . ':' . hash('sha256', $base->toSql() . "\0" . json_encode($base->getBindings()) . "\0" . strval($last));
        };
        try {
            if (\Cache::get($slowKey)) {
                $kept = \Cache::get($keyOf());
                if (is_int($kept)) {
                    return $kept;
                }
            }
        } catch (\Throwable $e) {
            // no cache: counted
        }
        $start = microtime(true);
        $count = intval($base->getCountForPagination());
        if ((microtime(true) - $start) * 1000 >= static::$slowCountMs) {
            try {
                \Cache::put($slowKey, true, static::SLOW_TABLE_SECONDS);
                \Cache::put($keyOf(), $count, static::KEPT_COUNT_SECONDS);
            } catch (\Throwable $e) {
                // no cache: counted each time
            }
        }
        return $count;
    }

    /**
     * Paginate the given query.
     *
     * @param  int|null|\Closure  $perPage
     * @param  array<mixed>|string  $columns
     * @param  string  $pageName
     * @param  int|null  $page
     * @param  \Closure|int|null  $total
     * @return \Illuminate\Pagination\LengthAwarePaginator
     *
     * @throws \InvalidArgumentException
     */
    public function paginate($perPage = null, $columns = ['*'], $pageName = 'page', $page = null, $total = null)
    {
        $page = $page ?: Paginator::resolveCurrentPage($pageName);

        // a grouped query (a summary view): its groups read once (ISS00064)
        if (is_null($total) && !is_null($paginator = $this->paginateGroupsOnce($perPage, $columns, $pageName, $page))) {
            return $paginator;
        }

        $total = value($total) ?? $this->countForPagination();

        $perPage = value($perPage, $total) ?: $this->model->getPerPage();

        $results = $total
            ? $this->executeQuery($page, $perPage, $columns, null, intval($total))
            : $this->model->newCollection();

        return $this->paginator($results, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    /**
     * The page of a grouped query (a summary view) from one read of its groups, instead of a count of
     * the groups (`select count(*) from (... group by ...)`) and then the page: both read every row,
     * and the count was half the time of a summary (ISS00064, a million rows: the same GROUP BY twice).
     * The groups are few as a rule (a status, a month); up to `exment.summary_fetch_all_max`
     * (10,000) of them are read and the page is taken from them. Not a grouped query: null, and
     * paginate() counts as before.
     *
     * More groups than that: the groups are counted, and the page is still taken from the groups
     * read when it is among them (the first pages), so the GROUP BY runs twice as in 7.3, not three
     * times. The groups are read as plain rows; only the rows of the page are made models (10,001
     * models made and thrown away made a summary of that many groups 27% slower than 7.3).
     *
     * @param  int|null|\Closure  $perPage
     * @param  array<int, string>|string  $columns
     * @return \Illuminate\Pagination\LengthAwarePaginator<int, mixed>|null
     */
    protected function paginateGroupsOnce($perPage, $columns, string $pageName, int $page): ?\Illuminate\Pagination\LengthAwarePaginator
    {
        $base = $this->getQuery();
        if (!isset($base->groups) || count($base->groups) === 0 || !is_null($base->limit) || !is_null($base->offset)) {
            return null;
        }
        $max = intval(config('exment.summary_fetch_all_max', 10000));
        if ($max < 1) {
            return null;
        }
        // as get() reads them (scopes, eager loads), but plain rows until the page is known
        $builder = $this->applyScopes();
        $rows = (clone $builder->getQuery())->limit($max + 1)->get($columns)->all();
        $total = count($rows) > $max ? $this->countForPagination() : count($rows);
        $perPage = intval(value($perPage, $total) ?: $this->model->getPerPage());
        $offset = max(0, ($page - 1) * $perPage);
        if ($total === 0) {
            $results = $this->model->newCollection();
        } elseif ($offset + $perPage <= count($rows) || count($rows) <= $max) {
            $models = $builder->hydrate(array_slice($rows, $offset, $perPage))->all();
            if (count($models) > 0) {
                $models = $builder->eagerLoadRelations($models);
            }
            $results = $this->applyAfterQueryCallbacks($builder->getModel()->newCollection($models));
        } else {
            // a page after the groups read
            $results = $this->executeQuery($page, $perPage, $columns);
        }
        return $this->paginator($results, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    /**
     * A page without counting all (no total): the same records as paginate() - read the same
     * way - and one more, to know whether there is a next page (ISS02885).
     *
     * @param  int|null  $perPage
     * @param  array|string  $columns
     * @param  string  $pageName
     * @param  int|null  $page
     * @return \Illuminate\Pagination\Paginator
     */
    // @phpstan-ignore-next-line
    public function simplePaginate($perPage = null, $columns = ['*'], $pageName = 'page', $page = null)
    {
        $page = $page ?: Paginator::resolveCurrentPage($pageName);

        // a number, as paginate() gives it (the count of the request is text)
        $perPage = intval($perPage ?: $this->model->getPerPage());

        $results = $this->executeQuery($page, $perPage, $columns, $perPage + 1);

        return $this->simplePaginator($results, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    /**
     * @param int|null $limit how many from the first of the page (default: the page)
     * @param int|null $total how many rows there are, when they were counted
     */
    // @phpstan-ignore-next-line
    protected function executeQuery($page, $perPage, $columns, ?int $limit = null, ?int $total = null)
    {
        if (isset($this->query->groups) && count($this->query->groups) > 0) {
            return $this->forPage($page, $perPage)->limit($limit ?? $perPage)->get($columns);
        }
        $table = $this->model->getTable();
        $this->orderByIdLast($table);
        $_query = clone $this;
        // Inline the bindings of the cloned query (not of $this: select() above drops the "select" bindings
        // such as withCount / selectRaw / selectSub from the clone, so the bindings of $this would be shifted).
        // toRawSql() quotes every string with the connection's escaping and leaves only int/float unquoted,
        // so a string value such as '01' stays a string. Inlining it as the number 01 made
        // FIND_IN_SET(01, '01') fail and emptied the later pages (#1718).
        $inner = $_query->select($table . '.id as sid')->forPage($page, $perPage)->limit($limit ?? $perPage)->toBase();
        $this->hintThePage($inner, $total, intval($page) * intval($perPage));
        $query = $inner->toRawSql();
        return $this->join(\DB::raw('(' . $query . ') s'), function ($join) use ($table) {
            $join->whereRaw($table . '.id in (s.sid)');
        })->get($columns);
    }

    /**
     * The ids of a page of a converted table do not read the index of deleted_at alone: with a filter on MariaDB, and
     * sorted by a column on MySQL too; the index of the sort is not walked for the few rows that meet the filter
     * (StorageListIndexHint, ISS00064). Any trouble: the query as it is.
     */
    protected function hintThePage(\Illuminate\Database\Query\Builder $inner, ?int $total = null, int $upTo = 0): void
    {
        if (!($this->model instanceof \Exceedone\Exment\Model\CustomValue)) {
            return;
        }
        try {
            $table = $this->model->custom_table;
            if ($table instanceof \Exceedone\Exment\Model\CustomTable) {
                \Exceedone\Exment\Services\Storage\StorageListIndexHint::apply($inner, $table, $total, $upTo);
            }
        } catch (\Throwable $e) {
            // no hint
        }
    }

    /**
     * The rows of the data are sorted by id last (ISS02977): without it, the rows with the same
     * value of the sorted column (or all of them, when nothing is sorted) come in the order MySQL
     * reads them, which a page and the next one do not share. In the direction of the last sort
     * (ascending when nothing is sorted): "order by a desc, id asc" keeps MySQL from walking an index
     * of the sorted column backwards, and it sorts every row instead (ISS00064: a million rows, 1.4 s
     * against 0.5 ms with "id desc"). The list nobody sorted gets its order from ListOrder before this.
     */
    protected function orderByIdLast(string $table): void
    {
        if (!($this->model instanceof \Exceedone\Exment\Model\CustomValue)) {
            return;
        }
        // the id sorted already (a sort of the view or of the header by id, an "orderby=id" of the
        // API): not twice. SQL Server refuses a column twice in ORDER BY ("A column has been
        // specified more than once in the order by list"); MySQL took it.
        if (static::sortsById($this, $table)) {
            return;
        }
        $direction = 'asc';
        foreach ((array)($this->query->orders ?? []) as $order) {
            if (isset($order['direction'])) {
                $direction = strtolower(strval($order['direction'])) === 'desc' ? 'desc' : 'asc';
            } elseif (($order['type'] ?? '') === 'Raw') {
                // orderByRaw(): the sorts of a view, of a header of the list, of a column cast
                // ("... desc"); the direction is the last word of its SQL
                $direction = preg_match('/\bdesc\s*$/i', strval($order['sql'] ?? '')) ? 'desc' : 'asc';
            }
        }
        $this->orderBy($table . '.id', $direction);
    }

    /**
     * The id sorted last, as the pages of the list are (orderByIdLast), for a reader of all the
     * rows of the list in its order (the export: ExportBatchReader).
     *
     * @return $this
     */
    public function withIdOrderedLast()
    {
        $this->orderByIdLast($this->model->getTable());
        return $this;
    }

    /**
     * Whether the query is sorted by the id of the table already: "id" or "<table>.id", quoted or
     * not (`id`, [id], "id"), in either direction, by an orderBy() or an orderByRaw() (the sorts of
     * a view and of a header are raw: "[exm__x].[id] desc" on SQL Server). A sort by id added
     * after such a query is the same column twice, which SQL Server refuses.
     *
     * @param \Illuminate\Database\Eloquent\Builder<covariant \Illuminate\Database\Eloquent\Model>|\Illuminate\Database\Query\Builder $query
     */
    public static function sortsById($query, string $table): bool
    {
        $base = $query instanceof \Illuminate\Database\Eloquent\Builder ? $query->getQuery() : $query;
        $ids = [strtolower($table . '.id'), 'id'];
        foreach ((array)($base->orders ?? []) as $order) {
            $order = (array)$order;
            if (($order['type'] ?? '') === 'Raw') {
                // the parts of the raw sort; a part with a comma of a function is not the id anyway
                $parts = explode(',', strval($order['sql'] ?? ''));
            } else {
                $column = $order['column'] ?? '';
                if ($column instanceof \Illuminate\Contracts\Database\Query\Expression) {
                    $column = $base->getGrammar()->getValue($column);
                }
                $parts = [is_scalar($column) ? strval($column) : ''];
            }
            foreach ($parts as $part) {
                $name = preg_replace('/\s+(asc|desc)$/i', '', trim($part)) ?? '';
                if (in_array(strtolower(str_replace(['`', '[', ']', '"', ' '], '', $name)), $ids, true)) {
                    return true;
                }
            }
        }
        return false;
    }
}
