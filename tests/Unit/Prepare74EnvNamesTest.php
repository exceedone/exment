<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Prepare74;
use PHPUnit\Framework\TestCase;

/**
 * exment:prepare-74: a site whose cache (or broadcasting) would be another store with the config files of 8.0
 * (CACHE_STORE, then CACHE_DRIVER, then "file") is told before the update, with what to write to keep it.
 * No application needed.
 */
class Prepare74EnvNamesTest extends TestCase
{
    /**
     * @param array<string, string> $env
     * @return array<int, string>
     */
    private function lines(array $env, string $cache, string $broadcast = 'null'): array
    {
        return Prepare74::envNames($env, ['cache.default' => $cache, 'broadcasting.default' => $broadcast]);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string, 2: string}>
     */
    public static function unchangedProvider(): array
    {
        return [
            'the boilerplate, CACHE_DRIVER' => [['CACHE_DRIVER' => 'redis'], 'redis', 'null'],
            'the zip, CACHE_STORE' => [['CACHE_STORE' => 'database'], 'database', 'null'],
            'both the same' => [['CACHE_STORE' => 'redis', 'CACHE_DRIVER' => 'redis'], 'redis', 'null'],
            'an empty new name' => [['CACHE_STORE' => '', 'CACHE_DRIVER' => 'redis'], 'redis', 'null'],
            'nothing, the boilerplate' => [[], 'file', 'null'],
            'broadcasting, the old name' => [['BROADCAST_DRIVER' => 'log'], 'file', 'log'],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unchangedProvider')]
    public function testASiteThatKeepsItsStoreIsToldNothing(array $env, string $cache, string $broadcast): void
    {
        $this->assertSame([], $this->lines($env, $cache, $broadcast));
    }

    public function testBothNamesWithDifferentValues(): void
    {
        // 7.3 reads CACHE_DRIVER (file); 8.0 would read CACHE_STORE (redis)
        $lines = $this->lines(['CACHE_STORE' => 'redis', 'CACHE_DRIVER' => 'file'], 'file');
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('it would be redis', $lines[0]);
        $this->assertStringContainsString('set CACHE_STORE=file and CACHE_DRIVER=file in .env', $lines[0]);
    }

    public function testOnlyTheNewNameThatTheConfigurationDoesNotReadNow(): void
    {
        $lines = $this->lines(['CACHE_STORE' => 'redis'], 'file');
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('it would be redis', $lines[0]);
    }

    public function testTheZipWithoutALineWouldGoFromDatabaseToFile(): void
    {
        $lines = $this->lines([], 'database');
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Exment 7.3 uses database', $lines[0]);
        $this->assertStringContainsString('it would be file', $lines[0]);
        $this->assertStringContainsString('CACHE_STORE=database and CACHE_DRIVER=database', $lines[0]);
    }

    public function testTheOldNameThatTheZipDoesNotRead(): void
    {
        // the config of the zip reads CACHE_STORE only (database); 8.0 would read CACHE_DRIVER too
        $lines = $this->lines(['CACHE_DRIVER' => 'redis'], 'database');
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('it would be redis', $lines[0]);
    }

    public function testOnlyTheNameOfAStoreIsShown(): void
    {
        $lines = $this->lines(['CACHE_STORE' => 'p@ss word'], 'file');
        $this->assertCount(1, $lines);
        $this->assertStringNotContainsString('p@ss', $lines[0]);
        $this->assertStringContainsString('(…)', $lines[0]);
    }

    public function testAStoreOfNowNotShownIsToBeSetAsItIs(): void
    {
        $lines = $this->lines([], 'my store');
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('both to the value in use now', $lines[0]);
        $this->assertStringNotContainsString('=(…)', $lines[0]);
    }

    public function testAValueOfTheServerIsToBeSetOnTheServer(): void
    {
        $lines = Prepare74::envNames(['CACHE_STORE' => ['value' => 'redis', 'from' => Prepare74::FROM_SERVER]], ['cache.default' => 'file', 'broadcasting.default' => 'null']);
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('in the environment variables of the server (Docker and so on)', $lines[0]);
        $this->assertStringContainsString('サーバーの環境変数', $lines[0]);
    }

    /**
     * @param array<int, string> $lines
     */
    private function envFile(array $lines): string
    {
        $dir = sys_get_temp_dir() . '/prepare74env-' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/.env', implode("\n", $lines));
        return $dir . '/.env';
    }

    private function removeEnvFile(string $path): void
    {
        @unlink($path);
        @rmdir(dirname($path));
    }

    private const NAMES = ['CACHE_STORE', 'CACHE_DRIVER', 'BROADCAST_CONNECTION', 'BROADCAST_DRIVER'];

    public function testTheEnvFileIsReadAsDotenv(): void
    {
        $path = $this->envFile(['APP_KEY=base64:x', 'export CACHE_STORE="redis"', 'CACHE_DRIVER=file # old', 'CACHE_STORE=other', "BROADCAST_DRIVER='log'", 'BROADCAST_CONNECTION=null']);
        try {
            $env = Prepare74::readEnv($path, self::NAMES, []);
        } finally {
            $this->removeEnvFile($path);
        }
        // the last line of a name counts (Dotenv); null in words is not set
        $this->assertSame([
            'CACHE_STORE' => ['value' => 'other', 'from' => Prepare74::FROM_ENV],
            'CACHE_DRIVER' => ['value' => 'file', 'from' => Prepare74::FROM_ENV],
            'BROADCAST_DRIVER' => ['value' => 'log', 'from' => Prepare74::FROM_ENV],
        ], $env);
    }

    public function testAVariableOfTheServerWinsAndABrokenEnvIsNotRead(): void
    {
        $path = $this->envFile(['CACHE_DRIVER=file']);
        try {
            $this->assertSame(['CACHE_DRIVER' => ['value' => 'redis', 'from' => Prepare74::FROM_SERVER]], Prepare74::readEnv($path, self::NAMES, ['CACHE_DRIVER' => 'redis']));
        } finally {
            $this->removeEnvFile($path);
        }
        $path = $this->envFile(['CACHE_STORE="redis']);
        try {
            $this->assertNull(Prepare74::readEnv($path, self::NAMES, []));
        } finally {
            $this->removeEnvFile($path);
        }
    }

    /**
     * @return array<string, array{0: array<int, string>, 1: array<string, string>}>
     */
    public static function shapeProvider(): array
    {
        return [
            'two lines of one name' => [['CACHE_DRIVER=file', 'CACHE_DRIVER=redis'], []],
            'only on the server' => [[], ['CACHE_DRIVER' => 'redis']],
            'the server and .env' => [['CACHE_DRIVER=file'], ['CACHE_DRIVER' => 'redis']],
            'a variable of the server in a value' => [['CACHE_DRIVER=${PREPARE74_MY}'], ['PREPARE74_MY' => 'redis']],
            'empty with a comment' => [['CACHE_STORE= # none', 'CACHE_DRIVER=redis'], []],
            'null in words' => [['BROADCAST_CONNECTION=null', 'BROADCAST_DRIVER=log'], []],
            '(null), empty, (empty)' => [['CACHE_STORE=(null)', 'CACHE_DRIVER=empty', 'BROADCAST_DRIVER=(empty)'], []],
            'quotes, export, crlf' => [["export CACHE_STORE=\"redis\"\r", "BROADCAST_DRIVER='log'\r"], []],
        ];
    }

    /**
     * What readEnv() gives is what Laravel's env() gives (.env loaded by Laravel or not).
     *
     * @param array<int, string> $lines
     * @param array<string, string> $server
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('shapeProvider')]
    public function testTheSameAsTheEnvOfLaravel(array $lines, array $server): void
    {
        $all = array_merge(self::NAMES, ['PREPARE74_MY']);
        $clean = function () use ($all) {
            foreach ($all as $name) {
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
            $before = Prepare74::readEnv($path, self::NAMES);
            $repository = \Dotenv\Repository\RepositoryBuilder::createWithDefaultAdapters()
                ->addAdapter(\Dotenv\Repository\Adapter\PutenvAdapter::class)->immutable()->make();
            \Dotenv\Dotenv::create($repository, dirname($path), '.env')->safeLoad();
            $after = Prepare74::readEnv($path, self::NAMES);
            foreach (self::NAMES as $name) {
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
}
