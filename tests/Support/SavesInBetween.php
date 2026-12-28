<?php

namespace Exceedone\Exment\Tests\Support;

/** What StorageCleanupTest saves in the middle of a comparison of exment:storage-clean. */
class SavesInBetween
{
    /** the state the table has when it is compared */
    public string $state = '';

    /** how many records were saved */
    public int $saves = 0;

    public bool $saving = false;
}
