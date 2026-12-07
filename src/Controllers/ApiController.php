<?php

namespace Exceedone\Exment\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\Response;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ErrorCode;
use Validator;
use Carbon\Carbon;

/**
 * Api about target table
 */
class ApiController extends AdminControllerBase
{
    use ApiTrait;

    /**
     * get Exment version
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function version(Request $request)
    {
        return response()->json(['version' => (new \Exceedone\Exment\Exment())->version(false)]);
    }

    /**
     * get login user info
     * @param Request $request
     * @return array<string, mixed>|null
     */
    public function me(Request $request)
    {
        $base_user = \Exment::user()->base_user ?? null;
        if (!isset($base_user)) {
            return null;
        }
        $base_user = $base_user->makeHidden(CustomTable::getEloquent(SystemTableName::USER)->getMakeHiddenArray())
            ->toArray();

        if ($request->has('dot') && boolval($request->get('dot'))) {
            $base_user = array_dot($base_user);
        }
        return $base_user;
    }

    /**
     * get login user avatar
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse|\Symfony\Component\HttpFoundation\StreamedResponse|null
     */
    public function avatar(Request $request)
    {
        $avatar = \Exment::user()->avatar ?? null;
        $isBase64 = $request->has('base64') && boolval($request->get('base64'));
        $isdefault = $request->has('default') && boolval($request->get('default'));

        // Is not has avatar
        if (!isset($avatar)) {
            // If download default instead of avatar
            if ($isdefault) {
                $defaultPath = base_path(path_join('public', Define::USER_IMAGE_LINK));
                if ($isBase64) {
                    return response()->json(['base64' => base64_encode(\File::get($defaultPath))]);
                }
                return response()->stream(function () use ($defaultPath) {
                    echo \File::get($defaultPath);
                }, 200, ['Content-Type' => 'image/png']);
            }

            // not download default, return as null
            if ($isBase64) {
                return response()->json(['base64' => null]);
            }
            return null;
        }

        if ($isBase64) {
            return response()->json(['base64' => base64_encode(\Storage::disk(config('admin.upload.disk'))->get($avatar))]);
        }
        return \Storage::disk(config('admin.upload.disk'))->response($avatar);
    }

    /**
     * get table list
     * @return mixed
     */
    public function tablelist(Request $request)
    {
        // if (!\Exment::user()->hasPermission(Permission::AVAILABLE_ACCESS_CUSTOM_VALUE)) {
        //     return abortJson(403, ErrorCode::PERMISSION_DENY());
        // }

        // get and check query parameter
        if (($count = $this->getCount($request)) instanceof Response) {
            return $count;
        }

        $options = [
            'getModel' => false,
            'with' => $this->getJoinTables($request, 'custom'),
            'permissions' => Permission::AVAILABLE_ACCESS_CUSTOM_VALUE
        ];
        // filterd by id
        if ($request->has('id')) {
            $ids = explode(',', $request->get('id'));
            $options['filter'] = function ($model) use ($ids) {
                $model->whereIn('id', $ids);
                return $model;
            };
        }

        // filter table
        $query = CustomTable::query();
        CustomTable::filterList($query, $options);
        return $query->paginate($count ?? config('exment.api_default_data_count'));
    }

    /**
     * get column list
     * @return mixed
     */
    public function columns(Request $request)
    {
        return $this->_getcolumns($request, false);
    }

    /**
     * get column list
     * @return mixed
     */
    public function indexcolumns(Request $request)
    {
        return $this->_getcolumns($request);
    }

    /**
     * get column list
     *
     * @param Request $request
     * @param bool $onlyIndex
     * @return mixed
     */
    protected function _getcolumns(Request $request, $onlyIndex = true)
    {
        if (!\Exment::user()->hasPermission(Permission::AVAILABLE_ACCESS_CUSTOM_VALUE)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }

        // if execute as selecting column_type
        if ($request->has('custom_type')) {
            // check user or organization
            if (!ColumnType::isUserOrganization($request->get('q'))) {
                return [];
            }
        }

        $table = $request->get('q');
        if (!isset($table)) {
            return [];
        }

        if ($onlyIndex) {
            return CustomTable::getEloquent($table)->custom_columns()->indexEnabled()->get();
        } else {
            return CustomTable::getEloquent($table)->custom_columns()->get();
        }
    }

    /**
     * get filter view list
     * @return mixed
     */
    public function filterviews(Request $request)
    {
        if (!\Exment::user()->hasPermission(Permission::AVAILABLE_ACCESS_CUSTOM_VALUE)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }

        $table = $request->get('q');
        if (!isset($table)) {
            return [];
        }

        // if execute as selecting column_type
        if ($request->has('custom_type')) {
            // check user or organization
            if (!ColumnType::isUserOrganization($table)) {
                return [];
            }
        }
        $table = CustomTable::getEloquent($table);
        if (!isset($table)) {
            return [];
        }

        return CustomView::where('custom_table_id', $table->id)
            ->where('view_kind_type', ViewKindType::FILTER)
            ->get();
    }

    /**
     * get table data by id or table_name
     * @param mixed $tableKey id or table_name
     * @return mixed
     */
    public function table($tableKey, Request $request)
    {
        $withs = $this->getJoinTables($request, 'custom');
        $table = CustomTable::getEloquent($tableKey, $withs);

        if (!isset($table)) {
            return abortJson(400, ErrorCode::DATA_NOT_FOUND());
        }

        if (!$table->hasPermission(Permission::AVAILABLE_ACCESS_CUSTOM_VALUE)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }
        return $table;
    }

    /**
     * get column data by id
     * @param mixed $id
     * @return mixed
     */
    public function column($id, Request $request)
    {
        // @phpstan-ignore-next-line
        return $this->responseColumn($request, CustomColumn::find($id));
    }

    /**
     * get view
     * @param mixed $idOrSuuid if length is 20, use suuid
     * @return mixed
     */
    public function view(Request $request, $idOrSuuid)
    {
        $query = CustomView::query();
        if (strlen($idOrSuuid) == 20) {
            $query->where('suuid', $idOrSuuid);
        } else {
            $query->where('id', $idOrSuuid);
        }

        $view = $query->first();
        if (!isset($view)) {
            return abortJson(400, ErrorCode::DATA_NOT_FOUND());
        }

        // check permission on the view's owning table, same as sibling table()/views(). (JVN#20312919)
        $custom_table = $view->custom_table;
        if (!isset($custom_table) || !$custom_table->hasPermission(Permission::AVAILABLE_ACCESS_CUSTOM_VALUE)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }

        return $view;
    }



    /**
     * get columns that belongs table using column id
     * 1. find column and get column info
     * 2. get column target table
     * 3. get columns that belongs to target table
     * @param mixed $id select_table custon_column id
     */
    // @phpstan-ignore-next-line
    public function targetBelongsColumns($id)
    {
        if (!isset($id)) {
            return [];
        }
        // get custom column
        $custom_column = CustomColumn::getEloquent($id);

        // if column_type is not select_table, return []
        if (!ColumnType::isSelectTable(array_get($custom_column, 'column_type'))) {
            return [];
        }

        // get select_target_table
        $select_target_table = $custom_column->select_target_table;
        if (!isset($select_target_table)) {
            return [];
        }

        $target_table = CustomTable::getEloquent($select_target_table);
        if (!isset($target_table)) {
            return [];
        }

        // check permission on the resolved target table, same as sibling table(). (JVN#20312919)
        if (!$target_table->hasPermission(Permission::AVAILABLE_ACCESS_CUSTOM_VALUE)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }

        return $target_table
            ->custom_columns()
            ->selectRaw('id as view_id, column_view_name as view_name')
            ->get();
    }



    /**
     * get auth logs
     */
    // @phpstan-ignore-next-line
    public function authLogs(Request $request)
    {
        $login_user = \Exment::user();
        if (!$login_user->hasPermission(Permission::SYSTEM)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }

        // get and check query parameter
        if (($count = $this->getCount($request)) instanceof Response) {
            return $count;
        }

        // get query
        $query = OperationLog::query()
            ->with('user');

        // filterd by items
        if ($request->has('login_user_id')) {
            $query->where('user_id', $request->get('login_user_id'));
        }
        if ($request->has('base_user_id')) {
            $base_user = CustomTable::getEloquent(SystemTableName::USER)->getValueModel($request->get('base_user_id'));
            if ($base_user) {
                $query->whereIn('user_id', $base_user->login_users->pluck('id')->toArray());
            } else {
                $query->whereNotMatch();
            }
        }
        if ($request->has('path')) {
            $query->where('path', $request->get('path'));
        }
        if ($request->has('method')) {
            $query->where('method', strtoupper($request->get('method')));
        }
        if ($request->has('ip')) {
            $query->where('ip', $request->get('ip'));
        }
        if ($request->has('target_datetime_start')) {
            $query->where('created_at', '>=', $request->get('target_datetime_start'));
        }
        if ($request->has('target_datetime_end')) {
            // Append 1 second for sql server
            $target_datetime_end = Carbon::parse($request->get('target_datetime_end'));
            $target_datetime_end = $target_datetime_end->addSeconds(1);
            $query->where('created_at', '<', $target_datetime_end->format('Y-m-d H:i:s'));
        }

        $query->orderBy('created_at', 'desc');
        $paginator = $query->paginate($count);

        $paginator->appends($request->all([
            'login_user_id',
            'base_user_id',
            'path',
            'method',
            'ip',
            'target_datetime_start',
            'target_datetime_end',
        ]))->makeHidden('user');

        return $paginator;
    }


    /**
     * get auth log
     */
    // @phpstan-ignore-next-line
    public function authLog(Request $request, $id)
    {
        $login_user = \Exment::user();
        if (!$login_user->hasPermission(Permission::SYSTEM)) {
            return abortJson(403, ErrorCode::PERMISSION_DENY());
        }

        // get and check query parameter
        if (($count = $this->getCount($request)) instanceof Response) {
            return $count;
        }

        $result = OperationLog::find($id);
        return $result ? $result->makeHidden('user') : [];
    }



    /**
     * create notify
     */
    // @phpstan-ignore-next-line
    public function notifyCreate(Request $request)
    {
        $is_single = false;

        $validator = Validator::make($request->all(), [
            'target_users' => 'required',
            'notify_subject' => 'required',
            'notify_body' => 'required',
        ]);
        if ($validator->fails()) {
            return abortJson(400, [
                'errors' => $this->getErrorMessages($validator)
            ], ErrorCode::VALIDATION_ERROR());
        }

        $target_users = $request->get('target_users');

        if (!is_array($target_users)) {
            $target_users = explode(',', $target_users);
            $is_single = count($target_users) == 1;
        }

        $error_users = collect($target_users)->filter(function ($target_user) {
            return is_null(getModelName(SystemTableName::USER)::find($target_user));
        });

        if ($error_users->count() > 0) {
            return abortJson(400, [
                'errors' => ['target_users' => exmtrans('api.errors.user_notfound', $error_users->implode(','))]
            ], ErrorCode::VALIDATION_ERROR());
        }

        $response = [];

        foreach ($target_users as $target_user) {
            $notify = new NotifyNavbar();

            $notify->fill([
                'notify_id' => 0,
                'target_user_id' => $target_user,
                'notify_subject' => $request->get('notify_subject'),
                'notify_body' => $request->get('notify_body'),
                'trigger_user_id' => \Exment::getUserId()
            ]);

            $notify->saveOrFail();

            $response[] = $notify;
        }

        if ($is_single && count($response) > 0) {
            return $response[0];
        } else {
            return $response;
        }
    }

    /**
     * Get notify List
     *
     * @param Request $request
     * @return \Illuminate\Config\Repository|\Illuminate\Contracts\Foundation\Application|mixed|Response|null
     */
    public function notifyList(Request $request)
    {
        if (($reqCount = $this->getCount($request)) instanceof Response) {
            return $reqCount;
        }

        // get notify NotifyNavbar list
        $query = NotifyNavbar::where('target_user_id', \Exment::getUserId());

        if (!boolval($request->get('all', false))) {
            $query->where('read_flg', false);
        }

        $count = $query->count();
        $paginator = $query->paginate($reqCount);

        // set appends
        $paginator->appends([
            'count' => $count,
        ]);
        if ($request->has('all')) {
            $paginator->appends([
                'all' => $request->get('all'),
            ]);
        }

        return $paginator;
    }

    /**
     * Get notify for page
     *
     * @param Request $request
     * @return array
     */
    // @phpstan-ignore-next-line
    public function notifyPage(Request $request)
    {
        // Cached per user for one poll interval (ISS02824): every open browser asks this on a
        // timer. NotifyNavbar moves the user's cache version whenever one of their notifications
        // is made, read or deleted, so the next poll is fresh.
        $cacheKey = NotifyNavbar::navbarCacheKey();
        $page = is_null($cacheKey)
            ? $this->buildNotifyPage()
            : \Exceedone\Exment\Services\PlainCache::remember($cacheKey, \Exceedone\Exment\Form\Navbar\NotifyNav::interval(), function () {
                return $this->buildNotifyPage();
            });

        // what an application adds to every poll, never from the cache above (ScreenExtensions notify.poll)
        return \Exceedone\Exment\Services\ScreenExtensions::filter('notify.poll', $page);
    }

    /** The most notifications the bell lists (ISS00360). */
    public const NOTIFY_PAGE_MAX_ITEMS = 20;

    /** How long a read notification stays in the bell, greyed, in days (ISS00360). */
    public const NOTIFY_PAGE_READ_DAYS = 7;

    /**
     * The payload notifyPage() serves and caches: the unread count (the badge) and the list of the
     * bell: the unread notifications, newest first, then the ones read that came in the last
     * NOTIFY_PAGE_READ_DAYS days (greyed), NOTIFY_PAGE_MAX_ITEMS at most. A read notification
     * stays in the list instead of going away (ISS00360); nothing is deleted.
     *
     * @return array<string, mixed>
     */
    protected function buildNotifyPage(): array
    {
        $count = NotifyNavbar::where('target_user_id', \Exment::getUserId())
            ->where('read_flg', false)
            ->count();

        // the scope of the model orders unread first, then newest first
        $since = \Carbon\Carbon::now()->subDays(static::NOTIFY_PAGE_READ_DAYS);
        $list = NotifyNavbar::where('target_user_id', \Exment::getUserId())
            ->where(function ($query) use ($since) {
                $query->where('read_flg', false)
                    ->orWhere('created_at', '>=', $since);
            })
            ->take(static::NOTIFY_PAGE_MAX_ITEMS)
            ->get();

        return [
            'count' => $count,
            'items' => $list->map(function ($l) {
                $custom_table = CustomTable::getEloquent(array_get($l, 'parent_type'));
                if (isset($custom_table)) {
                    $icon = $custom_table->getOption('icon');
                    $color = $custom_table->getOption('color');
                    $table_view_name = $custom_table->table_view_name;
                }

                return [
                    'id' => array_get($l, 'id'),
                    'icon' => $icon ?? 'fa-bell',
                    'color' => $color ?? null,
                    'table_view_name' => $table_view_name ?? null,
                    'label' => array_get($l, 'notify_subject'),
                    // the record, on the screen of the plugin that shows it when one does (show() / RecordUrl)
                    'href' => admin_urls('notify_navbar', $l->id),
                    'read' => boolval(array_get($l, 'read_flg')),
                ];
            })->values()->all(),
            'noItemMessage' => exmtrans('notify_navbar.message.no_newitem')
        ];
    }

    /**
     * Feature 1: Get the current user's un-actioned workflow tasks for the navbar icon.
     * Mirrors notifyPage(): returns the unseen count for the badge and the top tasks for the
     * dropdown list.
     *
     * @param Request $request
     * @return array
     */
    // @phpstan-ignore-next-line
    public function workflowTaskPage(Request $request)
    {
        // Cached per user for one poll interval. The scan behind this answer walks every
        // pending record of every workflow table - it grows with the TABLES, not with the
        // caller's own tasks (measured: ~0.6s for a user with 269 tasks once one table held
        // 53,000 rows) - and it runs on a timer in EVERY open browser. The cache bounds that
        // to one scan per user per interval, however many tabs are open. WorkflowTaskService
        // bumps the key's version whenever this user's own view changes (marking, unmarking,
        // acting on a workflow, deleting a record), so their very next poll is fresh; what
        // OTHER users change becomes visible when the cache expires - within one interval,
        // the same delay polling itself already has.
        // A restore replaces the database (ISS02986): while it goes on, the tables of the workflows
        // can be missing, or back without their views. The badge then says nothing (0), never an
        // error; the empty answer is not cached, so the next poll after the restore is real.
        if (\Exceedone\Exment\Services\BackupRestore\BackupRuns::restoringStatus() !== null) {
            return $this->emptyWorkflowTaskPage();
        }
        try {
            $cacheKey = \Exceedone\Exment\Services\Workflow\WorkflowTaskService::navbarCacheKey();
            if (is_null($cacheKey)) {
                // no user record to key on (and nothing to scan for either: every read of such
                // an account answers empty)
                return $this->buildWorkflowTaskPage();
            }

            return \Exceedone\Exment\Services\PlainCache::remember($cacheKey, \Exceedone\Exment\Form\Navbar\WorkflowTaskNav::interval(), function () {
                return $this->buildWorkflowTaskPage();
            });
        } catch (\Illuminate\Database\QueryException $e) {
            // only when what it reads is not there (a restore, or one that stopped half way): any
            // other error of the database is an error as before
            if (!\Exceedone\Exment\Services\Workflow\WorkflowTaskService::tablesMissing()) {
                throw $e;
            }
            \Log::info('[Exment] the workflow tasks of the navbar: the tables of the workflows are not there (a restore?): ' . $e->getMessage());
            return $this->emptyWorkflowTaskPage();
        }
    }

    /**
     * The answer of workflowTaskPage() when nothing can be read: no badge, no item.
     *
     * @return array{count: int, items: array<int, array<string, mixed>>, noItemMessage: mixed}
     */
    protected function emptyWorkflowTaskPage(): array
    {
        return ['count' => 0, 'items' => [], 'noItemMessage' => exmtrans('workflow_task.empty')];
    }

    /**
     * The payload workflowTaskPage() serves and caches: the unseen count for the badge and
     * the top tasks for the dropdown.
     *
     * @return array{count: int, items: array<int, array<string, mixed>>, noItemMessage: mixed}
     */
    protected function buildWorkflowTaskPage(): array
    {
        $service = new \Exceedone\Exment\Services\Workflow\WorkflowTaskService();

        // Two different numbers on purpose:
        //   count = tasks the user has not OPENED yet   -> the red badge
        //   items = tasks that still need an ACTION     -> the dropdown list
        // Returning an empty item list whenever count is 0 is what made "mark all as seen" print
        // "there is no un-actioned task" over a list screen that still had every one of them: the
        // badge went to zero, the tasks did not go anywhere.
        //
        // Both reads stay deliberately small: one COUNT per workflow table for the badge, and at
        // most NAVBAR_ITEM_COUNT rows per table for the list. This runs on a timer, in every open
        // browser.
        $count = $service->countUnseen();

        // an array, not a collection: the cache keeps no object (PlainCache)
        /** @var array<int, array<string, mixed>> $items */
        $items = $service->topPending()->map(function ($row) {
            return [
                'icon' => $row['icon'],
                'color' => $row['color'],
                'table_view_name' => $row['table_view_name'],
                'label' => $row['label'],
                'status_name' => $row['status_name'],
                // seen and unseen tasks are listed together now, so the dropdown prints the
                // unseen ones in bold - otherwise the badge number cannot be explained
                'seen' => $row['seen'],
                'href' => admin_url('workflow_task/read') . '?key=' . rawurlencode($row['task_key']),
            ];
        })->values()->all();

        return [
            'count' => $count,
            'items' => $items,
            'noItemMessage' => exmtrans('workflow_task.empty'),
        ];
    }

    /**
     * Get user or organization for select
     *
     * @param Request $request
     * @return \Illuminate\Config\Repository|\Illuminate\Contracts\Foundation\Application|LengthAwarePaginator|mixed|Response|null
     */
    public function userOrganizationSelect(Request $request)
    {
        $keys = [SystemTableName::USER];
        if (System::organization_available()) {
            $keys[] = SystemTableName::ORGANIZATION;
        }

        $results = collect();
        // default count
        $count = config('exment.api_default_data_count', 20);
        foreach ($keys as $key) {
            $custom_table = CustomTable::getEloquent($key);

            if (($code = $custom_table->enableAccess()) !== true) {
                return abortJson(403, ErrorCode::PERMISSION_DENY());
            }

            $validator = \Validator::make($request->all(), [
                'q' => 'required',
            ]);
            if ($validator->fails()) {
                return abortJson(400, [
                    'errors' => $this->getErrorMessages($validator)
                ], ErrorCode::VALIDATION_ERROR());
            }

            // filtered query
            $q = $request->get('q');

            if (($count = $this->getCount($request)) instanceof Response) {
                return $count;
            }

            $options = [
                'makeHidden' => true,
                'maxCount' => $count,
            ];
            if (!is_null($display_table_id = $request->get('display_table_id'))) {
                $options['display_table'] = $display_table_id;
            }

            $result = $custom_table->searchValue($q, $options);

            // if call as select ajax, return id and text array
            $results = $results->merge(
                $result->map(function ($value) use ($key) {
                    return [
                        'id' => $key . '_' . $value->id,
                        'text' => $value->label,
                    ];
                })
            );
        }

        // get as paginator
        $paginator = new \Illuminate\Pagination\LengthAwarePaginator($results, count($results), $count, 1);

        return $paginator;
    }
}
