<?php

namespace Exceedone\Exment\Tests\Support;

use Exceedone\Exment\Jobs\JobTrait;
use Illuminate\Contracts\Queue\ShouldQueue;

/** One queued job that reads and saves many records itself (StorageLongProcessTest). */
class LongJob implements ShouldQueue
{
    use JobTrait;

    /** @var \Closure(): array<string, mixed> */
    public static $work;
    /** @var array<string, mixed> */
    public static $did = [];

    public function handle(): void
    {
        \Exceedone\Exment\Model\System::clearRequestSession(); // as a worker does before a job
        self::$did = (self::$work)();
    }
}
