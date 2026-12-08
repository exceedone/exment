<?php

namespace Exceedone\Exment\Services\Sync;

/**
 * What a SyncExporter did with a record: created or updated in the service (its id there, its
 * address), skipped, waiting for a person (review), and the notes for the person.
 */
class SyncExportResult
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';
    public const SKIPPED = 'skipped';
    public const REVIEW = 'review';

    public const KINDS = [self::CREATED, self::UPDATED, self::UNCHANGED, self::SKIPPED, self::REVIEW];

    /**
     * @param array<int, string> $notes
     * @param array<string, string> $summary what is (or would be) sent, as label => value, for the screen
     */
    public function __construct(
        public string $kind,
        public ?string $remoteId = null,
        public ?string $url = null,
        public array $notes = [],
        public array $summary = []
    ) {
        if (!in_array($kind, static::KINDS, true)) {
            $this->kind = static::SKIPPED;
        }
    }

    /**
     * The fields compared with what was sent last (set by the engine, SyncExport::changes()):
     * field, column, before, after, state (added, changed, same). The values of secret columns are
     * masked.
     *
     * @var array<int, array{field: string, column: string, before: ?string, after: string, state: string}>
     */
    public array $changes = [];
}
