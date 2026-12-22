<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Storage\ValueKey;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Auth\Permission as Checker;
use Exceedone\Exment\Validator\EmailMultiline;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyActionTarget;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Services\NotifyService;
use Exceedone\Exment\Services\WebhookUrlGuard;
use Illuminate\Http\Request;

trait NotifyTrait
{
    /**
     * The actions of a notify for the grid, escaped. A webhook whose URL Exment
     * does not post to (the server itself, internal addresses) gets a warning mark.
     *
     * @param mixed $val action_settings
     * @return string
     */
    public static function notifyActionsText($val): string
    {
        $blocked = false;
        $items = is_array($val) ? $val : [];
        $text = collect($items)->map(function ($v) use (&$blocked) {
            $url = array_get($v, 'webhook_url');
            if (!is_nullorempty($url) && !WebhookUrlGuard::isAllowed($url)) {
                $blocked = true;
            }
            $enum = NotifyAction::getEnum(array_get($v, 'notify_action'));
            return isset($enum) ? $enum->transKey('notify.notify_action_options') : null;
        })->filter()->unique()->implode(exmtrans('common.separate_word'));

        $html = esc_html($text);
        if ($blocked) {
            $html .= ' <i class="fa fa-exclamation-triangle text-danger" data-toggle="tooltip" title="' . esc_html(exmtrans('notify.message.webhook_url_not_sent')) . '"></i>';
        }
        return $html;
    }

    /**
     * Make a grid builder.
     */
    // @phpstan-ignore-next-line
    protected function setBasicGrid($grid)
    {
        /** @phpstan-ignore-next-line */
        $grid->column('notify_view_name', exmtrans("notify.notify_view_name"))->sortable();
        /** @phpstan-ignore-next-line */
        $grid->column('notify_trigger', exmtrans("notify.notify_trigger"))->sortable()->display(function ($val) {
            $enum = NotifyTrigger::getEnum($val);
            return $enum ? $enum->transKey('notify.notify_trigger_options') : null;
        });
    }


    /**
     * Make a grid builder.
     */
    // @phpstan-ignore-next-line
    protected function setFilterGrid($grid, ?\Closure $callback = null)
    {
        $grid->disableExport();
        $grid->filter(function ($filter) use ($callback) {
            $filter->disableIdFilter();
            /** @phpstan-ignore-next-line */
            $filter->like('notify_name', exmtrans("notify.notify_name"));
            /** @phpstan-ignore-next-line */
            $filter->like('notify_view_name', exmtrans("notify.notify_view_name"));

            if ($callback) {
                $callback($filter);
            }

            /** @phpstan-ignore-next-line */
            $filter->equal('active_flg', exmtrans("plugin.active_flg"))->radio(\Exment::getYesNoAllOption());
        });
    }


    // @phpstan-ignore-next-line
    protected function setBasicForm(Form $form, ?Notify $notify)
    {
        /** @phpstan-ignore-next-line */
        if (!isset($notify) || is_nullorempty($notify->notify_name)) {
            /** @phpstan-ignore-next-line */
            $form->text('notify_name', exmtrans("notify.notify_name"))
                ->rules("max:30|nullable|unique:".Notify::getTableName()."|regex:/".Define::RULES_REGEX_SYSTEM_NAME."/")
                /** @phpstan-ignore-next-line */
                ->help(sprintf(exmtrans('common.help.max_length'), 30) . exmtrans('common.help_code'));
        } else {
            /** @phpstan-ignore-next-line */
            $form->display('notify_name', exmtrans("notify.notify_name"));
        }

        /** @phpstan-ignore-next-line */
        $form->text('notify_view_name', exmtrans("notify.notify_view_name"))->required()->rules("max:40");
        // TODO: only role tables

        /** @phpstan-ignore-next-line */
        $form->switchbool('active_flg', exmtrans("plugin.active_flg"))
            /** @phpstan-ignore-next-line */
            ->help(exmtrans("notify.help.active_flg"))
            ->default(true);
    }


    // @phpstan-ignore-next-line
    protected function setActionForm($form, ?Notify $notify, $custom_table = null, $workflow = null, array $options = [])
    {
        if ($workflow) {
            $custom_table = $workflow->target_table;
        }

        /** @phpstan-ignore-next-line */
        $form->url('webhook_url', exmtrans("notify.webhook_url"))
            ->required()
            ->rules(["max:300", function ($attribute, $value, $fail) {
                // not the server itself, nor the link-local range (cloud metadata)
                if (!is_nullorempty($value) && !\Exceedone\Exment\Services\WebhookUrlGuard::isAllowed($value)) {
                    $fail(exmtrans('notify.message.webhook_url_not_allowed'));
                }
            }])
            /** @phpstan-ignore-next-line */
            ->help(exmtrans("notify.help.webhook_url", getManualUrl('notify_webhook')))
            ->attribute([
                'data-filter' => json_encode(['key' => 'notify_action', 'value' => [NotifyAction::SLACK, NotifyAction::MICROSOFT_TEAMS, NotifyAction::WEBHOOK]])
            ]);

        // LINE WORKS (ISS00114): the channel of the bot; the app is a system setting
        /** @phpstan-ignore-next-line */
        $form->text('lineworks_channel_id', exmtrans('notify.lineworks_channel_id'))
            ->required()
            ->rules(['max:100', 'regex:/\A[A-Za-z0-9_\-]+\z/'])
            /** @phpstan-ignore-next-line */
            ->help(exmtrans('notify.help.lineworks_channel_id'))
            ->attribute([
                'data-filter' => json_encode(['key' => 'notify_action', 'value' => [NotifyAction::LINE_WORKS]])
            ]);
        /** @phpstan-ignore-next-line */
        $form->descriptionHtml(esc_html(exmtrans('notify.help.lineworks_personal')) . ' <a href="' . esc_html(admin_url('system?advanced=1')) . '">' . esc_html(exmtrans('notify.lineworks_setting_link')) . '</a>')
            ->attribute([
                'data-filter' => json_encode(['key' => 'notify_action', 'value' => [NotifyAction::LINE_WORKS, NotifyAction::LINE_WORKS_PERSONAL]])
            ]);

        // Chatwork: the room, and a token of its own (else the one of the system setting)
        /** @phpstan-ignore-next-line */
        $form->text('chatwork_room_id', exmtrans('notify.chatwork_room_id'))
            ->required()
            ->rules(['max:20', 'regex:/\A[0-9]+\z/'])
            /** @phpstan-ignore-next-line */
            ->help(exmtrans('notify.help.chatwork_room_id'))
            ->attribute([
                'data-filter' => json_encode(['key' => 'notify_action', 'value' => [NotifyAction::CHATWORK]])
            ]);
        /** @phpstan-ignore-next-line */
        $form->password('chatwork_api_token', exmtrans('notify.chatwork_api_token'))
            ->rules(['nullable', 'max:1000'])
            /** @phpstan-ignore-next-line */
            ->help(exmtrans('notify.help.chatwork_api_token'))
            ->attribute([
                'data-filter' => json_encode(['key' => 'notify_action', 'value' => [NotifyAction::CHATWORK]])
            ]);
        /** @phpstan-ignore-next-line */
        $form->descriptionHtml(esc_html(exmtrans('notify.help.chatwork')) . ' <a href="' . esc_html(admin_url('system?advanced=1')) . '">' . esc_html(exmtrans('notify.chatwork_setting_link')) . '</a>')
            ->attribute([
                'data-filter' => json_encode(['key' => 'notify_action', 'value' => [NotifyAction::CHATWORK]])
            ]);

        // a JSON webhook (ISS02912): the columns sent, and the secret of the signature
        /** @phpstan-ignore-next-line */
        $form->multipleSelect('webhook_columns', exmtrans('notify.webhook_columns'))
            ->options(function ($val) use ($custom_table) {
                if (!isset($custom_table)) {
                    return [];
                }
                return $custom_table->custom_columns_cache->mapWithKeys(function ($column) {
                    return [$column->id => $column->column_view_name];
                });
            })
            /** @phpstan-ignore-next-line */
            ->help(exmtrans('notify.help.webhook_columns'))
            ->attribute([
                'data-filter' => json_encode(['key' => 'notify_action', 'value' => [NotifyAction::WEBHOOK]])
            ]);

        /** @phpstan-ignore-next-line */
        $form->password('webhook_secret', exmtrans('notify.webhook_secret'))
            ->rules(['nullable', 'max:1000'])
            /** @phpstan-ignore-next-line */
            ->help(exmtrans('notify.help.webhook_secret', getManualUrl('notify_webhook')))
            ->attribute([
                'data-filter' => json_encode(['key' => 'notify_action', 'value' => [NotifyAction::WEBHOOK]])
            ]);

        /** @phpstan-ignore-next-line */
        $form->switchbool('mention_here', exmtrans("notify.mention_here"))
            /** @phpstan-ignore-next-line */
            ->help(exmtrans("notify.help.mention_here"))
            ->attribute(['data-filter' => json_encode(['key' => 'notify_action', 'value' =>  [NotifyAction::SLACK]])
            ]);

        $system_slack_user_column = CustomColumn::getEloquent(System::system_slack_user_column());
        $notify_action_target_filter = isset($system_slack_user_column) ? [NotifyAction::EMAIL, NotifyAction::SHOW_PAGE, NotifyAction::SLACK, NotifyAction::LINE, NotifyAction::TEAMS_PERSONAL, NotifyAction::LINE_WORKS_PERSONAL] : [NotifyAction::EMAIL, NotifyAction::SHOW_PAGE, NotifyAction::LINE, NotifyAction::TEAMS_PERSONAL, NotifyAction::LINE_WORKS_PERSONAL];
        // Chatwork: the users notified are mentioned, when their Chatwork account id has a column
        if (!is_nullorempty(System::system_chatwork_user_column())) {
            $notify_action_target_filter[] = NotifyAction::CHATWORK;
        }

        /** @phpstan-ignore-next-line */
        $help = exmtrans("notify.help.notify_action_target");
        /** @phpstan-ignore-next-line */
        if (!is_nullorempty($workflow)) {
            /** @phpstan-ignore-next-line */
            $help .= exmtrans("notify.help.notify_action_target_add_workflow");
        }
        /** @phpstan-ignore-next-line */
        $form->multipleSelect('notify_action_target', exmtrans("notify.notify_action_target"))
            /** @phpstan-ignore-next-line */
            ->options(function ($val, $field, $notify) use ($custom_table, $workflow, $options) {
                $options = array_merge([
                    /** @phpstan-ignore-next-line */
                    'as_workflow' => !is_nullorempty($workflow),
                    'workflow' => $workflow,
                    'get_realtion_email' => true,
                ], $options);
                return collect(NotifyService::getNotifyTargetColumns(
                    $custom_table ?? null,
                    array_get($field->data(), 'notify_action'),
                    $options
                /** @phpstan-ignore-next-line */
                ))->pluck('text', 'id');
            })
            ->attribute([
                'data-filter' => json_encode([
                    ['key' => 'notify_action', 'value' => $notify_action_target_filter],
                    ['key' => 'notify_action', 'requiredValue' => [NotifyAction::EMAIL, NotifyAction::SHOW_PAGE, NotifyAction::LINE, NotifyAction::TEAMS_PERSONAL, NotifyAction::LINE_WORKS_PERSONAL]],
                ])
            ])
            ->help($help);

        /** @phpstan-ignore-next-line */
        $form->textarea('target_emails', exmtrans("notify.target_emails"))
            ->required()
            ->rows(3)
            /** @phpstan-ignore-next-line */
            ->help(exmtrans("notify.help.target_emails"))
            ->rules([new EmailMultiline()])
            ->attribute([
                'data-filter' => json_encode([
                    ['key' => 'notify_action', 'value' => [NotifyAction::EMAIL]],
                    ['key' => 'notify_action_target', 'value' => [NotifyActionTarget::FIXED_EMAIL]],
                ])
            ]);
        $selected_value = [];
        $form_index = $form->getIndex();
        if($form_index !== null ) {
            if(isset($notify->action_settings[$form_index]['target_users'])) {
                $selected_value = $notify->action_settings[$form_index]['target_users'];
            }
        }
        list($users, $ajax) = CustomTable::getEloquent(SystemTableName::USER)->getSelectOptionsAndAjaxUrl([
            'display_table' => $custom_table,
            'selected_value'=> $selected_value
        ]);

        /** @phpstan-ignore-next-line */
        $field = $form->multipleSelect('target_users', exmtrans('notify.target_users'))
            /** @phpstan-ignore-next-line */
            ->options($users)
            ->ajax($ajax)
            ->attribute([
                'data-filter' => json_encode([
                    ['key' => 'notify_action_target', 'value' => [NotifyActionTarget::FIXED_USER]],
                ])
            ]);

        if ($custom_table) {
            /** @phpstan-ignore-next-line */
            $field->help(exmtrans('workflow.help.target_user_org', [
                /** @phpstan-ignore-next-line */
                'table_view_name' => esc_html($custom_table->table_view_name),
                /** @phpstan-ignore-next-line */
                'type' => exmtrans('menu.system_definitions.user'),
            ]));
        }

        if (System::organization_available()) {
            if($form_index !== null ) {
                if(isset($notify->action_settings[$form_index]['target_organizations'])) {
                    $selected_value = $notify->action_settings[$form_index]['target_organizations'];
                }
            }
            list($organizations, $ajax) = CustomTable::getEloquent(SystemTableName::ORGANIZATION)->getSelectOptionsAndAjaxUrl([
                'display_table' => $custom_table,
                'selected_value'=> $selected_value
            ]);

            /** @phpstan-ignore-next-line */
            $field = $form->multipleSelect('target_organizations', exmtrans('notify.target_organizations'))
                /** @phpstan-ignore-next-line */
                ->options($organizations)
                ->ajax($ajax)
                ->attribute(['data-filter' => json_encode(['key' => 'notify_action_target', 'value' => [NotifyActionTarget::FIXED_ORGANIZATION]])])
            ;

            // Set help if has $custom_table
            if ($custom_table) {
                /** @phpstan-ignore-next-line */
                $field->help(exmtrans('workflow.help.target_user_org', [
                    /** @phpstan-ignore-next-line */
                    'table_view_name' => esc_html($custom_table->table_view_name),
                    /** @phpstan-ignore-next-line */
                    'type' => exmtrans('menu.system_definitions.organization'),
                ]));
            }
        }

        if (!isset($system_slack_user_column)) {
            /** @phpstan-ignore-next-line */
            $form->display('notify_action_target_text', exmtrans("notify.notify_action_target"))
                /** @phpstan-ignore-next-line */
                ->displayText(exmtrans('notify.help.slack_user_column_not_setting') . \Exment::getMoreTag('notify_webhook', 'notify.mention_setting_manual_id'))
                ->attribute([
                    'data-filter' => json_encode([
                        ['key' => 'notify_action', 'value' => [NotifyAction::SLACK]]
                    ])
                ])
                ->escape(false);
            $form->ignore('notify_action_target_text');
        }

        // Teams (personal): the address of the workflow is a system setting (ISS02863)
        /** @phpstan-ignore-next-line */
        $form->descriptionHtml(esc_html(exmtrans('notify.help.teams_personal')) . ' <a href="' . esc_html(admin_url('system?advanced=1')) . '">' . esc_html(exmtrans('notify.teams_setting_link')) . '</a>')
            ->attribute([
                'data-filter' => json_encode(['key' => 'notify_action', 'value' => [NotifyAction::TEAMS_PERSONAL]])
            ]);

        /** @phpstan-ignore-next-line */
        $form->select('flex_template_id', exmtrans('notify.flex_template_id'))
            ->options(function ($val) {
                $table = CustomTable::getEloquent('line_flex_template');
                if (!$table) {
                    return [];
                }
                return getModelName('line_flex_template')::all()->mapWithKeys(function ($v) {
                    return [$v->id => $v->getValue('template_name')];
                });
            })
            ->help(exmtrans('notify.help.flex_template_id'))
            ->attribute([
                'data-filter' => json_encode(['key' => 'notify_action', 'value' => [NotifyAction::LINE]])
            ]);
    }

    // @phpstan-ignore-next-line
    protected function setMailTemplateForm($form, ?Notify $notify, $mail_template_id = null)
    {
        /** @phpstan-ignore-next-line */
        $form->select('mail_template_id', exmtrans("notify.mail_template_id"))->options(function ($val) {
            /** @phpstan-ignore-next-line */
            return getModelName(SystemTableName::MAIL_TEMPLATE)::all()->pluck('label', 'id');
        /** @phpstan-ignore-next-line */
        })->help(exmtrans("notify.help.mail_template_id"))
            ->disableClear()
            ->default($mail_template_id)
            ->requiredRule();
    }


    // @phpstan-ignore-next-line
    protected function setFooterForm(Form $form, ?Notify $notify)
    {
        $form->saving(function (Form $form) {
            $error = false;
            if (is_null($form->action_settings)) {
                $error = true;
            } else {
                $cnt = collect($form->action_settings)->filter(function ($value) {
                    return array_get($value, Form::REMOVE_FLAG_NAME) != 1;
                /** @phpstan-ignore-next-line */
                })->count();
                if ($cnt == 0) {
                    $error = true;
                }
            }

            // if($error){
            /** @phpstan-ignore-next-line */
            //     admin_toastr(sprintf(exmtrans("common.message.exists_row"), exmtrans("notify.header_action")), 'error');
            //     return back()->withInput();
            // }
        });

        $form->disableEditingCheck(false);
    }


    // @phpstan-ignore-next-line
    public function getNotifyTriggerTemplate(Request $request)
    {
        $keyName = 'mail_template_id';
        $value = $request->input('value');

        // get mail key enum
        $enum = NotifyTrigger::getEnum($value);
        if (!isset($enum)) {
            return [$keyName => null];
        }

        // get mailKeyName
        $mailKeyName = $enum->getDefaultMailKeyName();
        if (!isset($mailKeyName)) {
            return [$keyName => null];
        }

        // get mail template
        $mail_template = CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)
            ->getValueModel()
            ->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), $mailKeyName)
            /** @phpstan-ignore-next-line */
            ->first();

        if (!isset($mail_template)) {
            return [$keyName => null];
        }

        return [
            $keyName => $mail_template->id
        ];
    }

    /**
     * validate permission edit notify
     *
     * @param string|int|null $id
     * @return boolean
     */
    protected function hasPermissionEdit($id)
    {
        if (!isset($id)) {
            return true;
        }

        // filter only custom table user has permission custom table
        /** @phpstan-ignore-next-line */
        if (\Exment::user()->isAdministrator()) {
            return true;
        }

        /** @phpstan-ignore-next-line */
        $notify = Notify::find($id);

        /** @phpstan-ignore-next-line */
        $custom_tables = CustomTable::filterList()->pluck('id')->toArray();

        if (!in_array($notify->target_id, $custom_tables)) {
            Checker::error();
            return false;
        }

        return true;
    }
}
