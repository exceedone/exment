<?php

namespace Exceedone\Exment\Grid;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use ExmentAdminCore\Admin\Grid;
use Illuminate\Contracts\Support\Renderable;

/**
 * What to do next on a data list with no row.
 *
 * The table of admin-core draws its header and nothing else when there is no row (its
 * `grid.empty-grid` picture is only used by the "choose" dialogs). A new user cannot tell an
 * empty table from a list that failed to load, and is not told where to start.
 *
 * It is put after the grid in the same row of the page, and is rendered after it: by then
 * the grid has read its page, so nothing is counted a second time. It writes nothing when
 * the list has rows.
 *
 * - no condition:                      "no data yet" + the "New" button (with the right to create)
 * - a search / a filter / the trash:   "nothing matches" + "clear the conditions"
 * - a view with conditions of its own: "nothing matches this view" + the "New" button
 */
class EmptyListHint implements Renderable
{
    /** @var Grid */
    protected $grid;

    /** @var CustomTable */
    protected $custom_table;

    /** @var CustomView */
    protected $custom_view;

    /**
     * The request keys of the filters of the grid. They are only known after the grid has
     * been built (DefaultGrid::setAdminFilterAndRemember), so they are asked for at render.
     *
     * @var \Closure
     */
    protected $filterKeys;

    /**
     * @param Grid $grid
     * @param CustomTable $custom_table
     * @param CustomView $custom_view
     * @param \Closure $filterKeys returns array<int, string|null>
     */
    public function __construct(Grid $grid, CustomTable $custom_table, CustomView $custom_view, \Closure $filterKeys)
    {
        $this->grid = $grid;
        $this->custom_table = $custom_table;
        $this->custom_view = $custom_view;
        $this->filterKeys = $filterKeys;
    }

    /**
     * @return string
     */
    public function render()
    {
        if (!$this->isEmptyList()) {
            return '';
        }

        $keys = $this->activeConditionKeys();
        $clear_url = null;
        $create_url = null;
        $guide = null;
        if (count($keys) > 0) {
            $message = exmtrans('custom_value.empty_list.no_match');
            $clear_url = $this->urlWithout($keys);
        } else {
            $message = $this->viewNarrows()
                ? exmtrans('custom_value.empty_list.no_match_view')
                : exmtrans('custom_value.empty_list.no_data');
            // the same check and the same URL as the "New" button of the list
            // (DefaultGrid::manageMenuToolButton, custom-value.new-button)
            if ($this->custom_table->enableCreate(true) === true) {
                $create_url = admin_url('data/' . $this->custom_table->table_name . '/create');
                $guide = exmtrans('custom_value.empty_list.create_guide', ['new' => trans('admin.new')]);
            }
        }

        return view('exment::custom-value.empty-list', [
            'message' => $message,
            'guide' => $guide,
            'clear_url' => $clear_url,
            'create_url' => $create_url,
        ])->render();
    }

    /**
     * No row at all with the conditions of the request (not only on this page).
     *
     * @return bool
     */
    protected function isEmptyList(): bool
    {
        /** @var mixed $paginator the paginator, after the grid has read its page */
        $paginator = $this->grid->model()->eloquent();
        if ($paginator instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
            return intval($paginator->total()) === 0;
        }
        // rows that come later (the "lazy" list): nothing is known here
        if ($this->grid->isLazyLoad()) {
            return false;
        }
        $rows = $this->grid->rows();
        return is_null($rows) || $rows->isEmpty();
    }

    /**
     * The keys of the query that narrow the list now: the free word, the filters of the
     * grid that have a value, and the scope (the deleted data).
     *
     * @return array<int, string>
     */
    protected function activeConditionKeys(): array
    {
        $query = request()->query();
        $keys = [];
        foreach ([Grid::getSearchKey(), '_scope_'] as $key) {
            if (!$this->isEmptyValue(array_get($query, $key))) {
                $keys[] = $key;
            }
        }
        foreach (call_user_func($this->filterKeys) as $key) {
            if (is_nullorempty($key)) {
                continue;
            }
            // a dotted key reaches the browser as `a[b]`: the parameter is the part before the dot
            $key = explode('.', strval($key))[0];
            if (!$this->isEmptyValue(array_get($query, $key))) {
                $keys[] = $key;
            }
            if (boolval(array_get($query, 'isnull-' . $key))) {
                $keys[] = 'isnull-' . $key;
            }
        }
        return array_values(array_unique($keys));
    }

    /**
     * The view itself shows a part of the data: it has conditions, or the list was opened
     * from a line of a summary view.
     *
     * @return bool
     */
    protected function viewNarrows(): bool
    {
        if (!is_nullorempty(request()->query('group_key'))) {
            return true;
        }
        return count($this->custom_view->custom_view_filters) > 0;
    }

    /**
     * @param mixed $value
     * @return bool
     */
    protected function isEmptyValue($value): bool
    {
        if (is_array($value)) {
            return count(array_filter($value, function ($v) {
                return !is_nullorempty($v);
            })) === 0;
        }
        return is_nullorempty($value);
    }

    /**
     * The list as it is now (the view, the sort, the rows per page) without the conditions.
     *
     * @param array<int, string> $keys
     * @return string
     */
    protected function urlWithout(array $keys): string
    {
        $query = request()->query();
        foreach ($keys as $key) {
            unset($query[$key]);
        }
        unset($query['page'], $query['execute_filter'], $query['_pjax']);

        $url = url()->current();
        return empty($query) ? $url : $url . '?' . http_build_query($query);
    }
}
