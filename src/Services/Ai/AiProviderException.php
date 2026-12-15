<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * The service of the AI could not be used. The reason is one of the constants (for the record of
 * the run and the words of the screens); the message never has the key.
 */
class AiProviderException extends \RuntimeException
{
    /** The package of the provider is not installed (composer require anthropic-ai/sdk). */
    public const NOT_INSTALLED = 'not_installed';
    /** No key: neither on the server (.env, ServerSecrets) nor saved on the screen. */
    public const NO_KEY = 'no_key';
    /** The provider named in the settings is not known. */
    public const UNKNOWN_PROVIDER = 'unknown_provider';
    /** The service did not answer in time. */
    public const TIMEOUT = 'timeout';
    /** The service could not be reached. */
    public const CONNECTION = 'connection';
    /** The key was refused. */
    public const AUTH = 'auth';
    /** Too many requests (after the retries). */
    public const RATE_LIMIT = 'rate_limit';
    /** The service is overloaded or has a server error (5xx, after the retries). */
    public const UNAVAILABLE = 'unavailable';

    /** The reasons for which another model may be tried (the service, not the request, is the cause). */
    public const AVAILABILITY = [self::TIMEOUT, self::CONNECTION, self::RATE_LIMIT, self::UNAVAILABLE];
    /** The address of the service may not be used (AiEndpoint: the metadata of a cloud, link-local, http to a public host...). */
    public const BLOCKED_URL = 'blocked_url';

    /** The service answered with a redirect: never followed (it could lead to another host). */
    public const REDIRECT = 'redirect';

    /** Another error of the service (as a request it refused). */
    public const API = 'api';

    /**
     * Whether the request had left for the service when it failed (no answer in time, an error the
     * service answered): the service may count it, so the limits of the month count it too. False
     * when nothing was sent (no key, an address refused, not reached).
     */
    public bool $sent = false;

    /**
     * What the run had used when it failed: the tokens of the turns the service answered before
     * (a run with tools fails after some turns), its tool calls, the model and the ids of the
     * requests answered. Null: nothing answered before.
     */
    public ?AiUsage $usage = null;
    public int $toolCalls = 0;
    public string $model = '';
    /** @var string[] */
    public array $requestIds = [];

    public function __construct(public string $reason, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message === '' ? $reason : $message, 0, $previous);
    }

    /**
     * The same error, said as one of a request that had left for the service (or not).
     *
     * @return $this
     */
    public function asSent(bool $sent = true): self
    {
        $this->sent = $sent;
        return $this;
    }

    /**
     * The same error, with what the run had used before it (turns already answered: the request
     * had left).
     *
     * @param string[] $requestIds
     * @return $this
     */
    public function withUsage(AiUsage $usage, int $toolCalls = 0, string $model = '', array $requestIds = []): self
    {
        if ($usage->totalInputTokens() + $usage->outputTokens <= 0 && $toolCalls <= 0 && count($requestIds) === 0) {
            return $this;
        }
        $this->usage = $usage;
        $this->toolCalls = $toolCalls;
        $this->model = $model;
        $this->requestIds = array_values($requestIds);
        $this->sent = true;
        return $this;
    }
}
