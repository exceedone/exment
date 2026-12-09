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
 * - refusal: the run ends as refused (with the fallbacks of the service first, when the settings
 *   ask for them)
 * - the key is given to the client (never read from the environment of the process)
 */
class AnthropicProvider implements AiProvider
{
    public const NAME = 'anthropic';

    /** The beta of the fallbacks of the service (the models that answer when the model declines). */
    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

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
        $messages = [['role' => 'user', 'content' => $request->user]];
        $usage = new AiUsage();
        $toolCalls = 0;
        $requestIds = [];
        $model = $request->model;

        while (true) {
            $message = $this->send($client, $this->params($request, $messages));
            $content = $message->content ?? [];
            $usage = $usage->plus(static::usageOf($message->usage ?? null));
            $model = strval($message->model ?? $model);
            if (isset($message->id)) {
                $requestIds[] = strval($message->id);
            }
            $stopReason = isset($message->stopReason) ? strval($message->stopReason) : null;
            $cost = AiProviders::cost($model, $usage);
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

    /**
     * The parameters of one call (the named parameters of messages->create of the package).
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<string, mixed>
     */
    public function params(AiRequest $request, array $messages): array
    {
        $params = [
            'model' => $request->model,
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
        if ($request->fallbacks !== '') {
            $params['fallbacks'] = $request->fallbacks;
            $params['betas'] = [static::FALLBACK_BETA];
        }
        return $params;
    }

    /**
     * One call (the beta endpoint when the fallbacks are asked for).
     *
     * @param array<string, mixed> $params
     */
    protected function send(mixed $client, array $params): mixed
    {
        try {
            if (array_key_exists('fallbacks', $params)) {
                return $client->beta->messages->create(...$params);
            }
            return $client->messages->create(...$params);
        } catch (AiProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw static::exceptionOf($e);
        }
    }

    /**
     * The client of the package, with the key of the settings and the timeout of the request.
     */
    protected function makeClient(AiRequest $request): mixed
    {
        if (!static::available()) {
            throw new AiProviderException(AiProviderException::NOT_INSTALLED, 'The package anthropic-ai/sdk is not installed (composer require anthropic-ai/sdk).');
        }
        $key = AiProviders::anthropicKey();
        if (!isset($key)) {
            throw new AiProviderException(AiProviderException::NO_KEY, 'No key of the AI: set EXMENT_AI_ANTHROPIC_API_KEY on the server, or save one on the screen.');
        }
        $options = [
            'timeout' => floatval($request->timeout),
            'maxRetries' => max(0, intval(config('exment.ai_agent.max_retries', 2))),
        ];
        // the package leaves the timeout to the HTTP client
        if (class_exists('\GuzzleHttp\Client')) {
            $options['transporter'] = new \GuzzleHttp\Client([
                'timeout' => $request->timeout,
                'connect_timeout' => min(10, $request->timeout),
            ]);
        }
        $baseUrl = trim(strval(config('exment.ai_agent.anthropic.base_url', '')));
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
        $name = substr($class, intval(strrpos($class, '\\')) + 1);
        $reason = match (true) {
            str_contains($name, 'Timeout') => AiProviderException::TIMEOUT,
            $name === 'APIConnectionException' => AiProviderException::CONNECTION,
            $name === 'AuthenticationException', $name === 'PermissionDeniedException' => AiProviderException::AUTH,
            $name === 'RateLimitException' => AiProviderException::RATE_LIMIT,
            default => AiProviderException::API,
        };
        $message = mb_substr(preg_replace('/sk-ant-[A-Za-z0-9_\-]+/', '***', $e->getMessage()) ?? '', 0, static::MESSAGE_LENGTH);
        return new AiProviderException($reason, $name . ': ' . $message, $e);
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
