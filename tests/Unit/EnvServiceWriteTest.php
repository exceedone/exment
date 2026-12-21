<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\EnvService;

/**
 * EnvService::setEnv reads and writes .env under one lock: the lines it does not change are kept.
 */
class EnvServiceWriteTest extends UnitTestBase
{
    /** @var string */
    private $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'exment-env-');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    public function testValuesAreSetAndTheOtherLinesKept(): void
    {
        file_put_contents($this->path, "APP_NAME=Exment\nAPP_KEY=base64:abc\n# a comment\nDB_HOST=db\n");
        EnvService::setEnv(['DB_HOST' => 'localhost', 'NEW_VALUE' => 'a b'], false, $this->path);
        $this->assertSame(
            "APP_NAME=Exment\nAPP_KEY=base64:abc\n# a comment\nDB_HOST=localhost\nNEW_VALUE=\"a b\"\n",
            file_get_contents($this->path)
        );
    }

    public function testValuesAreRemoved(): void
    {
        file_put_contents($this->path, "APP_KEY=base64:abc\r\nAPP_PREVIOUS_KEYS=x\r\nAPP_PREVIOUS_KEYS=y\r\nDB_HOST=db\r\n");
        EnvService::setEnv(['APP_PREVIOUS_KEYS' => ''], true, $this->path);
        $this->assertSame("APP_KEY=base64:abc\nDB_HOST=db\n", file_get_contents($this->path));
    }

    public function testAShorterFileLeavesNothingOfTheOldOne(): void
    {
        file_put_contents($this->path, "APP_KEY=base64:abc\nLONG_VALUE=" . str_repeat('x', 200) . "\n");
        EnvService::setEnv(['LONG_VALUE' => ''], true, $this->path);
        $this->assertSame("APP_KEY=base64:abc\n", file_get_contents($this->path));
    }

    /**
     * The new line at the end of the file is kept (the fix of the security check wrote the file
     * without it); a file without one, or an empty file, gets none.
     */
    public function testTheEndOfTheFileIsKeptAsItWas(): void
    {
        file_put_contents($this->path, "APP_DEBUG=true\nAPP_ENV=local\n");
        EnvService::setEnv(['APP_DEBUG' => 'false'], false, $this->path);
        $this->assertSame("APP_DEBUG=false\nAPP_ENV=local\n", file_get_contents($this->path));

        file_put_contents($this->path, "APP_DEBUG=true\nAPP_ENV=local");
        EnvService::setEnv(['APP_DEBUG' => 'false'], false, $this->path);
        $this->assertSame("APP_DEBUG=false\nAPP_ENV=local", file_get_contents($this->path));

        file_put_contents($this->path, '');
        EnvService::setEnv(['APP_KEY' => 'base64:abc'], false, $this->path);
        $this->assertSame('APP_KEY=base64:abc', file_get_contents($this->path));
    }

    public function testAMissingFileIsNotMade(): void
    {
        @unlink($this->path);
        try {
            EnvService::setEnv(['APP_KEY' => 'base64:abc'], false, $this->path);
            $this->fail('no exception');
        } catch (\RuntimeException $e) {
            $this->assertFileDoesNotExist($this->path);
        }
    }
}
