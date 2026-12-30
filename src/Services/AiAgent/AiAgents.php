<?php

namespace Exceedone\Exment\Services\AiAgent;

use Exceedone\Exment\Jobs\AiAgentRunJob;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Features;

/**
 * The entry of the AI agents (ISS03067): ask an AI agent to work on a row. A plugin calls it (as
 * the support desk: a draft of the reply of a ticket); the step of a workflow will call it too.
 *
 *     $run = AiAgents::request($ticket, $agentUserId, \Exment::user(), [
 *         'source' => AiAgentRun::SOURCE_PLUGIN,
 *         'source_name' => 'exment_support_desk',
 *         'instruction' => 'Write a draft of the reply ...',
 *     ]);
 *
 * The run is kept (ai_agent_runs) and put in the queue (AiAgentRunJob); the job reads, asks the
 * AI and keeps what happened (AiAgentRunner). Nothing is asked when the feature is off, when the
 * user is not of an AI agent, or while another run works on the row. Past the monthly cost limit
 * of the site the run is kept as failed and not queued: the work stays with a person.
 *
 * A plugin names the AI worker the administrators made (BYO AI) with requestOf(): its id or its
 * name. The run waits for the AI of a person (MCP) or is queued (the server) as the AI worker
 * says. After the AI wrote, the event AiAgentWritten and the event plugins "After the AI wrote"
 * are called. In the tests of a plugin, AiAgentFake::complete() does the work of the AI.
 */
class AiAgents
{
    public const FEATURE = Features::AI_AGENT;

    /** The longest instruction of a run (the description of the work). */
    public const INSTRUCTION_LENGTH = 4000;

    /** The reason of a run not queued: the monthly cost limit of the site is reached (of the person: AiCostLimits::MONTHLY_LIMIT_USER). */
    public const MONTHLY_LIMIT = \Exceedone\Exment\Services\Ai\AiCostLimits::MONTHLY_LIMIT;

    /**
     * Whether the AI agents are used on the site.
     */
    public static function enabled(): bool
    {
        return Features::enabled(static::FEATURE);
    }

    /**
     * Ask an AI agent to work on a row.
     *
     * @param CustomValue $record the row
     * @param int $agentUserId the user of the AI agent (AiAgentUsers; its base user id)
     * @param LoginUser|int|null $requestedBy who asks (a login or a base user id); null: nobody (a mail made the row)
     * @param array<string, mixed> $options source (plugin by default), source_name, instruction, ai_agent_id, workflow_action_id, workflow_value_id, mode (mcp or server; by default that of the AI worker, else server),
     *   columns (the names of the columns the AI may write; none by default), comment (whether the AI may write one comment; no by default),
     *   children (the child tables the AI may add rows to under the row, as drafts: table name => the names of the columns; those of the AI worker by default)
     * @throws AiAgentException
     */
    public static function request(CustomValue $record, int $agentUserId, $requestedBy = null, array $options = []): AiAgentRun
    {
        if (!static::enabled()) {
            throw new AiAgentException(AiAgentException::FEATURE_OFF, 'The AI agents are not used on this site.');
        }
        if (!isset($record->id) || !$record->exists) {
            throw new AiAgentException(AiAgentException::NO_RECORD, 'The row is not saved.');
        }
        if (\Exceedone\Exment\Services\Ai\AiDataFilter::tableHidden($record->custom_table)) {
            throw new AiAgentException(AiAgentException::TABLE_HIDDEN, 'The table is not open to AI.');
        }
        if (!AiAgentUsers::isUser($agentUserId)) {
            throw new AiAgentException(AiAgentException::NOT_AGENT_USER, 'The user is not of an AI agent.');
        }
        // stopped by an administrator: the site, or the AI worker (BYO AI)
        if (\Exceedone\Exment\Services\Ai\AiGuard::siteStopped() !== null) {
            throw new AiAgentException(AiAgentException::STOPPED, 'An administrator stopped the AI on this site.');
        }
        $setting = \Exceedone\Exment\Model\AiAgent::ofUser($agentUserId);
        if (isset($setting) && $setting->isStopped()) {
            throw new AiAgentException(AiAgentException::STOPPED, 'An administrator stopped the AI worker.');
        }
        $instruction = trim(strval($options['instruction'] ?? ''));
        if (mb_strlen($instruction) > static::INSTRUCTION_LENGTH) {
            throw new AiAgentException(AiAgentException::INSTRUCTION_TOO_LONG, 'The instruction is longer than ' . static::INSTRUCTION_LENGTH . ' characters.');
        }
        $tableName = strval($record->custom_table_name);
        if (AiAgentRun::busy($tableName, intval($record->id))) {
            throw new AiAgentException(AiAgentException::BUSY, 'An AI agent already works on the row.');
        }

        $requestedUserId = $requestedBy instanceof LoginUser ? intval($requestedBy->base_user_id) : (is_numeric($requestedBy) ? intval($requestedBy) : null);

        // the settings of the AI worker of the user (BYO AI): how it works, its instruction first,
        // what it writes on this table; what the caller gives is taken over them
        $mode = strval($options['mode'] ?? ($setting->mode ?? AiAgentRun::MODE_SERVER));
        if (!in_array($mode, AiAgentRun::MODES, true)) {
            $mode = AiAgentRun::MODE_SERVER;
        }
        $rules = isset($setting) ? $setting->rulesFor($tableName) : ['columns' => [], 'comment' => false, 'children' => []];
        // the child tables it may add rows to (table name => columns): only the children of the table
        if (array_key_exists('children', $options)) {
            $rules['children'] = array_filter((array)$options['children'], fn ($columns, $childName) => is_string($childName) && AiAgentChildren::isChildTable($tableName, $childName), ARRAY_FILTER_USE_BOTH);
        }
        if (array_key_exists('columns', $options)) {
            $rules['columns'] = (array)$options['columns'];
        }
        if (array_key_exists('comment', $options)) {
            $rules['comment'] = boolval($options['comment']);
        }
        // opened to AI to be read only: nothing of the work could be written
        if (AiAgentRun::readOnlyRules($tableName, $rules)) {
            throw new AiAgentException(AiAgentException::TABLE_READ_ONLY, 'The table is opened to AI to be read only.');
        }
        $base = isset($setting) ? trim(strval($setting->instruction)) : '';
        $instruction = trim($base . ($base !== '' && $instruction !== '' ? "\n\n" : '') . $instruction);

        $run = AiAgentRun::start([
            'source' => strval($options['source'] ?? AiAgentRun::SOURCE_PLUGIN),
            'source_name' => isset($options['source_name']) ? mb_substr(strval($options['source_name']), 0, 100) : null,
            'ai_agent_id' => isset($options['ai_agent_id']) ? intval($options['ai_agent_id']) : ($setting->id ?? null),
            'workflow_action_id' => isset($options['workflow_action_id']) ? intval($options['workflow_action_id']) : null,
            'workflow_value_id' => isset($options['workflow_value_id']) ? intval($options['workflow_value_id']) : null,
            'table_name' => $tableName,
            'record_id' => intval($record->id),
            'requested_user_id' => $requestedUserId,
            'agent_user_id' => $agentUserId,
            'instruction' => $instruction === '' ? null : $instruction,
            'mode' => $mode,
            'write_rules' => $rules,
        ]);

        // the AI of a person takes it through MCP: it waits, nothing is queued and nothing is paid here
        if ($mode === AiAgentRun::MODE_MCP) {
            return $run;
        }

        // the monthly limits of the cost of AI (of the site, of the person who asked: AiCostLimits)
        $refusal = \Exceedone\Exment\Services\Ai\AiCostLimits::refusal($requestedUserId);
        if (!is_null($refusal)) {
            $run->markFailed($refusal, 'The monthly cost limit of AI is reached.');
            return $run;
        }

        // after the transaction of the caller (the row saved with it); without a worker, after the answer
        AiAgentRunJob::start($run->id);
        return $run;
    }

    /**
     * Ask an AI worker (BYO AI) to work on a row: by its id or its name (the first active one of
     * the name). Its settings are used: how it works, its instruction (the one given comes after),
     * the columns it writes on the table of the row, whether a comment.
     *
     * @param int|string $agent the id or the name of the AI worker
     * @param LoginUser|int|null $requestedBy
     * @param array<string, mixed> $options as request()
     * @throws AiAgentException
     */
    public static function requestOf(CustomValue $record, $agent, $requestedBy = null, array $options = []): AiAgentRun
    {
        if (!static::enabled()) {
            throw new AiAgentException(AiAgentException::FEATURE_OFF, 'The AI agents are not used on this site.');
        }
        $setting = \Exceedone\Exment\Model\AiAgent::findActive($agent);
        if (!isset($setting)) {
            throw new AiAgentException(AiAgentException::NO_AI_WORKER, 'No active AI worker: ' . mb_substr(strval($agent), 0, 100));
        }
        return static::request($record, intval($setting->agent_user_id), $requestedBy, ['ai_agent_id' => intval($setting->id)] + $options);
    }

    /**
     * Whether the cost of AI of this month (the AI workers, AI-OCR, the chatbot) reached the
     * monthly limit of the site (AiCostLimits: the screen, .env, else the default; 0: no limit).
     */
    public static function monthlyLimitReached(): bool
    {
        return \Exceedone\Exment\Services\Ai\AiCostLimits::refusal(null) === \Exceedone\Exment\Services\Ai\AiCostLimits::MONTHLY_LIMIT;
    }
}
