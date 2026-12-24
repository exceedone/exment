<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\EnvNames;
use PHPUnit\Framework\TestCase;

/**
 * A name of .env that the configuration of the site does not use (EnvNames): told, with the name and the
 * name of the store only; a right site is told nothing. No application needed.
 */
class EnvNamesTest extends TestCase
{
    private const READS_DRIVER = "<?php return ['default' => env('CACHE_DRIVER', 'file')];";
    private const READS_BOTH = "<?php return ['default' => env('CACHE_STORE') ?: (env('CACHE_DRIVER') ?: 'file')];";
    private const READS_STORE = "<?php return ['default' => env('CACHE_STORE', 'database')];";
    private const FIXED = "<?php return ['default' => 'redis'];";

    /**
     * @param array<string, string> $env
     * @param array<string, mixed> $config
     * @param array<string, string|null> $sources
     * @return array<int, array<string, string>>
     */
    private function findings(array $env, array $config, array $sources, bool $cached = false): array
    {
        $values = ['cache.default' => 'file', 'broadcasting.default' => 'null', 'queue.default' => 'sync', 'filesystems.default' => 'local', 'mail.default' => 'smtp'];
        $files = [
            'cache.default' => self::READS_DRIVER,
            'broadcasting.default' => "<?php return ['default' => env('BROADCAST_DRIVER', 'null')];",
            'queue.default' => "<?php return ['default' => env('QUEUE_CONNECTION', 'sync')];",
            'filesystems.default' => "<?php return ['default' => env('FILESYSTEM_DISK', 'local')];",
            'mail.default' => "<?php return ['default' => env('MAIL_MAILER', 'smtp')];",
        ];
        return EnvNames::findings($env, array_merge($values, $config), array_merge($files, $sources), $cached);
    }

    public function testANameTheConfigurationDoesNotReadIsTold(): void
    {
        // the site on 8.0: .env as Laravel 11 writes it, config/cache.php of the boilerplate of 7.x
        $found = $this->findings(['CACHE_STORE' => 'redis'], ['cache.default' => 'file'], []);
        $this->assertCount(1, $found);
        $this->assertSame(EnvNames::NOT_READ, $found[0]['code']);
        $this->assertSame(['CACHE_STORE', 'redis', 'file', 'config/cache.php', 'CACHE_DRIVER'], [$found[0]['name'], $found[0]['value'], $found[0]['now'], $found[0]['file'], $found[0]['reads']]);
    }

    public function testBothNamesWithDifferentValuesTellWhichIsUsed(): void
    {
        $found = $this->findings(['CACHE_STORE' => 'redis', 'CACHE_DRIVER' => 'file'], ['cache.default' => 'redis'], ['cache.default' => self::READS_BOTH]);
        $this->assertCount(1, $found);
        $this->assertSame(EnvNames::BOTH, $found[0]['code']);
        $this->assertSame('CACHE_STORE', $found[0]['used']);
        $this->assertSame('CACHE_DRIVER', $found[0]['name']);
    }

    public function testAConfigurationThatSetsTheValueItselfIsToldAsSuch(): void
    {
        $found = $this->findings(['CACHE_DRIVER' => 'file'], ['cache.default' => 'redis'], ['cache.default' => self::FIXED]);
        $this->assertCount(1, $found);
        $this->assertSame(EnvNames::SET_BY_CONFIG, $found[0]['code']);
        $this->assertSame('', $found[0]['write']);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: array<string, mixed>, 2: array<string, string|null>}>
     */
    public static function rightSiteProvider(): array
    {
        return [
            'the new name, used' => [['CACHE_STORE' => 'redis'], ['cache.default' => 'redis'], ['cache.default' => self::READS_BOTH]],
            'the name before, used' => [['CACHE_DRIVER' => 'redis'], ['cache.default' => 'redis'], []],
            'both the same' => [['CACHE_STORE' => 'redis', 'CACHE_DRIVER' => 'redis'], ['cache.default' => 'redis'], ['cache.default' => self::READS_BOTH]],
            'an empty new name' => [['CACHE_STORE' => '', 'CACHE_DRIVER' => 'redis'], ['cache.default' => 'redis'], ['cache.default' => self::READS_BOTH]],
            'nothing in .env' => [[], [], []],
            'a fixed value and the same line' => [['CACHE_DRIVER' => 'redis'], ['cache.default' => 'redis'], ['cache.default' => self::FIXED]],
            'an old name with the value in use' => [['QUEUE_DRIVER' => 'sync', 'MAIL_DRIVER' => 'smtp'], [], []],
            'other names' => [['DB_PASSWORD' => 'x', 'SESSION_DRIVER' => 'redis'], [], []],
        ];
    }

    /**
     * @param array<string, string> $env
     * @param array<string, mixed> $config
     * @param array<string, string|null> $sources
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rightSiteProvider')]
    public function testARightSiteIsToldNothing(array $env, array $config, array $sources): void
    {
        $this->assertSame([], $this->findings($env, $config, $sources));
    }

    public function testAnOldNameOfQueueFilesOrMailIsNotUsed(): void
    {
        $found = $this->findings(['QUEUE_DRIVER' => 'redis', 'FILESYSTEM_DRIVER' => 's3', 'MAIL_DRIVER' => 'log'], [], []);
        $this->assertSame([EnvNames::NOT_READ, EnvNames::NOT_READ, EnvNames::NOT_READ], array_column($found, 'code'));
        $this->assertSame(['QUEUE_DRIVER', 'FILESYSTEM_DRIVER', 'MAIL_DRIVER'], array_column($found, 'name'));
        $this->assertSame(['QUEUE_CONNECTION', 'FILESYSTEM_DISK', 'MAIL_MAILER'], array_column($found, 'reads'));
        // what to write instead
        $this->assertSame(['QUEUE_CONNECTION', 'FILESYSTEM_DISK', 'MAIL_MAILER'], array_column($found, 'write'));
    }

    public function testTheMailerExmentSetsWhileItRunsIsNotTold(): void
    {
        // the mails sent with OAuth (MailOAuth), the server saved on the screen, the demo site: another mailer in use
        foreach ([true, false] as $cached) {
            $this->assertSame([], $this->findings(['MAIL_MAILER' => 'smtp'], ['mail.default' => 'exment_oauth'], [], $cached));
        }
        // a name the file does not read is still told
        $this->assertSame([EnvNames::NOT_READ], array_column($this->findings(['MAIL_DRIVER' => 'log'], ['mail.default' => 'exment_oauth'], []), 'code'));
        // and a file that sets the mailer itself
        $this->assertSame([EnvNames::SET_BY_CONFIG], array_column($this->findings(['MAIL_MAILER' => 'smtp'], ['mail.default' => 'log'], ['mail.default' => "<?php return ['default' => 'log'];"]), 'code'));
    }

    public function testACachedConfigurationThatIsOldIsTold(): void
    {
        $env = ['CACHE_STORE' => 'redis'];
        $config = ['cache.default' => 'file'];
        $sources = ['cache.default' => self::READS_STORE];
        $this->assertSame(EnvNames::CACHED, $this->findings($env, $config, $sources, true)[0]['code']);
        $this->assertSame(EnvNames::DIFFERS, $this->findings($env, $config, $sources, false)[0]['code']);
    }

    public function testWithoutTheFileTheNewNameIsRead(): void
    {
        $found = $this->findings(['CACHE_DRIVER' => 'redis'], ['cache.default' => 'database'], ['cache.default' => null]);
        $this->assertSame(EnvNames::NOT_READ, $found[0]['code']);
        $this->assertSame('CACHE_STORE', $found[0]['reads']);
    }

    public function testOnlyTheNameOfAStoreIsShown(): void
    {
        $found = $this->findings(['CACHE_STORE' => 'p@ss word="x"'], ['cache.default' => 'file'], []);
        $this->assertSame('(…)', $found[0]['value']);
        $this->assertStringNotContainsString('p@ss', implode(' ', $found[0]));
    }

    /**
     * @param array<int, string> $lines
     */
    private function envFile(array $lines): string
    {
        $dir = sys_get_temp_dir() . '/envnames-' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/.env', implode("\n", $lines));
        return $dir . '/.env';
    }

    private function removeEnvFile(string $path): void
    {
        @unlink($path);
        @rmdir(dirname($path));
    }

    /**
     * @param array<int, string> $lines
     * @param array<string, string> $server
     * @return array<string, array{value: string, from: string}>|null
     */
    private function read(array $lines, array $server = []): ?array
    {
        $path = $this->envFile($lines);
        try {
            return EnvNames::readEnv($path, $server);
        } finally {
            $this->removeEnvFile($path);
        }
    }

    public function testTheEnvFileIsReadAsDotenv(): void
    {
        $env = $this->read([
            '# a comment',
            'APP_KEY=base64:secret',
            'export CACHE_STORE="redis"',
            "BROADCAST_DRIVER='log'",
            'QUEUE_DRIVER=database # left from 5.x',
            'MAIL_DRIVER=',
            // the last line of a name counts (Dotenv)
            'CACHE_STORE=file',
        ]);
        $this->assertSame([
            'CACHE_STORE' => ['value' => 'file', 'from' => EnvNames::FROM_ENV],
            'BROADCAST_DRIVER' => ['value' => 'log', 'from' => EnvNames::FROM_ENV],
            'QUEUE_DRIVER' => ['value' => 'database', 'from' => EnvNames::FROM_ENV],
        ], $env);
    }

    public function testAVariableOfTheServerWinsOverEnv(): void
    {
        $this->assertSame(['CACHE_DRIVER' => ['value' => 'redis', 'from' => EnvNames::FROM_SERVER]], $this->read(['CACHE_DRIVER=file'], ['CACHE_DRIVER' => 'redis']));
        // only on the server
        $this->assertSame(['CACHE_DRIVER' => ['value' => 'redis', 'from' => EnvNames::FROM_SERVER]], $this->read([], ['CACHE_DRIVER' => 'redis']));
        // the same value on the server as in .env (Laravel put it there when it read .env): from .env
        $this->assertSame(['CACHE_DRIVER' => ['value' => 'redis', 'from' => EnvNames::FROM_ENV]], $this->read(['CACHE_DRIVER=redis'], ['CACHE_DRIVER' => 'redis']));
    }

    public function testValuesOfEnvAsLaravelGivesThem(): void
    {
        $this->assertSame(['CACHE_DRIVER' => ['value' => 'redis', 'from' => EnvNames::FROM_ENV]], $this->read(['CACHE_DRIVER=${MY}'], ['MY' => 'redis']));
        $this->assertSame(['CACHE_DRIVER' => ['value' => 'redis', 'from' => EnvNames::FROM_ENV]], $this->read(['CACHE_STORE= # none', 'CACHE_DRIVER=redis']));
        $this->assertSame(['BROADCAST_DRIVER' => ['value' => 'log', 'from' => EnvNames::FROM_ENV]], $this->read(['BROADCAST_CONNECTION=null', 'BROADCAST_DRIVER=log']));
        $this->assertSame([], $this->read(['CACHE_STORE=(null)', 'CACHE_DRIVER=empty', 'QUEUE_DRIVER=(empty)']));
    }

    public function testABrokenEnvIsNotRead(): void
    {
        $this->assertNull($this->read(['CACHE_STORE="redis']));
    }

    /**
     * The shapes of .env and of the variables of the server that staff-pc looked at, and more.
     *
     * @return array<string, array{0: array<int, string>, 1: array<string, string>}>
     */
    public static function shapeProvider(): array
    {
        return [
            'two lines of one name' => [['CACHE_DRIVER=file', 'CACHE_DRIVER=redis'], []],
            'only on the server' => [[], ['CACHE_DRIVER' => 'redis']],
            'the server and .env' => [['CACHE_DRIVER=file'], ['CACHE_DRIVER' => 'redis']],
            'a variable of the server in a value' => [['CACHE_DRIVER=${ENVNAMES_MY}'], ['ENVNAMES_MY' => 'redis']],
            'a variable of .env in a value' => [['ENVNAMES_MY=redis', 'CACHE_DRIVER=${ENVNAMES_MY}'], []],
            'empty with a comment' => [['CACHE_STORE= # none', 'CACHE_DRIVER=redis'], []],
            'null in words' => [['BROADCAST_CONNECTION=null', 'BROADCAST_DRIVER=log'], []],
            '(null), empty, (empty)' => [['CACHE_STORE=(null)', 'CACHE_DRIVER=empty', 'QUEUE_DRIVER=(empty)'], []],
            'quotes' => [['CACHE_STORE="redis"', "BROADCAST_DRIVER='log'", 'QUEUE_DRIVER="data base"'], []],
            'export and comments' => [['# x', 'export CACHE_STORE=redis # the cache', 'MAIL_DRIVER=log'], []],
            'crlf' => [["CACHE_STORE=redis\r", "QUEUE_DRIVER=sync\r"], []],
            'true and false' => [['CACHE_STORE=true', 'CACHE_DRIVER=(false)'], []],
            'quotes on the server' => [[], ['CACHE_STORE' => '"redis"']],
        ];
    }

    /**
     * What readEnv() gives is what Laravel's env() gives, with .env read by Laravel (a site without a cached
     * configuration) and without (with a cached configuration the variables of the server are those of the
     * process before .env).
     *
     * @param array<int, string> $lines
     * @param array<string, string> $server
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('shapeProvider')]
    public function testTheSameAsTheEnvOfLaravel(array $lines, array $server): void
    {
        $names = ['CACHE_STORE', 'CACHE_DRIVER', 'BROADCAST_CONNECTION', 'BROADCAST_DRIVER', 'QUEUE_CONNECTION', 'QUEUE_DRIVER', 'FILESYSTEM_DISK', 'FILESYSTEM_DRIVER', 'MAIL_MAILER', 'MAIL_DRIVER', 'ENVNAMES_MY'];
        $clean = function () use ($names) {
            foreach ($names as $name) {
                unset($_SERVER[$name], $_ENV[$name]);
                putenv($name);
            }
        };
        $clean();
        $path = $this->envFile($lines);
        try {
            foreach ($server as $name => $value) {
                $_SERVER[$name] = $_ENV[$name] = $value;
                putenv($name . '=' . $value);
            }
            // a cached configuration: .env is not loaded into the process
            $before = EnvNames::readEnv($path);
            // Laravel loads .env as LoadEnvironmentVariables does
            $repository = \Dotenv\Repository\RepositoryBuilder::createWithDefaultAdapters()
                ->addAdapter(\Dotenv\Repository\Adapter\PutenvAdapter::class)->immutable()->make();
            \Dotenv\Dotenv::create($repository, dirname($path), '.env')->safeLoad();
            $after = EnvNames::readEnv($path);
            foreach (array_slice($names, 0, 10) as $name) {
                $real = \Illuminate\Support\Env::get($name);
                $expected = $real === null || $real === '' || $real === false ? null : strval($real);
                $this->assertSame($expected, $before[$name]['value'] ?? null, "$name, before .env is loaded");
                $this->assertSame($expected, $after[$name]['value'] ?? null, "$name, after .env is loaded");
            }
        } finally {
            $clean();
            $this->removeEnvFile($path);
        }
    }

    public function testTheLineSaysWhereAndWhatToSet(): void
    {
        $words = function (string $key, array $replace): string {
            return $key . '|' . implode('|', array_map(fn ($k) => $k . '=' . $replace[$k], array_keys(array_intersect_key($replace, array_flip(['where', 'assign', 'name', 'from'])))));
        };
        $finding = ['code' => EnvNames::NOT_READ, 'name' => 'CACHE_STORE', 'value' => 'redis', 'from' => EnvNames::FROM_SERVER, 'now' => 'file', 'file' => 'config/cache.php', 'reads' => 'CACHE_DRIVER', 'write' => 'CACHE_DRIVER', 'used' => ''];
        $line = EnvNames::line($finding, $words);
        $this->assertStringContainsString('where=where_server|', $line);
        $this->assertStringContainsString('assign=CACHE_DRIVER=redis', $line);
        // a value not shown: the same value as now
        $line = EnvNames::line(['value' => EnvNames::HIDDEN, 'from' => EnvNames::FROM_ENV] + $finding, $words);
        $this->assertStringContainsString('where=where_env|', $line);
        $this->assertStringContainsString('assign=same_value|name=CACHE_DRIVER|from=CACHE_STORE', $line);
        $this->assertStringNotContainsString('CACHE_DRIVER=(…)', $line);
    }
}
