<?php

namespace Exceedone\Exment\Services\AiFeatures;

use Carbon\Carbon;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\UserSetting;
use Exceedone\Exment\Services\Ai\AiProviders;

/**
 * The consent of a person to AI-OCR (ISS03119): an image (or a PDF) cannot be masked, so it goes to
 * the AI as it is. The first time a person uses AI-OCR, the page says so ("The image is sent to the
 * AI as it is") and asks; the answer is kept for the person (the user settings: when, and where
 * the AI was then: the provider and the host of its address). Nothing is sent before it. The
 * consent is for that AI: when the provider or the host is another one now (as an AI inside the
 * company changed for a service outside), the person is asked again.
 */
class ByoAiOcrConsent
{
    /** The key of the user settings. */
    public const SETTING_KEY = 'byo_ai_ocr_image_consent';

    /**
     * Whether the person agreed already.
     */
    public static function given(?LoginUser $user = null): bool
    {
        $user = $user ?? \Exment::user();
        if (!isset($user)) {
            return false;
        }
        $value = static::saved($user);
        if (!is_array($value) || is_nullorempty($value['at'] ?? null)) {
            return false;
        }
        // agreed for the AI of then: another provider or another host now is asked again
        $now = static::destination();
        return strval($value['provider'] ?? '') === $now['provider'] && strval($value['host'] ?? '') === $now['host'];
    }

    /**
     * Where the image goes now: the provider of the settings and the host of its address (empty: not known).
     *
     * @return array{provider: string, host: string}
     */
    public static function destination(): array
    {
        $provider = AiFeatureCall::provider();
        $name = isset($provider) ? $provider->name() : '';
        $host = $name === '' ? '' : strtolower(strval(parse_url(AiProviders::baseUrl($name), PHP_URL_HOST)));
        return ['provider' => $name, 'host' => $host];
    }

    /**
     * What is kept for the person (read from the user settings of that person: not the settings of
     * the request, which are those of the login user).
     *
     * @return mixed
     */
    public static function saved(LoginUser $user)
    {
        try {
            $id = $user->getUserId();
            if (is_nullorempty($id)) {
                return null;
            }
            $setting = UserSetting::query()->where('base_user_id', $id)->first();
            return $setting instanceof UserSetting ? $setting->getSetting(static::SETTING_KEY) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Keep that the person agreed (when, and the provider and the host of then).
     */
    public static function give(?LoginUser $user = null): void
    {
        $user = $user ?? \Exment::user();
        if (!isset($user)) {
            return;
        }
        $now = static::destination();
        $user->setSettingValue(static::SETTING_KEY, [
            'at' => Carbon::now()->format('Y-m-d H:i:s'),
            'provider' => $now['provider'],
            'host' => $now['host'],
        ]);
    }

    /**
     * Forget it (the person is asked again).
     */
    public static function withdraw(?LoginUser $user = null): void
    {
        $user = $user ?? \Exment::user();
        if (!isset($user)) {
            return;
        }
        $user->setSettingValue(static::SETTING_KEY, null);
    }

    /**
     * The text the person agrees to.
     */
    public static function text(): string
    {
        return strval(exmtrans('byo_ai_security.consent.text'));
    }
}
