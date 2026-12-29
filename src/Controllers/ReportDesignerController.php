<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Services\ListOrder;
use Exceedone\Exment\Services\Report\DataSource;
use Exceedone\Exment\Services\Report\Formula;
use Exceedone\Exment\Services\Report\Layout;
use Exceedone\Exment\Services\Report\Printer;
use Exceedone\Exment\Services\Report\Reports;
use Exceedone\Exment\Services\Report\ReportTasks;
use Exceedone\Exment\Services\Report\ReportData;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ReportDesignerController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(trans('exment::report.title'), trans('exment::report.title'), trans('exment::report.description'), 'fa-file-pdf-o');
    }

    private function source(): DataSource
    {
        abort_unless(\Exment::user() && Reports::allows('view') && Reports::allows('source'), 403);
        return new DataSource();
    }

    /** @return array<int,array<int,string>> */
    private function views(DataSource $source): array
    {
        $result = [];
        foreach (CustomView::query()->whereIntegerInRaw('custom_table_id', array_keys($source->schema))
            ->whereIn('view_kind_type', [ViewKindType::DEFAULT, ViewKindType::ALLDATA])->get() as $view) {
            $result[$view->custom_table_id][$view->id] = $view->view_view_name;
        }
        return $result;
    }

    public function index(Request $request, Content $content): Content
    {
        $source = $this->source();
        $ids = (string)$request->string('ids');
        if ($request->has('selection')) {
            $selection = (string)$request->string('selection');
            abort_unless(\Illuminate\Support\Str::isUuid($selection), 422);
            $selected = $request->session()->get('report_selection.'.$selection);
            abort_unless($selected && (int)$selected[0] === $request->integer('table'), 410);
            $ids = $selected[1];
        }
        return $this->AdminContent($content)->body(view('exment::report.designer', ['config' => [
            'permissions' => array_values(array_filter(Reports::OPERATIONS, [Reports::class, 'allows'])),
            'url' => admin_url(Reports::FEATURE), 'schema' => $source->schema, 'reports' => Reports::listing($source),
            'views' => $this->views($source), 'view' => $request->integer('view'), 'table' => $request->integer('table'), 'ids' => $ids,
            'types' => Layout::TYPES, 'bands' => Layout::BANDS, 'codes' => Layout::CODES,
            'functions' => Formula::FUNCTIONS, 'messages' => trans('exment::report'),
        ]]));
    }

    public function handle(Request $request): Response
    {
        $source = $this->source();
        abort_if(strlen($request->getContent()) > 1200000, 413);
        $data = $request->validate([
            'action' => 'required|in:save,delete,open,publish,unpublish,preview,print,zip,history,check,schedule,tasks,cancel,retry,fetch,copy,export,stopBatch',
            'table' => 'required|integer|min:1', 'id' => 'nullable|integer|min:1', 'revision' => 'nullable|integer|min:1',
            'name' => 'required_if:action,save|string|max:100',
            'definition' => 'required_if:action,preview,save,check|array',
            'view' => 'nullable|integer|min:1', 'ids' => 'array|max:2000', 'ids.*' => 'integer|min:1|distinct',
            'parameters' => 'array|max:16', 'parameters.*' => 'required|string|max:255',
            'bindings' => 'array|max:1500',
            'bindings.*' => 'array:table,key,title,target',
            'bindings.*.table' => 'required|integer|min:1',
            'bindings.*.key' => 'required|string|max:128',
            'bindings.*.title' => 'required|string|max:512',
            'bindings.*.target' => 'integer|min:1',
            'split' => 'boolean',
            'password' => 'nullable|string|max:64',
            'page' => 'integer|min:1|max:100000',
            'part_size' => 'nullable|integer|min:1|max:100',
            'task' => 'required_if:action,cancel,retry,stopBatch,fetch|integer|min:1',
            'frequency' => 'required_if:action,schedule|string|in:once,daily,weekly,monthly,monthEnd',
            'due' => 'nullable|date_format:Y-m-d\TH:i|after_or_equal:yesterday|before:+5 years',
            'mail' => 'boolean',
        ]);
        $action = $data['action'];
        $table = (int)$data['table'];
        abort_unless(isset($source->schema[$table]), 403);
        $edit = $source->schema[$table]['edit'];
        $permission = match ($action) {
            'save' => empty($data['id']) ? 'create' : 'edit',
            'open' => 'edit',
            'unpublish' => 'publish',
            'tasks', 'cancel', 'retry', 'stopBatch', 'fetch' => 'schedule',
            'zip' => 'batch',
            'preview', 'check' => empty($data['id']) ? 'create' : 'edit',
            default => $action,
        };
        abort_unless(Reports::allows($permission), 403);
        if ($action === 'copy' || $action === 'export') {
            abort_unless($edit && ($action !== 'copy' || Reports::allows('create')), 403);
            return response()->json(['allowed' => true]);
        }
        try {
            if ($action === 'fetch') {
                return response(ReportTasks::download((int)$data['task']), 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store']);
            }
            if (in_array($action, ['tasks', 'cancel', 'retry', 'stopBatch'], true)) {
                if ($action !== 'tasks') {
                    ReportTasks::update((int)$data['task'], $action);
                }
                return response()->json(['tasks' => ReportTasks::listing((int)($data['id'] ?? 0), (int)($data['page'] ?? 1))]);
            }
            if (in_array($action, ['save', 'delete', 'publish', 'unpublish'], true)) {
                if ($action === 'publish') {
                    abort_unless($edit, 403);
                    [$current] = $this->stored($source, $data, true);
                    (new ReportData($source))->load($current, [], [(int)$data['id']], true);
                }
                if ($action === 'save' && !empty($data['definition']['event'])) {
                    abort_unless(Reports::allows('schedule'), 403);
                }
                $id = Reports::change($source, $data);
                return response()->json(['id' => $id, 'reports' => Reports::listing($source)]);
            }
            if (in_array($action, ['preview', 'check'], true)) {
                abort_unless($edit, 403);
                $layout = new Layout($data['definition'], $source);
                abort_unless($layout->definition['table'] === $table, 422);
                $revision = 0;
            } else {
                try {
                    [$layout,$revision] = $this->stored($source, $data, $edit && $action === 'open');
                } catch (\InvalidArgumentException $error) {
                    // Only the author can repair their own invalid template. Never bypass output validation.
                    if (!$edit || $action !== 'open') {
                        throw $error;
                    }
                    $report = DB::table('report_designs')->where('id', $data['id'])->where('custom_table_id', $table)->firstOrFail();
                    $version = Reports::revision($report, (int)($data['revision'] ?? $report->revision));
                    if (!$version->bindings || (int)$version->user_id !== (int)\Exment::user()->getUserId()) {
                        throw $error;
                    }
                    return response()->json(['repair' => [
                        'design' => json_decode($version->definition, true, 32, JSON_THROW_ON_ERROR),
                        'bindings' => json_decode($version->bindings, true, 8, JSON_THROW_ON_ERROR),
                    ]]);
                }
            }
            if ($action === 'open' || $action === 'history') {
                abort_unless($edit && Reports::allows('edit'), 403);
                return response()->json([
                    'definition' => $layout->definition,
                    'versions' => DB::table('report_revisions')->where('report_id', $data['id'])->orderByDesc('revision')->get(['revision', 'name', 'created_at', 'user_id']),
                    'outputs' => Reports::allows('history') ? DB::table('report_outputs')->where('report_id', $data['id'])->latest('id')->limit(100)->get() : [],
                ]);
            }
            if ($action === 'check') {
                (new ReportData($source))->load($layout, [], [], true);
                return response()->json(['valid' => true]);
            }
            $parameters = $data['parameters'] ?? [];
            $layout = $layout->bind($parameters, $source);
            $ids = array_values(array_map('intval', $data['ids'] ?? []));
            if (!$ids && !empty($data['view'])) {
                $view = CustomView::query()->where('custom_table_id', $table)
                    ->whereIn('view_kind_type', [ViewKindType::DEFAULT, ViewKindType::ALLDATA])->where('id', $data['view'])->firstOrFail();
                $base = $source->table($table);
                $query = $view->getQuery($base->getValueQuery());
                ListOrder::applyDefault($query, $base, $view);
                $ids = array_values(array_unique(array_map('intval', $query->limit(DataSource::LIMIT + 1)
                    ->pluck(getDBTableName($base).'.id')->all())));
                abort_if(!$ids || count($ids) > DataSource::LIMIT, 422);
            }
            Reports::authorizeOutput(count($ids) !== 1 || $action === 'zip', $action === 'schedule');
            if ($action === 'schedule') {
                if ($ids) {
                    $base = $source->table($table);
                    $column = getDBTableName($base).'.id';
                    $visible = $base->getValueQuery()->whereIntegerInRaw($column, $ids)->reorder()->distinct()->count($column);
                    abort_unless($visible === count($ids), 422);
                }
                if (!empty($data['part_size'])) {
                    abort_if(!empty($data['mail']) || !empty($data['password']) || $data['frequency'] !== 'once', 422);
                    ReportTasks::split($layout, $source, (int)$data['id'], $revision, $ids, $parameters, (int)$data['part_size']);
                    return response()->json(['tasks' => ReportTasks::listing((int)$data['id'])]);
                }
                $due = isset($data['due']) ? \Carbon\CarbonImmutable::parse($data['due']) : \Carbon\CarbonImmutable::now();
                ReportTasks::create((int)$data['id'], $revision, $ids, $data['frequency'], $due, (bool)($data['mail'] ?? false), $parameters);
                return response()->json(['tasks' => ReportTasks::listing((int)($data['id'] ?? 0))]);
            }
            $rows = (new ReportData($source))->load($layout, $ids, [(int)($data['id'] ?? 0)]);
            $printer = new Printer($layout);
            $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
            if ($action === 'zip') {
                $split = !empty($data['split']);
                $fields = $layout->definition['groups'] ?? [];
                abort_if($split && !$fields, 422);
                $groups = [];
                foreach ($layout->filter($rows) as $row) {
                    $key = $split ? json_encode(array_map(static fn ($field) => $row[$field], $fields), JSON_THROW_ON_ERROR) : $row['_root'];
                    $groups[$key][] = $row;
                }
                if ($split) {
                    $groups = array_values($groups);
                }
                abort_if(!$groups || count($groups) > 50, 422);
                $path = tempnam(sys_get_temp_dir(), 'exm-report-');
                abort_unless($path, 500);
                try {
                    $zip = new \ZipArchive();
                    abort_unless($zip->open($path, \ZipArchive::OVERWRITE) === true, 500);
                    $pages = 0;
                    $size = 0;
                    foreach ($groups as $key => $group) {
                        $file = $printer->render($group, $data['password'] ?? '');
                        $size += $file->size();
                        $pages += $file->pages;
                        abort_if($size > 33554432 || $pages > 200, 422);
                        abort_unless($zip->addFromString($key.'-'.$file->fileName, $file->content), 500);
                    }
                    abort_unless($zip->close(), 500);
                    $bytes = file_get_contents($path);
                    abort_unless(is_string($bytes), 500);
                    $headers += ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="reports.zip"'];
                } finally {
                    @unlink($path);
                }
            } else {
                $file = $printer->render($rows, $data['password'] ?? '');
                $bytes = $file->content;
                $pages = $file->pages;
                $headers += ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=report.pdf; filename*=UTF-8''".rawurlencode($file->fileName)];
            }
            if ($revision > 0) {
                DB::table('report_outputs')->insert([
                    'report_id' => $data['id'], 'revision' => $revision, 'user_id' => \Exment::user()->getUserId(),
                    'pages' => $pages, 'sha256' => hash('sha256', $bytes), 'created_at' => now(),
                ]);
            }
            return response($bytes, 200, $headers);
        } catch (\InvalidArgumentException|\Brick\Math\Exception\MathException|\DateError $error) {
            $position = $error->getMessage();
            return response()->json(['message' => trans('exment::report.invalid'), 'position' => ctype_digit($position) ? $position : null], 422);
        }
    }

    /**
     * @param array<string,mixed> $data
     * @return array{Layout,int}
     */
    private function stored(DataSource $source, array $data, bool $draft): array
    {
        $report = DB::table('report_designs')->where('id', $data['id'] ?? 0)->where('custom_table_id', $data['table'])->first();
        abort_unless($report && ($draft || $report->published), 404);
        $revision = (int)($draft ? ($data['revision'] ?? $report->revision) : $report->published);
        $stored = Reports::revision($report, $revision);
        $definition = json_decode($stored->definition, true, 32, JSON_THROW_ON_ERROR);
        abort_unless(($definition['table'] ?? null) === (int)$data['table'], 422);
        return [new Layout($definition, $source), $revision];
    }
}
