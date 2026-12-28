<?php

namespace Exceedone\Exment\Services\Meili;

use Exceedone\Exment\Model\File;
use Exceedone\Exment\Services\FileServer\TextExtractor;
use Symfony\Component\Process\Process;

/**
 * Reads the text of a file of a record for the full-text search (ISS00051), in a child process
 * (exment:meili-extract-text) with a time and a memory limit: a file made to take long or to take
 * much memory (a zip bomb, a huge sheet) stops the child only.
 *
 * TextExtractor itself reads Office and OpenDocument files as zip and XML without an XML parser
 * (no external entity is ever read) and refuses a zip whose parts unpack too large.
 */
class FileTextReader
{
    public const TIMEOUT = 60;
    public const MEMORY = '256M';

    /** @var (callable(string, string): ?array{0: string, 1: string})|null for the tests */
    public static $runner = null;

    /** The beginning of the argument of the name of the file (see command()). */
    public const NAME_PREFIX = 'name:';

    /**
     * The text of a file: [text, status] (status: done, none, too_large, failed).
     *
     * @return array{0: string, 1: string}
     */
    public static function read(File $file): array
    {
        $name = strval($file->filename);
        if (TextExtractor::method($name) === null) {
            return ['', 'none'];
        }
        $disk = \Storage::disk(config('admin.upload.disk'));
        $path = strval($file->path);
        try {
            if (!$disk->exists($path)) {
                return ['', 'failed'];
            }
            if (intval($disk->size($path)) > FileText::MAX_FILE_BYTES) {
                return ['', 'too_large'];
            }
        } catch (\Throwable $e) {
            return ['', 'failed'];
        }
        $local = tempnam(sys_get_temp_dir(), 'exm_meili_');
        if ($local === false) {
            return ['', 'failed'];
        }
        try {
            $stream = $disk->readStream($path);
            if (!is_resource($stream)) {
                return ['', 'failed'];
            }
            // the size was checked above
            $written = file_put_contents($local, $stream);
            fclose($stream);
            if ($written === false) {
                return ['', 'failed'];
            }
            $result = static::extract($local, $name);
            // a kind of file that is read, but no text came out: broken, encrypted, too deep (a zip bomb)
            return $result === null ? ['', 'unreadable'] : [$result[0], 'done'];
        } catch (\Throwable $e) {
            \Log::warning('[Meili] could not read the text of a file: ' . $e->getMessage());
            return ['', 'failed'];
        } finally {
            @unlink($local);
        }
    }

    /**
     * The text of a local file in a child process; null: none (or the child failed or ran out of
     * time or memory).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function extract(string $local, string $name): ?array
    {
        if (is_callable(static::$runner)) {
            return (static::$runner)($local, $name);
        }
        $process = new Process(static::command($local, $name), base_path());
        $process->setTimeout(static::TIMEOUT);
        try {
            $process->run();
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException $e) {
            \Log::warning('[Meili] reading the text of a file took too long (' . static::TIMEOUT . ' s): stopped');
            return null;
        } catch (\Throwable $e) {
            return null;
        }
        if (!$process->isSuccessful()) {
            return null;
        }
        $lines = preg_split('/\r?\n/', trim($process->getOutput())) ?: [];
        $json = json_decode(strval(end($lines)), true);
        if (!is_array($json) || !($json['ok'] ?? false)) {
            return null;
        }
        return [strval($json['text'] ?? ''), strval($json['method'] ?? '')];
    }

    /**
     * The command of the child: PHP with the memory limit, the hidden command. The name of a file goes with a fixed
     * beginning (NAME_PREFIX, taken off by the child), so that it is always read as a name.
     *
     * @return array<int, string>
     */
    public static function command(string $local, string $name): array
    {
        return [static::php(), '-d', 'memory_limit=' . static::MEMORY, '-d', 'max_execution_time=' . static::TIMEOUT, base_path('artisan'), 'exment:meili-extract-text', '--', $local, static::NAME_PREFIX . $name];
    }

    /**
     * The PHP of the command line. Not PHP_BINARY alone: in the web server (a queue of "sync" runs
     * the job there) it is php-fpm, which cannot run artisan, and no file would be read.
     */
    public static function php(): string
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return PHP_BINARY;
        }
        try {
            $found = (new \Symfony\Component\Process\PhpExecutableFinder())->find(false);
            if (is_string($found) && $found !== '') {
                return $found;
            }
        } catch (\Throwable $e) {
        }
        return PHP_BINARY;
    }
}
