<?php

namespace Exceedone\Exment\Services\Storage;

/**
 * ConversionAvailability while a switch is off (ConversionSwitch, the default): conversion is not usable. Every internal orchestration
 * entry (provision, transitions, backfill, verification) refuses while this is bound.
 *
 * missing() is shown on the conversion page. With a switch off it is the switch alone (what to turn on); the
 * notes of the development (02 §15.7-§15.10, §15.14) are not shown to a site. They are listed only by an
 * instance made without a switch (tests, a host that binds it on purpose).
 */
class UnavailableConversion implements ConversionAvailability
{
    /** @var array<int, string> the switches that are off (ConversionSwitch), listed first */
    private $switches;

    /**
     * @param array<int, string> $switches codes of ConversionSwitch::missing()
     */
    public function __construct(array $switches = [])
    {
        $this->switches = array_values($switches);
    }

    public function isAvailable(): bool
    {
        return false;
    }

    public function missing(): array
    {
        if (!empty($this->switches)) {
            return $this->switches;
        }
        return [
            'integration_verification',   // blocks 1-4 have not been run (migrations, tests, drivers)
            'raw_writer_enforcement',     // raw SQL / plugin value-> / old code: attestation only (§15.8)
            'unresolved_query_semantics', // D-3 empty, D-6 string collation, lookup, unique, contains (§15.15)
            'automatic_indexes',          // L4 / D-8
            'operator_interface',         // the storage_conversion screen exists; what is open is its sign-off (L5 confirmation, attestations)
        ];
    }
}
