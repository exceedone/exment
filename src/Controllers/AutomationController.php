<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\AutomationFlow;
use Exceedone\Exment\Model\AutomationRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Automation\Automations;
use Exceedone\Exment\Services\Automation\Destinations;
use Exceedone\Exment\Services\Automation\FlowDefinition;
use Exceedone\Exment\Services\Automation\FlowText;
use Exceedone\Exment\Services\Automation\RunContext;
use Exceedone\Exment\Services\UserTimezone;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The automations (ISS00165, PR 3): the list, a flow made or changed (its definition as JSON, read
 * back as sentences and checked before it is kept), "Use" / "Do not use", a test run (nothing is
 * changed or sent: the run says what it would do) and the record of the runs. Only system
 * administrators (Auth\Permission, "automations"), only when the feature is used (Features,
 * "automations", off at first). A new flow is kept "not used": it runs only once it is turned on.
 */
class AutomationController extends AdminControllerBase
{
    /** The runs shown on the page of a flow. */
    public const RUNS_SHOWN = 50;

    public function __construct()
    {
        $this->setPageInfo(exmtrans('automation.screen.header'), exmtrans('automation.screen.header'), exmtrans('automation.screen.description'), 'fa-magic');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        static::onlyAdministrators();
        $this->AdminContent($content);

        $flows = AutomationFlow::query()->orderBy('id')->get();
        $last = AutomationRun::query()
            ->whereIn('id', AutomationRun::query()->selectRaw('max(id)')->groupBy('flow_id'))
            ->get()->keyBy('flow_id');

        $rows = $flows->map(function (AutomationFlow $flow) use ($last) {
            $run = $last->get($flow->id);
            $lines = FlowText::describe($flow->flow());
            return [
                'id' => $flow->id,
                'name' => $flow->name,
                'enabled' => $flow->enabled,
                'trigger' => $lines[0] ?? '',
                'last_status' => isset($run) ? $run->status : null,
                'last_at' => isset($run) ? static::local($run->created_at) : null,
                'last_dry_run' => isset($run) && $run->dry_run,
            ];
        })->all();

        $content->row(view('exment::automation.index', ['rows' => $rows, 'destinations' => Destinations::listed(), 'maxDestinations' => Destinations::MAX]));
        return $content;
    }

    /**
     * @return Content
     */
    public function create(Request $request, Content $content)
    {
        static::onlyAdministrators();
        return $this->form($content, null);
    }

    /**
     * @param string|int $id
     * @return Content
     */
    public function edit(Request $request, Content $content, $id)
    {
        static::onlyAdministrators();
        return $this->form($content, static::flowOf($id));
    }

    /**
     * @return Content
     */
    protected function form(Content $content, ?AutomationFlow $flow)
    {
        $this->AdminContent($content);
        $definition = old('definition');
        if (!is_string($definition)) {
            $definition = isset($flow) ? static::pretty($flow->flow()) : static::pretty(static::example());
        }
        $decoded = json_decode($definition, true);

        $content->row(view('exment::automation.form', [
            'flow' => $flow,
            'name' => is_string($oldName = old('name')) ? $oldName : (isset($flow) ? $flow->name : ''),
            'definition' => $definition,
            'lines' => is_array($decoded) ? FlowText::describe($decoded) : [],
            'tables' => CustomTable::allRecords()->mapWithKeys(fn ($table) => [strval($table->table_name) => strval($table->table_view_name)])->all(),
            'builder' => static::builderData(),
            'triggers' => FlowDefinition::TRIGGERS,
            'actions' => FlowDefinition::ACTIONS,
        ]));
        return $content;
    }

    /**
     * Keep a flow (a new one, or the one of "id"): only a valid one. A new flow is not used yet.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function store(Request $request)
    {
        static::onlyAdministrators();
        $flow = $request->filled('id') ? static::flowOf($request->get('id')) : new AutomationFlow(['enabled' => false]);

        $definition = json_decode(strval($request->get('definition')), true);
        if (!is_array($definition)) {
            return static::back([exmtrans('automation.screen.json_error')]);
        }
        // the name of the form is the name of the flow
        $definition['name'] = trim(strval($request->get('name')));
        $errors = $flow->setFlow($definition);
        if (count($errors) > 0) {
            return static::back(FlowText::errors($errors));
        }
        // the tables, columns and statuses it names are on the site
        $problems = \Exceedone\Exment\Services\Automation\FlowReferences::problems($definition);
        if (count($problems) > 0) {
            return static::back($problems);
        }

        $userId = \Exment::user()?->id;
        if (!$flow->exists) {
            $flow->created_user_id = $userId;
        }
        $flow->updated_user_id = $userId;
        $flow->save();

        admin_toastr(exmtrans('automation.screen.saved'));
        return redirect()->to(admin_urls('automations', $flow->id, 'edit'));
    }

    /**
     * "Use" / "Do not use".
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function toggle(Request $request, string|int $id)
    {
        static::onlyAdministrators();
        $flow = static::flowOf($id);
        $flow->enabled = boolval($request->get('enabled'));
        $flow->updated_user_id = \Exment::user()?->id;
        $flow->save();

        admin_toastr(exmtrans($flow->enabled ? 'automation.screen.turned_on' : 'automation.screen.turned_off'));
        return redirect()->to(admin_url('automations'));
    }

    /**
     * Remove a flow, with its record of runs.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function delete(Request $request, string|int $id)
    {
        static::onlyAdministrators();
        $flow = static::flowOf($id);
        AutomationRun::query()->where('flow_id', $flow->id)->delete();
        $flow->delete();

        admin_toastr(exmtrans('automation.screen.deleted'));
        return redirect()->to(admin_url('automations'));
    }

    /**
     * A test run: nothing is changed or sent, the result says what each action would do. A flow
     * with a table as its trigger is tried on one of its records (the id given).
     *
     * @return Content|\Illuminate\Http\RedirectResponse
     */
    public function test(Request $request, Content $content, string|int $id)
    {
        static::onlyAdministrators();
        $flow = static::flowOf($id);
        $trigger = (array) ($flow->flow()['trigger'] ?? []);

        $record = null;
        $tableName = strval($trigger['table'] ?? '');
        if ($request->filled('record_id')) {
            $table = $tableName !== '' ? CustomTable::getEloquent($tableName) : null;
            $record = isset($table) && is_numeric($request->get('record_id')) ? $table->getValueModel(intval($request->get('record_id'))) : null;
            if (!isset($record)) {
                return static::back([exmtrans('automation.screen.record_not_found')], admin_urls('automations', $flow->id, 'edit'));
            }
        }
        $events = (array) ($trigger['events'] ?? []);
        $result = Automations::run($flow, new RunContext($record, strval($events[0] ?? '')), Destinations::all(), true);

        $this->AdminContent($content);
        $content->row(view('exment::automation.test', [
            'flow' => $flow,
            'record' => $record,
            'status' => $result['status'],
            'reason' => FlowText::reason($result['reason']),
            'actions' => array_map(function ($action) {
                return [
                    'index' => $action['index'] ?? 0,
                    'type' => exmtrans('automation.action.' . strval($action['type'] ?? '')),
                    'status' => strval($action['status'] ?? ''),
                    'error' => FlowText::actionError(strval($action['error'] ?? '')),
                    'planned' => isset($action['planned']) ? static::pretty((array) $action['planned']) : null,
                ];
            }, $result['actions']),
            'left_out' => FlowText::leftOut($result['left_out']),
        ]));
        return $content;
    }

    /**
     * Add or replace a webhook destination (name, https URL to a public address, secret kept
     * encrypted; an empty secret keeps the one before).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function putDestination(Request $request)
    {
        static::onlyAdministrators();
        $secret = $request->get('secret');
        $error = Destinations::put(strval($request->get('name')), strval($request->get('url')), is_string($secret) ? $secret : null);
        if (isset($error)) {
            return static::back([exmtrans('automation.screen.destination_error.' . $error, ['max' => Destinations::MAX])], admin_url('automations'));
        }
        admin_toastr(exmtrans('automation.screen.destination_saved'));
        return redirect()->to(admin_url('automations'));
    }

    /**
     * Remove a webhook destination (the flows naming it fail with "destination unknown").
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function removeDestination(Request $request)
    {
        static::onlyAdministrators();
        Destinations::remove(strval($request->get('name')));
        admin_toastr(exmtrans('automation.screen.destination_removed'));
        return redirect()->to(admin_url('automations'));
    }

    /**
     * The record of the runs of a flow (the latest first): what was done, not with what values.
     *
     * @return Content
     */
    public function runs(Request $request, Content $content, string|int $id)
    {
        static::onlyAdministrators();
        $flow = static::flowOf($id);
        $runs = AutomationRun::query()->where('flow_id', $flow->id)->orderByDesc('id')->take(static::RUNS_SHOWN)->get();

        $this->AdminContent($content);
        $content->row(view('exment::automation.runs', [
            'flow' => $flow,
            'days' => AutomationRun::days(),
            'runs' => $runs->map(function (AutomationRun $run) {
                return [
                    'at' => static::local($run->created_at),
                    'status' => $run->status,
                    'reason' => FlowText::reason(strval($run->reason)),
                    'dry_run' => $run->dry_run,
                    'trigger' => isset($run->trigger_table) ? $run->trigger_table . ' #' . $run->trigger_id : '',
                    'actions' => array_map(function ($action) {
                        return $action['index'] . '. ' . exmtrans('automation.action.' . $action['type']) . ' : ' . exmtrans('automation.screen.action_status.' . $action['status'])
                            . ($action['error'] !== '' ? ' (' . FlowText::actionError($action['error']) . ')' : '');
                    }, $run->actionResults()),
                    'duration_ms' => $run->duration_ms,
                ];
            })->all(),
        ]));
        return $content;
    }

    /**
     * A flow to start from: a record saved, its value updated.
     *
     * @return array<string, mixed>
     */
    public static function example(): array
    {
        return [
            'name' => '',
            'trigger' => ['type' => 'record_saved', 'table' => 'TABLE_NAME', 'events' => ['created']],
            'actions' => [
                ['type' => 'update_value', 'target' => 'trigger', 'values' => ['COLUMN_NAME' => '${value:COLUMN_NAME}']],
            ],
        ];
    }

    /** The most people and organizations listed in the builder (more are named in the JSON). */
    public const BUILDER_PEOPLE = 300;

    /**
     * What the builder of the form chooses from (the flow is still kept as JSON): the tables and
     * their columns, the mail templates, the webhook destinations, the workflow statuses, people
     * and organizations.
     *
     * @return array<string, mixed>
     */
    protected static function builderData(): array
    {
        $tables = CustomTable::allRecords()->map(function ($table) {
            return [
                'name' => strval($table->table_name),
                'label' => strval($table->table_view_name),
                'columns' => $table->custom_columns_cache->map(fn ($column) => [
                    'name' => strval($column->column_name),
                    'label' => strval($column->column_view_name),
                    'type' => strval($column->column_type),
                ])->values()->all(),
            ];
        })->values()->all();
        $label = fn ($model) => ['id' => intval($model->id), 'label' => strval($model->getLabel())];

        return [
            'tables' => $tables,
            'templates' => getModelName(\Exceedone\Exment\Enums\SystemTableName::MAIL_TEMPLATE)::query()->get()
                ->map(fn ($template) => ['key' => strval($template->getValue('mail_key_name')), 'label' => strval($template->getLabel())])
                ->filter(fn ($template) => $template['key'] !== '')->values()->all(),
            'destinations' => array_keys(Destinations::listed()),
            'statuses' => static::builderStatuses(),
            'users' => getModelName(\Exceedone\Exment\Enums\SystemTableName::USER)::query()->take(static::BUILDER_PEOPLE)->get()->map($label)->values()->all(),
            'organizations' => getModelName(\Exceedone\Exment\Enums\SystemTableName::ORGANIZATION)::query()->take(static::BUILDER_PEOPLE)->get()->map($label)->values()->all(),
            'triggers' => FlowDefinition::TRIGGERS,
            'actions' => FlowDefinition::ACTIONS,
            'events' => FlowDefinition::EVENTS,
        ];
    }

    /**
     * The statuses of the workflows, with the name of their workflow.
     *
     * @return array<int, array{id: int, label: string}>
     */
    protected static function builderStatuses(): array
    {
        $workflows = \Exceedone\Exment\Model\Workflow::query()->get()->keyBy('id');
        return \Exceedone\Exment\Model\WorkflowStatus::query()->orderBy('workflow_id')->orderBy('order')->get()
            ->map(fn ($status) => [
                'id' => intval($status->id),
                'label' => strval($workflows->get($status->workflow_id)->workflow_view_name ?? '') . ' : ' . strval($status->status_name),
            ])->values()->all();
    }

    protected static function flowOf(mixed $id): AutomationFlow
    {
        $flow = is_numeric($id) ? AutomationFlow::query()->find(intval($id)) : null;
        if (!isset($flow)) {
            abort(404);
        }
        return $flow;
    }

    /**
     * Back to the form, the input kept, with what is wrong.
     *
     * @param array<int, string> $errors
     */
    protected static function back(array $errors, ?string $to = null): \Illuminate\Http\RedirectResponse
    {
        $response = isset($to) ? redirect()->to($to) : redirect()->back();
        return $response->withInput()->with('automation_errors', $errors);
    }

    /** @param array<mixed> $value */
    protected static function pretty(array $value): string
    {
        return strval(json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    protected static function local(mixed $value): ?string
    {
        if (!isset($value)) {
            return null;
        }
        return UserTimezone::display($value, 'Y-m-d H:i:s');
    }

    protected static function onlyAdministrators(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator()) {
            abort(403);
        }
    }
}
