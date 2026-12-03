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
        $direction = 'asc';
        foreach ((array)($this->query->orders ?? []) as $order) {
            $column = strval($order['column'] ?? '');
            if (in_array(str_replace('`', '', $column), [$table . '.id', 'id'], true)) {
                return;
            }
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
}
