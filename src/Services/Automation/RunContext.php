<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Model\CustomValue;

/**
 * What one run of a flow knows: the record of the trigger and what each action gave.
 */
class RunContext
{
    /** @var array<int, array<string, mixed>> what each action gave, from 1 */
    protected array $results = [];

    public function __construct(public ?CustomValue $record = null, public string $event = '')
    {
    }

    /** @param array<string, mixed> $result */
    public function add(int $index, array $result): void
    {
        $this->results[$index] = $result;
    }

    /** @return array<string, mixed>|null */
    public function result(int $index): ?array
    {
        return $this->results[$index] ?? null;
    }

    /** @return array<string, mixed>|null what the last action gave */
    public function previous(): ?array
    {
        if (count($this->results) === 0) {
            return null;
        }
        return $this->results[max(array_keys($this->results))];
    }
}
