<?php

namespace Exceedone\Exment\Controllers;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AccessReview;
use Exceedone\Exment\Model\AccessReviewItem;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\AccessReviews;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\Storage\ValueKey;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The periodic review of the users and their permissions (ISS00151, stage 2): the system
 * administrators start and close reviews and see everything; a reviewer sees the people given to
 * them and decides. While the feature is off, the URLs are not there (Features).
 */
class AccessReviewController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('access_review.header'), exmtrans('access_review.header'), exmtrans('access_review.description'), 'fa-calendar-check-o');
    }

    protected static function me(): LoginUser
    {
        $user = \Exment::user();
        if (!($user instanceof LoginUser) || !AccessReviews::enabled() || \Exceedone\Exment\Services\Guest\GuestPolicy::is($user)) {
            abort(403);
        }
        return $user;
    }

    public function index(Request $request, Content $content): Content
    {
        $user = static::me();
        $admin = AccessReviews::isAdministrator($user);
        $query = AccessReview::query()->orderByDesc('id')->limit(100);
        if (!$admin) {
            $mine = AccessReviewItem::query()->where('reviewer_user_id', intval($user->base_user_id))->distinct()->pluck('access_review_id');
            $query->whereIn('id', $mine);
        }
        $reviews = $query->get();
        $this->AdminContent($content);
        $content->row(view('exment::access_review.index', [
            'admin' => $admin,
            'reviews' => $reviews,
            'progress' => $reviews->mapWithKeys(fn ($review) => [$review->id => AccessReviews::progress($review, $user)])->all(),
            'organizations' => $admin ? getModelName(SystemTableName::ORGANIZATION)::query()->withoutGlobalScopes()->orderBy('id')->get() : collect(),
            'settings' => AccessReviews::settings(),
            'reviewerUsers' => $admin ? getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->whereIn('id', array_values(AccessReviews::settings()['reviewers']))->get()->keyBy('id') : collect(),
        ]));
        return $content;
    }

    public function start(Request $request): \Illuminate\Http\RedirectResponse
    {
        $user = static::me();
        if (!AccessReviews::isAdministrator($user)) {
            abort(403);
        }
        $request->validate([
            'name' => 'required|string|max:256',
            'due_on' => 'nullable|date|after_or_equal:today',
            'reviewers' => 'nullable|array',
        ]);
        $reviewers = [];
        foreach ((array) $request->get('reviewers', []) as $orgId => $text) {
            $login = static::findUser(trim(strval($text)));
            if (isset($login) && is_numeric($orgId)) {
                $reviewers[intval($orgId)] = intval($login->base_user_id);
            }
        }
        // kept: the reviewers of the next reviews (also those started by the schedule)
        AccessReviews::save(['reviewers' => $reviewers]);
        try {
            $review = AccessReviews::start(strval($request->get('name')), $request->filled('due_on') ? Carbon::parse(strval($request->get('due_on'))) : null,
                $reviewers, intval($user->base_user_id));
            admin_toastr(exmtrans('access_review.started'));
            return redirect()->to(admin_urls('access_reviews', $review->id));
        } catch (\InvalidArgumentException $e) {
            admin_toastr($e->getMessage(), 'error');
            return redirect()->to(admin_url('access_reviews'));
        }
    }

    /** The settings of the schedule (a system administrator). */
    public function settings(Request $request): \Illuminate\Http\RedirectResponse
    {
        $user = static::me();
        if (!AccessReviews::isAdministrator($user)) {
            abort(403);
        }
        $request->validate([
            'interval_months' => 'required|in:0,6,12',
            'due_days' => 'required|integer|min:1|max:365',
            'remind_days' => 'required|integer|min:0|max:60',
        ]);
        AccessReviews::save($request->only(['interval_months', 'due_days', 'remind_days']));
        admin_toastr(exmtrans('common.message.success_execute'));
        return redirect()->to(admin_url('access_reviews'));
    }

    public function review(Request $request, Content $content, string $id): Content
    {
        $user = static::me();
        /** @var AccessReview $review */
        $review = AccessReview::query()->findOrFail($id);
        $items = AccessReviews::itemsFor($review, $user);
        if (!AccessReviews::isAdministrator($user) && $items->isEmpty()) {
            abort(403);
        }
        $ids = $items->pluck('base_user_id')->merge($items->pluck('reviewer_user_id'))->merge($items->pluck('decided_user_id'))->filter()->unique()->values();
        $this->AdminContent($content);
        $content->row(view('exment::access_review.show', [
            'review' => $review,
            'items' => $items,
            'admin' => AccessReviews::isAdministrator($user),
            // stopped only where it is brought back (the page of the accounts not used)
            'canStop' => \Exceedone\Exment\Services\AccountInactivity::enabled(),
            'progress' => AccessReviews::progress($review, $user),
            'me' => $user,
            'users' => getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->whereIn('id', $ids)->get()->keyBy('id'),
            'stopped' => LoginUser::query()->whereIn('base_user_id', $items->pluck('base_user_id'))->whereNotNull('suspended_at')->pluck('base_user_id')->map(fn ($id) => intval($id))->all(),
        ]));
        return $content;
    }

    /** A review as a CSV file for Excel (a system administrator; stage 4). */
    public function export(string $id): \Symfony\Component\HttpFoundation\Response
    {
        if (!AccessReviews::isAdministrator(static::me())) {
            abort(403);
        }
        /** @var AccessReview $review */
        $review = AccessReview::query()->findOrFail($id);
        $file = 'access-review-' . $review->id . '-' . date('Ymd') . '.csv';
        return response(AccessReviews::csv($review), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $file . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** The decisions of the rows sent (a reviewer, or a system administrator). */
    public function decide(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        $user = static::me();
        /** @var AccessReview $review */
        $review = AccessReview::query()->findOrFail($id);
        $request->validate(['decision' => 'nullable|array', 'comment' => 'nullable|array']);
        $errors = [];
        $saved = 0;
        foreach ((array) $request->get('decision', []) as $itemId => $decision) {
            if (!is_string($decision) || $decision === '') {
                continue;
            }
            /** @var AccessReviewItem|null $item */
            $item = AccessReviewItem::query()->where('access_review_id', $review->id)->find($itemId);
            if (!isset($item)) {
                continue;
            }
            try {
                AccessReviews::decide($review, $item, $decision, strval(array_get((array) $request->get('comment', []), $itemId, '')), $user);
                $saved++;
            } catch (\InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
        }
        if (count($errors) > 0) {
            admin_toastr(implode(' ', array_unique($errors)), 'error');
        } else {
            admin_toastr(exmtrans('access_review.saved', ['count' => $saved]));
        }
        return redirect()->to(admin_urls('access_reviews', $review->id));
    }

    public function close(string $id): \Illuminate\Http\RedirectResponse
    {
        $user = static::me();
        /** @var AccessReview $review */
        $review = AccessReview::query()->findOrFail($id);
        try {
            AccessReviews::close($review, $user);
            admin_toastr(exmtrans('access_review.closed'));
        } catch (\InvalidArgumentException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to(admin_urls('access_reviews', $review->id));
    }

    /** A person decided "remove": stopped (a system administrator; stage 1). */
    public function suspend(Request $request, string $id, string $item): \Illuminate\Http\RedirectResponse
    {
        $user = static::me();
        if (!AccessReviews::isAdministrator($user)) {
            abort(403);
        }
        if (!\Exceedone\Exment\Services\AccountInactivity::enabled()) {
            // no page to bring the account back: not stopped here
            admin_toastr(exmtrans('access_review.stop_needs_inactivity'), 'warning');
            return back();
        }
        /** @var AccessReviewItem $row */
        $row = AccessReviewItem::query()->where('access_review_id', $id)->findOrFail($item);
        /** @var LoginUser|null $login */
        $login = LoginUser::query()->where('base_user_id', $row->base_user_id)->orderBy('id')->first();
        if (isset($login) && $row->decision === AccessReviewItem::REMOVE) {
            /** @var AccessReview $review */
            $review = AccessReview::query()->findOrFail($id);
            try {
                AccountSuspensions::suspend($login, strval(exmtrans('access_review.reason_removed', ['name' => $review->name])) . ($row->comment ? ': ' . $row->comment : ''), intval($user->base_user_id));
                admin_toastr(exmtrans('account_inactivity.suspended'));
            } catch (\InvalidArgumentException $e) {
                admin_toastr($e->getMessage(), 'error');
            }
        }
        return redirect()->to(admin_urls('access_reviews', $id));
    }

    protected static function findUser(string $text): ?LoginUser
    {
        if ($text === '') {
            return null;
        }
        $user = getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->where(function ($query) use ($text) {
            $query->where(ValueKey::of(SystemTableName::USER, 'email'), $text)->orWhere(ValueKey::of(SystemTableName::USER, 'user_code'), $text);
        })->first();
        if (!isset($user)) {
            return null;
        }
        /** @var LoginUser|null $login */
        $login = LoginUser::query()->where('base_user_id', $user->id)->orderBy('id')->first();
        return $login;
    }
}
