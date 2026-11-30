<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Model\AccountStatusLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Guest\GuestPolicy;
use Exceedone\Exment\Services\Guest\GuestSwitches;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stopping an account and bringing it back (ISS00151, stage 1). A person is stopped with all their
 * logins (the password, SSO, LDAP): they cannot sign in nor use the API (AccountGate), their
 * sessions end, their API keys and app passwords stop, their OAuth tokens are revoked. Brought back,
 * they may sign in again (the keys are not brought back: they make new ones).
 *
 * The last system administrator who is not stopped is never stopped (a site is never locked out).
 */
class AccountSuspensions
{
    /** @var bool|null whether login_users has the columns (the migration ran) */
    protected static $columns = null;

    public static function columnsExist(): bool
    {
        if (static::$columns === null) {
            try {
                static::$columns = Schema::hasColumn('login_users', 'suspended_at');
            } catch (\Throwable $e) {
                static::$columns = false;
            }
        }
        return static::$columns;
    }

    public static function isSuspended(LoginUser $login): bool
    {
        return static::columnsExist() && isset($login->suspended_at);
    }

    /**
     * Stop a person (all their logins). $byUserId null: the nightly job.
     *
     * @throws \InvalidArgumentException the last system administrator, oneself, or no reason
     */
    public static function suspend(LoginUser $login, string $reason, ?int $byUserId = null): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException(strval(exmtrans('account_inactivity.reason_required')));
        }
        $userId = intval($login->base_user_id);
        if (isset($byUserId) && $byUserId === $userId) {
            throw new \InvalidArgumentException(strval(exmtrans('account_inactivity.not_yourself')));
        }
        if (static::isLastAdministrator($userId)) {
            throw new \InvalidArgumentException(strval(exmtrans('account_inactivity.last_administrator')));
        }
        DB::transaction(function () use ($login, $reason, $byUserId, $userId) {
            foreach (LoginUser::query()->where('base_user_id', $userId)->get() as $each) {
                /** @var LoginUser $each */
                $each->suspended_at = Carbon::now();
                $each->suspended_reason = mb_substr($reason, 0, 500);
                $each->suspended_by = $byUserId;
                $each->save();
                GuestSwitches::endSessions($each);
            }
            UserApiKeys::revokeAllOfUser($userId, $byUserId);
            GuestPolicy::revokeOAuthTokens($userId);
            static::write($login, AccountStatusLog::SUSPENDED, $reason, $byUserId);
        });
    }

    /** Bring a person back: they may sign in again. */
    public static function restore(LoginUser $login, string $reason, ?int $byUserId = null): void
    {
        $userId = intval($login->base_user_id);
        DB::transaction(function () use ($login, $reason, $byUserId, $userId) {
            LoginUser::query()->where('base_user_id', $userId)->update([
                'suspended_at' => null,
                'suspended_reason' => null,
                'suspended_by' => null,
                // counted again from now
                'inactivity_warned_at' => null,
            ]);
            static::write($login, AccountStatusLog::RESTORED, trim($reason), $byUserId);
        });
    }

    /** Whether the person is a system administrator and no other one may come in. */
    public static function isLastAdministrator(int $userId): bool
    {
        $admins = array_values(array_unique(array_map('intval', (array)(System::system_admin_users() ?? []))));
        if (!in_array($userId, $admins, true)) {
            return false;
        }
        $others = array_values(array_diff($admins, [$userId]));
        if (count($others) === 0) {
            return true;
        }
        $active = LoginUser::query()->whereIn('base_user_id', $others)->whereNull('suspended_at')->exists();
        return !$active;
    }

    /** A record of what was done. */
    public static function write(LoginUser $login, string $action, ?string $reason, ?int $byUserId): AccountStatusLog
    {
        /** @var AccountStatusLog $log */
        $log = AccountStatusLog::query()->create([
            'login_user_id' => $login->id,
            'base_user_id' => intval($login->base_user_id),
            'action' => $action,
            'reason' => isset($reason) && $reason !== '' ? mb_substr($reason, 0, 500) : null,
            'by_user_id' => $byUserId,
            'created_at' => Carbon::now(),
        ]);
        return $log;
    }

    /** For the tests: the columns read again. */
    public static function reset(): void
    {
        static::$columns = null;
    }
}
