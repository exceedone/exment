<?php

namespace Exceedone\Exment\Services\AiService;

use Carbon\Carbon;
use Exceedone\Exment\Events\AiServiceRequestFinished;
use Exceedone\Exment\Jobs\AiServicePollJob;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\QueueWorker;

/**
 * The requests to the AI of exments.com waiting for their result (ISS03119): kept in
 * ai_service_requests from the answer of the service (its request_id) until they are completed or
 * failed.
 *
 * - poll: the site asks GET /api/ai/requests/{id}, 5 seconds after the request, then less and less
 *   often (twice as long each time, a minute at most); by the queue when the site has one (a job
 *   for each request), and by the schedule every minute (exment:ai-service-poll) for every site.
 * - push (the service calls the site back) is not offered in 8.0: a site polls (AiService::callback()).
 *   handleCallback() and AiServiceCallbackController are kept for later, not routed.
 *
 * 429 rate_limited and no answer (5xx, unreachable): still pending, asked again on the next poll
 * (not before the Retry-After). insufficient_credits, no_subscription, feature_not_in_plan,
 * site_inactive, expired: failed. 401 invalid_token and 403 missing_ability: failed, and the system administrators are told
 * (once a day at most). A request pending for more than 10 minutes fails as expired.
 */
class AiServiceRequests
{
    /** The minutes a request may wait for its result. */
    public const PENDING_MINUTES = 10;

    /** The seconds before the first poll, and the longest between two. */
    public const FIRST_POLL_SECONDS = 5;
    public const MAX_POLL_SECONDS = 60;

    /** The most requests one run of the schedule asks for. */
    public const POLL_LIMIT = 100;

    /**
     * The class that knows the shape of the results of a feature (its version): action_type => class
     * with versionSupported(array $body): bool.
     */
    public const SHAPES = [
        AiServiceFeatures::OCR => Ocr\OcrMarketShape::class,
        AiServiceFeatures::CHATBOT => Chatbot\ChatbotMarketShape::class,
    ];

    /** @var AiServiceClient|null the client (a test sets it) */
    public static ?AiServiceClient $client = null;

    protected static function client(): AiServiceClient
    {
        return static::$client ?? AiServiceClient::make();
    }

    /**
     * Send a request to the AI service with the token of the site (POST {host}/api/{path}), and
     * keep it to wait for its result: the frame the features of the next stages (OCR, chatbot,
     * assistant, RAG) call. The service answers with a request_id (202 pending); an answer that is
     * already completed or failed is kept as it is.
     *
     * Nothing is sent while the feature is off (disabled). An error of the service is thrown as it
     * is, with its code (insufficient_credits with the page to buy credits, rate_limited with its
     * Retry-After): it is not tried again by itself. A token not taken also tells the system
     * administrators (once a day at most).
     *
     * @param string $actionType the feature (ocr, chatbot, assistant, rag...), kept with the request
     * @param string $path under {host}/api/ (letters, digits, "_", "-", "/" only)
     * @param array<string, mixed> $body
     * @param array<string, string> $headers as X-Idempotency-Key
     * @param array<int, array{name: string, contents: string, filename: string}> $files sent as multipart
     *   with the body as its parts (the OCR: the document); none: JSON
     * @throws AiServiceException
     * @throws \InvalidArgumentException a path that is not one of the service
     */
    public static function submit(string $actionType, string $path, array $body, array $headers = [], ?int $userId = null, array $files = []): AiServiceRequest
    {
        if (!AiService::enabled()) {
            throw new AiServiceException(AiServiceException::DISABLED);
        }
        if (preg_match('#\A[a-z0-9_\-]+(/[a-z0-9_\-]+)*\z#i', $path) !== 1) {
            throw new \InvalidArgumentException('The path of the AI service is not valid.');
        }
        try {
            if (count($files) > 0) {
                $parts = [];
                foreach ($body as $name => $value) {
                    $parts[strval($name)] = is_scalar($value) ? strval($value) : strval(json_encode($value, JSON_UNESCAPED_UNICODE));
                }
                $answer = static::client()->postMultipart($path, $parts, $files, $headers);
            } else {
                $answer = static::client()->post($path, $body, $headers);
            }
        } catch (AiServiceException $e) {
            if ($e->tokenRejected()) {
                static::notifyInvalidToken();
            }
            // the service pushes the results of this site: kept, so the features that wait for a result are not offered
            if ($e->errorCode === AiServiceException::NEEDS_POLL) {
                AiService::rememberSiteCallback(AiService::CALLBACK_PUSH);
            }
            throw $e;
        }
        $requestId = $answer['request_id'] ?? null;
        if (!is_string($requestId) || $requestId === '' || mb_strlen($requestId) > 100) {
            throw new AiServiceException(AiServiceException::BAD_RESPONSE);
        }
        $row = static::track($requestId, $actionType, $userId);
        $status = strval($answer['status'] ?? '');
        if (in_array($status, [AiServiceRequest::COMPLETED, AiServiceRequest::FAILED], true)) {
            return static::apply($row, $answer);
        }
        return $row;
    }

    /**
     * Keep a request the service accepted (its request_id), to wait for its result.
     */
    public static function track(string $requestId, string $actionType = '', ?int $userId = null): AiServiceRequest
    {
        $now = Carbon::now();
        /** @var AiServiceRequest $row */
        $row = AiServiceRequest::query()->firstOrNew(['request_id' => mb_substr($requestId, 0, 100)]);
        $row->fill([
            'action_type' => mb_substr($actionType, 0, 50),
            'status' => AiServiceRequest::PENDING,
            'attempts' => 0,
            'next_poll_at' => $now->copy()->addSeconds(static::FIRST_POLL_SECONDS),
            'expires_at' => $now->copy()->addMinutes(static::PENDING_MINUTES),
            'error_code' => null,
            'error_message' => null,
            'output_data' => null,
            'usage' => null,
            'finished_at' => null,
            'created_user_id' => $userId ?? \Exment::getUserId(),
        ]);
        $row->save();
        if (AiService::callback() === AiService::CALLBACK_POLL && QueueWorker::used()) {
            AiServicePollJob::dispatch($row->id)->delay(static::FIRST_POLL_SECONDS);
        }
        return $row;
    }

    /**
     * The seconds before the next poll after $attempts polls: 5, 10, 20, 40, 60, 60...
     */
    public static function interval(int $attempts): int
    {
        $seconds = static::FIRST_POLL_SECONDS * (2 ** min(10, max(0, $attempts)));
        return intval(min(static::MAX_POLL_SECONDS, $seconds));
    }

    /**
     * Ask the service for the state of a request now, and keep it.
     */
    public static function poll(AiServiceRequest $row): AiServiceRequest
    {
        if (!$row->isOpen()) {
            return $row;
        }
        if (static::expired($row)) {
            return static::finish($row, AiServiceRequest::FAILED, AiServiceException::EXPIRED);
        }
        try {
            $body = static::client()->request($row->request_id);
        } catch (AiServiceException $e) {
            return static::failedPoll($row, $e);
        }
        return static::apply($row, $body);
    }

    /**
     * A poll that did not get the state: tried again (rate_limited, unreachable), or failed.
     */
    protected static function failedPoll(AiServiceRequest $row, AiServiceException $e): AiServiceRequest
    {
        if ($e->retryable()) {
            $row->attempts = $row->attempts + 1;
            $row->next_poll_at = Carbon::now()->addSeconds(max(static::interval($row->attempts), intval($e->retryAfter)));
            $row->error_code = $e->errorCode;
            $row->save();
            return $row;
        }
        $row = static::finish($row, AiServiceRequest::FAILED, $e->errorCode, $e->getMessage() !== $e->errorCode ? $e->getMessage() : null);
        if ($e->tokenRejected()) {
            static::notifyInvalidToken();
        }
        return $row;
    }

    /**
     * The state of a request, from the polling or from a callback (the same body):
     * {request_id, status, action_type, output_data, error, error_code, usage, updated_at}.
     *
     * @param array<string, mixed> $body
     */
    public static function apply(AiServiceRequest $row, array $body): AiServiceRequest
    {
        if (!$row->isOpen()) {
            return $row;
        }
        $status = strval($body['status'] ?? '');
        if (in_array($status, [AiServiceRequest::COMPLETED, AiServiceRequest::FAILED], true)) {
            // what the service counted for it (the credits used, when it says): kept for the send log
            $row->usage = isset($body['usage']) && is_array($body['usage']) ? mb_substr(strval(json_encode($body['usage'])), 0, 2000) : null;
            // a result in a shape this site does not read (a newer version of the feature): not used
            $shape = static::SHAPES[$row->action_type] ?? null;
            if (!is_null($shape) && !$shape::versionSupported($body)) {
                return static::finish($row, AiServiceRequest::FAILED, AiServiceException::UNSUPPORTED_VERSION);
            }
        }
        if ($status === AiServiceRequest::COMPLETED) {
            $row->setOutput($body['output_data'] ?? null);
            return static::finish($row, AiServiceRequest::COMPLETED, null);
        }
        if ($status === AiServiceRequest::FAILED) {
            // the code: its error_code, else the code of its "error" ({code, message}, or a code)
            $code = AiServiceException::resultCode($body);
            $error = is_string($body['error'] ?? null) ? strval($body['error']) : (is_string($body['error']['message'] ?? null) ? strval($body['error']['message']) : null);
            $row = static::finish($row, AiServiceRequest::FAILED, $code, $error);
            if (in_array($code, AiServiceException::TOKEN_REJECTED, true)) {
                static::notifyInvalidToken();
            }
            return $row;
        }
        // pending or processing: asked again later, unless it waited too long
        if (static::expired($row)) {
            return static::finish($row, AiServiceRequest::FAILED, AiServiceException::EXPIRED);
        }
        $row->status = $status === AiServiceRequest::PROCESSING ? AiServiceRequest::PROCESSING : AiServiceRequest::PENDING;
        $row->attempts = $row->attempts + 1;
        $row->next_poll_at = Carbon::now()->addSeconds(static::interval($row->attempts));
        $row->error_code = null;
        $row->save();
        return $row;
    }

    /**
     * A callback of the service (push): the request of its request_id (null: not one of this site,
     * or not waiting any more).
     *
     * @param array<string, mixed> $body
     */
    public static function handleCallback(array $body): ?AiServiceRequest
    {
        $requestId = $body['request_id'] ?? null;
        if (!is_string($requestId) || $requestId === '') {
            return null;
        }
        /** @var AiServiceRequest|null $row */
        $row = AiServiceRequest::query()->where('request_id', $requestId)->first();
        if (is_null($row)) {
            return null;
        }
        return static::apply($row, $body);
    }

    protected static function expired(AiServiceRequest $row): bool
    {
        return isset($row->expires_at) && Carbon::now()->greaterThanOrEqualTo($row->expires_at);
    }

    protected static function finish(AiServiceRequest $row, string $status, ?string $errorCode, ?string $error = null): AiServiceRequest
    {
        $row->status = $status;
        $row->error_code = $errorCode;
        $row->error_message = is_null($error) ? null : mb_substr($error, 0, AiServiceRequest::ERROR_LENGTH);
        $row->next_poll_at = null;
        $row->finished_at = Carbon::now();
        $row->save();
        event(new AiServiceRequestFinished($row));
        return $row;
    }

    /**
     * Whether a request waits for a poll (the schedule runs only then).
     */
    public static function hasOpen(): bool
    {
        try {
            return AiServiceRequest::tableExists() && AiServiceRequest::query()->whereIn('status', AiServiceRequest::OPEN)->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Poll the requests whose time came, and fail those that waited too long (the schedule).
     *
     * @return int the requests polled or expired
     */
    public static function pollDue(): int
    {
        if (!AiService::enabled() || !AiServiceRequest::tableExists()) {
            return 0;
        }
        $now = Carbon::now();
        $rows = AiServiceRequest::query()
            ->whereIn('status', AiServiceRequest::OPEN)
            ->where(function ($query) use ($now) {
                $query->whereNull('next_poll_at')->orWhere('next_poll_at', '<=', $now)->orWhere('expires_at', '<=', $now);
            })
            ->orderBy('id')
            ->limit(static::POLL_LIMIT)
            ->get();
        $count = 0;
        foreach ($rows as $row) {
            /** @var AiServiceRequest $row */
            static::poll($row);
            $count++;
        }
        return $count;
    }

    /**
     * Tell the system administrators that the service does not take the token of the site (once a
     * day at most).
     *
     * @return bool whether they were told now
     */
    public static function notifyInvalidToken(): bool
    {
        $now = Carbon::now();
        $last = System::ai_service_token_notice_at();
        if (!is_null($last) && Carbon::parse($last)->greaterThan($now->copy()->subDay())) {
            return false;
        }
        System::ai_service_token_notice_at($now->format('Y-m-d H:i:s'));
        System::clearCache();
        $subject = strval(exmtrans('ai_service.notice_subject'));
        $body = strval(exmtrans('ai_service.notice_body', ['url' => admin_url('ai_service')]));
        foreach (\Exceedone\Exment\Services\PluginDistribution\AdminNotices::administrators() as $user) {
            try {
                $navbar = new \Exceedone\Exment\Model\NotifyNavbar();
                $navbar->fill(['notify_id' => 0, 'target_user_id' => $user->id, 'notify_subject' => mb_substr($subject, 0, 200), 'notify_body' => mb_substr($body, 0, 2000), 'trigger_user_id' => null]);
                $navbar->save();
            } catch (\Throwable $e) {
                \Log::warning('[AiService] the notice to the administrators: ' . get_class($e));
            }
        }
        return true;
    }
}
