<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\System;

/**
 * The order of a list of data that nobody sorted (ISS02977).
 *
 * A view without sorts and no sort in the request gave a list with no ORDER BY at all: the rows
 * of page 1 were whatever MySQL read first (with the index of deleted_at: the oldest), and a new
 * row was not on page 1, or showed there later when MySQL chose another index. Now:
 * - such a list is sorted by id, newest first by default (the system setting "grid_default_order")
 * - every page of the data is sorted by id last (ExtendedBuilder), so rows with the same value of
 *   the sorted column keep their place from one page to the next
 */
class ListOrder
{
    public const NEWEST = 'desc';
    public const OLDEST = 'asc';

    /**
     * The order of a list nobody sorted: "desc" (newest first, the default) or "asc".
     */
    public static function direction(): string
    {
        $value = System::grid_default_order();
        return $value === static::OLDEST ? static::OLDEST : static::NEWEST;
    }

    /**
     * @return array<string, string> the choices of the system setting
     */
    public static function options(): array
    {
        return [
            static::NEWEST => strval(exmtrans('system.grid_default_order_options.desc')),
            static::OLDEST => strval(exmtrans('system.grid_default_order_options.asc')),
        ];
    }

    /**
     * Sort the list by id when neither the request (the header of a column) nor the view sorts it.
     * The sort of the header replaces it (the grid resets its orderBy first).
     *
     * @param mixed $model the model of the grid (ExmentAdminCore\Admin\Grid\Model)
     */
    public static function applyDefault($model, CustomTable $table, CustomView $view): void
    {
        if (request()->has('_sort') || count($view->custom_view_sorts_cache) > 0) {
            return;
        }
        $model->orderBy(getDBTableName($table) . '.id', static::direction());
    }
}
