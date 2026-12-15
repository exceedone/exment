<?php

namespace Exceedone\Exment\Services\ChangeApproval;

use Exceedone\Exment\Model\ChangeSet;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Services\AccountSuspensions;

/**
 * The bell of the change sets (ISS03149): a draft made is told to the people who approve (the
 * system administrators, but the one who asked); a decision, a conflict, a failure and the end of
 * the time of a draft are told to the one who asked. The title is the one the change was given:
 * the text an AI wrote goes as text only.
 */
class ChangeSetNotices
{
    /**
     * @return int how many were told
     */
    public static function toApprovers(ChangeSet $set): int
    {
        $count = 0;
        foreach (AccountSuspensions::administratorIds() as $userId) {
            if (intval($userId) === intval($set->author_user_id) && !ChangeApproval::selfApproveAllowed($set)) {
                continue;
            }
            $count += static::bell(intval($userId), 'proposed', $set);
        }
        return $count;
    }

    /**
     * @param string $event applied, rejected, conflict, failed, expired
     */
    public static function toAuthor(ChangeSet $set, string $event): int
    {
        if (!isset($set->author_user_id)) {
            return 0;
        }
        return static::bell(intval($set->author_user_id), $event, $set);
    }

    protected static function bell(int $userId, string $event, ChangeSet $set): int
    {
        try {
            $navbar = new NotifyNavbar();
            $navbar->fill([
                'notify_id' => 0,
                'target_user_id' => $userId,
                'notify_subject' => mb_substr(strval(exmtrans('change_set.notice.' . $event . '_subject', ['number' => $set->number()])), 0, 200),
                'notify_body' => mb_substr(strval(exmtrans('change_set.notice.' . $event . '_body', [
                    'number' => $set->number(),
                    // the body is shown as cleaned HTML: the texts an AI or a person wrote go escaped
                    'title' => e($set->title),
                    'ai' => $set->is_ai ? strval(exmtrans('change_set.ai_mark')) : '',
                    'reason' => e(strval($set->decision_note ?? '')),
                    'url' => ChangeSets::url($set),
                ])), 0, 2000),
                'trigger_user_id' => null,
            ]);
            $navbar->save();
            return 1;
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the bell of a change set was not given: ' . get_class($e));
            return 0;
        }
    }
}
