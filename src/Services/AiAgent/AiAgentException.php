<?php

namespace Exceedone\Exment\Services\AiAgent;

/**
 * An AI agent cannot be asked now (AiAgents::request). The reason is one of the constants.
 */
class AiAgentException extends \RuntimeException
{
    /** The feature "AI agents" is not used on the site. */
    public const FEATURE_OFF = 'feature_off';
    /** The user given is not a user of an AI agent. */
    public const NOT_AGENT_USER = 'not_agent_user';
    /** An AI agent already works on the row. */
    public const BUSY = 'busy';
    /** The instruction is longer than AiAgents::INSTRUCTION_LENGTH. */
    public const INSTRUCTION_TOO_LONG = 'instruction_too_long';
    /** The row is not saved yet. */
    public const NO_RECORD = 'no_record';
    /** The table of the row is not opened to AI (BYO AI). */
    public const TABLE_HIDDEN = 'table_hidden';
    /** Nothing may be written: the tables are opened to AI to be read only. */
    public const TABLE_READ_ONLY = 'table_read_only';
    /** No active AI worker of that id or name (AiAgents::requestOf). */
    public const NO_AI_WORKER = 'no_ai_worker';
    /** An administrator stopped BYO AI on the site, or the AI worker (Services\Ai\AiGuard). */
    public const STOPPED = 'stopped';

    public function __construct(public string $reason, string $message = '')
    {
        parent::__construct($message === '' ? $reason : $message);
    }
}
