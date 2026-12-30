<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\CustomViewColumn;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\ColumnQueryKey;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Search\NumericIndexColumn;
use Exceedone\Exment\Model\CustomValueModelScope;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\Linkage;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\File;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\SystemColumn;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ValueType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\ErrorCode;
use Exceedone\Exment\Enums\ValidateCalledType;
use Exceedone\Exment\Grid\Tools\GridInlineEditor;
use Exceedone\Exment\Services\DataImportExport\DataImportExportService;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\PhysicalQueryRouting;
use Exceedone\Exment\Services\UserTimezone;
use Carbon\Carbon;
use Validator;

/**
 * Api about target table's data
 */
class ApiDataController extends AdminControllerTableBase
{
    use ApiDataTrait;

    protected $custom_table;

    /**
     * Execute an action on the controller.
     *
     * @param  string  $method
     * @param  array   $parameters
     * @return \Symfony\Component\HttpFoundation\Response
     */
    // @phpstan-ignore-next-line
    public function callAction($method, $parameters)
    {
        if (!$this->custom_table) {
            return abortJson(404);
        }
        // a table being prepared (created as physical a moment ago): 503 with Retry-After, never a half made answer
        if (\Exceedone\Exment\Services\Storage\TableStorage::refusesDataAccessOf($this->custom_table)) {
            throw new \Exceedone\Exment\Exceptions\TableInitializingException(strval($this->custom_table->table_name));
        }

        return $this->{$method}(...array_values($parameters));
    }

    // custom_value --------------------------------------------------

    /**
     * list all data
     * @return mixed
     */
    public function dataList(Request $request)
    {
        if (($code = $this->custom_table->enableAccess()) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, $code);
        }

        // get and check query parameter
        if (($count = $this->getCount($request)) instanceof Response) {
            return $count;
        }

        if (($orderby_list = $this->getOrderBy($request)) instanceof Response) {
            return $orderby_list;
        }

        // get paginate
        $model = $this->custom_table->getValueQuery();

        // filterd by id
        if ($request->has('id')) {
            $ids = explode(',', $request->get('id'));
            $model->whereIn('id', $ids);
        }

        // set query
        $this->setQueryInfo($model);

        // set order by
        // @phpstan-ignore-next-line
        $this->setOrderByQuery($model, $orderby_list);

        $paginator = $this->paginateOf($model, $request, $count);

        return $this->modifyAfterGetValue($request, $paginator, [
            'appends' => [
                'count' => $count,
                'orderby' => $request->get('orderby'),
            ]
        ]);
    }

    /**
     * find match data for select ajax
     * @param Request $request
     * @return mixed
     */
    public function dataSelect(Request $request)
    {
        // A user or organization box on a form, for a user who may not open the list of the users
        // or organizations: the rows the box offers, as the page lists them when there are few.
        if ($this->custom_table->enableAccess() !== true
            && !is_null($column = $this->getInputSelectColumn($request))) {
            return $this->dataSelectForInput($request, $column);
        }

        return $this->_dataSelect($request);
    }

    /**
     * The user or organization column a box on a form searches with, when the request may get the
     * rows of that box without access to this table; otherwise null, and the request is checked
     * as before.
     *
     * When a user or organization table has few rows, the form lists the rows of the box in the
     * page, to every user who may enter the record, with their labels only (SelectTable,
     * CustomTable::getSelectOptions()). With more rows the box asks this route as the user types,
     * and this route asked for access to the user or organization table. So only:
     * - the screens' own calls (admin/webapi/...), with a login user;
     * - a column named by its id, of the type user or organization, that selects this table;
     * - and the user may create or edit the records of the table of that column.
     *
     * @param Request $request
     * @return CustomColumn|null
     */
    protected function getInputSelectColumn(Request $request): ?CustomColumn
    {
        if (is_null(\Exment::user())) {
            return null;
        }
        $route = $request->route();
        if (!($route instanceof \Illuminate\Routing\Route) || !in_array('adminwebapi', $route->gatherMiddleware(), true)) {
            return null;
        }
        if (!in_array($this->custom_table->table_name, [SystemTableName::USER, SystemTableName::ORGANIZATION], true)) {
            return null;
        }

        // the column of the box: the same keys as executeQuery(), and the two must agree
        $expand = $request->get('expand');
        $expand = is_array($expand) ? $expand : [];
        $ids = collect([array_get($expand, 'column_id'), $request->get('column_id')])->filter(function ($id) {
            return !is_nullorempty($id);
        })->unique()->values();
        if ($ids->count() !== 1 || !is_scalar($ids->first()) || !preg_match('/^[1-9][0-9]*$/', (string) $ids->first())) {
            return null;
        }

        $column = CustomColumn::find((int) $ids->first());
        if (!($column instanceof CustomColumn)) {
            return null;
        }
        if (!ColumnType::isUserOrganization($column->column_type) || !isMatchString($column->column_type, $this->custom_table->table_name)) {
            return null;
        }
        $column_table = $column->custom_table_cache;
        if (!($column_table instanceof CustomTable) || !$column_table->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
            return null;
        }

        return $column;
    }

    /**
     * The rows of a user or organization box, for a user who may enter the box but may not open
     * the list of the users or organizations (getInputSelectColumn()). Exactly the rows the form
     * lists when there are few (CustomTable::getSelectOptions() with the options of SelectTable):
     * the display table's users or organizations, the view of the column and its option "show
     * all". The relation filter of the box narrows them only when the user may open the parent
     * table (as the page's own relation call does) and can see the parent record(s) (none when
     * not); when the user may not open the parent table, the box offers the same rows as without
     * a parent, so this tells no more than the page. The search looks at the label
     * columns only (what the box shows), and the answer is the id and the label of each row.
     *
     * @param Request $request
     * @param CustomColumn $column
     * @return mixed
     */
    protected function dataSelectForInput(Request $request, CustomColumn $column)
    {
        $validator = Validator::make($request->all(), [
            'q' => 'required',
        ]);
        if ($validator->fails()) {
            return abortJson(400, [
                'errors' => $this->getErrorMessages($validator)
            ], ErrorCode::VALIDATION_ERROR());
        }
        $q = $request->get('q');
        if (!is_string($q)) {
            return abortJson(400, ErrorCode::INVALID_PARAMS());
        }

        // the options SelectTable gives getSelectOptions(): taken from the column, never from the request
        $options = [
            'custom_column' => $column,
            'display_table' => $column->custom_table_cache,
            'target_view' => CustomView::getEloquent($column->getOption('select_target_view')),
            'all' => $column->isGetAllUserOrganization(),
        ];

        $expand = $request->get('expand');
        $expand = is_array($expand) ? $expand : [];
        $nothing = false;
        if (array_key_value_exists('linkage_column_id', $expand) && array_key_value_exists('linkage_value_id', $expand)) {
            $linkage_column_id = array_get($expand, 'linkage_column_id');
            $linkage_column = is_scalar($linkage_column_id) && preg_match('/^[1-9][0-9]*$/', (string) $linkage_column_id) ? CustomColumn::find((int) $linkage_column_id) : null;
            $linkage = $linkage_column instanceof CustomColumn ? Linkage::getLinkage($linkage_column, $column) : null;
            if (isset($linkage)) {
                $linkage_value_id = array_get($expand, 'linkage_value_id');
                $parent_table = $linkage->parent_column->select_target_table;
                // as the page's own relation call (_relatedLinkage() on the parent table's route):
                // narrow only when the user may open the parent table; otherwise the box offers
                // the same rows as without a parent
                if ($parent_table instanceof CustomTable && $parent_table->enableAccess() === true) {
                    if ($this->isAccessibleLinkageValue($linkage, $linkage_value_id)) {
                        $options['filterCallback'] = function (&$query) use ($linkage, $linkage_value_id) {
                            $linkage->setQueryFilter($query, $linkage_value_id);
                        };
                    } else {
                        // a parent record the user cannot see in a table they may open: nothing to narrow to
                        $nothing = true;
                    }
                }
            }
        }

        $query = $this->custom_table->getSelectOptionsQuery($options);
        if ($nothing) {
            $query->whereNotMatch();
        }

        // search the label columns only
        $this->custom_table->getValueModel()->setSearchQueryOrWhere($query, $q, [
            'searchColumns' => $this->getLabelSearchColumns(),
        ]);
        $query->orderBy(getDBTableName($this->custom_table) . '.id');

        $paginator = $this->paginateOf($query, $request, 10);
        $paginator->getCollection()->transform(function ($value) {
            return [
                'id' => $value->id,
                'text' => $value->label,
            ];
        });
        $paginator->appends(['q' => $q, 'column_id' => $column->id]);

        \Exceedone\Exment\Services\LogManagement\DataAccessLogs::listed($this->custom_table);

        return $paginator;
    }

    /**
     * The columns of this table that make the label and that can be searched (search index and
     * freeword search on): what the box shows of a row, and nothing else.
     *
     * @return \Illuminate\Support\Collection<int, CustomColumn>
     */
    protected function getLabelSearchColumns()
    {
        $label_columns = $this->custom_table->getLabelColumns();
        // a label written as a format (expert mode): no column to search
        if (is_string($label_columns)) {
            return collect();
        }

        // as CustomValue::getBasicLabel(): the label columns, or the first column
        $ids = [];
        if (is_nullorempty($label_columns) || count($label_columns) == 0) {
            $first = $this->custom_table->custom_columns_cache->first();
            if (isset($first)) {
                $ids[] = $first->id;
            }
        } else {
            foreach ($label_columns as $label_column) {
                $ids[] = $label_column->table_label_id;
            }
        }

        /** @var array<int, CustomColumn> $columns */
        $columns = [];
        foreach ($this->custom_table->getFreewordSearchColumns() as $column) {
            if (in_array($column->id, $ids)) {
                $columns[] = $column;
            }
        }
        return collect($columns);
    }

    /**
     * Whether the user can see the parent record(s) a relation filter narrows a box to.
     * Called only when the user may open the parent table (see dataSelectForInput()).
     *
     * @param Linkage $linkage
     * @param mixed $value
     * @return bool
     */
    protected function isAccessibleLinkageValue(Linkage $linkage, $value): bool
    {
        $ids = collect(toArray($value))->filter(function ($id) {
            return !is_nullorempty($id);
        })->unique()->values();
        if ($ids->isEmpty()) {
            return false;
        }
        foreach ($ids as $id) {
            if (!is_scalar($id) || !preg_match('/^[1-9][0-9]*$/', (string) $id)) {
                return false;
            }
        }
        $parent_table = $linkage->parent_column->select_target_table;
        if (!($parent_table instanceof CustomTable)) {
            return false;
        }

        return $parent_table->getValueQuery()->whereIn(getDBTableName($parent_table) . '.id', $ids->all())->count() === $ids->count();
    }

    /**
     * find match data by query
     * use form select ajax
     * * (required) q : search word
     * * (optional) expand.target_view_id : filtering data using view.
     * * (optional) expand.linkage_column_id : if called column sets linkage from other column, set this linkage column id.
     * * (optional) expand.linkage_value_id : if called column sets linkage from other column, set linkage selected linkage_value_id.
     *
     * if has linkage_column_id and linkage_value_id, filtering using linkage
     *
     * @param Request $request
     * @return mixed
     */
    public function dataQuery(Request $request)
    {
        return $this->executeQuery($request);
    }

    /**
     * find match data by column query
     * use form select ajax
     * @param Request $request
     * @param string $tableKey
     * @return mixed
     */
    public function dataQueryColumn(Request $request, $tableKey)
    {
        if (($code = $this->custom_table->enableAccess()) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, $code);
        }

        // get model filtered using role
        $model = getModelName($this->custom_table)::query();

        $validator = Validator::make($request->all(), [
            'q' => 'required',
        ]);
        if ($validator->fails()) {
            return abortJson(400, [
                'errors' => $this->getErrorMessages($validator)
            ], ErrorCode::VALIDATION_ERROR());
        }

        if (($count = $this->getCount($request)) instanceof Response) {
            return $count;
        }

        // get query
        $model = $this->custom_table->getValueQuery();

        // filtered query
        $params = explode(',', $request->get('q'));

        // set query
        if (($res = $this->setParamsQueryColumn($request, $model, $params)) instanceof Response) {
            return $res;
        }

        // set order by
        if (($orderby_list = $this->getOrderBy($request)) instanceof Response) {
            return $orderby_list;
        }
        // @phpstan-ignore-next-line
        $this->setOrderByQuery($model, $orderby_list);

        $paginator = $this->paginateOf($model, $request, $count);

        return $this->modifyAfterGetValue($request, $paginator, [
            'appends' => [
                'count' => $count,
                'orderby' => $request->get('orderby'),
            ]
        ]);
    }

    /**
     * Set query parameter for query column search
     *
     * @param mixed $query
     * @param array $params
     * @return Response|boolean
     */
    // @phpstan-ignore-next-line
    protected function setParamsQueryColumn(Request $request, $query, $params)
    {
        if (empty($params)) {
            return true;
        }

        $paramInfos = [];
        foreach ($params as $param) {
            $values = preg_split("/\s+/", trim($param), 3);
            // @phpstan-ignore-next-line
            $column_name = $values[0];

            // @phpstan-ignore-next-line
            if (count($values) < 3 || !preg_match('/^(eq|ne|gt|gte|lt|lte|like)$/i', $values[1])) {
                return abortJson(400, ErrorCode::INVALID_PARAMS());
            }
            if (SystemColumn::isSqlValid($column_name)) {
            } else {
                $column = CustomColumn::getEloquent($column_name, $this->custom_table);
                if (!isset($column)) {
                    return abortJson(400, ErrorCode::INVALID_PARAMS());
                } elseif (!$column->index_enabled) {
                    return abortJson(400, ErrorCode::NOT_INDEX_ENABLED());
                }
                // gt / gte / lt / lte of a number column with its numeric index column, or its typed column on a
                // table reading them: compared as numbers (the index column is text: '9' > '100'). eq / ne / like
                // stay on the text.
                $compared = in_array($values[1], ['gt', 'gte', 'lt', 'lte'], true) && is_numeric($values[2]);
                $numeric = $compared ? NumericIndexColumn::numberKey($column) : null;
                if ($numeric !== null) {
                    $column_name = $numeric;
                    // the number as its text: the database reads it as a number against the numeric column
                    $values[2] = trim($values[2]);
                } elseif ($compared && NumericIndexColumn::castsWithoutKey($column)) {
                    // a number column of a table between the forms without either (the numeric index column not made), or
                    // of a JSON table on SQL Server (never made there):
                    // the cast of the value, never the text ('90' >= '199')
                    $column_name = \DB::raw(NumericIndexColumn::castExpression($column));
                    $values[2] = trim($values[2]);
                } else {
                    $column_name = ColumnQueryKey::index($column)->expression();
                }
            }

            $operator = '=';
            switch ($values[1]) {
                case 'gt':
                    $operator = '>';
                    break;
                case 'gte':
                    $operator = '>=';
                    break;
                case 'lt':
                    $operator = '<';
                    break;
                case 'lte':
                    $operator = '<=';
                    break;
                case 'ne':
                    $operator = '<>';
                    break;
                case 'like':
                    $operator = 'LIKE';
                    break;
            }
            $paramInfos[] = [$column_name, $operator, $values[2]];
        }

        $query->where(function ($query) use ($request, $paramInfos) {
            $whereFunc = boolval($request->get('or', false)) ? 'orWhere' : 'where';
            foreach ($paramInfos as $paramInfo) {
                $query->{$whereFunc}($paramInfo[0], $paramInfo[1], $paramInfo[2]);
            }
        });

        return true;
    }

    /**
     * find data by id
     * use select Changedata
     * @param mixed $id
     * @return mixed
     */
    // @phpstan-ignore-next-line
    public function dataFind(Request $request, $tableKey, $id)
    {
        // the version of the record (ISS02991): an update may send it back as If-Match. Of the record
        // just read from the database by this request (not a model cached in the request), before
        // it is changed for the answer (masked, the images of the editor, valuetype): reading it
        // again was one more query for the same row.
        $etag = null;
        $result = $this->_dataFind($request, $id, function ($custom_value) use (&$etag, $id) {
            if (is_numeric($id) && \Exceedone\Exment\Services\EditConflict::enabled()) {
                $etag = \Exceedone\Exment\Services\EditConflict::etagOf($custom_value);
            }
        });
        if (!($result instanceof Response) && isset($etag)) {
            return response()->json($result)->header('ETag', $etag);
        }
        return $result;
    }

    /**
     * The cell style preset a view picked for one column, if any.
     *
     * @param mixed $view_suuid
     * @param CustomColumn $custom_column
     * @return mixed
     */
    protected static function findViewPreset($view_suuid, $custom_column)
    {
        if (!is_string($view_suuid) || is_nullorempty($view_suuid)) {
            return null;
        }

        $custom_view = CustomView::findBySuuid($view_suuid);
        if (!isset($custom_view)) {
            return null;
        }

        // The suuid arrives in the url, so it can name any view in the system.
        // Only a view of the table being drawn has anything to say about this
        // column: a name that belongs elsewhere is read as no view at all,
        // rather than as an invitation to go and look at one.
        if ($custom_view->custom_table_id != $custom_column->custom_table_id) {
            return null;
        }

        foreach ($custom_view->custom_view_columns_cache as $custom_view_column) {
            if ($custom_view_column->view_column_target_id == $custom_column->id
                && $custom_view_column->view_column_type == ConditionType::COLUMN) {
                return $custom_view_column->getOption('grid_preset');
            }
        }

        return null;
    }

    /**
     * Render one cell of one record the way the data grid would render it.
     *
     * Used by the inline editor: after PUT succeeds the client does not
     * know how a Select column paints its badge or how a Yesno column
     * spells its two values, and it must not - the styling is a table
     * owner setting. The rendered HTML is therefore delegated to the same
     * ColumnItems pipeline the grid runs, so the returned markup is byte
     * for byte what the grid would have produced on a full reload,
     * including whatever badge or bar GridCellStyle::wrap adds.
     *
     * Permissions match the row-level access the grid already enforces.
     *
     * @return mixed
     */
    /**
     * The plain value of an encrypted column (ISS00148): the API gives these columns masked.
     * Only for a user with "Show the encrypted values" of the table who may read the record;
     * written to the data access log (kind reveal, via api) each time.
     *
     * @param mixed $id
     */
    public function dataReveal(Request $request, string $tableKey, $id, string $column): \Illuminate\Http\JsonResponse
    {
        return (new EncryptedValueController())->reveal($tableKey, $id, $column);
    }

    // @phpstan-ignore-next-line
    public function dataCellHtml(Request $request, $tableKey, $id, $columnName)
    {
        if (!$this->custom_table->hasPermission(Permission::AVAILABLE_ACCESS_CUSTOM_VALUE)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }

        if (($custom_value = $this->getCustomValue($this->custom_table, $id)) instanceof Response) {
            return $custom_value;
        }

        if (($code = $custom_value->enableAccess()) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, $code);
        }

        $custom_column = CustomColumn::getEloquent($columnName, $this->custom_table);
        // getEloquent() reads a numeric name as a column id of ANY table, and
        // the record of this table would then be drawn through a column
        // definition of another one - its option labels included.
        if (!isset($custom_column) || $custom_column->custom_table_id != $this->custom_table->id) {
            return abortJson(404, ErrorCode::DATA_NOT_FOUND());
        }

        $item = $custom_column->column_item;
        if (!isset($item)) {
            return abortJson(404, ErrorCode::DATA_NOT_FOUND());
        }

        // Same options the grid loop passes so the wrap / min-width / align
        // decisions read the same setting the grid did. Without this the
        // badge would silently drop off for any column with grid_column set
        // to false.
        //
        // The view travels with the request because a preset chosen on the
        // view beats the column's own appearance: without it an edited cell
        // would come back wearing the column style while every other row
        // kept the view style, until the next reload.
        $item->options([
            'grid_column' => true,
            'grid_preset' => static::findViewPreset($request->get('view'), $custom_column),
        ]);

        $html = (string)$item->setCustomValue($custom_value)->html();

        // The grid hands an editable cell its true value in a hidden marker
        // whenever the display is lossy (shortened text, rounded number);
        // the cell rendered here replaces that markup after a save, so it
        // has to carry it too. Without this, editing such a value a second
        // time would start from the display again. A record whose form does
        // not let the user change the column gets the lock marker instead,
        // the same as DefaultGrid writes - the save may have moved the
        // record onto another form.
        if (GridInlineEditor::isEditable($custom_column)) {
            $html .= GridInlineEditor::isFormEditableColumn($this->custom_table, $custom_value, $custom_column)
                ? GridInlineEditor::rawValueTag($item, $html)
                : GridInlineEditor::LOCKED_MARKER;
        }

        return [
            'html' => $html,
        ];
    }

    /**
     * create data
     * @return mixed
     */
    public function dataCreate(Request $request)
    {
        // A record typed into a kanban column (quick add) stands in for the
        // create page, so it obeys the "cannot create from display" form
        // action and the form's own columns - see dataUpdate. A plain API
        // call does not send the key and is unchanged.
        $screenWrite = boolval($request->get(GridInlineEditor::SCREEN_WRITE_KEY));

        if (($code = $this->custom_table->enableCreate($screenWrite)) !== true) {
            // use the ErrorCode's own message so a one-record table that already
            // holds a record reports "このテーブルは1レコードのみ登録可能です。"
            // (code 402) instead of the misleading generic "Permission denied".
            // A real permission failure still yields admin.deny via getMessage().
            return abortJson(403, $code);
        }

        if ($screenWrite && ($response = $this->validateScreenWrite($request, null)) instanceof Response) {
            return $response;
        }
        if ($screenWrite) {
            $this->screenWriteFromUser($request);
        }

        return $this->saveData($request);
    }

    /**
     * update data
     * @return mixed
     */
    // @phpstan-ignore-next-line
    public function dataUpdate(Request $request, $tableKey, $id)
    {
        if (!$this->custom_table->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }

        if (($custom_value = $this->getCustomValue($this->custom_table, $id)) instanceof Response) {
            return $custom_value;
        }

        // A write from a list screen - inline edit, bulk edit, "Set me as",
        // a kanban move - stands in for the record's edit page, so it obeys
        // what that page obeys: the "cannot change from display" form action
        // and the form's own column settings. A plain API call does not send
        // the key and keeps writing columns as documented.
        $screenWrite = boolval($request->get(GridInlineEditor::SCREEN_WRITE_KEY));

        if (($code = $custom_value->enableEdit($screenWrite)) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, $code);
        }

        // An inline edit of one cell, when the system setting or the view
        // turned inline edit off (#2163). Only the list hides the editor
        // otherwise; this keeps a page drawn before the change, or a hand-made
        // request of the same shape, from writing anyway.
        if ($screenWrite && $request->has(GridInlineEditor::INLINE_EDIT_KEY)
            && !GridInlineEditor::isInlineEditEnabled($this->findInlineEditView($request->get(GridInlineEditor::INLINE_EDIT_KEY)))) {
            return abortJson(403, exmtrans('common.grid_inline_disabled'), ErrorCode::PERMISSION_DENY());
        }

        if ($screenWrite && ($response = $this->validateScreenWrite($request, $custom_value)) instanceof Response) {
            return $response;
        }
        if ($screenWrite) {
            $this->screenWriteFromUser($request);
        }

        // optimistic locking (ISS02991): only when the caller sends If-Match; a call without it
        // saves as before (the updated_at of the body is still checked by the validation)
        $ifMatch = $request->header('If-Match');
        if (is_string($ifMatch) && $ifMatch !== '' && \Exceedone\Exment\Services\EditConflict::enabled()) {
            $fresh = getModelName($this->custom_table)::query()->find($custom_value->id) ?? $custom_value;
            if (!\Exceedone\Exment\Services\EditConflict::matchesIfMatch($fresh, $ifMatch)) {
                $response = abortJson(412, ['code' => ErrorCode::VALIDATION_ERROR()->getValue(), 'message' => exmtrans('custom_value.help.lock_error_if_match')]);
                $response->headers->set('ETag', \Exceedone\Exment\Services\EditConflict::etagOf($fresh));
                return $response;
            }
        }
        return $this->saveData($request, $custom_value);
    }

    /**
     * The view an inline edit names (GridInlineEditor::INLINE_EDIT_KEY), when
     * it is a view of this table. Anything else is read as no view: then only
     * the system setting decides.
     *
     * @param mixed $view_suuid
     * @return CustomView|null
     */
    protected function findInlineEditView($view_suuid): ?CustomView
    {
        if (!is_string($view_suuid) || is_nullorempty($view_suuid)) {
            return null;
        }
        $custom_view = CustomView::findBySuuid($view_suuid);
        if (!isset($custom_view) || $custom_view->custom_table_id != $this->custom_table->id) {
            return null;
        }
        return $custom_view;
    }

    /**
     * A write from a list screen (the inline edit of the grid, the kanban board) types a date and time
     * in the time zone of the user, as the edit page: saved in the time zone of the site (ISS02835).
     * A plain API call stays in the time zone of the site.
     *
     * @param Request $request
     * @return void
     */
    protected function screenWriteFromUser(Request $request): void
    {
        $values = $request->get('value');
        if (!UserTimezone::differs() || !is_array($values)) {
            return;
        }

        $changed = false;
        foreach ($this->custom_table->custom_columns_cache as $custom_column) {
            $column_name = $custom_column->column_name;
            if ($custom_column->column_type != ColumnType::DATETIME || !array_key_exists($column_name, $values)) {
                continue;
            }
            $value = $values[$column_name];
            if (!is_string($value) || is_nullorempty($value)) {
                continue;
            }
            $values[$column_name] = UserTimezone::formatFromUser($value);
            $changed = true;
        }

        if ($changed) {
            $request->merge(['value' => $values]);
        }
    }

    /**
     * The form rules for a write sent by a list screen (see dataUpdate).
     *
     * Such a write is always one record and a few of its own columns, so
     * anything else in the body - several records, `data`, a new parent -
     * did not come from a screen and is refused rather than checked. The
     * one exception is a record being created (null): a board embedded in
     * a parent's page names that parent for the new record, at the top
     * level of the body only.
     *
     * @param Request $request
     * @param \Exceedone\Exment\Model\CustomValue|null $custom_value null for a record about to be created
     * @return Response|null
     */
    protected function validateScreenWrite(Request $request, $custom_value)
    {
        $values = $request->get('value');
        if (!is_array($values) || empty($values) || is_vector($values) || $request->has('data')
            || (isset($custom_value) && ($request->has('parent_id') || $request->has('parent_type')))
            || array_key_exists('parent_id', $values) || array_key_exists('parent_type', $values)) {
            return abortJson(400, ErrorCode::VALIDATION_ERROR());
        }

        // updated_at is the edit lock, not a column - saveData checks it.
        $errors = GridInlineEditor::validateScreenWrite($this->custom_table, $custom_value, array_except($values, ['updated_at']));
        if (!empty($errors)) {
            // Same shape as a failed validation of a single record.
            return abortJson(400, [
                'errors' => [$errors],
            ], ErrorCode::VALIDATION_ERROR());
        }

        return null;
    }


    /**
     * delete data
     * @return mixed
     */
    // @phpstan-ignore-next-line
    public function dataDelete(Request $request, $tableKey, $id)
    {
        if (!$this->custom_table->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }

        $ids = stringToArray($id);
        $max_delete_count = config('exment.api_max_delete_count', 100);
        if (count($ids) > $max_delete_count) {
            return abortJson(400, exmtrans('api.errors.over_deletelength', $max_delete_count), ErrorCode::OVER_LENGTH());
        }

        $forceDelete = boolval($request->get('force'));
        // The row menu's Delete is a screen, so the "cannot delete from
        // display" form action applies to it - see dataUpdate.
        $screenWrite = boolval($request->get(GridInlineEditor::SCREEN_WRITE_KEY));

        $custom_values = [];
        $validates = [];
        foreach ((array)$ids as $index => $i) {
            if (($custom_value = $this->getCustomValue($this->custom_table, $i, $forceDelete)) instanceof Response) {
                return $custom_value;
            }
            if (($code = $custom_value->enableDelete($screenWrite)) !== true) {
                return abortJson(403, $code);
            }
            if ($res = $this->custom_table->validateValueDestroy($i)) {
                $message = array_get($res, 'message')?? exmtrans('error.delete_failed');
                if (count($ids) == 1) {
                    $validates[] = $message;
                } else {
                    $validates[] = [
                        'line_no' => $index,
                        'error' => $message
                    ];
                }
            }
            $custom_values[] = $custom_value;
        }

        if (count($validates) > 0) {
            return abortJson(400, [
                'errors' => $validates
            ], ErrorCode::VALIDATION_ERROR());
        }

        $delete = function () use ($custom_values, $forceDelete) {
            \ExmentDB::transaction(function () use ($custom_values, $forceDelete) {
                foreach ($custom_values as $custom_value) {
                    if ($forceDelete) {
                        $custom_value->forceDelete();
                    } else {
                        $custom_value->delete();
                    }
                }
            });
        };
        // for good: who shows the files of the records is looked for before the transaction
        $forceDelete || boolval(config('exment.delete_force_custom_value', false))
            ? \Exceedone\Exment\Services\SharedFiles::ahead($custom_values, $delete)
            : $delete();

        if (boolval($request->input('webresponse'))) {
            return response([
                'result'  => true,
                'message' => trans('admin.delete_succeeded'),
            ], 200);
        }
        return response(null, 204);
    }


    // viewdata ----------------------------------------------------

    /**
     * list all data
     * @return mixed
     */
    // @phpstan-ignore-next-line
    public function viewDataList(Request $request, $tableKey, $viewid)
    {
        $init = $this->viewDataInit($request, $viewid, true);
        if ($init instanceof Response) {
            return $init;
        }
        list($custom_view, $valuetype, $count) = $init;

        $paginator = $custom_view->getDataPaginate([
            'maxCount' => $count,
            'executeSearch' => false,
            'isApi' => true,
            'simplePaginate' => $this->withoutTotal($request),
        ]);
        $paginator = $this->modifyAfterGetValue($request, $paginator, [
            'appends' => [
                'count' => $count,
            ],
            'makeHidden' => false,
        ]);

        // As text, a cell of a column that selects a record (select table, user, organization)
        // shows that record: the records of the page are read at once, not one a cell (ISS02885).
        if (ValueType::isRegetApiCustomValue($valuetype)) {
            /** @var array<int, \Exceedone\Exment\Model\CustomValue> $pageItems */
            $pageItems = $paginator->items();
            $this->custom_table->setSelectTableValues(collect($pageItems));
        }

        list($results, $apiDefinitions) = $this->viewDataAfter($custom_view, $valuetype, $paginator->items());

        $paginator->setCollection(collect($results));

        // convert to array
        $array = $paginator->toArray();

        // set difinition
        $array['column_definitions'] = $apiDefinitions;

        return $array;
    }

    /**
     * list view data
     * @return mixed
     */
    // @phpstan-ignore-next-line
    public function viewDataFind(Request $request, $tableKey, $viewid, $id)
    {
        $init = $this->viewDataInit($request, $viewid, false);
        if ($init instanceof Response) {
            return $init;
        }

        $model = getModelName($this->custom_table->table_name)::find($id);
        // not contains data, return empty data.
        if (!isset($model)) {
            $code = $this->custom_table->getNoDataErrorCode($id);
            if ($code == ErrorCode::PERMISSION_DENY) {
                return abortJson(403, $code);
            } else {
                // nodata
                return abortJson(400, $code);
            }
        }

        if (($code = $model->enableAccess()) !== true) {
            return abortJson(403, trans('admin.deny'), $code);
        }

        list($custom_view, $valuetype, $count) = $init;

        list($results, $apiDefinitions) = $this->viewDataAfter($custom_view, $valuetype, collect([$model]));

        // convert to array
        $array = ['value' => $results->first(), 'column_definitions' => $apiDefinitions];

        return $array;
    }

    /**
     * Initialize view data
     *
     * @param Request $request
     * @param int|string $viewid
     * @param boolean $isList
     * @return Response|array if error, return response. or not, return list($custom_view, $valuetype, $count)
     */
    // @phpstan-ignore-next-line
    protected function viewDataInit(Request $request, $viewid, bool $isList)
    {
        // get view
        $custom_view = CustomView::getEloquent($viewid);
        //not found
        if (!isset($custom_view)) {
            return abortJson(400, ErrorCode::DATA_NOT_FOUND());
        }
        // not match table and view
        if (!isMatchString($custom_view->custom_table_id, $this->custom_table->id)) {
            return abortJson(400, ErrorCode::WRONG_VIEW_AND_TABLE());
        }

        // validate view type
        $acceptView = $isList ? ViewKindType::acceptApiList($custom_view->view_kind_type) : ViewKindType::acceptApiData($custom_view->view_kind_type);
        if (!$acceptView) {
            return abortJson(400, ErrorCode::UNSUPPORTED_VIEW_KIND_TYPE());
        }

        if (($code = $this->custom_table->enableAccess()) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, trans('admin.deny'), $code);
        }

        // get and check query parameter
        if (($count = $this->getCount($request)) instanceof Response) {
            return $count;
        }

        // convert to custom values
        $valuetype = ValueType::getEnum($request->get('valuetype')) ?? ValueType::PURE_VALUE;
        if (!ValueType::filterApiValueType($valuetype)) {
            $valuetype = ValueType::PURE_VALUE;
        }

        return [$custom_view, $valuetype, $count];
    }

    // @phpstan-ignore-next-line
    protected function viewDataAfter($custom_view, $valuetype, $target)
    {
        list($headers, $bodies, $columnStyles, $columnClasses, $columnItems) =
            $custom_view->convertDataTable($target, ['appendLink' => false, 'valueType' => $valuetype]);

        // get api name and definitions
        $apiNames = collect($columnItems)->map(function ($columnItem) {
            return $columnItem->apiName();
        })->toArray();
        $apiDefinitions = collect($columnItems)->mapWithKeys(function ($columnItem) {
            return [$columnItem->apiName() => $columnItem->apiDefinitions()];
        })->toArray();

        $results = collect($bodies)->map(function ($body, $index) use ($apiNames) {
            return array_combine($apiNames, $body);
        });

        return [$results, $apiDefinitions];
    }


    // Document ----------------------------------------------------
    /**
     * Get Attachment files
     *
     * @param Request $request
     * @param $tableKey
     * @param $id
     * @return \Exceedone\Exment\Model\CustomValue|\Illuminate\Config\Repository|\Illuminate\Contracts\Foundation\Application|\Illuminate\Database\Eloquent\Collection|\Illuminate\Pagination\AbstractPaginator|mixed|Response|null
     */
    // @phpstan-ignore-next-line
    public function getDocuments(Request $request, $tableKey, $id)
    {
        if (($code = $this->custom_table->enableAccess()) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, trans('admin.deny'), $code);
        }

        if (($custom_value = $this->getCustomValue($this->custom_table, $id)) instanceof Response) {
            return $custom_value;
        }

        if (($code = $custom_value->enableAccess()) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, trans('admin.deny'), $code);
        }

        // get and check query parameter
        if (($count = $this->getCount($request)) instanceof Response) {
            return $count;
        }

        $documents = $custom_value->getDocuments([
            'count' => $count,
            'paginate' => true,
        ]);

        // @phpstan-ignore-next-line
        $documents->appends([
            'count' => $count
        ]);

        // @phpstan-ignore-next-line
        $documents->getCollection()->transform(function ($document) {
            return $this->getDocumentArray($document);
        });

        return $documents;
    }

    /**
     * create Attachment files
     *
     * @param Request $request
     * @param $tableKey
     * @param $id
     * @return \Exceedone\Exment\Model\CustomValue|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory|\Illuminate\Http\Response|Response
     */
    // @phpstan-ignore-next-line
    public function createDocument(Request $request, $tableKey, $id)
    {
        if (!$this->custom_table->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }

        if (($custom_value = $this->getCustomValue($this->custom_table, $id)) instanceof Response) {
            return $custom_value;
        }

        if (($code = $custom_value->enableEdit(false, false)) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, $code);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required',
            'base64' => 'required',
        ]);
        if ($validator->fails()) {
            return abortJson(400, [
                'errors' => $this->getErrorMessages($validator)
            ], ErrorCode::VALIDATION_ERROR());
        }

        $file_data = base64_decode($request->get('base64'));
        $filename = $request->get('name');

        $file = File::storeAs(FileType::CUSTOM_VALUE_DOCUMENT, $file_data, $this->custom_table->table_name, $filename)
            ->saveCustomValue($custom_value->id, null, $this->custom_table);
        // save document model
        $document_model = $file->saveDocumentModel($custom_value, $filename);

        return response($this->getDocumentArray($document_model), 201);
    }

    /**
     * Get the comments of a data
     *
     * @param Request $request
     * @param mixed $tableKey
     * @param mixed $id
     * @return mixed
     */
    public function getComments(Request $request, $tableKey, $id)
    {
        if (($custom_value = $this->getCommentTargetValue($id)) instanceof Response) {
            return $custom_value;
        }

        // get and check query parameter
        if (($count = $this->getCount($request)) instanceof Response) {
            return $count;
        }

        $comments = $custom_value->getComments([
            'count' => $count,
            'paginate' => true,
        ]);

        // @phpstan-ignore-next-line
        $comments->appends([
            'count' => $count
        ]);

        // @phpstan-ignore-next-line
        $comments->getCollection()->transform(function ($comment) {
            return $this->getCommentArray($comment);
        });

        return $comments;
    }

    /**
     * Add a comment to a data
     *
     * @param Request $request
     * @param mixed $tableKey
     * @param mixed $id
     * @return mixed
     */
    public function createComment(Request $request, $tableKey, $id)
    {
        if (($custom_value = $this->getCommentTargetValue($id)) instanceof Response) {
            return $custom_value;
        }

        $validator = Validator::make($request->all(), [
            'comment' => ['required', 'string', 'max:' . config('exment.char_length_limit', 63999)],
        ]);
        if ($validator->fails()) {
            return abortJson(400, [
                'errors' => $this->getErrorMessages($validator)
            ], ErrorCode::VALIDATION_ERROR());
        }

        // saves and notifies the same way as the comment box of the data screen
        $comment = $custom_value->addComment($request->get('comment'));

        return response($this->getCommentArray($comment), 201);
    }

    /**
     * Delete a comment of a data. Only the user who wrote it, or a system administrator, can.
     *
     * @param Request $request
     * @param mixed $tableKey
     * @param mixed $id
     * @param mixed $suuid
     * @return mixed
     */
    public function deleteComment(Request $request, $tableKey, $id, $suuid)
    {
        if (($custom_value = $this->getCommentTargetValue($id)) instanceof Response) {
            return $custom_value;
        }

        $result = $custom_value->deleteComment($suuid);
        if ($result instanceof ErrorCode) {
            return abortJson($result == ErrorCode::PERMISSION_DENY ? 403 : 404, $result);
        }

        return response(null, 204);
    }

    /**
     * Get the data whose comments are read or written. Checks, in this order: the user can
     * access the table, the user can view the data, and the table is set to use comments.
     *
     * @param mixed $id
     * @return \Exceedone\Exment\Model\CustomValue|Response
     */
    protected function getCommentTargetValue($id)
    {
        if (($code = $this->custom_table->enableAccess()) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, trans('admin.deny'), $code);
        }

        if (($custom_value = $this->getCustomValue($this->custom_table, $id)) instanceof Response) {
            return $custom_value;
        }

        if (($code = $custom_value->enableAccess()) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, trans('admin.deny'), $code);
        }

        if (!$custom_value->isCommentEnabled()) {
            return abortJson(403, ErrorCode::FORM_ACTION_DISABLED());
        }

        return $custom_value;
    }

    /**
     * get selected id's children values
     * *parent_select_table_id(required) : The select_table of the parent column(Changed by user) that executed Linkage. .
     * *child_select_table_id(required) : The select_table of the child column(Linkage target column) that executed Linkage.
     * *child_column_id(required) : Called Linkage target column.
     * *search_type(required) : 1:n, n:n or select_table.
     * *q(required) : id that user selected.
     */
    // @phpstan-ignore-next-line
    public function relatedLinkage(Request $request)
    {
        return $this->_relatedLinkage($request);
    }

    /**
     * get table columns data. seletcting column, and search.
     *
     * @param Request $request
     * @param string $tableKey
     * @param string $column_name
     * @return Response
     */
    public function columnData(Request $request, $tableKey, $column_name)
    {
        // @phpstan-ignore-next-line
        return $this->_columnData($request, $column_name);
    }

    // @phpstan-ignore-next-line
    protected function saveData($request, $custom_value = null)
    {
        $validator = Validator::make($request->all(), [
            'value' => 'required_without:data|array',
            'data'  => 'nullable|array',
        ]);
        if ($validator->fails()) {
            return abortJson(400, [
                'errors' => $this->getErrorMessages($validator)
            ], ErrorCode::VALIDATION_ERROR());
        }
        // The rule above checks only the outer key. A row that is not an
        // object of columns (a list of strings, "value": null in a row of
        // "data") would otherwise reach the code below and end in a server error.
        if (($shapeErrors = $this->validateRootValuesShape($request)) !== null) {
            return abortJson(400, [
                'errors' => $shapeErrors
            ], ErrorCode::VALIDATION_ERROR());
        }

        $is_single = false;
        $rootValues = $this->getRootValuesFromPost($request, $is_single);

        $max_create_count = config('exment.api_max_create_count', 100);
        if (count($rootValues) > $max_create_count) {
            return abortJson(400, exmtrans('api.errors.over_createlength', $max_create_count), ErrorCode::OVER_LENGTH());
        }

        // one-record limitation: a one-record table may hold at most one record.
        // enableCreate() is only checked once before saveData(), so a vector body
        // that creates several new rows in a single request would otherwise bypass
        // it. Enforce the total (existing + new) here for the create case.
        // The existing-row count MUST bypass CustomValueModelScope: that global scope
        // filters rows to the ones the current user is row-level authorised on, so a
        // non-admin user with custom_value_edit (but not edit_all) would count an
        // existing record created by someone else as 0 and slip a 2nd record past the
        // limit. one_record_flg is a table-wide constraint (mirrors the import path).
        if (!isset($custom_value) && $this->custom_table->isOneRecord()
            && (count($rootValues) + $this->custom_table->getValueModel()->query()
                ->withoutGlobalScope(CustomValueModelScope::class)->count()) > 1) {
            return abortJson(403, ErrorCode::ONE_RECORD_ALREADY());
        }

        $findResult = $this->convertFindKeys($rootValues, $request);
        if ($findResult !== true) {
            return abortJson(400, [
                'errors' => $findResult
            ], ErrorCode::VALIDATION_ERROR());
        }

        $validates = [];
        // saved files
        $files = [];
        foreach ($rootValues as $index => &$rootValue) {
            $validateValue = $rootValue;
            $value = array_get($rootValue, 'value');

            // set default value if create
            if (!isset($custom_value)) {
                $value = $this->custom_table->setDefaultValue($value);
                $rootValue['value'] = $value;
            }

            // Convert base64 encode file
            list($value, $fileColumns) = $this->convertFileData($value);
            $files[$index] = $fileColumns;

            // merge value for validate
            if (isset($custom_value)) {
                $value = $custom_value->mergeValue($value);
            }
            $validateValue['value'] = $value;

            // // get fields for validation
            $validator = $this->custom_table->validateValue($validateValue, $custom_value, [
                'systemColumn' => true,
                'column_name_prefix' => 'value.',
                'appendKeyName' => false,
                'asApi' => true,
                'calledType' => ValidateCalledType::API,
                // many records in a request: the Web-APIs are not asked for each
                'batch' => !$is_single,
            ]);

            if ($validator->fails()) {
                if ($is_single) {
                    $validates[] = $this->getErrorMessages($validator);
                } else {
                    $validates[] = [
                        'line_no' => $index,
                        'error' => $this->getErrorMessages($validator)
                    ];
                }
            }

            // Validate the requested parent linkage. parent_id / parent_type are taken
            // straight from the request and assigned to the model below; without this
            // check a caller could attach the record to a parent row they have no
            // permission on (IDOR). Errors are collected per-item so the existing
            // all-or-nothing batch response (early return below) handles them.
            $parentError = $this->validateParentPermission($rootValue, $custom_value);
            if ($parentError !== null) {
                if ($is_single) {
                    $validates[] = $parentError;
                } else {
                    $validates[] = [
                        'line_no' => $index,
                        'error' => $parentError,
                    ];
                }
            }
        }

        if (count($validates) > 0) {
            return abortJson(400, [
                'errors' => $validates
            ], ErrorCode::VALIDATION_ERROR());
        }

        $response = [];
        foreach ($rootValues as $index => &$rootValue) {
            // set default value if new
            if (!isset($custom_value)) {
                $model = $this->custom_table->getValueModel();
            }
            // now update is only one record, so it's OK.
            else {
                $model = $custom_value;
            }

            // the files and the record together: a save that fails leaves no new file
            \ExmentDB::transaction(function () use ($request, $model, $files, $index, &$rootValue) {
                // Save file data
                $this->saveFile($this->custom_table, $files[$index], $rootValue['value'], $model->value);

                if (boolval($request->get(GridInlineEditor::SCREEN_WRITE_KEY)) && $model->exists) {
                    $rootValue['value'] = \Exceedone\Exment\Services\HiddenReferences::keepOnScreen($this->custom_table, $rootValue['value'], $model->value);
                }
                $model->setValue($rootValue['value']);

                if (array_key_exists('parent_id', $rootValue)) {
                    $model->parent_id = $rootValue['parent_id'];
                }
                if (array_key_exists('parent_type', $rootValue)) {
                    $model->parent_type = $rootValue['parent_type'];
                }

                $model->saveOrFail();
            });

            $response[] = $this->modifyAfterGetValue($request, $model);
        }

        if ($is_single && count($response) > 0) {
            return $response[0];
        } else {
            return $response;
        }
    }

    /**
     * Validate the parent linkage (parent_id / parent_type) supplied in an API payload.
     * Prevents an IDOR where a caller attaches a record to a parent row they cannot access.
     *
     * Returns null when the linkage is valid or absent; otherwise an associative array of
     * field => message describing the rejection (to be merged into the validation errors).
     *
     * @param array<string, mixed> $rootValue
     * @param \Exceedone\Exment\Model\CustomValue|null $custom_value existing record on update
     * @return array<string, string>|null
     */
    protected function validateParentPermission($rootValue, $custom_value = null)
    {
        $hasParentId = array_key_exists('parent_id', $rootValue);
        $hasParentType = array_key_exists('parent_type', $rootValue);

        // No parent fields supplied -> the request does not touch the parent linkage.
        if (!$hasParentId && !$hasParentType) {
            return null;
        }

        // Resolve the effective linkage. A request may set only one of the pair (e.g. an
        // update that changes parent_id while keeping the record's existing parent_type),
        // so fall back to the existing record's value for the field that was omitted.
        $parent_id = $hasParentId ? array_get($rootValue, 'parent_id') : (isset($custom_value) ? $custom_value->parent_id : null);
        $parent_type = $hasParentType ? array_get($rootValue, 'parent_type') : (isset($custom_value) ? $custom_value->parent_type : null);

        // No effective parent at all -> standalone record, nothing to authorize.
        if (is_nullorempty($parent_id) && is_nullorempty($parent_type)) {
            return null;
        }
        // Linkage that cannot be fully resolved -> cannot safely attach.
        if (is_nullorempty($parent_id) || is_nullorempty($parent_type)) {
            return ['parent' => 'Both parent_id and parent_type are required to set a parent.'];
        }

        $parent_table = CustomTable::getEloquent($parent_type);
        if (!isset($parent_table)) {
            return ['parent_type' => 'Invalid parent_type.'];
        }

        // Require access to the specific parent row (same check FileController uses).
        if (!$parent_table->hasPermissionData($parent_id)) {
            return ['parent_id' => 'No permission for the specified parent data.'];
        }

        return null;
    }

    /**
     * Check that the body of a create or update holds the columns as an object:
     * "value" (or "data") an object, or a list of objects. In a list, a row with
     * a "value" key must hold an object there.
     * Returns null when the shape is right, otherwise the errors to answer with.
     *
     * @param Request $request
     * @return array<mixed>|null
     */
    protected function validateRootValuesShape(Request $request): ?array
    {
        $key = $request->has('value') ? 'value' : 'data';
        $values = $request->get($key);

        if (!is_array($values) || count($values) === 0) {
            return [$key => trans('validation.required', ['attribute' => $key])];
        }
        if (!is_vector($values)) {
            return null;
        }

        $errors = [];
        foreach ($values as $index => $value) {
            if (is_array($value) && array_key_exists('value', $value)) {
                $value = $value['value'];
            }
            if (!is_array($value)) {
                $errors[] = [
                    'line_no' => $index,
                    'error' => ['value' => trans('validation.array', ['attribute' => 'value'])],
                ];
            }
        }
        return count($errors) > 0 ? $errors : null;
    }

    /**
     * Get root values from post data.
     * root value is ex. {"parent_type": "sales", "parent_id": 1, "value": {"sale_code": "XYZ", "sale_name": "Sample"}}
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function getRootValuesFromPost(Request $request, &$is_single)
    {
        $rootValues = [];
        $systemKeys = ['parent_id', 'parent_type', 'updated_at'];

        if ($request->has('value')) {
            $values = $request->get('value');
        } else {
            $values = $request->get('data');
        }

        if (!is_vector($values)) {
            $rootValue = ['value' => $values];

            foreach ($systemKeys as $systemKey) {
                if ($request->has($systemKey)) {
                    $rootValue[$systemKey] = $request->get($systemKey);
                }
                if (array_key_exists($systemKey, $rootValue['value'])) {
                    $rootValue[$systemKey] = $rootValue['value'][$systemKey];
                    unset($rootValue['value'][$systemKey]);
                }
            }

            $rootValues[] = $rootValue;
            $is_single = true;
        } else {
            $rootValues = collect($values)->map(function ($value) use ($systemKeys) {
                if (array_key_exists('value', $value)) {
                    $rootValue = $value;
                } else {
                    $rootValue = ['value' => $value];

                    foreach ($systemKeys as $systemKey) {
                        if (array_key_exists($systemKey, $rootValue['value'])) {
                            $rootValue[$systemKey] = $rootValue['value'][$systemKey];
                            unset($rootValue['value'][$systemKey]);
                        }
                    }
                }

                return $rootValue;
            })->toArray();
        }

        return $rootValues;
    }

    // @phpstan-ignore-next-line
    protected function convertFindKeys(&$rootValues, $request)
    {
        if (is_null($findKeys = $request->get('findKeys'))) {
            return true;
        }

        $errors = [];

        $processOptions = [
            'onlyValue' => true,
            'errorCallback' => function ($message, $key) use (&$errors) {
                $errors[$key] = $message;
            },
            'setting' => collect($findKeys)->map(function ($value, $key) {
                return [
                    'column_name' => $key,
                    'target_column_name' => $value
                ];
            })->toArray()];

        foreach ($rootValues as &$rootValue) {
            $rootValue['value'] = DataImportExportService::processCustomValue($this->custom_columns, array_get($rootValue, 'value'), $processOptions);
        }

        return count($errors) > 0 ? $errors : true;
    }

    /**
     * get calendar data
     * @return mixed
     */
    public function calendarList(Request $request)
    {
        if (($code = $this->custom_table->enableAccess()) !== true) {
            // @phpstan-ignore-next-line
            return abortJson(403, $code);
        }

        // filtered query
        if ($request->has('dashboard')) {
            $is_dashboard = boolval($request->get('dashboard'));
        } else {
            $is_dashboard = false;
        }
        $custom_view = CustomView::getDefault($this->custom_table, true, $is_dashboard);
        $start = $request->get('start');
        $end = $request->get('end');
        if (!isset($start) || !isset($end)) {
            return [];
        }

        $start = Carbon::parse($start);
        $end = Carbon::parse($end);
        // the days of the calendar are the days of the user: a day more on each side for the date and times (ISS02835)
        if (UserTimezone::differs()) {
            $start->subDay();
            $end->addDay();
        }

        $table_name = $this->custom_table->table_name;
        // get paginate
        $model = $this->custom_table->getValueQuery();
        // filter model
        $custom_view->filterSortModel($model);

        $tasks = [];
        /** @var CustomViewColumn $custom_view_column */
        foreach ($custom_view->custom_view_columns as $custom_view_column) {
            if ($custom_view_column->view_column_type == ConditionType::COLUMN) {
                $start_custom_column = $custom_view_column->custom_column;
                if (!($start_custom_column instanceof \Exceedone\Exment\Model\CustomColumn)) {
                    continue; // the column was deleted
                }
                // query column and the row attribute read back (setCalendarDate)
                $target_start_column = ColumnQueryKey::index($start_custom_column)->expression();
            } else {
                $target_start_column = SystemColumn::getOption(['id' => $custom_view_column->view_column_target_id])['name'];
            }

            if (isset($custom_view_column->view_column_end_date)) {
                $end_date_target = $custom_view_column->getOption('end_date_target');
                if ($custom_view_column->view_column_end_date_type == ConditionType::COLUMN) {
                    $target_end_custom_column = CustomColumn::getEloquent($end_date_target);
                    $target_end_column = ColumnQueryKey::index($target_end_custom_column)->expression();
                } else {
                    $target_end_column = SystemColumn::getOption(['id' => $end_date_target])['name'];
                }
            } else {
                $target_end_column = null;
            }

            // clone model for re use
            $query = $this->getCalendarQuery($model, $start, $end, $target_start_column, $target_end_column ?? null);
            $data = $query->take(config('exment.calendar_max_size_count', 300))->get();

            foreach ($data as $row) {
                $task = [
                    'title' => $row->getLabel(),
                    'url' => admin_url('data', [$table_name, $row->id]),
                    'color' => $custom_view_column->view_column_color,
                    'textColor' => $custom_view_column->view_column_font_color,

                    'id' => $row->id,
                    // the encrypted columns masked, as the API gives a record (ISS00148)
                    'value' => EncryptedColumns::maskValues($row->value, $this->custom_table),
                ];
                if (boolval(config('exment.calendar_data_get_value'))) {
                    $task['id'] = $row->id;
                    $task['value'] = EncryptedColumns::maskValues($row->value, $this->custom_table);
                }

                $this->setCalendarDate($task, $row, $target_start_column, $target_end_column);

                $tasks[] = $task;
            }
        }
        return json_encode($tasks);
    }

    /**
     * Get calendar query
     * ex. display: 4/1 - 4/30
     *
     * @param $model
     * @param $start
     * @param $end
     * @param $target_start_column
     * @param $target_end_column
     * @return mixed
     * @throws \Exception
     */
    // @phpstan-ignore-next-line
    protected function getCalendarQuery($model, $start, $end, $target_start_column, $target_end_column)
    {
        $db_table_name = getDBTableName($this->custom_table);
        $query = clone $model;
        // filter end data
        if (isset($target_end_column)) {
            // filter enddate.
            // ex. 4/1 - endDate - 4/30
            $endQuery = (clone $query);
            $endQuery = $endQuery->where((function ($query) use ($db_table_name, $target_end_column, $start, $end) {
                $query->where("$db_table_name.$target_end_column", '>=', $start->toDateString())
                ->where("$db_table_name.$target_end_column", '<', $end->toDateString());
            }))->select("$db_table_name.id");

            // filter start and enddate.
            // ex. startDate - 4/1 - 4/30 - endDate
            $startEndQuery = (clone $query);
            $startEndQuery = $startEndQuery->where((function ($query) use ($db_table_name, $target_start_column, $target_end_column, $start, $end) {
                $query->where("$db_table_name.$target_start_column", '<=', $start->toDateString())
                ->where("$db_table_name.$target_end_column", '>=', $end->toDateString());
            }))->select("$db_table_name.id");
        }

        if ($query instanceof \Illuminate\Database\Eloquent\Model) {
            $query = $query->getQuery();
        }

        // filter startDate
        // ex. 4/1 - startDate - 4/30
        $query->where(function ($query) use ($db_table_name, $target_start_column, $start, $end) {
            $query->where("$db_table_name.$target_start_column", '>=', $start->toDateString())
            ->where("$db_table_name.$target_start_column", '<', $end->toDateString());
        })->select("$db_table_name.id");

        // union queries
        if (isset($endQuery)) {
            $query->union($endQuery);
        }
        if (isset($startEndQuery)) {
            $query->union($startEndQuery);
        }

        // get target ids
        $ids = \DB::query()->fromSub($query, 'sub')->pluck('id');

        $result = clone $model;
        // return as eloquent
        return $result->whereIn("$db_table_name.id", $ids);
    }

    /**
     * Set calendar date. check date or datetime
     *
     * @param array $task
     * @param mixed $row
     * @return void
     */
    // @phpstan-ignore-next-line
    protected function setCalendarDate(&$task, $row, $target_start_column, $target_end_column)
    {
        $dt = $row->{$target_start_column};
        if (isset($target_end_column)) {
            $dtEnd = $row->{$target_end_column};
        } else {
            $dtEnd = null;
        }

        if ($dt instanceof Carbon) {
            $dt = $dt->toDateTimeString();
        }
        if (isset($dtEnd) && $dtEnd instanceof Carbon) {
            $dtEnd = $dtEnd->toDateTimeString();
        }

        // get columnType
        $dtType = ColumnType::getDateType($dt);
        $dtEndType = ColumnType::getDateType($dtEnd);

        // set
        $allDayBetween = $dtType == ColumnType::DATE && $dtEndType == ColumnType::DATE;

        // a date and time in the time zone of the user; a date as it is (ISS02835)
        $task['start'] = $dtType == ColumnType::DATETIME ? UserTimezone::formatToUser($dt) : $dt;
        if (isset($dtEnd)) {
            $task['end'] = $dtEndType == ColumnType::DATETIME ? UserTimezone::formatToUser($dtEnd) : $dtEnd;
        }
        $task['allDayBetween'] = $allDayBetween;
    }


    /**
     * Convert base64 encode file
     *
     * @param array $value input value
     * @return array Value after converting base64 encode file, and files value
     */
    // @phpstan-ignore-next-line
    protected function convertFileData($value)
    {
        // get file columns
        $file_columns = $this->custom_table->custom_columns_cache->filter(function ($column) {
            return ColumnType::isAttachment($column->column_type);
        });

        $files = [];

        foreach ($file_columns as $file_column) {
            // if not key in value, set default value
            if (!array_has($value, $file_column->column_name)) {
                continue;
            }
            $file_value = $value[$file_column->column_name];
            // convert file name for validation
            list($fileNames, $fileValues) = $this->getFileValue($file_column, $file_value);
            $value[$file_column->column_name] = $fileNames;

            // append file data
            $files[$file_column->column_name] = $fileValues;
        }

        return [$value, $files];
    }


    // @phpstan-ignore-next-line
    protected function getFileValue(CustomColumn $file_column, $file_value): ?array
    {
        // whether is_vector, set as array
        if (!is_vector($file_value)) {
            $file_value = [$file_value];
        }

        $names = [];
        $result = [];
        foreach ($file_value as $file_v) {
            if (!array_has($file_v, 'name') || !array_has($file_v, 'base64')) {
                continue;
            }

            $file_name = $file_v['name'];
            $file_data = $file_v['base64'];
            $file_data = base64_decode($file_data);

            $names[] = $file_name;
            $result[] = [
                'name' => $file_name,
                'data' => $file_data,
                'custom_column' => $file_column,
            ];
        }

        if (!$file_column->isMultipleEnabled()) {
            return count($result) > 0 ? [$names[0], $result[0]] : null;
        }

        return [$names, $result];
    }

    /**
     * Save fileinfo after custom_value save
     *
     * @param CustomTable $custom_table
     * @param array $files
     * @param array $value
     * @param array $originalValue
     * @return void
     */
    // @phpstan-ignore-next-line
    protected function saveFile($custom_table, $files, &$value, $originalValue)
    {
        // all the files of the record first: when the storage does not take one, the others are of no record
        $stored = [];
        try {
            foreach ($files as $column_name => $fileInfos) {
                foreach (is_vector($fileInfos) ? $fileInfos : [$fileInfos] as $i => $fileInfo) {
                    $stored[$column_name][$i] = File::storeAs(FileType::CUSTOM_VALUE_COLUMN, array_get($fileInfo, 'data'), $custom_table->table_name, array_get($fileInfo, 'name'));
                    // at once: when a later one is not taken, the transaction goes back and this one is removed with it
                    \Exceedone\Exment\Services\UploadCleanup::watch($stored[$column_name][$i]);
                }
            }
        } catch (\Exceedone\Exment\Exceptions\FileNotStoredException $ex) {
            foreach (array_merge(...array_values(array_map('array_values', $stored))) as $file) {
                rescue(fn () => File::deleteFileInfo($file));
            }
            throw $ex;
        }

        foreach ($files as $column_name => $fileInfos) {
            $result = [];

            if (!is_vector($fileInfos)) {
                $fileInfos = [$fileInfos];
            }

            foreach ($fileInfos as $i => $fileInfo) {
                $custom_column = array_get($fileInfo, 'custom_column');
                $file = $stored[$column_name][$i];

                // save file info
                \Exment::setFileRequestSession(
                    $file,
                    $custom_column->column_name,
                    $custom_table,
                    !$custom_column->isMultipleEnabled()
                );
                $result[] = path_join($file->local_dirname, $file->local_filename);
            }

            // set custom value
            if (!isset($custom_column) || !$custom_column->isMultipleEnabled()) {
                $value[$column_name] = count($result) > 0 ? $result[0] : null;
            } else {
                // If multiple, merge original array
                $value[$column_name] = array_merge(array_get($originalValue, $column_name) ?? [], $result);
            }
        }
    }


    // @phpstan-ignore-next-line
    protected function getDocumentArray($document)
    {
        return [
            'name' => $document->label,
            'url' => $document->url,
            'api_url' => $document->api_url,
            'created_at' => $document->created_at->__toString(),
            'created_user_id' => $document->created_user_id,
        ];
    }

    /**
     * @param \Exceedone\Exment\Model\CustomValue $comment
     * @return array<string, mixed>
     */
    protected function getCommentArray($comment)
    {
        return [
            'id' => $comment->id,
            'suuid' => $comment->suuid,
            'comment' => $comment->getValue('comment_detail'),
            'created_at' => $comment->created_at->__toString(),
            // a model just saved holds the id as the string it was given: answer the number the list answers
            'created_user_id' => is_numeric($comment->created_user_id) ? intval($comment->created_user_id) : $comment->created_user_id,
            'created_user' => $comment->created_user,
        ];
    }

    /**
     * Get order by array from request
     *
     * @param Request $request
     * @return array|Response offset 0 : target column name, 1 : 'asc' or 'desc'
     */
    // @phpstan-ignore-next-line
    protected function getOrderBy(Request $request)
    {
        if (!$request->has('orderby')) {
            return [];
        }

        $orderby_list = [];
        $orderby = $request->get('orderby');
        $params = explode(',', $orderby);

        foreach ($params as $param) {
            $values = preg_split("/\s+/", trim($param));
            $numeric = null;
            // @phpstan-ignore-next-line
            $column_name = $values[0];
            // @phpstan-ignore-next-line
            if (count($values) > 1 && !preg_match('/^(asc|desc)$/i', $values[1])) {
                return abortJson(400, ErrorCode::INVALID_PARAMS());
            }
            if (SystemColumn::isSqlValid($column_name)) {
            } else {
                $column = CustomColumn::getEloquent($column_name, $this->custom_table);
                if (!isset($column)) {
                    return abortJson(400, ErrorCode::INVALID_PARAMS());
                } elseif (!$column->index_enabled) {
                    return abortJson(400, ErrorCode::NOT_INDEX_ENABLED());
                }
                // a number column with its numeric index column, or its typed column on a table reading them: in
                // the order of the numbers (9, 10, 89, 100), not of the text (10, 100, 89, 9)
                $numeric = NumericIndexColumn::numberKey($column);
                // a number column of a table between the forms without either (the numeric index column not made): the
                // cast of the value, never the order of the text (99, 98, ..., 100)
                $cast = $numeric === null && NumericIndexColumn::castsWithoutKey($column)
                    ? \DB::raw(NumericIndexColumn::castExpression($column)) : null;
                // a long text by the column it is sorted by; a date or a time of a table reading its typed columns by the
                // typed one, as a list sorts it: the same order as the text of the index column, and a smaller sort
                $column_name = $numeric ?? $cast ?? \Exceedone\Exment\Services\Storage\PhysicalTextSearch::sortKey($column)
                    ?? (in_array(PhysicalColumnType::of($column), [PhysicalColumnType::DATE, PhysicalColumnType::DATETIME, PhysicalColumnType::TIME], true)
                        ? PhysicalQueryRouting::typedKeyFor($column, CustomColumn::QUERY_PURPOSE_SORT) : null)
                    ?? ColumnQueryKey::index($column)->expression();
            }
            // @phpstan-ignore-next-line
            $orderby_list[] = [$column_name, count($values) > 1 ? $values[1] : 'asc', $numeric !== null];
        }

        return $orderby_list;
    }

    /**
     * Set order by query
     *
     * @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Schema\Builder $query
     * @param array $orderby_list
     * @return void
     */
    // @phpstan-ignore-next-line
    protected function setOrderByQuery($query, $orderby_list)
    {
        if (empty($orderby_list)) {
            return;
        }

        // set order by
        $hasId = false;
        foreach ($orderby_list as $item) {
            if (is_string($item[0]) && $item[0] == 'id') {
                $hasId = true;
            }
            // @phpstan-ignore-next-line
            $query->orderBy($item[0], $item[1]);
        }

        if (!$hasId) {
            // after a number column sorted by its numeric index column: id in the same direction, so the
            // index (column_<suuid>_n, deleted_at, id) is read in its order (backward for desc)
            $last = end($orderby_list);
            $direction = is_array($last) && !empty($last[2]) ? strtolower(strval($last[1])) : 'asc';
            // @phpstan-ignore-next-line
            $query->orderBy('id', $direction === 'desc' ? 'desc' : 'asc');
        }
    }
}
