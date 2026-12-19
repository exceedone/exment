<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Enums\NotifySavedType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\NotifyService;
use Exceedone\Exment\Services\Storage\ValueKey;

/**
 * The action "notify" of an automation (ISS00165): a mail template of Exment sent to people, as a
 * mail and / or as a notification in Exment (the bell), through the notifications of Exment
 * (NotifyService): the template's subject and body are filled from the record of the trigger, in
 * the language of each person.
 *
 * ['type' => 'notify', 'template' => mail_key_name of a mail template,
 *  'channels' => ['mail', 'navbar'] (both when left out),
 *  'to' => a list of: created_user, updated_user (of the record of the trigger), user:<id>,
 *          organization:<id> (its members), column:<a user or organization column of the table>]
 */
class NotifyAction
{
    public const CHANNELS = ['mail', 'navbar'];

    /** At most this many people for one action. */
    public const MAX_PEOPLE = 200;

    /** A recipient of the list "to": its form. */
    public static function validRecipient(mixed $to): bool
    {
        if (!is_string($to)) {
            return false;
        }
        return in_array($to, ['created_user', 'updated_user'], true)
            || preg_match('/^(user|organization):[0-9]+$/', $to) === 1
            || (str_starts_with($to, 'column:') && FlowDefinition::isName(substr($to, 7)));
    }

    /**
     * @param array<string, mixed> $action
     * @return array<string, mixed> as FlowRunner's actions: status, error, gives, planned
     */
    public static function run(array $action, RunContext $context, bool $dryRun): array
    {
        $template = static::template(strval($action['template'] ?? ''));
        if (!isset($template)) {
            return ['status' => 'failed', 'error' => 'template'];
        }
        $channels = array_values(array_intersect(static::CHANNELS, (array) ($action['channels'] ?? static::CHANNELS)));
        $people = static::people((array) ($action['to'] ?? []), $context->record);
        if (count($people) === 0) {
            return ['status' => 'failed', 'error' => 'no_one'];
        }
        if ($dryRun) {
            return ['status' => 'planned', 'planned' => [
                'template' => strval($template->getLabel()),
                'channels' => $channels,
                'to' => array_map(fn ($user) => strval($user->getLabel()), array_values($people)),
            ], 'gives' => ['sent' => strval(count($people))]];
        }

        $prms = static::prms($context);
        foreach ($people as $user) {
            $params = ['mail_template' => $template, 'custom_value' => $context->record, 'user' => $user, 'prms' => $prms];
            if (in_array('mail', $channels, true) && NotifyService::getAddress($user) !== null) {
                NotifyService::notifyMail($params);
            }
            if (in_array('navbar', $channels, true)) {
                NotifyService::notifyNavbar($params + ['notify' => null, 'custom_table' => $context->record?->custom_table]);
            }
        }
        return ['status' => 'done', 'gives' => ['sent' => strval(count($people))]];
    }

    /**
     * The words of the template that the notifications of Exment fill on a save (Notify):
     * ${create_or_update} (created for a record created, else updated: an update, a step of a
     * workflow, a button), ${target_user} (who saved it last) and ${saved_type}. Nothing without a
     * record (a schedule).
     *
     * @return array<string, string|null>
     */
    public static function prms(RunContext $context): array
    {
        if ($context->record === null) {
            return [];
        }
        $type = NotifySavedType::getEnum($context->event === 'created' ? NotifySavedType::CREATE : NotifySavedType::UPDATE);
        return [
            'target_user' => $type->getTargetUserName($context->record),
            'create_or_update' => $type->getLabel(),
            'saved_type' => strval($type->getValue()),
        ];
    }

    /**
     * A mail template by its key (mail_key_name).
     *
     * @return CustomValue|null
     */
    public static function template(string $key)
    {
        if ($key === '') {
            return null;
        }
        return getModelName(SystemTableName::MAIL_TEMPLATE)::query()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), $key)->first();
    }

    /**
     * The people of the list "to", each once, at most MAX_PEOPLE.
     *
     * @param array<int, mixed> $to
     * @return array<int, CustomValue> user id => user
     */
    public static function people(array $to, ?CustomValue $record): array
    {
        $userModel = getModelName(SystemTableName::USER);
        $orgModel = getModelName(SystemTableName::ORGANIZATION);
        $people = [];
        $add = function ($user) use (&$people) {
            if ($user instanceof CustomValue && $user->custom_table->table_name === SystemTableName::USER && count($people) < static::MAX_PEOPLE) {
                $people[intval($user->id)] = $user;
            }
        };
        $addOrganization = function ($org) use ($add) {
            if ($org instanceof CustomValue && method_exists($org, 'users')) {
                foreach ($org->users()->get() as $user) {
                    $add($user);
                }
            }
        };

        foreach ($to as $recipient) {
            if (!static::validRecipient($recipient)) {
                continue;
            }
            if ($recipient === 'created_user' || $recipient === 'updated_user') {
                $id = $record?->{$recipient . '_id'};
                $add(isset($id) ? $userModel::find($id) : null);
            } elseif (str_starts_with($recipient, 'user:')) {
                $add($userModel::find(intval(substr($recipient, 5))));
            } elseif (str_starts_with($recipient, 'organization:')) {
                $addOrganization($orgModel::find(intval(substr($recipient, 13))));
            } elseif (isset($record)) {
                $value = $record->getValue(substr($recipient, 7));
                foreach ($value instanceof \Illuminate\Support\Collection ? $value : [$value] as $item) {
                    if ($item instanceof CustomValue && $item->custom_table->table_name === SystemTableName::ORGANIZATION) {
                        $addOrganization($item);
                    } else {
                        $add($item);
                    }
                }
            }
        }
        return $people;
    }

    /**
     * What a notify action names that is not on the site (FlowReferences): the template, the
     * people, the column (a user or organization column of the table of the trigger).
     *
     * @param array<string, mixed> $action
     * @return array<int, string> sentences
     */
    public static function problems(array $action, ?\Exceedone\Exment\Model\CustomTable $table): array
    {
        $problems = [];
        if (static::template(strval($action['template'] ?? '')) === null) {
            $problems[] = strval(exmtrans('automation.error.no_template', ['template' => strval($action['template'] ?? '')]));
        }
        foreach ((array) ($action['to'] ?? []) as $recipient) {
            $recipient = strval($recipient);
            if (str_starts_with($recipient, 'user:') && getModelName(SystemTableName::USER)::find(intval(substr($recipient, 5))) === null) {
                $problems[] = strval(exmtrans('automation.error.no_person', ['to' => $recipient]));
            } elseif (str_starts_with($recipient, 'organization:') && getModelName(SystemTableName::ORGANIZATION)::find(intval(substr($recipient, 13))) === null) {
                $problems[] = strval(exmtrans('automation.error.no_person', ['to' => $recipient]));
            } elseif (str_starts_with($recipient, 'column:')) {
                $column = isset($table) ? CustomColumn::getEloquent(substr($recipient, 7), $table) : null;
                if (!isset($column) || !in_array($column->column_type, ['user', 'organization'], true)) {
                    $problems[] = strval(exmtrans('automation.error.no_person_column', ['column' => substr($recipient, 7)]));
                }
            } elseif (in_array($recipient, ['created_user', 'updated_user'], true) && !isset($table)) {
                // a schedule has no record: nobody made or changed it
                $problems[] = strval(exmtrans('automation.error.no_person', ['to' => $recipient]));
            }
        }
        return $problems;
    }
}
