<?php

namespace Exceedone\Exment\Services\Sync;

use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\SyncLink;
use Exceedone\Exment\Model\SyncMapping;

/**
 * A connector that sends records of Exment to its service (the export of the data sync, 7.3.1).
 * A person first tries it (dry: nothing is sent, the connector says what it would send), then
 * presses "Send". The engine (SyncExport) keeps the link: the id in the service, the hash of what
 * was sent; with a link the connector updates (or skips) and never makes it again.
 */
interface SyncExporter
{
    /**
     * Whether the records of the mapping can be sent; null: yes, otherwise why not (for the person),
     * for example the connection was allowed to read only.
     */
    public function exportBlocked(SyncMapping $mapping): ?string;

    /**
     * What the record becomes in the service: the values sent (also hashed by the engine: the same
     * values are not sent again).
     *
     * @return array<string, mixed>
     */
    public function exportValues(SyncMapping $mapping, CustomValue $record): array;

    /**
     * Send (or with $dry only check) a record. $link: the record was sent or read before; the
     * connector updates the one in the service (or returns SKIPPED with a note when it cannot be
     * changed there), never makes another.
     *
     * $dry (the trial, also shown by a GET): the connector writes NOTHING to the service; it may read
     * (for example the item that is linked) to say what it would do. A connector that cannot tell
     * without writing says so in the notes, and writes only when $dry is false.
     *
     * @param array<string, mixed> $values what exportValues() gave
     */
    public function export(SyncMapping $mapping, CustomValue $record, array $values, ?SyncLink $link, bool $dry): SyncExportResult;
}
