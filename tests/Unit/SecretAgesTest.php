<?php

namespace Exceedone\Exment\Tests\Unit;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\SecretAges;
use Exceedone\Exment\Services\SystemRequire\Security\SecretAgeSecurity;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

/**
 * How old the secrets are (ISS00152, stage 4): a fingerprint and a day for each secret, never the
 * value; a changed secret starts its day again; a change of APP_KEY starts only APP_KEY again;
 * the security check tells the secrets not changed for a year and the API keys to change.
 */
class SecretAgesTest extends UnitTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected $kept;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kept = ['app.key' => config('app.key'), 'mail.mailers.smtp.password' => config('mail.mailers.smtp.password'),
            'database.redis.default.password' => config('database.redis.default.password')];
        config(['mail.mailers.smtp.password' => 'mail-secret-1', 'database.redis.default.password' => null]);
        System::secret_ages([]);
        System::clearCache();
    }

    protected function tearDown(): void
    {
        config($this->kept);
        System::secret_ages([]);
        System::clearCache();
        parent::tearDown();
    }

    public function testTheDaysOfTheSecrets(): void
    {
        $first = Carbon::parse('2027-01-01');
        $rows = SecretAges::record($first);
        $this->assertSame('2027-01-01', $rows['app_key']['since']);
        $this->assertSame('2027-01-01', $rows['mail_password']['since']);
        $this->assertArrayNotHasKey('redis_password', $rows, 'no secret, nothing followed');
        // never the values
        $saved = strval(json_encode(System::secret_ages()));
        $this->assertStringNotContainsString('mail-secret-1', $saved);
        $this->assertStringNotContainsString(strval(config('app.key')), $saved);

        // the same values later: the days stay
        $this->assertSame('2027-01-01', SecretAges::record(Carbon::parse('2027-03-01'))['mail_password']['since']);

        // the mail password changed: its day starts again, not APP_KEY's
        config(['mail.mailers.smtp.password' => 'mail-secret-2']);
        $rows = SecretAges::record(Carbon::parse('2027-04-01'));
        $this->assertSame('2027-04-01', $rows['mail_password']['since']);
        $this->assertSame('2027-01-01', $rows['app_key']['since']);

        // APP_KEY changed: only APP_KEY starts again (every HMAC changed with it)
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $rows = SecretAges::record(Carbon::parse('2027-05-01'));
        $this->assertSame('2027-05-01', $rows['app_key']['since']);
        $this->assertSame('2027-04-01', $rows['mail_password']['since']);

        // a year after the change of the mail password
        $old = SecretAges::old(Carbon::parse('2028-04-01'));
        $this->assertSame(366, $old['mail_password'] ?? null, '2028 has a leap day');
        $this->assertArrayNotHasKey('app_key', $old, 'changed on 2027-05-01');
        // (the password of the database of the tests is not changed: it is old too, when there is one)
        $this->assertArrayNotHasKey('mail_password', SecretAges::old(Carbon::parse('2028-03-30')));
    }

    public function testTheSecurityCheck(): void
    {
        SecretAges::record(Carbon::now());
        DB::table('user_api_keys')->delete();
        DB::table('oauth_api_keys')->delete();
        $check = new SecretAgeSecurity();
        $this->assertSame(SystemRequireResult::OK, $check->checkResult());

        // a key of the old kind, and a key of a user made two years ago
        DB::table('oauth_api_keys')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'client_id' => (string) \Illuminate\Support\Str::uuid(), 'key' => 'legacy-key-value-not-shown']);
        DB::table('user_api_keys')->insert([
            'user_id' => 1, 'name' => 'old', 'key_prefix' => 'exm_old', 'key_hash' => hash('sha256', uniqid('', true)), 'scopes' => '["value_read"]',
            'expires_at' => Carbon::now()->addDays(30), 'created_at' => Carbon::now()->subYears(2), 'updated_at' => Carbon::now(),
        ]);
        $this->assertSame(1, SecretAges::legacyApiKeys());
        $this->assertSame(1, SecretAges::oldUserApiKeys());
        $check = new SecretAgeSecurity();
        $this->assertSame(SystemRequireResult::WARNING, $check->checkResult());
        $message = strval($check->getMessage());
        $this->assertStringContainsString(strval(exmtrans('security_check.item.secret_age.legacy_keys', ['count' => 1])), $message);
        $this->assertStringNotContainsString('legacy-key-value-not-shown', $message);
        $this->assertStringNotContainsString('mail-secret-1', $message);
    }
}
