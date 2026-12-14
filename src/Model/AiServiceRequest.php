<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Services\Encryption\Secrets;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * A request sent to the AI of exments.com (ISS03119), until it is answered: pending or processing
 * while the service works on it, then completed (the answer kept encrypted) or failed (error_code:
 * one of the codes of the service, or "expired" after 10 minutes). Services\AiService\AiServiceRequests.
 *
 * @property int $id
 * @property string $request_id
 * @property string $action_type
 * @property string $status
 * @property int $attempts
 * @property \Carbon\Carbon|null $next_poll_at
 * @property \Carbon\Carbon|null $expires_at
 * @property string|null $error_code
 * @property string|null $error_message
 * @property string|null $output_data
 * @property string|null $usage
 * @property int|null $created_user_id
 * @property string|null $target the table a request was for (stage 2: the send log)
 * @property int|null $bytes_sent the size of what was sent (never the data)
 * @property int|null $masked how many values were masked before they were sent (AiMasking)
 * @property string|null $via the AI it went to: service (the AI of exments.com; null for the rows made before) or byo (stage 2b)
 * @property \Carbon\Carbon|null $finished_at
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class AiServiceRequest extends Model
{
    public const PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const OPEN = [self::PENDING, self::PROCESSING];

    /** The AI a request went to (the column "via"). */
    public const VIA_SERVICE = 'service';
    public const VIA_BYO = 'byo';
    public const STATUSES = [self::PENDING, self::PROCESSING, self::COMPLETED, self::FAILED];

    /** The longest error kept. */
    public const ERROR_LENGTH = 1000;

    protected $table = 'ai_service_requests';

    protected $guarded = ['id'];

    protected $casts = [
        'id' => 'integer',
        'attempts' => 'integer',
        'created_user_id' => 'integer',
        'bytes_sent' => 'integer',
        'masked' => 'integer',
        'next_poll_at' => 'datetime',
        'expires_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** @var bool|null whether the table is there (asked once a process) */
    protected static ?bool $tableExists = null;

    public static function tableExists(): bool
    {
        return static::$tableExists ??= Schema::hasTable('ai_service_requests');
    }

    /**
     * Whether the service is still working on it.
     */
    public function isOpen(): bool
    {
        return in_array($this->status, static::OPEN, true);
    }

    /**
     * Keep what the AI answered (encrypted).
     *
     * @param mixed $output the output_data of the service
     */
    public function setOutput(mixed $output): void
    {
        $this->output_data = is_null($output) ? null : Secrets::encrypt(strval(json_encode($output, JSON_UNESCAPED_UNICODE)));
    }

    /**
     * What the AI answered (null: nothing, or it cannot be read).
     */
    public function output(): mixed
    {
        $plain = Secrets::decrypt($this->output_data);
        return is_null($plain) ? null : json_decode($plain, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function usageArray(): array
    {
        $usage = json_decode(strval($this->usage), true);
        return is_array($usage) ? $usage : [];
    }

    /**
     * The credits the service used for the request, from its usage (credits_used, or credits);
     * null when it does not say.
     */
    public function creditsUsed(): ?float
    {
        $usage = is_null($this->usage) ? null : json_decode($this->usage, true);
        if (!is_array($usage)) {
            return null;
        }
        foreach (['credits_used', 'credits'] as $key) {
            $value = $usage[$key] ?? null;
            if (is_numeric($value) && floatval($value) >= 0) {
                return floatval($value);
            }
        }
        return null;
    }
}
