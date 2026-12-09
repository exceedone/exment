<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\AiAgent\AiAgentPlans;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use ExmentAdminCore\Admin\Auth\Permission as Checker;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Grid;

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
        if (!isset($user) || !$user->hasPermission(Permission::SYSTEM)) {
            Checker::error();
            return response('');
        }
        $this->localizePageInfo();
        return $this->{$method}(...array_values($parameters));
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
        $grid->column('updated_at', trans('admin.updated_at'))->sortable();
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
            $tools->append('<a href="' . e(admin_url('ai_masking')) . '" class="btn btn-sm btn-default"><i class="fa fa-eye-slash"></i> ' . e(exmtrans('ai_masking.header')) . '</a>');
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
        if (AiProviders::anthropicKey() !== null) {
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

        $form->exmheader(exmtrans('ai_agent.data_header'))->hr();
        $form->multipleSelect('read_tables', exmtrans('ai_agent.read_tables'))
            ->options(static::tableOptions())
            ->help(exmtrans('ai_agent.help.read_tables'));
        $form->multipleSelect('write_columns', exmtrans('ai_agent.write_columns'))
            ->options(static::columnOptions())
            ->help(exmtrans('ai_agent.help.write_columns'));
        $form->switchbool('write_comment', exmtrans('ai_agent.write_comment'))->default('0')
            ->help(exmtrans('ai_agent.help.write_comment'));
        $form->switchbool('active', exmtrans('ai_agent.active'))->default('1')
            ->help(exmtrans('ai_agent.help.active'));

        $form->disableEditingCheck(false);
        return $form;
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
        $names = array_map(fn ($name) => strval(CustomTable::getEloquent($name)?->table_view_name ?? $name), array_slice($tables, 0, 10));
        $form->descriptionHtml('<div class="alert alert-warning" style="margin-bottom:0">' . esc_html(exmtrans('ai_agent.warning_wider', ['tables' => implode(', ', $names)])) . '</div>');
    }

    /**
     * The tables an AI worker may read: those made by people, not hidden from AI.
     *
     * @return array<string, string>
     */
    public static function tableOptions(): array
    {
        $options = [];
        foreach (CustomTable::allRecords() as $table) {
            if (!$table instanceof CustomTable || in_array($table->table_name, SystemTableName::arrays(), true) || AiDataFilter::tableHidden($table)) {
                continue;
            }
            $options[strval($table->table_name)] = strval($table->table_view_name);
        }
        return $options;
    }

    /**
     * The columns an AI worker may write ("table.column"): of the types an AI writes, not "Not
     * given to AI", not encrypted, of a table it may read.
     *
     * @return array<string, string>
     */
    public static function columnOptions(): array
    {
        $options = [];
        foreach (static::tableOptions() as $tableName => $label) {
            $table = CustomTable::getEloquent($tableName);
            if (!isset($table)) {
                continue;
            }
            foreach ($table->custom_columns_cache as $column) {
                if (AiDataFilter::columnExcluded($column) || EncryptedColumns::isEncrypted($column) || !in_array($column->column_type, AiAgentPlans::WRITABLE_TYPES, true)) {
                    continue;
                }
                $options[$tableName . '.' . $column->column_name] = $label . ' : ' . $column->column_view_name;
            }
        }
        return $options;
    }
}
