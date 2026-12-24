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
        $this->assertStringContainsString('write CACHE_STORE=file and CACHE_DRIVER=file', $lines[0]);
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

    public function testTheEnvFileIsReadAsDotenv(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'prepare74env');
        file_put_contents($path, implode("\n", ['APP_KEY=base64:x', 'export CACHE_STORE="redis"', 'CACHE_DRIVER=file # old', 'CACHE_STORE=other', "BROADCAST_DRIVER='log'"]));
        try {
            $env = Prepare74::readEnv($path, ['CACHE_STORE', 'CACHE_DRIVER', 'BROADCAST_CONNECTION', 'BROADCAST_DRIVER']);
        } finally {
            @unlink($path);
        }
        $this->assertSame(['CACHE_STORE' => 'redis', 'CACHE_DRIVER' => 'file', 'BROADCAST_DRIVER' => 'log'], $env);
    }
}
