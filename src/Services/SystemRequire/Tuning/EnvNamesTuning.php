<?php

namespace Exceedone\Exment\Services\SystemRequire\Tuning;

use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Services\EnvNames;

/**
 * A name of .env that the configuration of the site does not use (CACHE_STORE / CACHE_DRIVER and the
 * like): the line has no effect (EnvNames).
 */
class EnvNamesTuning extends TuningBase
{
    /** @var array<int, string>|null */
    protected $messages;

    protected function key(): string
    {
        return 'env_names';
    }

    /**
     * @return array<int, string>
     */
    protected function messages(): array
    {
        if ($this->messages === null) {
            try {
                $this->messages = EnvNames::messages();
            } catch (\Throwable $e) {
                $this->messages = [];
            }
        }
        return $this->messages;
    }

    public function checkResult(): string
    {
        return count($this->messages()) > 0 ? SystemRequireResult::WARNING : SystemRequireResult::OK;
    }

    protected function getMessageWarning(): ?string
    {
        return implode("\n", $this->messages());
    }
}
