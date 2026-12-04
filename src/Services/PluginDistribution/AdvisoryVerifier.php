<?php

namespace Exceedone\Exment\Services\PluginDistribution;

use Composer\Semver\Semver;

/**
 * The check of an advisory of the plugin market (ISS00420 PR 4): a version of a plugin taken
 * back (yanked), or with a hole in its safety (security). Signed apart from the releases, by
 * keys of their own role ("advisory-<year>-<n>"), so that a key of one role lost does not let
 * anyone sign the other: a release key cannot sign an advisory, nor an advisory key a release.
 *
 * {"format": "exment-advisory/1", "id": "EXA-2026-001", "uuid": "<the plugin>",
 *  "versions": "<1.2.3", "kind": "security", "fixed": "1.2.3", "note": "...",
 *  "published_at": "2026-12-05T00:00:00Z", "key_id": "advisory-2026-1", "signature": "<base64>"}
 *
 * The signature is made as for a release (ReleaseVerifier::canonical: the record without
 * "signature", its keys sorted, JSON with no spaces), with Ed25519.
 */
class AdvisoryVerifier
{
    public const FORMAT = 'exment-advisory/1';

    public const ROLE = 'advisory';

    public const KINDS = ['yanked', 'security'];

    /**
     * The public keys that sign the advisories (key_id => base64 of the 32 bytes). Empty until
     * the keys are made (the secret keys stay with the person who signs, as those of the
     * releases): until then no advisory is trusted.
     *
     * @var array<string, string>
     */
    public const TRUSTED_KEYS = [];

    /**
     * The keys of the tests (test-advisory-<n>): only while the tests run.
     *
     * @var array<string, string>
     */
    protected static array $testKeys = [];

    public static function trustForTests(string $keyId, string $publicKey): void
    {
        if (!app()->runningUnitTests() || !str_starts_with($keyId, 'test-' . static::ROLE . '-')) {
            return;
        }
        static::$testKeys[$keyId] = $publicKey;
    }

    public static function resetTestKeys(): void
    {
        static::$testKeys = [];
    }

    public static function publicKey(string $keyId): ?string
    {
        if (str_starts_with($keyId, 'test-')) {
            return app()->runningUnitTests() && str_starts_with($keyId, 'test-' . static::ROLE . '-') ? (static::$testKeys[$keyId] ?? null) : null;
        }
        if (!str_starts_with($keyId, static::ROLE . '-')) {
            return null;
        }
        return static::TRUSTED_KEYS[$keyId] ?? null;
    }

    /**
     * Check an advisory: its form and its signature by a trusted key of the advisories.
     *
     * @param array<string, mixed> $advisory
     * @throws ReleaseException
     */
    public static function verify(array $advisory): void
    {
        if (($advisory['format'] ?? null) !== static::FORMAT) {
            throw new ReleaseException('format');
        }
        foreach (['id', 'uuid', 'versions', 'kind', 'key_id', 'signature'] as $field) {
            if (!is_string($advisory[$field] ?? null) || $advisory[$field] === '') {
                throw new ReleaseException('field', $field);
            }
        }
        if (preg_match('/\AEXA-\d{4}-\d{1,6}\z/', $advisory['id']) !== 1) {
            throw new ReleaseException('field', 'id');
        }
        if ($advisory['uuid'] !== strtolower($advisory['uuid']) || !in_array($advisory['kind'], static::KINDS, true)) {
            throw new ReleaseException('field', 'kind');
        }
        foreach (['fixed', 'note', 'published_at'] as $field) {
            if (array_key_exists($field, $advisory) && $advisory[$field] !== null && !is_string($advisory[$field])) {
                throw new ReleaseException('field', $field);
            }
        }
        $key = static::publicKey($advisory['key_id']);
        if ($key === null) {
            throw new ReleaseException('key', $advisory['key_id']);
        }
        $publicKey = base64_decode($key, true);
        $signature = base64_decode($advisory['signature'], true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new ReleaseException('signature');
        }
        if (!sodium_crypto_sign_verify_detached($signature, ReleaseVerifier::canonical($advisory), $publicKey)) {
            throw new ReleaseException('signature');
        }
    }

    /**
     * Whether a version of the plugin is one the advisory is about.
     *
     * @param array<string, mixed> $advisory
     */
    public static function covers(array $advisory, string $uuid, string $version): bool
    {
        if (strval($advisory['uuid'] ?? '') !== strtolower($uuid)) {
            return false;
        }
        try {
            return Semver::satisfies($version, strval($advisory['versions'] ?? ''));
        } catch (\Throwable $e) {
            return false;
        }
    }
}
