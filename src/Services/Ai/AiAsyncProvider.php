<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * A provider of AI that may answer later (as a service that takes a request and works on it in its
 * queue): its run() may give AiResponse::STATUS_PENDING with a ticket, and poll() asks again with
 * the ticket until the answer is there.
 *
 * The features of AI (AI-OCR, the chatbot: AiFeatures\AiFeatureCall) keep the ticket with their
 * request and ask again while the person waits, so such a provider is added in AiProviders::make()
 * only, without a change of the features. A provider that answers at once (AnthropicProvider) does
 * not implement it.
 */
interface AiAsyncProvider extends AiProvider
{
    /**
     * Ask again for a request taken before (the ticket of its STATUS_PENDING answer): the answer, or
     * STATUS_PENDING again (still working).
     *
     * @throws AiProviderException the service could not be used, or it does not know the ticket
     */
    public function poll(string $ticket): AiResponse;
}
