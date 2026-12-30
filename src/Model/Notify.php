<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\ColumnItems;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\GroupCondition;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifySavedType;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Services\Notify\NotifyTargetBase;
use Exceedone\Exment\Services\Notify\NotifyRunner;
use Exceedone\Exment\Services\NotifyService;
use Exceedone\Exment\Services\Search\SearchService;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Carbon\Carbon;
use GuzzleHttp\Exception\GuzzleException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Notify user.
 *
 * *Now disable these params.
 * - custom_table_id to target_id
 * - workflow_id to target_id
 * - notify_actions to action_settings
 *
 * @phpstan-consistent-constructor
 * @property mixed $custom_view
 * @property mixed $suuid
 * @property mixed $target_id
 * @property mixed $mail_template_id
 * @property mixed $notify_trigger
 * @property mixed $notify_view_name
 * @property mixed $custom_table
 * @property mixed $action_settings
 * @property mixed $notify_name
 * @property mixed $notify_action
 * @property mixed $custom_table_id
 * @property mixed $workflow_id
 * @method static \Illuminate\Database\Query\Builder whereIn($column, $values, $boolean = 'and', $not = false)
 * @method static \Illuminate\Database\Query\Builder whereNotIn($column, $values, $boolean = 'and')
 */
class Notify extends ModelBase
{
    use Traits\ClearCacheTrait;
    use Traits\UseRequestSessionTrait;
    use Traits\AutoSUuidTrait;
    use Traits\DatabaseJsonTrait;
    use Traits\ColumnOptionQueryTrait;
    use Traits\TemplateTrait;

    /**
     * Templates: only the language file uses this (the names of a notify,
     * found by suuid). The notifies themselves go through
     * Services/TemplateImportExport/NotifyTemplate, which turns their ids
     * into names.
     *
     * @var array<string, mixed>
     */
    public static $templateItems = [
        'langs' => [
            'keys' => ['suuid'],
            'values' => ['notify_view_name', 'trigger_settings.notify_button_name'],
        ],
    ];
    use Notifiable;

    protected $guarded = ['id'];
    protected $casts = ['trigger_settings' => 'json', 'action_settings' => 'json'];


    // @phpstan-ignore-next-line
    protected $_schedule_date_column_item;


    // @phpstan-ignore-next-line
    public function custom_table(): ?BelongsTo
    {
        if (!in_array($this->notify_trigger, NotifyTrigger::CUSTOM_TABLES())) {
            return null;
        }
        return $this->belongsTo(CustomTable::class, 'target_id')
        ;
    }


    // @phpstan-ignore-next-line
    public function custom_view(): BelongsTo
    {
        if (isset($this->custom_view_id)) {
            return $this->belongsTo(CustomView::class, 'custom_view_id');
        }
        return $this->belongsTo(CustomView::class, 'custom_view_id')->whereNotMatch();
    }


    // @phpstan-ignore-next-line
    public function getNotifyActionsAttribute()
    {
        return explode(",", array_get($this->attributes, 'notify_actions'));
    }


    // @phpstan-ignore-next-line
    public function getTriggerSettingsAttribute()
    {
        $trigger_settings = $this->getAttributeFromArray('trigger_settings');
        $trigger_settings = $this->castAttribute('trigger_settings', $trigger_settings);

        $notify_target_column = array_get($trigger_settings, 'notify_target_column');
        $notify_target_table_id = array_get($trigger_settings, 'notify_target_table_id');

        // if (!isset($notify_target_column) || !isset($notify_target_table_id)) {
        //     return $trigger_settings;
        // }

        $optionKeyParams = [];
        if (!is_nullorempty($v = array_get($trigger_settings, 'view_pivot_column_id'))) {
            $optionKeyParams['view_pivot_column'] = $v;
        }
        if (!is_nullorempty($v = array_get($trigger_settings, 'view_pivot_table_id'))) {
            $optionKeyParams['view_pivot_table'] = $v;
        }

        $trigger_settings['notify_target_date'] = static::getOptionKey($notify_target_column, true, $notify_target_table_id, $optionKeyParams);

        return $trigger_settings;
    }


    // @phpstan-ignore-next-line
    public function setTriggerSettingsAttribute($value = null)
    {
        $notify_target_date = array_get($value, 'notify_target_date');

        if (isset($notify_target_date)) {
            list($column_type, $column_table_id, $column_type_target, $view_pivot_column, $view_pivot_table) = $this->getViewColumnTargetItems($notify_target_date);

            $value['notify_target_column'] = $column_type_target;
            $value['notify_target_table_id'] = $column_table_id;
            if (!is_nullorempty($view_pivot_column)) {
                $value['view_pivot_column_id'] = $view_pivot_column;
            }
            if (!is_nullorempty($view_pivot_table)) {
                $value['view_pivot_table_id'] = $view_pivot_table;
            }
            unset($value['notify_target_date']);
        }

        $value = $this->castAttributeAsJson('trigger_settings', $value);

        $this->attributes['trigger_settings'] = $value;
    }


    // @phpstan-ignore-next-line
    public function getMailTemplate()
    {
        $mail_template_id = array_get($this, 'mail_template_id');

        if (isset($mail_template_id)) {
            return NotifyRunner::keep('mail_template.' . $mail_template_id, function () use ($mail_template_id) {
                return getModelName(SystemTableName::MAIL_TEMPLATE)::find($mail_template_id);
            });
        }
    }


    // @phpstan-ignore-next-line
    public function getTriggerSetting($key, $default = null)
    {
        return $this->getJson('trigger_settings', $key, $default);
    }

    // @phpstan-ignore-next-line
    public function setTriggerSetting($key, $value = null)
    {
        return $this->setJson('trigger_settings', $key, $value);
    }


    // @phpstan-ignore-next-line
    public function getMentionHere($action_setting)
    {
        $mention_here = array_get($action_setting, 'mention_here', false);

        return boolval($mention_here);
    }


    // @phpstan-ignore-next-line
    public function getMentionUsers($users)
    {
        return collect($users)->map(function ($user) {
            return $user->slack_id();
        })->filter()->unique()->toArray();
    }

    /**
     * The mentions of a Chatwork message: the users notified with a Chatwork account id (the
     * user column of the system setting), and their names.
     *
     * @param iterable<mixed> $users
     * @return array<int, array{id: string, name: string}>
     */
    public function getChatworkMentions($users): array
    {
        $mentions = [];
        foreach ($users as $user) {
            if (!$user instanceof NotifyTarget || is_nullorempty($user->chatwork_id())) {
                continue;
            }
            $mentions[] = ['id' => strval($user->chatwork_id()), 'name' => strval($user->name())];
        }
        return \Exceedone\Exment\Services\Chatwork\Chatwork::normalizeMentions($mentions);
    }

    /**
     * Get schedule date's column item.
     *
     * @return mixed|null
     */
    public function getScheduleDateColumnItemAttribute()
    {
        if (isset($this->_schedule_date_column_item)) {
            return $this->_schedule_date_column_item;
        }

        // Now only column.
        $custom_column = CustomColumn::getEloquent(array_get($this, 'trigger_settings.notify_target_column'));
        // Exment helper class not recognized
        $query_key = \Exment::getOptionKey($custom_column->id, true, $custom_column->custom_table_id, array_get($this, 'trigger_settings'));

        $this->_schedule_date_column_item = ColumnItems\CustomItem::getItem($custom_column, null, $query_key);

        if (!is_nullorempty($this->suuid)) {
            $this->_schedule_date_column_item->setUniqueName(Define::COLUMN_ITEM_UNIQUE_PREFIX . $this->suuid);
        }

        return $this->_schedule_date_column_item;
    }
    /**
     * notify user on schedule
     */

    // @phpstan-ignore-next-line
    public function notifySchedule()
    {
        list($datalist, $table, $column) = $this->getNotifyTargetDatalist();

        // loop data
        foreach ($datalist as $custom_value) {
            $prms = [
                'notify' => $this,
                'target_table' => $table->table_view_name ?? null,
                'notify_target_column_key' => $column->column_view_name ?? null,
                'notify_target_column_value' => $this->getNotifyTargetValue($custom_value, $column),
            ];

            foreach ($this->action_settings as $action_setting) {
                $users = $this->getNotifyTargetUsers($custom_value, $action_setting);

                if (NotifyAction::isChatMessage($action_setting)) {
                    // send slack message
                    try {
                        NotifyService::executeNotifyAction($this, [
                            'prms' => $prms,
                            'custom_value' => $custom_value,
                            'mention_here' => $this->getMentionHere($action_setting),
                            'mention_users' => $this->getMentionUsers($users),
                            'chatwork_mentions' => $this->getChatworkMentions($users),
                            'is_chat' => true,
                            'action_setting' => $action_setting,
                        ]);
                    }
                    // throw webhook send Exception
                    catch (GuzzleException $ex) {
                        \Log::error($ex);
                    }
                    continue;
                }

                // return function if no user-targeted action is included
                if (!NotifyAction::isUserTarget($action_setting)) {
                    continue;
                }


                $users = $this->uniqueUsers($users, $action_setting);
                foreach ($users as $user) {
                    // send mail
                    try {
                        NotifyService::executeNotifyAction($this, [
                            'prms' => array_merge(['user' => $user->toArray()], $prms),
                            'user' => $user,
                            'custom_value' => $custom_value,
                            'action_setting' => $action_setting,
                            'final_user' => $user->id() === $users->last()->id(),
                        ]);
                    }
                    // throw mailsend Exception
                    catch (TransportExceptionInterface $ex) {
                        \Log::error($ex);
                    }
                }
            }
        }
    }


    /**
     * notify_create_update_user
     * *Contains Comment, share
     */

    // @phpstan-ignore-next-line
    public function notifyCreateUpdateUser($custom_value, $notifySavedType, $options = [])
    {
        if (!$this->isNotifyTarget($custom_value, NotifyTrigger::CREATE_UPDATE_DATA, $notifySavedType)) {
            return;
        }

        $notifySavedType = NotifySavedType::getEnum($notifySavedType);

        // check trigger
        $notify_saved_triggers = array_get($this, 'trigger_settings.notify_saved_trigger', []);
        if (!isset($notify_saved_triggers) || !in_array($notifySavedType, $notify_saved_triggers)) {
            return;
        }

        $prms = [
            'target_user' => $notifySavedType->getTargetUserName($custom_value),
            'create_or_update' => $notifySavedType->getLabel(),
            // what was done, for a JSON webhook (created, updated, ...)
            'saved_type' => strval($notifySavedType->getValue()),
        ];
        $options['prms'] = $prms;

        // a save that may still be taken back: told once it is kept
        if (\Exceedone\Exment\Services\SavedEffects::hold(fn () => $this->tellSaved($custom_value, $notifySavedType, $options))) {
            return;
        }
        return $this->tellSaved($custom_value, $notifySavedType, $options);
    }

    /**
     * @param CustomValue $custom_value
     * @param mixed $notifySavedType
     * @param array<string, mixed> $options
     * @return mixed
     */
    protected function tellSaved($custom_value, $notifySavedType, array $options)
    {
        // the recipients are found and told after the response or by the queue, not while the
        // save waits (ISS02906, NotifyRunner)
        if (NotifyRunner::defers($notifySavedType, $options)) {
            NotifyRunner::later($this, $custom_value, $options);
            return;
        }

        return $this->notifyUser($custom_value, $options);
    }

    /**
     * notify target user.
     * *Contains Comment, share
     */

    // @phpstan-ignore-next-line
    public function notifyUser($custom_value, $options = [])
    {
        $options = array_merge(
            [
                'targetUserOrgs' => null,
                'comment' => null,
                'attachment' => null,
                'prms' => [],
                'custom_table' => null, // Set custom table if custom value is null.
            ],
            $options
        );
        $prms = $options['prms'];

        $custom_table = $options['custom_table'] ?? $custom_value->custom_table;
        $mail_send_log_table = CustomTable::getEloquent(SystemTableName::MAIL_SEND_LOG);
        $mail_template = $this->getMailTemplate();

        // create freespace
        $freeSpace = '';
        if (isset($options['comment'])) {
            $freeSpace = "\n" . exmtrans('common.comment') . ":\n" . $options['comment'] . "\n";
        } elseif (isset($options['attachment'])) {
            $freeSpace = exmtrans('common.attachment') . ":" . $options['attachment'];
        }

        $prms = array_merge([
            'notify' => $this,
            'target_table' => $custom_table->table_view_name ?? null,
            'target_datetime' => \Carbon\Carbon::now()->format('Y-m-d H:i:s'),
            'free_space' => $freeSpace,
        ], $prms);

        // the mail sent log before this notify: a mail sent by one of its actions does not stop
        // its other actions (e.g. the system alert) to the same user
        $last_mail_send_log_id = getModelName(SystemTableName::MAIL_SEND_LOG)::max('id') ?? 0;

        // loop action setting
        foreach ($this->action_settings as $action_setting) {
            $users = $this->getNotifyTargetUsers($custom_value, $action_setting, $custom_table);
            if (isset($options['targetUserOrgs'])) {
                $targetUserOrgs = [];
                foreach ($options['targetUserOrgs'] as $targetUserOrg) {
                    if ($targetUserOrg->custom_table->table_name == SystemTableName::ORGANIZATION) {
                        $targetUserOrgs = array_merge($targetUserOrgs, $targetUserOrg->users->pluck('id')->toArray());
                    } else {
                        $targetUserOrgs[] = $targetUserOrg->id;
                    }
                }

                // get users
                $targetUserOrgs = getModelName(SystemTableName::USER)::find($targetUserOrgs);
                // convert as NotifyTarget
                $targetUserOrgs = $targetUserOrgs->map(function ($user) {
                    return NotifyTarget::getModelAsUser($user);
                });
                foreach ($users as $item) {
                    $targetUserOrgs->push($item);
                }
                $users = $targetUserOrgs;
            }

            if (NotifyAction::isChatMessage($action_setting)) {
                // send slack message
                try {
                    NotifyService::executeNotifyAction($this, [
                        'mail_template' => $mail_template,
                        'prms' => $prms,
                        'custom_table' => $custom_table,
                        'custom_value' => $custom_value,
                        'mention_here' => $this->getMentionHere($action_setting),
                        'mention_users' => $this->getMentionUsers($users),
                        'chatwork_mentions' => $this->getChatworkMentions($users),
                        'is_chat' => true,
                        'action_setting' => $action_setting,
                    ]);
                }
                // throw webhook send Exception
                catch (GuzzleException $ex) {
                    // Laravel facade Log not recognized
                    \Log::error($ex);
                    // show warning message
                    admin_warning(exmtrans('error.header'), exmtrans('error.webhooksend_failed'));
                }
                continue;
            }

            // continue function if no user-targeted action is included
            if (!NotifyAction::isUserTarget($action_setting)) {
                continue;
            }

            $users = $this->uniqueUsers($users, $action_setting);

            // what each user needs, read once for all of them (ISS02906): when the notification
            // was sent last, and the settings of the user (language, time zone)
            $this->preloadSentHistories($mail_template, $custom_table, $custom_value, $users, $last_mail_send_log_id);
            \Exceedone\Exment\Services\UserLocale::preloadSettings($users->map(function ($user) {
                return $user instanceof NotifyTarget ? $user->id() : null;
            })->filter()->values()->all());

            foreach ($users as $user) {
                if (!$this->approvalSendUser($mail_template, $custom_table, $custom_value, $user, true, $action_setting, $last_mail_send_log_id)) {
                    continue;
                }

                // send notify
                try {
                    NotifyService::executeNotifyAction($this, [
                        'mail_template' => $mail_template,
                        'prms' => array_merge(['user' => $user->toArray()], $prms),
                        'user' => $user,
                        'custom_table' => $custom_table,
                        'custom_value' => $custom_value,
                        'action_setting' => $action_setting,
                        'final_user' => $user->id() === $users->last()->id(),
                    ]);
                }
                // throw mailsend Exception
                catch (TransportExceptionInterface $ex) {
                    // Laravel facade Log not recognized
                    \Log::error($ex);
                    // show warning message
                    admin_warning(exmtrans('error.header'), exmtrans('error.mailsend_failed'));
                }
            }
        }

        // read again by the next run (it sees the logs this one wrote)
        $this->sentHistories = [];
    }


    /**
     * notify workflow
     * *Contains Comment, share
     */

    // @phpstan-ignore-next-line
    public function notifyWorkflow(CustomValue $custom_value, WorkflowAction $workflow_action, WorkflowValue $workflow_value, $statusTo)
    {
        $workflow = $workflow_action->workflow_cache;

        if (!$this->isNotifyWorkflowTarget($workflow_action, $statusTo)) {
            return;
        }

        $custom_value->refresh();

        // loop action setting
        foreach ($this->action_settings as $action_setting) {
            $users = $this->getNotifyTargetUsersWorkflow($custom_value, $action_setting, $workflow_action, $workflow_value, $statusTo);
            $mail_template = $this->getMailTemplate();

            $prms = [
                'notify' => $this,
            ];
            if (NotifyAction::isChatMessage($action_setting)) {
                // send slack message
                try {
                    NotifyService::executeNotifyAction($this, [
                        'mail_template' => $mail_template,
                        'prms' => $prms,
                        'custom_value' => $custom_value,
                        'mention_here' => $this->getMentionHere($action_setting),
                        'mention_users' => $this->getMentionUsers($users),
                        'chatwork_mentions' => $this->getChatworkMentions($users),
                        'is_chat' => true,
                        'replaceOptions' => [
                            'workflow_action' => $workflow_action,
                            'workflow_value' => $workflow_value,
                        ],
                        'action_setting' => $action_setting,
                    ]);
                }
                // throw webhook send Exception
                catch (GuzzleException $ex) {
                    // Laravel facade Log not recognized
                    \Log::error($ex);
                    // show warning message
                    admin_warning(exmtrans('error.header'), exmtrans('error.webhooksend_failed'));
                }
                continue;
            }

            // return function if no user-targeted action is included
            if (!NotifyAction::isUserTarget($action_setting)) {
                continue;
            }


            $users = $this->uniqueUsers($users, $action_setting);
            foreach ($users as $user) {
                // send mail
                try {
                    NotifyService::executeNotifyAction($this, [
                        'mail_template' => $mail_template,
                        'prms' => array_merge(['user' => $user->toArray()], $prms),
                        'user' => $user,
                        'custom_value' => $custom_value,
                        'replaceOptions' => [
                            'workflow_action' => $workflow_action,
                            'workflow_value' => $workflow_value,
                        ],
                        'action_setting' => $action_setting,
                        'final_user' => $user->id() === $users->last()->id(),
                    ]);
                }
                // throw mailsend Exception
                catch (TransportExceptionInterface $ex) {
                    // Laravel facade Log not recognized
                    \Log::error($ex);
                    // show warning message
                    admin_warning(exmtrans('error.header'), exmtrans('error.mailsend_failed'));
                }
            }
        }
    }

    /**
     * check if notify workflow target data
     *
     * @param WorkflowAction $workflow_action
     * @param string $statusTo
     * @return boolean
     */
    public function isNotifyWorkflowTarget(WorkflowAction $workflow_action, $statusTo)
    {
        $filter_status_to = array_get($this->trigger_settings, 'filter_status_to');
        $filter_actions = array_get($this->trigger_settings, 'filter_actions');

        if (!is_nullorempty($filter_status_to)) {
            if (!is_array($filter_status_to)) {
                $filter_status_to = [$filter_status_to];
            }
            if (!in_array($statusTo, $filter_status_to)) {
                return false;
            }
        }

        if (!is_nullorempty($filter_actions)) {
            if (!is_array($filter_actions)) {
                $filter_actions = [$filter_actions];
            }
            if (!in_array($workflow_action->id, $filter_actions)) {
                return false;
            }
        }
        return true;
    }

    /**
     * check if notify target data
     *
     * @param CustomValue $custom_value
     * @param string $notify_trigger
     * @param string $notifySavedType
     * @return boolean
     */
    public function isNotifyTarget($custom_value, $notify_trigger, $notifySavedType = null)
    {
        if (array_get($this, 'notify_trigger') != $notify_trigger) {
            return false;
        }
        $custom_view_id = array_get($this, 'custom_view_id');
        if (isset($custom_view_id)) {
            $custom_view = CustomView::getEloquent($custom_view_id);
            if (isset($custom_view)) {
                $custom_table = $custom_value->custom_table;
                $query = $custom_table->getValueQuery();
                $table_name = getDBTableName($custom_table);
                // the view is kept for the request: the joins of the record checked before are not of this query
                $custom_view->resetSearchService();
                if ($notifySavedType === NotifySavedType::DELETE) {
                    return $custom_view->setValueFilters($query)->where("$table_name.id", $custom_value->id)->withTrashed()->exists();
                } else {
                    return $custom_view->setValueFilters($query)->where("$table_name.id", $custom_value->id)->exists();
                }
            }
        }
        return true;
    }

    /**
     * notify_create_update_user
     */

    // @phpstan-ignore-next-line
    public function notifyButtonClick($custom_value, $target_user_keys, $subject, $body, $attachments = [])
    {
        $custom_table = $custom_value->custom_table;
        $mail_send_log_table = CustomTable::getEloquent(SystemTableName::MAIL_SEND_LOG);
        $mail_template = $this->getMailTemplate();
        // only the files of this record (the dialog offers them)
        $attach_files = collect($attachments)->filter()->map(function ($uuid) use ($custom_value) {
            return File::where('uuid', $uuid)
                ->where('parent_type', $custom_value->custom_table->table_name)
                ->where('parent_id', $custom_value->id)
                ->first();
        })->filter();

        // loop action setting
        foreach ($this->action_settings as $action_setting) {
            // the body of the dialog is HTML for the mail and the page, the other actions have it as text
            $action_body = in_array(strval(array_get($action_setting, 'notify_action')), [NotifyAction::EMAIL, NotifyAction::SHOW_PAGE], true) ? $body : NotifyService::fromMailSource($body);
            if (NotifyAction::isChatMessage($action_setting)) {
                $users = NotifyTarget::getSelectedNotifyTargets($target_user_keys, $this, $custom_value);

                // send slack message
                try {
                    NotifyService::executeNotifyAction($this, [
                        'mail_template' => $mail_template,
                        'prms' => [
                            'notify' => $this,
                            'target_table' => $custom_table->table_view_name ?? null
                        ],
                        'custom_value' => $custom_value,
                        'subject' => $subject,
                        'body' => $action_body,
                        'mention_here' => $this->getMentionHere($action_setting),
                        'mention_users' => $this->getMentionUsers($users),
                        'chatwork_mentions' => $this->getChatworkMentions($users),
                        'is_chat' => true,
                        'action_setting' => $action_setting,
                    ]);
                }
                // throw webhook send Exception
                catch (GuzzleException $ex) {
                    // Laravel facade Log not recognized
                    \Log::error($ex);
                    // show warning message
                    admin_warning(exmtrans('error.header'), exmtrans('error.webhooksend_failed'));
                }
                continue;
            }

            // continue function if no user-targeted action is included
            if (!NotifyAction::isUserTarget($action_setting)) {
                continue;
            }

            // loop target users
            foreach ($target_user_keys as $target_user_key) {
                $user = NotifyTarget::getSelectedNotifyTarget($target_user_key, $this, $custom_value);
                if (!isset($user)) {
                    continue;
                }

                // if (!$this->approvalSendUser($mail_template, $custom_table, $custom_value, $user, false)) {
                //     continue;
                // }

                $prms = [
                'user' => $user,
                'notify' => $this,
                'target_table' => $custom_table->table_view_name ?? null
            ];

                // send mail
                try {
                    NotifyService::executeNotifyAction($this, [
                        'mail_template' => $mail_template,
                        'prms' => $prms,
                        'user' => $user,
                        'custom_value' => $custom_value,
                        'subject' => $subject,
                        'body' => $action_body,
                        'attach_files' => $attach_files,
                        'action_setting' => $action_setting,
                        'final_user' => $target_user_key === end($target_user_keys),
                    ]);
                }
                // throw mailsend Exception
                catch (TransportExceptionInterface $ex) {
                    // Laravel facade Log not recognized
                    \Log::error($ex);
                    // show warning message
                    admin_warning(exmtrans('error.header'), exmtrans('error.mailsend_failed'));
                }
            }
        }
    }

    /**
     * get notify target datalist
     */

    // @phpstan-ignore-next-line
    protected function getNotifyTargetDatalist()
    {
        // get target date number.
        $before_after_number = intval(array_get($this->trigger_settings, 'notify_beforeafter'));
        $notify_day = intval(array_get($this->trigger_settings, 'notify_day'));

        // calc target date
        $target_date = Carbon::today()->addDays($before_after_number * $notify_day * -1);
        $target_date_str = $target_date->format('Y-m-d');
        $table = $this->custom_table;
        $column = CustomColumn::getEloquent(array_get($this, 'trigger_settings.notify_target_column'));

        // get search service
        $query = $table->getValueQuery();
        if (isset($this->custom_view_id)) {
            $this->custom_view->setValueFilters($query);
            $service = $this->custom_view->getSearchService();
        } else {
            $service = new SearchService($table);
        }
        $service->setQuery($query);

        $datalist = $service->whereNotifySchedule($this, '=', $target_date_str, 'and', ['format' => GroupCondition::YMD])->get();

        return [$datalist, $table, $column];
    }

    /**
     * get notify target users
     *
     * @param CustomValue $custom_value target custom value
     * @param array $action_setting
     * @param CustomTable|null $custom_table
     * @return array|Collection
     */

    // @phpstan-ignore-next-line
    public function getNotifyTargetUsers($custom_value, array $action_setting, ?CustomTable $custom_table = null)
    {
        $notify_action_target = array_get($action_setting, 'notify_action_target');
        if (!isset($notify_action_target)) {
            return [];
        }

        // loop
        $values = collect([]);
        foreach (stringToArray($notify_action_target) as $notify_act) {
            $values_inner = NotifyTarget::getModels($this, $custom_value, $notify_act, $action_setting, $custom_table);
            foreach ($values_inner as $u) {
                // not the users of the AI workers (BYO AI): nobody reads what is sent to them
                if (\Exceedone\Exment\Services\AiAgent\AiAgentUsers::isTarget($u)) {
                    continue;
                }
                $values->push($u);
            }
        }

        return $values;
    }

    /**
     * get notify target users for workflow
     *
     * @param CustomValue $custom_value
     * @param array $action_setting
     * @param WorkflowAction $workflow_action
     * @param WorkflowValue $workflow_value
     * @param $statusTo
     * @return array|Collection
     */

    // @phpstan-ignore-next-line
    public function getNotifyTargetUsersWorkflow(CustomValue $custom_value, array $action_setting, WorkflowAction $workflow_action, WorkflowValue $workflow_value, $statusTo)
    {
        $notify_action_target = array_get($action_setting, 'notify_action_target');
        if (!isset($notify_action_target)) {
            return [];
        }

        // loop
        $values = collect();
        foreach (stringToArray($notify_action_target) as $notify_act) {
            $notifyTarget = NotifyTargetBase::make($notify_act, $this, $action_setting);
            if (!$notifyTarget) {
                continue;
            }

            $values_inner = $notifyTarget->getModelsWorkflow($custom_value, $workflow_action, $workflow_value, $statusTo);
            foreach ($values_inner as $u) {
                // not the users of the AI workers (BYO AI): their work is made as a run (AiAgentWorkflow)
                if (\Exceedone\Exment\Services\AiAgent\AiAgentUsers::isTarget($u)) {
                    continue;
                }
                $values->push($u);
            }
        }

        // Exment helper class not recognized
        $loginuser = \Exment::user();
        $values = $values->unique()->filter(function ($value) use ($loginuser) {
            if (is_nullorempty($loginuser)) {
                return true;
            }
            if ($this->isNotifyMyself()) {
                return true;
            }
            if ($loginuser->getUserId() != $value->getUserId()) {
                return true;
            }
            return false;
        });

        return $values;
    }


    /**
     * whether $user is target send user
     */

    // @phpstan-ignore-next-line
    protected function approvalSendUser($mail_template, $custom_table, $custom_value, NotifyTarget $user, $checkHistory = true, $action_setting = null, $last_mail_send_log_id = null)
    {
        // if $user is myself, return false
        // Exment helper class not recognized
        $loginuser = \Exment::user();
        if (!$this->isNotifyMyself()) {
            if ($checkHistory && !is_nullorempty($loginuser)) {
                // system alert: only the user who did it (another user with the same mail address still gets it, #1668)
                if (static::isPerUserAction($action_setting) && !is_nullorempty($user->id())) {
                    if (isMatchString($loginuser->getUserId(), $user->id())) {
                        return false;
                    }
                } elseif (isMatchString($loginuser->email, $user->email())) {
                    return false;
                }
            }
        }

        $mail_send_log_table = CustomTable::getEloquent(SystemTableName::MAIL_SEND_LOG);

        // if already send notify in the minutes of exment.notify_update_skip_minutes, continue.
        // 0 (the default): not checked, every save is told, as in 7.3
        $skip_mitutes = static::savedSkipMinutes();
        if ($checkHistory && $skip_mitutes > 0 && $custom_value && $mail_template) {
            $preloadKey = $this->sentHistoriesKey($mail_template, $custom_table, $custom_value);
            if (isset($this->sentHistories[$preloadKey]) && !is_nullorempty($user->id())) {
                // read for all the users at once (preloadSentHistories)
                $mail_send_histories = $this->sentHistories[$preloadKey][strval($user->id())] ?? [];
            } else {
                $index_user = CustomColumn::getEloquent('user', $mail_send_log_table)->getIndexQueryKey();
                $index_mail_template = CustomColumn::getEloquent('mail_template', $mail_send_log_table)->getIndexQueryKey();
                $mail_send_histories = getModelName(SystemTableName::MAIL_SEND_LOG)::where($index_user, $user->id())
                    ->where($index_mail_template, $mail_template->id)
                    ->where('parent_id', $custom_value->id)
                    ->where('parent_type', $custom_table->table_name)
                    // only the mail sent before this notify
                    ->when(isset($last_mail_send_log_id), function ($query) use ($last_mail_send_log_id) {
                        $query->where('id', '<=', $last_mail_send_log_id);
                    })
                    ->get()
                ;
            }

            foreach ($mail_send_histories as $mail_send_log) {
                // If user were sending within the minutes, false
                $send_datetime = (new Carbon($mail_send_log->getValue('send_datetime')))
                    ->addMinutes($skip_mitutes);
                $now = Carbon::now();
                if ($send_datetime->gt($now)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The mail send logs of this notification for each user, read once for all the users that
     * get it (the same query as approvalSendUser, with all their ids), ISS02906.
     *
     * @var array<string, array<string, array<int, mixed>>>
     */
    protected $sentHistories = [];

    /**
     * @param mixed $mail_template
     * @param mixed $custom_table
     * @param mixed $custom_value
     * @param iterable<mixed> $users
     * @param int|null $last_mail_send_log_id only the mail sent before this notify
     */
    protected function preloadSentHistories($mail_template, $custom_table, $custom_value, $users, $last_mail_send_log_id = null): void
    {
        if (!$custom_value || !$mail_template || !$custom_table || static::savedSkipMinutes() <= 0) {
            return;
        }
        $ids = [];
        foreach ($users as $user) {
            if ($user instanceof NotifyTarget && !is_nullorempty($user->id())) {
                $ids[] = $user->id();
            }
        }
        if (count($ids) === 0) {
            return;
        }

        $mail_send_log_table = CustomTable::getEloquent(SystemTableName::MAIL_SEND_LOG);
        $index_user = CustomColumn::getEloquent('user', $mail_send_log_table)->getIndexQueryKey();
        $index_mail_template = CustomColumn::getEloquent('mail_template', $mail_send_log_table)->getIndexQueryKey();

        $byUser = [];
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            $logs = getModelName(SystemTableName::MAIL_SEND_LOG)::whereIn($index_user, $chunk)
                ->where($index_mail_template, $mail_template->id)
                ->where('parent_id', $custom_value->id)
                ->where('parent_type', $custom_table->table_name)
                // only the mail sent before this notify
                ->when(isset($last_mail_send_log_id), function ($query) use ($last_mail_send_log_id) {
                    $query->where('id', '<=', $last_mail_send_log_id);
                })
                ->get();
            foreach ($logs as $log) {
                $byUser[strval(array_get($log, 'value.user'))][] = $log;
            }
        }
        $this->sentHistories[$this->sentHistoriesKey($mail_template, $custom_table, $custom_value)] = $byUser;
    }

    /**
     * The minutes a notification of a saved record is not sent again to the same user for the same
     * record (exment.notify_update_skip_minutes, EXMENT_NOTIFY_SAVED_SKIP_MINUTES of .env). 0 or
     * less: not checked.
     *
     * Not exment.notify_saved_skip_minutes: the config/exment.php copied to every site has it with
     * the default 5 written in, which would win over the package and keep the check on.
     *
     * Until 8.0 the mail sent log had no record (MailChannel gave parent_id and parent_type to
     * setValue(), which drops them), so this check never stopped a mail: every save was told. When
     * the log got its record, the "updated" notification within 5 minutes of the "created" one (and
     * of the update before) was no longer sent, so it is off unless a site sets the minutes.
     */
    public static function savedSkipMinutes(): int
    {
        // (int): read from .env as a string, which Carbon 3 refuses
        return (int) config('exment.notify_update_skip_minutes', 0);
    }

    /**
     * @param mixed $mail_template
     * @param mixed $custom_table
     * @param mixed $custom_value
     */
    protected function sentHistoriesKey($mail_template, $custom_table, $custom_value): string
    {
        return implode(':', [$mail_template->id ?? '', $custom_table->table_name ?? '', $custom_value->id ?? '']);
    }

    /**
     * Whether skip notify myself
     *
     * @return bool
     */
    protected function isNotifyMyself(): bool
    {
        // only CREATE_UPDATE_DATA and WORKFLOW
        if (!in_array($this->notify_trigger, [NotifyTrigger::CREATE_UPDATE_DATA, NotifyTrigger::WORKFLOW])) {
            return true;
        }
        return boolval($this->getTriggerSetting('notify_myself') ?? false);
    }

    /**
     * Unique users. unique key is mail address.
     * For the system alert, the key is the user: each user has the alert on the screen, even when some users
     * have the same mail address (#1668).
     *
     * @param array|Collection $users
     * @param array<mixed>|null $action_setting
     * @return Collection
     */

    // @phpstan-ignore-next-line
    protected function uniqueUsers($users, $action_setting = null): Collection
    {
        $perUser = static::isPerUserAction($action_setting);
        return collect($users)->unique(function ($user) use ($perUser) {
            if ($perUser && $user instanceof NotifyTarget && !is_nullorempty($user->id())) {
                return 'user:' . $user->id();
            }
            return NotifyService::getAddress($user);
        })->filter();
    }

    /**
     * Whether the action is sent to each user, not to each mail address (the system alert).
     *
     * @param array<mixed>|string|null $action_setting
     * @return bool
     */
    protected static function isPerUserAction($action_setting): bool
    {
        if (is_nullorempty($action_setting)) {
            return false;
        }
        $notify_action = is_array($action_setting) ? array_get($action_setting, 'notify_action') : $action_setting;
        return isMatchString($notify_action, NotifyAction::SHOW_PAGE);
    }

    protected static function boot()
    {
        parent::boot();

        static::saving(function ($model) {
            // set custom_table_id because cannot null.
            if (is_null(array_get($model->attributes, 'custom_table_id'))) {
                $model->attributes['custom_table_id'] = 0;
            }

            // the secret of a JSON webhook is kept encrypted (ISS02912), as the token of Chatwork
            $action_settings = $model->action_settings;
            if (is_array($action_settings)) {
                $changed = false;
                foreach ($action_settings as $index => $action_setting) {
                    // the API token of a Chatwork notification, kept encrypted too
                    if (is_array($action_setting) && !is_nullorempty($action_setting['chatwork_api_token'] ?? null)) {
                        $encrypted = \Exceedone\Exment\Services\Chatwork\Chatwork::encryptToken(strval($action_setting['chatwork_api_token']));
                        if ($encrypted !== $action_setting['chatwork_api_token']) {
                            $action_settings[$index]['chatwork_api_token'] = $encrypted;
                            $changed = true;
                        }
                    }
                    if (!is_array($action_setting) || is_nullorempty($action_setting['webhook_secret'] ?? null)) {
                        continue;
                    }
                    $encrypted = \Exceedone\Exment\Services\Notify\JsonWebhook::encryptSecret(strval($action_setting['webhook_secret']));
                    if ($encrypted !== $action_setting['webhook_secret']) {
                        $action_settings[$index]['webhook_secret'] = $encrypted;
                        $changed = true;
                    }
                }
                if ($changed) {
                    $model->action_settings = $action_settings;
                }
            }
        });
    }


    // @phpstan-ignore-next-line
    protected function getNotifyTargetValue($custom_value, $column)
    {
        $item = $column->column_item
        ->options([
            'view_pivot_column' => $this->getTriggerSetting('view_pivot_column_id'),
            'view_pivot_table' => $this->getTriggerSetting('view_pivot_table_id'),
        ]);

        return $item->setCustomValue($custom_value)->value();
    }
}
