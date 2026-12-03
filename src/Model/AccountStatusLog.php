<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * A record of an account stopped, brought back, or told that it is not used (ISS00151): who, when,
 * why, and who did it (null: the nightly job). Never changed once written.
 *
 * @property int $id
 * @property int $login_user_id
 * @property int $base_user_id
 * @property string $action suspended, restored, warned
 * @property string|null $reason
 * @property int|null $by_user_id
 * @property \Carbon\Carbon|null $created_at
 */
class AccountStatusLog extends Model
{
    public const SUSPENDED = 'suspended';
    public const RESTORED = 'restored';
    public const WARNED = 'warned';

    public const UPDATED_AT = null;

    protected $table = 'account_status_logs';

    protected $guarded = ['id'];
}
