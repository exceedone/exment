<?php

namespace Exceedone\Exment\Model;

use Carbon\Carbon;

/**
 * What a guest (ISS02980) has more than a user: until when, who invited them, the company, why,
 * when they accepted the terms. One per login of a guest (login_users.user_type = guest).
 *
 * @property int $id
 * @property int $login_user_id
 * @property int $base_user_id
 * @property Carbon|null $expires_at
 * @property int|null $invited_by the user (a row of the users) who invited the guest
 * @property string|null $company
 * @property string|null $purpose
 * @property Carbon|null $terms_accepted_at
 * @property Carbon|null $expiry_warned_at when the user who invited the guest was told that the guest ends soon
 */
class GuestProfile extends ModelBase
{
    protected $table = 'guest_profiles';

    protected $guarded = ['id'];

    protected $casts = [
        'expires_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'expiry_warned_at' => 'datetime',
    ];

    public function isExpired(?Carbon $now = null): bool
    {
        return isset($this->expires_at) && $this->expires_at->lessThanOrEqualTo($now ?? Carbon::now());
    }
}
