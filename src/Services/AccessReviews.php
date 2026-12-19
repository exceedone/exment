<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AccessReview;
use Exceedone\Exment\Model\AccessReviewItem;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Services\Guest\GuestDaily;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Services\Storage\ValueKey;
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

    /**
     * The permissions of the whole site that are wide (stage 4): a person with one of them, through
     * a role group, is marked on the review and in its file. "system" is not here: the system
     * administrators have their own mark.
     */
    public const WIDE_PERMISSIONS = [
        Permission::CUSTOM_TABLE,
        Permission::CUSTOM_VALUE_EDIT_ALL,
        Permission::LOGIN_USER,
        Permission::API_ALL,
        Permission::PLUGIN_ALL,
        Permission::ROLE_GROUP_ALL,
        Permission::ROLE_GROUP_PERMISSION,
        Permission::ROLE_GROUP_USER_ORGANIZATION,
    ];

    /** An API key that may be used but was not for so many days is "not used" (stage 4). */
    public const UNUSED_KEY_DAYS = 90;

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
    public static function start(string $name, ?Carbon $dueOn, array $reviewers, ?int $byUserId, bool $automatic = false): AccessReview
    {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException(strval(exmtrans('access_review.name_required')));
        }
        $review = DB::transaction(function () use ($name, $dueOn, $reviewers, $byUserId, $automatic) {
            /** @var AccessReview $review */
            $review = AccessReview::query()->create([
                'automatic' => $automatic,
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
            $wideByGroup = static::widePermissionsByGroup();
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
                        'unused_api_keys' => static::unusedKeys($userId),
                        'administrator' => in_array($userId, $admins, true),
                        'wide' => static::wideOf($groups, $wideByGroup),
                    ],
                ]);
            }
            return $review;
        });
        static::tellReviewers($review);
        return $review;
    }

    public const DEFAULTS = [
        // 0: started by hand only; 6, 12: every so many months
        'interval_months' => 0,
        'due_days' => 30,
        'remind_days' => 7,
        // organization id => base user id of its reviewer (kept from the last review started)
        'reviewers' => [],
    ];

    /**
     * The settings (System "access_review").
     *
     * @return array{interval_months: int, due_days: int, remind_days: int, reviewers: array<int, int>}
     */
    public static function settings(): array
    {
        $value = System::access_review();
        $value = is_string($value) ? json_decode($value, true) : json_decode(json_encode($value) ?: '[]', true);
        $value = is_array($value) ? $value : [];
        $reviewers = [];
        foreach ((array)($value['reviewers'] ?? []) as $org => $user) {
            if (is_numeric($org) && is_numeric($user)) {
                $reviewers[intval($org)] = intval($user);
            }
        }
        $interval = intval($value['interval_months'] ?? 0);
        return [
            'interval_months' => in_array($interval, [0, 6, 12], true) ? $interval : 0,
            'due_days' => max(1, min(365, intval($value['due_days'] ?? static::DEFAULTS['due_days']))),
            'remind_days' => max(0, min(60, intval($value['remind_days'] ?? static::DEFAULTS['remind_days']))),
            'reviewers' => $reviewers,
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function save(array $values): void
    {
        $now = static::settings();
        $merged = array_merge($now, array_intersect_key($values, $now));
        System::access_review([
            'interval_months' => intval($merged['interval_months']),
            'due_days' => intval($merged['due_days']),
            'remind_days' => intval($merged['remind_days']),
            'reviewers' => (object) array_map('intval', (array) $merged['reviewers']),
        ]);
    }

    /**
     * Every night (exment:access-review): a review started when its time has come (every 6 or 12
     * months after the last one, with the reviewers kept), and the reviewers reminded before the
     * due date of an open review (once; those who have people not decided).
     *
     * @return array{started: int, reminded: int}
     */
    public static function runSchedule(?Carbon $now = null): array
    {
        $result = ['started' => 0, 'reminded' => 0];
        if (!static::enabled()) {
            return $result;
        }
        $now = $now ?? Carbon::now();
        $settings = static::settings();
        if ($settings['interval_months'] > 0) {
            /** @var AccessReview|null $last */
            $last = AccessReview::query()->orderByDesc('created_at')->orderByDesc('id')->first();
            if (!isset($last) || !isset($last->created_at)
                || $last->created_at->copy()->addMonthsNoOverflow($settings['interval_months'])->startOfDay()->lessThanOrEqualTo($now)) {
                static::start(strval(exmtrans('access_review.auto_name', ['date' => $now->format('Y-m-d')])), $now->copy()->addDays($settings['due_days']),
                    $settings['reviewers'], null, true);
                $result['started']++;
            }
        }
        if ($settings['remind_days'] > 0) {
            $limit = $now->copy()->startOfDay()->addDays($settings['remind_days']);
            $reviews = AccessReview::query()->where('status', AccessReview::OPEN)->whereNull('reminded_at')->whereNotNull('due_on')
                ->where('due_on', '<=', $limit->toDateString())->get();
            foreach ($reviews as $review) {
                /** @var AccessReview $review */
                static::remind($review);
                $review->reminded_at = $now;
                $review->save();
                $result['reminded']++;
            }
        }
        return $result;
    }

    /** The reviewers who have people not decided are told (the administrators for those without a reviewer). */
    protected static function remind(AccessReview $review): void
    {
        $open = AccessReviewItem::query()->where('access_review_id', $review->id)->whereNull('decision');
        $ids = (clone $open)->whereNotNull('reviewer_user_id')->distinct()->pluck('reviewer_user_id')->map(fn ($id) => intval($id))->all();
        if ((clone $open)->whereNull('reviewer_user_id')->exists()) {
            $ids = array_merge($ids, AccountSuspensions::administratorIds());
        }
        static::mail(MailKeyName::ACCESS_REVIEW_REMIND, $review, $ids);
    }

    /**
     * The wide permissions of each role group (its permissions of the whole site).
     *
     * @return array<int, string[]> role group id => permissions
     */
    public static function widePermissionsByGroup(): array
    {
        $wide = [];
        foreach (RoleGroupPermission::query()->where('role_group_permission_type', RoleType::SYSTEM)->get() as $row) {
            $permissions = $row->permissions;
            if (is_string($permissions)) {
                $permissions = json_decode($permissions, true);
            }
            $found = array_values(array_intersect(static::WIDE_PERMISSIONS, array_map('strval', (array) $permissions)));
            if (count($found) > 0) {
                $id = intval($row->role_group_id);
                $wide[$id] = array_values(array_unique(array_merge($wide[$id] ?? [], $found)));
            }
        }
        return $wide;
    }

    /**
     * The wide permissions a person has through their role groups, in the order of WIDE_PERMISSIONS.
     *
     * @param int[] $groups
     * @param array<int, string[]> $wideByGroup
     * @return string[]
     */
    public static function wideOf(array $groups, array $wideByGroup): array
    {
        $found = [];
        foreach ($groups as $group) {
            $found = array_merge($found, $wideByGroup[intval($group)] ?? []);
        }
        return array_values(array_filter(static::WIDE_PERMISSIONS, fn ($permission) => in_array($permission, $found, true)));
    }

    /** The name of a wide permission, as on the page of the role groups. */
    public static function widePermissionLabel(string $permission): string
    {
        $group = in_array($permission, Permission::AVAILABLE_ACCESS_ROLE_GROUP, true) ? 'role_type_option_role_group' : 'role_type_option_system';
        return strval(exmtrans("role_group.$group.$permission.label"));
    }

    /** The API keys of a person that may be used, but were not for UNUSED_KEY_DAYS days (or never). */
    protected static function unusedKeys(int $userId): int
    {
        if (!Schema::hasTable('user_api_keys')) {
            return 0;
        }
        $since = Carbon::now()->subDays(static::UNUSED_KEY_DAYS);
        return intval(DB::table('user_api_keys')->where('user_id', $userId)->whereNull('revoked_at')->where('expires_at', '>', Carbon::now())
            ->where(function ($query) use ($since) {
                $query->whereNull('last_used_at')->orWhere('last_used_at', '<', $since);
            })->count());
    }

    /**
     * A review as a CSV file for Excel (UTF-8 with a BOM): one row a person, as written down when
     * the review started, with what was decided. Only for a system administrator (the controller).
     */
    public static function csv(AccessReview $review): string
    {
        $items = AccessReviewItem::query()->where('access_review_id', $review->id)->orderBy('id')->get();
        $ids = $items->pluck('base_user_id')->merge($items->pluck('reviewer_user_id'))->merge($items->pluck('decided_user_id'))->filter()->unique()->values();
        $users = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->whereIn('id', $ids)->get()->keyBy('id');
        $name = function ($id) use ($users) {
            if (!isset($id)) {
                return '';
            }
            $user = $users[$id] ?? null;
            return isset($user) ? strval($user->getValue('user_name')) : '#' . $id;
        };
        $code = fn ($id) => isset($id, $users[$id]) ? strval($users[$id]->getValue('user_code')) : '';
        $t = fn (string $key) => strval(exmtrans("access_review.$key"));

        $rows = [[
            $t('person'), $t('user_code'), $t('organizations'), $t('role_groups'), $t('administrator'), $t('wide'),
            $t('last_sign_in'), $t('api_keys'), $t('unused_api_keys_column'), $t('reviewer'), $t('decision'), $t('comment'), $t('decided_by'), $t('decided_at'),
        ]];
        foreach ($items as $item) {
            $s = (array) $item->snapshot;
            $rows[] = [
                $name($item->base_user_id),
                $code($item->base_user_id),
                implode(' / ', (array) ($s['organizations'] ?? [])),
                implode(' / ', (array) ($s['role_groups'] ?? [])),
                !empty($s['administrator']) ? $t('yes') : '',
                implode(' / ', array_map(fn ($p) => static::widePermissionLabel(strval($p)), (array) ($s['wide'] ?? []))),
                isset($s['last_sign_in']) ? substr(strval($s['last_sign_in']), 0, 10) : $t('never'),
                strval(intval($s['api_keys'] ?? 0)),
                strval(intval($s['unused_api_keys'] ?? 0)),
                isset($item->reviewer_user_id) ? $name($item->reviewer_user_id) : $t('administrators'),
                isset($item->decision) ? $t('decisions.' . $item->decision) : $t('undecided'),
                strval($item->comment ?? ''),
                $name($item->decided_user_id),
                isset($item->decided_at) ? $item->decided_at->format('Y-m-d H:i') : '',
            ];
        }

        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            return '';
        }
        foreach ($rows as $row) {
            // a cell that a spreadsheet would read as a formula is kept as text
            fputcsv($out, array_map(fn ($cell) => preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'" . $cell : $cell, $row), ',', '"', '');
        }
        rewind($out);
        $csv = strval(stream_get_contents($out));
        fclose($out);
        return "\xEF\xBB\xBF" . $csv;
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

    /**
     * Whether a user may decide an item: the review open; its reviewer, or a system administrator;
     * never one's own row (an administrator's row is decided by another administrator; on a site
     * with one administrator, it stays not decided, and the report says so).
     */
    public static function mayDecide(AccessReview $review, AccessReviewItem $item, LoginUser $user): bool
    {
        if (!$review->isOpen() || intval($item->access_review_id) !== intval($review->id)) {
            return false;
        }
        if (static::isOwn($item, $user)) {
            return false;
        }
        return static::isAdministrator($user) || intval($item->reviewer_user_id) === intval($user->base_user_id);
    }

    /** Whether the login user has people to review in an open review (the menu shows the page). */
    public static function hasOpenItems(): bool
    {
        $user = \Exment::user();
        if (!($user instanceof LoginUser) || !static::enabled()) {
            return false;
        }
        return boolval(System::requestSession('access_review_open_items', function () use ($user) {
            return AccessReviewItem::query()->where('reviewer_user_id', intval($user->base_user_id))
                ->whereIn('access_review_id', AccessReview::query()->where('status', AccessReview::OPEN)->select('id'))->exists();
        }));
    }

    public static function isOwn(AccessReviewItem $item, LoginUser $user): bool
    {
        return intval($item->base_user_id) === intval($user->base_user_id);
    }

    /**
     * Decide an item.
     *
     * @throws \InvalidArgumentException not allowed, or a decision not known
     */
    public static function decide(AccessReview $review, AccessReviewItem $item, string $decision, ?string $comment, LoginUser $user): void
    {
        if (static::isOwn($item, $user)) {
            throw new \InvalidArgumentException(strval(exmtrans('access_review.not_own')));
        }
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
    public static function progress(AccessReview $review, ?LoginUser $for = null): array
    {
        // a reviewer: the counts of their own people only (not the whole review)
        $mine = isset($for) && !static::isAdministrator($for) ? intval($for->base_user_id) : null;
        $query = fn () => AccessReviewItem::query()->where('access_review_id', $review->id)
            ->when(isset($mine), fn ($q) => $q->where('reviewer_user_id', $mine));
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
        $ids = AccessReviewItem::query()->where('access_review_id', $review->id)->whereNotNull('reviewer_user_id')
            ->distinct()->pluck('reviewer_user_id')->map(fn ($id) => intval($id))->all();
        if (AccessReviewItem::query()->where('access_review_id', $review->id)->whereNull('reviewer_user_id')->exists()) {
            $ids = array_merge($ids, AccountSuspensions::administratorIds());
        }
        static::mail(MailKeyName::ACCESS_REVIEW, $review, $ids);
    }

    /**
     * @param array<int, int> $userIds
     */
    protected static function mail(string $key, AccessReview $review, array $userIds): void
    {
        $model = getModelName(SystemTableName::USER);
        try {
            static::ensureMailTemplates();
            foreach ($model::query()->withoutGlobalScopes()->whereIn('id', array_values(array_unique($userIds)))->get() as $user) {
                $email = strval($user->getValue('email'));
                if ($email === '') {
                    continue;
                }
                MailSender::make($key, $email)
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

    public static function ensureMailTemplates(): void
    {
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        foreach ([MailKeyName::ACCESS_REVIEW => 'mail', MailKeyName::ACCESS_REVIEW_REMIND => 'mail_remind'] as $key => $words) {
            if ($model::withoutGlobalScopes()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), $key)->exists()) {
                continue;
            }
            CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->setValue([
                'mail_key_name' => $key,
                'mail_view_name' => exmtrans("access_review.{$words}.view_name"),
                'mail_template_type' => 'body',
                'mail_subject' => exmtrans("access_review.{$words}.subject"),
                'mail_body' => exmtrans("access_review.{$words}.body"),
            ])->save();
        }
    }
}
