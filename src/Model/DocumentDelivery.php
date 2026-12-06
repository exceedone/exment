<?php

namespace Exceedone\Exment\Model;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * One sending of an issued document by mail (ISS02990, S5): a link to a page where the document is
 * seen and downloaded. The key of the link is kept as its SHA-256 only.
 *
 * @property int $id
 * @property int $document_issue_id
 * @property string $token_hash
 * @property string $to_email
 * @property string|null $to_name
 * @property array<int, string>|null $cc
 * @property string $subject
 * @property array<string, mixed>|null $summary title, issuer, addressee, rows [[label, value]]
 * @property Carbon $expires_at
 * @property int|null $sent_user_id
 * @property Carbon|null $first_opened_at
 * @property Carbon|null $last_opened_at
 * @property int $open_count
 * @property Carbon|null $first_downloaded_at
 * @property int $download_count
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DocumentDelivery extends Model
{
    public const STATE_SENT = 'sent';
    public const STATE_OPENED = 'opened';
    public const STATE_DOWNLOADED = 'downloaded';
    public const STATE_EXPIRED = 'expired';
    public const STATE_REVOKED = 'revoked';

    protected $table = 'document_deliveries';

    protected $guarded = ['id'];

    protected $casts = [
        'cc' => 'array',
        'summary' => 'array',
        'expires_at' => 'datetime',
        'first_opened_at' => 'datetime',
        'last_opened_at' => 'datetime',
        'first_downloaded_at' => 'datetime',
        'revoked_at' => 'datetime',
        'open_count' => 'integer',
        'download_count' => 'integer',
    ];

    public function usable(): bool
    {
        return !isset($this->revoked_at) && $this->expires_at->isFuture();
    }

    /** sent, opened, downloaded, expired, revoked */
    public function state(): string
    {
        if (isset($this->revoked_at)) {
            return static::STATE_REVOKED;
        }
        if (isset($this->first_downloaded_at)) {
            return static::STATE_DOWNLOADED;
        }
        if (isset($this->first_opened_at)) {
            return static::STATE_OPENED;
        }
        if (!$this->expires_at->isFuture()) {
            return static::STATE_EXPIRED;
        }
        return static::STATE_SENT;
    }

    public function issue(): ?DocumentIssue
    {
        /** @var DocumentIssue|null $issue */
        $issue = DocumentIssue::query()->find($this->document_issue_id);
        return $issue;
    }
}
