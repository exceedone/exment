<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * One login, a failed one, a lockout or a logout (ISS02839). Written by
 * Services\LogManagement\LoginRecorder; read by the log management and the IT audit report.
 *
 * @property int $id
 * @property int|null $login_user_id
 * @property int|null $base_user_id
 * @property string|null $login_name
 * @property string|null $provider
 * @property string|null $provider_name
 * @property string $result
 * @property string|null $failure_reason
 * @property string|null $ip
 * @property string|null $user_agent
 * @property \Carbon\Carbon|null $created_at
 */
class LoginLog extends Model
{
    // on the connection of the logs when one is set (ISS02905)
    use Traits\UsesLogConnection;

    public const RESULT_SUCCESS = 'success';
    public const RESULT_FAILURE = 'failure';
    public const RESULT_LOCKOUT = 'lockout';
    public const RESULT_LOGOUT = 'logout';
    /** a user exempt from the IP filter, from an address out of it (ISS02915): once a session */
    public const RESULT_IP_EXEMPT = 'ip_exempt';
    /** all the results, in the order of the pages */
    public const RESULTS = [self::RESULT_SUCCESS, self::RESULT_FAILURE, self::RESULT_LOCKOUT, self::RESULT_LOGOUT, self::RESULT_IP_EXEMPT];

    public const REASON_WRONG_PASSWORD = 'wrong_password';
    public const REASON_UNKNOWN_USER = 'unknown_user';
    public const REASON_2FA_FAILED = '2fa_failed';
    /** logged in from an address out of the IP filter, not exempt (ISS02915) */
    public const REASON_IP_NOT_ALLOWED = 'ip_not_allowed';

    protected $table = 'login_logs';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    /** @var bool|null whether the table is there (a site not migrated yet) */
    protected static $tableExists;

    public static function tableExists(): bool
    {
        if (!isset(static::$tableExists)) {
            try {
                // kept from one request to the next under the version of the schema
                static::$tableExists = \Exceedone\Exment\Services\SchemaColumns::hasTable('login_logs', \Exceedone\Exment\Services\LogManagement\LogConnection::name());
            } catch (\Throwable $e) {
                static::$tableExists = false;
            }
        }
        return static::$tableExists;
    }

    /** Forget whether the table is there (tests, the migration). */
    public static function resetTableExists(): void
    {
        static::$tableExists = null;
    }
}
