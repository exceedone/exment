<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * OpenAI (ChatGPT) and every API of the same form (the Chat Completions API: Ollama, vLLM,
 * LM Studio...): the base URL of the settings (config exment.ai_agent.openai.base_url, or the
 * screen), the key in the header Authorization (none for a local LLM that asks none).
 *
 * - the instructions as a system message, the turns before (the chatbot), then the request
 * - images as data URLs (image_url); PDFs as a file (file_data) only for the models that read them
 * - the form of the last answer: response_format json_schema
 * - the tools: function calling (tools, tool_calls, the results as tool messages)
 * - the tokens used: usage.prompt_tokens (the cached ones apart), usage.completion_tokens
 * - the effort of the model: reasoning_effort, only to OpenAI itself and only for the models whose
 *   pages say they take the efforts of Exment (EFFORT_MODELS); never to another server of the same
 *   form (a local LLM may refuse a parameter it does not know)
 */
class OpenAiProvider extends AiHttpProvider
{
    public const NAME = 'openai';

    /** The base URL of OpenAI. */
    public const DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    /**
     * The models of OpenAI that take reasoning_effort (Chat Completions) with every effort of Exment
     * (low, medium, high, xhigh, max), as the page of each model says (read on 2026-12-15:
     * https://developers.openai.com/api/docs/models/<model> and /api/docs/guides/reasoning).
     * A model not here (also a dated or a fine-tuned name) is sent no effort: its default is used.
     * Add a model only after its page says it takes these values.
     */
    public const EFFORT_MODELS = ['gpt-6.3-astra', 'gpt-6.1-terra', 'gpt-6-luna'];

    /**
     * Of them, the models whose pages limit the tool calls of Chat Completions (only without
     * reasoning, or not at all): no effort is sent with tools.
     */
    public const EFFORT_NOT_WITH_TOOLS = ['gpt-6.1-terra', 'gpt-6-luna'];

    public function name(): string
    {
        return static::NAME;
    }

    protected function url(string $model): string
    {
        return rtrim(AiProviders::baseUrl(static::NAME), '/') . '/chat/completions';
    }

    protected function headers(): array
    {
        $key = $this->key();
        if (!isset($key)) {
            return [];
        }
        // Azure OpenAI takes its key in the header api-key
        return AiEndpoint::azure(AiProviders::baseUrl(static::NAME)) ? ['api-key' => $key] : ['Authorization' => 'Bearer ' . $key];
    }

    public function messages(AiRequest $request): array
    {
        $this->checkDocuments($request->attachments, $request->model);
        $messages = [['role' => 'system', 'content' => $request->system]];
        foreach (AnthropicProvider::historyMessages($request) as $turn) {
            $messages[] = $turn;
        }
        $messages[] = ['role' => 'user', 'content' => static::userContent($request)];
        return $messages;
    }

    /**
     * The content of the request: the text, or the documents then the text.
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
            if (strval($attachment['media_type']) === 'application/pdf') {
                // the name of the file is never sent: the same name for every PDF
                $content[] = ['type' => 'file', 'file' => ['filename' => 'document.pdf', 'file_data' => static::dataUrl($attachment)]];
            } else {
                $content[] = ['type' => 'image_url', 'image_url' => ['url' => static::dataUrl($attachment)]];
            }
        }
        $content[] = ['type' => 'text', 'text' => $request->user];
        return $content;
    }

    public function payload(AiRequest $request, array $messages, string $model): array
    {
        $payload = [
            'model' => $model,
            'messages' => $messages,
        ];
        // OpenAI: max_completion_tokens (max_tokens is refused by its reasoning models); the others: max_tokens
        $payload[AiProviders::isOpenAiHost(AiProviders::baseUrl(static::NAME)) ? 'max_completion_tokens' : 'max_tokens'] = $request->maxOutputTokens;
        $effort = static::effortOf($request, $model, AiProviders::baseUrl(static::NAME));
        if (!is_null($effort)) {
            $payload['reasoning_effort'] = $effort;
        }
        if (isset($request->outputSchema)) {
            $payload['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => ['name' => 'answer', 'schema' => $request->outputSchema],
            ];
        }
        if (count($request->tools) > 0) {
            $payload['tools'] = array_map(function (array $tool) {
                return [
                    'type' => 'function',
                    'function' => [
                        'name' => strval($tool['name']),
                        'description' => strval($tool['description'] ?? ''),
                        'parameters' => $tool['input_schema'] ?? ['type' => 'object', 'properties' => new \stdClass()],
                    ],
                ];
            }, $request->tools);
        }
        return $payload;
    }

    /**
     * The reasoning_effort of a call (null: not sent): only to OpenAI itself, for a model known to
     * take the effort (EFFORT_MODELS), and not with tools for the models that limit them.
     */
    public static function effortOf(AiRequest $request, string $model, string $baseUrl): ?string
    {
        if ($request->effort === '' || !AiProviders::isOpenAiHost($baseUrl) || !in_array($model, static::EFFORT_MODELS, true)) {
            return null;
        }
        if (count($request->tools) > 0 && in_array($model, static::EFFORT_NOT_WITH_TOOLS, true)) {
            return null;
        }
        return $request->effort;
    }

    public function parse(array $json): array
    {
        $choice = is_array($json['choices'][0] ?? null) ? $json['choices'][0] : [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $finish = isset($choice['finish_reason']) ? strval($choice['finish_reason']) : null;
        $calls = [];
        foreach ((array)($message['tool_calls'] ?? []) as $call) {
            if (!is_array($call) || !isset($call['function']['name'])) {
                continue;
            }
            $calls[] = [
                'id' => strval($call['id'] ?? ''),
                'name' => strval($call['function']['name']),
                'input' => static::inputOf($call['function']['arguments'] ?? []),
            ];
        }
        $refusal = trim(strval($message['refusal'] ?? ''));
        $stop = match (true) {
            $refusal !== '', $finish === 'content_filter' => static::REFUSAL,
            count($calls) > 0 => static::TOOL_USE,
            $finish === 'length' => static::MAX_TOKENS,
            // stop; and a server that gives no reason
            $finish === 'stop', $finish === null, $finish === '' => static::END,
            default => static::OTHER,
        };
        return [
            'stop' => $stop,
            'reason' => $finish,
            'text' => is_string($message['content'] ?? null) ? $message['content'] : static::textOfParts($message['content'] ?? []),
            'calls' => $calls,
            'usage' => static::usageOf($json['usage'] ?? null),
            'model' => strval($json['model'] ?? ''),
            'id' => isset($json['id']) ? strval($json['id']) : null,
            'category' => $finish === 'content_filter' ? 'content_filter' : null,
            'raw' => $message,
        ];
    }

    protected function withToolResults(array $messages, array $turn, array $results): array
    {
        $assistant = is_array($turn['raw']) ? $turn['raw'] : [];
        $assistant['role'] = 'assistant';
        $assistant['content'] = $assistant['content'] ?? null;
        $messages[] = $assistant;
        foreach ($results as $result) {
            $messages[] = ['role' => 'tool', 'tool_call_id' => $result['call']['id'], 'content' => $result['content']];
        }
        return $messages;
    }

    /**
     * The tokens used (the cached input apart, as the prices count it).
     */
    public static function usageOf(mixed $usage): AiUsage
    {
        if (!is_array($usage)) {
            return new AiUsage();
        }
        $cached = intval($usage['prompt_tokens_details']['cached_tokens'] ?? 0);
        $input = intval($usage['prompt_tokens'] ?? 0);
        return new AiUsage(max(0, $input - $cached), intval($usage['completion_tokens'] ?? 0), $cached, 0);
    }

    /**
     * The text of content given as parts.
     */
    protected static function textOfParts(mixed $parts): string
    {
        $texts = [];
        foreach ((array)$parts as $part) {
            if (is_array($part) && ($part['type'] ?? null) === 'text') {
                $texts[] = strval($part['text'] ?? '');
            }
        }
        return implode('', $texts);
    }
}
