<?php

namespace Exceedone\Exment\Services\Ai;

use Illuminate\Support\Facades\Http;

/**
 * An AI of the site's own key (BYO AI) that reads a document (ISS03119, stage 2b: AI-OCR with BYO
 * AI): which providers and models can read images and PDFs, and the call itself.
 *
 * - the providers: those of BYO AI that can read images (now Anthropic only, the only provider of
 *   BYO AI in Exment: AiProviders). The models: config exment.ai_agent.vision_models (the
 *   capability flag); a model not there is never given a document.
 * - the call: POST {base}/v1/messages of Anthropic, with the key of BYO AI (AiProviders), over HTTP
 *   (the package anthropic-ai/sdk of the AI workers is not needed for AI-OCR). One user message: the
 *   document (an image, or a PDF as a document block) and the text of the request; the answer is a
 *   JSON object (output_config.format: json_schema).
 * - never sent: the name of the file (only its bytes and their media type).
 *
 * Only this class knows the shape of the request to the provider.
 */
class AiVision
{
    public const ANTHROPIC = AnthropicProvider::NAME;

    /** The providers that can read a document. */
    public const PROVIDERS = [self::ANTHROPIC];

    public const ANTHROPIC_BASE_URL = 'https://api.anthropic.com';
    public const ANTHROPIC_VERSION = '2026-10-21';

    /** The media types Anthropic reads, by extension (an image, or a PDF). */
    public const MEDIA_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
    ];

    /** The largest image (the limit of the service), and the largest PDF (a request is 32 MB at most, in base64). */
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
    public const MAX_PDF_BYTES = 20 * 1024 * 1024;

    /**
     * The provider of BYO AI of the settings.
     */
    public static function provider(): string
    {
        $provider = strval(config('exment.ai_agent.provider', self::ANTHROPIC));
        return $provider === '' ? self::ANTHROPIC : $provider;
    }

    /**
     * The models that can read a document (the capability flag of the settings).
     *
     * @return array<int, string>
     */
    public static function visionModels(): array
    {
        $models = config('exment.ai_agent.vision_models', []);
        $models = is_array($models) ? $models : explode(',', strval($models));
        $out = [];
        foreach ($models as $model) {
            $model = trim(strval($model));
            if ($model !== '' && preg_match('/\A[A-Za-z0-9._\-]+\z/', $model) === 1) {
                $out[] = $model;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Whether a provider and a model can read a document.
     */
    public static function canRead(string $provider, string $model): bool
    {
        return in_array($provider, static::PROVIDERS, true) && in_array($model, static::visionModels(), true);
    }

    /**
     * The models that may be chosen for AI-OCR: the provider of the settings can read documents,
     * the model can, and the guard of BYO AI allows both.
     *
     * @return array<int, string>
     */
    public static function selectableModels(): array
    {
        $provider = static::provider();
        if (!in_array($provider, static::PROVIDERS, true) || !AiGuard::providerAllowed($provider)) {
            return [];
        }
        return array_values(array_filter(static::visionModels(), fn ($model) => AiGuard::modelAllowed($model)));
    }

    /**
     * The media type of an extension (null: not read).
     */
    public static function mediaType(string $extension): ?string
    {
        return static::MEDIA_TYPES[strtolower($extension)] ?? null;
    }

    /**
     * The largest file of an extension.
     */
    public static function maxBytes(string $extension): int
    {
        return static::mediaType($extension) === 'application/pdf' ? static::MAX_PDF_BYTES : static::MAX_IMAGE_BYTES;
    }

    /**
     * Read a document: the instructions, the document and the request go in; the JSON object of the
     * answer, the model and the usage come out.
     *
     * @param array<string, mixed> $schema the JSON schema of the answer (an object)
     * @return array{data: array<string, mixed>, model: string, usage: AiUsage}
     * @throws AiProviderException the key is missing, the service refused or could not be reached, or the answer is not of the form asked
     */
    public static function read(string $model, string $system, string $contents, string $mediaType, string $text, array $schema): array
    {
        if (!static::canRead(static::provider(), $model)) {
            throw new AiProviderException(AiProviderException::UNKNOWN_PROVIDER, 'The model "' . $model . '" cannot read a document.');
        }
        $key = AiProviders::anthropicKey();
        if (!isset($key)) {
            throw new AiProviderException(AiProviderException::NO_KEY, 'No key of the AI: set EXMENT_AI_ANTHROPIC_API_KEY on the server, or save one on the screen.');
        }
        $source = ['type' => 'base64', 'media_type' => $mediaType, 'data' => base64_encode($contents)];
        $body = [
            'model' => $model,
            'max_tokens' => max(1, intval(config('exment.ai_agent.ocr_max_output_tokens', 8000))),
            'system' => $system,
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => $mediaType === 'application/pdf' ? 'document' : 'image', 'source' => $source],
                    ['type' => 'text', 'text' => $text],
                ],
            ]],
            'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema]],
        ];
        $timeout = max(1, intval(config('exment.ai_agent.ocr_timeout', 120)));
        $base = trim(strval(config('exment.ai_agent.anthropic.base_url', '')));
        $url = rtrim($base === '' ? static::ANTHROPIC_BASE_URL : $base, '/') . '/v1/messages';
        try {
            $response = Http::withHeaders([
                'x-api-key' => $key,
                'anthropic-version' => static::ANTHROPIC_VERSION,
            ])->acceptJson()->asJson()
                ->timeout($timeout)
                ->connectTimeout(min(10, $timeout))
                ->withoutRedirecting()
                ->post($url, $body);
        } catch (\Throwable $e) {
            $reason = str_contains(get_class($e), 'Timeout') || str_contains($e->getMessage(), 'timed out') ? AiProviderException::TIMEOUT : AiProviderException::CONNECTION;
            throw new AiProviderException($reason, get_class($e), $e);
        }
        $json = json_decode($response->body(), true);
        $status = $response->status();
        if ($status < 200 || $status >= 300) {
            $reason = match (true) {
                $status === 401, $status === 403 => AiProviderException::AUTH,
                $status === 429 => AiProviderException::RATE_LIMIT,
                $status >= 500 => AiProviderException::UNAVAILABLE,
                default => AiProviderException::API,
            };
            $message = is_array($json) && is_string($json['error']['message'] ?? null) ? strval($json['error']['message']) : '';
            $message = mb_substr(preg_replace('/sk-ant-[A-Za-z0-9_\-]+/', '***', $message) ?? '', 0, AnthropicProvider::MESSAGE_LENGTH);
            throw new AiProviderException($reason, 'HTTP ' . $status . ($message !== '' ? ': ' . $message : ''));
        }
        if (!is_array($json)) {
            throw new AiProviderException(AiProviderException::API, 'The answer is not JSON.');
        }
        $usage = new AiUsage(
            intval($json['usage']['input_tokens'] ?? 0),
            intval($json['usage']['output_tokens'] ?? 0),
            intval($json['usage']['cache_read_input_tokens'] ?? 0),
            intval($json['usage']['cache_creation_input_tokens'] ?? 0),
        );
        $stopReason = strval($json['stop_reason'] ?? '');
        if ($stopReason === 'refusal') {
            throw new AiProviderException(AiProviderException::API, 'refused');
        }
        if ($stopReason !== 'end_turn' && $stopReason !== 'stop_sequence') {
            throw new AiProviderException(AiProviderException::API, 'stopped: ' . mb_substr($stopReason, 0, 50));
        }
        $texts = [];
        foreach ((array)($json['content'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text') {
                $texts[] = strval($block['text'] ?? '');
            }
        }
        $data = json_decode(implode('', $texts), true);
        if (!is_array($data) || (array_is_list($data) && count($data) > 0)) {
            throw new AiProviderException(AiProviderException::API, 'The answer is not of the form asked.');
        }
        return ['data' => $data, 'model' => strval($json['model'] ?? $model), 'usage' => $usage];
    }
}
