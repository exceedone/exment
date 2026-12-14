<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * An AI of the site's own key (BYO AI) that reads a document (ISS03119, stage 2b: AI-OCR with BYO
 * AI): which providers and models can read images and PDFs, and the call itself.
 *
 * - the providers: those of BYO AI that can read images (now Anthropic only, the only provider of
 *   BYO AI in Exment: AiProviders). The models: config exment.ai_agent.vision_models (the
 *   capability flag); a model not there is never given a document.
 * - the call: through the provider of BYO AI, as the AI workers call it (AiProviders::make(), the
 *   package anthropic-ai/sdk, its key, timeout and retries). One user message: the document (an
 *   image, or a PDF as a document block, AiRequest::$attachments) and the text of the request; the
 *   answer is a JSON object (the form of the answer of AiRequest).
 * - never sent: the name of the file (only its bytes and their media type).
 */
class AiVision
{
    public const ANTHROPIC = AnthropicProvider::NAME;

    /** The providers that can read a document. */
    public const PROVIDERS = [self::ANTHROPIC];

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
     * Read a document through the provider of BYO AI (AiProviders::make(): the same client, key,
     * timeout, retries and limits as the AI workers; the package anthropic-ai/sdk not installed is
     * told the same way): the instructions, the document and the request go in; the JSON object of
     * the answer, the model and the usage come out. The fallback models of the settings are used only
     * when they read documents too and the guard allows them.
     *
     * @param array<string, mixed> $schema the JSON schema of the answer (an object)
     * @return array{data: array<string, mixed>, model: string, usage: AiUsage}
     * @throws AiProviderException the package or the key is missing, the service refused or could not be reached, or the answer is not of the form asked
     */
    public static function read(string $model, string $system, string $contents, string $mediaType, string $text, array $schema): array
    {
        if (!static::canRead(static::provider(), $model)) {
            throw new AiProviderException(AiProviderException::UNKNOWN_PROVIDER, 'The model "' . $model . '" cannot read a document.');
        }
        $fallbacks = array_values(array_intersect(
            AiGuard::allowedModels(AiProviders::fallbackModelsOf(config('exment.ai_agent.fallbacks', ''), $model)),
            static::visionModels()
        ));
        $request = AiProviders::request($system, $text, [], $schema, [
            'model' => $model,
            'fallbacks' => $fallbacks,
            'max_tool_calls' => 0,
        ]);
        $request->attachments = [['media_type' => $mediaType, 'data' => base64_encode($contents)]];
        $response = AiProviders::make()->run($request);
        if (!$response->ok() || !is_array($response->data)) {
            // refused, a limit of the settings, cut, or not the form asked: nothing filled
            throw new AiProviderException(AiProviderException::API, 'The document was not read: ' . $response->status);
        }
        return ['data' => $response->data, 'model' => $response->model !== '' ? $response->model : $model, 'usage' => $response->usage];
    }
}
