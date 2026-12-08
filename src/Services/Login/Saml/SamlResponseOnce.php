<?php

namespace Exceedone\Exment\Services\Login\Saml;

use Illuminate\Support\Facades\Cache;
use OneLogin\Saml2\Auth;

/**
 * A SAML response is accepted once. After onelogin/php-saml validated a response
 * (processResponse), the IDs of the response and of its assertion are kept until the assertion
 * expires; a response with an ID seen already is refused. onelogin does not keep them: keeping
 * them is the job of the service provider.
 *
 * The IDs are kept in the cache of the site: with several web servers, the cache must be shared
 * (database, redis, memcached), as for the sessions.
 */
class SamlResponseOnce
{
    public const CACHE_PREFIX = 'exment_saml_response_used:';

    /** Kept at least this long (seconds), and at most a day. */
    public const MIN_SECONDS = 300;
    public const MAX_SECONDS = 86400;

    /** The clock difference onelogin allows when it checks NotOnOrAfter (seconds). */
    public const CLOCK_DRIFT = 180;

    /**
     * Whether the response of this request is accepted: true the first time, false when one of
     * its IDs was accepted before, or when it has no ID.
     */
    public static function accept(Auth $auth): bool
    {
        $ids = array_values(array_filter([
            'response' => $auth->getLastMessageId(),
            'assertion' => $auth->getLastAssertionId(),
        ], fn ($id) => is_string($id) && $id !== ''));
        if (count($ids) === 0) {
            return false;
        }

        $seconds = static::seconds($auth->getLastAssertionNotOnOrAfter());
        $accepted = true;
        foreach ($ids as $id) {
            // add: only when not there yet (atomic on the cache stores that support locks)
            if (!Cache::add(static::CACHE_PREFIX . hash('sha256', $id), 1, $seconds)) {
                $accepted = false;
            }
        }
        return $accepted;
    }

    /**
     * How long the IDs are kept: until the assertion expires (with the clock difference), within
     * MIN_SECONDS and MAX_SECONDS.
     */
    public static function seconds(?int $notOnOrAfter): int
    {
        if (is_null($notOnOrAfter)) {
            return static::MAX_SECONDS;
        }
        $seconds = $notOnOrAfter - time() + static::CLOCK_DRIFT;
        return max(static::MIN_SECONDS, min(static::MAX_SECONDS, $seconds));
    }
}
