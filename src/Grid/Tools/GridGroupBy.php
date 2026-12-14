<?php

namespace Exceedone\Exment\Grid\Tools;

use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Grid\Tools\ColumnSelector;

/**
 * "Group the rows by a column" toolbar button.
 *
 * Deliberately a client side grouping: the JS reorders the rows already
 * on the page and inserts a header row per distinct value. Nothing is
 * sent to the server, so it costs no query and cannot break a filter, a
 * sort or the paginator.
 *
 * That also fixes its ceiling, and the ceiling is the reason the label
 * says so out loud. Paging happens on the server, so a group counted
 * here counts the rows of the *current page* only - "in progress: 5" on
 * a 20-row page never means 5 in the whole table. Every menu entry
 * carries `common.grid_group_page` ("this page only") next to it so the
 * number is never read as a total. Real aggregation across the table is
 * what the summary view (SummaryGrid) is for.
 *
 * Grouping is keyed on the rendered cell text, not on the stored value:
 * the grid is the only thing the browser can see, and it is also what
 * the user is reading, so two rows group together exactly when they look
 * the same.
 */
class GridGroupBy extends ColumnSelector
{
    /**
     * Key of the per-table state around the grouping: the folded groups
     * (sessionStorage - they hold cell values, which are data).
     *
     * The chosen column itself is kept per view under viewStorageKey, in
     * localStorage like the pinned columns, so it is still there after the
     * browser is closed (#3022). It is a column name, not data.
     *
     * @var string
     */
    protected $storageKey;

    /**
     * Key of the per-view part ({table}.u{user}.v{view suuid}, see
     * DefaultGrid::gridViewStorageKey). Null keeps everything on storageKey.
     *
     * @var string|null
     */
    protected $viewStorageKey;

    /**
     * @param Grid $grid
     * @param string $storageKey
     * @param string|null $viewStorageKey
     */
    public function __construct(Grid $grid, string $storageKey, ?string $viewStorageKey = null)
    {
        parent::__construct($grid);

        $this->storageKey = $storageKey;
        $this->viewStorageKey = $viewStorageKey;
    }

    /**
     * The data-view-key attribute, or nothing when there is no view key.
     *
     * @return string
     */
    protected function viewKeyAttribute(): string
    {
        if (!isset($this->viewStorageKey) || $this->viewStorageKey === '') {
            return '';
        }
        return ' data-view-key="' . e($this->viewStorageKey) . '"';
    }

    /**
     * @return string
     */
    public function render()
    {
        $columns = $this->getGridColumns();
        if ($columns->isEmpty()) {
            return '';
        }

        $gridId = e($this->grid->tableID);
        $key = e($this->storageKey);
        $viewKey = $this->viewKeyAttribute();
        $title = e(exmtrans('common.grid_group'));
        $page = e(exmtrans('common.grid_group_page'));
        $scope = e(exmtrans('common.grid_group_scope', ['page' => exmtrans('common.grid_group_page')]));
        $none = e(exmtrans('common.grid_group_none'));

        $items = <<<HTML
<li><a class="dropdown-item exm-group-item active" href="#" data-col="">
    <i class="fa fa-check"></i><span>{$none}</span>
</a></li>
<li><hr class="dropdown-divider"></li>
HTML;

        foreach ($columns as $name => $label) {
            $name = e($name);
            $label = e($label);
            $items .= <<<HTML
<li><a class="dropdown-item exm-group-item" href="#" data-col="{$name}">
    <i class="fa fa-check"></i><span>{$label}</span>
</a></li>
HTML;
        }

        return <<<HTML
<div class="btn-group exm-grid-tool exm-grid-group" data-grid="{$gridId}" data-key="{$key}"{$viewKey}
    data-page-label="{$page}">
    <button type="button" class="btn btn-sm btn-default dropdown-toggle exm-group-btn"
        data-bs-toggle="dropdown" aria-expanded="false" title="{$title}" aria-label="{$title}">
        <i class="fa fa-layer-group"></i>
    </button>
    <ul class="dropdown-menu dropdown-menu-end shadow exm-group-menu">
        <li><h6 class="dropdown-header">{$title}<small>{$scope}</small></h6></li>
        {$items}
    </ul>
</div>
HTML;
    }
}
