<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Guest\GuestPolicy;

/**
 * Whether a login may come in now, in one place for every door: the pages (Middleware\
 * Authenticate), the API with OAuth or an API key (AuthenticateApi), the API of the plugins
 * (AuthenticatePluginApi) and the ajax of the pages (AuthenticateWebApi).
 *
 * - a stopped account (ISS00151): not until it is brought back
 * - a guest (ISS02980): while the guests are used, before its end date, with a password of Exment
 * - the user of an AI agent (ISS03067): never (its jobs run inside the process)
 */
class AccountGate
{
    public static function mayEnter(LoginUser $login): bool
    {
        return static::refusal($login) === null;
    }

    /**
     * Why a login may not come in (the words for the login page), or null.
     */
    public static function refusal(LoginUser $login): ?string
    {
        if (\Exceedone\Exment\Services\AiAgent\AiAgentUsers::is($login)) {
            return strval(exmtrans('ai_agent.cannot_sign_in'));
        }
        if (AccountSuspensions::isSuspended($login)) {
            return strval(exmtrans('account_inactivity.suspended_message'));
        }
        if (!GuestPolicy::mayEnter($login)) {
            return strval(exmtrans('guest.cannot_enter'));
        }
        return null;
    }

    /**
     * Whether the API refuses the login user (the user of the request by default).
     *
     * @param mixed $user
     */
    public static function refusesApi($user = null): bool
    {
        $user = $user ?? \Exment::user();
        return $user instanceof LoginUser && !static::mayEnter($user);
    }
}
