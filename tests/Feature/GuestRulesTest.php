<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Guest\GuestInvitations;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Services\Guest\GuestRules;
use Exceedone\Exment\Services\Guest\GuestSwitches;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * Guests, part 4 (ISS02980): the rules decided. The mail domains allowed and denied; how many
 * guests at most (not counted as users; as many as the users by default); two factors required for
 * a guest even when the site does not use them; a guest signs in with a password of Exment only;
 * 90 days by default; when a user becomes a guest, their waiting workflows and own views are taken
 * off, kept or given to another user.
 */
class GuestRulesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.throttle' => false, 'exment.guest_max' => null]);
        System::features([GuestPolicy::FEATURE => ['enabled' => true]]);
        System::guest_policy([]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        Notification::fake();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        System::guest_policy([]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function refusalOf(string $email): ?string
    {
        try {
            GuestInvitations::invite($email, null, null, null, 1, false);
            return null;
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    public function testDomainsAndHowMany(): void
    {
        // the rules saved from the guests page
        $this->post(admin_url('guests/rules'), [
            'allowed_domains' => "partner.invalid\n@Example.invalid",
            'denied_domains' => 'bad.example.invalid',
            'max_guests' => '2',
            'require_2factor' => '1',
        ])->assertRedirect(admin_url('guests'));
        $rules = GuestRules::get();
        $this->assertSame(['partner.invalid', 'example.invalid'], $rules['allowed_domains']);
        $this->assertSame(['bad.example.invalid'], $rules['denied_domains']);
        $this->assertSame(2, $rules['max_guests']);
        $this->assertTrue($rules['require_2factor']);
        $page = (string) $this->get(admin_url('guests'))->assertOk()->getContent();
        $this->assertStringContainsString('id="guest-rules"', $page);

        // the domains: allowed (and under them), denied, others
        $this->assertNull($this->refusalOf('one@partner.invalid'));
        $this->assertNotNull($this->refusalOf('two@other.invalid'));
        $this->assertNotNull($this->refusalOf('three@bad.example.invalid'));
        // how many: the guests and the invitations waiting (one is waiting now)
        $this->assertNull($this->refusalOf('four@sub.example.invalid'));
        $this->assertStringContainsString('2', strval($this->refusalOf('five@partner.invalid')));
        // the same mail again replaces its invitation: not one more
        $this->assertNull($this->refusalOf('one@partner.invalid'));
        // a plan of the SaaS lowers it
        System::guest_policy(['max_guests' => 10]);
        System::clearCache();
        config(['exment.guest_max' => 1]);
        $this->assertSame(1, GuestRules::maxGuests());
        // nothing set: as many as the users
        config(['exment.guest_max' => null]);
        System::guest_policy([]);
        System::clearCache();
        $this->assertSame(GuestRules::userCount(), GuestRules::maxGuests());
        $this->assertTrue(GuestRules::userCount() > 0);
    }

    public function testTwoFactorsAPasswordOfExmentAnd90Days(): void
    {
        [$invitation, $token] = GuestInvitations::invite('guest-2fa@example.invalid', null, null, null, 1, false);
        $login = GuestInvitations::accept($invitation, 'Guest 2FA', 'Guest-pass-1234');
        // 90 days when nobody chose an end date
        /** @var GuestProfile $profile */
        $profile = GuestProfile::query()->where('login_user_id', $login->id)->firstOrFail();
        $this->assertNotNull($profile->expires_at);
        $this->assertSame(Carbon::now()->addDays(90)->toDateString(), $profile->expires_at->toDateString());

        // two factors for a guest, though the site does not use them
        $this->be($login);
        $this->get(admin_url('dashboard'))->assertRedirect(admin_url('auth-2factor'));
        // not when the rules say so
        System::guest_policy(['require_2factor' => false]);
        System::clearCache();
        System::clearRequestSession();
        $this->assertFalse(GuestRules::requires2factor($login));
        // a user is not asked
        $this->assertFalse(GuestRules::requires2factor(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1)));

        // a guest by SSO or LDAP: not let in
        $this->assertTrue(GuestPolicy::mayEnter($login));
        $login->login_provider = 'saml_test';
        $this->assertFalse(GuestPolicy::mayEnter($login));
    }

    public function testWhatAUserHasIsGivenToAnotherUser(): void
    {
        $login = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $userId = intval($login->base_user_id);
        $to = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $toId = intval($to->base_user_id);
        // an own view of user1
        $table = CustomTable::query()->orderBy('id')->firstOrFail();
        $view = new CustomView();
        $view->custom_table_id = $table->id;
        $view->view_view_name = 'the view of user1';
        $view->view_type = ViewType::USER;
        $view->view_kind_type = 0;
        $view->saving_users = false;
        $view->created_user_id = $userId;
        $view->save();
        $this->assertSame(1, GuestSwitches::inventory($login)['own_items'] >= 1 ? 1 : 0);

        // given to someone: the user to give them to is needed
        try {
            GuestSwitches::toGuest($login, 'left', null, ['own_items' => GuestSwitches::TRANSFER], null, 1, null);
            $this->fail('transferred to nobody');
        } catch (\InvalidArgumentException $e) {
            $this->assertFalse(GuestPolicy::is($login->refresh()));
        }
        // nor to the person switched
        try {
            GuestSwitches::toGuest($login, 'left', null, ['own_items' => GuestSwitches::TRANSFER], null, 1, $userId);
            $this->fail('transferred to themselves');
        } catch (\InvalidArgumentException $e) {
            $this->assertFalse(GuestPolicy::is($login->refresh()));
        }
        $switch = GuestSwitches::toGuest($login, 'left', null, ['own_items' => GuestSwitches::TRANSFER], null, 1, $toId);
        $this->assertSame($toId, intval(CustomView::query()->withoutGlobalScopes()->whereKey($view->id)->value('created_user_id')));
        $this->assertSame('transfer', $switch->changes['choices']['own_items'] ?? null);
        $this->assertSame('take_off', $switch->changes['choices']['workflows'] ?? null, 'the default: the safer side');
        $this->assertSame($toId, $switch->changes['transfer_to'] ?? null);

        // the rules of the domains apply to a switch too
        System::guest_policy(['denied_domains' => ['example.invalid']]);
        System::clearCache();
        $other = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $email = strval($other->base_user->getValue('email'));
        $domain = substr($email, strrpos($email, '@') + 1);
        System::guest_policy(['denied_domains' => [$domain]]);
        System::clearCache();
        System::clearRequestSession();
        try {
            GuestSwitches::toGuest($other, 'left', null, [], null, 1);
            $this->fail('a denied domain became a guest');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($domain, $e->getMessage());
        }
    }

    public function testAKeyNotGivenKeepsWhatIsStored(): void
    {
        GuestRules::save(['denied_domains' => 'bad.invalid', 'require_2factor' => true]);
        // a save without the two factors (an API, another form): they stay on
        GuestRules::save(['max_guests' => 3]);
        $rules = GuestRules::get();
        $this->assertTrue($rules['require_2factor']);
        $this->assertSame(['bad.invalid'], $rules['denied_domains']);
        $this->assertSame(3, $rules['max_guests']);
        // given as off: off
        GuestRules::save(['require_2factor' => false]);
        $this->assertFalse(GuestRules::get()['require_2factor']);
    }
}
