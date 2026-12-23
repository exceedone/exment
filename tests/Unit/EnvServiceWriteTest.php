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
            "APP_NAME=Exment\nAPP_KEY=base64:abc\n# a comment\nDB_HOST=localhost\nNEW_VALUE=\"a b\"",
            file_get_contents($this->path)
        );
    }

    public function testValuesAreRemoved(): void
    {
        file_put_contents($this->path, "APP_KEY=base64:abc\r\nAPP_PREVIOUS_KEYS=x\r\nAPP_PREVIOUS_KEYS=y\r\nDB_HOST=db\r\n");
        EnvService::setEnv(['APP_PREVIOUS_KEYS' => ''], true, $this->path);
        $this->assertSame("APP_KEY=base64:abc\nDB_HOST=db", file_get_contents($this->path));
    }

    public function testAShorterFileLeavesNothingOfTheOldOne(): void
    {
        file_put_contents($this->path, "APP_KEY=base64:abc\nLONG_VALUE=" . str_repeat('x', 200) . "\n");
        EnvService::setEnv(['LONG_VALUE' => ''], true, $this->path);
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

    /**
     * A write that fails (a full disk) puts the old text back, and says so (an exception, as before).
     */
    public function testAFailedWritePutsTheOldTextBack(): void
    {
        $old = "APP_KEY=base64:abc\n# a comment\r\nDB_HOST=db\n";
        file_put_contents($this->path, $old);
        FailingEnvService::$fails = 1;
        try {
            FailingEnvService::setEnv(['DB_HOST' => 'a much longer host name than before'], false, $this->path);
            $this->fail('no exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot write the .env file', $e->getMessage());
        }
        $this->assertSame($old, file_get_contents($this->path), 'the old text, byte for byte');
    }

    /** A write that fails, and the old text cannot be put back either: its own message (check .env, a backup). */
    public function testAFailedWriteThatCannotPutTheOldTextBackSaysSo(): void
    {
        file_put_contents($this->path, "APP_KEY=base64:abc\nDB_HOST=db\n");
        FailingEnvService::$fails = 2;
        try {
            FailingEnvService::setEnv(['DB_HOST' => 'another host'], false, $this->path);
            $this->fail('no exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('the old text could not be put back: check .env, or restore it from a backup', $e->getMessage());
        } finally {
            FailingEnvService::$fails = 0;
        }
    }

    /**
     * Windows: the lock is taken on a file of its own under storage/framework (a lock there is mandatory: a reader of a
     * locked .env gets nothing), never on .env; the same file for the same .env. Tried here on any system.
     */
    public function testTheLockOnAFileOfItsOwn(): void
    {
        file_put_contents($this->path, "APP_KEY=base64:abc\n");
        $lockFile = EnvService::lockFilePath($this->path);
        @unlink($lockFile);
        EnvService::$lockOnItsOwnFile = true;
        try {
            EnvService::setEnv(['DB_HOST' => 'db'], false, $this->path);
            $this->assertFileExists($lockFile, 'the lock file is made');
            $this->assertNotSame(realpath($this->path), realpath($lockFile));
            $this->assertSame(storage_path('framework'), dirname($lockFile));
            $this->assertSame($lockFile, EnvService::lockFilePath($this->path), 'the same file for the same .env');
            $this->assertSame("APP_KEY=base64:abc\nDB_HOST=db", file_get_contents($this->path));
            // a lock held on that file (another writer) waits; on .env itself nothing is locked
            $other = fopen($lockFile, 'c');
            $this->assertNotFalse($other);
            $this->assertTrue(flock($other, LOCK_EX | LOCK_NB), 'free once the write is done');
            flock($other, LOCK_UN);
            fclose($other);
        } finally {
            EnvService::$lockOnItsOwnFile = null;
            @unlink($lockFile);
        }
    }

    /**
     * Another process reads .env all the time (as Dotenv does, without a lock) while this one writes it, longer
     * and shorter in turn: it never reads an empty file nor one without APP_KEY (the 500 of a visitor). With the
     * file emptied first and written after (before 8.0.0), the reader saw it empty.
     */
    public function testAReaderNeverSeesAnEmptyFile(): void
    {
        // a large file: the writing takes long enough for the reader to meet it
        $filler = '';
        for ($i = 0; $i < 4000; $i++) {
            $filler .= '# line ' . $i . ' of a long .env ' . str_repeat('-', 40) . "\n";
        }
        file_put_contents($this->path, "APP_KEY=base64:abc\n" . $filler . "VALUE=x\n");
        $stop = $this->path . '.stop';
        @unlink($stop);
        $code = '$p = $argv[1]; $s = $argv[2]; $reads = 0; $bad = 0; $t = microtime(true);'
            . 'while (!file_exists($s) && microtime(true) - $t < 60) { $c = @file_get_contents($p); $reads++;'
            . ' if ($c === false || $c === "" || strpos($c, "APP_KEY=base64:abc") === false) { $bad++; } }'
            . 'echo $reads . " " . $bad;';
        $reader = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $code, $this->path, $stop]);
        $reader->start();
        try {
            // the reader is reading
            usleep(200000);
            for ($i = 0; $i < 300; $i++) {
                EnvService::setEnv(['VALUE' => $i % 2 === 0 ? str_repeat('y', 3000) : 'x'], false, $this->path);
            }
        } finally {
            touch($stop);
            $reader->wait();
            @unlink($stop);
        }
        [$reads, $bad] = array_map('intval', explode(' ', trim($reader->getOutput())) + [0, 0]);
        $this->assertGreaterThan(100, $reads, 'the reader read while the file was written: ' . $reader->getOutput() . $reader->getErrorOutput());
        $this->assertSame(0, $bad, "the reader saw the file empty or without APP_KEY $bad times in $reads reads");
        $this->assertStringEndsWith("VALUE=x", strval(file_get_contents($this->path)));
    }
}

/** A write of .env that fails the first times (a full disk). */
class FailingEnvService extends EnvService
{
    /** @var int */
    public static $fails = 0;

    protected static function writeFromTop($fp, string $text): bool
    {
        if (static::$fails > 0) {
            static::$fails--;
            // half of it written, then the disk is full
            rewind($fp);
            fwrite($fp, substr($text, 0, intdiv(strlen($text), 2)));
            return false;
        }
        return parent::writeFromTop($fp, $text);
    }
}
