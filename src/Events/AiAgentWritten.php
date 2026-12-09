<?php

namespace Exceedone\Exment\Events;

use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;

/**
 * An AI worker wrote its plan on a row (BYO AI, ISS03067): the columns written and the comment are
 * on the run ($run->planArray(), $run->comment_id). A plugin or an application listens with
 * Event::listen(AiAgentWritten::class, ...); the event plugins of the table with the trigger
 * "After the AI wrote" are called too (their $ai_agent_run). Nothing is sent from here: a person
 * checks what the AI wrote.
 */
class AiAgentWritten
{
    public CustomTable $custom_table;

    /**
     * @param array<int, string> $columns the columns written
     */
    public function __construct(public CustomValue $custom_value, public AiAgentRun $run, public array $columns, public ?int $comment_id)
    {
        $this->custom_table = $custom_value->custom_table;
    }
}
