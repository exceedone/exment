<?php

namespace Exceedone\Exment\Services\DataArchive;

/**
 * The json in the rows of an archive with its \uXXXX as the characters: "りんご" is "りんご".
 *
 * MariaDB keeps a json column as text, as PHP wrote it (json_encode writes the characters beyond
 * ASCII as \uXXXX); MySQL gives the characters back. The rows of an archive are written as they are
 * in the database, so the search of an archive made on MariaDB did not find Japanese text.
 * The archive itself is not changed: a row comes back exactly as it was.
 */
class JsonText
{
    /**
     * $text with its \uXXXX written as the characters, when $text is a json object or array; else $text as it is.
     * The quote, the backslash, the control characters, U+2028, U+2029 and a lone surrogate stay escaped,
     * so the json stays the same json.
     */
    public static function unescape(string $text): string
    {
        if (strpos($text, '\\u') === false) {
            return $text;
        }
        $first = substr(ltrim($text), 0, 1);
        if ($first !== '{' && $first !== '[') {
            return $text;
        }
        json_decode($text);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $text;
        }
        // each escape from the left: "\\" is one escape, so the "u" after it is not read as one
        $out = preg_replace_callback(
            '/\\\\u([dD][89abAB][0-9a-fA-F]{2})\\\\u([dD][c-fC-F][0-9a-fA-F]{2})|\\\\u([0-9a-fA-F]{4})|\\\\./s',
            /** @param array<array-key, string> $m */
            function (array $m): string {
                if (strlen($m[2] ?? '') === 4) {
                    $code = 0x10000 + ((intval(hexdec($m[1])) - 0xD800) << 10) + (intval(hexdec($m[2])) - 0xDC00);
                } elseif (strlen($m[3] ?? '') === 4) {
                    $code = intval(hexdec($m[3]));
                    if ($code < 0x20 || $code === 0x22 || $code === 0x5C || $code === 0x2028 || $code === 0x2029
                        || ($code >= 0xD800 && $code <= 0xDFFF)) {
                        return $m[0];
                    }
                } else {
                    return $m[0];
                }
                // a code point of U+0020..U+10FFFF, not a surrogate
                return mb_chr($code, 'UTF-8');
            },
            $text
        );
        if (!is_string($out) || $out === $text) {
            return $text;
        }
        json_decode($out);
        return json_last_error() === JSON_ERROR_NONE ? $out : $text;
    }

    /**
     * $row with the json in its text columns unescaped (for the search; not written anywhere).
     *
     * @param array<array-key, mixed> $row
     * @return array<array-key, mixed>
     */
    public static function row(array $row): array
    {
        foreach ($row as $key => $value) {
            if (is_string($value)) {
                $row[$key] = static::unescape($value);
            }
        }
        return $row;
    }
}
