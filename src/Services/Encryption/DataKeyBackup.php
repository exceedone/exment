<?php

namespace Exceedone\Exment\Services\Encryption;

/**
 * A copy of the keys of the encrypted columns, locked with a passphrase (ISS03002), to keep apart
 * from the server and its backups. A value whose key is lost cannot be read again; a backup of
 * Exment does not hold the keys.
 *
 * The copy is a small JSON file: the keys (id => raw key) encrypted with AES-256-GCM, with a key
 * made from the passphrase by PBKDF2-SHA256 (600,000 rounds, a random salt). Neither the
 * passphrase nor the copy is kept in Exment: the command writes the file where it is told, and
 * reads it back to print the setting of .env.
 */
class DataKeyBackup
{
    public const FORMAT = 'exment-data-keys';
    public const VERSION = 1;
    public const ITERATIONS = 600000;
    protected const CIPHER = 'aes-256-gcm';

    /** The shortest passphrase taken. */
    public const MIN_PASSPHRASE = 12;

    /**
     * The copy of keys, locked with the passphrase.
     *
     * @param array<string, string> $keys id => raw key (32 bytes)
     */
    public static function lock(array $keys, string $passphrase, ?int $iterations = null): string
    {
        static::assertPassphrase($passphrase);
        if (count($keys) === 0) {
            throw new \RuntimeException('There is no key to copy.');
        }
        $plain = [];
        foreach ($keys as $id => $raw) {
            if (!DataKeys::validId(strval($id)) || strlen($raw) !== 32) {
                throw new \RuntimeException('A key is not a key of the encrypted columns: ' . $id);
            }
            $plain[strval($id)] = base64_encode($raw);
        }
        $iterations = $iterations ?? static::ITERATIONS;
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);
        $tag = '';
        $data = openssl_encrypt(strval(json_encode(['keys' => $plain])), static::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, static::FORMAT);
        if ($data === false) {
            throw new \RuntimeException('The keys could not be encrypted.');
        }
        return strval(json_encode([
            'format' => static::FORMAT,
            'version' => static::VERSION,
            'created_at' => date('c'),
            'ids' => array_keys($plain),
            'kdf' => ['name' => 'pbkdf2-sha256', 'iterations' => $iterations, 'salt' => base64_encode($salt)],
            'cipher' => ['name' => static::CIPHER, 'iv' => base64_encode($iv), 'tag' => base64_encode($tag)],
            'data' => base64_encode($data),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . "\n";
    }

    /**
     * The keys of a copy (id => raw key, in their order).
     *
     * @return array<string, string>
     */
    public static function unlock(string $copy, string $passphrase): array
    {
        $json = json_decode($copy, true);
        if (!is_array($json) || ($json['format'] ?? null) !== static::FORMAT || intval($json['version'] ?? 0) !== static::VERSION) {
            throw new \RuntimeException('This is not a copy of the keys of Exment.');
        }
        $iterations = intval($json['kdf']['iterations'] ?? 0);
        $salt = base64_decode(strval($json['kdf']['salt'] ?? ''), true);
        $iv = base64_decode(strval($json['cipher']['iv'] ?? ''), true);
        $tag = base64_decode(strval($json['cipher']['tag'] ?? ''), true);
        $data = base64_decode(strval($json['data'] ?? ''), true);
        if ($iterations < 100000 || $salt === false || $iv === false || $tag === false || $data === false) {
            throw new \RuntimeException('The copy is broken.');
        }
        $key = hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);
        $plain = openssl_decrypt($data, static::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, static::FORMAT);
        if ($plain === false) {
            throw new \RuntimeException('The passphrase is wrong, or the copy was changed.');
        }
        $keys = [];
        foreach ((array)(json_decode($plain, true)['keys'] ?? []) as $id => $value) {
            $raw = base64_decode(strval($value), true);
            if (DataKeys::validId(strval($id)) && $raw !== false && strlen($raw) === 32) {
                $keys[strval($id)] = $raw;
            }
        }
        if (count($keys) === 0) {
            throw new \RuntimeException('The copy has no key.');
        }
        return $keys;
    }

    /**
     * The setting of .env for keys (DATA_ENCRYPTION_KEYS, the current one first).
     *
     * @param array<string, string> $keys
     */
    public static function setting(array $keys): string
    {
        $pairs = [];
        foreach ($keys as $id => $raw) {
            $pairs[] = $id . ':' . base64_encode($raw);
        }
        return 'DATA_ENCRYPTION_KEYS="' . implode(',', $pairs) . '"';
    }

    public static function assertPassphrase(string $passphrase): void
    {
        if (mb_strlen($passphrase) < static::MIN_PASSPHRASE) {
            throw new \RuntimeException('The passphrase needs at least ' . static::MIN_PASSPHRASE . ' characters.');
        }
    }
}
