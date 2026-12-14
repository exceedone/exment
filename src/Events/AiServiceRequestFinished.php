<?php

namespace Exceedone\Exment\Events;

use Exceedone\Exment\Model\AiServiceRequest;

/**
 * A request to the AI of exments.com (ISS03119) is completed or failed, by the polling or by a
 * callback (the same handler): $request->status, $request->output(), $request->error_code. The
 * features that use the AI of exments.com listen with Event::listen(AiServiceRequestFinished::class, ...).
 */
class AiServiceRequestFinished
{
    public function __construct(public AiServiceRequest $request)
    {
    }
}
