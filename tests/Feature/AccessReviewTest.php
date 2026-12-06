<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AccessReview;
use Exceedone\Exment\Model\AccessReviewItem;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AccessReviews;
use Exceedone\Exment\Services\AccountSuspensions;
use Exceedone\Exment\Services\AuditReport\AuditReport;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * The periodic review of the permissions (ISS00151, stage 2): a review writes down every person who
 * may sign in and gives them to the reviewer of their organization (else the administrators);
 * a reviewer sees and decides only theirs; remove and change need a comment; a closed review is
 * kept and is in the IT audit report; a person to remove may be stopped; off at first.
 */
class AccessReviewTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->turn(true);
        Notification::fake();
        $this->be($this->admin());
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([AccessReviews::FEATURE => ['enabled' => $on, 'role_groups' => null], \Exceedone\Exment\Services\AccountInactivity::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail();
    }

    /**
     * A review where user1 reviews the people of one organization of user2.
     *
     * @return array{0: AccessReview, 1: LoginUser, 2: LoginUser}
     */
    protected function started(): array
    {
        $reviewer = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER1)->firstOrFail();
        $person = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER2)->firstOrFail();
        $pivot = \Exceedone\Exment\Model\CustomRelation::getRelationNameByTables(SystemTableName::ORGANIZATION, SystemTableName::USER);
        $org = \DB::table($pivot)->where('child_id', $person->base_user_id)->value('parent_id');
        if (!isset($org)) {
            $orgModel = getModelName(SystemTableName::ORGANIZATION);
            $made = new $orgModel();
            $made->setValue(['organization_code' => 'iss00151_' . uniqid(), 'organization_name' => 'iss00151']);
            $made->save();
            $org = $made->id;
            \DB::table($pivot)->insert(['parent_id' => $org, 'child_id' => $person->base_user_id]);
        }
        $review = AccessReviews::start('2027 H1', Carbon::today()->addDays(14), [intval($org) => intval($reviewer->base_user_id)], intval($this->admin()->base_user_id));
        return [$review, $reviewer, $person];
    }

    public function testAReviewWritesDownThePeopleAndGivesThemToTheirReviewer(): void
    {
        [$review, $reviewer, $person] = $this->started();
        $items = AccessReviewItem::query()->where('access_review_id', $review->id)->get();
        $this->assertGreaterThan(1, $items->count());
        /** @var AccessReviewItem|null $item */
        $item = $items->firstWhere('base_user_id', $person->base_user_id);
        $this->assertNotNull($item);
        $this->assertSame(intval($reviewer->base_user_id), intval($item->reviewer_user_id));
        $this->assertArrayHasKey('role_groups', $item->snapshot);
        $this->assertArrayHasKey('last_sign_in', $item->snapshot);
        // the reviewer is not given themselves
        $self = $items->firstWhere('base_user_id', $reviewer->base_user_id);
        $this->assertNotSame(intval($reviewer->base_user_id), intval(optional($self)->reviewer_user_id));
        // the reviewer sees only theirs; the administrator all
        $this->assertTrue(AccessReviews::itemsFor($review, $reviewer)->every(fn ($i) => intval($i->reviewer_user_id) === intval($reviewer->base_user_id)));
        $this->assertSame($items->count(), AccessReviews::itemsFor($review, $this->admin())->count());
    }

    public function testDecisionsAComment(): void
    {
        [$review, $reviewer, $person] = $this->started();
        /** @var AccessReviewItem|null $item */
        $item = AccessReviewItem::query()->where('access_review_id', $review->id)->where('base_user_id', $person->base_user_id)->firstOrFail();
        // remove needs a comment
        try {
            AccessReviews::decide($review, $item, AccessReviewItem::REMOVE, ' ', $reviewer);
            $this->fail('refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(strval(exmtrans('access_review.comment_required')), $e->getMessage());
        }
        // an item given to someone else: not the reviewer's
        $other = AccessReviewItem::query()->where('access_review_id', $review->id)->where(function ($q) use ($reviewer) {
            $q->whereNull('reviewer_user_id')->orWhere('reviewer_user_id', '<>', $reviewer->base_user_id);
        })->firstOrFail();
        $this->assertFalse(AccessReviews::mayDecide($review, $other, $reviewer));

        // the page, as the reviewer
        $this->be($reviewer);
        System::clearRequestSession();
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_urls('access_reviews', $review->id))->assertOk()->assertSee('data-access-review-item="' . $item->id . '"', false)
            ->assertDontSee('data-access-review-item="' . $other->id . '"', false);
        $this->post(admin_urls('access_reviews', $review->id, 'decide'), ['decision' => [$item->id => 'remove'], 'comment' => [$item->id => 'Moved to a partner']])->assertRedirect();
        $this->assertSame(AccessReviewItem::REMOVE, $item->refresh()->decision);
        $this->assertSame(intval($reviewer->base_user_id), intval($item->decided_user_id));
        // a reviewer may not close
        $this->post(admin_urls('access_reviews', $review->id, 'close'))->assertRedirect();
        $this->assertTrue($review->refresh()->isOpen());
        $this->flushHeaders();

        // the accounts not used off: no page to bring one back, so no [stop] (and the route refuses)
        $this->be($this->admin());
        System::clearRequestSession();
        Features::save([\Exceedone\Exment\Services\AccountInactivity::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        Features::reset();
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_urls('access_reviews', $review->id))->assertOk()->assertSee('data-access-review-no-stop="' . $item->id . '"', false)
            ->assertDontSee(admin_urls('access_reviews', $review->id, 'items', $item->id, 'suspend'), false);
        $this->flushHeaders();
        $this->post(admin_urls('access_reviews', $review->id, 'items', $item->id, 'suspend'))->assertRedirect();
        $this->assertFalse(AccountSuspensions::isSuspended($person->refresh()));
        Features::save([\Exceedone\Exment\Services\AccountInactivity::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        Features::reset();

        // the administrator stops the person to remove, and closes
        $this->be($this->admin());
        System::clearRequestSession();
        $this->post(admin_urls('access_reviews', $review->id, 'items', $item->id, 'suspend'))->assertRedirect();
        $this->assertTrue(AccountSuspensions::isSuspended($person->refresh()));
        AccessReviews::close($review, $this->admin());
        $this->assertFalse($review->refresh()->isOpen());
        // closed: nothing more is decided
        $this->assertFalse(AccessReviews::mayDecide($review, $item, $this->admin()));

        // in the IT audit report of the period
        $report = new AuditReport(Carbon::today()->subDay(), Carbon::today());
        $section = $report->section('access_reviews');
        $this->assertNotEmpty($section['rows']);
        $this->assertContains('Moved to a partner', array_merge(...$section['rows']));
    }

    public function testNobodyDecidesTheirOwnRowAnAdministratorNeither(): void
    {
        [$review, $reviewer] = $this->started();
        $admin = $this->admin();
        /** @var AccessReviewItem $own */
        $own = AccessReviewItem::query()->where('access_review_id', $review->id)->where('base_user_id', $admin->base_user_id)->firstOrFail();
        $this->assertFalse(AccessReviews::mayDecide($review, $own, $admin));
        try {
            AccessReviews::decide($review, $own, AccessReviewItem::KEEP, null, $admin);
            $this->fail('refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(strval(exmtrans('access_review.not_own')), $e->getMessage());
        }
        // the page: no choice on one's own row
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_urls('access_reviews', $review->id))->assertOk()->assertSee('data-access-review-own="' . $own->id . '"', false);
        $this->flushHeaders();
        // closed with it not decided: in the report as not decided
        AccessReviews::close($review, $admin);
        $this->assertNull($own->refresh()->decision);

        // a reviewer sees the counts of theirs only
        [$second, $reviewer] = $this->started();
        $mine = AccessReviewItem::query()->where('access_review_id', $second->id)->where('reviewer_user_id', $reviewer->base_user_id)->count();
        $this->assertSame($mine, AccessReviews::progress($second, $reviewer)['total']);
        $this->assertGreaterThan($mine, AccessReviews::progress($second, $admin)['total']);
    }

    public function testAReviewerSeesTheMenuOthersDoNot(): void
    {
        [$review, $reviewer] = $this->started();
        $link = 'href="' . admin_url('access_reviews') . '"';
        // a reviewer who is not a system administrator: the menu row of the reviews
        $this->be($reviewer);
        System::clearRequestSession();
        $this->get(admin_url(''))->assertOk()->assertSee($link, false);
        // a user who reviews nothing: no row
        $this->be(LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER2)->firstOrFail());
        System::clearRequestSession();
        $this->get(admin_url(''))->assertOk()->assertDontSee($link, false);
    }

    public function testAGuestIsNotLetIn(): void
    {
        $guest = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER2)->firstOrFail();
        // a guest who may come in (the guests on, before its end): not let in here
        Features::save([\Exceedone\Exment\Services\Guest\GuestPolicy::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::guest_policy(['require_2factor' => false]);
        \DB::table('login_users')->where('id', $guest->id)->update(['user_type' => \Exceedone\Exment\Services\Guest\GuestPolicy::GUEST]);
        \Exceedone\Exment\Model\GuestProfile::query()->create(['login_user_id' => $guest->id, 'base_user_id' => $guest->base_user_id, 'expires_at' => Carbon::now()->addDays(30)]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->be(LoginUser::where('id', $guest->id)->firstOrFail());
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('access_reviews'))->assertForbidden();
    }

    public function testStartedOnScheduleAndRemindedBeforeTheDueDate(): void
    {
        AccessReviews::save(['interval_months' => 6, 'due_days' => 30, 'remind_days' => 7]);
        System::clearCache();
        $now = Carbon::now();
        $first = AccessReviews::runSchedule($now);
        $this->assertSame(1, $first['started']);
        /** @var AccessReview $review */
        $review = AccessReview::query()->orderByDesc('id')->firstOrFail();
        $this->assertTrue($review->automatic);
        $this->assertSame($now->copy()->addDays(30)->toDateString(), $review->due_on->toDateString());
        // not again the same day, nor reminded yet
        $this->assertSame(['started' => 0, 'reminded' => 0], AccessReviews::runSchedule($now));
        // a week before the due date: reminded once
        $this->assertSame(1, AccessReviews::runSchedule($now->copy()->addDays(24))['reminded']);
        $this->assertNotNull($review->refresh()->reminded_at);
        $this->assertSame(0, AccessReviews::runSchedule($now->copy()->addDays(25))['reminded']);
        // six months after: the next one
        $this->assertSame(1, AccessReviews::runSchedule($now->copy()->addMonthsNoOverflow(6)->addDay())['started']);
        // the menu shows the page to a reviewer who has people to review
        [, $reviewer] = $this->started();
        $this->be($reviewer);
        System::clearRequestSession();
        $this->assertTrue(AccessReviews::hasOpenItems());
    }

    /**
     * Stage 4: a person with a wide permission of the whole site through a role group is marked,
     * the API keys not used for 90 days are counted, and a system administrator gets the review
     * as a CSV file for Excel; a reviewer does not.
     */
    public function testWidePermissionsKeysNotUsedAndTheFileOfAReview(): void
    {
        $person = LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_USER2)->firstOrFail();
        $group = \Exceedone\Exment\Model\RoleGroup::create(['role_group_name' => 'access_review_wide', 'role_group_view_name' => 'access review wide']);
        \Exceedone\Exment\Model\RoleGroupPermission::create([
            'role_group_id' => $group->id,
            'role_group_permission_type' => \Exceedone\Exment\Enums\RoleType::SYSTEM,
            'role_group_target_id' => null,
            'permissions' => [\Exceedone\Exment\Enums\Permission::CUSTOM_VALUE_EDIT_ALL, \Exceedone\Exment\Enums\Permission::WORKFLOW],
        ]);
        $member = new \Exceedone\Exment\Model\RoleGroupUserOrganization();
        $member->role_group_id = $group->id;
        $member->role_group_user_org_type = 'user';
        $member->role_group_target_id = $person->base_user_id;
        $member->save();
        $key = fn (string $name, ?Carbon $lastUsed) => \DB::table('user_api_keys')->insert([
            'user_id' => $person->base_user_id, 'name' => $name, 'key_prefix' => 'exm_' . $name, 'key_hash' => hash('sha256', $name . uniqid()),
            'scopes' => '["value_read"]', 'expires_at' => Carbon::now()->addDays(30), 'last_used_at' => $lastUsed,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
        $key('never', null);
        $key('old', Carbon::now()->subDays(AccessReviews::UNUSED_KEY_DAYS + 1));
        $key('recent', Carbon::now()->subDays(3));

        [$review, $reviewer] = $this->started();
        $item = AccessReviewItem::where('access_review_id', $review->id)->where('base_user_id', $person->base_user_id)->firstOrFail();
        $this->assertSame([\Exceedone\Exment\Enums\Permission::CUSTOM_VALUE_EDIT_ALL], $item->snapshot['wide'], 'workflow is not wide');
        $this->assertSame(3, $item->snapshot['api_keys']);
        $this->assertSame(2, $item->snapshot['unused_api_keys'], 'never used, and not for 90 days');
        $plain = AccessReviewItem::where('access_review_id', $review->id)->where('base_user_id', $reviewer->base_user_id)->firstOrFail();
        $this->assertSame([], $plain->snapshot['wide']);

        // the page: the marks
        $this->get(admin_url('access_reviews/' . $review->id))->assertOk()
            ->assertSee('data-access-review-wide="' . $item->id . '"', false)
            ->assertSee('data-access-review-unused-keys="' . $item->id . '"', false)
            ->assertSee('id="access-review-export"', false);

        // the file, for a system administrator
        $response = $this->get(admin_url('access_reviews/' . $review->id . '/export'));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', strval($response->headers->get('Content-Type')));
        $this->assertStringContainsString('attachment; filename="access-review-' . $review->id . '-', strval($response->headers->get('Content-Disposition')));
        $csv = strval($response->getContent());
        $this->assertStringStartsWith("ï»¿", $csv, 'a BOM: Excel reads it as UTF-8');
        $lines = array_values(array_filter(explode("
", substr($csv, 3))));
        $this->assertCount(AccessReviewItem::where('access_review_id', $review->id)->count() + 1, $lines, 'a heading, then one line a person');
        $row = null;
        foreach ($lines as $line) {
            $cells = str_getcsv($line, ',', '"', '');
            if (($cells[1] ?? null) === strval(getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->find($person->base_user_id)?->getValue('user_code'))) {
                $row = $cells;
            }
        }
        $this->assertNotNull($row, 'the line of the person');
        $this->assertSame(AccessReviews::widePermissionLabel(\Exceedone\Exment\Enums\Permission::CUSTOM_VALUE_EDIT_ALL), $row[5]);
        $this->assertSame(['3', '2'], [$row[7], $row[8]]);

        // not for a reviewer
        $this->be($reviewer);
        System::clearRequestSession();
        $this->get(admin_url('access_reviews/' . $review->id . '/export'))->assertForbidden();
        $this->get(admin_url('access_reviews/' . $review->id))->assertOk()->assertDontSee('id="access-review-export"', false);

        // off: the file is not there either
        $this->be($this->admin());
        $this->turn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('access_reviews/' . $review->id . '/export'))->assertNotFound();
    }

    public function testACellReadAsAFormulaIsKeptAsText(): void
    {
        [$review, , $person] = $this->started();
        $item = AccessReviewItem::where('access_review_id', $review->id)->where('base_user_id', $person->base_user_id)->firstOrFail();
        $item->snapshot = array_merge((array) $item->snapshot, ['organizations' => ['=HYPERLINK("http://example.com")']]);
        $item->save();
        $csv = AccessReviews::csv($review);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',"=HYPERLINK', $csv);
    }

    public function testOffAtFirst(): void
    {
        $this->turn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('access_reviews'))->assertNotFound();
    }
}
