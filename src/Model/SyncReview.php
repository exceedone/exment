<?php

namespace Exceedone\Exment\Model;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * An item of a mapping of the data sync waiting for a person (SyncWriteResult::review): what it is
 * (remote_label), what it may be (candidates: [{id, label}]), and what the person decided: the id of
 * a candidate, NEW, or nothing yet. The connector reads the decision (decision()); once it wrote the
 * item, the engine marks the review resolved.
 *
 * @property int $id
 * @property int $sync_mapping_id
 * @property string $remote_id
 * @property string|null $remote_label
 * @property array<int, array{id: int|string, label: string}>|null $candidates
 * @property string|null $decision
 * @property int|null $decided_user_id
 * @property \Carbon\Carbon|null $decided_at
 * @property \Carbon\Carbon|null $resolved_at
 */
class SyncReview extends Model
{
    /** A decision: make a new record instead of any candidate. */
    public const NEW = 'new';

    protected $table = 'sync_reviews';

    protected $guarded = ['id'];

    protected $casts = [
        'sync_mapping_id' => 'integer',
        'decided_user_id' => 'integer',
        'candidates' => 'array',
        'decided_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    /**
     * Keep (or refresh) the review of an item: what it is and its candidates. A decision already made
     * is kept; a review resolved before waits again.
     *
     * @param array<int, array{id: int|string, label: string}> $candidates
     */
    public static function keep(int $mappingId, string $remoteId, ?string $label, array $candidates): self
    {
        /** @var self $review */
        $review = static::query()->firstOrNew(['sync_mapping_id' => $mappingId, 'remote_id' => $remoteId]);
        $review->remote_label = isset($label) ? mb_substr($label, 0, 255) : null;
        $review->candidates = array_values($candidates);
        if (isset($review->resolved_at)) {
            $review->resolved_at = null;
            $review->decision = null;
            $review->decided_at = null;
            $review->decided_user_id = null;
        }
        $review->save();
        return $review;
    }

    /**
     * What a person decided for an item (the id of a candidate as a string, NEW), or null.
     */
    public static function decision(int $mappingId, string $remoteId): ?string
    {
        $decision = static::query()->where('sync_mapping_id', $mappingId)->where('remote_id', $remoteId)
            ->whereNull('resolved_at')->value('decision');
        return is_string($decision) && $decision !== '' ? $decision : null;
    }

    /** The item was written: its review is done. */
    public static function resolve(int $mappingId, string $remoteId): void
    {
        static::query()->where('sync_mapping_id', $mappingId)->where('remote_id', $remoteId)->whereNull('resolved_at')
            ->update(['resolved_at' => Carbon::now()]);
    }

    /**
     * The reviews of a mapping not resolved yet, the undecided first.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, self>
     */
    public static function waiting(int $mappingId)
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, self> $reviews */
        $reviews = static::query()->where('sync_mapping_id', $mappingId)->whereNull('resolved_at')
            ->orderByRaw('decision is not null')->orderBy('id')->get();
        return $reviews;
    }

    /** Whether a choice is one this review offers (a candidate or NEW). */
    public function allows(string $choice): bool
    {
        if ($choice === static::NEW) {
            return true;
        }
        foreach ((array) $this->candidates as $candidate) {
            if (strval($candidate['id']) === $choice) {
                return true;
            }
        }
        return false;
    }
}
