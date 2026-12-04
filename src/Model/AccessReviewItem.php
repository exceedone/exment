<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * A person in a review (ISS00151, stage 2): as they were when the review started, who looks at
 * them, and what was decided.
 *
 * @property int $id
 * @property int $access_review_id
 * @property int $base_user_id
 * @property int|null $reviewer_user_id null: the system administrators
 * @property array<string, mixed>|null $snapshot
 * @property string|null $decision keep, remove, change
 * @property string|null $comment
 * @property \Carbon\Carbon|null $decided_at
 * @property int|null $decided_user_id
 */
class AccessReviewItem extends Model
{
    public const KEEP = 'keep';
    public const REMOVE = 'remove';
    public const CHANGE = 'change';
    public const DECISIONS = [self::KEEP, self::REMOVE, self::CHANGE];

    protected $table = 'access_review_items';

    protected $guarded = ['id'];

    protected $casts = [
        'snapshot' => 'array',
        'decided_at' => 'datetime',
    ];
}
