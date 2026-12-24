<?php

namespace Exceedone\Exment\Services\AiFeatures;

use Carbon\Carbon;
use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Services\Ai\AiAsyncProvider;
use Exceedone\Exment\Services\Ai\AiCostLimits;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiProvider;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiRequest;
use Exceedone\Exment\Services\Ai\AiResponse;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\Ai\AiUsage;
use Illuminate\Support\Str;

/**
 * How a feature of AI (AI-OCR, the chatbot, ISS03119) calls an AI: one way for every feature, the
 * same path as the AI agents (AiProviders::make(): the provider of the settings, its key, timeout,
 * retries and limits). A feature builds its AiRequest (masked before), and gets back its request
 * kept in the send log (Model\AiFeatureRequest):
 *
 * - completed: the answer kept encrypted (what $keep makes of it; null: not usable, failed) until
 *   the person takes it (take())
 * - failed: the reason (error_code: a reason of AiProviderException, "daily_limit", "expired")
 * - processing: a provider that answers later (AiAsyncProvider) took it; check() asks again
 *
 * The feature never names a provider: another provider (as one calling the AI of exments.com, which
 * may answer later) is added in AiProviders::make() with the capabilities it has (AiReadsDocuments,
 * AiAsyncProvider), and every feature uses it as it is.
 *
 * Every call is counted in the data given to AI of BYO AI (AiSent) and stopped by its daily limits
 * (AiGuard), and by the monthly limits of the cost (AiCostLimits: of the site, of the person; the
 * caps of one request of the screen). A request that failed after it had left for the AI is counted
 * too (as one request, no tokens); one never sent is not. Never kept: what was sent.
 */
class AiFeatureCall
{
    /** How long a request may wait for its answer. */
    public const EXPIRES_MINUTES = 10;

    /** The error codes of the features themselves (the others: the reasons of AiProviderException). */
    public const DAILY_LIMIT = 'daily_limit';
    public const EXPIRED = 'expired';
    public const NOT_READ = 'not_read';

    /**
     * Whether an AI can be called now: the site not stopped by the guard of BYO AI, the provider of
     * the settings known and allowed, and its key (when it needs one: not a local LLM).
     */
    public static function ready(): bool
    {
        if (!is_null(AiGuard::siteStopped())) {
            return false;
        }
        $provider = static::provider();
        if (is_null($provider) || !AiGuard::providerAllowed($provider->name())) {
            return false;
        }
        return AiProviders::ready($provider->name());
    }

    /**
     * The provider of the settings (null: not known).
     */
    public static function provider(?string $name = null): ?AiProvider
    {
        try {
            return AiProviders::make($name);
        } catch (AiProviderException $e) {
            return null;
        }
    }

    /**
     * Give a request to the AI now, and keep it in the send log.
     *
     * @param string $feature the feature (as ByoAiOcr::FEATURE)
     * @param array{target?: string|null, bytes?: int, masked?: int} $log what the send log keeps (never the data)
     * @param callable(AiResponse): mixed $keep what is kept of a completed answer (encrypted)
     */
    public static function start(string $feature, AiRequest $request, array $log, callable $keep): AiFeatureRequest
    {
        // the answers of the requests before, never taken (the browser closed): not kept past their time
        static::purgeExpired();
        $userId = intval(\Exment::getUserId());
        $bytes = max(0, intval($log['bytes'] ?? 0));
        $now = Carbon::now();
        $row = new AiFeatureRequest();
        $row->fill([
            'request_id' => (string)Str::uuid(),
            'feature' => $feature,
            'status' => AiFeatureRequest::PROCESSING,
            'model' => mb_substr($request->model, 0, 100),
            'target' => isset($log['target']) ? mb_substr(strval($log['target']), 0, 100) : null,
            'bytes_sent' => $bytes,
            'masked' => max(0, intval($log['masked'] ?? 0)),
            'created_user_id' => $userId > 0 ? $userId : null,
            'expires_at' => $now->copy()->addMinutes(static::EXPIRES_MINUTES),
        ]);

        $provider = static::provider();
        if (is_null($provider)) {
            $row->bytes_sent = 0;
            return static::fail($row, AiProviderException::UNKNOWN_PROVIDER, 'The AI provider of the settings is not known.');
        }
        $row->provider = $provider->name();
        // the daily limits of the data given to AI (the guard of BYO AI): nothing sent
        $limit = AiGuard::limitReached(null, $userId);
        if (!is_null($limit)) {
            $row->bytes_sent = 0;
            return static::fail($row, static::DAILY_LIMIT, $limit);
        }
        // the monthly limits of the cost (of the site, of the person): nothing sent
        $refusal = AiCostLimits::refusal($userId);
        if (!is_null($refusal)) {
            $row->bytes_sent = 0;
            return static::fail($row, $refusal, 'The monthly limit of the cost of AI is reached.');
        }
        AiCostLimits::cap($request);
        $row->save();

        $client = $row->provider . ' ' . $request->model . ' ' . $feature;
        try {
            $response = $provider->run($request);
        } catch (AiProviderException $e) {
            // what the turns answered before the failure used (none: no tokens known)
            $used = $e->usage ?? new AiUsage();
            AiSent::flush(AiSent::CHANNEL_SERVER, $userId, $client, $bytes, isset($e->usage) ? [
                'input' => $used->totalInputTokens(),
                'output' => $used->outputTokens,
            ] : []);
            if ($e->sent) {
                // the request had left for the AI (no answer in time, an error it answered): the
                // service may count it, so the month counts the request, with the tokens known
                $model = $e->model !== '' ? $e->model : strval($row->model);
                $row->usage = strval(json_encode([
                    'provider' => $row->provider,
                    'model' => $model,
                    'input_tokens' => $used->totalInputTokens(),
                    'output_tokens' => $used->outputTokens,
                    'cost' => AiCostLimits::costOf(AiProviders::cost($model, $used), $model, $used),
                ]));
            }
            $row = static::fail($row, $e->reason, $e->getMessage());
            if ($e->sent) {
                AiCostLimits::afterUse();
            }
            return $row;
        } catch (\Throwable $e) {
            // any other error of the provider: failed (the person sees the reason "api" only; the
            // message is kept in the send log and the log of the server, without a key), never left processing
            AiSent::flush(AiSent::CHANNEL_SERVER, $userId, $client, $bytes);
            $message = get_class($e) . ': ' . AiProviders::withoutKeys($e->getMessage());
            \Log::warning('[Exment] a feature of BYO AI failed: ' . $message);
            return static::fail($row, AiProviderException::API, $message);
        }
        AiSent::flush(AiSent::CHANNEL_SERVER, $userId, $client, $bytes, [
            'input' => $response->usage->totalInputTokens(),
            'output' => $response->usage->outputTokens,
        ]);
        $row = static::apply($row, $response, $keep);
        AiCostLimits::afterUse();
        return $row;
    }

    /**
     * Ask again for a request still processing (a provider that answers later); one that waited too
     * long, or one no provider can answer any more (the process that called it stopped), fails.
     *
     * @param callable(AiResponse): mixed $keep
     */
    public static function check(AiFeatureRequest $row, callable $keep): AiFeatureRequest
    {
        if (!$row->isOpen()) {
            return $row;
        }
        if (isset($row->expires_at) && Carbon::now()->greaterThanOrEqualTo($row->expires_at)) {
            return static::fail($row, static::EXPIRED, 'No answer in time.');
        }
        $provider = static::provider($row->provider);
        if (is_null($row->ticket) || !($provider instanceof AiAsyncProvider)) {
            return static::fail($row, AiProviderException::API, 'The request was cut off.');
        }
        try {
            $response = $provider->poll($row->ticket);
        } catch (AiProviderException $e) {
            return static::fail($row, $e->reason, $e->getMessage());
        } catch (\Throwable $e) {
            $message = get_class($e) . ': ' . AiProviders::withoutKeys($e->getMessage());
            \Log::warning('[Exment] a feature of BYO AI failed: ' . $message);
            return static::fail($row, AiProviderException::API, $message);
        }
        $row = static::apply($row, $response, $keep);
        AiCostLimits::afterUse();
        return $row;
    }

    /**
     * The requests past their time (EXPIRES_MINUTES): an answer never taken (the browser closed) is
     * removed, and one still processing fails (expired). At each new request, and by exment:schedule
     * (hourly). Returns how many were changed.
     */
    public static function purgeExpired(): int
    {
        if (!AiFeatureRequest::tableExists()) {
            return 0;
        }
        try {
            $now = Carbon::now();
            $count = AiFeatureRequest::query()
                ->whereNotNull('output_data')
                ->where('expires_at', '<=', $now)
                ->update(['output_data' => null, 'updated_at' => $now]);
            $count += AiFeatureRequest::query()
                ->where('status', AiFeatureRequest::PROCESSING)
                ->where('expires_at', '<=', $now)
                ->update([
                    'status' => AiFeatureRequest::FAILED,
                    'error_code' => static::EXPIRED,
                    'error_message' => 'No answer in time.',
                    'ticket' => null,
                    'finished_at' => $now,
                    'updated_at' => $now,
                ]);
            return intval($count);
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the requests of the features of BYO AI past their time: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * What the AI answered, given once: removed from the send log.
     */
    public static function take(AiFeatureRequest $row): mixed
    {
        $output = $row->output();
        $row->setOutput(null);
        $row->save();
        return $output;
    }

    /**
     * Keep the answer of the provider: waiting (its ticket), completed, or failed.
     *
     * @param callable(AiResponse): mixed $keep
     */
    protected static function apply(AiFeatureRequest $row, AiResponse $response, callable $keep): AiFeatureRequest
    {
        if ($response->pending()) {
            if (is_nullorempty($response->ticket)) {
                return static::fail($row, AiProviderException::API, 'The provider gave no ticket.');
            }
            $row->ticket = mb_substr(strval($response->ticket), 0, 200);
            $row->save();
            return $row;
        }
        $model = $response->model !== '' ? $response->model : strval($row->model);
        $row->usage = strval(json_encode([
            'provider' => $row->provider,
            'model' => $model,
            'input_tokens' => $response->usage->totalInputTokens(),
            'output_tokens' => $response->usage->outputTokens,
            // a model the settings do not know: by the prices of the screen, else none (counted, not paid)
            'cost' => AiCostLimits::costOf($response->cost, $model, $response->usage),
        ]));
        if (!$response->ok()) {
            // refused, a limit of the settings, cut, or not the form asked: nothing given
            return static::fail($row, static::NOT_READ, 'The answer was not used: ' . $response->status);
        }
        $kept = $keep($response);
        if (is_null($kept)) {
            // an answer the feature cannot use (as no text)
            return static::fail($row, static::NOT_READ, 'The answer was not used: nothing to give.');
        }
        $row->setOutput($kept);
        $row->status = AiFeatureRequest::COMPLETED;
        $row->ticket = null;
        $row->finished_at = Carbon::now();
        $row->save();
        return $row;
    }

    protected static function fail(AiFeatureRequest $row, string $code, string $message): AiFeatureRequest
    {
        $row->status = AiFeatureRequest::FAILED;
        $row->error_code = mb_substr($code, 0, 50);
        $row->error_message = mb_substr($message, 0, AiFeatureRequest::ERROR_LENGTH);
        $row->ticket = null;
        $row->finished_at = Carbon::now();
        $row->save();
        return $row;
    }

    /**
     * The text of a failure for the person (by its code).
     */
    public static function failureText(?string $code): string
    {
        $code = strval($code);
        if (in_array($code, [AiCostLimits::MONTHLY_LIMIT, AiCostLimits::MONTHLY_LIMIT_USER], true)) {
            return AiCostLimits::refusalText($code);
        }
        $known = ['not_installed', 'no_key', 'auth', 'timeout', 'connection', 'rate_limit', 'unavailable', 'unknown_provider', 'blocked_url', 'redirect', self::DAILY_LIMIT, self::EXPIRED, self::NOT_READ];
        return strval(exmtrans('byo_ai_feature.errors.' . (in_array($code, $known, true) ? $code : 'api')));
    }
}
