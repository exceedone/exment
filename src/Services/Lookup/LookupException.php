<?php

namespace Exceedone\Exment\Services\Lookup;

/**
 * A search that did not get an answer. The reason is a key of the texts (lookup.errors.*); the
 * detail is safe to show (never the application ID nor a secret).
 *
 * - not_set: the application ID (or the credentials) is not set
 * - unreachable: the service did not answer (the network, the time)
 * - rejected: the service refused the ID or the credentials
 * - limited: the service limits the requests now (too many)
 * - too_many: too many results: more of the name is needed
 * - invalid: the service refused what was asked (the detail tells why)
 * - failed: the service answered with an error, or with something else than expected
 */
class LookupException extends \RuntimeException
{
    public function __construct(public string $reason, public string $detail = '', ?\Throwable $previous = null)
    {
        parent::__construct($reason . ($detail === '' ? '' : ': ' . $detail), 0, $previous);
    }
}
