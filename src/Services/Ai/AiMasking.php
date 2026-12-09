<?php

namespace Exceedone\Exment\Services\Ai;

use Exceedone\Exment\Model\System;

/**
 * The masking of the text given to an AI (BYO AI, ISS03067): what has the form of a personal
 * number, a card number, a phone number, an email address or a bank account is replaced with
 * "＊＊＊" before it goes to an AI (the tools of MCP, the runs of the AI agents). On by default.
 *
 * The forms of the defaults are those of Japan; each is checked as far as it can be, so that other
 * numbers (dates, ids, amounts) are not taken for them:
 *
 * - my_number: 12 digits whose last digit is the check digit of the personal number
 * - credit_card: 13 to 19 digits beginning with 3 to 6 (in groups of 3 to 6 when separated) that
 *   pass the Luhn check
 * - phone: a number of Japan beginning with 0 (10 digits, or 11 for the mobile, IP and 0800
 *   numbers), or +81
 * - email: an email address
 * - bank_account: 7 digits after "口座", "普通", "当座" or "貯蓄" (within a few characters)
 *
 * A system administrator may turn the defaults off one by one, turn the masking off, and add
 * patterns of their own (a name and a regular expression). What was masked is counted by the name
 * of the pattern (counts(); never the text).
 */
class AiMasking
{
    /** The system setting (json): enabled, off (the defaults turned off), patterns ([name, regex]). */
    public const SETTING = 'ai_masking';

    /** What a masked text becomes. */
    public const MASK = '＊＊＊';

    public const MY_NUMBER = 'my_number';
    public const CREDIT_CARD = 'credit_card';
    public const PHONE = 'phone';
    public const EMAIL = 'email';
    public const BANK_ACCOUNT = 'bank_account';

    /** The default patterns, in the order they are applied. */
    public const DEFAULTS = [self::EMAIL, self::CREDIT_CARD, self::MY_NUMBER, self::PHONE, self::BANK_ACCOUNT];

    /** The most patterns of the administrators, and the longest. */
    public const MAX_PATTERNS = 30;
    public const MAX_PATTERN_LENGTH = 300;
    public const MAX_NAME_LENGTH = 40;

    /** A digit, half or full width. */
    protected const D = '[0-9０-９]';
    /** A hyphen (the forms people type). */
    protected const H = '[\-‐‑–－−]';

    /** @var array<string, int> what was masked since the last takeCounts(), by pattern */
    protected static array $counts = [];

    /** @var int what was masked since the last takeTotal() (the counts of the data given to an AI: AiSent) */
    protected static int $total = 0;

    public static function reset(): void
    {
        System::clearRequestSession();
        static::$counts = [];
    }

    /**
     * The settings: enabled (true by default), off (the default patterns turned off), patterns.
     *
     * @return array{enabled: bool, off: array<int, string>, patterns: array<int, array{name: string, regex: string}>}
     */
    public static function settings(): array
    {
        // read once a request (a job of the queue too: the request session is cleared between jobs)
        return System::requestSession('ai_masking_settings', fn () => static::read());
    }

    /**
     * @return array{enabled: bool, off: array<int, string>, patterns: array<int, array{name: string, regex: string}>}
     */
    protected static function read(): array
    {
        // a json setting is read as objects
        $saved = System::ai_masking();
        $saved = is_object($saved) ? json_decode(strval(json_encode($saved)), true) : $saved;
        $saved = is_array($saved) ? $saved : [];
        $patterns = [];
        foreach ((array)($saved['patterns'] ?? []) as $pattern) {
            if (is_array($pattern) && is_string($pattern['name'] ?? null) && is_string($pattern['regex'] ?? null) && static::validRegex($pattern['regex'])) {
                $patterns[] = ['name' => $pattern['name'], 'regex' => $pattern['regex']];
            }
        }
        return [
            'enabled' => !array_key_exists('enabled', $saved) || boolval($saved['enabled']),
            'off' => array_values(array_intersect(static::DEFAULTS, array_map('strval', (array)($saved['off'] ?? [])))),
            'patterns' => $patterns,
        ];
    }

    /**
     * Save the settings.
     *
     * @param array<int, string> $off the default patterns turned off
     * @param array<int, array{name: string, regex: string}> $patterns
     */
    public static function save(bool $enabled, array $off, array $patterns): void
    {
        System::ai_masking([
            'enabled' => $enabled,
            'off' => array_values(array_intersect(static::DEFAULTS, $off)),
            'patterns' => array_values($patterns),
        ]);
        static::reset();
    }

    public static function enabled(): bool
    {
        return static::settings()['enabled'];
    }

    /**
     * Whether a regular expression (without delimiters) can be used.
     */
    public static function validRegex(string $regex): bool
    {
        if ($regex === '' || mb_strlen($regex) > static::MAX_PATTERN_LENGTH) {
            return false;
        }
        return @preg_match(static::delimit($regex), '') !== false;
    }

    /**
     * The patterns of the administrators from the lines of a text ("name: regular expression"),
     * or the errors (by line).
     *
     * @return array{0: array<int, array{name: string, regex: string}>, 1: array<int, string>}
     */
    public static function parsePatterns(string $text): array
    {
        $patterns = [];
        $errors = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $i => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $at = mb_strpos($line, ':');
            $name = $at === false ? '' : trim(mb_substr($line, 0, $at));
            $regex = $at === false ? '' : trim(mb_substr($line, $at + 1));
            if ($name === '' || mb_strlen($name) > static::MAX_NAME_LENGTH || $regex === '') {
                $errors[] = strval(exmtrans('ai_masking.error_line', ['line' => $i + 1]));
                continue;
            }
            if (!static::validRegex($regex)) {
                $errors[] = strval(exmtrans('ai_masking.error_regex', ['line' => $i + 1]));
                continue;
            }
            $patterns[] = ['name' => $name, 'regex' => $regex];
        }
        if (count($patterns) > static::MAX_PATTERNS) {
            $errors[] = strval(exmtrans('ai_masking.error_count', ['max' => static::MAX_PATTERNS]));
        }
        return [$patterns, $errors];
    }

    /**
     * The patterns of the administrators as lines of a text.
     *
     * @param array<int, array{name: string, regex: string}> $patterns
     */
    public static function patternsText(array $patterns): string
    {
        return implode("\n", array_map(fn ($pattern) => $pattern['name'] . ': ' . $pattern['regex'], $patterns));
    }

    /**
     * A text with what has the forms masked (as it is when the masking is off).
     */
    public static function mask(string $text): string
    {
        if ($text === '' || !static::enabled()) {
            return $text;
        }
        $settings = static::settings();
        foreach (static::DEFAULTS as $name) {
            if (in_array($name, $settings['off'], true)) {
                continue;
            }
            $text = static::apply($text, $name, static::defaultRegex($name), fn (array $match) => static::valid($name, $match));
        }
        foreach ($settings['patterns'] as $pattern) {
            $text = static::apply($text, $pattern['name'], static::delimit($pattern['regex']), null);
        }
        return $text;
    }

    /**
     * The strings of a value masked (also inside arrays; numbers and the rest as they are).
     *
     * @param mixed $value
     * @return mixed
     */
    public static function maskValue($value)
    {
        if (is_string($value)) {
            return static::mask($value);
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = static::maskValue($item);
            }
        }
        return $value;
    }

    /**
     * What was masked since the last call, by the name of the pattern; counted again from 0.
     *
     * @return array<string, int>
     */
    public static function takeCounts(): array
    {
        $counts = static::$counts;
        static::$counts = [];
        ksort($counts);
        return $counts;
    }

    /**
     * How many were masked since the last call (all the patterns); counted again from 0.
     */
    public static function takeTotal(): int
    {
        $total = static::$total;
        static::$total = 0;
        return $total;
    }

    /**
     * The counts as they are kept: "email:2,phone:1" (null: nothing masked).
     *
     * @param array<string, int> $counts
     */
    public static function countsText(array $counts): ?string
    {
        if (count($counts) === 0) {
            return null;
        }
        $parts = [];
        foreach ($counts as $name => $count) {
            $parts[] = $name . ':' . $count;
        }
        return mb_substr(implode(',', $parts), 0, 255);
    }

    /**
     * The regular expression of a default pattern. The part masked is the group "v" (else all).
     */
    public static function defaultRegex(string $name): string
    {
        $d = static::D;
        $h = static::H;
        // not inside a longer number (nor a number with a hyphen before or after)
        $notBefore = "(?<![0-9０-９]|[0-9０-９]$h)";
        $after = "(?![0-9０-９]|$h$d)";
        // the long numbers: not a part of numbers in groups either ("4111 1111 1111 1112")
        $notBeforeGroup = "(?<![0-9０-９]|[0-9０-９][ \-‐‑–－−])";
        $afterGroup = "(?![0-9０-９]|[ \-‐‑–－−]$d)";
        switch ($name) {
            case static::EMAIL:
                return '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+/u';
            case static::CREDIT_CARD:
                return "/$notBeforeGroup(?<v>[3-6３-６](?:$d|[ \-－]$d){12,18})$afterGroup/u";
            case static::MY_NUMBER:
                return "/$notBeforeGroup(?<v>$d{4}[ \-－]?$d{4}[ \-－]?$d{4})$afterGroup/u";
            case static::PHONE:
                // 03-1234-5678, 090-1234-5678, 0312345678, (03)1234-5678, 03(1234)5678, +81 3-1234-5678
                return "/$notBefore(?<v>(?:\+81[ \-－]?|[(（]?[0０])$d{1,4}(?:[ \-－‐−)）(（])?$d{1,4}(?:[ \-－‐−)）])?$d{3,4})$after/u";
            case static::BANK_ACCOUNT:
                return "/(?:口座|普通|当座|貯蓄)[^0-9０-９\r\n]{0,8}?(?<v>$d{7})$after/u";
        }
        throw new \InvalidArgumentException("No default pattern \"$name\".");
    }

    /**
     * Whether a match of a default pattern is what it looks like.
     *
     * @param array<int|string, string> $match
     */
    protected static function valid(string $name, array $match): bool
    {
        $text = strval($match['v'] ?? $match[0]);
        $digits = static::digits($text);
        switch ($name) {
            case static::CREDIT_CARD:
                // in groups of 3 to 6 when separated (not a date, a time or numbers side by side)
                $groups = preg_split('/[ \-－]/u', mb_convert_kana($text, 'n')) ?: [];
                if (count($groups) > 1) {
                    foreach ($groups as $group) {
                        if (strlen($group) < 3 || strlen($group) > 6) {
                            return false;
                        }
                    }
                }
                return strlen($digits) >= 13 && strlen($digits) <= 19 && static::luhn($digits);
            case static::MY_NUMBER:
                return strlen($digits) === 12 && static::myNumberCheck($digits);
            case static::PHONE:
                return static::phone($text, $digits);
        }
        return true;
    }

    /**
     * Whether a phone number of Japan: 10 digits beginning with 0 (not 00), or 11 for the
     * numbers of the mobile phones and of IP (050, 070, 080, 090) and 0800; or +81 and 9 or 10.
     */
    protected static function phone(string $text, string $digits): bool
    {
        if (str_starts_with($text, '+81')) {
            $national = substr($digits, 2);
            return strlen($national) === 9 || (strlen($national) === 10 && preg_match('/^(?:[5789]0|800)/', $national) === 1);
        }
        if (str_starts_with($digits, '00')) {
            return false;
        }
        if (strlen($digits) === 10) {
            return true;
        }
        return strlen($digits) === 11 && preg_match('/^0(?:[5789]0|800)/', $digits) === 1;
    }

    /**
     * The check digit of the personal number (12 digits).
     */
    public static function myNumberCheck(string $digits): bool
    {
        if (preg_match('/^[0-9]{12}$/', $digits) !== 1) {
            return false;
        }
        $sum = 0;
        // P(n): the n-th digit from the right of the first 11; Q(n) = n + 1 (1 to 6), n - 5 (7 to 11)
        for ($n = 1; $n <= 11; $n++) {
            $p = intval($digits[11 - $n]);
            $q = $n <= 6 ? $n + 1 : $n - 5;
            $sum += $p * $q;
        }
        $remainder = $sum % 11;
        $check = $remainder <= 1 ? 0 : 11 - $remainder;
        return $check === intval($digits[11]);
    }

    public static function luhn(string $digits): bool
    {
        $sum = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = intval($digits[$i]);
            if ($double) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $double = !$double;
        }
        return $sum % 10 === 0;
    }

    /**
     * The digits of a text (full width made half).
     */
    protected static function digits(string $text): string
    {
        return preg_replace('/[^0-9]/', '', mb_convert_kana($text, 'n')) ?? '';
    }

    /**
     * Replace the matches of a pattern (the group "v" when it has one) and count them. A pattern
     * that fails on the text (too much backtracking) masks the whole text: nothing is given unchecked.
     *
     * @param (\Closure(array<int|string, string>): bool)|null $valid
     */
    protected static function apply(string $text, string $name, string $regex, ?\Closure $valid): string
    {
        $count = 0;
        $result = preg_replace_callback($regex, function (array $match) use ($valid, &$count) {
            if (isset($valid) && !$valid($match)) {
                return $match[0];
            }
            $count++;
            if (isset($match['v']) && $match['v'] !== '') {
                return str_replace($match['v'], static::MASK, $match[0]);
            }
            return static::MASK;
        }, $text);
        if (!is_string($result)) {
            static::$counts[$name] = (static::$counts[$name] ?? 0) + 1;
            static::$total++;
            return static::MASK;
        }
        if ($count > 0) {
            static::$counts[$name] = (static::$counts[$name] ?? 0) + $count;
            static::$total += $count;
        }
        return $result;
    }

    /**
     * A regular expression of an administrator with its delimiters (UTF-8).
     */
    protected static function delimit(string $regex): string
    {
        // the parentheses as the delimiters: the pattern needs no escaping of its own (it is balanced)
        return '(' . $regex . ')u';
    }
}
