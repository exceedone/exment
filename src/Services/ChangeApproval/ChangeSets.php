<?php

namespace Exceedone\Exment\Services\ChangeApproval;

use Exceedone\Exment\Model\ChangeApprovalRule;
use Exceedone\Exment\Model\ChangeSet;
use Exceedone\Exment\Model\ChangeSetItem;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Mcp\McpClients;
use Exceedone\Exment\Services\Mcp\TableBuilder;

/**
 * The change sets (ISS03149): a change of the settings asked for and kept as a draft, until a
 * person decides on the pages of Exment. Here: making the draft (from MCP), what an AI is told of
 * it, and the drafts that waited too long.
 */
class ChangeSets
{
    /**
     * Keep a change asked for from MCP as a draft: what it makes (the items), what it depends on
     * (the fingerprint), and the request (to make the plan again and the change, when it is
     * approved). Nothing of the settings is changed.
     *
     * @param array<string, mixed> $args the request of the tool
     * @param array<string, mixed> $plan the plan the tool made of it
     * @param array<int, ChangeApprovalRule> $rules the rules that ask for the approval
     */
    public static function proposeMcp(string $tool, array $args, array $plan, LoginUser $user, array $rules): ChangeSet
    {
        unset($args['confirmation']);
        $items = McpChanges::items($tool, $plan);
        $set = new ChangeSet();
        \DB::transaction(function () use ($set, $tool, $args, $plan, $user, $rules, $items) {
            $set->fill([
                'suuid' => short_uuid(),
                'title' => McpChanges::title($tool, $plan),
                'source' => ChangeSet::SOURCE_MCP,
                'source_detail' => $tool,
                // MCP is the way of an AI: all its changes are of AI
                'is_ai' => true,
                'author_user_id' => intval($user->base_user_id),
                'ai_context' => static::aiContext($user),
                'status' => ChangeSet::DRAFT,
                'rule_ids' => array_map(fn (ChangeApprovalRule $rule) => intval($rule->id), $rules),
                'base_fingerprint' => McpChanges::fingerprint($tool, $plan),
                'before_snapshot' => null,
                'after_snapshot' => ['tool' => $tool, 'plan' => $plan],
                'expires_at' => now()->addDays(ChangeApproval::EXPIRES_DAYS),
            ]);
            $set->setReplay(['tool' => $tool, 'args' => $args, 'plan' => $plan]);
            $set->save();
            foreach ($items as $seq => $item) {
                $model = new ChangeSetItem();
                $model->fill($item + ['change_set_id' => $set->id, 'seq' => $seq + 1]);
                $model->save();
            }
        });
        static::log('propose', $set, $user);
        ChangeSetNotices::toApprovers($set);
        return $set;
    }

    /**
     * What the AI is told of a draft: the number, the state, the page where people decide, and
     * that it is not made yet.
     *
     * @return array<string, mixed>
     */
    public static function pendingAnswer(ChangeSet $set): array
    {
        return ['pending' => [
            'change_set' => $set->id,
            'status' => $set->status,
            'url' => static::url($set),
            'message' => 'Nothing is made yet: the change waits for the approval of a person on the page of Exment. Tell the person the URL; call get_change_set to know when it is approved (then go on) or rejected (its reason says why).',
        ]];
    }

    public static function url(ChangeSet $set): string
    {
        return admin_urls('change_sets', $set->id);
    }

    /**
     * A change set as an AI is told of it (get_change_set, list_change_sets): the decision and its
     * reason, what was made and where.
     *
     * @return array<string, mixed>
     */
    public static function describe(ChangeSet $set, bool $withItems = true): array
    {
        $out = [
            'change_set' => $set->id,
            'title' => $set->title,
            'tool' => $set->source_detail,
            'status' => $set->status,
            'created_at' => $set->created_at?->format('Y-m-d H:i:s'),
            'expires_at' => $set->isOpen() ? $set->expires_at?->format('Y-m-d H:i:s') : null,
            'decided_at' => $set->decided_at?->format('Y-m-d H:i:s'),
            'reason' => $set->decision_note,
            'url' => static::url($set),
        ];
        if ($withItems) {
            $out['items'] = $set->items()->orderBy('seq')->get()->map(fn (ChangeSetItem $item) => ['kind' => $item->kind, 'op' => $item->op, 'target' => $item->target])->all();
            $made = $set->applied_result['made'] ?? null;
            if (is_array($made)) {
                $out['made'] = $made;
            }
        }
        return $out;
    }

    /**
     * The change set of an author (another one's is as one that is not there).
     */
    public static function ofAuthor(int $id, LoginUser $user): ?ChangeSet
    {
        static::expire();
        $set = ChangeSet::query()->where('id', $id)->where('author_user_id', intval($user->base_user_id))->first();
        return $set instanceof ChangeSet ? $set : null;
    }

    /**
     * The change sets of an author, the newest first.
     *
     * @return \Illuminate\Support\Collection<int, ChangeSet>
     */
    public static function listOfAuthor(LoginUser $user, ?string $status, int $limit, int $offset): \Illuminate\Support\Collection
    {
        static::expire();
        $query = ChangeSet::query()->where('author_user_id', intval($user->base_user_id))->orderByDesc('id');
        if (isset($status)) {
            $query->where('status', $status);
        }
        return $query->skip($offset)->take($limit)->get();
    }

    /**
     * The draft of the user that makes a table of this name, still waiting (null: none).
     */
    public static function waitingTable(string $name, LoginUser $user): ?ChangeSet
    {
        $set = ChangeSet::query()->whereIn('status', [ChangeSet::DRAFT, ChangeSet::CONFLICT])
            ->where('author_user_id', intval($user->base_user_id))
            ->whereIn('id', ChangeSetItem::query()->select('change_set_id')->where('kind', 'table')->where('op', 'create')->where('target', $name))
            ->orderByDesc('id')->first();
        return $set instanceof ChangeSet ? $set : null;
    }

    /**
     * The drafts that waited longer than their time: expired (nothing made). Done when the change
     * sets are read, so no schedule is needed.
     *
     * @return int how many
     */
    public static function expire(): int
    {
        if (!ChangeSet::tableExists()) {
            return 0;
        }
        $count = 0;
        $sets = ChangeSet::query()->whereIn('status', ChangeSet::OPEN)->whereNotNull('expires_at')->where('expires_at', '<', now())->limit(100)->get();
        foreach ($sets as $set) {
            // only when it still waits (a decision at the same time wins); the request is not kept
            if (!$set->claim(ChangeSet::OPEN, ['status' => ChangeSet::EXPIRED, 'replay' => null])) {
                continue;
            }
            static::log('expire', $set, null);
            static::expired($set);
            $count++;
        }
        return $count;
    }

    /**
     * Tell the one who asked that a draft expired.
     */
    protected static function expired(ChangeSet $set): void
    {
        ChangeSetNotices::toAuthor($set, 'expired');
    }

    /**
     * The AI of a change: the client of MCP and the key (never the key itself).
     *
     * @return array<string, mixed>
     */
    protected static function aiContext(LoginUser $user): array
    {
        $context = ['via' => 'mcp', 'client' => McpClients::of($user)];
        try {
            $token = $user->token();
            if ($token instanceof \Exceedone\Exment\Auth\UserApiKeyToken) {
                $context['api_key_id'] = intval($token->key()->id);
            }
        } catch (\Throwable $e) {
            // nothing: the client is enough
        }
        return $context;
    }

    /**
     * Keep a step of a change set in the operation log: its number only (not what was asked).
     */
    public static function log(string $action, ChangeSet $set, ?LoginUser $user): void
    {
        if (!isset($user)) {
            /** @var LoginUser|null $user */
            $user = isset($set->author_user_id) ? LoginUser::query()->where('base_user_id', intval($set->author_user_id))->orderBy('id')->first() : null;
        }
        if (!isset($user)) {
            return;
        }
        TableBuilder::log('change_set/' . $action, ['change_set' => $set->id], $user);
    }
}
