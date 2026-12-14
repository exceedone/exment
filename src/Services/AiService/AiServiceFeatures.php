<?php

namespace Exceedone\Exment\Services\AiService;

use Exceedone\Exment\Model\System;

/**
 * Which AI each feature uses (ISS03119, stage 2): the AI of exments.com ("service", with the token
 * of the site) or the AI of the site's own key ("byo", BYO AI). Chosen by the system administrators
 * on the page "exments.com AI", feature by feature; only the features already wired to the service
 * are there (AI-OCR now; the chatbot, the assistant and the search of the files in the next stages).
 *
 * "byo" by default: nothing goes to exments.com until an administrator chooses it (and the feature
 * "exments.com AI connection" is on).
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
}
