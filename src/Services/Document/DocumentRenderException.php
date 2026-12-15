<?php

namespace Exceedone\Exment\Services\Document;

/**
 * A document not made: the feature is off, the layout is not active, the person may not see the
 * record or print the seal, or the document is too large. The code says which (as "seal_denied");
 * the message is translated, in the language of the person who asked (not of the document).
 */
class DocumentRenderException extends \RuntimeException
{
    protected string $reason;

    /** @var array<string, string> */
    protected array $params;

    /**
     * @param array<string, string> $params
     */
    public function __construct(string $reason, array $params = [], ?\Throwable $previous = null)
    {
        parent::__construct(strval(exmtrans("document_layout.render.{$reason}", $params)), 0, $previous);
        $this->reason = $reason;
        $this->params = $params;
    }

    /**
     * The same refusal with its message in the language of now: one raised while a document was
     * drawn has its message in the language of the document (DocumentPrinter::inLanguageOf), and
     * the person who reads it has their own.
     */
    public function inCurrentLanguage(): self
    {
        return new self($this->reason, $this->params, $this);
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
