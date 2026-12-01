<?php

namespace Exceedone\Exment\Services;

/**
 * A text of PHP (a translation, a title of a setting, an address) as a string of JavaScript, its
 * quotes included: a " or ' in a translation, a </script> or a line break never ends the string or
 * the script. Use it in place of "{$text}" in a script.
 */
class JsString
{
    public const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * @param mixed $text
     */
    public static function of($text): string
    {
        $json = json_encode(is_scalar($text) || is_null($text) ? strval($text) : '', static::FLAGS | JSON_INVALID_UTF8_SUBSTITUTE);
        return $json === false ? '""' : $json;
    }

    /**
     * @param array<string, mixed> $texts
     * @return array<string, string> each as a string of JavaScript
     */
    public static function all(array $texts): array
    {
        return array_map([static::class, 'of'], $texts);
    }
}
