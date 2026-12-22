<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\CustomOperation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyTarget;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\RelationTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Enums\MailBodyType;
use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\CustomOperationType;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SearchType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\PluginEventTrigger;
use Exceedone\Exment\Enums\WorkflowType;
use Exceedone\Exment\Form\Widgets\ModalForm;
use Exceedone\Exment\Notifications;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Enums\NotifyActionTarget;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Notify dialog, send mail etc.
 */
class NotifyService
{
    /** @var Notify */
    protected $notify;

    /** @var mixed */
    protected $targetid;

    /** @var CustomTable|null */
    protected $custom_table;

    /** @var CustomValue|null */
    protected $custom_value;

    /**
     * @param Notify $notify
     * @param mixed $targetid
     * @param mixed $tableKey
     * @param mixed $id
     */
    public function __construct(Notify $notify, $targetid, $tableKey, $id)
    {
        $this->notify = $notify;
        $this->targetid = $targetid;

        $this->custom_table = CustomTable::getEloquent($tableKey);
        $this->custom_value = isset($this->custom_table) ? $this->custom_table->getValueModel($id) : null;
    }

    /**
     * Get dialog form for send mail
     *
     * @return ModalForm|false
     */
    public function getNotifyDialogForm()
    {
        // get target users
        $values = collect();
        foreach ($this->notify->action_settings as $action_setting) {
            $values = $values->merge($this->notify->getNotifyTargetUsers($this->custom_value, $action_setting));
        }

        if (!$this->hasNotifyUserByButton($values)) {
            return false;
        }

        // if only one data, get form for detail
        if (count($values) <= 1) {
            return $this->getSendForm($values);
        }

        // create form fields
        $tableKey = $this->custom_table->table_name;
        $id = $this->custom_value->id;

        $form = new ModalForm();
        $form->disableReset();
        $form->disableSubmit();
        $form->modalAttribute('id', 'data_notify_modal');
        $form->modalHeader(exmtrans('custom_value.sendmail.title'));
        $form->action(admin_urls('data', $tableKey, $id, 'sendTargetUsers'));

        // progress tracker
        $form->progressTracker()->options($this->getProgressInfo(true));

        $options = [];
        foreach ($values as $value) {
            $options[$value->notifyKey()] = $value->getLabel();
        }

        // select target users
        $form->listbox('target_users', exmtrans('custom_value.sendmail.mail_to'))
            ->options($options)
            ->required()
            ->help(exmtrans('common.bootstrap_duallistbox_container.help'))
            ->settings(['nonSelectedListLabel' => exmtrans('common.bootstrap_duallistbox_container.nonSelectedListLabel'), 'selectedListLabel' => exmtrans('common.bootstrap_duallistbox_container.selectedListLabel')])
            ->setWidth(9, 2);

        $form->hidden('mail_template_id')->default($this->targetid);

        return $form;
    }

    /**
     *
     *
     * @param array|\Illuminate\Support\Collection $target_users
     * @return ModalForm
     */
    // @phpstan-ignore-next-line
    public function getNotifyDialogFormMultiple($target_users)
    {
        $users = [];
        foreach ($target_users as $target_user) {
            // get definition target users
            if (!is_null($user = NotifyTarget::getSelectedNotifyTarget($target_user, $this->notify, $this->custom_value))) {
                $users[] = $user;
            }
        }

        // @phpstan-ignore-next-line
        return $this->getSendForm($users, true);
    }

    /**
     * Get Send Form. if only one user, Replace format.
     *
     * @param $notifyTargets
     * @param $isFlow
     * @return ModalForm|false
     */
    // @phpstan-ignore-next-line
    protected function getSendForm($notifyTargets, $isFlow = false)
    {
        $tableKey = $this->custom_table->table_name;
        $id = $this->custom_value->id;

        $mail_template = $this->notify->getMailTemplate();
        if (!isset($mail_template)) {
            abort(404);
        }

        $notifyTargets = collect($notifyTargets);
        if (!$this->hasNotifyUserByButton($notifyTargets)) {
            return false;
        }

        $replace = $notifyTargets->count() == 1;
        $mail_subject = array_get($mail_template->value, 'mail_subject');
        $mail_body = $mail_template->getJoinedBody();

        $notifyTarget = $this->getNotifyTargetLabel($notifyTargets);

        $notifyTargetJson = json_encode($notifyTargets->map(function ($notifyTarget) {
            return $notifyTarget->notifyKey();
        })->toArray());

        if ($replace) {
            $mail_subject = replaceTextFromFormat($mail_subject, $this->custom_value);
            $mail_body = replaceTextFromFormat($mail_body, $this->custom_value, [
                'escapeValueCallback' => static::isHtmlMail() ? [static::class, 'toMailSource'] : null,
            ]);
        }

        // create form fields
        $form = new ModalForm();
        $form->disableReset();
        $form->disableSubmit();
        $form->modalAttribute('id', 'data_notify_modal');
        $form->modalHeader(exmtrans('custom_value.sendmail.title'));
        $form->action(admin_urls('data', $tableKey, $this->custom_value->id, 'sendMail'));

        if ($isFlow) {
            // progress tracker
            $form->progressTracker()->options($this->getProgressInfo(false));
        }

        $form->display(exmtrans('custom_value.sendmail.mail_to'))->default($notifyTarget);
        $form->hidden('target_users')->default($notifyTargetJson);

        $form->text('mail_title', exmtrans('custom_value.sendmail.mail_title'))
            ->default($mail_subject)
            ->required();

        $form->textarea('mail_message', exmtrans('custom_value.sendmail.mail_message'))
            // the views do not encode "&lt;" again (Blade::withoutDoubleEncoding()): it would be "<" in the box
            ->default(static::isHtmlMail() ? str_replace('&', '&amp;', strval($mail_body)) : $mail_body)
            ->required()
            ->rows(10);

        $options = ExmentFile::where('parent_type', $tableKey)
            ->where('parent_id', $id)->get()->pluck('filename', 'uuid');

        if (collect($this->notify->action_settings)->contains(function ($notify_action) {
            return isMatchString(array_get($notify_action, 'notify_action'), NotifyAction::EMAIL);
        })) {
            $form->multipleSelect('mail_attachment', exmtrans('custom_value.sendmail.attachment'))
                ->options($options);
        }

        $form->textarea('send_error_message', exmtrans('custom_value.sendmail.send_error_message'))
            ->attribute(['readonly' => true, 'placeholder' => ''])
            ->rows(1)
            ->addElementClass('send_error_message');

        $form->hidden('mail_key_name')->default(array_get($mail_template->value, 'mail_key_name'));
        $form->hidden('mail_template_id')->default($this->targetid);

        $form->setWidth(8, 3);

        return $form;
    }

    /**
     * send notify mail
     *
     * @param $custom_table
     * @return \Symfony\Component\HttpFoundation\Response
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    // @phpstan-ignore-next-line
    public function sendNotifyMail($custom_table)
    {
        $request = request();

        $title = $request->get('mail_title');
        $message = $request->get('mail_message');
        $attachments = $request->get('mail_attachment');
        $mail_key_name = $request->get('mail_key_name');
        $mail_template_id = $request->get('mail_template_id');

        // get target users
        $target_user_keys = json_decode_ex($request->get('target_users'), true);

        if (!isset($mail_key_name) || !isset($mail_template_id)) {
            abort(404);
        }

        $errors = [];

        if (isset($title) && isset($message)) {
            // The subject and the body are typed by the user and are filled with
            // values when they are sent. Only the ${...} words of the mail template
            // are filled; a word the user adds (${system:...}, ${notify:...}, ...)
            // stays as it was typed.
            $mail_template = $this->notify->getMailTemplate();
            $allowed = static::getReplaceWords(isset($mail_template)
                ? (array_get($mail_template->value, 'mail_subject') . "\n" . $mail_template->getJoinedBody())
                : '');
            $title = static::keepOnlyReplaceWords(str_replace("\x00", '', (string)$title), $allowed);
            $message = static::keepOnlyReplaceWords(str_replace("\x00", '', (string)$message), $allowed);

            try {
                $this->notify->notifyButtonClick($this->custom_value, $target_user_keys, $title, $message, $attachments);
            } catch (TransportExceptionInterface $ex) {
                return getAjaxResponse([
                    'result'  => false,
                    'errors' => ['send_error_message' => ['type' => 'input',
                        'message' => exmtrans('error.mailsend_failed')
                    ]],
                ]);
            } catch (\Exception $ex) {
                \Log::error($ex);
                return getAjaxResponse([
                    'result'  => false,
                    'errors' => ['send_error_message' => ['type' => 'input',
                        'message' => exmtrans('error.mailsend_failed')
                    ]],
                ]);
            }
            return getAjaxResponse([
                'result'  => true,
                'toastr' => exmtrans('custom_value.sendmail.message.send_succeeded'),
            ]);
        } else {
            return getAjaxResponse([
                'result'  => false,
                'errors' => ['send_error_message' => ['type' => 'input',
                    'message' => exmtrans('custom_value.sendmail.message.empty_error')]],
            ]);
        }
    }


    /**
     * has notify User By Button action
     *
     * @param \Illuminate\Support\Collection $values
     * @return boolean
     */
    // @phpstan-ignore-next-line
    protected function hasNotifyUserByButton(\Illuminate\Support\Collection $values): bool
    {
        // Exists user, return true
        if ($values->count() > 0) {
            return true;
        }

        // contains webhook, return true.
        if (collect($this->notify->action_settings)->contains(function ($action_setting) {
            return NotifyAction::isChatMessage($action_setting);
        })) {
            return true;
        }

        return false;
    }


    /**
     * get notify target label
     *
     * @param \Illuminate\Support\Collection $notifyTargets
     * @return string
     */
    // @phpstan-ignore-next-line
    protected function getNotifyTargetLabel(\Illuminate\Support\Collection $notifyTargets): string
    {
        $targets = clone $notifyTargets;
        $targets = $targets->map(function ($notifyTarget) {
            return $notifyTarget->getLabel();
        });

        // contains webhook, Append label.
        if (collect($this->notify->action_settings)->contains(function ($action_setting) {
            return isMatchString(NotifyAction::SLACK, array_get($action_setting, 'notify_action'));
        })) {
            $targets->push(exmtrans('notify.notify_action_options.slack'));
        }
        if (collect($this->notify->action_settings)->contains(function ($action_setting) {
            return isMatchString(NotifyAction::MICROSOFT_TEAMS, array_get($action_setting, 'notify_action'));
        })) {
            $targets->push(exmtrans('notify.notify_action_options.microsoft_teams'));
        }
        if (count(array_filter((array)$this->notify->action_settings, function ($action_setting) {
            return isMatchString(NotifyAction::WEBHOOK, array_get($action_setting, 'notify_action'));
        })) > 0) {
            $targets->push(exmtrans('notify.notify_action_options.webhook'));
        }
        if (count(array_filter((array)$this->notify->action_settings, function ($action_setting) {
            return isMatchString(NotifyAction::CHATWORK, array_get($action_setting, 'notify_action'));
        })) > 0) {
            $targets->push(exmtrans('notify.notify_action_options.chatwork'));
        }

        return $targets->implode(exmtrans("common.separate_word"));
    }



    /**
     * Execute Notify test
     *
     * @param array<mixed> $params
     * @return Notifications\SenderBase
     */
    public static function executeTestNotify($params = []): Notifications\SenderBase
    {
        $params = array_merge(
            [
                'to' => null,
                'type' => 'mail',
                'subject' => 'Exment TestMail',
                'body' => 'Exment TestMail'
            ],
            $params
        );
        $to = $params['to'];
        $type = $params['type'];
        $subject = $params['subject'];
        $body = $params['body'];


        // send mail
        try {
            $sender = Notifications\MailSender::make(null, $to);
            $sender->subject($subject)
                ->body($body)
                ->send();

            return $sender;
        }
        // throw mailsend Exception
        catch (TransportExceptionInterface $ex) {
            throw $ex;
        }
    }

    /**
     * Execute Notify action
     *
     * @param Notify $notify
     * @param array $params
     * @return void
     */
    // @phpstan-ignore-next-line
    public static function executeNotifyAction($notify, $params = [])
    {
        $params = array_merge(
            [
                'mail_template' => null,
                'custom_value' => null,
                'custom_table' => null,
                'subject' => null,
                'body' => null,
                'is_chat' => false,
                'mention_here' => false,
                'mention_users' => [],
                'action_setting' => null,
            ],
            $params
        );
        $params['notify'] = $notify;
        $custom_value = $params['custom_value'];
        $custom_table = isset($params['custom_table']) ? $params['custom_table'] : $custom_value->custom_table;

        Plugin::pluginExecuteEvent(PluginEventTrigger::NOTIFY_EXECUTING, $custom_table, [
            'custom_table' => $custom_table,
            'custom_value' => $custom_value,
            'notify' => $notify,
        ]);

        // get loop data for action_setting
        if (!isset($params['action_setting'])) {
            $action_settings = array_get($notify, 'action_settings', []);
        } else {
            $action_settings = [$params['action_setting']];
        }

        // get notify actions
        foreach ($action_settings as $action_setting) {
            $notify_action = array_get($action_setting, 'notify_action');
            if (is_nullorempty($notify_action)) {
                continue;
            }

            if (NotifyAction::isChatMessage($notify_action) != $params['is_chat']) {
                continue;
            }

            switch ($notify_action) {
                case NotifyAction::EMAIL:
                    static::notifyMail($params);
                    break;

                case NotifyAction::SHOW_PAGE:
                    static::notifyNavbar($params);
                    break;

                case NotifyAction::SLACK:
                    $params['webhook_url'] = array_get($action_setting, 'webhook_url');
                    static::notifySlack($params);
                    break;

                case NotifyAction::MICROSOFT_TEAMS:
                    $params['webhook_url'] = array_get($action_setting, 'webhook_url');
                    static::notifyTeams($params);
                    break;

                case NotifyAction::LINE:
                    $params['flex_template_id'] = array_get($action_setting, 'flex_template_id');
                    static::notifyLine($params);
                    break;

                case NotifyAction::TEAMS_PERSONAL:
                    static::notifyTeamsPersonal($params);
                    break;

                case NotifyAction::WEBHOOK:
                    static::notifyJsonWebhook($params, (array)$action_setting);
                    break;

                case NotifyAction::LINE_WORKS:
                    static::notifyLineWorks($params, (array)$action_setting);
                    break;

                case NotifyAction::LINE_WORKS_PERSONAL:
                    static::notifyLineWorksPersonal($params);
                    break;

                case NotifyAction::CHATWORK:
                    static::notifyChatwork($params, (array)$action_setting);
                    break;
            }
            // call notified trigger operations
            //CustomOperation::operationExecuteEvent(CustomOperationType::NOTIFIED, $custom_value, true);
        }

        Plugin::pluginExecuteEvent(PluginEventTrigger::NOTIFY_EXECUTED, $custom_table, [
            'custom_table' => $custom_table,
            'custom_value' => $custom_value,
            'notify' => $notify,
        ]);
    }

    /**
     * A person's Teams chat through the Teams workflow (ISS02863): the subject and the body of the
     * mail template, in the language of the person, with the link to the data. Nothing while the
     * feature is not used, without the address of the workflow, or without the mail address.
     *
     * @param array<string, mixed> $params
     * @return Notifications\TeamsWorkflowSender|null
     */
    public static function notifyTeamsPersonal(array $params = [])
    {
        if (!Features::enabled(Features::TEAMS_NOTIFY) || is_nullorempty(\Exceedone\Exment\Model\System::system_teams_workflow_url())) {
            return null;
        }
        $params = array_merge([
            'mail_template' => null,
            'prms' => [],
            'user' => null,
            'custom_value' => null,
            'subject' => null,
            'body' => null,
            'replaceOptions' => [],
            // the link of the card; the data when not given (a plugin gives the page of its own)
            'url' => null,
        ], $params);
        $user = $params['user'];
        $email = $user instanceof CustomValue ? $user->getValue('email') : null;
        if (is_nullorempty($email)) {
            return null;
        }

        $locale = UserLocale::forUser($user) ?? UserLocale::siteDefault();
        return UserLocale::runAs($user, function () use ($params, $email, $locale) {
            static::replaceSubjectBody($params);
            $subject = static::replaceWord($params['subject'], $params['custom_value'], $params['prms'], $params['replaceOptions']);
            $body = static::replaceWord($params['body'], $params['custom_value'], $params['prms'], $params['replaceOptions']);
            $custom_value = $params['custom_value'];
            $login = \Exment::user();
            $sender = Notifications\TeamsWorkflowSender::make($email, strval($subject), strval($body), [
                'url' => $params['url'] ?? (isset($custom_value) ? $custom_value->getUrl() : null),
                'sender' => isset($login) && isset($login->base_user) ? strval($login->base_user->getLabel()) : strval(\Exceedone\Exment\Model\System::site_name()),
                'locale' => $locale,
            ]);
            $sender->send();
            return $sender;
        });
    }

    /**
     * A message of the LINE WORKS bot to a channel (ISS00114): the subject and the body of the mail
     * template, with the link to the data. Nothing while the feature or the app is not set, or
     * without the id of the channel.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $action_setting
     */
    public static function notifyLineWorks(array $params, array $action_setting): ?\Exceedone\Exment\Jobs\LineWorksSendJob
    {
        $channel = trim(strval(array_get($action_setting, 'lineworks_channel_id')));
        if ($channel === '' || !\Exceedone\Exment\Services\LineWorks\LineWorks::enabled()) {
            return null;
        }
        $params = array_merge([
            'notify' => null, 'mail_template' => null, 'prms' => [], 'custom_value' => null,
            'subject' => null, 'body' => null, 'replaceOptions' => [], 'url' => null,
        ], $params);
        static::replaceSubjectBody($params);
        $subject = static::replaceWord($params['subject'], $params['custom_value'], $params['prms'], $params['replaceOptions']);
        $body = static::replaceWord($params['body'], $params['custom_value'], $params['prms'], $params['replaceOptions']);
        $custom_value = $params['custom_value'];
        $url = $params['url'] ?? ($custom_value instanceof CustomValue ? $custom_value->getUrl() : null);
        return \Exceedone\Exment\Services\LineWorks\LineWorks::send(
            \Exceedone\Exment\Services\LineWorks\LineWorks::toChannel($channel),
            \Exceedone\Exment\Services\LineWorks\LineWorks::content(strval($subject), strval($body), is_null($url) ? null : strval($url)),
            $params['notify'] instanceof Notify ? $params['notify'] : null
        );
    }

    /**
     * A message to a Chatwork room: the subject and the body of the mail template in an [info]
     * box, with the link to the data and a mention of the users notified who have a Chatwork
     * account id. The token of the notification, else the one of the site. Nothing while the
     * feature is off, or without the id of the room.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $action_setting
     */
    public static function notifyChatwork(array $params, array $action_setting): ?\Exceedone\Exment\Jobs\ChatworkSendJob
    {
        $room = trim(strval(array_get($action_setting, 'chatwork_room_id')));
        if ($room === '' || !\Exceedone\Exment\Services\Chatwork\Chatwork::featureEnabled()) {
            return null;
        }
        $params = array_merge([
            'notify' => null, 'mail_template' => null, 'prms' => [], 'custom_value' => null,
            'subject' => null, 'body' => null, 'replaceOptions' => [], 'url' => null,
            'chatwork_mentions' => [],
        ], $params);
        static::replaceSubjectBody($params);
        $subject = static::replaceWord($params['subject'], $params['custom_value'], $params['prms'], $params['replaceOptions']);
        $body = static::replaceWord($params['body'], $params['custom_value'], $params['prms'], $params['replaceOptions']);
        $custom_value = $params['custom_value'];
        $url = $params['url'] ?? ($custom_value instanceof CustomValue ? $custom_value->getUrl() : null);
        $message = \Exceedone\Exment\Services\Chatwork\Chatwork::message(
            strval($subject),
            strval($body),
            is_null($url) ? null : strval($url),
            (array)$params['chatwork_mentions']
        );
        $token = array_get($action_setting, 'chatwork_api_token');
        return \Exceedone\Exment\Services\Chatwork\Chatwork::send(
            $room,
            $message,
            is_nullorempty($token) ? null : strval($token),
            $params['notify'] instanceof Notify ? $params['notify'] : null
        );
    }

    /**
     * A message of the LINE WORKS bot to a person (ISS00114), in the language of the person: the
     * LINE WORKS id of the user (the column of the system setting, the mail address by default).
     *
     * @param array<string, mixed> $params
     */
    public static function notifyLineWorksPersonal(array $params = []): ?\Exceedone\Exment\Jobs\LineWorksSendJob
    {
        if (!\Exceedone\Exment\Services\LineWorks\LineWorks::enabled()) {
            return null;
        }
        $params = array_merge([
            'notify' => null, 'mail_template' => null, 'prms' => [], 'user' => null, 'custom_value' => null,
            'subject' => null, 'body' => null, 'replaceOptions' => [], 'url' => null,
        ], $params);
        $user = $params['user'];
        $userId = \Exceedone\Exment\Services\LineWorks\LineWorks::userIdOf($user instanceof CustomValue ? $user : null);
        if (!isset($userId)) {
            return null;
        }
        return UserLocale::runAs($user, function () use ($params, $userId) {
            static::replaceSubjectBody($params);
            $subject = static::replaceWord($params['subject'], $params['custom_value'], $params['prms'], $params['replaceOptions']);
            $body = static::replaceWord($params['body'], $params['custom_value'], $params['prms'], $params['replaceOptions']);
            $custom_value = $params['custom_value'];
            $url = $params['url'] ?? ($custom_value instanceof CustomValue ? $custom_value->getUrl() : null);
            return \Exceedone\Exment\Services\LineWorks\LineWorks::send(
                \Exceedone\Exment\Services\LineWorks\LineWorks::toUser($userId),
                \Exceedone\Exment\Services\LineWorks\LineWorks::content(strval($subject), strval($body), is_null($url) ? null : strval($url)),
                $params['notify'] instanceof Notify ? $params['notify'] : null
            );
        });
    }

    /**
     * @param array<string, mixed> $params
     * @return void
     */
    public static function notifyLine(array $params = [])
    {
        $user = array_get($params, 'user');
        if (is_nullorempty($user)) {
            return;
        }

        $userId = $user->getUserId();
        if (is_nullorempty($userId)) {
            return;
        }
        $lineUserId = \Exceedone\Exment\Model\LineAccountLink::where('user_id', $userId)->value('line_user_id');
        // a target such as "created user" is read with trashed users, but a deleted user keeps its LINE link
        if (is_nullorempty($lineUserId) || !\Exceedone\Exment\Services\Line\LineActingUser::userExists((int) $userId)) {
            return;
        }

        $custom_value = array_get($params, 'custom_value');

        $logContext = [
            'user_id'     => $userId,
            'line_user_id' => $lineUserId,
            'parent_id'   => isset($custom_value) ? $custom_value->id : null,
            'parent_type' => isset($custom_value) ? $custom_value->custom_table->table_name : null,
            'save_body'   => !boolval(array_get($params, 'disableHistoryBody', false)),
        ];

        $dedupeMinutes = (int) config('exment.line.dedupe_minutes', 0);
        $notify = array_get($params, 'notify');
        if ($dedupeMinutes > 0
            && isset($custom_value)
            && !is_nullorempty($notify)
            && $notify->notify_trigger == NotifyTrigger::TIME
            && \Exceedone\Exment\Services\Line\LineSendLogger::recentlySent(
                (int) $userId,
                $custom_value->id,
                $custom_value->custom_table->table_name,
                $dedupeMinutes
            )
        ) {
            \Log::info('LINE reminder skipped by dedupe', [
                'user_id' => $userId,
                'parent_id' => $custom_value->id,
                'parent_type' => $custom_value->custom_table->table_name,
            ]);
            return;
        }

        $flexTemplateId = array_get($params, 'flex_template_id');
        if (!is_nullorempty($flexTemplateId) && isset($custom_value)) {
            // skip only the permission scope: a deleted template stays in the trash and must fall back to text
            $tmpl = getModelName('line_flex_template')::withoutGlobalScope(\Exceedone\Exment\Model\CustomValueModelScope::class)->find($flexTemplateId);
            if ($tmpl) {
                $prms = array_get($params, 'prms', []);
                $replaceOptions = array_get($params, 'replaceOptions', []);
                $title = trim((string) static::replaceWord((string) $tmpl->getValue('title'), $custom_value, $prms, $replaceOptions));
                if ($title === '') {
                    $title = (string) $custom_value->getLabel();
                }

                $rows = [];

                $manualItems = \Exceedone\Exment\Services\Line\LineFlexBuilder::parseBodyItems((string) $tmpl->getValue('body_items'));
                if (!empty($manualItems)) {
                    foreach ($manualItems as $item) {
                        $value = trim((string) static::replaceWord($item['format'], $custom_value, $prms, $replaceOptions));
                        if ($value === '') {
                            continue;
                        }
                        $rows[] = ['label' => $item['label'], 'value' => $value];
                    }
                } elseif (!is_nullorempty(array_get($replaceOptions, 'workflow_action'))) {
                    foreach (\Exceedone\Exment\Services\Line\LineFlexBuilder::workflowDetailFormats() as [$labelKey, $format]) {
                        $value = trim((string) static::replaceWord($format, $custom_value, $prms, $replaceOptions));
                        if ($value === '') {
                            continue;
                        }
                        $rows[] = ['label' => exmtrans($labelKey), 'value' => $value];
                    }
                }

                $tableKey = $custom_value->custom_table->table_name;
                $recipientUser = getModelName(\Exceedone\Exment\Enums\SystemTableName::USER)::find($userId);
                $buttons = [];
                foreach ($custom_value->getWorkflowActions(false, false) as $wfAction) {
                    if (!$recipientUser || !$wfAction->hasAuthority($custom_value, $recipientUser)) {
                        continue;
                    }
                    if ($wfAction->comment_type === \Exceedone\Exment\Enums\WorkflowCommentType::REQUIRED) {
                        continue;
                    }
                    // LINE refuses these taps (LineWorkflowAction::rejectReason), so do not offer them
                    if (\Exceedone\Exment\Model\WorkflowValue::isAlreadyExecuted($wfAction->id, $custom_value, $recipientUser)
                        || \Exceedone\Exment\Services\Line\LineWorkflowAction::nextStepNeedsSelection($wfAction, $custom_value)) {
                        continue;
                    }
                    $buttons[] = [
                        'label' => $wfAction->action_name,
                        'data'  => \Exceedone\Exment\Services\Line\LineFlexBuilder::postbackData($tableKey, $custom_value->id, $wfAction->id),
                    ];
                }

                $detailUrl = $custom_value->getUrl(['tag' => false, 'modal' => false, 'record_url' => true]);
                if (is_string($detailUrl) && preg_match('#^https://#i', $detailUrl)) {
                    $buttons[] = [
                        'label' => exmtrans('notify.line_show_detail'),
                        'uri'   => $detailUrl,
                    ];
                }

                $bubble = \Exceedone\Exment\Services\Line\LineFlexBuilder::buildBubble($title, $rows, $buttons);
                $message = \Exceedone\Exment\Services\Line\LineMessagingClient::flex($title, $bubble);
                \Exceedone\Exment\Jobs\LineSendJob::dispatchAfterResponse($lineUserId, [$message], array_merge($logContext, [
                    'message_type'     => \Exceedone\Exment\Services\Line\LineSendLogger::TYPE_FLEX,
                    'flex_template_id' => $flexTemplateId,
                    'subject'          => $title,
                ]));
                return;
            }
        }

        static::replaceSubjectBody($params);

        $subject = static::replaceWord(
            array_get($params, 'subject'),
            array_get($params, 'custom_value'),
            array_get($params, 'prms', []),
            array_get($params, 'replaceOptions', [])
        );
        $body = static::replaceWord(
            array_get($params, 'body'),
            array_get($params, 'custom_value'),
            array_get($params, 'prms', []),
            array_get($params, 'replaceOptions', [])
        );

        Notifications\LineSender::make($lineUserId, $subject, $body, $logContext)->send();
    }

    /**
     * Notify email
     *
     * @param array $params
     * @return Notifications\SenderBase
     */
    // @phpstan-ignore-next-line
    public static function notifyMail(array $params = [])
    {
        $params = array_merge(
            [
                'mail_template' => null,
                'prms' => [],
                'user' => null,
                'custom_value' => null,
                'subject' => null,
                'body' => null,
                'to' => null,
                'cc' => [],
                'bcc' => [],
                'attach_files' => null,
                'disableHistoryBody' => false,
                'replaceOptions' => [],
                'final_user' => false,
            ],
            $params
        );
        static::replaceSubjectBody($params);

        // send mail
        try {
            $sender = Notifications\MailSender::make($params['mail_template'], $params['user'] ?? $params['to']);
            if (boolval($params['disableHistoryBody'])) {
                $sender->disableHistoryBody();
            }

            $sender->prms($params['prms'])
                ->user($params['user'])
                ->to($params['to'])
                ->custom_value($params['custom_value'])
                ->subject($params['subject'])
                ->body($params['body'])
                ->cc($params['cc'])
                ->bcc($params['bcc'])
                ->attachments($params['attach_files'])
                ->replaceOptions($params['replaceOptions'])
                ->finalUser($params['final_user'])
                ->send();

            return $sender;
        }
        // throw mailsend Exception
        catch (TransportExceptionInterface $ex) {
            throw $ex;
        }
    }


    /**
     * Notify navbar
     *
     * @param array $params
     * @return Notifications\SenderBase
     */
    // @phpstan-ignore-next-line
    public static function notifyNavbar(array $params = []): Notifications\SenderBase
    {
        $params = array_merge(
            [
                'notify' => null,
                'mail_template' => null,
                'prms' => [],
                'user' => null,
                'custom_table' => null,
                'custom_value' => null,
                'subject' => null,
                'body' => null,
                'replaceOptions' => [],
            ],
            $params
        );
        static::replaceSubjectBody($params);

        $notify = $params['notify'];
        $mail_template = $params['mail_template'];
        $prms = $params['prms'];
        $user = $params['user'];
        $custom_value = $params['custom_value'];
        $custom_table = isset($params['custom_table']) ? $params['custom_table'] : ($custom_value ? $custom_value->custom_table : null);
        $subject = $params['subject'];
        $body = $params['body'];
        $replaceOptions = $params['replaceOptions'];


        // replace system:site_name to custom_value label
        if (isset($custom_value)) {
            array_set($prms, 'system.site_name', $custom_value->label);
        }

        // replace value, in the language and the time zone of the user who receives it (ISS02835)
        return UserLocale::runAs($user ?? '', function () use ($notify, $subject, $body, $custom_value, $custom_table, $prms, $replaceOptions, $user, $params) {
            $mail_subject = static::replaceWord($subject, $custom_value, $prms, $replaceOptions);
            // the page shows the body as cleaned HTML: the values put in it are text, as in an HTML mail
            $mail_body = static::cutNavbarBody(static::replaceWord($body, $custom_value, $prms, array_merge([
                'escapeValueCallback' => [\Exceedone\Exment\Services\ReplaceFormat\ReplaceFormatService::class, 'escapeForMail'],
            ], (array)$replaceOptions)));

            $sender = Notifications\NavbarSender::make(array_get($notify, 'id', -1), $mail_subject, $mail_body, $params);
            $sender->custom_value($custom_value)
                ->custom_table($custom_table)
                ->user($user)
                ->send();

            return $sender;
        });
    }



    /**
     * Notify slack
     *
     * @param array $params
     * @return Notifications\SenderBase
     */
    // @phpstan-ignore-next-line
    public static function notifySlack(array $params = [])
    {
        return static::notifyWebHook($params, Notifications\SlackSender::class);
    }


    /**
     * Notify teams
     *
     * @param array $params
     * @return Notifications\SenderBase
     */
    // @phpstan-ignore-next-line
    public static function notifyTeams(array $params = [])
    {
        return static::notifyWebHook($params, Notifications\MicrosoftTeamsSender::class);
    }


    /**
     * Notify webhool
     *
     * @param array $params
     * @param string $className
     * @return Notifications\SenderBase
     */
    // @phpstan-ignore-next-line
    protected static function notifyWebHook(array $params, string $className): Notifications\SenderBase
    {
        $params = array_merge(
            [
                'webhook_url' => null,
                'webhook_name' => null,
                'webhook_icon' => null,
                'notify' => null,
                'mail_template' => null,
                'prms' => [],
                'custom_value' => null,
                'subject' => null,
                'body' => null,
                'replaceOptions' => [],
                'mention_here' => false,
                'mention_users' => [],
            ],
            $params
        );
        static::replaceSubjectBody($params);

        $webhook_url = $params['webhook_url'];

        // replace word
        $slack_subject = static::replaceWord($params['subject'], $params['custom_value'], $params['prms'], $params['replaceOptions']);
        $slack_body = static::replaceWord($params['body'], $params['custom_value'], $params['prms'], $params['replaceOptions']);

        // send message
        $options = ['webhook_name' => $params['webhook_name'], 'webhook_icon' => $params['webhook_icon'], 'mention_here' => $params['mention_here'], 'mention_users' => $params['mention_users']];
        $sender = $className::make($webhook_url, $slack_subject, $slack_body, $options);
        // the URL is checked when it is posted to, too (its name may point elsewhere by now)
        if (!WebhookUrlGuard::isAllowed($webhook_url)) {
            \Log::warning('Exment notify: the webhook URL is not allowed and nothing was sent: ' . parse_url((string)$webhook_url, PHP_URL_HOST)
                . ' (the server itself and internal addresses are refused; to post to this host, add it to EXMENT_NOTIFY_WEBHOOK_ALLOW_HOSTS in .env)');
            return $sender;
        }
        $sender->send();

        return $sender;
    }



    /**
     * The record as JSON to the URL of the action (ISS02912), with the subject and the body of
     * the mail template.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $action_setting
     * @return \Exceedone\Exment\Jobs\JsonWebhookJob|null
     */
    public static function notifyJsonWebhook(array $params, array $action_setting)
    {
        $params = array_merge([
            'notify' => null,
            'mail_template' => null,
            'prms' => [],
            'custom_value' => null,
            'custom_table' => null,
            'subject' => null,
            'body' => null,
            'replaceOptions' => [],
        ], $params);
        static::replaceSubjectBody($params);
        $subject = static::replaceWord($params['subject'], $params['custom_value'], $params['prms'], $params['replaceOptions']);
        $body = static::replaceWord($params['body'], $params['custom_value'], $params['prms'], $params['replaceOptions']);

        return \Exceedone\Exment\Services\Notify\JsonWebhook::send(
            $params['notify'] instanceof Notify ? $params['notify'] : null,
            $action_setting,
            $params['custom_value'] instanceof CustomValue ? $params['custom_value'] : null,
            $params['custom_table'] instanceof CustomTable ? $params['custom_table'] : null,
            (array)$params['prms'],
            is_null($subject) ? null : strval($subject),
            is_null($body) ? null : strval($body)
        );
    }

    /**
     * replace subject and body from mail template
     */
    // @phpstan-ignore-next-line
    public static function replaceSubjectBody(&$params = [])
    {
        $params = array_merge(
            [
                'mail_template' => null,
                'notify' => null,
                'custom_value' => null,
            ],
            $params
        );
        $notify = $params['notify'];
        $mail_template = $params['mail_template'];
        $custom_value = $params['custom_value'];

        // get template
        if (!isset($mail_template) && isset($notify)) {
            $mail_template = array_get($notify, 'mail_template_id');
        }

        if (is_numeric($mail_template)) {
            $mail_template = getModelName(SystemTableName::MAIL_TEMPLATE)::find($mail_template);
        } elseif (is_string($mail_template)) {
            $mail_template = getModelName(SystemTableName::MAIL_TEMPLATE)::where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), $mail_template)->first();
        }

        if (!isset($mail_template)) {
            return;
        }

        if (is_nullorempty($params['subject'])) {
            $params['subject'] = array_get($mail_template->value, 'mail_subject');
        }
        if (is_nullorempty($params['body'])) {
            $params['body'] = array_get($mail_template->value, 'mail_body');
        }
        if (array_key_exists('attach_files', $params)) {
            $attachments = array_get($mail_template->value, 'attachments');
            $params['attach_files'] = collect($attachments)->filter()->map(function ($attachment) {
                return ExmentFile::getData($attachment);
            })
            ->merge($params['attach_files'])
            ->merge($mail_template->getCustomAttachments($custom_value))->filter();
        }
    }

    /**
     * get Progress Info
     *
     * @param bool $isSelectTarget
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function getProgressInfo($isSelectTarget)
    {
        $steps[] = [
            'active' => $isSelectTarget,
            'complete' => false,
            'url' => null,
            'description' => exmtrans('notify.notify_select')
        ];
        $steps[] = [
            'active' => !$isSelectTarget,
            'complete' => false,
            'url' => null,
            'description' => exmtrans('notify.message_input')
        ];
        return $steps;
    }



    /**
     * replace subject or body words.
     */
    /**
     * The ${...} words in a text.
     *
     * @return array<string>
     */
    protected static function getReplaceWords(?string $text): array
    {
        if (is_nullorempty($text)) {
            return [];
        }
        preg_match_all('/\$\{([^{}]*?)\}/', $text, $matches);
        return array_values(array_unique($matches[0]));
    }

    /**
     * Break the ${...} words of the text that are not in $allowed, so they are
     * sent as typed and not filled with values.
     *
     * @param array<string> $allowed
     */
    protected static function keepOnlyReplaceWords(string $text, array $allowed): string
    {
        // The allowed words are put aside, every other "${" is broken (also one
        // inside another, as "${${system:...}"), then the allowed words come back.
        $marks = [];
        foreach (array_values($allowed) as $index => $word) {
            $mark = "\x00EXMWORD{$index}\x00";
            $marks[$mark] = $word;
            $text = str_replace($word, $mark, $text);
        }
        $text = str_replace('${', '$ {', $text);
        return strtr($text, $marks);
    }

    /**
     * The body of a notification of the page in the length of its column (escaped values are longer),
     * with no tag and no entity cut in two at the end.
     *
     * @param mixed $body
     * @return mixed
     */
    protected static function cutNavbarBody($body)
    {
        if (!is_string($body) || mb_strlen($body) <= 2000) {
            return $body;
        }

        return preg_replace('/(?:<[^<>]*|&[#a-zA-Z0-9]*)\z/u', '', mb_substr($body, 0, 2000)) ?? '';
    }

    /**
     * Whether the mails of the site are HTML.
     */
    protected static function isHtmlMail(): bool
    {
        return !isMatchString(System::system_mail_body_type(), MailBodyType::PLAIN);
    }

    /**
     * A value in the body of the dialog "send mail", which is the source of an HTML mail: as little as
     * needed is escaped, because the user reads and edits it ("A & B" stays). The quotes too: a value is
     * put in the attribute of a link (${value:column/link=1}).
     */
    public static function toMailSource(string $text): string
    {
        return strtr($text, ['<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#039;']);
    }

    /**
     * The body of the dialog "send mail" for an action that shows no HTML (a chat): the text
     * before toMailSource().
     *
     * @param mixed $body
     * @return mixed
     */
    public static function fromMailSource($body)
    {
        if (!is_string($body) || !static::isHtmlMail()) {
            return $body;
        }

        return strtr($body, ['&lt;' => '<', '&gt;' => '>', '&quot;' => '"', '&#039;' => "'"]);
    }

    // @phpstan-ignore-next-line
    public static function replaceWord($target, $custom_value = null, $prms = null, $replaceOptions = [])
    {
        $replaceOptions = array_merge([
            'matchBeforeCallback' => function ($length_array, $matchKey, $format, $custom_value, $options) use ($prms) {
                // if has prms using $match, return value
                if (isset($prms) && array_has($prms, $matchKey)) {
                    return array_get($prms, $matchKey);
                }
                $matchKey = str_replace(":", ".", $matchKey);
                if (isset($prms) && array_has($prms, $matchKey)) {
                    return array_get($prms, $matchKey);
                }
                return null;
            }
        ], (array)$replaceOptions);

        $target = replaceTextFromFormat($target, $custom_value, $replaceOptions);

        return $target;
    }


    // @phpstan-ignore-next-line
    public static function getNotifyTargetColumns($custom_table, $notify_action, array $options = [])
    {
        // get notify options by notify action
        $options = array_merge(NotifyAction::getColumnGettingOptions($notify_action), $options);
        $options = array_merge([
            'as_workflow' => false,
            'workflow' => null,
            'as_default' => true,
            'as_administrator' => false, // Only use "as_default" is false
            'as_has_roles' => false, // Only use "as_default" is false
            'as_created_user' => false, // Only use "as_default" is false
            'as_fixed_email' => true, // If true, set "FIXED_EMAIL"

            'get_email' => false, // Get email's columns.
            'get_select_table_email' => false, // Get select table where has email column
            'get_user' => false, // Get users column.
            'get_organization' => false, // Get organizations column.
            'get_custom_columns' => true,

            'get_realtion_email' => false, // Get parent 1:n, n:n, select table's relation email column.
        ], $options);

        // if (!isset($notify_action)) {
        //     return [];
        // }

        if ($options['as_default']) {
            $array = getTransArray(($options['as_workflow'] ? NotifyActionTarget::ACTION_TARGET_WORKFLOW() : NotifyActionTarget::ACTION_TARGET_CUSTOM_TABLE()), 'notify.notify_action_target_options');
        } else {
            $array = [];
            if ($options['as_administrator']) {
                $array[NotifyActionTarget::ADMINISTRATOR] = exmtrans('notify.notify_action_target_options.administrator');
            }
            if ($options['as_has_roles']) {
                $array[NotifyActionTarget::HAS_ROLES] = exmtrans('notify.notify_action_target_options.has_roles');
            }
            if ($options['as_created_user']) {
                $array[NotifyActionTarget::CREATED_USER] = exmtrans('notify.notify_action_target_options.created_user');
            }
        }

        // if $notify_action is email, set fixed email
        if ($options['as_fixed_email'] && isMatchString($notify_action, NotifyAction::EMAIL)) {
            $array[NotifyActionTarget::FIXED_EMAIL] = exmtrans('notify.notify_action_target_options.fixed_email');
        }

        $items = [];
        foreach ($array as $k => $v) {
            $items[] = ['id' => $k, 'text' => $v];
        }

        $custom_table = CustomTable::getEloquent($custom_table);

        if ($options['as_workflow']) {
            if ($options['workflow'] instanceof Workflow) {
                $workflow = $options['workflow'];
                if ($workflow->workflow_type == WorkflowType::TABLE) {
                    $workflow_tables = $workflow->workflow_tables;
                    if (!is_nullorempty($workflow_tables)) {
                        $custom_table = $workflow_tables->first()->custom_table;
                    }
                }
            }
        }

        if (!isset($custom_table)) {
            return $items;
        }

        if ($options['get_custom_columns']) {
            $custom_columns = $custom_table->custom_columns_cache;

            $column_items = [];
            foreach ($custom_columns as $custom_column) {
                if ($options['get_email']) {
                    if (ismatchString($custom_column->column_type, ColumnType::EMAIL)) {
                        $column_items[] = $custom_column;
                        continue;
                    }
                }

                if ($options['get_user']) {
                    if (ismatchString($custom_column->column_type, ColumnType::USER)) {
                        $column_items[] = $custom_column;
                        continue;
                    }
                }

                if ($options['get_organization']) {
                    if (ismatchString($custom_column->column_type, ColumnType::ORGANIZATION)) {
                        $column_items[] = $custom_column;
                        continue;
                    }
                }

                if ($options['get_select_table_email']) {
                    // if select table, getting column
                    if (ColumnType::isSelectTable($custom_column->column_type)) {
                        $select_target_table = $custom_column->select_target_table;
                        if ($select_target_table && $select_target_table->custom_columns_cache->contains(function ($custom_column) {
                            return ismatchString($custom_column->column_type, ColumnType::EMAIL);
                        })) {
                            $column_items[] = $custom_column;
                            continue;
                        }
                    }
                }
            }

            foreach ($column_items as $column_item) {
                $items[] = ['id' => $column_item->id, 'text' => exmtrans('common.custom_column') . ' : ' . $column_item->column_view_name];
            }


            // The columns of the parent (1:n, n:n) and of the tables selected (select table): an
            // email column (for a mail), and a user or organization column (the person in charge
            // of the parent record), for a mail and for the actions that go to users.
            if ($options['get_realtion_email']) {
                $isEmail = isMatchString($notify_action, NotifyAction::EMAIL);
                $takes = function ($custom_column) use ($isEmail, $options): bool {
                    if (ismatchString($custom_column->column_type, ColumnType::EMAIL)) {
                        return $isEmail;
                    }
                    if (ismatchString($custom_column->column_type, ColumnType::USER)) {
                        return $isEmail || $options['get_user'];
                    }
                    if (ismatchString($custom_column->column_type, ColumnType::ORGANIZATION)) {
                        return $isEmail || $options['get_organization'];
                    }
                    return false;
                };

                // get parent tables.
                $relationTables = RelationTable::getRelationTables($custom_table, false, [
                    'get_child_relation_tables' => false,
                    'get_parent_relation_tables' => true,
                ]);

                // loop $relationTables
                foreach ($relationTables as $relationTable) {
                    $relationTable->table->custom_columns_cache->each(function ($custom_column) use ($relationTable, &$items, $takes) {
                        if (!$takes($custom_column)) {
                            return;
                        }

                        // Set item. Contains pivot column and table.
                        if ($relationTable->searchType == SearchType::SELECT_TABLE || $relationTable->searchType == SearchType::SUMMARY_SELECT_TABLE) {
                            $view_pivot_column_id = $relationTable->selectTablePivotColumn->id;
                        } else {
                            $view_pivot_column_id = Define::PARENT_ID_NAME;
                        }
                        $text = exmtrans('common.custom_column') . ' : ' . $relationTable->table->table_view_name . ' : ' . $custom_column->column_view_name;
                        $items[] = [
                            'id' => "{$custom_column->id}?view_pivot_column_id={$view_pivot_column_id}&view_pivot_table_id={$relationTable->base_table->id}",
                            'text' => $text,
                        ];
                    });
                }
            }
        }

        return $items;
    }

    /**
     * Get User Mail Address. Only single item.
     *
     * @param $user
     * @return string|null
     * @throws \Exception
     */
    // @phpstan-ignore-next-line
    public static function getAddress($user): ?string
    {
        $result = static::getAddresses($user);
        return is_nullorempty($result) ? null : $result[0];
    }

    /**
     * Get User Mail Address list
     *
     * @param string|array|CustomValue|NotifyTarget $users
     * @return array
     */
    // @phpstan-ignore-next-line
    public static function getAddresses($users): array
    {
        // Convert "," string to array
        if (is_string($users)) {
            $users = stringToArray($users);
        } elseif (!is_list($users)) {
            $users = [$users];
        }
        $addresses = collect();
        foreach ($users as $user) {
            if ($user instanceof CustomValue) {
                $addresses->push($user->getValue('email'));
            } elseif ($user instanceof LoginUser) {
                $addresses->push($user->email);
            } elseif ($user instanceof NotifyTarget) {
                $addresses->push($user->email());
            } elseif (is_string($user)) {
                $addresses->push($user);
            } else {
                // wrong class. checking value!!
                throw new \Exception('getAddress value is wrong!');
            }
        }
        // the users of the AI workers (BYO AI): their addresses are of a reserved domain, nothing is sent there
        return $addresses->filter(function ($address) {
            return !is_nullorempty($address) && !\Exceedone\Exment\Services\AiAgent\AiAgentUsers::isAddress(strval($address));
        })->unique()->values()->toArray();
    }
}
