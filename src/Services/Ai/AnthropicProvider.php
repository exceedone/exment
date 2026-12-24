<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * The Messages API of Anthropic (Claude), with its official package for PHP (anthropic-ai/sdk,
 * installed by the site: composer require anthropic-ai/sdk).
 *
 * - the instructions as one block of "system", kept in the cache of the prompt (the same for many runs)
 * - the effort of the model and the form of the last answer (a JSON schema) in output_config
 * - the turns with the tools: the answer of the model is given back as it came (its thinking
 *   blocks unchanged), the results of all the tool calls of a turn in one message
 * - refusal: the run ends as refused and the work goes back to a person. Another model is never
 *   asked: that would go around the decision of the model, and could not be explained to the people
 * - the fallback models (config exment.ai_agent.fallbacks) only when the service is not available
 *   (overloaded, a server error, too many requests, no answer in time, not reached), after the
 *   retries of the package; once used, the rest of the run stays on that model
 * - the key is given to the client (never read from the environment of the process)
 * - documents (AI-OCR): an image or a PDF before the text of the request, only for the models that
 *   read them (config exment.ai_agent.vision_models)
 */
class AnthropicProvider implements AiProvider, AiReadsDocuments
{
    public const NAME = 'anthropic';

    /** The base URL of the Messages API. */
    public const DEFAULT_BASE_URL = 'https://api.anthropic.com';

    /** The longest error message kept (the record of the run, the log). */
    public const MESSAGE_LENGTH = 300;

    /**
     * @param mixed $client the client of the package (the tests give one); null: made with the key of the settings
     */
    public function __construct(protected mixed $client = null)
    {
    }

    public function name(): string
    {
        return static::NAME;
    }

    /**
     * Whether the package is installed.
     */
    public static function available(): bool
    {
        return class_exists('\Anthropic\Client');
    }

    public function run(AiRequest $request, ?callable $runTool = null): AiResponse
    {
        $client = $this->client ?? $this->makeClient($request);
        $messages = array_merge(static::historyMessages($request), [['role' => 'user', 'content' => static::userContent($request)]]);
        $usage = new AiUsage();
        $toolCalls = 0;
        $requestIds = [];
        $model = $request->model;
        // the model, then the fallbacks (only for a service not available)
        $models = array_values(array_unique(array_merge([$request->model], $request->fallbackModels)));
        $current = 0;

        while (true) {
            try {
                $message = $this->sendWithFallbacks($client, $request, $messages, $models, $current);
            } catch (AiProviderException $e) {
                // after some turns: what they used goes with the error (the record of the run, the month)
                throw $e->withUsage($usage, $toolCalls, $model, $requestIds);
            }
            $content = $message->content ?? [];
            $usage = $usage->plus(static::usageOf($message->usage ?? null));
            $model = strval($message->model ?? $model);
            if (isset($message->id)) {
                $requestIds[] = strval($message->id);
            }
            $stopReason = isset($message->stopReason) ? strval($message->stopReason) : null;
            // the price of the settings, else the one entered on the screen (AiCostLimits): the cap of the cost of one request counts both
            $cost = AiCostLimits::costOf(AiProviders::cost($model, $usage), $model, $usage);
            $made = function (string $status, array $more = []) use (&$usage, &$model, &$toolCalls, &$requestIds, &$cost, $stopReason) {
                return new AiResponse(...array_merge([
                    'status' => $status,
                    'usage' => $usage,
                    'model' => $model,
                    'toolCalls' => $toolCalls,
                    'stopReason' => $stopReason,
                    'requestIds' => $requestIds,
                    'cost' => $cost,
                ], $more));
            };

            if ($stopReason === 'refusal') {
                $details = $message->stopDetails ?? null;
                return $made(AiResponse::STATUS_REFUSED, ['refusalCategory' => isset($details->category) ? strval($details->category) : null]);
            }
            // the limits of the whole run, after each turn
            $limit = static::limitReached($request, $usage, $cost);
            if (isset($limit)) {
                return $made(AiResponse::STATUS_LIMIT, ['limit' => $limit]);
            }
            if ($stopReason === 'max_tokens') {
                return $made(AiResponse::STATUS_MAX_TOKENS);
            }

            if ($stopReason === 'tool_use') {
                $uses = array_values(array_filter((array)$content, function ($block) {
                    return is_object($block) && ($block->type ?? null) === 'tool_use';
                }));
                if (!isset($runTool) || count($uses) === 0) {
                    return $made(AiResponse::STATUS_INCOMPLETE);
                }
                if ($toolCalls + count($uses) > $request->maxToolCalls) {
                    return $made(AiResponse::STATUS_LIMIT, ['limit' => 'tool_calls']);
                }
                $results = [];
                foreach ($uses as $use) {
                    $toolCalls++;
                    $results[] = static::toolResult($use, $runTool);
                }
                // the answer as it came (thinking blocks unchanged), then all the results in one message
                $messages[] = ['role' => 'assistant', 'content' => $content];
                $messages[] = ['role' => 'user', 'content' => $results];
                continue;
            }

            if ($stopReason !== 'end_turn' && $stopReason !== 'stop_sequence') {
                return $made(AiResponse::STATUS_INCOMPLETE);
            }

            $text = static::textOf(is_iterable($content) ? $content : []);
            if (!isset($request->outputSchema)) {
                return $made(AiResponse::STATUS_OK, ['text' => $text]);
            }
            $data = json_decode($text, true);
            if (!is_array($data) || array_is_list($data) && count($data) > 0) {
                return $made(AiResponse::STATUS_INVALID, ['text' => $text]);
            }
            return $made(AiResponse::STATUS_OK, ['text' => $text, 'data' => $data]);
        }
    }

    public function readsDocuments(string $model): bool
    {
        return in_array($model, AiVision::visionModels(), true);
    }

    /**
     * The turns of the conversation before the request (the chatbot): a user turn then an assistant
     * turn, the oldest first; a turn with no text, or out of its place, is left out so the messages
     * begin with the user and take turns as the service asks.
     *
     * @return array<int, array{role: string, content: string}>
     */
    public static function historyMessages(AiRequest $request): array
    {
        $messages = [];
        $next = 'user';
        foreach ($request->history as $turn) {
            $role = strval($turn['role']);
            $content = strval($turn['content']);
            if ($role !== $next || trim($content) === '') {
                continue;
            }
            $messages[] = ['role' => $role, 'content' => $content];
            $next = $next === 'user' ? 'assistant' : 'user';
        }
        // the request is a user turn: a user turn without its answer is left out
        if ($next === 'assistant') {
            array_pop($messages);
        }
        return $messages;
    }

    /**
     * The content of the message of the request: the request as text, or, with documents (AI-OCR),
     * the documents (an image block, or a document block for a PDF; in base64, as the package takes
     * them) and then the text.
     *
     * @return string|array<int, array<string, mixed>>
     */
    public static function userContent(AiRequest $request): string|array
    {
        if (count($request->attachments) === 0) {
            return $request->user;
        }
        $content = [];
        foreach ($request->attachments as $attachment) {
            $mediaType = strval($attachment['media_type']);
            $content[] = [
                'type' => $mediaType === 'application/pdf' ? 'document' : 'image',
                'source' => ['type' => 'base64', 'mediaType' => $mediaType, 'data' => strval($attachment['data'])],
            ];
        }
        $content[] = ['type' => 'text', 'text' => $request->user];
        return $content;
    }

    /**
     * The parameters of one call (the named parameters of messages->create of the package).
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<string, mixed>
     */
    public function params(AiRequest $request, array $messages, ?string $model = null): array
    {
        $params = [
            'model' => $model ?? $request->model,
            'maxTokens' => $request->maxOutputTokens,
            // the same for many runs: kept in the cache of the prompt
            'system' => [['type' => 'text', 'text' => $request->system, 'cacheControl' => ['type' => 'ephemeral']]],
            'messages' => $messages,
        ];
        $output = [];
        if ($request->effort !== '') {
            $output['effort'] = $request->effort;
        }
        if (isset($request->outputSchema)) {
            $output['format'] = ['type' => 'json_schema', 'schema' => $request->outputSchema];
        }
        if (count($output) > 0) {
            $params['outputConfig'] = $output;
        }
        if (count($request->tools) > 0) {
            $params['tools'] = array_map(function (array $tool) {
                $definition = [
                    'name' => strval($tool['name']),
                    'description' => strval($tool['description'] ?? ''),
                    'inputSchema' => $tool['input_schema'] ?? ['type' => 'object', 'properties' => new \stdClass()],
                ];
                if (!empty($tool['strict'])) {
                    $definition['strict'] = true;
                }
                return $definition;
            }, $request->tools);
        }
        return $params;
    }

    /**
     * One call with the model of now; when the service is not available, with the next fallback
     * model (which the rest of the run keeps). A refusal is an answer, not an error: it never
     * comes here.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param string[] $models
     */
    protected function sendWithFallbacks(mixed $client, AiRequest $request, array $messages, array $models, int &$current): mixed
    {
        $sent = false;
        while (true) {
            try {
                return $this->send($client, $this->params($request, $messages, $models[$current]));
            } catch (AiProviderException $e) {
                // sent once (to a model before): sent
                $sent = $sent || $e->sent;
                if (!in_array($e->reason, AiProviderException::AVAILABILITY, true) || $current + 1 >= count($models)) {
                    throw $e->asSent($sent);
                }
                \Log::warning('[AnthropicProvider] ' . $models[$current] . ' not available (' . $e->reason . '): ' . $models[$current + 1] . ' is used');
                $current++;
            }
        }
    }

    /**
     * One call.
     *
     * @param array<string, mixed> $params
     */
    protected function send(mixed $client, array $params): mixed
    {
        try {
            return $client->messages->create(...$params);
        } catch (AiProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw static::exceptionOf($e);
        }
    }

    /**
     * The request options of the package: the timeout is set on the HTTP client given to the
     * package (Guzzle); the package takes its own timeout only when no client is given, and
     * refuses both together ("timeout and streamIdleTimeout only work with a Guzzle or Symfony
     * client that the SDK finds. Set the timeout on your transporter instead.").
     *
     * @param array{reason: string|null, host: string, port: int, ips: array<int, string>, internal: bool}|null $endpoint the base URL checked
     * @return array<string, mixed>
     */
    public static function clientOptions(AiRequest $request, ?array $endpoint = null): array
    {
        $options = [
            'maxRetries' => max(0, intval(config('exment.ai_agent.max_retries', 2))),
        ];
        // always the client of Exment (Guzzle, with Laravel): no redirect followed; the addresses
        // checked are the addresses called (AiEndpoint)
        $guzzle = [
            'timeout' => $request->timeout,
            'connect_timeout' => min(10, $request->timeout),
            'allow_redirects' => false,
        ];
        if (isset($endpoint) && count($endpoint['ips']) > 0 && defined('CURLOPT_RESOLVE')) {
            $guzzle['curl'] = [CURLOPT_RESOLVE => [AiEndpoint::resolveEntry($endpoint)]];
        }
        // the package follows a 3xx by itself, whatever the client says: a 3xx is an error (AiNoRedirectClient)
        $options['transporter'] = new AiNoRedirectClient(new \GuzzleHttp\Client($guzzle));
        return $options;
    }

    /**
     * The client of the package, with the key of the settings and the timeout of the request.
     */
    protected function makeClient(AiRequest $request): mixed
    {
        // the base URL of the screen, else of the server, else the service (checked before each run: AiEndpoint)
        $baseUrl = AiProviders::baseUrlSource(static::NAME) === AiProviders::SOURCE_DEFAULT ? '' : AiProviders::baseUrl(static::NAME);
        $endpoint = $baseUrl === '' ? null : AiEndpoint::inspect($baseUrl);
        if (isset($endpoint) && !is_null($endpoint['reason'])) {
            throw new AiProviderException(AiProviderException::BLOCKED_URL, 'The address of the AI may not be used (' . $endpoint['reason'] . '): ' . $endpoint['host']);
        }
        if (!static::available()) {
            throw new AiProviderException(AiProviderException::NOT_INSTALLED, 'The package anthropic-ai/sdk is not installed (composer require anthropic-ai/sdk).');
        }
        $key = AiProviders::anthropicKey();
        if (!isset($key)) {
            throw new AiProviderException(AiProviderException::NO_KEY, 'No key of the AI: save one on the screen, or set EXMENT_AI_ANTHROPIC_API_KEY on the server.');
        }
        $options = static::clientOptions($request, $endpoint);
        $class = '\Anthropic\Client';
        // @phpstan-ignore-next-line the package is installed by the site (suggest)
        return new $class(apiKey: $key, baseUrl: $baseUrl === '' ? null : $baseUrl, requestOptions: $options);
    }

    /**
     * The error of the package as the reason of Exment (never the key; the message cut short).
     */
    public static function exceptionOf(\Throwable $e): AiProviderException
    {
        $class = get_class($e);
        $name = class_basename($class);
        // the status of the answer of the service (APIStatusException of the package)
        $status = property_exists($e, 'status') && is_numeric($e->status) ? intval($e->status) : null;
        $reason = match (true) {
            str_contains($name, 'Timeout') => AiProviderException::TIMEOUT,
            $name === 'APIConnectionException' => AiProviderException::CONNECTION,
            $name === 'AuthenticationException', $name === 'PermissionDeniedException' => AiProviderException::AUTH,
            $name === 'RateLimitException', $status === 429 => AiProviderException::RATE_LIMIT,
            // overloaded (529), a server error (5xx)
            in_array($name, ['OverloadedException', 'InternalServerException', 'ServiceUnavailableException'], true),
            isset($status) && $status >= 500 => AiProviderException::UNAVAILABLE,
            default => AiProviderException::API,
        };
        $message = mb_substr(AiProviders::withoutKeys($e->getMessage()), 0, static::MESSAGE_LENGTH);
        // an error of the package: the request had left, unless the service was not reached
        return (new AiProviderException($reason, $name . ': ' . $message, $e))->asSent($reason !== AiProviderException::CONNECTION);
    }

    /**
     * The result of a tool call, as the service takes it (an error of the tool is told to the model).
     *
     * @param callable(string, array<string, mixed>): string $runTool
     * @return array<string, mixed>
     */
    protected static function toolResult(mixed $use, callable $runTool): array
    {
        $input = $use->input ?? [];
        $input = is_array($input) ? $input : (array)json_decode(strval(json_encode($input)), true);
        try {
            return ['type' => 'tool_result', 'toolUseID' => strval($use->id), 'content' => strval($runTool(strval($use->name), $input))];
        } catch (\Throwable $e) {
            return ['type' => 'tool_result', 'toolUseID' => strval($use->id), 'content' => 'The tool failed: ' . mb_substr($e->getMessage(), 0, static::MESSAGE_LENGTH), 'isError' => true];
        }
    }

    /**
     * Which limit of the request the run has reached (null: none).
     */
    public static function limitReached(AiRequest $request, AiUsage $usage, ?float $cost): ?string
    {
        if ($usage->totalInputTokens() > $request->maxInputTokens) {
            return 'input_tokens';
        }
        if ($request->maxCost > 0 && isset($cost) && $cost > $request->maxCost) {
            return 'cost';
        }
        return null;
    }

    /**
     * The usage of one answer of the package.
     */
    public static function usageOf(mixed $usage): AiUsage
    {
        if (!is_object($usage)) {
            return new AiUsage();
        }
        return new AiUsage(
            intval($usage->inputTokens ?? 0),
            intval($usage->outputTokens ?? 0),
            intval($usage->cacheReadInputTokens ?? 0),
            intval($usage->cacheCreationInputTokens ?? 0),
        );
    }

    /**
     * The text blocks of an answer, together.
     *
     * @param iterable<mixed> $content
     */
    public static function textOf(iterable $content): string
    {
        $texts = [];
        foreach ($content as $block) {
            if (is_object($block) && ($block->type ?? null) === 'text') {
                $texts[] = strval($block->text ?? '');
            }
        }
        return implode('', $texts);
    }
}
