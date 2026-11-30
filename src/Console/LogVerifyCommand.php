<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\LogManagement\LogChain;
use Illuminate\Console\Command;

/**
 * The chain of the logs (ISS00150, stage 2): check the chains (every night, or by hand). Exit 1
 * when a row was changed or deleted, or the chain itself was changed.
 */
class LogVerifyCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:log-verify';

    /**
     * @var string
     */
    protected $description = 'Check the chain of the logs: rows changed or deleted, the chain changed.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        if (!LogChain::enabled() || !LogChain::hasKey()) {
            $this->warn('off, or no key (EXMENT_LOG_INTEGRITY_KEYS)');
            return 0;
        }
        $kept = LogChain::runVerify();
        foreach ($kept['tables'] as $table => $r) {
            $this->line(sprintf('%s: checked %d, changed %d, deleted %d, chain %d, old key needed %d, not chained %d, end cut %s, %s',
                $table, $r['checked'], $r['n_changed'], $r['n_deleted'], $r['n_broken'], $r['n_no_key'], $r['n_unchained'],
                $r['cut_end'] ? 'yes' : 'no', $r['complete'] ? 'all read' : 'partway, ' . $r['left'] . ' left (the next run goes on)'));
        }
        return LogChain::clean($kept['tables']) ? 0 : 1;
    }
}
