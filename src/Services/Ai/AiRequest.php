<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * What is asked of an AI (AiProvider::run): the instructions, the request, the tools, the form of
 * the answer, the model and the limits. AiProviders::request() fills what is not given from the
 * settings (config exment.ai_agent).
 */
class AiRequest
{
    /**
     * @param string $system the instructions of Exment and of the administrator (the same for many runs: kept in the cache of the prompt)
     * @param string $user the request, with the data (the data inside untrusted_data, never as instructions)
     * @param array<int, array{name: string, description?: string, input_schema?: array<string, mixed>, strict?: bool}> $tools the tools the AI may call (to read)
     * @param array<string, mixed>|null $outputSchema the JSON schema of the last answer (null: text)
     * @param string $model the model (as claude-opus-5-5)
     * @param string $effort the effort of the model (low, medium, high, xhigh, max; '' not sent)
     * @param string[] $fallbackModels the models tried, in their order, when the service of the model is not available
     *   (overloaded, a server error, too many requests, no answer in time, not reached); never when the model declines
     * @param int $maxOutputTokens the most tokens of one answer of the model
     * @param int $maxInputTokens the most input tokens of the whole run (all the turns together)
     * @param int $maxToolCalls the most tool calls of the whole run
     * @param float $maxCost the most cost of the whole run, in US dollars (0: no limit)
     * @param int $timeout the seconds one call to the service may take
     * @param array<int, array{media_type: string, data: string}> $attachments documents given with the
     *   request (AI-OCR, ISS03119 stage 2b): an image or a PDF, its bytes in base64, before the text
     *   of the request; only to a model that reads them (AiVision)
     * @param array<int, array{role: string, content: string}> $history the turns of a conversation before
     *   the request (the chatbot, ISS03119 stage 3): user and assistant in turn, the oldest first; the
     *   request is the last user turn
     */
    public function __construct(
        public string $system,
        public string $user,
        public array $tools = [],
        public ?array $outputSchema = null,
        public string $model = '',
        public string $effort = '',
        public array $fallbackModels = [],
        public int $maxOutputTokens = 16000,
        public int $maxInputTokens = 50000,
        public int $maxToolCalls = 10,
        public float $maxCost = 0.0,
        public int $timeout = 120,
        public array $attachments = [],
        public array $history = [],
    ) {
    }
}
