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
 */
class AiServiceFeatures
{
    public const OCR = 'ocr';

    /** The features wired to the service, with their system setting. */
    public const SETTINGS = [
        self::OCR => 'ai_service_ocr',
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
        }
    }

    protected static function read(string $setting): string
    {
        switch ($setting) {
            case 'ai_service_ocr':
                return strval(System::ai_service_ocr());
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
     * Whether a feature reads with the AI of the site's own key now (AI-OCR only): set to byo, the
     * AI workers on, a model that reads images chosen and still allowed, the site not stopped, and a key.
     */
    public static function usesByo(string $feature): bool
    {
        if ($feature !== static::OCR || static::choice($feature) !== static::BYO || !AiAgents::enabled()) {
            return false;
        }
        $model = static::byoOcrModel();
        if ($model === '' || !in_array($model, AiVision::selectableModels(), true)) {
            return false;
        }
        return AiGuard::siteStopped() === null && AiProviders::anthropicKey() !== null;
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
        try {
            return trim(strval(System::ai_ocr_byo_model() ?? ''));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Save the model of AI-OCR with BYO AI: one of the models that may be chosen, else none.
     */
    public static function saveByoOcrModel(?string $model): void
    {
        $model = trim(strval($model));
        System::ai_ocr_byo_model($model !== '' && in_array($model, AiVision::selectableModels(), true) ? $model : '');
    }
}
