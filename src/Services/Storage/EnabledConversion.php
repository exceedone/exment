<?php

namespace Exceedone\Exment\Services\Storage;

/**
 * ConversionAvailability when both switches are on (ConversionSwitch): the server allows it
 * (EXMENT_STORAGE_CONVERSION_ENABLED=true) and a system administrator turned on the feature.
 */
final class EnabledConversion implements ConversionAvailability
{
    public function isAvailable(): bool
    {
        return true;
    }

    public function missing(): array
    {
        return [];
    }
}
