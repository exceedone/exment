<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AccessReview;
use Exceedone\Exment\Model\AccessReviewItem;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Services\Guest\GuestDaily;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The periodic review of the users and their permissions (ISS00151, stage 2; ISMS asks for it).
 *
 * A system administrator starts a review: every person who may sign in (not a guest, not stopped)
 * is written down as they are (role groups, organizations, last sign-in, API keys, administrator),
 * and given to a reviewer: the reviewer chosen for one of the person's organizations, else the
 * system administrators. The reviewers are told by mail. Each one decides, for each person: keep,
 * remove (the access should go), change (it should be changed), with a comment. Nothing is changed
 * by the review itself: a system administrator acts on what was decided (a person to remove may be
 * stopped from the page). Closed, the review is kept, and it is in the IT audit report.
 */
class AccessReviews
{
    public const FEATURE = 'access_review';

    public static function enabled(): bool
    {
        try {
            return Features::enabled(static::FEATURE) && Schema::hasTable('access_reviews');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Start a review.
     *
     * @param array<int, int> $reviewers organization id => base user id of its reviewer
     */
    public static function start(string $name, ?Carbon $dueOn, array $reviewers, ?int $byUserId): AccessReview
    {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException(strval(exmtrans('access_review.name_required')));
        }
        $review = DB::transaction(function () use ($name, $dueOn, $reviewers, $byUserId) {
            /** @var AccessReview $review */
            $review = AccessReview::query()->create([
                'name' => mb_substr($name, 0, 256),
                'status' => AccessReview::OPEN,
                'due_on' => isset($dueOn) ? $dueOn->toDateString() : null,
                'created_user_id' => $byUserId,
            ]);
            $guests = GuestPolicy::guestUserIds();
            $admins = AccountSuspensions::administratorIds();
            $people = LoginUser::query()->whereNull('suspended_at')->pluck('base_user_id')->map(fn ($id) => intval($id))->unique()->values()->all();
            $people = array_values(array_diff($people, $guests));
            $groupNames = RoleGroup::query()->pluck('role_group_view_name', 'id')->all();
            $orgModel = getModelName(SystemTableName::ORGANIZATION);
            $orgNames = $orgModel::query()->withoutGlobalScopes()->get()->mapWithKeys(fn ($org) => [intval($org->id) => strval($org->getValue('organization_name'))])->all();
            $pivot = strval(CustomRelation::getRelationNameByTables(SystemTableName::ORGANIZATION, SystemTableName::USER));
            foreach ($people as $userId) {
                $orgs = DB::table($pivot)->where('child_id', $userId)->pluck('parent_id')->map(fn ($id) => intval($id))->all();
                $groups = RoleGroupUserOrganization::query()
                    ->where(function ($query) use ($userId, $orgs) {
                        $query->where(function ($q) use ($userId) {
                            $q->where('role_group_user_org_type', SystemTableName::USER)->where('role_group_target_id', $userId);
                        })->orWhere(function ($q) use ($orgs) {
                            $q->where('role_group_user_org_type', SystemTableName::ORGANIZATION)->whereIn('role_group_target_id', $orgs);
                        });
                    })->distinct()->pluck('role_group_id')->map(fn ($id) => intval($id))->all();
                $reviewer = null;
                foreach ($orgs as $org) {
                    if (isset($reviewers[$org]) && intval($reviewers[$org]) !== $userId) {
                        $reviewer = intval($reviewers[$org]);
                        break;
                    }
                }
                $last = GuestDaily::lastSignIn($userId);
                AccessReviewItem::query()->create([
                    'access_review_id' => $review->id,
                    'base_user_id' => $userId,
                    'reviewer_user_id' => $reviewer,
                    'snapshot' => [
                        'role_groups' => array_values(array_filter(array_map(fn ($id) => $groupNames[$id] ?? null, $groups))),
                        'organizations' => array_values(array_filter(array_map(fn ($id) => $orgNames[$id] ?? null, $orgs))),
                        'last_sign_in' => isset($last) ? $last->toDateTimeString() : null,
                        'api_keys' => static::activeKeys($userId),
                        'administrator' => in_array($userId, $admins, true),
                    ],
                ]);
            }
            return $review;
        });
        static::tellReviewers($review);
        return $review;
    }

    /** The API keys of a person that may be used now. */
    protected static function activeKeys(int $userId): int
    {
        if (!Schema::hasTable('user_api_keys')) {
            return 0;
        }
        return intval(DB::table('user_api_keys')->where('user_id', $userId)->whereNull('revoked_at')->where('expires_at', '>', Carbon::now())->count());
    }

    /**
     * Whether a user is a system administrator (sees and decides every item, starts and closes).
     *
     * @param mixed $user a login user
     */
    public static function isAdministrator($user): bool
    {
        return $user instanceof LoginUser && AccountSuspensions::isAdministratorLogin($user);
    }

    /**
     * The items a user looks at: all for a system administrator, else those given to them.
     *
     * @return \Illuminate\Support\Collection<int, AccessReviewItem>
     */
    public static function itemsFor(AccessReview $review, LoginUser $user): \Illuminate\Support\Collection
    {
        $query = AccessReviewItem::query()->where('access_review_id', $review->id)->orderBy('id');
        if (!static::isAdministrator($user)) {
            $query->where('reviewer_user_id', intval($user->base_user_id));
        }
        return $query->get();
    }

    /** Whether a user may decide an item (the review open; its reviewer, or a system administrator). */
    public static function mayDecide(AccessReview $review, AccessReviewItem $item, LoginUser $user): bool
    {
        if (!$review->isOpen() || intval($item->access_review_id) !== intval($review->id)) {
            return false;
        }
        return static::isAdministrator($user) || intval($item->reviewer_user_id) === intval($user->base_user_id);
    }

    /**
     * Decide an item.
     *
     * @throws \InvalidArgumentException not allowed, or a decision not known
     */
    public static function decide(AccessReview $review, AccessReviewItem $item, string $decision, ?string $comment, LoginUser $user): void
    {
        if (!static::mayDecide($review, $item, $user)) {
            throw new \InvalidArgumentException(strval(exmtrans('access_review.not_allowed')));
        }
        if (!in_array($decision, AccessReviewItem::DECISIONS, true)) {
            throw new \InvalidArgumentException(strval(exmtrans('access_review.not_allowed')));
        }
        $comment = isset($comment) ? trim($comment) : '';
        if ($decision !== AccessReviewItem::KEEP && $comment === '') {
            throw new \InvalidArgumentException(strval(exmtrans('access_review.comment_required')));
        }
        $item->decision = $decision;
        $item->comment = $comment !== '' ? mb_substr($comment, 0, 2000) : null;
        $item->decided_at = Carbon::now();
        $item->decided_user_id = intval($user->base_user_id);
        $item->save();
    }

    /**
     * How far a review is: the items, decided, and by decision.
     *
     * @return array{total: int, decided: int, keep: int, remove: int, change: int}
     */
    public static function progress(AccessReview $review): array
    {
        $query = fn () => AccessReviewItem::query()->where('access_review_id', $review->id);
        $out = ['total' => $query()->count(), 'decided' => $query()->whereNotNull('decision')->count()];
        foreach (AccessReviewItem::DECISIONS as $decision) {
            $out[$decision] = $query()->where('decision', $decision)->count();
        }
        return $out;
    }

    /**
     * Close a review (a system administrator): kept as it is; an item not decided stays so (it is
     * in the report as not decided).
     */
    public static function close(AccessReview $review, LoginUser $user): void
    {
        if (!static::isAdministrator($user) || !$review->isOpen()) {
            throw new \InvalidArgumentException(strval(exmtrans('access_review.not_allowed')));
        }
        $review->status = AccessReview::CLOSED;
        $review->closed_at = Carbon::now();
        $review->closed_user_id = intval($user->base_user_id);
        $review->save();
    }

    /** The reviewers (and the system administrators for the items without one) are told by mail. */
    protected static function tellReviewers(AccessReview $review): void
    {
        $model = getModelName(SystemTableName::USER);
        $reviewerIds = AccessReviewItem::query()->where('access_review_id', $review->id)->whereNotNull('reviewer_user_id')
            ->distinct()->pluck('reviewer_user_id')->map(fn ($id) => intval($id))->all();
        if (AccessReviewItem::query()->where('access_review_id', $review->id)->whereNull('reviewer_user_id')->exists()) {
            $reviewerIds = array_merge($reviewerIds, AccountSuspensions::administratorIds());
        }
        try {
            static::ensureMailTemplate();
            foreach ($model::query()->withoutGlobalScopes()->whereIn('id', array_values(array_unique($reviewerIds)))->get() as $user) {
                $email = strval($user->getValue('email'));
                if ($email === '') {
                    continue;
                }
                MailSender::make(MailKeyName::ACCESS_REVIEW, $email)
                    ->prms([
                        'user_name' => strval($user->getValue('user_name')),
                        'review_name' => $review->name,
                        'due_on' => isset($review->due_on) ? $review->due_on->format('Y-m-d') : '-',
                        'review_url' => admin_urls('access_reviews', $review->id),
                    ])
                    ->send();
            }
        } catch (\Throwable $e) {
            \Log::error($e);
        }
    }

    public static function ensureMailTemplate(): void
    {
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        if ($model::withoutGlobalScopes()->where('value->mail_key_name', MailKeyName::ACCESS_REVIEW)->exists()) {
            return;
        }
        CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->setValue([
            'mail_key_name' => MailKeyName::ACCESS_REVIEW,
            'mail_view_name' => exmtrans('access_review.mail.view_name'),
            'mail_template_type' => 'body',
            'mail_subject' => exmtrans('access_review.mail.subject'),
            'mail_body' => exmtrans('access_review.mail.body'),
        ])->save();
    }
}
