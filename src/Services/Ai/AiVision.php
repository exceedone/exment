<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * Reading documents with an AI (AI-OCR): the models that read images and PDFs, the files read, and
 * the models a feature may choose.
 *
 * - the models: config exment.ai_agent.vision_models (the capability flag of the models). The
 *   provider says whether it reads documents with a model (AiReadsDocuments); a provider or a model
 *   that does not is never given a document.
 * - the guard of BYO AI (AiGuard) allows the provider and the model.
 * - never sent: the name of the file (only its bytes and their media type).
 */
class AiVision
{
    /** The media types read, by extension (an image, or a PDF). */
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
     * The models that read documents (the capability flag of the settings).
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
     * Whether a provider reads documents with a model.
     */
    public static function canRead(AiProvider $provider, string $model): bool
    {
        return $provider instanceof AiReadsDocuments && $provider->readsDocuments($model);
    }

    /**
     * The models that may be chosen to read documents: the provider of the settings reads documents
     * with them, and the guard of BYO AI allows the provider and the model.
     *
     * @return array<int, string>
     */
    public static function selectableModels(): array
    {
        try {
            $provider = AiProviders::make();
        } catch (AiProviderException $e) {
            return [];
        }
        if (!AiGuard::providerAllowed($provider->name())) {
            return [];
        }
        $models = in_array($provider->name(), AiModels::SCREEN_PROVIDERS, true) ? AiModels::names($provider->name()) : static::visionModels();
        return array_values(array_filter($models, fn ($model) => static::canRead($provider, $model) && AiGuard::modelAllowed($model)));
    }

    /**
     * Whether a provider reads a document of a media type with a model: a PDF only when the
     * provider says it reads PDFs with it (AiReadsPdf; a provider without it reads them).
     */
    public static function canReadType(AiProvider $provider, string $model, string $mediaType): bool
    {
        if (!static::canRead($provider, $model)) {
            return false;
        }
        return $mediaType !== 'application/pdf' || !($provider instanceof AiReadsPdf) || $provider->readsPdf($model);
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
     * Whether a file can be read: its extension, and its size.
     */
    public static function supports(string $filename, int $size): bool
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return !is_null(static::mediaType($extension)) && $size > 0 && $size <= static::maxBytes($extension);
    }
}
