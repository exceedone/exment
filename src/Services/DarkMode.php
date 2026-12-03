<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\UserSetting as UserSettingKey;
use Illuminate\Support\Facades\Config;

/**
 * The dark mode of the modern design (ISS00357, stage 2). Off until it is turned on in Feature
 * management. Each user chooses: follow the OS (the default), light, or dark (personal settings);
 * <body> gets "exm-dark-auto" or "exm-dark", and vendor/exment/css/modern-dark.css changes the
 * values of the variables of modern.css only. Only with the modern design.
 */
class DarkMode
{
    public const FEATURE = 'dark_mode';

    public const AUTO = 'auto';
    public const LIGHT = 'light';
    public const DARK = 'dark';

    /** The choice of the user (empty: follow the OS). */
    public const SETTING_KEY = UserSettingKey::USER_SETTING . '.color_mode';

    public const CLASS_DARK = 'exm-dark';
    public const CLASS_AUTO = 'exm-dark-auto';

    /** Whether the login user may use it (the feature, the modern design). */
    public static function on(): bool
    {
        try {
            return \Exment::isModernUi() && Features::allowed(static::FEATURE);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @return array<string, string> the choices, with their names
     */
    public static function options(): array
    {
        return [
            static::AUTO => exmtrans('dark_mode.options.auto'),
            static::LIGHT => exmtrans('dark_mode.options.light'),
            static::DARK => exmtrans('dark_mode.options.dark'),
        ];
    }

    public static function isValid(?string $value): bool
    {
        return in_array($value, [static::AUTO, static::LIGHT, static::DARK], true);
    }

    /** What the login user uses. */
    public static function current(): string
    {
        $user = \Exment::user();
        $value = isset($user) ? $user->getSettingValue(static::SETTING_KEY) : null;
        return is_string($value) && static::isValid($value) ? $value : static::AUTO;
    }

    public static function save(?string $value): void
    {
        $user = \Exment::user();
        if (is_null($user)) {
            return;
        }
        $user->setSettingValue(static::SETTING_KEY, static::isValid($value) && $value !== static::AUTO ? $value : null);
    }

    /** The class of <body> (config admin.layout) for the page. */
    public static function applyLayout(): void
    {
        $layout = array_values(array_diff((array) config('admin.layout', []), [static::CLASS_DARK, static::CLASS_AUTO]));
        if (static::on()) {
            $mode = static::current();
            if ($mode === static::DARK) {
                $layout[] = static::CLASS_DARK;
            } elseif ($mode === static::AUTO) {
                $layout[] = static::CLASS_AUTO;
            }
        }
        Config::set('admin.layout', $layout);
    }
}
