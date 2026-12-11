<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * A service of an AI (a large language model) that Exment calls itself (ISS03067, AI agents): the
 * system instruction, the request of the user, the tools it may call to read, and the form of its
 * last answer go in; the answer and how much it used come out.
 *
 * The provider runs the turns with the tools: when the model asks for a tool, $runTool is called
 * with the name and the input of the call, and what it returns is given back to the model. The
 * limits of the request (the tool calls, the input tokens, the cost) end the run before the model
 * finishes (AiResponse::STATUS_LIMIT).
 *
 * An implementation never writes anything in Exment: what the answer says is checked and written
 * by its caller.
 */
interface AiProvider
{
    /**
     * The name of the provider (as config exment.ai_agent.provider names it).
     */
    public function name(): string;

    /**
     * Run the request.
     *
     * @param (callable(string, array<string, mixed>): string)|null $runTool the tools: name, input => the result (text)
     * @throws AiProviderException the service could not be used (no key, not reached, an error of the service)
     */
    public function run(AiRequest $request, ?callable $runTool = null): AiResponse;
}
