<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Exceedone\Exment\Model\UserApiKey;
use Exceedone\Exment\Services\FileServer\Library;

/**
 * What the nodes of the WebDAV tree share in a request (ISS02981): the library of the user (its
 * Access decides every level), and the app password the request came with (written in the audit
 * log with what was opened).
 */
class DavContext
{
    public function __construct(public Library $library, public ?UserApiKey $key = null)
    {
    }

    public function userId(): ?int
    {
        return $this->library->access()->userId();
    }

    /**
     * The detail of an audit row: the WebDAV way and the name of the app password.
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    public function auditDetail(array $detail = []): array
    {
        return $detail + ['via' => 'dav', 'device' => isset($this->key) ? strval($this->key->name) : null];
    }
}
