<?php

namespace Exceedone\Exment\Services\Ai;

use Exceedone\Exment\Model\System;

/**
 * The masking of the text given to an AI (ISS03067), for every AI feature: the settings of the system administrator
 * (one screen) and the irreversible masking of BYO AI.
 *
 * - BYO AI, MCP and the AI agents: what is found is replaced with "＊＊＊" (mask(), maskValue()) and counted by
 *   name (never the text).
 * - A feature that restores the answer of an AI: the same detector (masker()), with placeholders such as [EMAIL_1]
 *   kept in a PlaceholderVault of its own (SensitiveDataMasker::maskText() and restoreText()).
 *
 * What is found is decided by SensitiveDataMasker: the types (DEFAULTS, each of which the administrator
 * may turn off), the patterns of the administrators (a name and a regular expression), their words and their labels
 * (the value written after "label:" is masked). The operator of the site may add more (for every tenant of a SaaS)
 * (config exment.ai_masking_extra). On by default.
 *
 * The numbers are checked as far as they can be, so that other numbers (dates, ids, amounts) are not taken for them:
 * the personal number by its check digit, the card number by Luhn, the phone number by the numbering of Japan.
 */
class AiMasking
{
    /** The system setting (json): enabled, off (the defaults turned off), patterns ([name, regex]), terms, labels. */
    public const SETTING = 'ai_masking';

    /** What a masked text becomes (BYO AI). */
    public const MASK = '＊＊＊';

    public const MY_NUMBER = 'my_number';
    public const CREDIT_CARD = 'credit_card';
    public const PHONE = 'phone';
    public const EMAIL = 'email';
    public const BANK_ACCOUNT = 'bank_account';
    public const API_KEY = 'api_key';
    public const PRIVATE_KEY = 'private_key';
    public const SECRET = 'secret';
    public const IP_ADDRESS = 'ip_address';
    public const BIRTH_DATE = 'birth_date';
    public const ID_NUMBER = 'id_number';
    public const ADDRESS = 'address';

    /**
     * The types the administrator turns on and off (SensitiveDataMasker::TYPES in lower case; the postal code goes
     * with the address). The first five are those of the first version: a saved "off" keeps its meaning.
     */
    public const DEFAULTS = [
        self::EMAIL, self::CREDIT_CARD, self::MY_NUMBER, self::PHONE, self::BANK_ACCOUNT,
        self::API_KEY, self::PRIVATE_KEY, self::SECRET, self::IP_ADDRESS, self::BIRTH_DATE, self::ID_NUMBER, self::ADDRESS,
    ];

    /** The most patterns of the administrators, and the longest. */
    public const MAX_PATTERNS = 30;
    public const MAX_PATTERN_LENGTH = 300;
    public const MAX_NAME_LENGTH = 40;

    /** The most words and labels of the administrators, and the longest. */
    public const MAX_TERMS = 200;
    public const MAX_TERM_LENGTH = 100;
    public const MAX_LABELS = 30;

    /** What maskStart() leaves out at the end of what it reads (characters): more than the longest address or number. */
    protected const CUT_MARGIN = 300;

    /** @var array<string, int> what was masked since the last takeCounts(), by name */
    protected static array $counts = [];

    /** @var int what was masked since the last takeTotal() (the counts of the data given to an AI: AiSent) */
    protected static int $total = 0;

    /** @var array<string, callable(): bool> more features that give data to an AI, by name (showSettingWhen()) */
    protected static array $settingShownWhen = [];

    public static function reset(): void
    {
        System::clearRequestSession();
        static::$counts = [];
    }

    /**
     * The settings: enabled (true by default), off (the default types turned off), patterns, terms, labels.
     *
     * @return array{enabled: bool, off: array<int, string>, patterns: array<int, array{name: string, regex: string}>, terms: array<int, string>, labels: array<int, string>}
     */
    public static function settings(): array
    {
        // read once a request (a job of the queue too: the request session is cleared between jobs)
        return System::requestSession('ai_masking_settings', fn () => static::read());
    }

    /**
     * @return array{enabled: bool, off: array<int, string>, patterns: array<int, array{name: string, regex: string}>, terms: array<int, string>, labels: array<int, string>}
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
        $strings = static fn (mixed $list): array => array_values(array_filter(array_map(
            static fn ($item) => is_string($item) ? trim($item) : '',
            (array) $list
        ), static fn (string $item) => $item !== ''));

        return [
            'enabled' => !array_key_exists('enabled', $saved) || boolval($saved['enabled']),
            'off' => array_values(array_intersect(static::DEFAULTS, array_map('strval', (array)($saved['off'] ?? [])))),
            'patterns' => $patterns,
            'terms' => $strings($saved['terms'] ?? []),
            'labels' => $strings($saved['labels'] ?? []),
        ];
    }

    /**
     * Save the settings.
     *
     * @param array<int, string> $off the default types turned off
     * @param array<int, array{name: string, regex: string}> $patterns
     * @param array<int, string> $terms words to mask wherever they are written
     * @param array<int, string> $labels labels whose value ("label: value") is masked
     */
    public static function save(bool $enabled, array $off, array $patterns, array $terms = [], array $labels = []): void
    {
        System::ai_masking([
            'enabled' => $enabled,
            'off' => array_values(array_intersect(static::DEFAULTS, $off)),
            'patterns' => array_values($patterns),
            'terms' => array_values($terms),
            'labels' => array_values($labels),
        ]);
        static::reset();
    }

    public static function enabled(): bool
    {
        return static::settings()['enabled'];
    }

    /**
     * Whether the settings screen is shown: a feature gives data to an AI (BYO AI: MCP or the AI agents), or one of
     * the features registered with showSettingWhen() is on.
     */
    public static function settingShown(): bool
    {
        if (AiDataFilter::settingShown()) {
            return true;
        }
        foreach (static::$settingShownWhen as $shown) {
            if ($shown()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Show the settings screen also while another feature that gives data to an AI is on (an extension of Exment,
     * such as a SaaS with an AI feature of its own): register it in the boot() of its service provider.
     * A name registered again replaces the earlier callback (the application may be booted more than once).
     *
     * @param callable(): bool $shown
     */
    public static function showSettingWhen(string $name, callable $shown): void
    {
        static::$settingShownWhen[$name] = $shown;
    }

    /**
     * Forget a callback of showSettingWhen() (all of them without a name).
     */
    public static function forgetSettingShownWhen(?string $name = null): void
    {
        if ($name === null) {
            static::$settingShownWhen = [];
            return;
        }
        unset(static::$settingShownWhen[$name]);
    }

    /**
     * The detector of the settings (also when the masking is off: check enabled() first). Read once a request.
     */
    public static function masker(): SensitiveDataMasker
    {
        return System::requestSession('ai_masking_masker', fn () => static::makeMasker(static::settings()));
    }

    /**
     * @param array{enabled: bool, off: array<int, string>, patterns: array<int, array{name: string, regex: string}>, terms: array<int, string>, labels: array<int, string>} $settings
     */
    public static function makeMasker(array $settings): SensitiveDataMasker
    {
        $on = array_values(array_diff(static::DEFAULTS, $settings['off']));
        $types = array_map('strtoupper', $on);
        if (in_array(static::ADDRESS, $on, true)) {
            $types[] = 'POSTAL_CODE';
        }

        $patterns = array_map(fn (array $pattern) => ['name' => $pattern['name'], 'regex' => static::delimit($pattern['regex'])], $settings['patterns']);
        $extra = (array) config('exment.ai_masking_extra', []);
        foreach (static::listSetting($extra['patterns'] ?? null) as $name => $regexes) {
            foreach ((array) $regexes as $regex) {
                if (is_string($regex)) {
                    $patterns[] = ['name' => is_int($name) ? 'custom' : (string) $name, 'regex' => $regex];
                }
            }
        }

        // a list item takes its type from SensitiveDataMasker (TERM; a label its own name), a keyed one names it
        $terms = $settings['terms'];
        foreach (static::listSetting($extra['terms'] ?? null) as $key => $value) {
            is_int($key) ? $terms[] = $value : $terms[$key] = $value;
        }
        $labels = $settings['labels'];
        foreach (static::listSetting($extra['labels'] ?? null) as $key => $value) {
            is_int($key) ? $labels[] = $value : $labels[$key] = $value;
        }

        $masker = new SensitiveDataMasker($types, [
            'patterns' => $patterns,
            'terms' => $terms,
            'labels' => $labels,
            'keep_region' => (bool) ($extra['keep_region'] ?? true),
        ]);
        static::warnOperator($extra, $masker);

        return $masker;
    }

    /**
     * The settings of the operator (.env) are not checked by a screen: what cannot be used is told in the log (by its
     * name, never its value), so a pattern given by mistake is not silently missing.
     *
     * @param array<mixed> $extra
     */
    protected static function warnOperator(array $extra, SensitiveDataMasker $masker): void
    {
        $unread = [];
        foreach (['terms', 'labels', 'patterns'] as $key) {
            $value = $extra[$key] ?? null;
            if (is_string($value) && preg_match('/\A\s*[\[{]/', $value) && !is_array(json_decode($value, true))) {
                $unread[] = $key;
            }
        }
        if ($unread !== [] || $masker->invalidPatterns() !== []) {
            \Log::warning('[AiMasking] settings of the operator (EXMENT_AI_MASKING_*) not used', [
                'not_json' => $unread,
                'invalid_patterns' => $masker->invalidPatterns(),
            ]);
        }
    }

    /**
     * A setting of the operator given as an array (config file), a JSON object/array, or a comma-separated list (.env).
     *
     * @return array<mixed>
     */
    public static function listSetting(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $value = trim($value);
        if ($value[0] === '{' || $value[0] === '[') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn ($item) => $item !== ''));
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
     * Words (or labels) from the lines of a text, one a line, or the errors (by line).
     *
     * @param string $kind "terms" or "labels" (the limits and the messages)
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    public static function parseLines(string $text, string $kind): array
    {
        [$max, $length, $min] = $kind === 'labels' ? [static::MAX_LABELS, static::MAX_NAME_LENGTH, 1] : [static::MAX_TERMS, static::MAX_TERM_LENGTH, 2];
        $items = [];
        $errors = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $i => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (mb_strlen($line) < $min || mb_strlen($line) > $length) {
                $errors[] = strval(exmtrans("ai_masking.error_{$kind}_line", ['line' => $i + 1, 'min' => $min, 'max' => $length]));
                continue;
            }
            $items[] = $line;
        }
        $items = array_values(array_unique($items));
        if (count($items) > $max) {
            $errors[] = strval(exmtrans("ai_masking.error_{$kind}_count", ['max' => $max]));
        }
        return [$items, $errors];
    }

    /**
     * A text with what was found masked (as it is when the masking is off).
     *
     * @param int|string|null $name the name of the field the text is the value of (see maskValue())
     */
    public static function mask(string $text, $name = null): string
    {
        if ($text === '' || !static::enabled()) {
            return $text;
        }
        return static::masker()->redactField($name, $text, static::MASK, static function (string $name): void {
            static::$counts[$name] = (static::$counts[$name] ?? 0) + 1;
            static::$total++;
        });
    }

    /**
     * The start of a long text, masked: masked first, then cut. A value at the place of the cut is never given in
     * part ("03-1234-"): a little more than asked is masked, and its end left out (the marks are shorter than the
     * values, so with many of them the start is a little shorter than asked).
     *
     * @param int $length the most characters (bytes with $bytes)
     */
    public static function maskStart(string $text, int $length, bool $bytes = false): string
    {
        $size = $bytes ? strlen($text) : mb_strlen($text);
        $cut = fn (string $text, int $length): string => $bytes ? mb_strcut($text, 0, $length, 'UTF-8') : mb_substr($text, 0, $length);
        $more = static::CUT_MARGIN * ($bytes ? 8 : 2);
        if ($size <= $length + $more) {
            return $cut(static::mask($text), $length);
        }
        $masked = static::mask($cut($text, $length + $more));
        return $cut(mb_substr($masked, 0, max(0, mb_strlen($masked) - static::CUT_MARGIN)), $length);
    }

    /**
     * The strings of a value masked (also inside arrays; numbers and the rest as they are).
     *
     * @param mixed $value
     * @param int|string|null $name the name of the field (a column, a key): it tells a postal code written alone
     * @return mixed
     */
    public static function maskValue($value, $name = null)
    {
        if (is_string($value)) {
            return static::mask($value, $name);
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = static::maskValue($item, is_int($key) ? $name : $key);
            }
        }
        return $value;
    }

    /**
     * What was masked since the last call, by the name of the type or the pattern; counted again from 0.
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
     * The check digit of the personal number (12 digits).
     */
    public static function myNumberCheck(string $digits): bool
    {
        return SensitiveDataMasker::myNumberCheck($digits);
    }

    public static function luhn(string $digits): bool
    {
        return SensitiveDataMasker::luhn($digits);
    }

    /**
     * A regular expression of an administrator with its delimiters (UTF-8).
     */
    public static function delimit(string $regex): string
    {
        // the parentheses as the delimiters: the pattern needs no escaping of its own (it is balanced)
        return '(' . $regex . ')u';
    }
}
