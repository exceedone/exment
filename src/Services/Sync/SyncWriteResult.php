<?php

namespace Exceedone\Exment\Services\Sync;

/**
 * What a SyncWriter did with an item (ISS00113): created, updated, unchanged or skipped, the
 * record it is (the engine links it; null: no link), and the notes of what was left out.
 */
class SyncWriteResult
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';
    public const SKIPPED = 'skipped';
    /** Not written until a person decides (SyncReview): the item, its candidates. */
    public const REVIEW = 'review';

    public const KINDS = [self::CREATED, self::UPDATED, self::UNCHANGED, self::SKIPPED, self::REVIEW];

    /** @var string|null what the item is, for the person (a review) */
    public ?string $reviewLabel = null;

    /** @var array<int, array{id: int|string, label: string}> the records it may be (a review) */
    public array $candidates = [];

    /**
     * An item a person decides about first (SyncReview): what it is, and the records it may be.
     * The connector reads the decision with SyncReview::decision() on a later run.
     *
     * @param array<int, array{id: int|string, label: string}> $candidates
     * @param array<int, string> $notes
     */
    public static function review(string $label, array $candidates, array $notes = []): self
    {
        $result = new self(self::REVIEW, null, $notes);
        $result->reviewLabel = $label;
        $result->candidates = array_values($candidates);
        return $result;
    }

    /**
     * @param array<int, string> $notes
     */
    public function __construct(public string $kind, public ?int $customValueId = null, public array $notes = [])
    {
        if (!in_array($kind, static::KINDS, true)) {
            $this->kind = static::UPDATED;
        }
    }
}
