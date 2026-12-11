<?php

namespace Exceedone\Exment\Services\Encryption;

use Carbon\Carbon;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\BackupRestore\Backup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How old the secrets of the site are (ISS00152, stage 4): APP_KEY, the passwords of the database,
 * the mail and Redis, and the API keys. A secret is changed once a year, and when the person who
 * knows it leaves (the policy of the secrets); the security check says which were not.
 *
 * No secret is kept or shown: only a fingerprint of each (APP_KEY: the first characters of its
 * sha256, as a backup keeps it; the others: an HMAC with APP_KEY, so that a copy of the database
 * alone does not give a way to guess a weak password) and the day it was first seen with that
 * value. A changed fingerprint is a changed secret: its day starts again. A change of APP_KEY
 * changes every HMAC: then only APP_KEY starts again, the others keep their day.
 */
class SecretAges
{
    /** The days after which a secret should be changed. */
    public const DAYS = 365;

    /**
     * The secrets followed: name => where Laravel reads it (config).
     *
     * @return array<string, string>
     */
    public static function secrets(): array
    {
        $connection = strval(config('database.default'));
        return [
            'app_key' => 'app.key',
            'db_password' => "database.connections.$connection.password",
            'mail_password' => 'mail.mailers.smtp.password',
            'redis_password' => 'database.redis.default.password',
            // the key of the AI agents on the server (ISS03067)
            'ai_api_key' => 'exment.ai_agent.anthropic.api_key',
        ];
    }

    /**
     * The secrets as they are now, written down (their fingerprints and days).
     *
     * @return array<string, array{fp: string, since: string}>
     */
    public static function record(?Carbon $now = null): array
    {
        $today = ($now ?? Carbon::now())->toDateString();
        $old = static::saved();
        $appKey = strval(config('app.key'));
        $appKeyChanged = ($old['app_key']['fp'] ?? null) !== Backup::appKeyFingerprint($appKey);
        $new = [];
        foreach (static::secrets() as $name => $path) {
            $value = config($path);
            if (!is_string($value) || $value === '') {
                continue;
            }
            $fp = $name === 'app_key' ? strval(Backup::appKeyFingerprint($value)) : static::fingerprint($name, $value, $appKey);
            $since = $old[$name]['since'] ?? $today;
            if (isset($old[$name]) && $old[$name]['fp'] !== $fp && ($name === 'app_key' || !$appKeyChanged)) {
                // changed (an HMAC changed with APP_KEY alone does not tell the secret changed)
                $since = $today;
            }
            $new[$name] = ['fp' => $fp, 'since' => $since];
        }
        if ($new !== $old) {
            System::secret_ages($new);
            System::clearCache();
        }
        return $new;
    }

    /**
     * The secrets not changed for DAYS days: name => days.
     *
     * @return array<string, int>
     */
    public static function old(?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();
        $old = [];
        foreach (static::record($now) as $name => $row) {
            $days = intval(Carbon::parse($row['since'])->startOfDay()->diffInDays($now->copy()->startOfDay()));
            if ($days >= static::DAYS) {
                $old[$name] = $days;
            }
        }
        return $old;
    }

    /** The API keys of the old kind (api_key of the API settings): kept in the database as they are. */
    public static function legacyApiKeys(): int
    {
        try {
            return Schema::hasTable('oauth_api_keys') ? intval(DB::table('oauth_api_keys')->count()) : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** The API keys of the users that may be used and were made more than DAYS days ago. */
    public static function oldUserApiKeys(?Carbon $now = null): int
    {
        $now = $now ?? Carbon::now();
        try {
            if (!Schema::hasTable('user_api_keys')) {
                return 0;
            }
            return intval(DB::table('user_api_keys')->whereNull('revoked_at')->where('expires_at', '>', $now)
                ->where('created_at', '<', $now->copy()->subDays(static::DAYS))->count());
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * @return array<string, array{fp: string, since: string}>
     */
    protected static function saved(): array
    {
        $value = System::secret_ages();
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        $saved = [];
        foreach ((array) json_decode(strval(json_encode($value ?? [])), true) as $name => $row) {
            if (is_array($row) && isset($row['fp'], $row['since'])) {
                $saved[strval($name)] = ['fp' => strval($row['fp']), 'since' => strval($row['since'])];
            }
        }
        return $saved;
    }

    protected static function fingerprint(string $name, string $value, string $appKey): string
    {
        return substr(hash_hmac('sha256', $name . '|' . $value, $appKey), 0, 16);
    }
}
