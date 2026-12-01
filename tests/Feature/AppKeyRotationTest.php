<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\BackupRun;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\AppKeyMigratable;
use Exceedone\Exment\Services\Encryption\AppKeyMigration;
use Exceedone\Exment\Services\Encryption\AppKeyRotation;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\Secrets;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

/**
 * APP_KEY changed (ISS00152, stage 3c), on a .env of the test's own (the site's is never touched):
 * rotate (a backup needed, the one before kept to read, .env kept), forget-previous (refused while
 * a value or a plugin not checked needs the key before), rollback; the plugins tell their own
 * secrets (AppKeyMigratable), "app:" values inside the options of the plugins move too.
 */
class AppKeyRotationTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<string, mixed> */
    protected $before = [];

    protected string $env;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        foreach (['app.key', 'app.previous_keys', 'exment.data_encryption_keys', 'exment.data_key_provider'] as $key) {
            $this->before[$key] = config($key);
        }
        config(['exment.data_encryption_keys' => '', 'exment.data_key_provider' => 'env']);
        DataKeys::reset();
        $this->env = sys_get_temp_dir() . '/exment-app-key-' . uniqid() . '.env';
        file_put_contents($this->env, "APP_NAME=Exment\nAPP_KEY=base64:" . base64_encode(str_repeat('o', 32)) . "\nDB_HOST=db\n");
        AppKeyRotation::$envPath = $this->env;
        AppKeyRotation::$backupPath = $this->env . '.kept';
        AppKeyMigration::$pluginHooks = [];
        FakePluginSecrets::$rows = [];
        DB::table(BackupRun::TABLE)->delete();
        System::app_key_migrate([]);
    }

    protected function tearDown(): void
    {
        config($this->before);
        app()->forgetInstance('encrypter');
        Facade::clearResolvedInstance('encrypter');
        DataKeys::reset();
        AppKeyRotation::$envPath = null;
        foreach (glob($this->env . '.kept/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->env . '.kept');
        AppKeyRotation::$backupPath = null;
        AppKeyMigration::$pluginHooks = null;
        @unlink($this->env);
        System::app_key_migrate([]);
        parent::tearDown();
    }

    protected function backup(): void
    {
        DB::table(BackupRun::TABLE)->insert(['uuid' => (string)\Illuminate\Support\Str::uuid(), 'kind' => BackupRun::KIND_BACKUP, 'triggered_by' => 'test',
            'status' => BackupRun::STATUS_SUCCEEDED, 'finished_at' => now()->subDay(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    }

    /** @param array<int, string> $previous */
    protected function key(string $key, array $previous = []): void
    {
        config(['app.key' => $key, 'app.previous_keys' => $previous]);
        app()->forgetInstance('encrypter');
        Facade::clearResolvedInstance('encrypter');
    }

    public function testRotateForgetAndRollBack(): void
    {
        $old = 'base64:' . base64_encode(str_repeat('o', 32));
        // no backup: nothing changed
        try {
            AppKeyRotation::rotate();
            $this->fail('rotated without a backup');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No backup', $e->getMessage());
        }
        $this->assertSame($old, AppKeyRotation::env()['APP_KEY']);

        $this->backup();
        $kept = AppKeyRotation::rotate()['kept'];
        $env = AppKeyRotation::env();
        $new = $env['APP_KEY'];
        $this->assertNotSame($old, $new);
        $this->assertStringStartsWith('base64:', $new);
        $this->assertSame([$old], AppKeyRotation::previousKeys());
        // the other lines as they were; the .env before kept, for the user of PHP only
        $this->assertSame('db', $env['DB_HOST']);
        $this->assertStringContainsString($old, strval(file_get_contents($kept)));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($kept)), -4));

        // a plugin not checked: the keys before are not forgotten
        AppKeyMigration::$pluginHooks = ['SomeonesPlugin' => ['state' => 'not_checked', 'class' => null]];
        $this->key($new, [$old]);
        try {
            AppKeyRotation::forgetPrevious();
            $this->fail('forgotten with a plugin not checked');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('SomeonesPlugin', $e->getMessage());
        }
        $this->assertSame([$old], AppKeyRotation::previousKeys());

        // a value still needing the key before: refused
        AppKeyMigration::$pluginHooks = ['FakePlugin' => ['state' => 'hook', 'class' => FakePluginSecrets::class]];
        $this->key($old);
        FakePluginSecrets::$rows = ['secret_enc' => Secrets::encrypt('hook-secret'), 'raw' => encrypt('raw-secret')];
        $this->key($new, [$old]);
        try {
            AppKeyRotation::forgetPrevious();
            $this->fail('forgotten with a value of the key before');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('migrate', $e->getMessage());
        }

        // moved: now forgotten
        $this->assertTrue(AppKeyMigration::migrate()['done']);
        $this->assertSame(0, AppKeyMigration::previousKeyNeeded());
        AppKeyRotation::forgetPrevious();
        $this->assertSame([], AppKeyRotation::previousKeys());
        $this->key($new);
        $this->assertSame('hook-secret', Secrets::decrypt(FakePluginSecrets::$rows['secret_enc']));
        $this->assertSame('raw-secret', decrypt(FakePluginSecrets::$rows['raw']));

        // rollback: needs a key before
        try {
            AppKeyRotation::rollback();
            $this->fail('rolled back without a key before');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('APP_PREVIOUS_KEYS is empty', $e->getMessage());
        }
        file_put_contents($this->env, "APP_KEY=" . $new . "\nAPP_PREVIOUS_KEYS=" . $old . "\n");
        AppKeyRotation::rollback();
        $this->assertSame($old, AppKeyRotation::env()['APP_KEY']);
        // what was written with the new one is still read
        $this->assertSame([$new], AppKeyRotation::previousKeys());
    }

    public function testTheHookAndTheOptionsOfThePlugins(): void
    {
        $old = 'base64:' . base64_encode(str_repeat('o', 32));
        $new = 'base64:' . base64_encode(str_repeat('n', 32));
        $this->key($old);
        // "app:" inside the options of a plugin (ExmentGroupware keeps the client secret of OAuth so)
        $pluginId = DB::table('plugins')->insertGetId(['uuid' => (string)\Illuminate\Support\Str::uuid(), 'plugin_name' => 'AppKeyNested' . uniqid(),
            'plugin_view_name' => 'nested', 'plugin_types' => '0', 'active_flg' => 0, 'created_at' => now(), 'updated_at' => now(),
            'options' => json_encode(['mail' => ['oauth' => ['client_secret' => Secrets::encrypt('oauth-secret')]], 'name' => 'x'])]);
        FakePluginSecrets::$rows = ['hook' => Secrets::encrypt('table-secret'), 'plain' => 'not a secret'];
        AppKeyMigration::$pluginHooks = ['FakePlugin' => ['state' => 'hook', 'class' => FakePluginSecrets::class], 'Quiet' => ['state' => 'none', 'class' => null]];
        $this->key($new, [$old]);

        $status = AppKeyMigration::status();
        $this->assertGreaterThanOrEqual(1, $status['plugins']['move']);
        $this->assertSame(1, $status['plugin_tables']['move']);
        $this->assertSame(1, $status['plugin_tables']['current']);
        $this->assertSame([], AppKeyMigration::uncheckedPlugins());
        // the dry run of the status changed nothing in the plugin
        $this->assertTrue(AppKeyMigration::readableWithCurrentKey(FakePluginSecrets::$rows['hook']) === false);

        $this->backup();
        $this->assertTrue(AppKeyMigration::migrate()['done']);
        $this->key($new);
        $options = json_decode(strval(DB::table('plugins')->where('id', $pluginId)->value('options')), true);
        $this->assertSame('oauth-secret', Secrets::decrypt($options['mail']['oauth']['client_secret']));
        $this->assertSame('x', $options['name']);
        $this->assertSame('table-secret', Secrets::decrypt(FakePluginSecrets::$rows['hook']));
        $this->assertSame('not a secret', FakePluginSecrets::$rows['plain']);
    }

    public function testAFailureKeepsTheKeysBefore(): void
    {
        $old = 'base64:' . base64_encode(str_repeat('o', 32));
        $new = 'base64:' . base64_encode(str_repeat('n', 32));
        file_put_contents($this->env, "APP_KEY=" . $new . "\nAPP_PREVIOUS_KEYS=" . $old . "\n");
        $this->key($new, [$old]);
        // a plugin whose hook throws: failed, and the keys before are kept
        AppKeyMigration::$pluginHooks = ['Broken' => ['state' => 'hook', 'class' => ThrowingPluginSecrets::class]];
        $status = AppKeyMigration::status();
        $this->assertSame(1, $status['plugin_tables']['failed']);
        $this->assertSame(1, AppKeyMigration::failed($status));
        try {
            AppKeyRotation::forgetPrevious();
            $this->fail('forgotten with a failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('failed', $e->getMessage());
        }
        $this->assertSame([$old], AppKeyRotation::previousKeys());

        // a dry run gives no value to keep, whatever the plugin does
        $this->key($old);
        FakePluginSecrets::$rows = ['a' => Secrets::encrypt('dry')];
        $this->key($new, [$old]);
        AppKeyMigration::$pluginHooks = ['FakePlugin' => ['state' => 'hook', 'class' => FakePluginSecrets::class]];
        FakePluginSecrets::$ignoreDryRun = true;
        try {
            AppKeyMigration::pluginTables(true);
        } finally {
            FakePluginSecrets::$ignoreDryRun = false;
        }
        $this->assertFalse(AppKeyMigration::readableWithCurrentKey(FakePluginSecrets::$rows['a']));

        // moved: forgotten, and the copies of .env (with the keys forgotten) taken away
        $this->backup();
        $this->assertTrue(AppKeyMigration::migrate()['done']);
        $this->assertSame('dry', Secrets::decrypt(FakePluginSecrets::$rows['a']));
        AppKeyRotation::rollback();
        $this->assertNotEmpty(glob($this->env . '.kept/env.*'));
        file_put_contents($this->env, "APP_KEY=" . $new . "\nAPP_PREVIOUS_KEYS=" . $old . "\n");
        $this->assertGreaterThanOrEqual(2, AppKeyRotation::forgetPrevious()["removed"]);
        $this->assertSame([], glob($this->env . '.kept/env.*') ?: []);
    }

    public function testTheSearchIndexStaysOurs(): void
    {
        $old = 'base64:' . base64_encode(str_repeat('o', 32));
        $new = 'base64:' . base64_encode(str_repeat('n', 32));
        $client = new FakeMeiliClient();
        $this->key($old);
        \Exceedone\Exment\Services\Meili\MeiliIndexOwnership::forget();
        \Exceedone\Exment\Services\Meili\MeiliIndexOwnership::claim($this->asClient($client), 'exment_test');
        $marked = $client->docs['exment_test__owner']['fingerprint'];

        // rotated: the mark of the key before is ours, marked again with the key of now
        $this->key($new, [$old]);
        \Exceedone\Exment\Services\Meili\MeiliIndexOwnership::forget();
        \Exceedone\Exment\Services\Meili\MeiliIndexOwnership::claim($this->asClient($client), 'exment_test');
        $this->assertNotSame($marked, $client->docs['exment_test__owner']['fingerprint']);
        $this->assertSame(\Exceedone\Exment\Services\Meili\MeiliIndexOwnership::fingerprint(), $client->docs['exment_test__owner']['fingerprint']);

        // the keys before forgotten: still ours
        $this->key($new);
        \Exceedone\Exment\Services\Meili\MeiliIndexOwnership::forget();
        \Exceedone\Exment\Services\Meili\MeiliIndexOwnership::claim($this->asClient($client), 'exment_test');

        // another installation's mark is never taken
        $client->docs['exment_test__owner']['fingerprint'] = str_repeat('a', 32);
        \Exceedone\Exment\Services\Meili\MeiliIndexOwnership::forget();
        $this->expectException(\Exceedone\Exment\Exceptions\MeiliForeignIndexException::class);
        try {
            \Exceedone\Exment\Services\Meili\MeiliIndexOwnership::claim($this->asClient($client), 'exment_test');
        } finally {
            \Exceedone\Exment\Services\Meili\MeiliIndexOwnership::forget();
        }
    }

    public function testTheCommand(): void
    {
        $this->command('exment:app-key', ['action' => 'rotate'])->assertExitCode(1);
        $this->backup();
        $this->command('exment:app-key', ['action' => 'rotate'])->assertExitCode(0);
        AppKeyMigration::$pluginHooks = ['SomeonesPlugin' => ['state' => 'not_checked', 'class' => null]];
        $this->command('exment:app-key', ['action' => 'status'])->expectsOutputToContain('SomeonesPlugin')->assertExitCode(0);
        $this->command('exment:app-key', ['action' => 'forget-previous'])->assertExitCode(1);
        $this->command('exment:app-key', ['action' => 'rollback'])->assertExitCode(0);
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

    /**
     * The fake, given where the service takes a Meilisearch client (it only calls what the fake has).
     *
     * @return \Meilisearch\Client
     */
    protected function asClient(FakeMeiliClient $client)
    {
        /** @var \Meilisearch\Client $as */
        $as = $client;
        return $as;
    }
}

/** A plugin keeping secrets in a table of its own (here: a static array). */
class FakePluginSecrets implements AppKeyMigratable
{
    /** @var array<string, string> */
    public static $rows = [];

    /** @var bool a careless plugin: writes on a dry run too */
    public static $ignoreDryRun = false;

    /** @return array<string, int> */
    public static function appKeySecrets(\Closure $convert, bool $dryRun): array
    {
        $counts = ['current' => 0, 'move' => 0, 'unreadable' => 0];
        foreach (static::$rows as $id => $stored) {
            $result = $convert($stored);
            $counts[$result['state']]++;
            if ((!$dryRun || static::$ignoreDryRun) && $result['state'] === 'move' && isset($result['new'])) {
                static::$rows[$id] = strval($result['new']);
            }
        }
        return $counts;
    }
}

/** A plugin whose hook fails. */
class ThrowingPluginSecrets implements AppKeyMigratable
{
    /** @return array<string, int> */
    public static function appKeySecrets(\Closure $convert, bool $dryRun): array
    {
        throw new \RuntimeException('broken');
    }
}

/** A Meilisearch with the owner marks only (in memory). */
class FakeMeiliClient
{
    /** @var array<string, array<string, mixed>> marker index => its document */
    public $docs = [];

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createIndex(string $name, array $options = []): array
    {
        return ['taskUid' => 1];
    }

    /**
     * @param int $uid
     * @param int $timeout
     * @return array<string, mixed>
     */
    public function waitForTask($uid, $timeout = 0): array
    {
        return [];
    }

    public function index(string $name): object
    {
        $client = $this;
        return new class ($client, $name) {
            public function __construct(private FakeMeiliClient $client, private string $name)
            {
            }

            /**
             * @param string|int $id
             * @return array<string, mixed>
             */
            public function getDocument($id): array
            {
                if (!isset($this->client->docs[$this->name])) {
                    $response = new \GuzzleHttp\Psr7\Response(404);
                    throw new \Meilisearch\Exceptions\ApiException($response, ['message' => 'not found', 'code' => 'document_not_found']);
                }
                return $this->client->docs[$this->name];
            }

            /**
             * @param array<int, array<string, mixed>> $docs
             * @param string|null $key
             * @return array<string, mixed>
             */
            public function addDocuments(array $docs, $key = null): array
            {
                $this->client->docs[$this->name] = $docs[0];
                return ['taskUid' => 1];
            }
        };
    }
}
