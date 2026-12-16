<?php

namespace Exceedone\Exment\Grid\Tools;

use ExmentAdminCore\Admin\Grid\Tools\AbstractTool;
use Exceedone\Exment\ColumnItems\WorkflowItem;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\Workflow;

/**
 * "Waiting for me": one click to the data of a table with a workflow that waits for an action of
 * the user.
 *
 * It builds nothing: it is a link to the same list with the filter "work users" of the filter panel
 * switched on (SystemColumn::WORKFLOW_WORK_USERS, FilterOption::WORKFLOW_EQ_WORK_USER). The panel is
 * closed at first, so a person who approves did not find it. No query is added to the list: the
 * button does not count.
 *
 * While the filter is on, the button is highlighted and leads back to the list without it.
 */
class GridMyWorkflowTasks extends AbstractTool
{
    /** @var CustomTable */
    protected $custom_table;

    /** @var CustomView|null */
    protected $custom_view;

    public function __construct(CustomTable $custom_table, ?CustomView $custom_view)
    {
        $this->custom_table = $custom_table;
        $this->custom_view = $custom_view;
    }

    /**
     * Whether the list offers the button: the table has a workflow today, and the filter panel of
     * this list has the filter "work users" (not switched off in the system settings; a view with
     * filters of its own offers only those).
     */
    public static function available(CustomTable $custom_table, ?CustomView $custom_view): bool
    {
        if (is_null(\Exment::user())) {
            return false;
        }
        if (is_null(Workflow::getWorkflowByTable($custom_table))) {
            return false;
        }
        if ($custom_table->gridFilterDisable(SystemColumn::WORKFLOW_WORK_USERS)) {
            return false;
        }
        if (isset($custom_view) && count($custom_view->custom_view_grid_filters) > 0) {
            return false;
        }
        // the deleted data: no action of a workflow runs there
        if (request()->get('_scope_') == 'trashed') {
            return false;
        }
        return true;
    }

    /**
     * The key of the request the filter "work users" of the filter panel reads.
     */
    public static function filterKey(CustomTable $custom_table): string
    {
        return strval(WorkflowItem::getItem($custom_table, SystemColumn::WORKFLOW_WORK_USERS)->index());
    }

    /**
     * Whether the list is filtered by it now.
     */
    public function isOn(): bool
    {
        return !is_nullorempty(request()->get(static::filterKey($this->custom_table)));
    }

    /**
     * The list with the filter on (or, while it is on, without it). The view stays.
     */
    public function url(bool $on): string
    {
        $query = [];
        if (isset($this->custom_view) && !is_nullorempty($this->custom_view->suuid)) {
            $query['view'] = $this->custom_view->suuid;
        }
        if ($on) {
            // as the checkbox of the filter panel sends it
            $query[static::filterKey($this->custom_table)] = ['1'];
            $query['execute_filter'] = '1';
        }
        return admin_urls_query('data', $this->custom_table->table_name, $query);
    }

    /**
     * @return string
     */
    public function render()
    {
        $on = $this->isOn();
        $url = e($this->url(!$on));
        $label = e(exmtrans('workflow.my_tasks.label'));
        $title = e(exmtrans($on ? 'workflow.my_tasks.help_on' : 'workflow.my_tasks.help'));
        $class = $on ? 'btn-primary active' : 'btn-default';
        $pressed = $on ? 'true' : 'false';

        return <<<HTML
<div class="btn-group exm-grid-tool">
    <a href="{$url}" class="btn btn-sm {$class} d-flex align-items-center exm-my-workflow-tasks" title="{$title}" aria-pressed="{$pressed}">
        <i class="fa fa-sitemap p-1"></i><span>&nbsp;{$label}</span>
    </a>
</div>
HTML;
    }
}
