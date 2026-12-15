<?php

namespace Exceedone\Exment\Services\ChangeApproval;

use Exceedone\Exment\Model\ChangeSet;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\AiAgent\AiAgentUsers;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Services\Mcp\TableBuilder;
use Exceedone\Exment\Services\Mcp\ToolError;
use Exceedone\Exment\Services\SchemaUpdates;

/**
 * The decisions on the change sets (ISS03149), made by a person on the pages of Exment only (never
 * by an API key, a token of MCP or an AI worker: the routes are of the pages, and each decision
 * checks it again): approve (and apply, after the check that nothing changed in between), reject
 * (with a reason), withdraw (the one who asked), undo (what was made and holds no data).
 *
 * Each decision takes the change set first (ChangeSet::claim(): the row locked, its state read
 * again), so of two at the same time (a double click, two administrators, a decision and the
 * expiry) one is made and the other is told the change set does not wait any more: a change set
 * is applied once at most. The request kept to make the change (replay) goes when it is closed.
 */
class ChangeSetDecisions
{
    /**
     * Whether a user may see the change sets, and decide on them: a system administrator signed in
     * on the pages (stage 1), not a guest, not an AI worker.
     */
    public static function isApprover(?LoginUser $user): bool
    {
        if (!isset($user) || GuestPolicy::is($user) || AiAgentUsers::is($user)) {
            return false;
        }
        return AccountSuspensions::isAdministratorLogin($user);
    }

    /**
     * Why a user may not approve a change set (null: may).
     */
    public static function whyNotApprove(ChangeSet $set, LoginUser $user): ?string
    {
        if (!static::isApprover($user) || static::fromApi()) {
            return strval(exmtrans('change_set.message.not_approver'));
        }
        // waited longer than its time: as expired, also before the change sets are read again
        if (!$set->isOpen() || $set->overdue()) {
            return strval(exmtrans('change_set.message.not_open'));
        }
        if (intval($set->author_user_id) === intval($user->base_user_id) && !ChangeApproval::selfApproveAllowed($set)) {
            return strval(exmtrans('change_set.message.no_self_approve'));
        }
        return null;
    }

    /**
     * A request that is not of the pages (a token or a key): never a decision.
     */
    protected static function fromApi(): bool
    {
        $request = request();
        return $request->bearerToken() !== null || $request->is('api/*') || $request->is('webapi/*');
    }

    /**
     * Approve a change set and apply it: the plan made again and the fingerprint checked first;
     * when something changed in between, the set is in conflict and nothing is made.
     *
     * @return string the status after it
     */
    public static function approve(ChangeSet $set, LoginUser $user, ?string $note = null): string
    {
        $why = static::whyNotApprove($set, $user);
        if (isset($why)) {
            throw new \RuntimeException($why);
        }
        $replay = $set->replayData();
        $tool = strval($replay['tool'] ?? '');
        $args = is_array($replay['args'] ?? null) ? $replay['args'] : [];
        $decision = ['decided_by' => intval($user->base_user_id), 'decided_at' => now(), 'decision_note' => static::note($note)];

        // the check: the same plan from the same request, on the same things
        $plan = [];
        try {
            System::clearCache();
            $plan = McpChanges::plan($tool, $args);
            $conflict = $plan != ($replay['plan'] ?? null) || McpChanges::fingerprint($tool, $plan) != (array) $set->base_fingerprint;
            $why = $conflict ? strval(exmtrans('change_set.message.changed_between')) : null;
        } catch (ToolError $e) {
            $conflict = true;
            $why = $e->getMessage();
        }
        if ($conflict) {
            // (decided by another request in between: its change is what made the difference)
            if (!$set->claim(ChangeSet::OPEN, $decision + ['status' => ChangeSet::CONFLICT, 'applied_result' => ['conflict' => $why]])) {
                throw new \RuntimeException(strval(exmtrans('change_set.message.not_open')));
            }
            ChangeSets::log('conflict', $set, $user);
            ChangeSetNotices::toAuthor($set, 'conflict');
            return $set->status;
        }

        // taken: from here this request only makes the change
        if (!$set->claim(ChangeSet::OPEN, $decision + ['status' => ChangeSet::APPROVED])) {
            throw new \RuntimeException(strval(exmtrans('change_set.message.not_open')));
        }
        ChangeSets::log('approve', $set, $user);
        $owner = static::owner($set);
        try {
            // made as the one who approved it; what it makes kept for the change set (its undo)
            $made = SchemaUpdates::recordingAs(TableBuilder::OWNER, $owner, fn () => McpChanges::apply($tool, $args, $user));
            $recorded = SchemaUpdates::take($owner);
            $set->status = ChangeSet::APPLIED;
            $set->applied_at = now();
            $set->applied_result = ['made' => $made, 'undo' => static::merged($recorded)];
            // closed: the request is not kept (the undo reads applied_result)
            $set->replay = null;
            $set->save();
            ChangeSets::log('apply', $set, $user);
            ChangeSetNotices::toAuthor($set, 'applied');
        } catch (\Throwable $e) {
            // what was made before the failure can be undone
            $recorded = SchemaUpdates::take($owner);
            $set->status = ChangeSet::FAILED;
            $set->applied_result = ['error' => $e instanceof ToolError ? $e->getMessage() : get_class($e), 'undo' => static::merged($recorded)];
            $set->replay = null;
            $set->save();
            \Log::warning('[Exment] a change set was not applied: ' . get_class($e) . ' ' . $e->getMessage());
            ChangeSets::log('fail', $set, $user);
            ChangeSetNotices::toAuthor($set, 'failed');
        }
        System::clearCache();
        return $set->status;
    }

    /**
     * Reject a change set: nothing is made. The reason is told to the one who asked (and to the AI,
     * get_change_set).
     */
    public static function reject(ChangeSet $set, LoginUser $user, string $note): void
    {
        if (!static::isApprover($user) || static::fromApi()) {
            throw new \RuntimeException(strval(exmtrans('change_set.message.not_approver')));
        }
        if (!$set->isOpen()) {
            throw new \RuntimeException(strval(exmtrans('change_set.message.not_open')));
        }
        $note = static::note($note);
        if (!isset($note)) {
            throw new \RuntimeException(strval(exmtrans('change_set.message.reason_required')));
        }
        if (!$set->claim(ChangeSet::OPEN, ['status' => ChangeSet::REJECTED, 'decided_by' => intval($user->base_user_id), 'decided_at' => now(), 'decision_note' => $note, 'replay' => null])) {
            throw new \RuntimeException(strval(exmtrans('change_set.message.not_open')));
        }
        ChangeSets::log('reject', $set, $user);
        ChangeSetNotices::toAuthor($set, 'rejected');
    }

    /**
     * Withdraw a change set: the one who asked, before a decision.
     */
    public static function withdraw(ChangeSet $set, LoginUser $user): void
    {
        if (static::fromApi() || intval($set->author_user_id) !== intval($user->base_user_id)) {
            throw new \RuntimeException(strval(exmtrans('change_set.message.not_author')));
        }
        if (!$set->isOpen()) {
            throw new \RuntimeException(strval(exmtrans('change_set.message.not_open')));
        }
        if (!$set->claim(ChangeSet::OPEN, ['status' => ChangeSet::WITHDRAWN, 'decided_by' => intval($user->base_user_id), 'decided_at' => now(), 'replay' => null])) {
            throw new \RuntimeException(strval(exmtrans('change_set.message.not_open')));
        }
        ChangeSets::log('withdraw', $set, $user);
    }

    /**
     * Whether a change set can be undone: applied (or failed on the way) with something made.
     */
    public static function canUndo(ChangeSet $set): bool
    {
        return in_array($set->status, [ChangeSet::APPLIED, ChangeSet::FAILED], true) && is_array($set->applied_result['undo'] ?? null);
    }

    /**
     * Undo a change set: what it made and holds no data is removed (a column with values, a table
     * with rows, a workflow rows went through stay). Kept as a change set of its own (source
     * "undo"), made at once: taking back what an AI added needs no approval.
     *
     * @return array{removed: string[], kept: string[]}
     */
    public static function undo(ChangeSet $set, LoginUser $user): array
    {
        if (!static::isApprover($user) || static::fromApi()) {
            throw new \RuntimeException(strval(exmtrans('change_set.message.not_approver')));
        }
        // taken first: undone once (as it was again when the undo fails on the way)
        if (!static::canUndo($set) || !$set->claim([ChangeSet::APPLIED, ChangeSet::FAILED], ['status' => ChangeSet::UNDONE]) || !is_array($set->applied_result['undo'] ?? null)) {
            throw new \RuntimeException(strval(exmtrans('change_set.message.cannot_undo')));
        }
        $before = isset($set->applied_at) ? ChangeSet::APPLIED : ChangeSet::FAILED;
        $owner = static::owner($set);
        try {
            SchemaUpdates::put($owner, (array) $set->applied_result['undo']);
            $result = SchemaUpdates::undoLast($owner);
            SchemaUpdates::take($owner);
            System::clearCache();
        } catch (\Throwable $e) {
            $set->status = $before;
            $set->save();
            throw $e;
        }

        $undo = new ChangeSet();
        $undo->fill([
            'suuid' => short_uuid(),
            'title' => mb_substr(strval(exmtrans('change_set.undo_title', ['number' => $set->number(), 'title' => $set->title])), 0, 500),
            'source' => ChangeSet::SOURCE_UNDO,
            'source_detail' => $set->source_detail,
            'is_ai' => false,
            'author_user_id' => intval($user->base_user_id),
            'status' => ChangeSet::APPLIED,
            'undo_of' => $set->id,
            'decided_by' => intval($user->base_user_id),
            'decided_at' => now(),
            'applied_at' => now(),
            'applied_result' => ['removed' => $result['removed'], 'kept' => $result['kept']],
        ]);
        $undo->save();

        $set->applied_result = ['made' => $set->applied_result['made'] ?? null, 'removed' => $result['removed'], 'kept' => $result['kept'], 'undone_by' => $undo->id];
        $set->save();
        ChangeSets::log('undo', $set, $user);
        return ['removed' => $result['removed'], 'kept' => $result['kept']];
    }

    /**
     * What a change made, as one update of SchemaUpdates (null: nothing).
     *
     * @param array<int, mixed> $recorded
     * @return array<string, mixed>|null
     */
    protected static function merged(array $recorded): ?array
    {
        $out = [];
        foreach ($recorded as $made) {
            if (!is_array($made)) {
                continue;
            }
            foreach ($made as $key => $value) {
                $out[strval($key)] = is_array($value) ? array_values(array_merge((array) ($out[$key] ?? []), $value)) : $value;
            }
        }
        return count($out) === 0 ? null : $out;
    }

    /** The owner of what a change set makes (SchemaUpdates). */
    public static function owner(ChangeSet $set): string
    {
        return 'change_set:' . $set->id;
    }

    protected static function note(?string $note): ?string
    {
        $note = trim(strval($note));
        return $note === '' ? null : mb_substr($note, 0, 2000);
    }
}
