<?php

namespace Exceedone\Exment\Controllers;

use Carbon\Carbon;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\DataArchive;
use Exceedone\Exment\Model\DataArchiveEvent;
use Exceedone\Exment\Services\DataArchive\ArchiveException;
use Exceedone\Exment\Services\DataArchive\ArchiveStore;
use Exceedone\Exment\Services\DataArchive\DataArchiver;
use Exceedone\Exment\Services\DataArchive\Sources;
use Exceedone\Exment\Services\DataArchive\TableArchiver;
use Exceedone\Exment\Services\DataArchive\TableRows;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The data archive (ISS02970): the sources (with their policies, a preview, then the archive),
 * the archives (restore, trash, legal hold), the trash of the archives and the record.
 *
 * The system administrators do everything; the role groups with "Audit" see the lists and the record.
 */
class DataArchiveController extends AdminControllerBase
{
    public const TABS = ['sources', 'archives', 'trash', 'events', 'search', 'table'];

    public const PAGE_ROWS = 100;

    /** The rows of a search of an archive. */
    public const SEARCH_ROWS = 50;

    public function __construct()
    {
        $this->setPageInfo(exmtrans('data_archive.header'), exmtrans('data_archive.header'), exmtrans('data_archive.description'), 'fa-archive');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        if (!Permission::canAudit()) {
            abort(403);
        }
        $this->AdminContent($content);
        $tab = in_array($request->get('tab'), static::TABS, true) ? strval($request->get('tab')) : 'sources';
        $ready = DataArchive::tableExists();

        $data = [
            'tab' => $tab, 'ready' => $ready, 'isSystem' => $this->isSystem(),
            'url' => admin_url('data_archive'), 'driver' => ArchiveStore::driver(),
            'trashDays' => DataArchiver::DEFAULT_TRASH_DAYS, 'noticeDays' => DataArchiver::NOTICE_DAYS,
            'label' => function (?string $key): string {
                return static::labelOf($key);
            },
        ];
        if ($ready && $tab === 'sources') {
            $data['sources'] = $this->sources();
            $data['preview'] = $this->previewOf($request);
            $data['tableForm'] = $this->tableForm($request);
        } elseif ($ready && $tab === 'search') {
            $data['search'] = $this->searchOf($request);
        } elseif ($ready && $tab === 'table') {
            $data['whole'] = $this->wholeOf($request);
        } elseif ($ready && in_array($tab, ['archives', 'trash'], true)) {
            $query = DataArchive::query()->orderByDesc('id');
            $tab === 'trash' ? $query->whereNotNull('deleted_at') : $query->whereNull('deleted_at');
            $data['archives'] = $query->limit(500)->get();
            $data['userName'] = $this->userNames($data['archives']->pluck('created_user_id')->all());
            $restoreId = intval($request->get('restore'));
            $data['restore'] = null;
            if ($restoreId > 0 && $tab === 'archives') {
                $archive = DataArchive::find($restoreId);
                if (isset($archive)) {
                    try {
                        $data['restore'] = ['archive' => $archive, 'preview' => DataArchiver::restorePreview($archive)];
                    } catch (ArchiveException $e) {
                        $data['restore'] = ['archive' => $archive, 'error' => $e->text()];
                    } catch (\Throwable $e) {
                        \Log::warning('[Exment] data archive: the restore preview: ' . $e->getMessage());
                        $data['restore'] = ['archive' => $archive, 'error' => exmtrans('data_archive.errors.missing')];
                    }
                }
            }
        } elseif ($ready && $tab === 'events') {
            $events = DataArchiveEvent::query()->orderByDesc('id');
            $action = $request->get('action');
            if (is_string($action) && preg_match('/^[a-z_]{1,16}$/', $action) === 1) {
                $events->where('action', $action);
            }
            $source = $request->get('source');
            if (is_string($source) && isset(Sources::all()[$source])) {
                $events->where('source', $source);
            }
            $data['events'] = $events->limit(static::PAGE_ROWS)->get();
            $data['userName'] = $this->userNames($data['events']->pluck('user_id')->all());
            $data['filter'] = ['action' => is_string($action) ? $action : null, 'source' => is_string($source) ? $source : null];
            $data['sourceKeys'] = array_keys(Sources::all());
        }
        $content->row(view('exment::data_archive.index', $data));
        return $content;
    }

    /** The name of a source on the page: of its table (part 2), or of its kind. */
    public static function labelOf(?string $key): string
    {
        if (is_nullorempty($key)) {
            return '-';
        }
        if (TableRows::is($key)) {
            $table = TableRows::tableOf(strval($key));
            return isset($table) ? strval($table->table_view_name) : substr(strval($key), strlen(TableRows::PREFIX));
        }
        if (TableArchiver::is($key)) {
            $name = TableArchiver::nameOf(strval($key));
            $table = \Exceedone\Exment\Model\CustomTable::getEloquent($name);
            return strval(exmtrans('data_archive.whole_label', ['table' => isset($table) ? strval($table->table_view_name) : $name]));
        }
        return strval(exmtrans('data_archive.sources.' . $key));
    }

    /**
     * The form of the policy of a table (part 2): the tables, and for the one chosen its dates,
     * its views, its policy and the tables that select its rows.
     *
     * @return array<string, mixed>
     */
    protected function tableForm(Request $request): array
    {
        $tables = [];
        foreach (TableRows::tables() as $table) {
            $tables[$table->table_name] = strval($table->table_view_name);
        }
        $chosen = $request->get('table');
        $table = is_string($chosen) && isset($tables[$chosen]) ? TableRows::tableOf(TableRows::PREFIX . $chosen) : null;
        if (!isset($table)) {
            return ['tables' => $tables, 'table' => null];
        }
        $set = false;
        foreach (TableRows::withPolicy() as $with) {
            $set = $set || $with->table_name === $table->table_name;
        }
        return [
            'tables' => $tables, 'table' => $table->table_name, 'dates' => TableRows::dates($table),
            'views' => TableRows::views($table), 'policy' => TableRows::policy($table), 'set' => $set,
            'referenced' => TableRows::referencedBy($table),
        ];
    }

    /**
     * The search of an archive of a table (part 2).
     *
     * @return array<string, mixed>|null
     */
    protected function searchOf(Request $request): ?array
    {
        $archive = DataArchive::find(intval($request->get('archive')));
        if (!isset($archive) || !TableRows::is($archive->source)) {
            return null;
        }
        $q = mb_substr(trim(strval($request->get('q'))), 0, 100);
        $table = TableRows::tableOf($archive->source);
        $columns = [];
        if (isset($table)) {
            foreach ($table->custom_columns_cache as $column) {
                $columns[$column->column_name] = strval($column->column_view_name);
            }
        }
        try {
            $found = DataArchiver::search($archive, $q, static::SEARCH_ROWS);
            return ['archive' => $archive, 'q' => $q, 'rows' => $found['rows'], 'more' => $found['more'], 'columns' => $columns];
        } catch (ArchiveException $e) {
            return ['archive' => $archive, 'q' => $q, 'error' => $e->text(), 'rows' => [], 'more' => false, 'columns' => $columns];
        }
    }

    /**
     * The archive of a whole table (part 3): what it would take, and what depends on it.
     *
     * @return array<string, mixed>|null
     */
    protected function wholeOf(Request $request): ?array
    {
        $table = \Exceedone\Exment\Model\CustomTable::getEloquent(strval($request->get('table')));
        if (!isset($table)) {
            return null;
        }
        return ['table' => $table, 'preview' => TableArchiver::preview($table)];
    }

    /**
     * Archive a whole table, then delete it (system administrators).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function tableArchive(Request $request)
    {
        $this->systemOnly();
        $table = \Exceedone\Exment\Model\CustomTable::getEloquent(strval($request->get('table')));
        if (!isset($table) || !is_numeric($request->get('expected')) || strval($request->get('confirm')) !== strval($table->table_name)) {
            admin_error(exmtrans('data_archive.header'), exmtrans('data_archive.errors.confirm'));
            return redirect()->to(admin_url('data_archive') . '?tab=table&table=' . urlencode(strval($request->get('table'))));
        }
        try {
            $archive = TableArchiver::archive($table, intval($request->get('expected')), $this->userId());
            admin_toastr(exmtrans('data_archive.whole_archived', ['count' => number_format($archive->row_count)]));
            return redirect()->to(admin_url('data_archive') . '?tab=archives');
        } catch (ArchiveException $e) {
            admin_error(exmtrans('data_archive.header'), $e->text());
        } catch (\Throwable $e) {
            \Log::error('[Exment] data archive: a table: ' . $e->getMessage());
            admin_error(exmtrans('data_archive.header'), exmtrans('data_archive.errors.write'));
        }
        return redirect()->to(admin_url('data_archive') . '?tab=table&table=' . urlencode($table->table_name));
    }

    /**
     * The policy of a table: set, or removed (system administrators).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function tablePolicy(Request $request)
    {
        $this->systemOnly();
        $table = TableRows::tableOf(TableRows::PREFIX . strval($request->get('table')));
        if (!isset($table) || boolval($table->system_flg)) {
            abort(400);
        }
        $remove = boolval($request->get('remove'));
        if (!$remove) {
            $validator = \Validator::make($request->all(), [
                'older_days' => 'nullable|integer|min:0|max:36500',
                'trash_days' => 'nullable|integer|min:1|max:36500',
                'view_id' => 'nullable|integer',
                'date_column' => 'required|string|max:100',
            ]);
            if ($validator->fails()) {
                return back()->withInput()->withErrors($validator);
            }
        }
        TableRows::savePolicy($table, $remove ? null : $request->only(['older_days', 'trash_days', 'date_column', 'view_id']));
        \Exceedone\Exment\Model\System::clearCache();
        DataArchiver::event(null, TableRows::keyOf($table), 'policy', null, $remove ? 'removed' : null, $this->userId());
        admin_toastr(trans('admin.save_succeeded'));
        return redirect()->to(admin_url('data_archive') . '?tab=sources' . ($remove ? '' : '&table=' . urlencode($table->table_name)));
    }

    /**
     * The sources: the rows, the oldest, the policy.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function sources(): array
    {
        $out = [];
        foreach (Sources::all() as $key => $source) {
            $table = Sources::table($key);
            $row = ['key' => $key, 'table' => $table, 'rows' => null, 'oldest' => null, 'policy' => DataArchiver::policy($key)];
            if (isset($table)) {
                try {
                    $query = Sources::query($key, DataArchiver::now()->addDay());
                    $row['rows'] = $query->count();
                    $oldest = $query->min(strval($source['date']));
                    $row['oldest'] = isset($oldest) ? Carbon::parse($oldest)->format('Y-m-d') : null;
                } catch (\Throwable $e) {
                    $row['rows'] = null;
                }
            }
            $out[$key] = $row;
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function previewOf(Request $request): ?array
    {
        $source = $request->get('preview');
        if (!is_string($source) || is_null(Sources::get($source))) {
            return null;
        }
        $before = $this->beforeOf($request->get('before'));
        if (!isset($before)) {
            return ['source' => $source, 'error' => exmtrans('data_archive.errors.before')];
        }
        try {
            return DataArchiver::preview($source, $before, $this->userId(), true, DataArchiver::webMaxRows());
        } catch (ArchiveException $e) {
            return ['source' => $source, 'error' => $e->text()];
        }
    }

    /**
     * Archive (system administrators), from a preview.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function run(Request $request)
    {
        $this->systemOnly();
        $source = strval($request->get('source'));
        $before = $this->beforeOf($request->get('before'));
        if (is_null(Sources::get($source)) || !isset($before) || !is_numeric($request->get('expected'))) {
            abort(400);
        }
        try {
            // up to webMaxRows() in one request; more: the command on the server
            $archive = DataArchiver::archive($source, $before, intval($request->get('expected')), $this->userId(), DataArchiver::webMaxRows());
            admin_toastr(exmtrans('data_archive.archived', ['count' => number_format($archive->deleted_count)]));
            // many rows deleted: the space stays in the table until it is compacted (ISS02989)
            if (intval($archive->deleted_count) >= \Exceedone\Exment\Services\DbMaintenance\DbMaintenance::SUGGEST_AFTER_ROWS
                && \Exceedone\Exment\Services\Features::allowed(\Exceedone\Exment\Services\DbMaintenance\DbMaintenance::FEATURE)) {
                admin_info(exmtrans('tuning.db.header'), exmtrans('tuning.db.suggest_after_archive', ['url' => admin_url('tuning') . '#tuning-db']));
            }
            if ($archive->warning) {
                admin_warning(exmtrans('data_archive.header'), strval($archive->message));
            }
            return redirect()->to(admin_url('data_archive') . '?tab=archives');
        } catch (ArchiveException $e) {
            admin_error(exmtrans('data_archive.header'), $e->text());
        } catch (\Throwable $e) {
            \Log::error('[Exment] data archive: ' . $e->getMessage());
            admin_error(exmtrans('data_archive.header'), exmtrans('data_archive.errors.write'));
        }
        return redirect()->to(admin_url('data_archive') . '?tab=sources');
    }

    /**
     * Put the rows of an archive back (system administrators).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function restore(Request $request, string $id)
    {
        $this->systemOnly();
        $archive = DataArchive::findOrFail(intval($id));
        // the rows chosen in the search (part 2), or all
        $only = null;
        if (is_array($request->get('ids'))) {
            $only = array_values(array_filter(array_map('intval', (array)$request->get('ids')), function ($id) {
                return $id > 0;
            }));
            if (count($only) === 0) {
                return redirect()->to(admin_url('data_archive') . '?tab=search&archive=' . $archive->id);
            }
        }
        try {
            $count = DataArchiver::restore($archive, $this->userId(), $only);
            admin_toastr(exmtrans('data_archive.restored', ['count' => number_format($count)]));
            // a whole table: what was made again by default, or could not come back
            if (TableArchiver::is($archive->source) && count(TableArchiver::$notes) > 0) {
                admin_warning(exmtrans('data_archive.header'), implode(' ', array_map('esc_html', TableArchiver::$notes)));
            }
            if (isset($only)) {
                return redirect()->to(admin_url('data_archive') . '?tab=search&archive=' . $archive->id);
            }
        } catch (ArchiveException $e) {
            admin_error(exmtrans('data_archive.header'), $e->text());
        } catch (\Throwable $e) {
            \Log::error('[Exment] data archive: the restore: ' . $e->getMessage());
            admin_error(exmtrans('data_archive.header'), exmtrans('data_archive.errors.missing'));
        }
        return redirect()->to(admin_url('data_archive') . '?tab=archives');
    }

    /**
     * Trash, back from the trash, hold, release (system administrators).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function action(Request $request, string $id)
    {
        $this->systemOnly();
        $archive = DataArchive::findOrFail(intval($id));
        $action = strval($request->get('do'));
        $userId = $this->userId();
        $tab = 'archives';
        try {
            switch ($action) {
                case 'trash':
                    DataArchiver::trash($archive, $userId);
                    break;
                case 'untrash':
                    DataArchiver::untrash($archive, $userId);
                    $tab = 'trash';
                    break;
                case 'hold':
                case 'unhold':
                    DataArchiver::hold($archive, $action === 'hold', $userId);
                    $tab = $archive->inTrash() ? 'trash' : 'archives';
                    break;
                default:
                    abort(400);
            }
            admin_toastr(trans('admin.save_succeeded'));
        } catch (ArchiveException $e) {
            admin_error(exmtrans('data_archive.header'), $e->text());
        }
        return redirect()->to(admin_url('data_archive') . '?tab=' . $tab);
    }

    /**
     * The policies and where the files go (system administrators).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function policies(Request $request)
    {
        $this->systemOnly();
        $validator = \Validator::make($request->all(), [
            'policies' => 'array',
            'policies.*.older_days' => 'nullable|integer|min:0|max:36500',
            'policies.*.trash_days' => 'nullable|integer|min:1|max:36500',
            'driver' => 'nullable|in:' . implode(',', ArchiveStore::DRIVERS),
        ]);
        if ($validator->fails()) {
            return back()->withInput()->withErrors($validator);
        }
        DataArchiver::savePolicies((array)$request->get('policies', []));
        if ($request->filled('driver')) {
            \Exceedone\Exment\Model\System::data_archive_driver(strval($request->get('driver')));
        }
        \Exceedone\Exment\Model\System::clearCache();
        DataArchiver::event(null, null, 'policy', null, null, $this->userId());
        admin_toastr(trans('admin.save_succeeded'));
        return redirect()->to(admin_url('data_archive') . '?tab=sources');
    }

    protected function userId(): ?int
    {
        $id = \Exment::getUserId();
        return is_numeric($id) ? intval($id) : null;
    }

    protected function beforeOf(mixed $value): ?Carbon
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        try {
            $before = Carbon::createFromFormat('Y-m-d', $value);
            return $before instanceof Carbon ? $before->startOfDay() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The system administrators only: also on a site where the roles are not used
     * (hasPermission(SYSTEM) is true for everyone there).
     */
    protected function isSystem(): bool
    {
        $user = \Exment::user();
        return isset($user) && boolval($user->isAdministrator());
    }

    protected function systemOnly(): void
    {
        if (!$this->isSystem()) {
            abort(403);
        }
    }

    /**
     * @param array<int, mixed> $ids
     */
    protected function userNames(array $ids): \Closure
    {
        $ids = array_values(array_unique(array_filter($ids)));
        $users = getModelName(SystemTableName::USER)::withTrashed()->whereIn('id', $ids)->get()->keyBy('id');
        return function ($id) use ($users): string {
            if (is_nullorempty($id)) {
                return exmtrans('data_archive.schedule');
            }
            $user = $users->get($id);
            return isset($user) ? strval(array_get($user->value ?? [], 'user_name')) : '#' . strval($id);
        };
    }
}
