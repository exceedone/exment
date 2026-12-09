<?php

namespace Exceedone\Exment\Services\AiAgent;

use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The users of the AI agents (ISS03067): an AI agent works as one user of Exment, so the workflow,
 * the permissions of the role groups and the history work as for a person. The user is marked
 * (login_users.user_type = ai_agent) and cannot sign in by any door (AccountGate): no page, no API,
 * no API key, no OAuth. The jobs of the AI agents run as the user inside the process
 * (LineActingUser::runAs), checking AccountSuspensions themselves: a user stopped by an
 * administrator stops its agent too.
 *
 * - its password is random and told to nobody; its mail address is of the reserved domain
 *   ".invalid" (nothing is ever delivered there)
 * - the night of the accounts not used (AccountInactivity) leaves it: it never signs in
 * - whether it counts as a user of the license is not decided yet (to be decided with sales):
 *   nothing here counts it or leaves it out
 */
class AiAgentUsers
{
    /** login_users.user_type of the users of the AI agents. */
    public const USER_TYPE = 'ai_agent';

    /** The domain of their mail addresses (reserved: never delivered, RFC 2606). */
    public const MAIL_DOMAIN = 'ai-agent.invalid';

    /**
     * Whether a mail address is of a user of an AI agent (nothing is sent to it).
     */
    public static function isAddress(string $address): bool
    {
        return str_ends_with(strtolower(trim($address)), '@' . static::MAIL_DOMAIN);
    }

    /**
     * Whether a target of a notification is a user of an AI agent (no mail, no bell: nobody reads them).
     *
     * @param mixed $target a NotifyTarget, a user (CustomValue) or a login
     */
    public static function isTarget($target): bool
    {
        if ($target instanceof \Exceedone\Exment\Model\NotifyTarget) {
            return is_string($target->email()) && static::isAddress($target->email());
        }
        if ($target instanceof CustomValue) {
            return is_string($email = $target->getValue('email')) && static::isAddress($email);
        }
        if ($target instanceof LoginUser) {
            return is_string($target->email) && static::isAddress($target->email);
        }
        return false;
    }

    /**
     * Make a user for an AI agent: the user (the table user) and its login, marked.
     *
     * @param string $name the name shown (as "AI agent (Support replies)")
     */
    public static function create(string $name): LoginUser
    {
        if (!GuestPolicy::columnExists()) {
            throw new \RuntimeException('login_users.user_type is missing: run the update of Exment first.');
        }
        $name = trim($name) === '' ? strval(exmtrans('ai_agent.default_user_name')) : trim($name);
        return DB::transaction(function () use ($name) {
            $code = 'ai_agent_' . Str::lower(Str::random(12));
            $user = CustomTable::getEloquent(SystemTableName::USER)->getValueModel();
            $user->setValue([
                'user_code' => $code,
                'user_name' => mb_substr($name, 0, 256),
                'email' => $code . '@' . static::MAIL_DOMAIN,
            ]);
            $user->saved_notify(false);
            $user->save();

            $login = new LoginUser([
                'base_user_id' => $user->id,
                'login_type' => LoginType::PURE,
                'password_reset_flg' => 0,
            ]);
            // told to nobody (no send_password: no mail)
            $login->password = Str::random(64);
            $login->user_type = static::USER_TYPE;
            $login->save();
            static::forget();
            return $login;
        });
    }

    /**
     * Whether the login (default: the one of the request) is of an AI agent: marked, or another
     * login of the same user (a login made later by SSO, LDAP or OAuth is of the AI agent too).
     *
     * @param LoginUser|null $login
     */
    public static function is($login = null): bool
    {
        $login = $login ?? \Exment::user();
        if (!($login instanceof LoginUser)) {
            return false;
        }
        if (strval($login->getAttribute('user_type') ?? '') === static::USER_TYPE) {
            return true;
        }
        return isset($login->base_user_id) && in_array(intval($login->base_user_id), static::userIds(), true);
    }

    /**
     * Whether a user (the row of the table user, or its id) is of an AI agent.
     *
     * @param CustomValue|int|string|null $user
     */
    public static function isUser($user): bool
    {
        $id = $user instanceof CustomValue ? $user->id : $user;
        return is_numeric($id) && in_array(intval($id), static::userIds(), true);
    }

    /**
     * The users (base user ids) of the AI agents.
     *
     * @return array<int, int>
     */
    public static function userIds(): array
    {
        if (!GuestPolicy::columnExists()) {
            return [];
        }
        return System::requestSession('ai_agent_user_ids', function () {
            return LoginUser::query()->where('user_type', static::USER_TYPE)->pluck('base_user_id')
                ->filter()->map(function ($id) {
                    return intval($id);
                })->unique()->values()->all();
        });
    }

    /**
     * The login of the AI agent of a user (null: the user is not of an AI agent).
     */
    public static function loginOf(int $userId): ?LoginUser
    {
        if (!GuestPolicy::columnExists()) {
            return null;
        }
        /** @var LoginUser|null $login */
        $login = LoginUser::query()->where('base_user_id', $userId)->where('user_type', static::USER_TYPE)->orderBy('id')->first();
        return $login;
    }

    /**
     * Forget what was read in this request (a user made or removed).
     */
    public static function forget(): void
    {
        System::clearRequestSession('ai_agent_user_ids');
    }
}
