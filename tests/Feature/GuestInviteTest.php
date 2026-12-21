<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\GuestInvitation;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Guest\GuestInvitations;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * Guests, part 2 (ISS02980): the invitations. A system administrator invites by mail; the link
 * (its token kept as a hash) is used once within its days to choose a name and a password and
 * accept the terms; then the person is a guest and signs in. Revoked, expired or used links, a
 * mail that is a user, the feature off and a user who is not a system administrator are refused.
 */
class GuestInviteTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.throttle' => false]);
        $this->turn(true);
        Notification::fake();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        System::features([GuestPolicy::FEATURE => ['enabled' => $on]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    public function testInviteAcceptAndSignInAsAGuest(): void
    {
        // the screen of the guests
        $page = (string) $this->get(admin_url('guests'))->assertOk()->getContent();
        $this->assertStringContainsString('id="guest-invite"', $page);

        // invited by mail: one mail, the token kept as a hash only, a template made
        $this->post(admin_url('guests/invite'), ['email' => 'guest-one@example.invalid', 'company' => 'Example Co.', 'purpose' => 'the project X', 'guest_until' => Carbon::now()->addMonth()->toDateString()])
            ->assertRedirect(admin_url('guests'));
        Notification::assertCount(1);
        /** @var GuestInvitation $invitation */
        $invitation = GuestInvitation::query()->where('email', 'guest-one@example.invalid')->firstOrFail();
        $this->assertSame('waiting', $invitation->state());
        $this->assertSame(64, strlen($invitation->token_hash));
        $this->assertTrue(getModelName(SystemTableName::MAIL_TEMPLATE)::withoutGlobalScopes()->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::GUEST_INVITE)->exists());

        // the link (a token made here the same way: the mailed one is not readable back)
        [$again, $token] = GuestInvitations::invite('guest-one@example.invalid', 'Example Co.', 'the project X', Carbon::now()->addMonth()->toDateString(), 1, false);
        $this->assertSame('revoked', $invitation->fresh()->state(), 'a new invitation for the same mail replaces the one waiting');
        $this->assertSame(GuestInvitations::hash($token), $again->token_hash);
        $this->assertStringNotContainsString($token, (string) json_encode($again->toArray()));

        auth()->guard('admin')->logout();
        $form = (string) $this->get(GuestInvitations::url($token))->assertOk()->getContent();
        $this->assertStringContainsString('id="guest-invite-form"', $form);
        $this->assertStringContainsString('guest-one@example.invalid', $form);

        // the terms must be accepted
        $this->post(GuestInvitations::url($token), ['user_name' => 'Guest One', 'password' => 'Guest-pass-12345', 'password_confirmation' => 'Guest-pass-12345'])
            ->assertSessionHasErrors('terms');
        $this->assertNull($again->fresh()->accepted_at);

        $this->post(GuestInvitations::url($token), ['user_name' => 'Guest One', 'password' => 'Guest-pass-12345', 'password_confirmation' => 'Guest-pass-12345', 'terms' => '1'])
            ->assertRedirect(admin_url('auth/login'));
        $again->refresh();
        $this->assertSame('accepted', $again->state());
        /** @var LoginUser $login */
        $login = LoginUser::query()->findOrFail($again->login_user_id);
        $this->assertTrue(GuestPolicy::is($login));
        $this->assertSame('Guest One', strval($login->base_user->getValue('user_name')));
        $this->assertSame('guest-one@example.invalid', strval($login->base_user->getValue('email')));
        $profile = GuestPolicy::profileOf($login);
        $this->assertInstanceOf(GuestProfile::class, $profile);
        $this->assertSame('Example Co.', $profile->company);
        $this->assertSame(1, intval($profile->invited_by));
        $this->assertNotNull($profile->terms_accepted_at);
        $this->assertNotNull($profile->expires_at);

        // used once
        $this->get(GuestInvitations::url($token))->assertOk()->assertSee('id="guest-invite-unusable"', false);
        $this->post(GuestInvitations::url($token), ['user_name' => 'Again', 'password' => 'Guest-pass-12345', 'password_confirmation' => 'Guest-pass-12345', 'terms' => '1']);
        $this->assertSame(1, LoginUser::query()->where('user_type', GuestPolicy::GUEST)->whereIn('base_user_id', getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'email'), 'guest-one@example.invalid')->pluck('id'))->count());

        // the guest signs in
        $this->post(admin_url('auth/login'), ['username' => 'guest-one@example.invalid', 'password' => 'Guest-pass-12345']);
        $this->assertAuthenticatedAs($login, 'admin');

        // a new request of the admin: what the sign-in of the guest kept for its request (the code
        // mail read as the guest) is not kept, as in a real new request
        System::clearRequestSession();
        System::clearCache();

        // the guests: listed, ended now
        auth()->guard('admin')->logout();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $list = (string) $this->get(admin_url('guests'))->assertOk()->getContent();
        $this->assertStringContainsString('data-guest="' . $login->id . '"', $list);
        $this->post(admin_urls('guests', $login->id, 'end'))->assertRedirect(admin_url('guests'));
        $this->assertTrue(GuestPolicy::profileOf($login->fresh())->isExpired());
        $this->assertFalse(GuestPolicy::mayEnter($login->fresh()));
    }

    public function testRefusedLinksAndMails(): void
    {
        // a mail that is a user already
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $email = strval($admin->base_user->getValue('email'));
        $this->post(admin_url('guests/invite'), ['email' => $email])->assertRedirect(admin_url('guests'));
        $this->assertSame(0, GuestInvitation::query()->where('email', $email)->count());
        Notification::assertCount(0);

        // revoked
        [$revoked, $token] = GuestInvitations::invite('guest-two@example.invalid', null, null, null, 1, false);
        $this->post(admin_urls('guests', 'invitations', $revoked->id, 'revoke'))->assertRedirect(admin_url('guests'));
        $this->assertSame('revoked', $revoked->fresh()->state());
        $this->assertNull(GuestInvitations::find($token));

        // expired
        [$old, $oldToken] = GuestInvitations::invite('guest-three@example.invalid', null, null, null, 1, false);
        $old->expires_at = Carbon::now()->subMinute();
        $old->save();
        $this->assertNull(GuestInvitations::find($oldToken));
        auth()->guard('admin')->logout();
        $this->get(GuestInvitations::url($oldToken))->assertOk()->assertSee('id="guest-invite-unusable"', false);
        $this->post(GuestInvitations::url($oldToken), ['user_name' => 'X', 'password' => 'Guest-pass-12345', 'password_confirmation' => 'Guest-pass-12345', 'terms' => '1']);
        $this->assertNull($old->fresh()->accepted_at);

        // a token not of the form, and an unknown one
        $this->get(admin_urls('auth', 'guest', 'not-a-token'))->assertOk()->assertSee('id="guest-invite-unusable"', false);
        $this->assertNull(GuestInvitations::find(str_repeat('a', 40)));

        // the feature off: the link does nothing
        [$waiting, $waitingToken] = GuestInvitations::invite('guest-four@example.invalid', null, null, null, 1, false);
        $this->turn(false);
        $this->get(GuestInvitations::url($waitingToken))->assertOk()->assertSee('id="guest-invite-unusable"', false);
        $this->post(GuestInvitations::url($waitingToken), ['user_name' => 'X', 'password' => 'Guest-pass-12345', 'password_confirmation' => 'Guest-pass-12345', 'terms' => '1']);
        $this->assertNull($waiting->fresh()->accepted_at);
    }

    public function testOnlySystemAdministratorsWhileTheFeatureIsOn(): void
    {
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->get(admin_url('guests'))->assertStatus(403);
        $this->post(admin_url('guests/invite'), ['email' => 'guest-five@example.invalid'])->assertStatus(403);
        $this->assertSame(0, GuestInvitation::query()->where('email', 'guest-five@example.invalid')->count());

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->turn(false);
        // the feature off: the page is not there (Features, as the other features)
        $this->get(admin_url('guests'))->assertStatus(404);
    }

    public function testTheMailOfAUserInAnotherCase(): void
    {
        $email = strval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user->getValue('email'));
        // the same mailbox in other letters: a user already
        $this->assertSame(exmtrans('guest.invite.already_user'), GuestInvitations::refusal(strtoupper($email)));
        // an invitation keeps the address in lower case
        [$invitation] = GuestInvitations::invite('New.Guest@Example.INVALID', null, null, null, 1, false);
        $this->assertSame('new.guest@example.invalid', $invitation->email);
    }
}
