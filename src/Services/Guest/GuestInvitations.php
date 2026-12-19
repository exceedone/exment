<?php

namespace Exceedone\Exment\Services\Guest;

use Carbon\Carbon;
use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\GuestInvitation;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Services\Storage\ValueKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The invitations of guests (ISS02980, part 2). A system administrator invites a person from
 * outside by mail. The link carries a token of 40 hex characters, kept as its sha256 only, usable
 * once within DAYS days. The person chooses a name and a password and accepts the terms; then a
 * user, its login (user_type guest) and its guest profile are made. A mail that is a user already
 * is not invited (a user is not turned into a guest here).
 */
class GuestInvitations
{
    /** the days a link works */
    public const DAYS = 7;

    /** the days a guest may sign in when nobody chose an end date (decided: 90) */
    public const GUEST_DAYS = 90;

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Why a mail cannot be invited (for the person), or null.
     */
    public static function refusal(string $email): ?string
    {
        $email = trim($email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return strval(exmtrans('guest.invite.bad_email'));
        }
        if (static::isUserMail($email)) {
            return strval(exmtrans('guest.invite.already_user'));
        }
        // the domains of the rules (ISS02980, part 4)
        return GuestRules::domainRefusal($email);
    }

    /**
     * Whether a user (or a guest) has the mail address, without regard to the case
     * ("Name@Example.com" is the mailbox of "name@example.com"). The values of JSON are compared
     * with their case on MySQL and PostgreSQL: read here.
     */
    public static function isUserMail(string $email): bool
    {
        $users = CustomTable::getEloquent(SystemTableName::USER);
        if (!isset($users)) {
            return false;
        }
        $email = mb_strtolower(trim($email));
        $found = false;
        $users->getValueModel()->query()->withoutGlobalScopes()->select(array_merge(['id', 'value'], \Exceedone\Exment\Services\Storage\ShadowlessQuery::valueSelectColumns($users)))->chunkById(500, function ($rows) use ($email, &$found) {
            foreach ($rows as $row) {
                $value = is_array($row->value) ? $row->value : (array) json_decode(strval($row->value), true);
                if (mb_strtolower(trim(strval($value['email'] ?? ''))) === $email) {
                    $found = true;
                    return false;
                }
            }
            return true;
        });
        return $found;
    }

    /**
     * Invite a person: the invitation and the plain token of its link (shown nowhere else; sent by
     * mail when $send).
     *
     * @return array{0: GuestInvitation, 1: string}
     */
    public static function invite(string $email, ?string $company, ?string $purpose, ?string $guestUntil, ?int $invitedBy, bool $send = true): array
    {
        $refusal = static::refusal($email);
        if (isset($refusal)) {
            throw new \InvalidArgumentException($refusal);
        }
        // the address in lower case (the same mailbox, one invitation and one user)
        $email = mb_strtolower(trim($email));
        // how many guests at most (an invitation waiting for the same mail is replaced: not counted twice)
        $replacing = GuestInvitation::query()->where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')
            ->where('expires_at', '>', Carbon::now())->exists();
        $limit = $replacing ? null : GuestRules::limitRefusal();
        if (isset($limit)) {
            throw new \InvalidArgumentException($limit);
        }
        // an invitation still waiting for the same mail is replaced (its link stops working)
        GuestInvitation::query()->where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now()]);
        $token = bin2hex(random_bytes(20));
        $invitation = GuestInvitation::query()->create([
            'email' => $email,
            'token_hash' => static::hash($token),
            'expires_at' => Carbon::now()->addDays(static::DAYS),
            'guest_until' => isset($guestUntil) && $guestUntil !== '' ? Carbon::parse($guestUntil)->toDateString() : null,
            'company' => isset($company) && $company !== '' ? mb_substr($company, 0, 256) : null,
            'purpose' => isset($purpose) && $purpose !== '' ? $purpose : null,
            'invited_by' => $invitedBy,
        ]);
        if ($send) {
            static::send($invitation, $token);
        }
        return [$invitation, $token];
    }

    /**
     * A link to choose a password of Exment, for a person switched to a guest who signed in only by
     * SSO or LDAP: like an invitation (used once, within DAYS days), sent by mail.
     *
     * @return array{0: GuestInvitation, 1: string}
     */
    public static function invitePassword(int $userId, string $email, ?int $byUserId, bool $send = true): array
    {
        $email = mb_strtolower(trim($email));
        GuestInvitation::query()->where('for_user_id', $userId)->whereNull('accepted_at')->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now()]);
        $token = bin2hex(random_bytes(20));
        $invitation = GuestInvitation::query()->create([
            'email' => $email,
            'token_hash' => static::hash($token),
            'expires_at' => Carbon::now()->addDays(static::DAYS),
            'invited_by' => $byUserId,
            'for_user_id' => $userId,
        ]);
        if ($send) {
            static::ensurePasswordMailTemplate();
            MailSender::make(MailKeyName::GUEST_PASSWORD, $email)
                ->prms([
                    'invite_url' => static::url($token),
                    'invite_days' => strval(static::DAYS),
                ])
                ->disableHistoryBody()
                ->send();
        }
        return [$invitation, $token];
    }

    public static function ensurePasswordMailTemplate(): void
    {
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        if ($model::withoutGlobalScopes()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::GUEST_PASSWORD)->exists()) {
            return;
        }
        CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->setValue([
            'mail_key_name' => MailKeyName::GUEST_PASSWORD,
            'mail_view_name' => exmtrans('guest.password.mail_view_name'),
            'mail_template_type' => 'body',
            'mail_subject' => exmtrans('guest.password.mail_subject'),
            'mail_body' => exmtrans('guest.password.mail_body'),
        ])->save();
    }

    /**
     * Choose the password with a link of invitePassword: a login with a password of Exment, a guest
     * like the other logins of the person (the same end date). The link is used.
     */
    public static function acceptPassword(GuestInvitation $invitation, #[\SensitiveParameter] string $password): LoginUser
    {
        return DB::transaction(function () use ($invitation, $password) {
            /** @var GuestInvitation $fresh */
            $fresh = GuestInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            if (!$fresh->usable() || !isset($fresh->for_user_id)) {
                throw new \InvalidArgumentException(strval(exmtrans('guest.invite.not_usable')));
            }
            $userId = intval($fresh->for_user_id);
            /** @var GuestProfile|null $profile */
            $profile = GuestProfile::query()->where('base_user_id', $userId)->orderBy('id')->first();
            if (!isset($profile) || $profile->isExpired()) {
                // no longer a guest, or ended
                throw new \InvalidArgumentException(strval(exmtrans('guest.invite.not_usable')));
            }
            /** @var LoginUser|null $login */
            $login = LoginUser::query()->where('base_user_id', $userId)->whereNull('login_provider')->first();
            if (!isset($login)) {
                $login = new LoginUser([
                    'base_user_id' => $userId,
                    'login_type' => LoginType::PURE,
                ]);
            }
            $login->password = $password;
            $login->password_reset_flg = 0;
            $login->user_type = GuestPolicy::GUEST;
            $login->save();
            GuestProfile::query()->updateOrCreate(['login_user_id' => $login->id], [
                'base_user_id' => $userId,
                'expires_at' => $profile->expires_at,
                'invited_by' => $profile->invited_by,
                'company' => $profile->company,
                'purpose' => $profile->purpose,
                'terms_accepted_at' => Carbon::now(),
            ]);
            $fresh->accepted_at = Carbon::now();
            $fresh->login_user_id = $login->id;
            $fresh->save();
            System::clearCache();
            return $login;
        });
    }

    /** The links to choose a password of a person not used yet stop (the guest ended, or is a user again). */
    public static function revokeLinksOf(int $userId): int
    {
        return GuestInvitation::query()->where('for_user_id', $userId)->whereNull('accepted_at')->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now()]);
    }

    /** The address of the link of an invitation. */
    public static function url(string $token): string
    {
        return admin_urls('auth', 'guest', $token);
    }

    /** The mail of the invitation (its template made the first time). */
    public static function send(GuestInvitation $invitation, string $token): void
    {
        static::ensureMailTemplate();
        $inviter = isset($invitation->invited_by) ? getModelName(SystemTableName::USER)::find($invitation->invited_by) : null;
        MailSender::make(MailKeyName::GUEST_INVITE, $invitation->email)
            ->prms([
                'invite_url' => static::url($token),
                'invite_days' => strval(static::DAYS),
                'inviter_name' => isset($inviter) ? strval($inviter->getValue('user_name')) : '',
                'guest_company' => strval($invitation->company ?? ''),
            ])
            // the link is a key: not kept in the history of the mails
            ->disableHistoryBody()
            ->send();
    }

    public static function ensureMailTemplate(): void
    {
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        if ($model::withoutGlobalScopes()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::GUEST_INVITE)->exists()) {
            return;
        }
        CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->setValue([
            'mail_key_name' => MailKeyName::GUEST_INVITE,
            'mail_view_name' => exmtrans('guest.invite.mail_view_name'),
            'mail_template_type' => 'body',
            'mail_subject' => exmtrans('guest.invite.mail_subject'),
            'mail_body' => exmtrans('guest.invite.mail_body'),
        ])->save();
    }

    /** The invitation of a token that can still be used, or null. */
    public static function find(string $token): ?GuestInvitation
    {
        if (preg_match('/^[0-9a-f]{40}$/', $token) !== 1) {
            return null;
        }
        /** @var GuestInvitation|null $invitation */
        $invitation = GuestInvitation::query()->where('token_hash', static::hash($token))->first();
        return isset($invitation) && $invitation->usable() ? $invitation : null;
    }

    /**
     * Accept an invitation: the user, its login as a guest, its profile. The invitation is used.
     */
    public static function accept(GuestInvitation $invitation, string $name, #[\SensitiveParameter] string $password): LoginUser
    {
        return DB::transaction(function () use ($invitation, $name, $password) {
            /** @var GuestInvitation $fresh */
            $fresh = GuestInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            if (!$fresh->usable()) {
                throw new \InvalidArgumentException(strval(exmtrans('guest.invite.not_usable')));
            }
            $refusal = static::refusal($fresh->email);
            if (isset($refusal)) {
                throw new \InvalidArgumentException($refusal);
            }
            $user = CustomTable::getEloquent(SystemTableName::USER)->getValueModel();
            $user->setValue([
                'user_code' => 'guest_' . Str::lower(Str::random(12)),
                'user_name' => mb_substr(trim($name), 0, 256),
                'email' => $fresh->email,
            ]);
            $user->saved_notify(false);
            $user->save();

            $login = new LoginUser([
                'base_user_id' => $user->id,
                'login_type' => LoginType::PURE,
                'password_reset_flg' => 0,
            ]);
            $login->password = $password;
            $login->user_type = GuestPolicy::GUEST;
            $login->save();

            GuestProfile::query()->create([
                'login_user_id' => $login->id,
                'base_user_id' => $user->id,
                'expires_at' => isset($fresh->guest_until) ? $fresh->guest_until->copy()->endOfDay() : Carbon::now()->addDays(static::GUEST_DAYS)->endOfDay(),
                'invited_by' => $fresh->invited_by,
                'company' => $fresh->company,
                'purpose' => $fresh->purpose,
                'terms_accepted_at' => Carbon::now(),
            ]);

            $fresh->accepted_at = Carbon::now();
            $fresh->login_user_id = $login->id;
            $fresh->save();
            System::clearCache();
            return $login;
        });
    }

    public static function revoke(GuestInvitation $invitation): void
    {
        if ($invitation->usable()) {
            $invitation->revoked_at = Carbon::now();
            $invitation->save();
        }
    }

    /** A guest stops now: their end date is now (they are signed out at the next page). Kept in the records. */
    public static function end(LoginUser $login, ?int $byUserId = null): void
    {
        $profile = GuestPolicy::profileOf($login);
        if (!isset($profile)) {
            return;
        }
        $before = $profile->expires_at;
        GuestProfile::query()->where('base_user_id', intval($login->base_user_id))->update(['expires_at' => Carbon::now()]);
        static::revokeLinksOf(intval($login->base_user_id));
        GuestSwitches::recordEnd($login, $before, $byUserId);
        // its OAuth tokens too: a token got before stops (ISS02980)
        GuestPolicy::revokeOAuthTokens(intval($login->base_user_id));
    }
}
