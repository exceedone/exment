<?php

namespace Exceedone\Exment\Services\AiService;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\AiAgent\AiAgents;

/**
 * Which AI each feature uses (ISS03119, stage 2): the AI of exments.com ("service", with the token
 * of the site) or the AI of the site's own key ("byo", BYO AI). Chosen by the system administrators
 * on the page "exments.com AI", feature by feature; only the features already wired to the service
 * are there (AI-OCR now; the chatbot, the assistant and the search of the files in the next stages).
 *
 * "byo" by default: nothing goes to exments.com until an administrator chooses it (and the feature
 * "exments.com AI connection" is on).
 *
 * AI-OCR with BYO AI (stage 2b) is off too until a system administrator turns it on: the feature of
 * the AI workers (BYO AI on the server) is on, and a model that reads images is chosen for AI-OCR on
 * the page of the guard of BYO AI (empty by default). The guard (the site stopped, the providers and
 * the models allowed) and the key of BYO AI apply.
 *
 * The chatbot (stage 3, no search of the files yet) is chosen the same way: off until a system
 * administrator chooses the AI of exments.com for it (the connection on), or a model of BYO AI for it
 * on the page of the guard of BYO AI (the AI workers on; empty by default).
 */
class AiServiceFeatures
{
    public const OCR = 'ocr';
    public const CHATBOT = 'chatbot';

    /** The features wired to the service, with their system setting. */
    public const SETTINGS = [
        self::OCR => 'ai_service_ocr',
        self::CHATBOT => 'ai_service_chatbot',
    ];

    /** The system setting of the model of BYO AI of each feature ('' : none chosen, off). */
    public const BYO_MODEL_SETTINGS = [
        self::OCR => 'ai_ocr_byo_model',
        self::CHATBOT => 'ai_chatbot_byo_model',
    ];

    public const SERVICE = 'service';
    public const BYO = 'byo';
    public const CHOICES = [self::SERVICE, self::BYO];

    /**
     * The AI a feature uses: service or byo (byo for a feature not wired, or not chosen).
     */
    public static function choice(string $feature): string
    {
        $setting = static::SETTINGS[$feature] ?? null;
        if (is_null($setting)) {
            return static::BYO;
        }
        $value = static::read($setting);
        return in_array($value, static::CHOICES, true) ? $value : static::BYO;
    }

    public static function save(string $feature, string $choice): void
    {
        $setting = static::SETTINGS[$feature] ?? null;
        if (is_null($setting)) {
            throw new \InvalidArgumentException("No feature \"$feature\" of the AI service.");
        }
        $choice = in_array($choice, static::CHOICES, true) ? $choice : static::BYO;
        switch ($setting) {
            case 'ai_service_ocr':
                System::ai_service_ocr($choice);
                break;
            case 'ai_service_chatbot':
                System::ai_service_chatbot($choice);
                break;
        }
    }

    protected static function read(string $setting): string
    {
        switch ($setting) {
            case 'ai_service_ocr':
                return strval(System::ai_service_ocr());
            case 'ai_service_chatbot':
                return strval(System::ai_service_chatbot());
        }
        return '';
    }

    /**
     * Whether a feature sends to the AI of exments.com now: the connection is on and the feature is
     * set to it.
     */
    public static function usesService(string $feature): bool
    {
        return AiService::enabled() && static::choice($feature) === static::SERVICE;
    }

    /**
     * Whether a feature uses the AI of the site's own key now (AI-OCR, the chatbot): set to byo, the
     * AI workers on, a model chosen for it and still allowed (AI-OCR: one that reads images), the site
     * not stopped, and a key.
     */
    public static function usesByo(string $feature): bool
    {
        if (!array_key_exists($feature, static::BYO_MODEL_SETTINGS) || static::choice($feature) !== static::BYO) {
            return false;
        }
        // the model first: nothing chosen (the default) costs nothing more
        $model = static::byoModel($feature);
        if ($model === '' || !AiAgents::enabled() || !in_array($model, static::byoModels($feature), true)) {
            return false;
        }
        return AiGuard::siteStopped() === null && AiProviders::anthropicKey() !== null;
    }

    /**
     * The models of BYO AI a feature may use: AI-OCR, those that read images (AiVision); the
     * chatbot, those the settings know (their prices, and the model of the settings); both only
     * when the guard of BYO AI allows the provider and the model.
     *
     * @return array<int, string>
     */
    public static function byoModels(string $feature): array
    {
        if ($feature === static::OCR) {
            return AiVision::selectableModels();
        }
        if ($feature !== static::CHATBOT) {
            return [];
        }
        $provider = AiVision::provider();
        if ($provider !== AiVision::ANTHROPIC || !AiGuard::providerAllowed($provider)) {
            return [];
        }
        $models = array_map('strval', array_keys((array)config('exment.ai_agent.prices', [])));
        $models[] = strval(config('exment.ai_agent.model', AiProviders::DEFAULT_MODEL));
        $out = [];
        foreach ($models as $model) {
            $model = trim($model);
            if ($model !== '' && preg_match('/\A[A-Za-z0-9._\-]+\z/', $model) === 1 && AiGuard::modelAllowed($model)) {
                $out[] = $model;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * The model of BYO AI of a feature ('' : none chosen).
     */
    public static function byoModel(string $feature): string
    {
        $setting = static::BYO_MODEL_SETTINGS[$feature] ?? null;
        if (is_null($setting)) {
            return '';
        }
        try {
            return trim(strval(($setting === 'ai_chatbot_byo_model' ? System::ai_chatbot_byo_model() : System::ai_ocr_byo_model()) ?? ''));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Save the model of BYO AI of a feature: one of the models it may use, else none.
     */
    public static function saveByoModel(string $feature, ?string $model): void
    {
        $setting = static::BYO_MODEL_SETTINGS[$feature] ?? null;
        if (is_null($setting)) {
            throw new \InvalidArgumentException("No feature \"$feature\" of BYO AI.");
        }
        $model = trim(strval($model));
        $model = $model !== '' && in_array($model, static::byoModels($feature), true) ? $model : '';
        if ($setting === 'ai_chatbot_byo_model') {
            System::ai_chatbot_byo_model($model);
            return;
        }
        System::ai_ocr_byo_model($model);
    }

    /**
     * The AI a feature uses now: service, byo, or null (none: the feature is not there).
     */
    public static function via(string $feature): ?string
    {
        if (static::usesService($feature)) {
            return static::SERVICE;
        }
        return static::usesByo($feature) ? static::BYO : null;
    }

    /**
     * The model of AI-OCR with BYO AI ('' : none chosen).
     */
    public static function byoOcrModel(): string
    {
        return static::byoModel(static::OCR);
    }

    /**
     * Save the model of AI-OCR with BYO AI: one of the models that may be chosen, else none.
     */
    public static function saveByoOcrModel(?string $model): void
    {
        static::saveByoModel(static::OCR, $model);
    }
}
