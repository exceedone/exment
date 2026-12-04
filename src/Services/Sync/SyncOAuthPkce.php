<?php

namespace Exceedone\Exment\Services\Sync;

use Exceedone\Exment\Model\SyncConnection;

/**
 * A connector of OAuth 2.0 that takes PKCE (RFC 7636, as OAuth 2.1 expects): the data sync makes
 * the verifier, keeps it in the session with the state, adds code_challenge (S256) and
 * code_challenge_method to the address of oauthAuthorizeUrl(), and gives the verifier back when
 * the code is exchanged. A connector of a service without PKCE implements SyncOAuth only.
 */
interface SyncOAuthPkce extends SyncOAuth
{
    /**
     * As oauthExchange(), with the code_verifier to send with the code.
     */
    public function oauthExchangePkce(SyncConnection $connection, string $code, string $redirectUri, string $codeVerifier): ?string;
}
