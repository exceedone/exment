<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * A periodic review of the users and their permissions (ISS00151, stage 2).
 *
 * @property int $id
 * @property string $name
 * @property string $status open, closed
 * @property \Carbon\Carbon|null $due_on
 * @property int|null $created_user_id
 * @property \Carbon\Carbon|null $closed_at
 * @property int|null $closed_user_id
 * @property \Carbon\Carbon|null $reminded_at
 * @property bool $automatic
 * @property \Carbon\Carbon|null $created_at
 */
class AccessReview extends Model
{
    public const OPEN = 'open';
    public const CLOSED = 'closed';

    protected $table = 'access_reviews';

    protected $guarded = ['id'];

    protected $casts = [
        'due_on' => 'date',
        'closed_at' => 'datetime',
        'reminded_at' => 'datetime',
        'automatic' => 'boolean',
    ];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<AccessReviewItem, $this>
     */
    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AccessReviewItem::class, 'access_review_id');
    }

    public function isOpen(): bool
    {
        return $this->status === static::OPEN;
    }
}
