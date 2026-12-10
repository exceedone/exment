<?php

namespace Exceedone\Exment\Services\Site;

use Exceedone\Exment\Model\System;

/**
 * The settings of a theme (ISS03027): theme.json "settings" names the values a site sets for the
 * theme on the appearance page (a company name, the links of the footer...), and the views of the
 * theme read them with Theme::setting().
 *
 *   "settings": {
 *     "company_name": {"type": "text", "label": "会社名", "label_en": "Company name", "default": ""},
 *     "footer_links": {"type": "links", "label": "フッターのリンク", "help": "..."}
 *   }
 *
 * The types: text, textarea, url, color, boolean, links (a list of a label and a URL). A child
 * theme adds to the settings of its parents and may change one of them. The values are kept on the
 * system settings (site_theme_settings), for each theme, and checked by their type when saved and
 * when read: a view never gets a value of another type, a URL that is not http(s) or a path, or a
 * text longer than its limit.
 */
class ThemeSettings
{
    public const TYPES = ['text', 'textarea', 'url', 'color', 'boolean', 'links'];

    /** At most this many settings in a theme, and links in a value of the type links. */
    public const MAX_SETTINGS = 30;
    public const MAX_LINKS = 10;

    public const MAX_TEXT = 200;
    public const MAX_TEXTAREA = 2000;
    public const MAX_URL = 500;

    /**
     * The settings of a theme, its parents' first (the child over them).
     *
     * @return array<string, array{type: string, default: mixed, definition: array<string, mixed>}>
     */
    public static function definitions(?string $theme = null): array
    {
        $theme = $theme ?? Theme::activeName();
        $settings = [];
        foreach (array_reverse(Theme::chain($theme)) as $folder) {
            $list = Theme::definition($folder)['settings'] ?? [];
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $key => $definition) {
                $key = strval($key);
                if (!static::isKey($key) || !is_array($definition)) {
                    continue;
                }
                $type = strval($definition['type'] ?? 'text');
                if (!in_array($type, static::TYPES, true)) {
                    continue;
                }
                if (!isset($settings[$key]) && count($settings) >= static::MAX_SETTINGS) {
                    continue;
                }
                $settings[$key] = [
                    'type' => $type,
                    'default' => static::clean($type, $definition['default'] ?? null),
                    'definition' => $definition,
                ];
            }
        }
        return $settings;
    }

    public static function isKey(string $key): bool
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $key) === 1;
    }

    /**
     * The values of a theme: those saved, checked by their type, else the defaults.
     *
     * @return array<string, mixed>
     */
    public static function values(?string $theme = null): array
    {
        $theme = $theme ?? Theme::activeName();
        $saved = static::saved()[$theme] ?? [];
        $values = [];
        foreach (static::definitions($theme) as $key => $setting) {
            $values[$key] = array_key_exists($key, $saved) ? static::clean($setting['type'], $saved[$key]) : $setting['default'];
        }
        return $values;
    }

    /**
     * One value of the theme used on the site (null when the theme has no such setting).
     *
     * @param mixed $default
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        $values = static::values();
        return array_key_exists($key, $values) ? $values[$key] : $default;
    }

    /**
     * Save the values of a theme from the input of the appearance page (the keys it does not have
     * are dropped; each value is checked by its type).
     *
     * @param array<string, mixed> $input
     */
    public static function save(string $theme, array $input): void
    {
        $values = [];
        foreach (static::definitions($theme) as $key => $setting) {
            $raw = $input[$key] ?? null;
            if ($setting['type'] === 'links' && is_string($raw)) {
                $raw = static::parseLinks($raw);
            }
            $values[$key] = static::clean($setting['type'], $raw);
        }
        $all = static::saved();
        $all[$theme] = $values;
        System::site_theme_settings($all);
        System::clearCache();
    }

    /**
     * Lines of "label | URL" (the input of a value of the type links).
     *
     * @return array<int, array{label: string, url: string}>
     */
    public static function parseLinks(string $text): array
    {
        $links = [];
        // "u": without it \R also takes the byte 0x85 inside a character of UTF-8 (内 is E5 86 85)
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = explode('|', $line, 2);
            $links[] = ['label' => trim($parts[0]), 'url' => trim($parts[1] ?? '')];
        }
        return $links;
    }

    /**
     * Links as the lines of their input.
     *
     * @param mixed $links
     */
    public static function linksText($links): string
    {
        $lines = [];
        foreach (static::clean('links', $links) as $link) {
            $lines[] = $link['label'] . ' | ' . $link['url'];
        }
        return implode("\n", $lines);
    }

    /**
     * A value checked by its type.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function clean(string $type, $value)
    {
        switch ($type) {
            case 'boolean':
                return boolval(is_string($value) ? in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true) : $value);
            case 'color':
                $value = is_scalar($value) ? trim(strval($value)) : '';
                return preg_match('/\A#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})\z/', $value) === 1 ? strtolower($value) : '';
            case 'url':
                return static::cleanUrl($value);
            case 'textarea':
                return mb_substr(is_scalar($value) ? strval($value) : '', 0, static::MAX_TEXTAREA);
            case 'links':
                $links = [];
                foreach (is_array($value) ? $value : [] as $link) {
                    if (!is_array($link) || count($links) >= static::MAX_LINKS) {
                        continue;
                    }
                    $label = mb_substr(trim(is_scalar($link['label'] ?? null) ? strval($link['label']) : ''), 0, static::MAX_TEXT);
                    $url = static::cleanUrl($link['url'] ?? null);
                    if ($label !== '' && $url !== '') {
                        $links[] = ['label' => $label, 'url' => $url];
                    }
                }
                return $links;
            default:
                return mb_substr(trim(is_scalar($value) ? strval($value) : ''), 0, static::MAX_TEXT);
        }
    }

    /**
     * An http(s) URL, or a path of the site ("/..."); anything else (javascript:, data:, "//host")
     * is empty.
     *
     * @param mixed $value
     */
    protected static function cleanUrl($value): string
    {
        $value = is_scalar($value) ? trim(strval($value)) : '';
        if ($value === '' || mb_strlen($value) > static::MAX_URL || preg_match('/[\x00-\x1f\s]/u', $value) !== 0) {
            return '';
        }
        // a backslash: browsers read "/\host" as "//host" (another site)
        if (str_contains($value, '\\')) {
            return '';
        }
        if (preg_match('#\A/(?!/)#', $value) === 1) {
            return $value;
        }
        $scheme = strtolower(strval(parse_url($value, PHP_URL_SCHEME)));
        return in_array($scheme, ['http', 'https'], true) && !is_null(parse_url($value, PHP_URL_HOST)) ? $value : '';
    }

    /**
     * The values saved, by theme.
     *
     * @return array<string, array<string, mixed>>
     */
    protected static function saved(): array
    {
        try {
            $saved = System::site_theme_settings();
        } catch (\Throwable $e) {
            return [];
        }
        // the system settings may give the JSON as objects: arrays all the way down
        $saved = is_string($saved) ? json_decode($saved, true) : json_decode(strval(json_encode($saved)), true);
        return is_array($saved) ? array_filter($saved, 'is_array') : [];
    }
}
