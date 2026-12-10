<?php

namespace Exceedone\Exment\Services\Storage;

/**
 * Whether table conversion may be started at all in this installation.
 *
 * Binding: ConversionSwitch::availability() - EnabledConversion while the server switch
 * (EXMENT_STORAGE_CONVERSION_ENABLED) and the feature "storage_conversion" are both on, else
 * UnavailableConversion (the default). Tests of the schema manager bind their own.
 */
interface ConversionAvailability
{
    public function isAvailable(): bool;

    /**
     * What is missing before conversion can be offered (codes), empty when available.
     *
     * @return array<int, string>
     */
    public function missing(): array;
}
