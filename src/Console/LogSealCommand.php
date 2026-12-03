<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\LogManagement\LogChain;
use Illuminate\Console\Command;

/**
 * The chain of the logs (ISS00150, stage 2): seal the new rows of the logs (and send them where
 * the server says). Every few minutes; nothing while the feature is off or without a key.
 */
class LogSealCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:log-seal';

    /**
     * @var string
     */
    protected $description = 'Seal the new rows of the logs into the chain, so that a change or a deletion is found.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        if (!LogChain::hasKey()) {
            $this->warn('no key (EXMENT_LOG_INTEGRITY_KEYS): nothing sealed');
            return 0;
        }
        foreach (LogChain::seal() as $table => $count) {
            $this->info($table . ': ' . $count);
        }
        return 0;
    }
}
