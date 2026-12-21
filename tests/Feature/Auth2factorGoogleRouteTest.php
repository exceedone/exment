<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\Login2FactorProviderType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Auth2factor\Auth2factorService;
use Exceedone\Exment\Services\Auth2factor\Auth2factorSettings;
use Exceedone\Exment\Services\Auth2factor\Providers\Email;
use Exceedone\Exment\Services\Auth2factor\Providers\Google;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\ViewErrorBag;
use PragmaRX\Google2FA\Google2FA;

/**
 * Auth2factorController::verify/sendmail/register. The controller has no methods of its own:
 * __call() delegates to the active provider (Auth2factorService::getProvider()). Email is the
 * default provider; sendmail/register exist only on the Google provider, so those tests switch
 * System::login_2factor_provider to google first.
 */
class Auth2factorGoogleRouteTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const REGISTER_CODE = 'claude-coverage-register-code';

    /** @var LoginUser */
    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        // Wrong codes count as failed login attempts; without this they could lock out later tests.
        config(['exment.throttle' => false]);
        $this->admin = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->be($this->admin);
    }

    protected function tearDown(): void
    {
        Auth2factorSettings::resolveGoogleAvailableUsing(null);
        System::clearCache();
        parent::tearDown();
    }

    private function useGoogleProvider(): void
    {
        System::login_2factor_provider(Login2FactorProviderType::GOOGLE);
        System::clearCache();
    }

    private function storeRegisterCode(): void
    {
        \DB::table(SystemTableName::EMAIL_CODE_VERIFY)->insert([
            'login_user_id' => $this->admin->id,
            'email' => $this->admin->email,
            'verify_code' => self::REGISTER_CODE,
            'verify_type' => '2factor_google',
            'valid_period_datetime' => Carbon::now()->addMinutes(60)->format('Y/m/d H:i'),
        ]);
    }

    private function giveAdminASecretKey(): string
    {
        $key = (new Google2FA())->generateSecretKey();
        $this->admin->auth2fa_key = encrypt($key);
        $this->admin->auth2fa_available = false;
        $this->admin->save();

        return $key;
    }

    public function testEmailVerifyWithWrongCodeFailsAndDoesNotMark2FactorDone(): void
    {
        $this->post(admin_url('auth-2factor/verify'), [
            'verify_code' => 'not-the-right-code',
        ])->assertRedirect()->assertSessionHasErrors('verify_code');

        $this->assertNull(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR));
    }

    public function testGoogleSendmailStoresARegisterCodeAndSendsOneMail(): void
    {
        $this->useGoogleProvider();
        Notification::fake();

        $this->get(admin_url('auth-2factor/google/sendmail'))->assertStatus(200);

        $this->assertDatabaseHas(SystemTableName::EMAIL_CODE_VERIFY, [
            'login_user_id' => $this->admin->id,
            'verify_type' => '2factor_google',
        ]);
        Notification::assertCount(1);
    }

    public function testGoogleSendmailSendsOneMailInAWhile(): void
    {
        config(['exment.throttle' => true]);
        $key = \Exceedone\Exment\Services\Auth2factor\Auth2factorService::enrollMailKey($this->admin, 'google');
        \Illuminate\Support\Facades\RateLimiter::clear($key);
        try {
            $this->useGoogleProvider();
            Notification::fake();

            $this->get(admin_url('auth-2factor/google/sendmail'))->assertStatus(200);
            // the page opened again: no other mail, the user is told
            $this->get(admin_url('auth-2factor/google/sendmail'))->assertStatus(200)
                ->assertSee(\Exceedone\Exment\Services\Auth2factor\Auth2factorService::enrollMailWaitMessage($this->admin, 'google'));

            Notification::assertCount(1);
            $this->assertSame(1, \DB::table(SystemTableName::EMAIL_CODE_VERIFY)
                ->where('login_user_id', $this->admin->id)->where('verify_type', '2factor_google')->count());
        } finally {
            \Illuminate\Support\Facades\RateLimiter::clear($key);
        }
    }

    public function testGoogleRegisterWithAWrongCodeRedirectsBackWithAnError(): void
    {
        $this->useGoogleProvider();
        $before = $this->admin->fresh()->auth2fa_key;

        $this->get(admin_url('auth-2factor/google/register?code=not-a-stored-code'))
            ->assertRedirect();

        // register() flags "code" with an empty message, which MessageBag::has() and so
        // assertSessionHasErrors() do not count; the key is in the error bag all the same.
        $errors = \Exceedone\Exment\Tests\SessionBags::errors();
        $this->assertInstanceOf(ViewErrorBag::class, $errors);
        $this->assertContains('code', $errors->getBag('default')->keys());
        $this->assertSame($before, $this->admin->fresh()->auth2fa_key);
    }

    public function testGoogleRegisterWithAStoredCodeCreatesTheSecretKey(): void
    {
        $this->useGoogleProvider();
        $this->admin->auth2fa_key = null;
        $this->admin->save();
        $this->storeRegisterCode();

        $this->get(admin_url('auth-2factor/google/register?code=' . self::REGISTER_CODE))
            ->assertStatus(200);

        $stored = $this->admin->fresh()->auth2fa_key;
        $this->assertNotNull($stored);
        // written with the keys of the columns, or "app:" (ISS00152): read with Secrets
        $this->assertNotSame('', strval(\Exceedone\Exment\Services\Encryption\Secrets::decrypt($stored)));
    }

    public function testGoogleVerifyWithAWrongOtpFails(): void
    {
        $this->useGoogleProvider();
        $this->giveAdminASecretKey();

        $this->post(admin_url('auth-2factor/verify'), ['verify_code' => 'not-a-code'])
            ->assertRedirect()
            ->assertSessionHasErrors('verify_code');

        $this->assertNull(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR));
        $this->assertFalse(boolval($this->admin->fresh()->auth2fa_available));
    }

    public function testGoogleVerifyWithTheCurrentOtpCompletesTheSecondFactor(): void
    {
        $this->useGoogleProvider();
        $key = $this->giveAdminASecretKey();

        $this->post(admin_url('auth-2factor/verify'), ['verify_code' => (new Google2FA())->getCurrentOtp($key)])
            ->assertRedirect(admin_url(''))
            ->assertSessionHas(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR, true);

        $this->assertTrue(boolval($this->admin->fresh()->auth2fa_available));
    }

    /** A key encrypted with a key nobody has: not read (APP_KEY or the keys of the columns changed, ISS00152). */
    private function giveAdminAKeyNobodyReads(): void
    {
        $other = new \Illuminate\Encryption\Encrypter(str_repeat('z', 32), 'AES-256-CBC');
        $this->admin->auth2fa_key = $other->encrypt((new Google2FA())->generateSecretKey());
        $this->admin->auth2fa_available = true;
        $this->admin->save();
    }

    public function testAKeyNotReadIsNeverCheckedAndTheAdministratorsAreTold(): void
    {
        $this->useGoogleProvider();
        $this->giveAdminAKeyNobodyReads();
        \Cache::forget('exment_2fa_key_unreadable_' . $this->admin->id);

        // the OTP of an empty key ("") would be checked against an empty key before: not any more
        $this->post(admin_url('auth-2factor/verify'), ['verify_code' => (new Google2FA())->getCurrentOtp(str_repeat('A', 16))])
            ->assertRedirect()
            ->assertSessionHasErrors(['verify_code' => exmtrans('2factor.message.key_unreadable')]);
        $this->assertNull(session(Define::SYSTEM_KEY_SESSION_AUTH_2FACTOR));
        $admins = array_map('intval', (array)System::system_admin_users());
        $bells = \Exceedone\Exment\Model\NotifyNavbar::withoutGlobalScopes()->whereIn('target_user_id', $admins)->get()
            ->filter(fn ($bell) => strval($bell->notify_subject) === strval(exmtrans('2factor.message.key_unreadable_subject')));
        $this->assertGreaterThan(0, $bells->count());
        // once a day for a user
        $count = $bells->count();
        $this->post(admin_url('auth-2factor/verify'), ['verify_code' => '000000']);
        $this->assertSame($count, \Exceedone\Exment\Model\NotifyNavbar::withoutGlobalScopes()->whereIn('target_user_id', $admins)->get()
            ->filter(fn ($bell) => strval($bell->notify_subject) === strval(exmtrans('2factor.message.key_unreadable_subject')))->count());
    }

    public function testTheRegistrationMakesANewKeyForOneNotRead(): void
    {
        $this->useGoogleProvider();
        $this->giveAdminAKeyNobodyReads();
        $before = $this->admin->fresh()->auth2fa_key;
        $this->storeRegisterCode();

        $this->get(admin_url('auth-2factor/google/register?code=' . self::REGISTER_CODE))->assertStatus(200);
        $stored = $this->admin->fresh()->auth2fa_key;
        $this->assertNotSame($before, $stored);
        $this->assertNotSame('', strval(\Exceedone\Exment\Services\Encryption\Secrets::decrypt($stored)));
        $this->assertFalse(boolval($this->admin->fresh()->auth2fa_available));
    }

    /**
     * Without pragmarx/google2fa, Google Authenticator is not offered, and a user who has it set gets a code
     * by mail with the reason on the page (not the error of a missing class).
     */
    public function testWithoutTheLibraryGoogleIsNotOfferedAndAUserWithItGetsACodeByMail(): void
    {
        Auth2factorSettings::resolveGoogleAvailableUsing(fn () => true);
        $this->assertArrayHasKey(Login2FactorProviderType::GOOGLE, Auth2factorSettings::providerOptions());
        $this->useGoogleProvider();
        $this->assertInstanceOf(Google::class, Auth2factorService::getProvider());

        Auth2factorSettings::resolveGoogleAvailableUsing(fn () => false);
        $this->assertArrayNotHasKey(Login2FactorProviderType::GOOGLE, Auth2factorSettings::providerOptions());
        $this->assertArrayHasKey(Login2FactorProviderType::EMAIL, Auth2factorSettings::providerOptions());
        $this->assertSame(Login2FactorProviderType::EMAIL, Auth2factorSettings::usableProvider(Login2FactorProviderType::GOOGLE));
        $this->assertSame(Login2FactorProviderType::EMAIL, Auth2factorSettings::providerOf($this->admin));
        $this->assertSame(Login2FactorProviderType::GOOGLE, Auth2factorSettings::chosenProviderOf($this->admin));
        $this->assertTrue(Auth2factorSettings::googleMissingFor($this->admin));
        $this->assertInstanceOf(Email::class, Auth2factorService::getProvider());

        Notification::fake();
        $this->get(admin_url('auth-2factor'))->assertStatus(200)
            ->assertSee(strval(exmtrans('2factor.message.google_unavailable')));

        // the pages of the registration of Google Authenticator: back to the page of the code
        $this->get(admin_url('auth-2factor/google/register?code=not-a-stored-code'))->assertRedirect(admin_url('auth-2factor'));
        $this->get(admin_url('auth-2factor/google/sendmail'))->assertRedirect(admin_url('auth-2factor'));
    }
}
