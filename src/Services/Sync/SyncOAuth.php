<?php

namespace Exceedone\Exment\Services\Sync;

use Exceedone\Exment\Model\SyncConnection;

/**
 * A connector that connects with OAuth 2.0 (Misoca, freee, a service of a plugin): the data sync
 * runs the flow for it, on one way for every connector (SyncController::oauthStart, oauthCallback):
 * the screen of the connection sends the administrator to the service with a state kept in the
 * session, and the service comes back to {site}/sync/oauth/callback/{connector key}, where the
 * state is checked and the code exchanged. The connector only knows its service.
 */
interface SyncOAuth
{
    /**
     * The scopes a person may choose when connecting: scope => label (one or more is sent). An
     * empty array: the connector sends its own.
     *
     * @return array<string, string>
     */
    public function oauthScopes(SyncConnection $connection): array;

    /**
     * The address of the screen of the service where the person allows the app.
     *
     * @param array<int, string> $scopes the scopes chosen (of oauthScopes)
     */
    public function oauthAuthorizeUrl(SyncConnection $connection, string $redirectUri, string $state, array $scopes): string;

    /**
     * The code the service sent back, exchanged for the tokens, kept as secrets of the connection
     * ($connection->setSecret; the caller saves the connection). Null when it worked, else what to
     * tell the person (never a secret).
     *
     * The rule: the tokens (access, refresh, an id token...) are kept only with setSecret
     * (encrypted, SyncSecrets), never in $connection->settings. The settings hold what may be shown;
     * the data sync keeps there only SyncController::OAUTH_SETTINGS (when it connected, the scopes)
     * and drops any other "oauth_" key, and any key that names a token or a secret.
     */
    public function oauthExchange(SyncConnection $connection, string $code, string $redirectUri): ?string;
}
