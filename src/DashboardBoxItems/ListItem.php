<?php

namespace Exceedone\Exment\DashboardBoxItems;

use ExmentAdminCore\Admin\Widgets\Table as WidgetTable;
use ExmentAdminCore\Admin\Grid\Linker;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\ViewKindType;

class ListItem implements ItemInterface
{
    use TableItemTrait;

    // @phpstan-ignore-next-line
    protected $dashboard_box;

    // @phpstan-ignore-next-line
    protected $custom_table;

    // @phpstan-ignore-next-line
    protected $custom_view;

    // @phpstan-ignore-next-line
    protected $paginate;

    // @phpstan-ignore-next-line
    public function __construct($dashboard_box)
    {
        $this->dashboard_box = $dashboard_box;

        $table_id = array_get($this->dashboard_box, 'options.target_table_id');
        $view_id = array_get($this->dashboard_box, 'options.target_view_id');

        // get table and view
        $this->custom_table = CustomTable::getEloquent($table_id);
        $this->custom_view = CustomView::getEloquent($view_id);

        if (!isset($this->custom_table)) {
            return;
        }

        if (!isset($this->custom_view)) {
            return;
        }
    }

    /**
     * get header
     */
    // @phpstan-ignore-next-line
    public function header()
    {
        return $this->tableheader();
    }

    /**
     * get body
     * *this function calls from non-value method. So please escape if not necessary unescape.
     */
    // @phpstan-ignore-next-line
    public function body()
    {
        // get paginate
        $this->setPaginate();

        if (($result = $this->hasPermission()) !== true) {
            return $result;
        }

        $datalist = $this->paginate->items();

        // get widget table
        $option = [
            'action_callback' => function (&$link, $custom_table, $data) {
                if (count($custom_table->getRelationTables()) > 0) {
                    $link .= (new Linker())
                    ->url($data->getRelationSearchUrl(true))
                    ->icon('fa-compress')
                    ->tooltip(exmtrans('search.header_relation'));
                }
            }
        ];
        list($headers, $bodies, $columnStyles, $columnClasses) = $this->custom_view->convertDataTable($datalist, $option);
        list($headers, $bodies, $columnStyles, $columnClasses) = static::actionsFirst($headers, $bodies, $columnStyles, $columnClasses);

        $widgetTable = new WidgetTable($headers, $bodies);
        $widgetTable->class('table table-hover');
        $widgetTable->setColumnStyle($columnStyles);
        $widgetTable->setColumnClasses($columnClasses);

        return $widgetTable->render();
    }

    /**
     * The action column (show, edit) first in the modern design, as the data list page puts
     * it on the left (#2273). convertDataTable() adds it last, with no style or class of its
     * own: there is one when there is a header more than the classes of the columns.
     *
     * @param array<mixed> $headers
     * @param array<mixed> $bodies
     * @param array<mixed> $columnStyles
     * @param array<mixed> $columnClasses
     * @return array{0: array<mixed>, 1: array<mixed>, 2: array<mixed>, 3: array<mixed>}
     */
    public static function actionsFirst(array $headers, array $bodies, array $columnStyles, array $columnClasses): array
    {
        if (!\Exment::isModernUi() || count($headers) <= count($columnClasses) || count($headers) < 2) {
            return [$headers, $bodies, $columnStyles, $columnClasses];
        }
        array_unshift($headers, array_pop($headers));
        foreach ($bodies as $index => $row) {
            if (is_array($row) && count($row) === count($headers)) {
                array_unshift($row, array_pop($row));
                $bodies[$index] = $row;
            }
        }
        // the cells after it keep their own styles and classes
        $columnStyles = array_merge([''], array_values($columnStyles));
        $columnClasses = array_merge(['column-__actions__'], array_values($columnClasses));
        return [$headers, $bodies, $columnStyles, $columnClasses];
    }

    /**
     * get footer
     * *this function calls from non-value method. So please escape if not necessary unescape.
     */
    // @phpstan-ignore-next-line
    public function footer()
    {
        // get paginate
        $this->setPaginate();

        if (($result = $this->hasPermission()) !== true) {
            return null;
        }

        // add link
        return $this->paginate->links('exment::search.links')->toHtml();
    }


    /**
     * set laravel admin embeds option
     */
    // @phpstan-ignore-next-line
    public static function setAdminOptions(&$form, $dashboard)
    {
        $form->select('pager_count', trans("admin.show"))
            ->required()
            ->options(getPagerOptions(true, Define::PAGER_DATALIST_COUNTS))
            ->disableClear()
            ->default(0);

        $form->select('target_table_id', exmtrans("dashboard.dashboard_box_options.target_table_id"))
            ->required()
            ->options(CustomTable::filterList(null, [
                'permissions' => Permission::AVAILABLE_VIEW_CUSTOM_VALUE,
            ])->pluck('table_view_name', 'id'))
            ->attribute([
                'data-linkage' => json_encode(['options_target_view_id' => admin_urls('dashboardbox', 'table_views', DashboardBoxType::LIST)]),
                'data-linkage-expand' => json_encode(['dashboard_suuid' => $dashboard->suuid])
            ]);

        $form->select('target_view_id', exmtrans("dashboard.dashboard_box_options.target_view_id"))
            ->required()
            ->options(function ($value, $field, $model) use ($dashboard) {
                return ListItem::getCustomViewSelectOptions($value, $field, $model, $dashboard);
            });
    }

    /**
     * saving event
     */
    // @phpstan-ignore-next-line
    public static function saving(&$form)
    {
    }

    // @phpstan-ignore-next-line
    public static function getItem(...$args)
    {
        list($dashboard_box) = $args + [null];
        return new self($dashboard_box);
    }

    /** How long the count of a list box is kept (seconds): only the numbers of the page links. */
    public const COUNT_KEEP_SECONDS = 60;

    /**
     * The count of the rows of the box, for its page links. Counting a big table (with its
     * filters) can take longer than reading the rows of the page, on every opening of the
     * dashboard, so it is kept COUNT_KEEP_SECONDS for the same query (this box, its filters,
     * the user's permission: the SQL with its values) on this site. The rows are read each time.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> $query
     */
    protected function countKept($query): int
    {
        $count = function () use ($query): int {
            return intval($query->toBase()->getCountForPagination());
        };
        try {
            $base = $query->toBase();
            $key = 'exment_dashbox_count:' . substr(hash('sha256', strval(config('app.key'))), 0, 16) . ':' . $this->dashboard_box->suuid . ':'
                . hash('sha256', $base->toSql() . "\0" . json_encode($base->getBindings()));
            return intval(\Cache::remember($key, static::COUNT_KEEP_SECONDS, $count));
        } catch (\Throwable $e) {
            return $count();
        }
    }

    /**
     * Whether the query groups its rows (a summary view): such a page is read by paginate()
     * without a count of its own.
     *
     * @param \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> $query
     */
    protected static function isGrouped($query): bool
    {
        $base = $query->getQuery();
        return !empty($base->groups) && $query instanceof \Exceedone\Exment\Database\Eloquent\ExtendedBuilder;
    }

    /**
     * set paginate
     */
    // @phpstan-ignore-next-line
    protected function setPaginate()
    {
        if (isset($this->paginate)) {
            return;
        }

        // if table not found, break
        if (!isset($this->custom_table) || !isset($this->custom_view)) {
            return;
        }

        // if not access permission
        if (!$this->custom_table->hasPermission()) {
            return;
        }

        // create model for getting data --------------------------------------------------
        $query = $this->custom_table->getValueModel()::query();
        $this->custom_view->getQuery($query);

        // pager count
        $pager_count = $this->dashboard_box->getOption('pager_count');
        if (!isset($pager_count) || $pager_count == 0) {
            $pager_count = System::datalist_pager_count() ?? 5;
        }

        $this->custom_table->setQueryWith($query, $this->custom_view);

        // get data: the rows each time, the count for the page links kept a moment (countKept).
        // A grouped query (a summary view) is left to paginate() without a count: it reads its
        // groups once and takes the page and the count from them (ExtendedBuilder::paginateGroupsOnce()).
        // With the count given here the same GROUP BY ran twice, once for the count and once for
        // the page - each a read of every row of the table (ISS03038).
        if (static::isGrouped($query)) {
            $this->paginate = $query->paginate($pager_count, ['*'], 'page');
        } else {
            $this->paginate = $query->paginate($pager_count, ['*'], 'page', null, function () use ($query) {
                return $this->countKept($query);
            });
        }

        $this->prefetchReferences($this->paginate->getCollection(), $this->custom_view->custom_view_columns_cache);
        $this->prefetchAuthoritables($this->paginate->getCollection());
    }

    /**
     * The shares of the rows of the page, read in one query for the edit link of each row
     * (CustomView::convertDataTable() asks enableEdit() per row), as the data list does
     * (DefaultGrid::manageRowAction()). A user who may not edit every row of the table read
     * them once or twice per row.
     *
     * The shares are kept for the request by table (CustomTable::setGridAuthoritable()) and
     * answer for the rows of this page only. A box is drawn in a request of its own
     * (DashboardBoxController::getHtml()), and nothing else there asks the shares of another
     * row of this table: a parent is a row of another table (a relation is never to the table
     * itself). An aggregate view draws no edit link.
     *
     * @param \Illuminate\Support\Collection<int, mixed> $rows
     * @return void
     */
    protected function prefetchAuthoritables($rows)
    {
        if ($this->custom_view->view_kind_type == ViewKindType::AGGREGATE || $rows->isEmpty()) {
            return;
        }
        $this->custom_table->setGridAuthoritable($rows);
    }
}
