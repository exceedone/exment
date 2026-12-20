<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Providers\LoginUserProvider;
use Exceedone\Exment\Services\Storage\ConversionEligibility;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\SystemTableConversion;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The conversion of the SYSTEM tables of an existing site (exment:storage-convert-system, SystemTableConversion):
 *  - off by default: a system table is not eligible, the command refuses and changes nothing; --dry-run lists them;
 *  - for a system table every active plugin counts (PhysicalOnlyPlugins): one that has declared neither
 *    "storage_column_ready" nor "storage_physical_only_ready" refuses the conversion, one without
 *    "storage_physical_only_ready" refuses exment:storage-clean; on a user table only the plugins that use it count;
 *  - the users table converted (provision, dual write, backfill, verify, cutover) and cleaned: the login by the user
 *    code and by the email works before, during the dual write, after the cutover and after the cleanup.
 *
 * Not transactional (DDL): the storage jobs run it on a database of its own (the system tables JSON there).
 */
class StorageSystemTableConversionTest extends ApiTestBase
{
    use IsolatedStorageFixture;

    private const PASSWORD = 'Sysconv-test-1234';

    /** @var string what the last command printed */
    private $commandOutput = '';

    /** @var array<int, int> the plugins this test deactivated (ids), active again at the end */
    private $deactivated = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync']);
    }

    protected function tearDown(): void
    {
        if (count($this->deactivated) > 0) {
            DB::table('plugins')->whereIn('id', $this->deactivated)->update(['active_flg' => 1]);
        }
        config([SystemTableConversion::CONFIG => false]);
        System::clearCache();
        parent::tearDown();
    }

    public function testTheSystemTablesAreNotConvertibleByDefault(): void
    {
        $users = $this->users();
        $this->assertTrue(TableStorage::fresh($users)->isJson(), 'the storage jobs install the system tables JSON');
        $this->assertFalse(SystemTableConversion::enabled());
        $this->assertContains('system_table', ConversionEligibility::check($users)->blockerCodes());

        // the command refuses and changes nothing
        $this->assertSame(1, $this->convert(['table' => SystemTableName::USER, '--admin' => $this->adminUserId(), '--force' => true]));
        $this->assertStringContainsString('EXMENT_STORAGE_SYSTEM_TABLES_CONVERTIBLE', $this->commandOutput);
        $this->assertSame(StorageState::JSON, TableStorage::fresh($users)->state());

        // --dry-run lists the system tables and why they would be refused
        $this->assertSame(0, $this->convert(['--dry-run' => true]));
        $this->assertStringContainsString('OFF', $this->commandOutput);
        foreach ([SystemTableName::USER, SystemTableName::ORGANIZATION, SystemTableName::MAIL_TEMPLATE] as $name) {
            $this->assertStringContainsString("  {$name} (id ", $this->commandOutput);
        }
        $this->assertStringContainsString('system_table', $this->commandOutput);
        $this->assertSame(StorageState::JSON, TableStorage::fresh($users)->state());

        // a user table is not handled by this command
        $table = $this->newTable('hyb_sysc_' . substr(md5((string)microtime(true)), 0, 6), [['text', ColumnType::TEXT, []]]);
        $this->assertSame(1, $this->convert(['table' => $table->table_name, '--dry-run' => true]));
        $this->assertStringContainsString('not a system table', $this->commandOutput);
    }

    /**
     * Any active plugin can read the users: for a system table every active plugin counts; for a user table only the
     * plugins that use it, as before.
     */
    public function testEveryActivePluginCountsForASystemTable(): void
    {
        config([SystemTableConversion::CONFIG => true]);
        $this->deactivateEveryPlugin();
        $users = $this->users();
        $table = $this->newTable('hyb_sysp_' . substr(md5((string)microtime(true)), 0, 6), [['text', ColumnType::TEXT, []]]);
        $name = 'SysConvTestPlugin' . uniqid();
        $pluginId = $this->plugin($name, []);
        try {
            $this->assertSame([$name], PhysicalOnlyPlugins::notReady($users));
            $this->assertSame([$name], PhysicalOnlyPlugins::notColumnReady($users));
            $this->assertSame([], PhysicalOnlyPlugins::notReady($table), 'a user table: only the plugins that use it');
            $this->assertSame([], PhysicalOnlyPlugins::notColumnReady($table), 'a user table: unchanged');
            $this->assertContains('plugins_not_ready', ConversionEligibility::check($users)->blockerCodes());
            $this->assertNotContains('system_table', ConversionEligibility::check($users)->blockerCodes(), 'opted in');

            // the command refuses with the name of the plugin, and changes nothing
            $this->assertSame(1, $this->convert(['table' => SystemTableName::USER, '--admin' => $this->adminUserId(), '--force' => true]));
            $this->assertStringContainsString($name, $this->commandOutput);
            $this->assertStringContainsString('every active plugin can read the system table', $this->commandOutput);
            $this->assertSame(StorageState::JSON, TableStorage::fresh($users)->state());
            $this->assertSame(0, $this->convert(['--dry-run' => true]));
            $this->assertStringContainsString($name, $this->commandOutput);

            // ready for the typed columns: the conversion is allowed, the cleanup still is not
            DB::table('plugins')->where('id', $pluginId)->update(['options' => json_encode([NewTableStorage::PLUGIN_READY_KEY => true])]);
            System::clearCache();
            $this->assertSame([], PhysicalOnlyPlugins::notColumnReady($users));
            $this->assertSame([$name], PhysicalOnlyPlugins::notReady($users));
            $this->assertNotContains('plugins_not_ready', ConversionEligibility::check($users)->blockerCodes());

            // ready for a table without the copy: both
            DB::table('plugins')->where('id', $pluginId)->update(['options' => json_encode([PhysicalOnlyPlugins::READY_KEY => true])]);
            System::clearCache();
            $this->assertSame([], PhysicalOnlyPlugins::notColumnReady($users));
            $this->assertSame([], PhysicalOnlyPlugins::notReady($users));

            // an inactive plugin does not count
            DB::table('plugins')->where('id', $pluginId)->update(['options' => json_encode([]), 'active_flg' => 0]);
            System::clearCache();
            $this->assertSame([], PhysicalOnlyPlugins::notReady($users));
        } finally {
            DB::table('plugins')->where('id', $pluginId)->delete();
            System::clearCache();
        }
    }

    /**
     * The users table converted and cleaned: the login by the user code and by the email works before, during the dual
     * write (a user made then too), after the cutover and after the cleanup; a wrong password is refused at the end.
     */
    public function testTheUsersAreConvertedAndTheLoginKeepsWorking(): void
    {
        config([SystemTableConversion::CONFIG => true]);
        $this->deactivateEveryPlugin();
        $users = $this->users();
        $this->assertTrue(TableStorage::fresh($users)->isJson());

        $before = $this->makeLoginUser('before');
        $this->assertLogins([$before], 'before the conversion');

        // provisioned and dual write (as the command does it), a user made while the two copies are written
        app(PhysicalSchemaManager::class)->provision($this->users());
        app(StorageTransitions::class)->startDualWrite($this->users());
        System::clearCache();
        $this->assertSame(StorageState::DUALWRITE, TableStorage::fresh($this->users())->state());
        $during = $this->makeLoginUser('during');
        $this->assertLogins([$before, $during], 'during the dual write');

        // the command goes on from the dual write to the cutover
        sleep(1);
        $this->assertSame(0, $this->convert(['table' => SystemTableName::USER, '--admin' => $this->adminUserId(), '--force' => true]), $this->commandOutput);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($this->users())->state(), $this->commandOutput);
        $this->assertLogins([$before, $during], 'after the cutover');
        $after = $this->makeLoginUser('after');
        $this->assertLogins([$after], 'a user made after the cutover');

        // again: nothing to do
        $this->assertSame(0, $this->convert(['table' => SystemTableName::USER, '--admin' => $this->adminUserId(), '--force' => true]), $this->commandOutput);
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($this->users())->state());

        // the cleanup of a system table: refused while an active plugin lacks storage_physical_only_ready
        $name = 'SysCleanTestPlugin' . uniqid();
        $pluginId = $this->plugin($name, [NewTableStorage::PLUGIN_READY_KEY => true]);
        try {
            $this->assertSame(1, $this->clean(SystemTableName::USER));
            $this->assertStringContainsString($name, $this->commandOutput);
            $this->assertStringContainsString('every active plugin can read the system table', $this->commandOutput);
            $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($this->users())->state());
        } finally {
            DB::table('plugins')->where('id', $pluginId)->delete();
            System::clearCache();
        }

        $this->assertSame(0, $this->clean(SystemTableName::USER), $this->commandOutput);
        $this->assertSame(StorageState::CLEANED, TableStorage::fresh($this->users())->state(), $this->commandOutput);
        $raw = json_decode((string)DB::table(getDBTableName($this->users()))->where('id', $before[0])->value('value'), true);
        $this->assertArrayNotHasKey('user_code', is_array($raw) ? $raw : [], 'no JSON copy of the user code');
        $this->assertLogins([$before, $during, $after], 'after the cleanup');
        $cleaned = $this->makeLoginUser('cleaned');
        $this->assertLogins([$cleaned], 'a user made after the cleanup');

        app('auth')->forgetGuards();
        foreach ([$before[1], $before[2]] as $username) {
            $this->assertFalse(Auth::guard('admin')->attempt(['username' => $username, 'password' => self::PASSWORD . 'x', 'login_type' => LoginType::PURE]), "a wrong password for $username");
            $this->assertNull(LoginUserProvider::findByCredential(['username' => 'no_' . $username, 'login_type' => LoginType::PURE]), "nobody is no_$username");
        }
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: string}> $logins user id, code, email
     */
    private function assertLogins(array $logins, string $when): void
    {
        System::clearCache();
        System::clearRequestSession();
        foreach ($logins as [$userId, $code, $email]) {
            foreach ([$code, $email] as $username) {
                $found = LoginUserProvider::findByCredential(['username' => $username, 'login_type' => LoginType::PURE]);
                $this->assertInstanceOf(LoginUser::class, $found, "$when: found by $username");
                $this->assertSame($userId, intval($found->base_user_id), "$when: found by $username");
                app('auth')->forgetGuards();
                $this->assertTrue(Auth::guard('admin')->attempt(['username' => $username, 'password' => self::PASSWORD, 'login_type' => LoginType::PURE]), "$when: login by $username");
                $login = \Exment::user();
                $this->assertInstanceOf(LoginUser::class, $login, $when);
                $this->assertSame($code, $login->user_code, "$when: the code of the login by $username");
                $this->assertSame($email, $login->email, "$when: the email of the login by $username");
            }
        }
        // back to the administrator
        app('auth')->forgetGuards();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    /**
     * @return array{0: int, 1: string, 2: string} user id, code, email
     */
    private function makeLoginUser(string $prefix): array
    {
        $code = 'sysconv_' . $prefix . '_' . short_uuid();
        $email = $code . '@example.com';
        /** @var CustomValue $user */
        $user = $this->users()->getValueModel();
        $user->setValue(['user_code' => $code, 'user_name' => 'Name ' . $code, 'email' => $email]);
        $user->saved_notify(false);
        $user->save();
        $loginUser = new LoginUser();
        $loginUser->base_user_id = $user->id;
        $loginUser->password = self::PASSWORD;
        $loginUser->save();
        return [intval($user->id), $code, $email];
    }

    private function users(): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $users = CustomTable::getEloquent(SystemTableName::USER);
        $this->assertInstanceOf(CustomTable::class, $users);
        return $users;
    }

    private function adminUserId(): string
    {
        $login = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        return strval($login->base_user_id);
    }

    /** Every active plugin inactive for this test (the test plugins of the install have not declared the keys). */
    private function deactivateEveryPlugin(): void
    {
        $this->deactivated = array_values(array_map('intval', DB::table('plugins')->where('active_flg', 1)->pluck('id')->all()));
        DB::table('plugins')->whereIn('id', $this->deactivated)->update(['active_flg' => 0]);
        System::clearCache();
    }

    /**
     * An active plugin with these options (no target table).
     *
     * @param array<string, mixed> $options
     */
    private function plugin(string $name, array $options): int
    {
        $id = DB::table('plugins')->insertGetId(['uuid' => (string)\Illuminate\Support\Str::uuid(), 'plugin_name' => $name,
            'plugin_view_name' => 'system table conversion test', 'plugin_types' => '0', 'active_flg' => 1, 'created_at' => now(), 'updated_at' => now(),
            'options' => json_encode($options)]);
        System::clearCache();
        return intval($id);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function convert(array $parameters): int
    {
        System::clearCache();
        System::clearRequestSession();
        $buffer = new \Symfony\Component\Console\Output\BufferedOutput();
        $code = Artisan::call('exment:storage-convert-system', $parameters, $buffer);
        $this->commandOutput = $buffer->fetch();
        return $code;
    }

    private function clean(string $name): int
    {
        System::clearCache();
        System::clearRequestSession();
        $buffer = new \Symfony\Component\Console\Output\BufferedOutput();
        $code = Artisan::call('exment:storage-clean', ['table' => $name, '--force' => true], $buffer);
        $this->commandOutput = $buffer->fetch();
        return $code;
    }
}
