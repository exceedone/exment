<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;

/**
 * Guards of metadata changes that the conversion phases cannot absorb (02 §15.7 "Guard").
 *
 * Column definition changes (create, update, delete): a plain JSON table - every table in production -
 * is unchanged; a table that reads physical is handled by PhysicalColumnLifecycle (02 §16: DDL of the
 * typed column, refusal of changes that cannot be made safely); every other state (initializing, the
 * conversion phases: the staging columns are planned from the column list) refuses. State is read fresh
 * (one query per column save/delete).
 */
final class StorageGuard
{
    public static function assertColumnChangeAllowed(CustomColumn $column, string $operation): void
    {
        if (!isset($column->custom_table_id)) {
            return;
        }
        // whatever the storage: a column with values does not go from several to one
        if ($operation === 'update') {
            \Exceedone\Exment\Services\SeveralToOne::assertAllowed($column);
        }
        try {
            $storage = TableStorage::fresh((int)$column->custom_table_id);
        } catch (\InvalidArgumentException $ex) {
            return; // no custom_tables row: nothing converted, behaviour as before
        }
        if ($storage->isJson()) {
            return;
        }
        // a new table this request has just created and claimed for its initialization (initializing, storage_mode json):
        // its columns are still those of a JSON table; the initialization makes the typed columns of every column it has then, and its publication checks
        // the live schema against the definition (a column changed during the DDL leaves it initializing, to resume)
        if ($storage->state() === \Exceedone\Exment\Enums\StorageState::INITIALIZING && $storage->mode() === \Exceedone\Exment\Enums\StorageMode::JSON
            && NewTableStorage::isBeingCreated((int)$column->custom_table_id)) {
            return;
        }
        // with the JSON copy (physical_read) or without it (cleaned: a new table physical only, PhysicalOnlyDefault)
        if (PhysicalOnlyDefault::isSettled($storage)) {
            app(PhysicalColumnLifecycle::class)->beforeChange($column, $operation);
            return;
        }
        throw new StorageConversionException("column $operation refused: table storage is {$storage->mode()}/{$storage->state()}", [
            'column' => $column->column_name,
            'storage' => $storage->toArray(),
        ]);
    }

    /** After a column row was saved (work that must follow the metadata). Nothing happens unless a lifecycle step queued it. */
    public static function columnSaved(CustomColumn $column): void
    {
        if (PhysicalColumnLifecycle::hasPending($column)) {
            app(PhysicalColumnLifecycle::class)->afterChange($column);
        }
    }

    /** After a column row was deleted. */
    public static function columnDeleted(CustomColumn $column): void
    {
        if (PhysicalColumnLifecycle::hasPending($column)) {
            app(PhysicalColumnLifecycle::class)->afterDeleted($column);
        }
    }
}
