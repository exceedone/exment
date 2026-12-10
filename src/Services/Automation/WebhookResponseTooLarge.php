<?php

namespace Exceedone\Exment\Services\Automation;

/**
 * Thrown by the limits of WebhookSender (the "progress" and "on_headers" options) to stop reading
 * an answer longer than WebhookSender::MAX_RESPONSE.
 */
class WebhookResponseTooLarge extends \RuntimeException
{
}
