<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Services\Encryption\Secrets;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * A request of a feature of AI (AI-OCR, the chatbot, ISS03119) given to an AI, and the send log:
 * processing while the AI works on it, then completed (the answer kept encrypted until the person
 * who asked takes it) or failed (error_code: the reason). Never what was sent.
 * Services\AiFeatures\AiFeatureCall.
 *
 * @property int $id
 * @property string $request_id
 * @property string $feature
 * @property string $status
 * @property string|null $provider
 * @property string|null $model
 * @property string|null $ticket the request taken by a provider that answers later (Ai\AiAsyncProvider)
 * @property string|null $target the table it was for
 * @property int|null $bytes_sent the size of what was sent (never the data)
 * @property int|null $masked how many values were masked before they were sent (AiMasking)
 * @property string|null $usage
 * @property string|null $error_code
 * @property string|null $error_message
 * @property string|null $output_data
 * @property int|null $created_user_id
 * @property \Carbon\Carbon|null $expires_at
 * @property \Carbon\Carbon|null $finished_at
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class AiFeatureRequest extends Model
{
    public const PROCESSING = 'processing';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const STATUSES = [self::PROCESSING, self::COMPLETED, self::FAILED];

    /** The longest error kept. */
    public const ERROR_LENGTH = 1000;

    protected $table = 'ai_feature_requests';

    protected $guarded = ['id'];

    protected $casts = [
        'id' => 'integer',
        'created_user_id' => 'integer',
        'bytes_sent' => 'integer',
        'masked' => 'integer',
        'expires_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** @var bool|null whether the table is there (asked once a process) */
    protected static ?bool $tableExists = null;

    public static function tableExists(): bool
    {
        try {
            return static::$tableExists ??= Schema::hasTable('ai_feature_requests');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether the AI is still working on it.
     */
    public function isOpen(): bool
    {
        return $this->status === static::PROCESSING;
    }

    /**
     * Keep what the AI answered (encrypted; null removes it).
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
}
