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
     * Paginate the given query.
     *
     * @param  int|null|\Closure  $perPage
     * @param  array|string  $columns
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

        $total = value($total) ?? $this->toBase()->getCountForPagination();

        $perPage = value($perPage, $total) ?: $this->model->getPerPage();

        $results = $total
            ? $this->executeQuery($page, $perPage, $columns)
            : $this->model->newCollection();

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
     */
    // @phpstan-ignore-next-line
    protected function executeQuery($page, $perPage, $columns, ?int $limit = null)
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
        $query = $_query->select($table . '.id as sid')->forPage($page, $perPage)->limit($limit ?? $perPage)->toBase()->toRawSql();
        return $this->join(\DB::raw('(' . $query . ') s'), function ($join) use ($table) {
            $join->whereRaw($table . '.id in (s.sid)');
        })->get($columns);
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
