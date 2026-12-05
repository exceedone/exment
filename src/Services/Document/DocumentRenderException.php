<?php

namespace Exceedone\Exment\Services\Document;

/**
 * A document not made: the feature is off, the layout is not active, the person may not see the
 * record or print the seal, or the document is too large. The code says which (as "seal_denied");
 * the message is translated.
 */
class DocumentRenderException extends \RuntimeException
{
    protected string $reason;

    /**
     * @param array<string, string> $params
     */
    public function __construct(string $reason, array $params = [])
    {
        parent::__construct(strval(exmtrans("document_layout.render.{$reason}", $params)));
        $this->reason = $reason;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    /**
     * Whether the person may not do it (403), as against a document that cannot be made (422).
     */
    public function isDenied(): bool
    {
        return in_array($this->reason, ['feature_off', 'not_active', 'denied', 'seal_denied'], true);
    }
}
