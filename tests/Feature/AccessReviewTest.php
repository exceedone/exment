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
        return LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    /**
     * A review where user1 reviews the people of one organization of user2.
     *
     * @return array{0: AccessReview, 1: LoginUser, 2: LoginUser}
     */
    protected function started(): array
    {
        $reviewer = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $person = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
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
        /** @var AccessReviewItem $item */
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
        /** @var AccessReviewItem $item */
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

    public function testOffAtFirst(): void
    {
        $this->turn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('access_reviews'))->assertNotFound();
    }
}
