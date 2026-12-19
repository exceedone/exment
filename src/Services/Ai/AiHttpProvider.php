<?php

namespace Exceedone\Exment\Services\Ai;

use Illuminate\Support\Facades\Http;

/**
 * A provider of BYO AI called with the HTTP client of Laravel (no package to install): the turns
 * with the tools, the limits, the fallback models and the errors as AnthropicProvider has them;
 * the form of the requests and the answers of each service in its class (OpenAiProvider,
 * GeminiProvider).
 *
 * - the models and what they can do: AiModels (read images, read PDFs, call tools)
 * - refusal: the run ends as refused (never asked of another model)
 * - the fallback models only when the service is not available (timeout, not reached, 429, 5xx)
 * - the key only in a header, never in the URL, the log or the record of the run
 * - the address checked before each call (AiEndpoint), the call pinned to the addresses checked,
 *   no redirect followed
 */
abstract class AiHttpProvider implements AiProvider, AiReadsDocuments, AiReadsPdf
{
    /** The longest error message kept (the record of the run, the log). */
    public const MESSAGE_LENGTH = 300;

    /** How the turn of a model ended (parse()). */
    public const END = 'end';
    public const TOOL_USE = 'tool_use';
    public const MAX_TOKENS = 'max_tokens';
    public const REFUSAL = 'refusal';
    public const OTHER = 'other';

    /**
     * The URL of one call.
     */
    abstract protected function url(string $model): string;

    /**
     * The headers of one call (with the key).
     *
     * @return array<string, string>
     */
    abstract protected function headers(): array;

    /**
     * The messages of the first call: the turns before (the chatbot), the request and its documents.
     *
     * @return array<int, array<string, mixed>>
     */
    abstract public function messages(AiRequest $request): array;

    /**
     * The body of one call.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<string, mixed>
     */
    abstract public function payload(AiRequest $request, array $messages, string $model): array;

    /**
     * One answer of the service, as the run takes it.
     *
     * @param array<string, mixed> $json
     * @return array{stop: string, reason: string|null, text: string, calls: array<int, array{id: string, name: string, input: array<string, mixed>}>, usage: AiUsage, model: string, id: string|null, category: string|null, raw: mixed}
     */
    abstract public function parse(array $json): array;

    /**
     * The messages after a turn with tool calls: the answer of the model as it came, then the results.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array{stop: string, reason: string|null, text: string, calls: array<int, array{id: string, name: string, input: array<string, mixed>}>, usage: AiUsage, model: string, id: string|null, category: string|null, raw: mixed} $turn
     * @param array<int, array{call: array{id: string, name: string, input: array<string, mixed>}, content: string, error: bool}> $results
     * @return array<int, array<string, mixed>>
     */
    abstract protected function withToolResults(array $messages, array $turn, array $results): array;

    public function readsDocuments(string $model): bool
    {
        return AiModels::can($this->name(), $model, AiModels::DOCUMENTS);
    }

    public function readsPdf(string $model): bool
    {
        return AiModels::can($this->name(), $model, AiModels::PDF);
    }

    /**
     * Whether the model calls tools and answers in a JSON form (the AI workers).
     */
    public function supportsTools(string $model): bool
    {
        return AiModels::can($this->name(), $model, AiModels::TOOLS);
    }

    /**
     * The key of the provider (null: none, as a local LLM).
     */
    protected function key(): ?string
    {
        return AiProviders::key($this->name());
    }

    public function run(AiRequest $request, ?callable $runTool = null): AiResponse
    {
        if (AiProviders::needsKey($this->name()) && is_null($this->key())) {
            throw new AiProviderException(AiProviderException::NO_KEY, 'No key of the AI (' . $this->name() . '): set it on the server, or save one on the screen.');
        }
        $messages = $this->messages($request);
        $usage = new AiUsage();
        $toolCalls = 0;
        $requestIds = [];
        $model = $request->model;
        // a fallback model only when it reads the documents of the request too (a PDF to a model that reads images only: never)
        $fallbacks = array_filter($request->fallbackModels, fn ($fallback) => $this->readsAll($request->attachments, strval($fallback)));
        $models = array_values(array_unique(array_merge([$request->model], $fallbacks)));
        $current = 0;

        while (true) {
            try {
                $json = $this->sendWithFallbacks($request, $messages, $models, $current);
            } catch (AiProviderException $e) {
                // after some turns: what they used goes with the error (the record of the run, the month)
                throw $e->withUsage($usage, $toolCalls, $model, $requestIds);
            }
            $turn = $this->parse($json);
            $usage = $usage->plus($turn['usage']);
            $model = $turn['model'] !== '' ? $turn['model'] : $models[$current];
            if (isset($turn['id']) && $turn['id'] !== '') {
                $requestIds[] = $turn['id'];
            }
            // the price of the settings, else the one entered on the screen (AiCostLimits): the cap of the cost of one request counts both
            $cost = AiCostLimits::costOf(AiProviders::cost($model, $usage), $model, $usage);
            $made = function (string $status, array $more = []) use (&$usage, &$model, &$toolCalls, &$requestIds, &$cost, $turn) {
                return new AiResponse(...array_merge([
                    'status' => $status,
                    'usage' => $usage,
                    'model' => $model,
                    'toolCalls' => $toolCalls,
                    'stopReason' => $turn['reason'],
                    'requestIds' => $requestIds,
                    'cost' => $cost,
                ], $more));
            };

            if ($turn['stop'] === static::REFUSAL) {
                return $made(AiResponse::STATUS_REFUSED, ['refusalCategory' => $turn['category']]);
            }
            $limit = AnthropicProvider::limitReached($request, $usage, $cost);
            if (isset($limit)) {
                return $made(AiResponse::STATUS_LIMIT, ['limit' => $limit]);
            }
            if ($turn['stop'] === static::MAX_TOKENS) {
                return $made(AiResponse::STATUS_MAX_TOKENS);
            }
            if ($turn['stop'] === static::TOOL_USE) {
                if (!isset($runTool) || count($turn['calls']) === 0) {
                    return $made(AiResponse::STATUS_INCOMPLETE);
                }
                if ($toolCalls + count($turn['calls']) > $request->maxToolCalls) {
                    return $made(AiResponse::STATUS_LIMIT, ['limit' => 'tool_calls']);
                }
                $results = [];
                foreach ($turn['calls'] as $call) {
                    $toolCalls++;
                    try {
                        $results[] = ['call' => $call, 'content' => strval($runTool($call['name'], $call['input'])), 'error' => false];
                    } catch (\Throwable $e) {
                        $results[] = ['call' => $call, 'content' => 'The tool failed: ' . mb_substr($e->getMessage(), 0, static::MESSAGE_LENGTH), 'error' => true];
                    }
                }
                $messages = $this->withToolResults($messages, $turn, $results);
                continue;
            }
            if ($turn['stop'] !== static::END) {
                return $made(AiResponse::STATUS_INCOMPLETE);
            }

            $text = $turn['text'];
            if (!isset($request->outputSchema)) {
                return $made(AiResponse::STATUS_OK, ['text' => $text]);
            }
            $data = static::jsonOf($text);
            if (!is_array($data) || array_is_list($data) && count($data) > 0) {
                return $made(AiResponse::STATUS_INVALID, ['text' => $text]);
            }
            return $made(AiResponse::STATUS_OK, ['text' => $text, 'data' => $data]);
        }
    }

    /**
     * The answer as JSON: as it is, or inside a block of code (some local models write ```json).
     */
    public static function jsonOf(string $text): mixed
    {
        $data = json_decode(trim($text), true);
        if (is_array($data)) {
            return $data;
        }
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $text, $match) === 1) {
            return json_decode($match[1], true);
        }
        return null;
    }

    /**
     * The documents as data URLs (data:<media type>;base64,<bytes>).
     *
     * @param array{media_type: string, data: string} $attachment
     */
    protected static function dataUrl(array $attachment): string
    {
        return 'data:' . strval($attachment['media_type']) . ';base64,' . strval($attachment['data']);
    }

    /**
     * A PDF given to a model that does not read PDFs: an error (AI-OCR checks it before).
     *
     * @param array<int, array{media_type: string, data: string}> $attachments
     */
    protected function checkDocuments(array $attachments, string $model): void
    {
        if (!$this->readsAll($attachments, $model)) {
            throw new AiProviderException(AiProviderException::API, 'The model ' . $model . ' does not read the documents given (' . $this->name() . ').');
        }
    }

    /**
     * Whether a model reads every document given (images; PDFs only with a model that reads PDFs).
     *
     * @param array<int, array{media_type: string, data: string}> $attachments
     */
    public function readsAll(array $attachments, string $model): bool
    {
        foreach ($attachments as $attachment) {
            $pdf = strval($attachment['media_type']) === 'application/pdf';
            if (!$this->readsDocuments($model) || $pdf && !$this->readsPdf($model)) {
                return false;
            }
        }
        return true;
    }

    /**
     * One call with the model of now; when the service is not available, with the next fallback.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param string[] $models
     * @return array<string, mixed>
     */
    protected function sendWithFallbacks(AiRequest $request, array $messages, array $models, int &$current): array
    {
        $sent = false;
        while (true) {
            try {
                return $this->send($this->url($models[$current]), $this->payload($request, $messages, $models[$current]), $request->timeout);
            } catch (AiProviderException $e) {
                // sent once (to a model before): sent
                $sent = $sent || $e->sent;
                if (!in_array($e->reason, AiProviderException::AVAILABILITY, true) || $current + 1 >= count($models)) {
                    throw $e->asSent($sent);
                }
                \Log::warning('[' . static::class . '] ' . $models[$current] . ' not available (' . $e->reason . '): ' . $models[$current + 1] . ' is used');
                $current++;
            }
        }
    }

    /**
     * One call, again for a busy service (config exment.ai_agent.max_retries).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function send(string $url, array $payload, int $timeout): array
    {
        $tries = max(0, intval(config('exment.ai_agent.max_retries', 2))) + 1;
        $sent = false;
        for ($try = 1; ; $try++) {
            try {
                return $this->sendOnce($url, $payload, $timeout);
            } catch (AiProviderException $e) {
                // sent once (a try before): sent
                $sent = $sent || $e->sent;
                if ($try >= $tries || !in_array($e->reason, [AiProviderException::RATE_LIMIT, AiProviderException::UNAVAILABLE, AiProviderException::CONNECTION], true)) {
                    throw $e->asSent($sent);
                }
                usleep(max(0, intval(config('exment.ai_agent.retry_wait_ms', 1000))) * 1000 * $try);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function sendOnce(string $url, array $payload, int $timeout): array
    {
        $endpoint = AiEndpoint::inspect($url);
        if (!is_null($endpoint['reason'])) {
            throw new AiProviderException(AiProviderException::BLOCKED_URL, 'The address of the AI may not be used (' . $endpoint['reason'] . '): ' . $endpoint['host']);
        }
        $options = [];
        // the addresses checked are the addresses called (an address that changes after the check)
        if (count($endpoint['ips']) > 0 && defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [CURLOPT_RESOLVE => [AiEndpoint::resolveEntry($endpoint)]];
        }
        try {
            $response = Http::withHeaders($this->headers())
                ->withOptions($options)
                ->withoutRedirecting()
                ->acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->connectTimeout(min(10, $timeout))
                ->post($url, $payload);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $timedOut = stripos($message, 'timed out') !== false || str_contains($message, 'cURL error 28');
            // no answer in time: the request had left, unless the time ran out while connecting
            $connecting = preg_match('/(Connection|Resolving) timed out|Failed to connect|Could not resolve/i', $message) === 1;
            throw (new AiProviderException($timedOut ? AiProviderException::TIMEOUT : AiProviderException::CONNECTION, $this->masked(class_basename($e) . ': ' . $message)))
                ->asSent($timedOut && !$connecting);
        }
        $status = $response->status();
        if ($status >= 300 && $status < 400) {
            // a redirect is never followed (it could lead to another host)
            throw (new AiProviderException(AiProviderException::REDIRECT, 'HTTP ' . $status . ': the service answered with a redirect, not followed.'))->asSent();
        }
        if ($status >= 400) {
            $json = $response->json();
            $message = is_array($json) ? strval(data_get($json, 'error.message', data_get($json, 'message', ''))) : '';
            if ($message === '') {
                $message = mb_substr(strval($response->body()), 0, static::MESSAGE_LENGTH);
            }
            throw (new AiProviderException(static::reasonOfStatus($status), $this->masked('HTTP ' . $status . ': ' . $message)))->asSent();
        }
        $json = $response->json();
        if (!is_array($json)) {
            throw (new AiProviderException(AiProviderException::API, 'The answer of the service is not JSON (HTTP ' . $status . ').'))->asSent();
        }
        return $json;
    }

    /**
     * The reason of an HTTP status of the service.
     */
    public static function reasonOfStatus(int $status): string
    {
        return match (true) {
            $status === 401, $status === 403 => AiProviderException::AUTH,
            $status === 429 => AiProviderException::RATE_LIMIT,
            $status === 408, $status === 504 => AiProviderException::TIMEOUT,
            $status >= 500 => AiProviderException::UNAVAILABLE,
            default => AiProviderException::API,
        };
    }

    /**
     * A message without the key (also keys of the forms of the services), cut short.
     */
    protected function masked(string $message): string
    {
        $key = $this->key();
        if (isset($key) && $key !== '') {
            $message = str_replace($key, '***', $message);
        }
        $message = preg_replace('/(sk-[A-Za-z0-9_\-]{6,}|AIza[0-9A-Za-z_\-]{10,})/', '***', $message) ?? '';
        return mb_substr($message, 0, static::MESSAGE_LENGTH);
    }

    /**
     * The input of a tool call as an array (a JSON text, or an object).
     *
     * @return array<string, mixed>
     */
    protected static function inputOf(mixed $input): array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        return is_array($input) ? $input : [];
    }
}
