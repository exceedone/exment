<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * Gemini (Google): the Generative Language API (models/{model}:generateContent), the key in the
 * header x-goog-api-key (never in the URL).
 *
 * - the instructions as systemInstruction, the turns before (the chatbot: user and model), then
 *   the request
 * - images and PDFs as inlineData (base64), before the text
 * - the form of the last answer: responseMimeType application/json with responseJsonSchema
 * - the tools: functionDeclarations (parametersJsonSchema); the answer of the model is given back
 *   as it came (its thought signatures unchanged), the results as functionResponse parts
 * - the tokens used: usageMetadata (promptTokenCount, the cached ones apart; candidatesTokenCount
 *   and thoughtsTokenCount as the output)
 */
class GeminiProvider extends AiHttpProvider
{
    public const NAME = 'gemini';

    /** The base URL of the Generative Language API. */
    public const DEFAULT_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

    /** The ends of a turn that are a refusal (safety and the like). */
    public const REFUSALS = ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'IMAGE_SAFETY'];

    public function name(): string
    {
        return static::NAME;
    }

    protected function url(string $model): string
    {
        return rtrim(AiProviders::baseUrl(static::NAME), '/') . '/models/' . rawurlencode($model) . ':generateContent';
    }

    protected function headers(): array
    {
        $key = $this->key();
        return isset($key) ? ['x-goog-api-key' => $key] : [];
    }

    public function messages(AiRequest $request): array
    {
        $this->checkDocuments($request->attachments, $request->model);
        $contents = [];
        foreach (AnthropicProvider::historyMessages($request) as $turn) {
            $contents[] = ['role' => $turn['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $turn['content']]]];
        }
        $parts = [];
        foreach ($request->attachments as $attachment) {
            $parts[] = ['inlineData' => ['mimeType' => strval($attachment['media_type']), 'data' => strval($attachment['data'])]];
        }
        $parts[] = ['text' => $request->user];
        $contents[] = ['role' => 'user', 'parts' => $parts];
        return $contents;
    }

    public function payload(AiRequest $request, array $messages, string $model): array
    {
        $config = ['maxOutputTokens' => $request->maxOutputTokens];
        if (isset($request->outputSchema)) {
            $config['responseMimeType'] = 'application/json';
            $config['responseJsonSchema'] = $request->outputSchema;
        }
        $payload = [
            'systemInstruction' => ['parts' => [['text' => $request->system]]],
            'contents' => $messages,
            'generationConfig' => $config,
        ];
        if (count($request->tools) > 0) {
            $payload['tools'] = [['functionDeclarations' => array_map(function (array $tool) {
                return [
                    'name' => strval($tool['name']),
                    'description' => strval($tool['description'] ?? ''),
                    'parametersJsonSchema' => $tool['input_schema'] ?? ['type' => 'object', 'properties' => new \stdClass()],
                ];
            }, $request->tools)]];
        }
        return $payload;
    }

    public function parse(array $json): array
    {
        $candidate = is_array($json['candidates'][0] ?? null) ? $json['candidates'][0] : null;
        $content = is_array($candidate['content'] ?? null) ? $candidate['content'] : ['role' => 'model', 'parts' => []];
        $finish = isset($candidate['finishReason']) ? strval($candidate['finishReason']) : null;
        $blocked = isset($json['promptFeedback']['blockReason']) ? strval($json['promptFeedback']['blockReason']) : null;
        $texts = [];
        $calls = [];
        foreach ((array)($content['parts'] ?? []) as $index => $part) {
            if (!is_array($part)) {
                continue;
            }
            if (isset($part['functionCall']['name'])) {
                $calls[] = [
                    'id' => strval($part['functionCall']['id'] ?? ('call_' . $index)),
                    'name' => strval($part['functionCall']['name']),
                    'input' => static::inputOf($part['functionCall']['args'] ?? []),
                ];
            } elseif (isset($part['text']) && empty($part['thought'])) {
                $texts[] = strval($part['text']);
            }
        }
        $stop = match (true) {
            // the request itself was blocked (no candidate), or the answer was stopped for safety
            !is_null($blocked), in_array($finish, static::REFUSALS, true) => static::REFUSAL,
            count($calls) > 0 => static::TOOL_USE,
            $finish === 'MAX_TOKENS' => static::MAX_TOKENS,
            $finish === 'STOP', $finish === null && !is_null($candidate) => static::END,
            default => static::OTHER,
        };
        return [
            'stop' => $stop,
            'reason' => $finish ?? $blocked,
            'text' => implode('', $texts),
            'calls' => $calls,
            'usage' => static::usageOf($json['usageMetadata'] ?? null),
            'model' => strval($json['modelVersion'] ?? ''),
            'id' => isset($json['responseId']) ? strval($json['responseId']) : null,
            'category' => $stop === static::REFUSAL ? ($blocked ?? $finish) : null,
            'raw' => $content,
        ];
    }

    protected function withToolResults(array $messages, array $turn, array $results): array
    {
        $content = is_array($turn['raw']) ? $turn['raw'] : [];
        $content['role'] = 'model';
        // an empty object decoded as an empty array: sent again as an object
        foreach ((array)($content['parts'] ?? []) as $index => $part) {
            if (is_array($part) && isset($part['functionCall']) && empty($part['functionCall']['args'])) {
                $content['parts'][$index]['functionCall']['args'] = new \stdClass();
            }
        }
        $messages[] = $content;
        $parts = [];
        foreach ($results as $result) {
            $response = ['name' => $result['call']['name'], 'response' => $result['error'] ? ['error' => $result['content']] : ['result' => $result['content']]];
            if (!str_starts_with($result['call']['id'], 'call_')) {
                $response['id'] = $result['call']['id'];
            }
            $parts[] = ['functionResponse' => $response];
        }
        $messages[] = ['role' => 'user', 'parts' => $parts];
        return $messages;
    }

    /**
     * The tokens used (the cached input apart; the thoughts are counted as output, as the prices count them).
     */
    public static function usageOf(mixed $usage): AiUsage
    {
        if (!is_array($usage)) {
            return new AiUsage();
        }
        $cached = intval($usage['cachedContentTokenCount'] ?? 0);
        $input = intval($usage['promptTokenCount'] ?? 0);
        return new AiUsage(
            max(0, $input - $cached),
            intval($usage['candidatesTokenCount'] ?? 0) + intval($usage['thoughtsTokenCount'] ?? 0),
            $cached,
            0
        );
    }
}
