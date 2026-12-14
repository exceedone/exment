<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * A provider that reads images with some models but PDFs only with some of them (as an
 * OpenAI-compatible API: a local model reads images, not PDFs). A provider without it reads PDFs
 * with every model that reads documents (AiReadsDocuments), as Anthropic.
 */
interface AiReadsPdf
{
    /**
     * Whether the model reads PDFs with this provider.
     */
    public function readsPdf(string $model): bool;
}
