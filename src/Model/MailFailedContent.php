<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * A mail that could not be sent, as it can be sent again (Services\MailQueue\FailedMails): one
 * row for a row "failed" of the mail send log.
 *
 * @property int $id
 * @property int $mail_send_log_id the id of the row of the mail send log
 * @property string|null $content the mail, encrypted (null when it is not kept)
 * @property string|null $reason why it is not kept (FailedMails::REASON_*)
 * @property int $tries
 * @property \Carbon\Carbon|null $resent_at
 * @property string|null $resent_by the id of the user who sent it again
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class MailFailedContent extends Model
{
    public const TABLE = 'mail_failed_contents';

    protected $table = self::TABLE;

    protected $fillable = [
        'mail_send_log_id', 'content', 'reason', 'tries', 'resent_at', 'resent_by',
    ];

    protected $casts = [
        'mail_send_log_id' => 'integer',
        'tries' => 'integer',
        'resent_at' => 'datetime',
    ];

    /**
     * The mail, decrypted (null when it is not kept or cannot be read: an other APP_KEY).
     *
     * @return array<string, mixed>|null
     */
    public function mail(): ?array
    {
        if (is_nullorempty($this->content)) {
            return null;
        }
        // every form (Crypt::encryptString before, ISS00152)
        $mail = json_decode(strval(\Exceedone\Exment\Services\Encryption\Secrets::decrypt(strval($this->content))), true);
        return is_array($mail) ? $mail : null;
    }
}
