<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * A provider of AI that can read documents (an image or a PDF given with the request,
 * AiRequest::$attachments): the capability the features ask for (AI-OCR, AiVision), so that a
 * feature never names a provider. A provider without it is never given a document.
 */
interface AiReadsDocuments
{
    /**
     * Whether the model reads documents with this provider.
     */
    public function readsDocuments(string $model): bool;
}
