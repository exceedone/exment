<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * What a run of an AI gave (AiProvider::run). Only STATUS_OK has an answer to use; every other
 * status gives the work back to a person (nothing is written).
 */
class AiResponse
{
    /** The model finished: text (and data, when a form of the answer was asked). */
    public const STATUS_OK = 'ok';
    /** The model declined (stop_reason refusal): given back to a person, never asked of another model. */
    public const STATUS_REFUSED = 'refused';
    /** A limit of the request was reached (limit: tool_calls, input_tokens, cost). */
    public const STATUS_LIMIT = 'limit';
    /** The answer was cut at the most output tokens. */
    public const STATUS_MAX_TOKENS = 'max_tokens';
    /** The answer is not of the form asked (not JSON, or not an object). */
    public const STATUS_INVALID = 'invalid_output';
    /** The model stopped for another reason (as pause_turn): not finished. */
    public const STATUS_INCOMPLETE = 'incomplete';
    /**
     * Not answered yet: a provider that answers later (AiAsyncProvider) took the request; $ticket
     * names it, and AiAsyncProvider::poll() asks for it again. A provider that answers at once (as
     * AnthropicProvider) never gives it.
     */
    public const STATUS_PENDING = 'pending';

    /**
     * @param array<string, mixed>|null $data the answer decoded (when a form was asked)
     * @param string[] $requestIds the ids of the requests to the service (to ask the service about one)
     * @param string|null $ticket the request taken by a provider that answers later (STATUS_PENDING)
     */
    public function __construct(
        public string $status,
        public string $text = '',
        public ?array $data = null,
        public AiUsage $usage = new AiUsage(),
        public string $model = '',
        public int $toolCalls = 0,
        public ?string $stopReason = null,
        public ?string $limit = null,
        public ?string $refusalCategory = null,
        public array $requestIds = [],
        public ?float $cost = null,
        public ?string $ticket = null,
    ) {
    }

    public function ok(): bool
    {
        return $this->status === static::STATUS_OK;
    }

    public function pending(): bool
    {
        return $this->status === static::STATUS_PENDING;
    }
}
