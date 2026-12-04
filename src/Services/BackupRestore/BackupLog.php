<?php

namespace Exceedone\Exment\Services\BackupRestore;

/**
 * The log of one backup: one file per run in storage/logs (backup-YYYYMMDDHHMMSS.log), so that a
 * site can send it when a backup fails. It has the versions, the times, the shape of each mysqldump
 * command (the password hidden), its exit code and its error output, whether the dump was written to
 * the end, the tables and the files written with their counts and sizes, the zip and the result.
 *
 * Never a password, .env or a value of the data: names, counts, sizes and messages only.
 */
class BackupLog
{
    /** The name of a log file (only these are listed and downloaded). */
    public const NAME_REGEX = '/\Abackup-[0-9]{14}(-[0-9]{1,3})?\.log\z/';

    /** How many log files are kept (the oldest are removed). */
    public const KEEP = 30;

    /** @var BackupLog|null the log of the backup running in this process */
    protected static $current = null;

    /** @var string */
    protected $path;

    /** @var float */
    protected $started;

    /** @var bool */
    protected $finished = false;

    protected function __construct(string $path)
    {
        $this->path = $path;
        $this->started = microtime(true);
    }

    /**
     * Start the log of a backup.
     *
     * @param string $trigger screen, command or schedule
     */
    public static function start(string $trigger): self
    {
        $dir = static::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $base = 'backup-' . date('YmdHis');
        $name = $base . '.log';
        for ($i = 1; file_exists($dir . DIRECTORY_SEPARATOR . $name) && $i < 1000; $i++) {
            $name = $base . '-' . $i . '.log';
        }
        $log = new self($dir . DIRECTORY_SEPARATOR . $name);
        static::$current = $log;

        $exment = null;
        try {
            $exment = \Exment::version(false);
        } catch (\Throwable $e) {
            $exment = null;
        }
        $db = null;
        try {
            $db = \DB::connection()->getDriverName() . ' ' . strval(\DB::selectOne('select version() as v')->v ?? '');
        } catch (\Throwable $e) {
            $db = \DB::connection()->getDriverName();
        }
        $log->info('start', [
            'trigger' => $trigger,
            'exment' => $exment,
            'php' => PHP_VERSION,
            'database' => $db,
        ]);
        static::prune();

        return $log;
    }

    /** The log of the backup running now, if any (the database writes in it). */
    public static function current(): ?self
    {
        return static::$current;
    }

    public function name(): string
    {
        return basename($this->path);
    }

    /** The place of the log, as it is told to the person (relative to the folder of the site). */
    public function relativePath(): string
    {
        return 'storage/logs/' . $this->name();
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /**
     * The end of the run: its result and how long it took.
     */
    public function finish(bool $succeeded, ?string $reason = null): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $context = ['result' => $succeeded ? 'succeeded' : 'failed', 'seconds' => round(microtime(true) - $this->started, 1)];
        if (!$succeeded && $reason !== null) {
            $context['reason'] = $reason;
        }
        $this->write($succeeded ? 'INFO' : 'ERROR', 'finish', $context);
        if (static::$current === $this) {
            static::$current = null;
        }
    }

    /**
     * The log files, newest first.
     *
     * @return array<int, array{name: string, size: int, time: int, failed: bool}>
     */
    public static function list(): array
    {
        $rows = [];
        foreach (glob(static::dir() . DIRECTORY_SEPARATOR . 'backup-*.log') ?: [] as $path) {
            $name = basename($path);
            if (!preg_match(static::NAME_REGEX, $name)) {
                continue;
            }
            $rows[] = [
                'name' => $name,
                'size' => intval(@filesize($path)),
                'time' => intval(@filemtime($path)),
                'failed' => strpos(strval(@file_get_contents($path, false, null, max(0, intval(@filesize($path)) - 2048))), '"result":"failed"') !== false,
            ];
        }
        // newest first: by the time in the name, then by the number after it (backup-…-1.log is after
        // backup-….log of the same second)
        usort($rows, function ($a, $b) {
            return strcmp(static::sortKey($b['name']), static::sortKey($a['name']));
        });

        return $rows;
    }

    /**
     * The full path of a log file named by the person, or null: only a name of the form of the
     * logs, and only in the folder of the logs (never a path given from outside).
     */
    public static function path(string $name): ?string
    {
        if (!preg_match(static::NAME_REGEX, $name)) {
            return null;
        }
        $path = static::dir() . DIRECTORY_SEPARATOR . $name;

        return is_file($path) ? $path : null;
    }

    /**
     * A text with the secrets taken out: the password of the database (as it is, and as
     * --password=... or -p... in a command).
     */
    public static function mask(string $text): string
    {
        // the passwords themselves first: the one of the connection mysqldump uses (mysql) and the
        // default one, as they are, as they are quoted in a command, and as they are in JSON
        foreach (static::passwords() as $password) {
            $json = substr(strval(json_encode($password, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 1, -1);
            $text = str_replace([escapeshellarg($password), $password, $json], '***', $text);
        }
        // then whatever follows --password= in a command (a quoted one may hold '\'' inside)
        $text = preg_replace('/(--password=)(\'(?:[^\']|\'\\\\\'\')*\'|"[^"]*"|\S+)/', '$1***', $text) ?? $text;

        return $text;
    }

    /**
     * The passwords of the databases (the connection of mysqldump and the default one), longest first.
     *
     * @return array<int, string>
     */
    protected static function passwords(): array
    {
        $passwords = [];
        foreach (['mysql', strval(config('database.default'))] as $connection) {
            $password = strval(config('database.connections.' . $connection . '.password', ''));
            if ($password !== '') {
                $passwords[$password] = strlen($password);
            }
        }
        arsort($passwords);

        return array_map('strval', array_keys($passwords));
    }

    /** The time in the name of a log and its number, as one key to sort by. */
    protected static function sortKey(string $name): string
    {
        return preg_match('/\Abackup-([0-9]{14})(?:-([0-9]{1,3}))?\.log\z/', $name, $m) ? $m[1] . sprintf('%04d', intval($m[2] ?? 0)) : '';
    }

    protected static function dir(): string
    {
        return storage_path('logs');
    }

    /** Only the newest KEEP logs are kept. */
    protected static function prune(): void
    {
        $files = glob(static::dir() . DIRECTORY_SEPARATOR . 'backup-*.log') ?: [];
        $files = array_values(array_filter($files, function ($path) {
            return preg_match(static::NAME_REGEX, basename($path)) === 1;
        }));
        usort($files, function ($a, $b) {
            return strcmp(static::sortKey(basename($b)), static::sortKey(basename($a)));
        });
        foreach (array_slice($files, static::KEEP) as $old) {
            @unlink($old);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function write(string $level, string $message, array $context): void
    {
        // masked before json_encode (which would turn a " or a \ of a password into \" or \\), and
        // the whole line again after
        array_walk_recursive($context, function (&$value) {
            if (is_string($value)) {
                $value = static::mask($value);
            }
        });
        $line = date('Y-m-d H:i:s') . ' [' . $level . '] ' . static::mask($message);
        if (!empty($context)) {
            $line .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        @file_put_contents($this->path, static::mask($line) . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}
