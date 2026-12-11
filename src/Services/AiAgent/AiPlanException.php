<?php

namespace Exceedone\Exment\Services\AiAgent;

/**
 * A plan of an AI agent that is not written (AiAgentPlans): what is wrong with it, one line each,
 * for the AI to correct it (MCP) or for the person the work goes back to (the server).
 */
class AiPlanException extends \RuntimeException
{
    /**
     * @param array<int, string> $errors
     */
    public function __construct(public array $errors, public string $reason = 'plan_invalid')
    {
        parent::__construct(implode("\n", $errors));
    }
}
