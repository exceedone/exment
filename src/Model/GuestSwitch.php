<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * A switch between a guest and a user (ISS02980, part 3): who, when, which way, why, and what was
 * taken off, kept or given. Also the end date of a guest made later (extend: brought back when it
 * had ended) and a guest ended now (end). Never changed once written.
 *
 * @property int $id
 * @property int $login_user_id
 * @property int $base_user_id
 * @property string $direction to_guest, to_user, extend, end, password_link (sent again)
 * @property string $reason
 * @property array<string, mixed>|null $changes
 * @property int|null $switched_user_id
 * @property \Carbon\Carbon|null $created_at
 */
class GuestSwitch extends Model
{
    public const TO_GUEST = 'to_guest';
    public const TO_USER = 'to_user';
    public const EXTEND = 'extend';
    public const END = 'end';
    public const PASSWORD_LINK = 'password_link';

    public const UPDATED_AT = null;

    protected $table = 'guest_switches';

    protected $guarded = ['id'];

    protected $casts = [
        'changes' => 'array',
    ];
}
