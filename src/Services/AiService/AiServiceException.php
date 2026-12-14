<?php

namespace Exceedone\Exment\Services\AiService;

/**
 * An answer of the AI service that is not a result (ISS03119): the error_code of the service, or
 * "unreachable" (no answer, or a 5xx), "not_configured" (no key or no host), "bad_response".
 * Never has the key in it.
 */
class AiServiceException extends \RuntimeException
{
    /** The codes of the service (the contract of exments.com). */
    public const INVALID_TOKEN = 'invalid_token';
    /** 403: the token lacks the ability needed (ai:call; access:api on the SaaS): as invalid_token */
    public const MISSING_ABILITY = 'missing_ability';
    public const NO_SUBSCRIPTION = 'no_subscription';
    public const FEATURE_NOT_IN_PLAN = 'feature_not_in_plan';
    public const SITE_INACTIVE = 'site_inactive';
    public const INSUFFICIENT_CREDITS = 'insufficient_credits';
    public const RATE_LIMITED = 'rate_limited';
    public const EXPIRED = 'expired';
    /** 404: a request the service does not know (or of another site); kept 24 hours, then expired */
    public const NOT_FOUND = 'not_found';

    /** The codes of the site. */
    public const UNREACHABLE = 'unreachable';
    public const NOT_CONFIGURED = 'not_configured';
    public const BAD_RESPONSE = 'bad_response';
    /** The feature "exments.com AI connection" is off: nothing is sent. */
    public const DISABLED = 'disabled';

    public const SERVICE_CODES = [
        self::INVALID_TOKEN, self::MISSING_ABILITY, self::NO_SUBSCRIPTION, self::FEATURE_NOT_IN_PLAN, self::SITE_INACTIVE,
        self::INSUFFICIENT_CREDITS, self::RATE_LIMITED, self::EXPIRED, self::NOT_FOUND,
    ];

    public const CODES = [
        self::INVALID_TOKEN, self::MISSING_ABILITY, self::NO_SUBSCRIPTION, self::FEATURE_NOT_IN_PLAN, self::SITE_INACTIVE,
        self::INSUFFICIENT_CREDITS, self::RATE_LIMITED, self::EXPIRED, self::NOT_FOUND,
        self::UNREACHABLE, self::NOT_CONFIGURED, self::BAD_RESPONSE, self::DISABLED,
    ];

    /** The token is not taken (wrong, revoked, or without the ability): the administrators are told. */
    public const TOKEN_REJECTED = [self::INVALID_TOKEN, self::MISSING_ABILITY];

    public function tokenRejected(): bool
    {
        return in_array($this->errorCode, static::TOKEN_REJECTED, true);
    }

    /** Tried again on the next poll: the request stays pending (until it expires). */
    public const RETRYABLE = [self::RATE_LIMITED, self::UNREACHABLE];

    public function __construct(
        public string $errorCode,
        public int $status = 0,
        public ?int $retryAfter = null,
        string $message = '',
        public ?string $buyUrl = null
    ) {
        parent::__construct($message !== '' ? $message : $errorCode);
    }

    public function retryable(): bool
    {
        return in_array($this->errorCode, static::RETRYABLE, true);
    }

    /**
     * The text for the people of the site, in their language.
     */
    public function text(): string
    {
        return static::textOf($this->errorCode);
    }

    public static function textOf(string $code): string
    {
        $code = in_array($code, static::CODES, true) ? $code : static::BAD_RESPONSE;
        return strval(exmtrans('ai_service.errors.' . $code));
    }

    /**
     * The code of an answer of the service: its error_code when it is one of the contract, else
     * from the HTTP status. A 404 of a request (GET /api/ai/requests/{id}): kept 24 hours by the
     * service, then expired; a 404 of anything else: not the service (a wrong host).
     */
    public static function codeOf(int $status, mixed $errorCode, bool $request = false): string
    {
        // an error_code of the contract in the body always wins over the status
        $errorCode = is_string($errorCode) ? $errorCode : '';
        if (in_array($errorCode, static::SERVICE_CODES, true)) {
            return $errorCode;
        }
        if ($status >= 500) {
            return static::UNREACHABLE;
        }
        return match (true) {
            $status === 401 => static::INVALID_TOKEN,
            $status === 403 => static::NO_SUBSCRIPTION,
            $status === 404 => $request ? static::EXPIRED : static::BAD_RESPONSE,
            $status === 429 => static::RATE_LIMITED,
            default => static::BAD_RESPONSE,
        };
    }
}
