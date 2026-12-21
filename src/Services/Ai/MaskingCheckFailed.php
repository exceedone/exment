<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * A detector of SensitiveDataMasker could not check a text (a pattern failed on it, or it is not valid UTF-8).
 * The masker then masks the whole text; this never leaves it.
 */
class MaskingCheckFailed extends \RuntimeException
{
    /**
     * @param string $name What failed: a type in lower case, or the name of a pattern of the site.
     */
    public function __construct(public readonly string $name)
    {
        parent::__construct('The text could not be checked for sensitive values (' . $name . ').');
    }
}
