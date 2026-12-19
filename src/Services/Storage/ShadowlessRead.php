<?php

namespace Exceedone\Exment\Services\Storage;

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
}
