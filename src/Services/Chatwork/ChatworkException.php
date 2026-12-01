<?php

namespace Exceedone\Exment\Services\Chatwork;

/**
 * A message to Chatwork not sent. Its message has no secret.
 *
 * $retry: whether trying again may help (an error of the server, a time out, too many requests);
 * $waitSeconds: how long Chatwork asked to wait (429, from x-ratelimit-reset), null when it did not.
 */
class ChatworkException extends \RuntimeException
{
    public function __construct(string $message, public bool $retry = true, public ?int $waitSeconds = null)
    {
        parent::__construct($message);
    }
}
