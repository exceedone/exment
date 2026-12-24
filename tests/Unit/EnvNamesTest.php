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

    public function testTheEnvFileIsReadAsDotenv(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'envnames');
        file_put_contents($path, implode("\n", [
            '# a comment',
            'APP_KEY=base64:secret',
            'export CACHE_STORE="redis"',
            "BROADCAST_DRIVER='log'",
            'QUEUE_DRIVER=database # left from 5.x',
            'MAIL_DRIVER=',
            'CACHE_STORE=file',
        ]));
        try {
            $env = EnvNames::readEnv($path);
        } finally {
            @unlink($path);
        }
        $this->assertSame(['CACHE_STORE' => 'redis', 'BROADCAST_DRIVER' => 'log', 'QUEUE_DRIVER' => 'database', 'MAIL_DRIVER' => ''], $env);
    }

    public function testTheEnvironmentOfTheProcessIsReadForANameNotInTheFile(): void
    {
        putenv('FILESYSTEM_DISK=s3');
        try {
            // the environment of the tests may give other names (phpunit.xml): only this one is looked at
            $this->assertSame('s3', EnvNames::readEnv('/no/such/.env', true)['FILESYSTEM_DISK'] ?? null);
            $this->assertSame([], EnvNames::readEnv('/no/such/.env', false));
        } finally {
            putenv('FILESYSTEM_DISK');
        }
    }
}
