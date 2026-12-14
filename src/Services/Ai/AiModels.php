<?php

namespace Exceedone\Exment\Services\Ai;

use Exceedone\Exment\Model\System;

/**
 * The models of each provider of BYO AI and what each can do (ISS03119): read images
 * (documents), read PDFs (pdf), and call tools and answer in a JSON form (tools: the AI workers).
 *
 * - anthropic: the models of the settings (config exment.ai_agent: the model, the prices, the
 *   vision_models); every Claude model calls tools.
 * - openai (OpenAI and the APIs of the same form: Ollama, vLLM, LM Studio...), gemini: the list
 *   saved on the screen (the AI guard page). Not saved yet: the models of the settings
 *   (config exment.ai_agent.openai.models, gemini.models); for OpenAI-compatible with another
 *   base URL (a local LLM), none: Exment cannot know what a model there can do, so the
 *   administrator writes the models and ticks what each can do.
 *
 * A model that cannot read documents is not in the list of AI-OCR; one without tools cannot be
 * the model of the AI workers. The screen settings (system setting ai_providers, JSON): the
 * provider chosen, and by provider its base URL, the model of the AI workers and its models.
 */
class AiModels
{
    /** The system setting of the screen. */
    public const SETTING = 'ai_providers';

    public const DOCUMENTS = 'documents';
    public const PDF = 'pdf';
    public const TOOLS = 'tools';
    public const CAPABILITIES = [self::DOCUMENTS, self::PDF, self::TOOLS];

    /** The providers whose models are saved on the screen. */
    public const SCREEN_PROVIDERS = [OpenAiProvider::NAME, GeminiProvider::NAME];

    /** The most models of a provider on the screen. */
    public const MAX_MODELS = 30;

    /** The longest name of a model. */
    public const MAX_ID = 100;

    /**
     * Whether a text is the name of a model: letters, digits and . _ - : / (as gpt-6.2-sol,
     * llama3.2:3b, Qwen/Qwen2.5-VL-7B-Instruct).
     */
    public static function validId(string $model): bool
    {
        return $model !== '' && mb_strlen($model) <= static::MAX_ID && preg_match('/\A[A-Za-z0-9._:\/\-]+\z/', $model) === 1;
    }

    /**
     * The settings saved on the screen.
     *
     * @return array<string, mixed>
     */
    public static function settings(): array
    {
        try {
            $saved = System::ai_providers();
        } catch (\Throwable $e) {
            $saved = null;
        }
        $saved = is_object($saved) ? json_decode(strval(json_encode($saved)), true) : $saved;
        return is_array($saved) ? $saved : [];
    }

    /**
     * The provider chosen on the screen ('' : none).
     */
    public static function screenProvider(): string
    {
        $provider = strval(static::settings()['provider'] ?? '');
        return in_array($provider, AiProviders::PROVIDERS, true) ? $provider : '';
    }

    /**
     * What the screen saved for a provider.
     *
     * @return array<string, mixed>
     */
    public static function screen(string $provider): array
    {
        $value = static::settings()[$provider] ?? [];
        return is_array($value) ? $value : [];
    }

    /**
     * The models of a provider (the provider of the settings when none is given), with what each can do.
     *
     * @return array<string, array{documents: bool, pdf: bool, tools: bool}>
     */
    public static function list(?string $provider = null): array
    {
        $provider = $provider ?? AiProviders::providerName();
        // Anthropic, and a provider given by a test or a plugin: the models of the settings
        if (!in_array($provider, static::SCREEN_PROVIDERS, true)) {
            return static::anthropicModels();
        }
        $screen = static::screen($provider);
        if (array_key_exists('models', $screen) && is_array($screen['models'])) {
            return static::normalize($screen['models']);
        }
        // not saved yet: the models of the settings (none for a local LLM: its models are not known)
        if ($provider === OpenAiProvider::NAME && !AiProviders::isOpenAiHost(AiProviders::baseUrl($provider))) {
            return [];
        }
        return static::normalize((array)config('exment.ai_agent.' . $provider . '.models', []));
    }

    /**
     * The names of the models of a provider.
     *
     * @return array<int, string>
     */
    public static function names(?string $provider = null): array
    {
        return array_map('strval', array_keys(static::list($provider)));
    }

    /**
     * Whether a model of a provider can do something (DOCUMENTS, PDF, TOOLS).
     */
    public static function can(?string $provider, string $model, string $capability): bool
    {
        $list = static::list($provider);
        return boolval($list[$model][$capability] ?? false);
    }

    /**
     * The models of Anthropic: those of the settings; the vision_models read images and PDFs.
     *
     * @return array<string, array{documents: bool, pdf: bool, tools: bool}>
     */
    protected static function anthropicModels(): array
    {
        $vision = AiVision::visionModels();
        $models = [strval(config('exment.ai_agent.model') ?: AiProviders::DEFAULT_MODEL)];
        $models = array_merge($models, array_map('strval', array_keys((array)config('exment.ai_agent.prices', []))), $vision);
        $out = [];
        foreach ($models as $model) {
            $model = trim($model);
            if (static::validId($model) && !isset($out[$model])) {
                $read = in_array($model, $vision, true);
                $out[$model] = [static::DOCUMENTS => $read, static::PDF => $read, static::TOOLS => true];
            }
        }
        return $out;
    }

    /**
     * The models as a list keyed by name: from rows ([{id, documents, pdf, tools}]) or from a map
     * (name => {documents, pdf, tools}). A name that is not a model name is left out; PDF only with
     * documents.
     *
     * @param array<mixed> $rows
     * @return array<string, array{documents: bool, pdf: bool, tools: bool}>
     */
    public static function normalize(array $rows): array
    {
        $out = [];
        foreach ($rows as $key => $row) {
            $row = is_array($row) ? $row : [];
            $id = trim(strval(is_string($key) ? $key : ($row['id'] ?? '')));
            if (!static::validId($id) || isset($out[$id]) || count($out) >= static::MAX_MODELS) {
                continue;
            }
            $documents = boolval($row[static::DOCUMENTS] ?? false);
            $out[$id] = [
                static::DOCUMENTS => $documents,
                static::PDF => $documents && boolval($row[static::PDF] ?? false),
                static::TOOLS => boolval($row[static::TOOLS] ?? false),
            ];
        }
        return $out;
    }

    /**
     * Save the settings of the screen (as they are given: AiGuardController checks them).
     *
     * @param array<string, mixed> $settings
     */
    public static function save(array $settings): void
    {
        System::ai_providers($settings);
    }
}
