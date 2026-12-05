<?php

namespace Exceedone\Exment\Services\Encryption;

use Carbon\Carbon;
use Exceedone\Exment\Services\EnvService;

/**
 * APP_KEY changed (ISS00152, stage 3c), so that nothing is lost on the way:
 *
 * - rotate(): with a backup of the last 7 days (AppKeyMigration::hasRecentBackup), a new APP_KEY;
 *   the one before goes first in APP_PREVIOUS_KEYS (Laravel reads with both). The .env before is
 *   kept in storage (0600). Then exment:app-key migrate moves the values.
 * - forgetPrevious(): APP_PREVIOUS_KEYS taken away, only when nothing needs them any more
 *   (AppKeyMigration::previousKeyNeeded() is 0) and no plugin is "not checked".
 * - rollback(): APP_KEY back to the first of APP_PREVIOUS_KEYS, the one of now first among them
 *   (what was written with it is still read). The .env before is kept too.
 *
 * The values are read from .env itself (the config of this process may be cached). A site whose
 * .env is not written by PHP (a SaaS: the host's) does it on the host.
 */
class AppKeyRotation
{
    /** The folder of the copies of .env (storage/app). */
    public const BACKUP_DIR = 'exment/app_key';

    /** @var string|null another .env (the tests) */
    public static $envPath;

    /** @var string|null another folder of the copies of .env (the tests) */
    public static $backupPath;

    public static function envPath(): string
    {
        return static::$envPath ?? base_path('.env');
    }

    /**
     * The values of .env (NAME => value, the quotes taken away).
     *
     * @return array<string, string>
     */
    public static function env(): array
    {
        $path = static::envPath();
        $out = [];
        foreach (is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            if (preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=\s*(.*)$/', $line, $m) === 1) {
                $out[$m[1]] = trim($m[2], " \t\"'");
            }
        }
        return $out;
    }

    /** @return array<int, string> */
    public static function previousKeys(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', strval(static::env()['APP_PREVIOUS_KEYS'] ?? '')))));
    }

    /** A copy of .env in storage (0600): its path. */
    protected static function keepEnv(string $why): string
    {
        $dir = static::$backupPath ?? storage_path('app/' . static::BACKUP_DIR);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $file = $dir . DIRECTORY_SEPARATOR . 'env.' . Carbon::now()->format('YmdHis') . '.' . $why;
        // 0600 from its making (never readable by others, even for a moment)
        $mask = umask(0077);
        try {
            $copied = @copy(static::envPath(), $file);
        } finally {
            umask($mask);
        }
        if (!$copied) {
            throw new \RuntimeException('.env could not be kept before it is changed: ' . $file);
        }
        @chmod($file, 0600);
        return $file;
    }

    protected static function writable(): void
    {
        if (!is_writable(static::envPath())) {
            throw new \RuntimeException('.env cannot be written by PHP here: change APP_KEY on the server (a SaaS: on the host).');
        }
    }

    /**
     * @return array{kept: string, removed: int}
     * @throws \RuntimeException no backup, .env not written
     */
    public static function rotate(): array
    {
        if (!AppKeyMigration::hasRecentBackup()) {
            throw new \RuntimeException('No backup made in the last ' . AppKeyMigration::BACKUP_DAYS . ' days: make one first. Nothing was changed.');
        }
        static::writable();
        $env = static::env();
        $old = strval($env['APP_KEY'] ?? '');
        if ($old === '') {
            throw new \RuntimeException('APP_KEY is not in .env.');
        }
        $kept = static::keepEnv('rotate');
        $new = 'base64:' . base64_encode(random_bytes(32));
        EnvService::setEnv([
            'APP_KEY' => $new,
            'APP_PREVIOUS_KEYS' => implode(',', array_values(array_unique(array_merge([$old], static::previousKeys())))),
        ], false, static::envPath());
        return ['kept' => $kept, 'removed' => 0];
    }

    /**
     * @return array{kept: string, removed: int}
     * @throws \RuntimeException something still needs a key before or failed, a plugin not checked, .env not written
     */
    public static function forgetPrevious(): array
    {
        if (count(static::previousKeys()) === 0) {
            throw new \RuntimeException('APP_PREVIOUS_KEYS is empty: nothing to forget.');
        }
        $status = AppKeyMigration::status();
        $failed = AppKeyMigration::failed($status);
        if ($failed > 0) {
            throw new \RuntimeException($failed . ' value(s) failed to move (read with a key before only, or a plugin failed; see the log): they would be lost. Nothing was changed.');
        }
        $needed = AppKeyMigration::previousKeyNeeded($status);
        if ($needed > 0) {
            throw new \RuntimeException($needed . ' value(s) still need a key APP_KEY had before: run exment:app-key migrate first. Nothing was changed.');
        }
        $unchecked = AppKeyMigration::uncheckedPlugins();
        if (count($unchecked) > 0) {
            throw new \RuntimeException('Plugins not checked (their own secrets are not known): ' . implode(', ', $unchecked)
                . '. They must tell them (AppKeyMigratable) or say they have none (config.json "app_key_secrets": "none"). Nothing was changed.');
        }
        static::writable();
        static::keepEnv('forget');
        EnvService::setEnv(['APP_PREVIOUS_KEYS' => ''], true, static::envPath());
        // the copies of .env keep the keys forgotten: taken away too
        return ['kept' => '', 'removed' => static::removeCopies()];
    }

    /** The copies of .env taken away (they keep keys forgotten): how many. */
    public static function removeCopies(): int
    {
        $dir = static::$backupPath ?? storage_path('app/' . static::BACKUP_DIR);
        $removed = 0;
        foreach (glob($dir . DIRECTORY_SEPARATOR . 'env.*') ?: [] as $file) {
            if (is_file($file) && @unlink($file)) {
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * @return array{kept: string, removed: int}
     * @throws \RuntimeException no key before, .env not written
     */
    public static function rollback(): array
    {
        $previous = static::previousKeys();
        if (count($previous) === 0) {
            throw new \RuntimeException('APP_PREVIOUS_KEYS is empty: there is no key to go back to (the copies of .env are in storage/app/' . static::BACKUP_DIR . ').');
        }
        static::writable();
        $now = strval(static::env()['APP_KEY'] ?? '');
        $kept = static::keepEnv('rollback');
        $back = array_shift($previous);
        EnvService::setEnv([
            'APP_KEY' => $back,
            'APP_PREVIOUS_KEYS' => implode(',', array_values(array_unique(array_filter(array_merge([$now], $previous))))),
        ], false, static::envPath());
        return ['kept' => $kept, 'removed' => 0];
    }
}
