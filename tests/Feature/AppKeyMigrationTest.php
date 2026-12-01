<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\AppKeyMigration;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\Secrets;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

/**
 * The secrets of APP_KEY moved (ISS00152, stage 3b): after APP_KEY changed (the old one in
 * APP_PREVIOUS_KEYS), status() counts the values of the old key, a dry run changes nothing, a run
 * without a backup of the last 7 days changes nothing, a run stopped goes on from there, the values
 * moved are read without the old key, a value no key reads is left as it is.
 */
class AppKeyMigrationTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected $before = [];

    protected string $old;
    protected string $new;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        foreach (['app.key', 'app.previous_keys', 'exment.data_encryption_keys', 'exment.data_key_provider'] as $key) {
            $this->before[$key] = config($key);
        }
        config(['exment.data_encryption_keys' => '', 'exment.data_key_provider' => 'env']);
        DataKeys::reset();
        $this->old = 'base64:' . base64_encode(str_repeat('o', 32));
        $this->new = 'base64:' . base64_encode(str_repeat('n', 32));
        System::app_key_migrate([]);
        AppKeyMigration::$limit = null;
        DB::table(BackupRun::TABLE)->delete();
    }

    protected function tearDown(): void
    {
        config($this->before);
        $this->encrypter();
        DataKeys::reset();
        AppKeyMigration::$limit = null;
        System::app_key_migrate([]);
        parent::tearDown();
    }

    protected function encrypter(): void
    {
        app()->forgetInstance('encrypter');
        Facade::clearResolvedInstance('encrypter');
    }

    /** @param array<int, string> $previous */
    protected function key(string $key, array $previous = []): void
    {
        config(['app.key' => $key, 'app.previous_keys' => $previous]);
        $this->encrypter();
    }

    protected function backup(): void
    {
        DB::table(BackupRun::TABLE)->insert(['uuid' => (string)\Illuminate\Support\Str::uuid(), 'kind' => BackupRun::KIND_BACKUP, 'triggered_by' => 'test',
            'status' => BackupRun::STATUS_SUCCEEDED, 'finished_at' => now()->subDay(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    }

    public function testTheValuesOfTheOldKeyMoveAndGoOnFromWhereTheyStopped(): void
    {
        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user1 = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        // with the key of before
        $this->key($this->old);
        DB::table($admin->getTable())->where('id', $admin->id)->update(['auth2fa_key' => encrypt('2fa-admin')]);
        System::system_mail_password('mail-pass');
        System::clearCache();
        // a value no key reads
        $other = new \Illuminate\Encryption\Encrypter(str_repeat('x', 32), 'AES-256-CBC');
        DB::table($user1->getTable())->where('id', $user1->id)->update(['auth2fa_key' => $other->encrypt('lost')]);

        // APP_KEY changed, the old one kept to read
        $this->key($this->new, [$this->old]);
        $status = AppKeyMigration::status();
        $this->assertGreaterThanOrEqual(1, $status['auth2fa']['move']);
        $this->assertSame(1, $status['auth2fa']['unreadable']);
        $this->assertGreaterThanOrEqual(1, $status['system']['move']);
        $adminBefore = DB::table($admin->getTable())->where('id', $admin->id)->value('auth2fa_key');

        // a dry run: counted, nothing changed
        $dry = AppKeyMigration::migrate(true);
        $this->assertTrue($dry['done']);
        $this->assertGreaterThanOrEqual(1, $dry['moved']['auth2fa']);
        $this->assertSame($adminBefore, DB::table($admin->getTable())->where('id', $admin->id)->value('auth2fa_key'));

        // no backup of the last 7 days: stopped, nothing changed
        $this->assertSame('no_backup', AppKeyMigration::migrate()['stopped']);
        $this->assertSame($adminBefore, DB::table($admin->getTable())->where('id', $admin->id)->value('auth2fa_key'));
        // a backup of 8 days ago is not enough
        DB::table(BackupRun::TABLE)->insert(['uuid' => (string)\Illuminate\Support\Str::uuid(), 'kind' => BackupRun::KIND_BACKUP, 'triggered_by' => 'test',
            'status' => BackupRun::STATUS_SUCCEEDED, 'finished_at' => now()->subDays(8), 'created_at' => now()->subDays(8), 'updated_at' => now()->subDays(8)]);
        $this->assertSame('no_backup', AppKeyMigration::migrate()['stopped']);

        // stopped after one value, then on from there
        $this->backup();
        AppKeyMigration::$limit = 1;
        $first = AppKeyMigration::migrate();
        $this->assertFalse($first['done']);
        $this->assertSame('time', $first['stopped']);
        $this->assertNotEmpty((array)System::app_key_migrate());
        AppKeyMigration::$limit = null;
        $rest = AppKeyMigration::migrate();
        $this->assertTrue($rest['done']);
        $this->assertSame(1, array_sum($first['moved']));
        // the cursor is cleared when all is through
        $this->assertSame([], (array)System::app_key_migrate());

        // all read without the old key now; the value no key read is left as it was
        $status = AppKeyMigration::status();
        $this->assertSame(0, $status['auth2fa']['move']);
        $this->assertSame(0, $status['system']['move']);
        $this->key($this->new, []);
        $this->assertSame('2fa-admin', Secrets::decrypt(strval(DB::table($admin->getTable())->where('id', $admin->id)->value('auth2fa_key'))));
        System::clearCache();
        $this->assertSame('mail-pass', System::system_mail_password());
        $this->assertSame($other->decrypt(strval(DB::table($user1->getTable())->where('id', $user1->id)->value('auth2fa_key'))), 'lost');
    }

    public function testABackupTheServerTookItself(): void
    {
        $this->assertFalse(AppKeyMigration::hasRecentBackup());
        // the host confirmed a snapshot of the database (a SaaS)
        config(['exment.app_key_external_backup_confirmed_at' => now()->subDays(2)->format('Y-m-d H:i')]);
        $this->assertTrue(AppKeyMigration::hasRecentBackup());
        // too old, in the future, not a time: not
        foreach ([now()->subDays(8)->format('Y-m-d H:i'), now()->addDays(3)->format('Y-m-d H:i'), 'yes'] as $value) {
            config(['exment.app_key_external_backup_confirmed_at' => $value]);
            $this->assertFalse(AppKeyMigration::hasRecentBackup(), $value);
        }
        config(['exment.app_key_external_backup_confirmed_at' => '']);
    }

    public function testTheKeptSettingsAreReadAgain(): void
    {
        // a login setting with a secret of the old key, kept (request and cache) before it moves
        $this->key($this->old);
        $id = DB::table('login_settings')->insertGetId(['login_view_name' => 'saml test', 'login_type' => 'saml', 'active_flg' => 0,
            'options' => json_encode(['saml_sp_privatekey' => encrypt('private-key')]), 'created_at' => now(), 'updated_at' => now()]);
        $this->key($this->new, [$this->old]);
        $kept = \Exceedone\Exment\Model\LoginSetting::allRecordsCache(fn ($s) => intval($s->id) === $id)->first();
        $this->assertSame('private-key', trydecrypt($kept->getOption('saml_sp_privatekey')));

        $this->backup();
        // what the request keeps (the login settings, the settings) is dropped when values were written
        System::setRequestSession('app_key_migration_test_marker', 'kept');
        $this->assertTrue(AppKeyMigration::migrate()['done']);
        $this->assertNull(System::requestSession('app_key_migration_test_marker'));
        // the old key forgotten: what is read again is the value moved, not the one kept before
        $this->key($this->new, []);
        $read = \Exceedone\Exment\Model\LoginSetting::allRecordsCache(fn ($s) => intval($s->id) === $id)->first();
        $this->assertSame('private-key', trydecrypt($read->getOption('saml_sp_privatekey')));
    }

    public function testPluginsAndArchivesKeepTheirFormWithTheNewKey(): void
    {
        // with the key of before: a password field of a plugin (encrypt()), a secret a plugin
        // encrypted itself without serializing (encryptString), a value that is not encrypted
        $this->key($this->old);
        $pluginId = DB::table('plugins')->insertGetId(['uuid' => (string)\Illuminate\Support\Str::uuid(), 'plugin_name' => 'AppKeyTestPlugin' . uniqid(),
            'plugin_view_name' => 'app key test', 'plugin_types' => '0', 'active_flg' => 0, 'created_at' => now(), 'updated_at' => now(),
            'options' => json_encode(['crud_auth_password' => encrypt('crud-pass'), 'own_secret' => \Illuminate\Support\Facades\Crypt::encryptString('own'), 'plain' => 'not secret'])]);
        // an archive of the logs, encrypted lines of the key of before, and a plain member
        $path = \Exceedone\Exment\Services\LogManagement\LogArchiver::ROOT . '/test_kind/test_kind-2031-01.log.gz';
        $full = storage_path('app/' . $path);
        @mkdir(dirname($full), 0700, true);
        file_put_contents($full, "PLAIN MEMBER\n" . \Exceedone\Exment\Services\LogManagement\LogArchiver::ENCRYPTED_LINE . encrypt('member one', false) . "\n"
            . \Exceedone\Exment\Services\LogManagement\LogArchiver::ENCRYPTED_LINE . encrypt('member two', false) . "\n");
        $driver = System::log_archive_driver();
        System::log_archive_driver('local');
        try {
            $this->key($this->new, [$this->old]);
            $status = AppKeyMigration::status();
            $this->assertSame(2, $status['plugins']['move']);
            $this->assertSame(2, $status['log_archives']['move']);
            // still needed: the old key cannot be forgotten yet
            $this->assertGreaterThanOrEqual(4, AppKeyMigration::previousKeyNeeded($status));

            $this->backup();
            $this->assertTrue(AppKeyMigration::migrate()['done']);
            $this->assertSame(0, AppKeyMigration::previousKeyNeeded());

            // the old key forgotten: the plugin decrypt()s its options as before, in their form
            $this->key($this->new, []);
            $options = json_decode(strval(DB::table('plugins')->where('id', $pluginId)->value('options')), true);
            $this->assertSame('crud-pass', decrypt($options['crud_auth_password']));
            $this->assertSame('own', \Illuminate\Support\Facades\Crypt::decryptString($options['own_secret']));
            $this->assertSame('not secret', $options['plain']);
            // the archive reads with the new key alone, the plain member as it was
            $this->assertSame("PLAIN MEMBER\nmember onemember two", \Exceedone\Exment\Services\LogManagement\LogArchiver::decode(strval(file_get_contents($full))));
        } finally {
            System::log_archive_driver($driver);
            @unlink($full);
            @rmdir(dirname($full));
        }
    }

    public function testTheCommand(): void
    {
        $this->key($this->new);
        $this->command('exment:app-key', ['action' => 'status'])->assertExitCode(0);
        $this->command('exment:app-key', ['action' => 'migrate', '--dry-run' => true])->assertExitCode(0);
        // without a backup: refused
        $this->command('exment:app-key', ['action' => 'migrate'])->assertExitCode(1);
        $this->backup();
        $this->command('exment:app-key', ['action' => 'migrate'])->assertExitCode(0);
        $this->command('exment:app-key', ['action' => 'nothing'])->assertExitCode(1);
    }

    /**
     * The artisan command, as a PendingCommand (it runs at the end of the statement).
     *
     * @param array<string, mixed> $parameters
     */
    protected function command(string $name, array $parameters = []): \Illuminate\Testing\PendingCommand
    {
        $command = $this->artisan($name, $parameters);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
        return $command;
    }
}
