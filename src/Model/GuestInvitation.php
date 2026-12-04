<?php

namespace Exceedone\Exment\Model;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * An invitation of a guest (ISS02980, part 2): to whom (email), until when the link works
 * (expires_at), until when the guest may sign in (guest_until), the company and why, who invited.
 * The token of the link is kept as its sha256 only. Used once (accepted_at), or revoked.
 *
 * @property int $id
 * @property string $email
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $guest_until
 * @property string|null $company
 * @property string|null $purpose
 * @property int|null $invited_by
 * @property int|null $for_user_id a person already a guest who chooses a password (SSO, LDAP only)
 * @property Carbon|null $accepted_at
 * @property int|null $login_user_id
 * @property Carbon|null $revoked_at
 */
class GuestInvitation extends Model
{
    protected $table = 'guest_invitations';

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'guest_until' => 'date',
        'accepted_at' => 'datetime',
        'revoked_at' => 'datetime',
        'invited_by' => 'integer',
        'login_user_id' => 'integer',
        'for_user_id' => 'integer',
    ];

    /** waiting, accepted, expired, revoked */
    public function state(?Carbon $now = null): string
    {
        if (isset($this->revoked_at)) {
            return 'revoked';
        }
        if (isset($this->accepted_at)) {
            return 'accepted';
        }
        return $this->expires_at->lessThanOrEqualTo($now ?? Carbon::now()) ? 'expired' : 'waiting';
    }

    /** Whether the link can still be used. */
    public function usable(?Carbon $now = null): bool
    {
        return $this->state($now) === 'waiting';
    }
}
