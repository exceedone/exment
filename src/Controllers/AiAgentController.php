<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\AiAgent\AiAgentPlans;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\UserTimezone;
use ExmentAdminCore\Admin\Auth\Permission as Checker;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The AI workers (BYO AI, ISS03067): the system administrators make them and say who may act for
 * each, how it works, its instruction, what it may read and write. Its user is made with it (a
 * user of the type "AI agent": it cannot sign in and has no key). The pages answer "not found"
 * while the feature is off (Features: the endpoint ai_agents).
 */
class AiAgentController extends AdminControllerBase
{
    use HasResourceActions;

    public function __construct()
    {
        $this->setPageInfo(exmtrans('ai_agent.header'), exmtrans('ai_agent.header'), exmtrans('ai_agent.description'), 'fa-android');
    }

    /**
     * @param string $method
     * @param array<string, mixed> $parameters
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function callAction($method, $parameters)
    {
        $user = \Exment::user();
        // the system administrators and "BYO AI: manage the AI workers"
        if (!isset($user) || !\Exceedone\Exment\Services\AiAgent\AiAgentRoles::canManage($user)) {
            Checker::error();
            return response('');
        }
        $this->localizePageInfo();
        return $this->{$method}(...array_values($parameters));
    }

    /**
     * The list, under the stop of all of BYO AI (a red band while it is stopped).
     *
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        return $this->AdminContent($content)->row(static::stopBox())->row($this->grid());
    }

    /**
     * The settings of an AI worker, under a red band when it (or the site) is stopped.
     *
     * @param mixed $id
     * @return Content
     */
    public function edit(Request $request, Content $content, $id)
    {
        $content = $this->AdminContent($content);
        $agent = AiAgent::query()->find(intval($id));
        $stopped = AiGuard::describe(AiGuard::siteStopped()) ?? ($agent instanceof AiAgent ? AiGuard::describe($agent->stopInfo()) : null);
        if (isset($stopped)) {
            $content->row('<div class="alert alert-danger">' . esc_html($stopped) . '</div>');
        }
        // the button to stop or resume this AI worker
        if ($agent instanceof AiAgent) {
            $content->row('<div class="ai-agent-stop" style="margin-bottom:10px">' . static::stopButton($agent, false) . '</div>');
        }
        return $content->row($this->form($id)->edit($id));
    }

    /**
     * The stop of all of BYO AI, or the band and the button to resume it (its own buttons by default,
     * or those of the page of the usage: AiUsageController).
     */
    public static function stopBox(?string $stopUrl = null, ?string $resumeUrl = null): string
    {
        return view('exment::ai_agent.stop', [
            'stopped' => AiGuard::describe(AiGuard::siteStopped()),
            'stop_url' => $stopUrl ?? admin_urls('ai_agents', 'stop_all'),
            'resume_url' => $resumeUrl ?? admin_urls('ai_agents', 'resume_all'),
            'max' => AiGuard::REASON_LENGTH,
            'texts' => array_map(fn ($key) => AiGuard::siteText($key), array_combine($keys = ['stop_all', 'stop_all_help', 'stop_all_confirm', 'site_stopped', 'resume_all', 'resume_all_confirm'], $keys)),
            // what is stopped, told in the red band too while only MCP is (BYO AI has its own page)
            'data_only' => !AiAgents::enabled(),
        ])->render();
    }

    /**
     * Stop all of BYO AI: no new work, the works waiting given back to a person, MCP answers that
     * the AI is stopped (the request is in the operation log).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function stopAll(Request $request)
    {
        $count = AiGuard::stopAll($this->me(), strval($request->get('reason')));
        admin_toastr(strval(exmtrans('ai_guard.stop.stopped_all', ['count' => $count])));
        return redirect(admin_url('ai_agents'));
    }

    /**
     * @return \Illuminate\Http\RedirectResponse
     */
    public function resumeAll(Request $request)
    {
        AiGuard::resumeAll($this->me());
        admin_toastr(strval(exmtrans('ai_guard.stop.resumed_all')));
        return redirect(admin_url('ai_agents'));
    }

    /**
     * Who presses the button (the pages are of the signed-in system administrators).
     */
    protected function me(): \Exceedone\Exment\Model\LoginUser
    {
        $user = \Exment::user();
        if (!$user instanceof \Exceedone\Exment\Model\LoginUser) {
            abort(403);
        }
        return $user;
    }

    /**
     * Stop one AI worker.
     *
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function stop(Request $request, $id)
    {
        /** @var AiAgent $agent */
        $agent = AiAgent::query()->findOrFail(intval($id));
        $count = AiGuard::stop($agent, $this->me(), strval($request->get('reason')));
        admin_toastr(strval(exmtrans('ai_guard.stop.stopped_agent', ['name' => $agent->name, 'count' => $count])));
        return redirect(admin_url('ai_agents'));
    }

    /**
     * @param mixed $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function resume(Request $request, $id)
    {
        /** @var AiAgent $agent */
        $agent = AiAgent::query()->findOrFail(intval($id));
        AiGuard::resume($agent, $this->me());
        admin_toastr(strval(exmtrans('ai_guard.stop.resumed_agent', ['name' => $agent->name])));
        return redirect(admin_url('ai_agents'));
    }

    /**
     * @return Grid
     */
    protected function grid()
    {
        $grid = new Grid(new AiAgent());
        $grid->column('name', exmtrans('ai_agent.name'))->sortable();
        $grid->column('mode', exmtrans('ai_agent.mode'))->display(function ($mode) {
            return exmtrans('ai_agent.mode_options.' . (in_array($mode, AiAgentRun::MODES, true) ? $mode : AiAgentRun::MODE_MCP));
        });
        $grid->column('active', exmtrans('ai_agent.active'))->display(function ($active) {
            return boolval($active) ? exmtrans('common.yes') : exmtrans('common.no');
        });
        // the stop of one AI worker (AiGuard): the button, or who stopped it and the button to resume
        $grid->column('id', exmtrans('ai_guard.stop.column'))->display(function ($id) {
            $agent = AiAgent::query()->find(intval($id));
            return $agent instanceof AiAgent ? AiAgentController::stopButton($agent) : '';
        })->escape(false);
        // the time as stored, in the time zone of the user (the model writes its dates as ISO 8601 in UTC)
        $grid->column('updated_at', trans('admin.updated_at'))->sortable()->display(function ($value, $column, AiAgent $agent) {
            return e(strval(UserTimezone::display($agent->getRawOriginal('updated_at') ?? $value, 'Y-m-d H:i:s') ?? ''));
        });
        $grid->model()->orderBy('id');
        $grid->disableExport();
        $grid->actions(function (Grid\Displayers\Actions $actions) {
            $actions->disableView();
        });
        $grid->filter(function ($filter) {
            $filter->disableIdFilter();
            $filter->like('name', exmtrans('ai_agent.name'));
        });
        $grid->tools(function ($tools) {
            $tools->append('<a href="' . e(admin_url('ai_agent_runs')) . '" class="btn btn-sm btn-default"><i class="fa fa-list"></i> ' . e(exmtrans('ai_agent.run.header')) . '</a> ');
            $tools->append('<a href="' . e(admin_url('ai_usage')) . '" class="btn btn-sm btn-default"><i class="fa fa-bar-chart"></i> ' . e(exmtrans('ai_usage.header')) . '</a> ');
            // the settings of the whole site: the system administrators
            $user = \Exment::user();
            if (isset($user) && $user->hasPermission(Permission::SYSTEM)) {
                $tools->append('<a href="' . e(admin_url('ai_masking')) . '" class="btn btn-sm btn-default"><i class="fa fa-eye-slash"></i> ' . e(exmtrans('ai_masking.header')) . '</a> ');
                $tools->append('<a href="' . e(admin_url('ai_guard')) . '" class="btn btn-sm btn-default"><i class="fa fa-shield"></i> ' . e(exmtrans('ai_guard.header')) . '</a>');
            }
        });
        return $grid;
    }

    /**
     * @param mixed $id
     * @return Form
     */
    protected function form($id = null)
    {
        $form = new Form(new AiAgent());
        $form->descriptionHtml(esc_html(exmtrans('ai_agent.help.form')));

        $form->text('name', exmtrans('ai_agent.name'))->required()->rules('max:100')
            ->help(exmtrans('ai_agent.help.name'));
        if (isset($id)) {
            $this->warnWider($form, $id);
            $form->display('agent_user_id', exmtrans('ai_agent.agent_user'))->with(function ($value) {
                return is_numeric($value) ? getUserName(strval($value)) : '';
            });
        }

        // the server only when a key of the AI service is there
        $modes = [AiAgentRun::MODE_MCP => exmtrans('ai_agent.mode_options.mcp')];
        if (AiProviders::serverReady()) {
            $modes[AiAgentRun::MODE_SERVER] = exmtrans('ai_agent.mode_options.server');
        }
        $form->select('mode', exmtrans('ai_agent.mode'))->options($modes)->default(AiAgentRun::MODE_MCP)
            ->disableClear()->required()->rules(['in:' . implode(',', array_keys($modes))])
            ->help(exmtrans('ai_agent.help.mode'));

        $form->textarea('instruction', exmtrans('ai_agent.instruction'))->rows(6)
            ->rules('nullable|max:' . AiAgent::INSTRUCTION_LENGTH)
            ->help(exmtrans('ai_agent.help.instruction', ['max' => AiAgent::INSTRUCTION_LENGTH]));

        $form->exmheader(exmtrans('ai_agent.act_header'))->hr();
        $form->descriptionHtml(esc_html(exmtrans('ai_agent.help.act')));
        foreach (['act_users' => SystemTableName::USER, 'act_organizations' => SystemTableName::ORGANIZATION] as $key => $tableName) {
            $table = CustomTable::getEloquent($tableName);
            $form->multipleSelect($key, exmtrans('ai_agent.' . $key))
                ->options(function ($selected) use ($table) {
                    return $table->getSelectOptions(['selected_value' => $selected]);
                })
                ->ajax($table->getOptionAjaxUrl());
        }
        $form->multipleSelect('act_role_groups', exmtrans('ai_agent.act_role_groups'))
            ->options(RoleGroup::all()->pluck('role_group_view_name', 'id'));

        // who may undo or stop its work on a row (none: who may edit the row)
        $form->exmheader(exmtrans('ai_agent.review_header'))->hr();
        $form->descriptionHtml(esc_html(exmtrans('ai_agent.help.review')));
        foreach (['review_users' => SystemTableName::USER, 'review_organizations' => SystemTableName::ORGANIZATION] as $key => $tableName) {
            $table = CustomTable::getEloquent($tableName);
            $form->multipleSelect($key, exmtrans('ai_agent.' . str_replace('review_', 'act_', $key)))
                ->options(function ($selected) use ($table) {
                    return $table->getSelectOptions(['selected_value' => $selected]);
                })
                ->ajax($table->getOptionAjaxUrl());
        }
        $form->multipleSelect('review_role_groups', exmtrans('ai_agent.act_role_groups'))
            ->options(RoleGroup::all()->pluck('role_group_view_name', 'id'));

        $form->exmheader(exmtrans('ai_agent.data_header'))->hr();
        $agent = isset($id) ? AiAgent::query()->find(intval($id)) : null;
        $form->multipleSelect('read_tables', exmtrans('ai_agent.read_tables'))
            ->options(static::tableOptions() + static::keptOptions($agent?->read_tables))
            ->help(exmtrans('ai_agent.help.read_tables'));
        $form->multipleSelect('write_columns', exmtrans('ai_agent.write_columns'))
            ->options(static::columnOptions() + static::keptOptions($agent?->write_columns))
            ->help(exmtrans('ai_agent.help.write_columns'));
        $form->switchbool('write_comment', exmtrans('ai_agent.write_comment'))->default('0')
            ->help(exmtrans('ai_agent.help.write_comment'));
        // the text of the attachments of the row of the work (off by default)
        $form->switchbool('read_attachments', exmtrans('ai_agent.read_attachments'))->default('0')
            ->help(exmtrans('ai_agent.help.read_attachments', ['files' => \Exceedone\Exment\Services\AiAgent\AiAgentAttachments::MAX_FILES, 'kb' => intval(\Exceedone\Exment\Services\AiAgent\AiAgentAttachments::MAX_TEXT_BYTES / 1024)]));
        $form->switchbool('active', exmtrans('ai_agent.active'))->default('1')
            ->help(exmtrans('ai_agent.help.active'));

        // a table or column of the options only (what the list offers to who edits): one kept from before stays
        // (an administrator gave it), a new one the editor may not read is refused
        $form->saving(function (Form $form) {
            $original = $form->model();
            $checks = [
                'read_tables' => array_keys(static::tableOptions()),
                'write_columns' => array_keys(static::columnOptions()),
            ];
            foreach ($checks as $key => $allowed) {
                $kept = array_map('strval', (array)($original->{$key} ?? []));
                $posted = array_values(array_filter(array_map('strval', (array)request()->input($key, []))));
                foreach ($posted as $value) {
                    if (!in_array($value, $allowed, true) && !in_array($value, $kept, true)) {
                        return back()->withInput()->withErrors([$key => exmtrans('ai_agent.not_readable_table', ['value' => $value])]);
                    }
                }
                // who is not a system administrator: the ones kept that they do not see in the list (not offered to
                // them) are not dropped. A system administrator sees every table that can be given: what is not in their
                // list (a table deleted, hidden from AI, a column that cannot be written) goes when they save
                $user = \Exment::user();
                if (isset($user) && $user->isAdministrator()) {
                    continue;
                }
                $unseen = array_values(array_diff($kept, $allowed));
                if (count($unseen) > 0) {
                    $form->input($key, array_values(array_unique(array_merge($posted, $unseen))));
                }
            }
        });

        $form->disableEditingCheck(false);
        return $form;
    }

    /**
     * The button to stop an AI worker, or the words of its stop and the button to resume it (built
     * of escaped values: shown as HTML in the list and on the edit page).
     */
    public static function stopButton(AiAgent $agent, bool $withText = true): string
    {
        $stopped = AiGuard::describe($agent->stopInfo());
        $id = intval($agent->id);
        if (isset($stopped)) {
            return ($withText ? '<span class="text-danger">' . esc_html($stopped) . '</span> ' : '')
                . '<form method="POST" action="' . esc_html(admin_urls('ai_agents', $id, 'resume')) . '" style="display:inline" onsubmit="return confirm(' . esc_html(strval(json_encode(strval(exmtrans('ai_guard.stop.resume_agent_confirm'))))) . ')">'
                . csrf_field()
                . '<button type="submit" class="btn ' . ($withText ? 'btn-xs' : 'btn-sm') . ' btn-default"><i class="fa fa-play" aria-hidden="true"></i> ' . esc_html(exmtrans('ai_guard.stop.resume')) . '</button></form>';
        }
        return '<form method="POST" action="' . esc_html(admin_urls('ai_agents', $id, 'stop')) . '" style="display:inline" onsubmit="return confirm(' . esc_html(strval(json_encode(strval(exmtrans('ai_guard.stop.stop_agent_confirm'))))) . ')">'
            . csrf_field()
            . '<button type="submit" class="btn ' . ($withText ? 'btn-xs' : 'btn-sm') . ' btn-danger"><i class="fa fa-stop" aria-hidden="true"></i> ' . esc_html(exmtrans('ai_guard.stop.stop_agent')) . '</button></form>';
    }

    /**
     * A yellow warning when the user of the AI reads tables a person chosen to act for it does not.
     *
     * @param mixed $id
     */
    protected function warnWider(Form $form, $id): void
    {
        try {
            $agent = AiAgent::query()->find(intval($id));
            if (!$agent instanceof AiAgent) {
                return;
            }
            $tables = $agent->widerTables(array_keys(static::tableOptions()));
        } catch (\Throwable $e) {
            return;
        }
        if (count($tables) === 0) {
            return;
        }
        $names = array_map(fn ($name) => strval(CustomTable::getEloquent($name)->table_view_name), array_slice($tables, 0, 10));
        $form->descriptionHtml('<div class="alert alert-warning" style="margin-bottom:0">' . esc_html(exmtrans('ai_agent.warning_wider', ['tables' => implode(', ', $names)])) . '</div>');
    }

    /**
     * The tables an AI worker may read: those made by people that AI may read.
     *
     * @return array<string, string>
     */
    public static function tableOptions(): array
    {
        $options = [];
        // who is not a system administrator ("manage the AI workers") gives the AI worker only the tables they read
        $user = \Exment::user();
        $all = !isset($user) || $user->isAdministrator();
        foreach (CustomTable::allRecords() as $table) {
            if (!$table instanceof CustomTable || in_array($table->table_name, SystemTableName::arrays(), true) || AiDataFilter::tableHidden($table)) {
                continue;
            }
            if (!$all && $table->enableAccess() !== true) {
                continue;
            }
            $options[strval($table->table_name)] = strval($table->table_view_name);
        }
        return $options;
    }

    /**
     * The tables and columns chosen before, that are not open to AI now: still offered, with a note, so that a
     * save of the page does not take them out. The AI worker does not use them until they are opened again.
     *
     * @param mixed $chosen names of tables, or "table.column"
     * @return array<string, string>
     */
    protected static function keptOptions($chosen): array
    {
        $options = [];
        foreach (is_array($chosen) ? $chosen : [] as $key) {
            [$tableName, $columnName] = array_pad(explode('.', strval($key), 2), 2, null);
            $table = CustomTable::getEloquent($tableName);
            $column = isset($table, $columnName) ? CustomColumn::getEloquent($columnName, $table) : null;
            if (!isset($table) || (isset($columnName) && !isset($column))) {
                continue;
            }
            $options[strval($key)] = $table->table_view_name . (isset($column) ? ' : ' . $column->column_view_name : '') . ' ' . exmtrans('ai_agent.not_open');
        }
        return $options;
    }

    /**
     * The columns an AI worker may write ("table.column"): of the types an AI writes, not "Not
     * given to AI" or "Read only for AI", not encrypted, of a table AI may write.
     *
     * @return array<string, string>
     */
    public static function columnOptions(): array
    {
        $options = [];
        foreach (static::tableOptions() as $tableName => $label) {
            $table = CustomTable::getEloquent($tableName);
            if (!AiDataFilter::tableWritable($table)) {
                continue;
            }
            foreach ($table->custom_columns_cache as $column) {
                if (!AiDataFilter::columnWritable($column) || EncryptedColumns::isEncrypted($column) || !in_array($column->column_type, AiAgentPlans::WRITABLE_TYPES, true)) {
                    continue;
                }
                $options[$tableName . '.' . $column->column_name] = $label . ' : ' . $column->column_view_name;
            }
        }
        return $options;
    }
}
