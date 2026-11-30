<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * An alert of the logs (ISS00150, stage 1).
 *
 * @property int $id
 * @property string $kind export, read, night, permission, login_failure, ip_failure, lockout
 * @property int|null $base_user_id
 * @property string|null $ip
 * @property int $count
 * @property \Carbon\Carbon $from_at
 * @property \Carbon\Carbon $until_at
 * @property array<string, mixed>|null $detail
 * @property bool $notified false: within the quiet hours, kept, not told
 * @property \Carbon\Carbon|null $created_at
 */
class LogAlert extends Model
{
    // on the connection of the logs when one is set (ISS02905)
    use Traits\UsesLogConnection;

    public const EXPORT = 'export';
    public const READ = 'read';
    public const NIGHT = 'night';
    public const PERMISSION = 'permission';
    public const LOGIN_FAILURE = 'login_failure';
    public const IP_FAILURE = 'ip_failure';
    public const LOCKOUT = 'lockout';
    public const KINDS = [self::EXPORT, self::READ, self::NIGHT, self::PERMISSION, self::LOGIN_FAILURE, self::IP_FAILURE, self::LOCKOUT];

    public const UPDATED_AT = null;

    protected $table = 'log_alerts';

    protected $guarded = ['id'];

    protected $casts = [
        'from_at' => 'datetime',
        'until_at' => 'datetime',
        'created_at' => 'datetime',
        'detail' => 'array',
        'notified' => 'boolean',
    ];

    /** The kinds always told, never quiet. */
    public const ALWAYS = [self::PERMISSION, self::LOCKOUT];
}
