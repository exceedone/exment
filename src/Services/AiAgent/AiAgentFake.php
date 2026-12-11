<?php

namespace Exceedone\Exment\Services\AiAgent;

use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\LoginUser;

/**
 * The work of an AI done without an AI (BYO AI, ISS03067): for the tests of a plugin, and to try a
 * flow on a test site. The plan given goes through the same check and writing as the plan of an
 * AI (AiAgentPlans): as the user of the AI worker, marked "ai", the events after the writing.
 *
 *     $run = AiAgents::requestOf($ticket, 'Support reply draft');
 *     AiAgentFake::complete($run, ['values' => ['ai_reply_draft' => 'Thank you ...'], 'comment' => 'Summary ...']);
 */
class AiAgentFake
{
    /**
     * Check the plan on the row as the AI would give it, keep it and write it.
     *
     * @param array<string, mixed> $proposal values (column => value, or a list of {column, value}), comment, summary, notes, references
     * @return array{written: array<int, string>, comment_id: int|null}
     * @throws AiPlanException
     */
    public static function complete(AiAgentRun $run, array $proposal): array
    {
        $agent = LoginUser::query()->where('base_user_id', intval($run->agent_user_id))->orderBy('id')->first();
        if (!$agent instanceof LoginUser) {
            throw new AiPlanException(['The AI agent has no user.']);
        }
        AiAgentRunner::actingAs($agent, function () use ($run, $proposal) {
            $record = AiAgentRunner::record($run);
            if (!isset($record)) {
                throw new AiPlanException(['No such row, or the AI agent may not read it.'], 'no_permission');
            }
            $plan = AiAgentPlans::check($run, $record, $proposal + ['updated_at' => $record->updated_at?->format('Y-m-d H:i:s')]);
            AiAgentPlans::keep($run, $plan);
        });
        return AiAgentPlans::write($run->refresh(), $agent);
    }
}
