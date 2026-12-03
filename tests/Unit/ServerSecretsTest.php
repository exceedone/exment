<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Services\Encryption\KeyProviders\KeyProviderException;
use Exceedone\Exment\Services\Encryption\KeyProviders\KeyProviders;
use Exceedone\Exment\Services\Encryption\KeyProviders\SecretsClient;
use Exceedone\Exment\Services\Encryption\ServerSecrets;
use Exceedone\Exment\Services\SystemRequire\Security\ServerSecretsSecurity;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * The secrets of the server from a service (ISS00152, stage 2), with fakes of Secrets Manager and
 * Vault (no call leaves the machine): the names found set their settings, the others stay as .env
 * says; a service not reached leaves .env's values and tells why; the security check.
 */
class ServerSecretsTest extends UnitTestBase
{
    /** @var array<string, mixed> */
    protected $before = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['exment.secrets', 'database.connections.mysql.password', 'mail.mailers.smtp.password', 'exment.data_encryption_keys', 'database.redis.default.password'] as $key) {
            $this->before[$key] = config($key);
        }
        config(['exment.secrets.cache_seconds' => 0, 'database.default' => 'mysql']);
        ServerSecrets::reset();
    }

    protected function tearDown(): void
    {
        config($this->before);
        KeyProviders::$secrets = null;
        KeyProviders::$http = null;
        ServerSecrets::reset();
        parent::tearDown();
    }

    /**
     * @param array<string, string|false> $secrets id => SecretString (json_encode as it comes)
     */
    protected function fakeSecrets(array $secrets): void
    {
        KeyProviders::$secrets = new class (array_map('strval', $secrets)) implements SecretsClient {
            /** @param array<string, string> $secrets */
            public function __construct(protected array $secrets)
            {
            }

            public function secretString(string $secretId): string
            {
                if (!isset($this->secrets[$secretId])) {
                    throw new KeyProviderException('Secrets Manager GetSecretValue failed: ResourceNotFoundException');
                }
                return $this->secrets[$secretId];
            }
        };
    }

    public function testMoreNamesFromTheEnv(): void
    {
        config(['exment.secrets.map_env' => ' SMS_TOKEN:services.sms.token, SMS_TOKEN:services.sms.backup ,bad name:x.y,API_X:noDot,LOOP:exment.secrets.provider',
            'exment.secrets.map' => ['OTHER' => ['services.other.key']]]);
        $map = ServerSecrets::map();
        $this->assertSame(['services.sms.token', 'services.sms.backup'], $map['SMS_TOKEN']);
        $this->assertSame(['services.other.key'], $map['OTHER']);
        // not a name, not a setting key, the settings of the secrets themselves: left out
        $this->assertArrayNotHasKey('bad name', $map);
        $this->assertArrayNotHasKey('API_X', $map);
        $this->assertArrayNotHasKey('LOOP', $map);
        $this->assertArrayHasKey('DB_PASSWORD', $map);
        config(['exment.secrets.map_env' => '', 'exment.secrets.map' => []]);
    }

    public function testEnvChangesNothing(): void
    {
        config(['exment.secrets.provider' => 'env', 'database.connections.mysql.password' => 'from-env']);
        $this->assertSame([], ServerSecrets::apply());
        $this->assertSame('from-env', config('database.connections.mysql.password'));
        $this->assertNull(ServerSecrets::unavailable());
        $this->assertSame(SystemRequireResult::OK, (new ServerSecretsSecurity())->checkResult());
    }

    public function testSecretsManagerSetsTheSettings(): void
    {
        $this->fakeSecrets(['exment/server' => json_encode([
            'DB_PASSWORD' => 'db-secret', 'MAIL_PASSWORD' => 'mail-secret', 'DATA_ENCRYPTION_KEYS' => 'k1:abc',
            'SOMETHING_ELSE' => 'not used', 'lower_case' => 'ignored', 'NESTED' => ['no'],
        ])]);
        config(['exment.secrets.provider' => 'aws_secrets_manager', 'exment.secrets.secret_id' => 'exment/server',
            'database.connections.mysql.password' => 'from-env', 'database.redis.default.password' => 'redis-env',
            'exment.secrets.map' => ['SOMETHING_ELSE' => ['exment.something_else']]]);
        $set = ServerSecrets::apply();
        sort($set);
        $this->assertSame(['DATA_ENCRYPTION_KEYS', 'DB_PASSWORD', 'MAIL_PASSWORD', 'SOMETHING_ELSE'], $set);
        $this->assertSame('db-secret', config('database.connections.mysql.password'));
        $this->assertSame('mail-secret', config('mail.mailers.smtp.password'));
        $this->assertSame('k1:abc', config('exment.data_encryption_keys'));
        $this->assertSame('not used', config('exment.something_else'));
        // not in the secret: as .env says
        $this->assertSame('redis-env', config('database.redis.default.password'));
        $this->assertSame(SystemRequireResult::OK, (new ServerSecretsSecurity())->checkResult());
    }

    public function testNotReachedLeavesEnvAndTellsWhy(): void
    {
        $this->fakeSecrets([]);
        config(['exment.secrets.provider' => 'aws_secrets_manager', 'exment.secrets.secret_id' => 'exment/missing',
            'database.connections.mysql.password' => 'from-env']);
        $this->assertSame([], ServerSecrets::apply());
        $this->assertSame('from-env', config('database.connections.mysql.password'));
        $this->assertStringContainsString('ResourceNotFoundException', strval(ServerSecrets::unavailable()));
        $this->assertSame(SystemRequireResult::NG, (new ServerSecretsSecurity())->checkResult());

        // not a JSON object
        $this->fakeSecrets(['exment/text' => 'just a password']);
        config(['exment.secrets.secret_id' => 'exment/text']);
        ServerSecrets::reset();
        $this->assertSame([], ServerSecrets::apply());
        $this->assertStringContainsString('JSON', strval(ServerSecrets::unavailable()));

        // read, but none of the names Exment uses
        $this->fakeSecrets(['exment/other' => json_encode(['OTHER' => 'x'])]);
        config(['exment.secrets.secret_id' => 'exment/other']);
        ServerSecrets::reset();
        $this->assertSame(SystemRequireResult::WARNING, (new ServerSecretsSecurity())->checkResult());

        // an unknown provider, settings missing
        config(['exment.secrets.provider' => 'somewhere']);
        ServerSecrets::reset();
        $this->assertStringContainsString('Unknown EXMENT_SECRETS_PROVIDER', strval(ServerSecrets::unavailable()));
        config(['exment.secrets.provider' => 'aws_secrets_manager', 'exment.secrets.secret_id' => '']);
        ServerSecrets::reset();
        $this->assertStringContainsString('EXMENT_SECRETS_ID', strval(ServerSecrets::unavailable()));
    }

    public function testNotWrittenByConfigCache(): void
    {
        $this->fakeSecrets(['exment/server' => json_encode(['DB_PASSWORD' => 'db-secret', 'MAIL_PASSWORD' => ''])]);
        config(['exment.secrets.provider' => 'aws_secrets_manager', 'exment.secrets.secret_id' => 'exment/server',
            'database.connections.mysql.password' => 'from-env', 'mail.mailers.smtp.password' => 'mail-env']);
        // config:cache starting (the event of the console, also for Artisan::call): the fresh
        // application it makes in this process does not get the secrets
        event(new \Illuminate\Console\Events\CommandStarting('config:cache', new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\NullOutput()));
        $this->assertSame([], ServerSecrets::apply());
        $this->assertSame('from-env', config('database.connections.mysql.password'));
        $exported = var_export(config()->all(), true);
        $this->assertStringNotContainsString('db-secret', $exported);

        // another command: applied
        ServerSecrets::reset();
        ServerSecrets::onCommand('exment:backup');
        $this->assertSame(['DB_PASSWORD'], ServerSecrets::apply());
        $this->assertSame('db-secret', config('database.connections.mysql.password'));
        // an empty value of the service does not empty .env's
        $this->assertSame('mail-env', config('mail.mailers.smtp.password'));
    }

    public function testTheCommandOfACommandLine(): void
    {
        $this->assertSame('config:show', ServerSecrets::commandOf(['artisan', 'config:show', 'database']));
        // the options before the command are skipped
        $this->assertSame('config:show', ServerSecrets::commandOf(['artisan', '-v', 'config:show', 'database']));
        $this->assertSame('config:cache', ServerSecrets::commandOf(['artisan', '--env=production', '-q', 'config:cache']));
        $this->assertSame('config:cache', ServerSecrets::commandOf(['artisan', '--env', 'production', 'config:cache']));
        $this->assertSame('optimize', ServerSecrets::commandOf(['artisan', '--no-ansi', 'optimize']));
        $this->assertSame('', ServerSecrets::commandOf(['artisan', '-v']));
        $this->assertSame('', ServerSecrets::commandOf([]));
        foreach ([['artisan', '-v', 'config:show', 'database'], ['artisan', '--env', 'x', 'config:cache']] as $argv) {
            $this->assertContains(ServerSecrets::commandOf($argv), ServerSecrets::SUSPENDING_COMMANDS);
        }
    }

    public function testVaultOnlyOverTlsAndWithoutRedirects(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(307, ['Location' => 'https://elsewhere.example.test/steal'], ''),
        ]));
        $stack->push(Middleware::history($history));
        KeyProviders::$http = new Client(['handler' => $stack]);
        $base = ['exment.secrets.provider' => 'vault', 'exment.secrets.vault_path' => 'exment/prod', 'exment.secrets.vault_token' => 's.token'];
        // http to another machine: refused before anything is sent
        config($base + ['exment.secrets.vault_addr' => 'http://vault.example.test:8200']);
        $this->assertStringContainsString('https', strval(ServerSecrets::unavailable()));
        /** @var array<int, array<string, mixed>> $history */
        $this->assertCount(0, $history);
        // a redirect is not followed (the token would go with it)
        config($base + ['exment.secrets.vault_addr' => 'https://vault.example.test:8200']);
        ServerSecrets::reset();
        $this->assertStringContainsString('307', strval(ServerSecrets::unavailable()));
        /** @var array<int, array<string, mixed>> $history */
        $this->assertCount(1, $history);
        $this->assertFalse($history[0]['options']['allow_redirects']);
        // http to this machine: allowed
        config($base + ['exment.secrets.vault_addr' => 'http://127.0.0.1:8200']);
        ServerSecrets::reset();
        KeyProviders::$http = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], (string) json_encode(['data' => ['data' => ['DB_PASSWORD' => 'local']]])),
        ]))]);
        $this->assertNull(ServerSecrets::unavailable());
    }

    public function testTheCacheIsTheSites(): void
    {
        config(['exment.secrets.provider' => 'aws_secrets_manager', 'exment.secrets.secret_id' => 'exment/server', 'app.url' => 'https://a.example.invalid']);
        $a = ServerSecrets::cacheKey();
        config(['app.url' => 'https://b.example.invalid']);
        $b = ServerSecrets::cacheKey();
        // the sites of one PHP-FPM share APCu: each its own entry, the same secret or not
        $this->assertNotSame($a, $b);
        $this->assertStringStartsWith(ServerSecrets::CACHE_PREFIX, $a);
        // and the key tells nothing of the site
        $this->assertStringNotContainsString('example', $a);
        config(['app.url' => 'https://a.example.invalid']);
        $this->assertSame($a, ServerSecrets::cacheKey());
        // and of the place of the secret (another Vault, mount, namespace)
        config(['exment.secrets.vault_addr' => 'https://v2.example.invalid']);
        $this->assertNotSame($a, ServerSecrets::cacheKey());
    }

    public function testVaultKv(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], (string) json_encode(['data' => ['data' => ['DB_PASSWORD' => 'vault-db'], 'metadata' => ['version' => 3]]])),
            new Response(403, [], '{"errors":["permission denied"]}'),
        ]));
        $stack->push(Middleware::history($history));
        KeyProviders::$http = new Client(['handler' => $stack]);
        config(['exment.secrets.provider' => 'vault', 'exment.secrets.vault_addr' => 'https://vault.example.test:8200/',
            'exment.secrets.vault_mount' => 'secret', 'exment.secrets.vault_path' => 'exment/prod', 'exment.secrets.vault_token' => 's.token',
            'exment.secrets.vault_namespace' => 'team', 'database.connections.mysql.password' => 'from-env']);
        $this->assertSame(['DB_PASSWORD'], ServerSecrets::apply());
        $this->assertSame('vault-db', config('database.connections.mysql.password'));
        $request = $history[0]['request'];
        $this->assertSame('https://vault.example.test:8200/v1/secret/data/exment/prod', strval($request->getUri()));
        $this->assertSame('s.token', $request->getHeaderLine('X-Vault-Token'));
        $this->assertSame('team', $request->getHeaderLine('X-Vault-Namespace'));

        ServerSecrets::reset();
        $this->assertStringContainsString('403', strval(ServerSecrets::unavailable()));
        // the message never holds the token
        $this->assertStringNotContainsString('s.token', strval(ServerSecrets::unavailable()));
    }
}
