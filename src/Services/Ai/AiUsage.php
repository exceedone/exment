<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * The tokens a run of an AI used (all its turns together), as the service counts them.
 */
class AiUsage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
    ) {
    }

    public function plus(AiUsage $other): self
    {
        return new self(
            $this->inputTokens + $other->inputTokens,
            $this->outputTokens + $other->outputTokens,
            $this->cacheReadTokens + $other->cacheReadTokens,
            $this->cacheWriteTokens + $other->cacheWriteTokens,
        );
    }

    /**
     * All the input (also what was read from the cache of the prompt or written to it).
     */
    public function totalInputTokens(): int
    {
        return $this->inputTokens + $this->cacheReadTokens + $this->cacheWriteTokens;
    }

    /**
     * @return array{input_tokens: int, output_tokens: int, cache_read_tokens: int, cache_write_tokens: int}
     */
    public function toArray(): array
    {
        return [
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'cache_read_tokens' => $this->cacheReadTokens,
            'cache_write_tokens' => $this->cacheWriteTokens,
        ];
    }
}
