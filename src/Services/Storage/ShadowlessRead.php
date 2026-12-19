<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;

/**
 * The switch of the reads of a row whose JSON `value` has no copy of a single-valued column
 * (config exment.storage_shadowless_read, off by default): see PublicValueResolver::withLoadedTyped().
 * The `value` of a loaded row is read from its typed columns whether it is on or not; this switch is for
 * the places that read the row as it was loaded (the original JSON) rather than through the accessor.
 */
final class ShadowlessRead
{
    public static function enabled(): bool
    {
        return boolval(config('exment.storage_shadowless_read', false));
    }

    /**
     * Whether the rows of a table are read as rows whose JSON may have no copy of a single-valued column: the switch
     * is on, or a row of the table may have no such copy (CLEANING, CLEANED, REHYDRATING, TableStorage::rowsMayLackCopy;
     * read from the model as it is held, as every read does). Without a table, the switch.
     */
    public static function appliesTo(?CustomTable $table): bool
    {
        if (static::enabled()) {
            return true;
        }
        return $table instanceof CustomTable && TableStorage::fromModel($table)->rowsMayLackCopy();
    }
}
