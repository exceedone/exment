<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * Finds sensitive values in text given to an AI. One detector for every AI feature, with two outputs:
 *
 * - mask() / maskText(): typed placeholders such as [EMAIL_1], kept in a PlaceholderVault so the AI's answer can be
 *   restored (restore() / restoreText()). For a feature that shows the answer of an AI with the values put back;
 *   where the vault is kept is up to that feature (it implements PlaceholderVault).
 * - redact() / redactText(): a fixed mark ("＊＊＊"), nothing kept (BYO AI, MCP, AI agents: AiMasking).
 *
 * Placeholders keep the kind of value and which occurrences are the same value, so the AI can still
 * reason about "the email address" or "the second phone number" without ever seeing it. Restoring is
 * lossless, so a value masked needlessly costs the AI little as long as its type label is right.
 *
 * What is detected is set by the system administrator (AiMasking::masker()): the built-in types, the
 * patterns, words and labels of the site. A text that cannot be checked (a pattern fails on it, the text is not
 * valid UTF-8) is masked whole: nothing is given to an AI unchecked.
 */
class SensitiveDataMasker
{
    /** Built-in types. Types named by site configuration (terms, labels, patterns) are always on. */
    public const TYPES = [
        'PRIVATE_KEY', 'API_KEY', 'SECRET', 'EMAIL', 'CREDIT_CARD', 'MY_NUMBER', 'PHONE', 'IP_ADDRESS',
        'BANK_ACCOUNT', 'BIRTH_DATE', 'ID_NUMBER', 'POSTAL_CODE', 'ADDRESS',
    ];

    /** The type of a whole text that could not be checked. */
    public const UNCHECKED = 'TEXT';

    protected const D = '[0-9０-９]';
    protected const H = '[\-－‐−]';
    /** A hyphen as people type it (the phone, card and account numbers). */
    protected const HYPHEN = '[\-‐‑–－−]';
    /** What is typed between the numbers of a phone, a postal code or a street number (also the long vowel mark "ー"). */
    protected const SEP = '[\-‐‑‒–—―－−ーｰ]';
    // Explicit ranges: \p{Han} also matches CJK punctuation such as 、 and 。 (script extensions).
    protected const KANJI = '\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{F900}-\x{FAFF}々';

    protected const PREFECTURE = '(?:北海道|東京都|京都府|大阪府|(?:青森|岩手|宮城|秋田|山形|福島|茨城|栃木|群馬|埼玉|千葉|神奈川|新潟|富山|石川|福井|山梨|長野|岐阜|静岡|愛知|三重|滋賀|兵庫|奈良|和歌山|鳥取|島根|岡山|広島|山口|徳島|香川|愛媛|高知|福岡|佐賀|長崎|熊本|大分|宮崎|鹿児島|沖縄)県)';

    /** The names of a field that holds a postal code. */
    protected const POSTAL_LABELS = '郵便番号|zip(?:[_\- ]?code)?|post(?:al)?[_\- ]?code|postal';
    /** Kanji numbers. */
    protected const KN = '[〇一二三四五六七八九十百千]';
    /** After a range of numbers: a count, an amount, a time ("100-200 件", "1ー2 の範囲"), not a street number. */
    protected const COUNTERS = 'の?(?:範囲|間)|から|以上|以下|未満|程度|件|個|人|名|台|本|枚|冊|社|店|箇所|か所|カ所|ヶ所|回|倍|点|位|割|円|万|億|千円|ドル|％|%|年|月|日|週|時|分|秒|歳|才|泊|kg|km|cm|mm|㎡|m|g|GB|MB|kW|pt|px';

    protected const SECRET_LABELS = 'api[_\- ]?key|secret(?:[_\- ]?key)?|client[_\- ]?secret|access[_\- ]?(?:key|token)|auth[_\- ]?token'
        . '|token|password|passwd|pwd|passphrase|パスワード|パスフレーズ|暗証番号|APIキー|アクセスキー|シークレット(?:キー)?|トークン|認証コード|PIN(?:コード|番号)?';

    /** @var string[] */
    protected array $types;

    /** @var array<int, array{0: string, 1: string}> term, type; longest first */
    protected array $terms = [];

    /** @var array<string, string> label => type */
    protected array $labels = [];

    /** @var array<int, array{type: string, regex: string, name: string}> */
    protected array $patterns = [];

    /** @var array<int, string> */
    protected array $invalidPatterns = [];

    protected bool $keepRegion;

    /**
     * @param string[]|null $types Built-in types to detect; null detects all of them.
     * @param array{terms?: array<mixed>, labels?: array<mixed>, patterns?: array<mixed>, keep_region?: bool} $options
     *   terms: words to mask, as a list (type TERM) or word => type.
     *   labels: label => type, or a list of labels; the value written after "label:" / "labelは" is masked.
     *   patterns: a list of ['name' => ..., 'regex' => ...], or type => regex (or a list of regexes); regexes have
     *     their delimiters. A named group "value" (or "v") limits what is masked.
     *   keep_region: keep the prefecture and municipality of an address readable (default true).
     */
    public function __construct(?array $types = null, array $options = [])
    {
        $types = $types === null ? self::TYPES : array_map(static fn ($type) => strtoupper((string) $type), $types);
        $this->types = array_values(array_intersect(self::TYPES, $types));
        $this->keepRegion = (bool) ($options['keep_region'] ?? true);

        foreach ((array) ($options['terms'] ?? []) as $key => $value) {
            [$term, $type] = is_int($key) ? [$value, 'TERM'] : [$key, $value];
            if (is_string($term) && mb_strlen(trim($term)) >= 2) {
                $this->terms[] = [trim($term), static::typeName($type, 'TERM')];
            }
        }
        usort($this->terms, static fn ($a, $b) => strlen($b[0]) <=> strlen($a[0]));

        foreach ((array) ($options['labels'] ?? []) as $key => $value) {
            [$label, $type] = is_int($key) ? [$value, $value] : [$key, $value];
            if (is_string($label) && trim($label) !== '') {
                $this->labels[trim($label)] = static::typeName($type, 'LABELED');
            }
        }

        foreach ((array) ($options['patterns'] ?? []) as $key => $value) {
            if (is_array($value) && isset($value['regex'])) {
                $name = is_string($value['name'] ?? null) && $value['name'] !== '' ? $value['name'] : 'custom';
                $this->addPattern($name, $value['regex']);
                continue;
            }
            foreach ((array) $value as $regex) {
                $this->addPattern(is_int($key) ? 'custom' : (string) $key, $regex);
            }
        }
    }

    protected function addPattern(string $name, mixed $regex): void
    {
        // A pattern that does not compile is left out (the settings screen refuses it before it is saved); its name is
        // kept for the operator's log (invalidPatterns()).
        if (is_string($regex) && $regex !== '' && @preg_match($regex, '') !== false) {
            $this->patterns[] = ['type' => static::typeName($name, 'CUSTOM'), 'regex' => $regex, 'name' => $name];
        } else {
            $this->invalidPatterns[] = $name;
        }
    }

    /**
     * The names of the patterns left out because they do not compile.
     *
     * @return array<int, string>
     */
    public function invalidPatterns(): array
    {
        return $this->invalidPatterns;
    }

    /** Placeholder types are upper-case letters and underscores only. */
    public static function typeName(mixed $type, string $default): string
    {
        $name = trim((string) preg_replace('/[^A-Z]+/', '_', strtoupper(is_string($type) ? $type : '')), '_');

        return $name === '' ? $default : $name;
    }

    /**
     * Mask every string in $data (array values recursively; keys are left as they are) with placeholders kept in $vault.
     */
    public function mask(mixed $data, PlaceholderVault $vault): mixed
    {
        return $this->walk($data, fn (string $text, int|string|null $key) => $this->isPostalField($key, $text)
            ? $vault->placeholderFor('POSTAL_CODE', $text) : $this->maskText($text, $vault));
    }

    /**
     * Put the original values back into every string of $data. Placeholders the vault does not know stay as they are.
     */
    public function restore(mixed $data, PlaceholderVault $vault): mixed
    {
        return $vault->isEmpty() ? $data : $this->walk($data, fn (string $text) => $this->restoreText($text, $vault));
    }

    /**
     * Replace what is found in every string of $data with $mark; nothing can be put back.
     *
     * @param (callable(string): void)|null $counted Called with the name of what was found (a type in lower case, or
     *   the name of a pattern of the site), once for each value replaced. Never with the value.
     */
    public function redact(mixed $data, string $mark, ?callable $counted = null): mixed
    {
        return $this->walk($data, fn (string $text, int|string|null $key) => $this->redactField($key, $text, $mark, $counted));
    }

    /**
     * As redactText(), for the value of a field: a postal code alone is told by the name of its field ("zip").
     *
     * @param (callable(string): void)|null $counted See redact().
     */
    public function redactField(int|string|null $name, string $text, string $mark, ?callable $counted = null): string
    {
        if (!$this->isPostalField($name, $text)) {
            return $this->redactText($text, $mark, $counted);
        }
        if ($counted) {
            $counted('address');
        }

        return $mark;
    }

    /**
     * Whether the name is one of a postal code and the value is nothing but one.
     */
    protected function isPostalField(int|string|null $name, string $value): bool
    {
        return is_string($name) && $this->typeEnabled('ADDRESS')
            && preg_match('/(?<![A-Za-z])(?:' . self::POSTAL_LABELS . ')(?![A-Za-z])/iu', $name) === 1
            && preg_match('/\A\s*〒?\s*' . self::D . '{3}' . self::SEP . '?' . self::D . '{4}\s*\z/u', $value) === 1;
    }

    /**
     * @param (callable(string): void)|null $counted See redact().
     */
    public function redactText(string $text, string $mark, ?callable $counted = null): string
    {
        return $this->replace($text, null, static function (array $span) use ($mark, $counted): string {
            if ($counted) {
                $counted($span['name']);
            }

            return $mark;
        });
    }

    public function maskText(string $text, PlaceholderVault $vault): string
    {
        return $this->replace($text, $vault, static fn (array $span, string $value): string => $vault->placeholderFor($span['type'], $value));
    }

    /**
     * @param callable(string, int|string|null): string $apply given each string and the key it is under (of the list,
     *   for an item of a list)
     */
    protected function walk(mixed $data, callable $apply, int|string|null $key = null): mixed
    {
        if (is_array($data) || $data instanceof \stdClass) {
            foreach (is_array($data) ? $data : get_object_vars($data) as $name => $value) {
                $masked = $this->walk($value, $apply, is_int($name) ? $key : $name);
                is_array($data) ? $data[$name] = $masked : $data->{$name} = $masked;
            }

            return $data;
        }
        if (!is_string($data)) {
            return $data;
        }
        // A string that holds JSON (the Assistant draft) is handled value by value, so that it stays valid JSON
        // whatever a value contains, and values written as \uXXXX are seen. Untouched, it keeps its exact bytes.
        if ($data !== '' && ($data[0] === '{' || $data[0] === '[') && ($json = json_decode($data)) !== null && !is_scalar($json)) {
            $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
            $before = json_encode($json, $flags);
            $after = json_encode($this->walk($json, $apply), $flags);

            return $after === false || $after === $before ? $data : $after;
        }

        return $apply($data, $key);
    }

    /**
     * Put the original values back into $text. A placeholder is put back where the answer is read, and left as it is
     * where it would become a part of an address (see linkSpans()):
     *
     * - put back: the text, also right next to a link; the text of a Markdown link "[text](...)", the alt of an image
     *   "![alt](...)" and the text of a reference link "[text][ref]".
     * - left as it is: the target of a Markdown link or image "(url)", also "(<url>)", with parentheses inside and a
     *   title; a reference definition "[ref]: url" (the whole line); an autolink "<https://...>"; a URL written as it is
     *   ("https://...", "www...", "//host/..."); the value of href / src (and the like) of HTML.
     * - put back also at the start of a line before a colon ("[EMAIL_1]: the person in charge"), unless an address
     *   comes after the colon: that is a reference definition.
     *
     * What is put back on a line never depends on another line (see restoringStream() for an answer read in parts).
     *
     * @param (callable(string): string)|null $encode applied to each value put back (e.g. for HTML or JSON)
     */
    public function restoreText(string $text, PlaceholderVault $vault, ?callable $encode = null): string
    {
        if ($vault->isEmpty() || $text === '') {
            return $text;
        }
        // "[EMAIL_1]: ..." at the start of a line is text, not a reference definition, when the placeholder is known and
        // no address comes after it: once it is put back, the line does not start with "[" any more. The bytes stay.
        $links = $this->linkSpans(preg_replace_callback(
            '/(?<![^\n])(\h{0,3})\[([A-Z][A-Z_]*_\d+)\](?=:(?!\h*(?:<|\/|\\\\|www\.|[A-Za-z][A-Za-z0-9+.\-]*:\\\\?\/)))/u',
            static function (array $m) use ($vault) {
                $value = $vault->valueOf('[' . $m[2] . ']');

                return $value === null || str_starts_with(ltrim($value), '[') ? $m[0] : $m[1] . "\x01" . $m[2] . "\x01";
            },
            $text
        ) ?? $text);
        if ($links === null) {
            // the links cannot be told: nothing is put back
            return $text;
        }

        // The AI does not always copy a placeholder exactly: full-width or 【】 brackets in Japanese text, Markdown
        // escapes (\[EMAIL\_1\]), lower case, "EMAIL 1" / "EMAIL-1", full-width digits, or <EMAIL_1> / {EMAIL_1}.
        // A placeholder is on one line (\h, not \s).
        return preg_replace_callback(
            '/\\\\?[\[［【]\h*([A-Za-z](?:[A-Za-z \-]|\\\\?_)*?)\h*(?:\\\\?[ _\-])?\h*([0-9０-９]+)\h*\\\\?[\]］】]|[<{]([A-Z][A-Z_]*)_(\d+)[>}]/u',
            static function (array $m) use ($vault, $encode, $links) {
                [$whole, $offset] = $m[0];
                foreach ($links as [$start, $end]) {
                    if ($offset < $end && $start < $offset + strlen($whole)) {
                        return $whole;
                    }
                }
                // the groups of the last branch are set only when it matched (PHP leaves out unmatched groups at the end)
                if (isset($m[3]) && $m[3][1] >= 0) {
                    [$type, $number] = [$m[3][0], $m[4][0]];
                } else {
                    $type = rtrim(strtoupper((string) preg_replace('/[ \-]+/', '_', str_replace('\\', '', $m[1][0]))), '_');
                    $number = mb_convert_kana($m[2][0], 'n');
                }
                $value = $vault->valueOf('[' . $type . '_' . (int) $number . ']');
                if ($value === null) {
                    return $whole;
                }

                return $encode ? $encode($value) : $value;
            },
            $text,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        ) ?? $text;
    }

    /**
     * Restore an answer that comes in parts (a stream): push() each part as it comes and show what it gives, then
     * finish(). What is shown in all is what restoreText() gives for the whole answer: the end of a part (in a URL, a
     * link or a placeholder) is held back until what it belongs to is known.
     *
     * @param (callable(string): string)|null $encode See restoreText().
     */
    public function restoringStream(PlaceholderVault $vault, ?callable $encode = null): RestoringStream
    {
        return new RestoringStream(fn (string $text): string => $this->restoreText($text, $vault, $encode));
    }

    /**
     * The byte ranges of $text where a placeholder is not put back (see restoreText()), or null when the text cannot
     * be read. No range goes over a line break.
     *
     * @return array<int, array{0: int, 1: int}>|null
     */
    protected function linkSpans(string $text): ?array
    {
        // A URL runs over the printable ASCII characters but < > " ` and over the brackets and digits a placeholder is
        // written in; it ends at a space and at any other character (Japanese text right after it).
        $url = '(?:[A-Za-z][A-Za-z0-9+.\-]*:(?:\\\\?\/){2}|www\.|(?<![:\/\w])\/\/(?=[^\s\/]))[!#-;=?-_a-~［］【】０-９]*';
        $pattern = '/'
            // a reference definition, at the start of a line: [ref]: url "title" / [ref]: <url> "title"
            . '(?<def>(?:^|(?<=\n))\h{0,3}\[[^\[\]\r\n]+\]:\h*(?:<[^<>\r\n]*>|\S+)(?:\h+(?:"[^"\r\n]*"|\'[^\'\r\n]*\'|\([^()\r\n]*\)))?)'
            // a Markdown link or image (its text may hold brackets one level deep, such as a placeholder): only the
            // target is a link: (<url> "title"), (url (with) parentheses "title"), and as written before (up to ")")
            . '|!?\[(?:[^\[\]\r\n]|\[[^\[\]\r\n]*\])*\](?<target>\((?:<[^<>\r\n]*>[^()\r\n]*|(?:[^()\r\n]|\([^()\r\n]*\))*|[^)\r\n]*)\))'
            // the value of an attribute of HTML that is an address
            . '|(?<![\w\-])(?i:href|src|srcset|action|formaction|poster|cite|background)=(?:"[^"\r\n]*"|\'[^\'\r\n]*\'|[^\s"\'<>`]+)'
            // an autolink and a URL written as it is
            . '|<' . $url . '>|' . $url
            . '/u';
        $found = @preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        if ($found === false) {
            return null;
        }
        $spans = [];
        foreach ($matches[0] as $i => [$match, $offset]) {
            [$match, $offset] = $matches['target'][$i][0] !== null ? $matches['target'][$i] : [$match, $offset];
            $spans[] = [$offset, $offset + strlen($match)];
        }

        return $spans;
    }

    /**
     * Replace every span found in $text with what $replacement gives for it.
     *
     * @param callable(array{start: int, end: int, type: string, name: string}, string): string $replacement
     */
    protected function replace(string $text, ?PlaceholderVault $vault, callable $replacement): string
    {
        if ($text === '') {
            return $text;
        }
        $spans = $this->spans($text, $vault);
        if ($spans === []) {
            return $text;
        }

        $result = '';
        $cursor = 0;
        foreach ($spans as $span) {
            $result .= substr($text, $cursor, $span['start'] - $cursor);
            $result .= $replacement($span, substr($text, $span['start'], $span['end'] - $span['start']));
            $cursor = $span['end'];
        }

        return $result . substr($text, $cursor);
    }

    /**
     * What to replace in $text, in order and without overlaps. A text that cannot be checked is one span.
     *
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     */
    protected function spans(string $text, ?PlaceholderVault $vault): array
    {
        try {
            $found = $this->detect($text);
        } catch (MaskingCheckFailed $e) {
            return [['start' => 0, 'end' => strlen($text), 'type' => self::UNCHECKED, 'name' => $e->name]];
        }

        // Text that already looks like a placeholder (e.g. history the AI wrote) is never masked again: nothing that
        // has a byte of one is masked with it.
        $occupied = '';
        if (preg_match_all('/[\[［][A-Z][A-Z_]*_\d+[\]］]/u', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$match, $offset]) {
                $occupied .= str_repeat("\0", $offset - strlen($occupied)) . str_repeat("\1", strlen($match));
            }
        }

        // A value masked earlier in the conversation is masked wherever it comes back (history, a draft, the AI's
        // own wording), also without the label that first gave it away.
        $candidates = [];
        foreach ($vault?->known() ?? [] as [$type, $value]) {
            for ($offset = 0; $value !== '' && ($start = strpos($text, $value, $offset)) !== false; $offset = $start + strlen($value)) {
                $end = $start + strlen($value);
                // the street number of an address goes on right after it: "丸の内1-2", then "丸の内1-2-3"
                if ($type === 'ADDRESS' && preg_match('/\A(?:' . self::SEP . self::D . '+){1,2}/u', mb_strcut($text, $end, 64, 'UTF-8'), $m) === 1) {
                    $end += strlen($m[0]);
                }
                $candidates[] = ['start' => $start, 'end' => $end, 'type' => $type, 'name' => strtolower($type)];
            }
        }
        $candidates = array_filter(array_merge($candidates, $found), static fn (array $span) => $span['end'] > $span['start']
            && ($occupied === '' || !str_contains(substr($occupied, $span['start'], $span['end'] - $span['start']), "\1")));

        return $this->join($candidates);
    }

    /**
     * One span for the ones that overlap, so that no part of any of them is left in the text: a value found now is
     * often longer than the one remembered ("丸の内1-2-3", then "丸の内1-2-3 サンプルビル 5F"), or goes on where another
     * one ends. The span has the type of the longest of them; of two of the same bytes the first given counts (a value
     * remembered keeps its placeholder). Spans side by side stay apart.
     *
     * @param array<int, array{start: int, end: int, type: string, name: string}> $candidates
     * @return array<int, array{start: int, end: int, type: string, name: string}> in order
     */
    protected function join(array $candidates): array
    {
        usort($candidates, static fn (array $a, array $b) => [$a['start'], $b['end']] <=> [$b['start'], $a['end']]);
        $spans = [];
        $last = -1;
        $longest = 0;
        foreach ($candidates as $span) {
            $length = $span['end'] - $span['start'];
            if ($last < 0 || $span['start'] >= $spans[$last]['end']) {
                $spans[++$last] = $span;
                $longest = $length;
                continue;
            }
            $spans[$last]['end'] = max($spans[$last]['end'], $span['end']);
            if ($length > $longest) {
                $spans[$last] = ['type' => $span['type'], 'name' => $span['name']] + $spans[$last];
                $longest = $length;
            }
        }

        return $spans;
    }

    protected function typeEnabled(string $type): bool
    {
        return in_array($type, $this->types, true);
    }

    /**
     * All candidate spans, most specific detector first: what the site named, then known formats,
     * then heuristics.
     *
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     *
     * @throws MaskingCheckFailed When a detector cannot check the text.
     */
    protected function detect(string $text): array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new MaskingCheckFailed('text');
        }
        $d = self::D;
        $h = self::SEP;
        // the same inside a character class
        $s = trim(self::SEP, '[]');
        // not inside a longer number (nor a number with a hyphen before or after)
        $notBefore = "(?<![0-9０-９]|[0-9０-９]$h)";
        $after = "(?![0-9０-９]|$h$d)";
        // the long numbers (cards, My Number): not a part of a number with hyphens; with spaces, see standsAlone()
        $notBeforeNumber = "(?<![0-9０-９]|[0-9０-９][\\-‐‑–－−])";
        $afterNumber = "(?![0-9０-９]|[\\-‐‑–－−]$d)";

        // One detector after the other, each on the text with what the earlier ones found blanked out (as the masking
        // of BYO AI did, one pattern after the other on the masked text): a value written right against another one
        // ("4111111111111111+81 90-1234-5678") is still found, and a later detector never takes a part of an earlier
        // value. The blank keeps the byte offsets and is neither a digit nor a letter.
        $spans = [];
        $work = $text;
        // the bytes already taken, "\1" (the text itself may have any byte)
        $taken = str_repeat("\0", strlen($text));
        $add = function (array $found, bool $oneRegex = false) use (&$spans, &$work, &$taken): void {
            $accepted = [];
            // the bytes of the spans accepted here (the matches of one regular expression never overlap each other)
            $own = $oneRegex || $found === [] ? '' : str_repeat("\0", strlen($taken));
            foreach ($found as $span) {
                $length = $span['end'] - $span['start'];
                if ($length <= 0 || str_contains(substr($taken, $span['start'], $length), "\1")
                    || (!$oneRegex && str_contains(substr($own, $span['start'], $length), "\1"))) {
                    continue;
                }
                $accepted[] = $span;
                for ($i = $span['start']; !$oneRegex && $i < $span['end']; $i++) {
                    $own[$i] = "\1";
                }
            }
            if ($accepted === []) {
                return;
            }
            // the text built again once a detector, not once a value (a long text has many)
            usort($accepted, static fn (array $a, array $b) => $a['start'] <=> $b['start']);
            [$blanked, $marked, $cursor] = ['', '', 0];
            foreach ($accepted as $span) {
                $length = $span['end'] - $span['start'];
                $blanked .= substr($work, $cursor, $span['start'] - $cursor) . str_repeat("\x01", $length);
                $marked .= substr($taken, $cursor, $span['start'] - $cursor) . str_repeat("\1", $length);
                $cursor = $span['end'];
            }
            $work = $blanked . substr($work, $cursor);
            $taken = $marked . substr($taken, $cursor);
            array_push($spans, ...$accepted);
        };

        $add($this->customTerms($work));
        $add($this->customPatterns($work));
        $builtIn = [
            ['PRIVATE_KEY', '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?-----END [A-Z0-9 ]*PRIVATE KEY-----/s', null],
            ['API_KEY', '/(?<![A-Za-z0-9_\-])(?:'
                . 'sk-(?:proj-|ant-|svcacct-|admin-)?[A-Za-z0-9_\-]{20,}'
                . '|(?:sk|rk|pk)_(?:live|test)_[A-Za-z0-9]{16,}'
                . '|whsec_[A-Za-z0-9]{20,}'
                . '|(?:AKIA|ASIA)[0-9A-Z]{16}'
                . '|gh[pousr]_[A-Za-z0-9]{30,}'
                . '|github_pat_[A-Za-z0-9_]{30,}'
                . '|glpat-[A-Za-z0-9_\-]{20,}'
                . '|xox[abprs]-[A-Za-z0-9\-]{10,}'
                . '|AIza[0-9A-Za-z_\-]{35}'
                . '|eyJ[A-Za-z0-9_\-]{8,}\.eyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}'
                // Laravel Sanctum tokens, the form Exment itself issues.
                . '|\d+\|[A-Za-z0-9]{40,}'
                . ')(?![A-Za-z0-9_\-])/', null],
            // user:password in a URL
            ['SECRET', '/(?<=:\/\/)[^\s:\/@]+:[^\s@\/]+(?=@)/u', null],
            ['SECRET', '/(?<=\bBearer )[A-Za-z0-9._~+\/\-]{16,}=*/', null],
        ];
        foreach ($builtIn as [$type, $regex, $accept]) {
            $add($this->builtIn($type, $regex, $work, $accept), true);
        }
        $add($this->labeledValues($work));

        // "taro @ example.com": spaces on both sides, and a domain that ends in letters
        $spacedEmail = preg_match('/[ \x{3000}][@＠][ \x{3000}]/u', $work) === 1 ? [
            ['EMAIL', '/(?<![A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]{1,64}[ \x{3000}]{1,2}[@＠][ \x{3000}]{1,2}[A-Za-z0-9\-]{1,63}(?:\.[A-Za-z0-9\-]{1,63}){0,4}\.[A-Za-z]{2,24}(?![A-Za-z0-9])/u', null],
        ] : [];
        $later = [
            // the form of BYO AI (ISS03067), with the full-width at sign
            // or typed in full width ("ｔａｒｏ＠ｅｘａｍｐｌｅ．ｃｏｍ"); the two are not mixed, so a value right after it is its own
            ['EMAIL', '/[A-Za-z0-9._%+\-]+[@＠][A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+'
                . '|[Ａ-Ｚａ-ｚ０-９．＿－＋]+＠[Ａ-Ｚａ-ｚ０-９－]+(?:．[Ａ-Ｚａ-ｚ０-９－]+)+/u', null],
            ...$spacedEmail,
            // 13 to 19 digits, in groups of 3 to 6 when separated, that pass the Luhn check
            // (one separator through the number: "5555-5555-5555-4444 99-9999-9999" is two numbers)
            ['CREDIT_CARD', "/$notBeforeNumber(?<v>[2-6２-６]$d{12,18}|[2-6２-６]$d{2,5}(?<s>[ \\-－])$d{3,6}(?:\\k<s>$d{3,6}){1,5})$afterNumber/u",
                function (string $v, int $offset) use (&$work): bool {
                    return $this->isCardNumber($v) && $this->standsAlone($work, $v, $offset);
                }],
            ['MY_NUMBER', "/$notBeforeNumber(?<v>$d{4}(?<s>[ \\-－]?)$d{4}\\k<s>$d{4})$afterNumber/u",
                function (string $v, int $offset) use (&$work): bool {
                    return static::myNumberCheck($this->digits($v)) && $this->standsAlone($work, $v, $offset);
                }],
            // 03-1234-5678, 090-1234-5678, 0312345678, (03)1234-5678, 03(1234)5678, +81 3-1234-5678
            // (separated by any kind of hyphen; +81(0)3-1234-5678 too)
            ['PHONE', "/$notBefore(?<v>(?:[+＋][8８][1１][ (（{$s}]?(?:[(（]?[0０][)）][ {$s}]?)?|[(（]?[0０])$d{1,4}[ )）(（{$s}]?$d{1,4}[ )）{$s}]?$d{3,4})$after/u",
                fn (string $v) => $this->isJapanesePhone($v)],
            // 03.1234.5678: three groups as the numbers of Japan are divided, not a part of a longer number with dots
            ['PHONE', "/(?<![0-9０-９.．,A-Za-z\\-－])(?<v>[0０](?:$d(?<s>[.．])$d{4}\\k<s>$d{4}|$d{2}(?<t>[.．])$d{3,4}\\k<t>$d{4}|$d{3}(?<u>[.．])$d{2,3}\\k<u>$d{3,4}))(?![0-9０-９]|[.．,\\-－]$d)/u",
                fn (string $v, int $offset) => preg_match('/\A(?!012)0(?:[0-9]\.|[0-9]{2}\.|[0-9]{3}\.[0-9]{2}\.[0-9]{4}\z)|\A(?:0120|0570|0800)\./', mb_convert_kana($v, 'as')) === 1
                    && $this->isJapanesePhone($v) && !$this->isVersion($text, $offset) && !$this->isOtherNumber($text, $offset)],
            // other countries: +1 415 555 0100
            ['PHONE', '/(?<![0-9A-Za-z+])\+(?!81)\d{1,3}[\s\-]?(?:\(?\d{1,4}\)?[\s\-]?){2,4}\d{2,4}(?!\d)/',
                fn (string $v) => strlen($this->digits($v)) >= 9 && strlen($this->digits($v)) <= 15],
            // 7 digits near 口座 / 普通 / 当座 / 貯蓄
            ['BANK_ACCOUNT', "/(?:口座|普通|当座|貯蓄)[^0-9０-９\\r\\n]{0,8}?(?<v>$d{7})$after/u", null],
            ['IP_ADDRESS', '/(?<![\d.])(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?!\d|\.\d)/',
                // "バージョン 2.10.3.1" is not an address
                fn (string $v, int $offset) => !$this->isVersion($text, $offset)],
        ];
        foreach ($later as [$type, $regex, $accept]) {
            $add($this->builtIn($type, $regex, $work, $accept), true);
        }
        $add($this->addresses($work));
        $add($this->postalCodes($work));

        // Last, so that every known format keeps its own, more telling type.
        $add($this->builtIn('SECRET', '/(?<![A-Za-z0-9_\-])[A-Za-z0-9_\-]{24,512}(?![A-Za-z0-9_\-])/', $work,
            fn (string $v) => $this->looksRandom($v)), true);

        return $spans;
    }

    /**
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     */
    protected function builtIn(string $type, string $pattern, string $text, ?callable $accept): array
    {
        return $this->typeEnabled($type) ? $this->find($pattern, $text, $type, strtolower($type), $accept) : [];
    }

    /**
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     *
     * @throws MaskingCheckFailed When the pattern fails on the text (too much backtracking).
     */
    protected function find(string $pattern, string $text, string $type, string $name, ?callable $accept = null): array
    {
        $found = @preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
        if ($found === false) {
            throw new MaskingCheckFailed($name);
        }
        if ($found === 0) {
            return [];
        }
        $spans = [];
        // A named group "value" (or "v") narrows the masked part to it.
        foreach ($matches['value'] ?? $matches['v'] ?? $matches[0] as [$match, $offset]) {
            $trimmed = rtrim((string) $match);
            if ($offset < 0 || $trimmed === '' || ($accept && !$accept($trimmed, $offset))) {
                continue;
            }
            $spans[] = ['start' => $offset, 'end' => $offset + strlen($trimmed), 'type' => $type, 'name' => $name];
        }

        return $spans;
    }

    /**
     * Words of the site. Counted as "term", never by the word itself.
     *
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     */
    protected function customTerms(string $text): array
    {
        $spans = [];
        foreach ($this->terms as [$term, $type]) {
            // upper and lower case of the letters A-Z not told apart (stripos folds ASCII only: the byte offsets stay right)
            for ($offset = 0; ($position = stripos($text, $term, $offset)) !== false; $offset = $position + strlen($term)) {
                $spans[] = ['start' => $position, 'end' => $position + strlen($term), 'type' => $type, 'name' => 'term'];
            }
        }

        return $spans;
    }

    /**
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     */
    protected function customPatterns(string $text): array
    {
        $spans = [];
        foreach ($this->patterns as $pattern) {
            $spans = array_merge($spans, $this->find($pattern['regex'], $text, $pattern['type'], $pattern['name']));
        }

        return $spans;
    }

    /**
     * The value written after a telling label: "password: ...", "口座番号 1234567", "生年月日は1990年1月2日".
     *
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     */
    protected function labeledValues(string $text): array
    {
        $d = self::D;
        $label = static fn (string $labels) => '(?<![A-Za-z])(?:' . $labels . ')(?![A-Za-z])';
        // Passwords and keys are ASCII; requiring it keeps "パスワードは忘れました" unmasked.
        // An ASCII comma ends the value only before a space, the end or the next key of JSON ("ab,cd12" is one value).
        $ascii = '(?<value>[!-~]{4,}?)(?=["\'」]?(?:\s|$|[、。，]|,(?=\s|$|"[^"\r\n]*"\s*:)|[^\x{00}-\x{7F}]))';
        $secretLike = static function (string $value, int $plainLength): bool {
            $value = rtrim($value, '.,;:');
            // "トークン：1,100" is a count, not a token (a PIN of digits only is still a secret)
            if (preg_match('/\A[0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]+)?\z|\A[0-9]+\.[0-9]+\z/', $value)) {
                return false;
            }

            return strlen($value) >= 4 && (preg_match('/[^A-Za-z]/', $value) || strlen($value) >= $plainLength);
        };
        $optional = '\s*(?:は|[:：=＝])?\s*';

        $secrets = array_merge(
            // "password: required" in a table design is not a secret; a plain word must be long to count.
            $this->builtIn('SECRET', '/' . $label(self::SECRET_LABELS) . '["\']?\s*[:=：＝]\s*["\'「]?' . $ascii . '/iu', $text,
                fn (string $v) => $secretLike($v, 16)),
            $this->builtIn('SECRET', '/' . $label(self::SECRET_LABELS) . '\s*(?:は|が|is)\s*["\'「]?' . $ascii . '/iu', $text,
                fn (string $v) => $secretLike($v, PHP_INT_MAX)),
        );
        $urls = $secrets === [] ? [] : $this->rawUrls($text);
        $spans = array_merge(
            array_map(fn (array $span) => $this->secretEnd($text, $span, $urls), $secrets),
            // 7 digits, after the number of the branch or not; never into the number that follows
            $this->builtIn('BANK_ACCOUNT', '/' . $label('口座番号|口座No\.?|account (?:number|no\.?)') . $optional
                . "(?<value>(?:{$d}{3}[\\-－])?{$d}{7})(?![0-9０-９]|[\\-－]{$d})/iu", $text, null),
            $this->builtIn('BIRTH_DATE', '/' . $label('生年月日|誕生日|date of birth|birth ?date|DOB') . $optional
                . "(?<value>(?:(?:昭和|平成|令和|大正|[SHRT])\\s?{$d}{1,2}|{$d}{4})\\s?[年.\\/\\-]\\s?{$d}{1,2}\\s?[月.\\/\\-]\\s?{$d}{1,2}日?)/iu", $text, null),
            $this->builtIn('ID_NUMBER', '/' . $label('運転免許証?番号|免許証番号|パスポート番号|旅券番号|保険証番号|被保険者番号|基礎年金番号|在留カード番号'
                . '|passport (?:number|no\.?)|driver\'?s? licen[cs]e (?:number|no\.?)') . $optional
                . '(?<value>[A-Za-z0-9０-９][A-Za-z0-9０-９\-－]{3,18}[A-Za-z0-9０-９])/iu', $text,
                fn (string $v) => (bool) preg_match('/[0-9０-９]/u', $v)),
        );

        // Labels of the site: always on, counted by the label.
        foreach ($this->labels as $name => $type) {
            $spans = array_merge($spans, $this->find(
                '/' . preg_quote($name, '/') . '\s*(?:は|[:：=＝])\s*["\'「]?(?<value>[^\s"\'」、。,，]{2,40})/iu', $text, $type, $name
            ));
        }

        return $spans;
    }
    /**
     * The byte ranges of the URLs of $text, as far as a URL can run (a value masked earlier, blanked, is a part of it).
     *
     * @return array<int, array{0: int, 1: int}>
     */
    protected function rawUrls(string $text): array
    {
        if (!@preg_match_all('/(?:[A-Za-z][A-Za-z0-9+.\-]*:(?:\\\\?\/){2}|(?<![\w.\-])www\.)[!#-;=?-_a-~\x01]+/', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $urls = [];
        foreach ($matches[0] as [$url, $start]) {
            $urls[] = [$start, $start + strlen($url)];
        }

        return $urls;
    }

    /**
     * $span (a value after a label such as "password:", read up to a space) where the value really ends. It is cut
     * short only where what follows cannot be a part of it; when in doubt, more is masked, never less.
     *
     * - In a URL: at the end of the URL ('"', '<', '>', a space or other text end it), and at "&" or "#" (a value
     *   in a URL has them encoded). A ")" or "]" at the end of a URL written right after "(" or "[" ("[t](https://...)",
     *   "(https://...)") closes the bracket, not the value.
     * - Elsewhere: at a closing quote or bracket whose opening one comes before the value on the line and is not
     *   closed yet ('password="..."', "(password: ...)", "<a title='...'>"), and only where no letter or digit comes
     *   after it in the value; at the start of an HTML tag such as <br> or </p> with no letter or digit after it.
     *   A closer at the very end of a value inside the same brackets ("(password: abc))") is the one part of a
     *   value that can be left out. Any other character is a part of the
     *   value: "パスワード: ab)c\"d<e&f" is masked whole, and so is a quote right after the value that nothing
     *   opened.
     *
     * @param array{start: int, end: int, type: string, name: string} $span
     * @param array<int, array{0: int, 1: int}> $urls rawUrls()
     * @return array{start: int, end: int, type: string, name: string}
     */
    protected function secretEnd(string $text, array $span, array $urls): array
    {
        [$start, $end] = [$span['start'], $span['end']];
        foreach ($urls as [$from, $to]) {
            if ($start < $from || $start >= $to) {
                continue;
            }
            $opener = $from > 0 ? $text[$from - 1] : '';
            $closer = ['(' => ')', '[' => ']'][$opener] ?? null;
            if ($closer !== null && $text[$to - 1] === $closer && substr_count($text, $opener, $from, $to - $from) < substr_count($text, $closer, $from, $to - $from)) {
                $to--;
            }
            $cut = strcspn($text, '&#', $start, min($end, $to) - $start);
            $span['end'] = max($start + 1, $start + $cut);

            return $span;
        }

        // the brackets and quotes opened before the value on its line, innermost last
        $lineStart = (int) strrpos(substr($text, 0, $start), "\n");
        $pairs = ['(' => ')', '[' => ']', '{' => '}', '<' => '>', '「' => '」', '『' => '』', '（' => '）', '［' => '］', '【' => '】'];
        $open = [];
        preg_match_all('/[()\[\]{}<>「」『』（）［］【】]|(?<=[=\s:：(\[{]|^)["\']|["\'](?=\s*[:：=]?\s*$)/u', substr($text, $lineStart, $start - $lineStart), $tokens);
        foreach ($tokens[0] as $token) {
            if (isset($pairs[$token])) {
                $open[] = $pairs[$token];
            } elseif ($token === '"' || $token === "'") {
                end($open) === $token ? array_pop($open) : $open[] = $token;
            } elseif (($found = array_search($token, $open, true)) !== false) {
                array_splice($open, (int) $found);
            }
        }
        // a quote right before the value opens it (the pattern reads it before the value)
        $before = $start > 0 ? $text[$start - 1] : '';
        if (($before === '"' || $before === "'") && end($open) !== $before) {
            $open[] = $before;
        } elseif ($start >= 3 && substr($text, $start - 3, 3) === '「' && end($open) !== '」') {
            $open[] = '」';
        }

        // a quote right after the value that nothing opened is a part of it ("password: abc\"" is read up to the quote)
        $after = $text[$end] ?? '';
        if (($after === '"' || $after === "'") && !in_array($after, $open, true)) {
            $span['end'] = ++$end;
        }

        $value = substr($text, $start, $end - $start);
        // what follows a known HTML tag ends the value only when it has no letter or digit ("<br>" then Japanese text)
        $limit = strlen($value);
        if (preg_match('/<\/?(?:a|b|i|p|s|u|br|em|hr|li|ol|ul|td|th|tr|h[1-6]|div|img|pre|sub|sup|code|font|span|small|table|strong)(?:\s[^<>]*)?\/?>/i', $value, $m, PREG_OFFSET_CAPTURE)
            && $m[0][1] > 0 && !preg_match('/[A-Za-z0-9]/', substr($value, $m[0][1] + strlen($m[0][0])))) {
            $limit = $m[0][1];
        }
        // a closer opened before the value ends it only when nothing after it (up to the limit) is a letter or a
        // digit: "(password: abc)!xyz9)" is masked up to the last ")"
        $cut = $limit;
        foreach (array_unique($open) as $closer) {
            for ($at = strpos($value, $closer); $at !== false && $at < $cut; $at = strpos($value, $closer, $at + 1)) {
                if ($at > 0 && !preg_match('/[A-Za-z0-9]/', substr($value, $at, $limit - $at))) {
                    $cut = $at;
                    break;
                }
            }
        }
        $span['end'] = $start + $cut;

        return $span;
    }

    /**
     * The text right before an offset (at most $length characters). Taken by bytes first, so that a long text is not
     * read again for each match; a character cut at the start is left out.
     */
    protected function before(string $text, int $offset, int $length): string
    {
        $start = max(0, $offset - $length * 4);
        $window = substr($text, $start, $offset - $start);

        return mb_substr((string) preg_replace('/\A[\x80-\xBF]+/', '', $window), -$length);
    }

    /** Whether the number at the offset is a version ("バージョン 2.10.3.1"). */
    protected function isVersion(string $text, int $offset): bool
    {
        return preg_match('/(?:v|ver\.?|version|バージョン|版)\s*$/iu', $this->before($text, $offset, 16)) === 1;
    }

    /**
     * Japanese addresses down to a street number. The street number is what makes it someone's address, so the
     * region before it can stay readable for the AI ("which of these are in Osaka?"). A postal code is masked with
     * the address it belongs to (see postalCodes() for the others).
     *
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     */
    protected function addresses(string $text): array
    {
        if (!$this->typeEnabled('ADDRESS')) {
            return [];
        }
        $d = self::D;
        $h = self::SEP;
        $k = self::KN;
        $c = '[^\s、。,，「」()（）"]';
        $n = '[^\s\d０-９、。,，「」()（）"]';
        // the characters of a name of a town (kanji, katakana, and "の" or "が" between them)
        $t = '[' . self::KANJI . 'ァ-ヴヵヶー]';
        $municipality = "(?:{$n}{1,6}?市(?:{$n}{1,5}?区)?|{$n}{1,6}?郡{$n}{1,6}?[町村]|{$n}{1,6}?[区町村])";
        $city = '(?:[' . self::KANJI . 'ヶケ]{1,6}?市(?:[' . self::KANJI . 'ヶケ]{1,5}?区)?|[' . self::KANJI . 'ヶケ]{1,6}?[区郡])';
        $space = '[ \x{3000}]';
        // the building and the room after the street number: "サンプルビル 5F 501号室", "サンプルマンション302"
        $room = "(?:\\s?(?:[A-Za-z]\\s?棟?\\s?)?$d{1,4}(?!$d|$h$d|[:：.．,，]$d|\\s*(?:" . self::COUNTERS . '))(?:\s?(?:号室|号|階|[FＦ]|室))?)';
        $name = '(?![ぁ-ん])' . $n . '{0,20}?(?:ビル(?:ディング)?|マンション|ハイツ|コーポ|アパート|タワー|荘|ハウス|レジデンス|メゾン|パレス|プラザ|テラス|会館|号館|団地|寮)';
        $building = "(?:\\s?(?:[（(]$name{$room}{0,2}[)）]|$name{$room}{0,2}))?";
        $rooms = "(?:\\s?$d{1,4}(?:号室|階|[FＦ]|室)){0,2}";
        $tail = '(?:' . $building . $rooms . ')';
        // a pattern is read only when the text has what it needs
        $hasPrefecture = preg_match('/[都道府県]/u', $text) === 1;
        $patterns = array_filter([
            // digits: 丸の内1丁目2-3, 千代田1-1
            '/(?<area>' . self::PREFECTURE . $municipality . '?|' . $city . ')'
                . '(?<rest>' . $c . '{0,30}?(?<num>' . $d . '+(?:\s*(?:丁目|番地|番|号|' . $h . ')\s*' . $d . '*)+)'
                . '(?:\s?' . $c . '{0,30}?\s?' . $d . '+(?:号室|階|[FＦ]))?' . $tail . ')/u',
            // kanji numbers: 千代田一丁目一番一号 (never "一番" alone)
            preg_match("/$k(?:丁目|番)/u", $text) !== 1 ? null : '/(?<area>' . self::PREFECTURE . $municipality . '?|' . $city . ')'
                . "(?<rest>$c{0,30}?(?<num>(?:$k{1,4}丁目(?:\\s?(?:$k{1,5}|$d{1,4})番地?(?:の?(?:$k{1,5}|$d{1,4})号?)?)?|$k{1,5}番地(?:の$k{1,4})?|$k{1,5}番$k{1,4}号))$tail)/u",
            // divided by spaces: 東京都 千代田区 千代田 1-1 (only with the prefecture, the municipality and a town)
            preg_match("/[都道府県市区町村]$space/u", $text) !== 1 ? null : '/(?<area>' . self::PREFECTURE . "$space{0,2}" . $municipality . ')'
                . "(?<rest>$space{0,2}(?<town>$t(?:$t|[のが](?=$t)){0,14})$space{0,2}(?<num>$d{1,4}(?: ?(?:丁目|番地|番|号|$h) ?$d{0,4}){1,4})$tail)/u",
            // one number at the end, only where something else says it is an address (checked below):
            // 住所：東京都千代田区千代田100, 604-0925 京都府…上本能寺前町488
            !$hasPrefecture || preg_match("/〒|住所|所在地|address|$d{3}$h$d{4}/iu", $text) !== 1 ? null : '/(?<area>' . self::PREFECTURE . $municipality . ')'
                . "(?<rest>(?<town>$t(?:$t|[のが](?=$t)|[上下]る|[東西]?入る){0,24}(?:(?<=[町村])\\s)?)(?<num>$d{1,4}))(?=\\z|[\\s、。,，)）」\"'\\/]|です|まで|にて|宛)/u",
        ]);

        $spans = [];
        // the bytes taken by the patterns before: an address is found once
        $taken = [];
        foreach ($patterns as $i => $pattern) {
            $found = @preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
            if ($found === false) {
                throw new MaskingCheckFailed('address');
            }
            $new = [];
            foreach ($matches as $match) {
                [$rest, $start] = $match['rest'];
                $rest = rtrim($rest);
                if (isset($taken[$start]) || isset($taken[$match['num'][1]])
                    || !$this->isStreetNumber($text, $match['num'][0], $match['num'][1], $match['town'][0] ?? null)
                    // a number alone: with its postal code, or after 住所
                    || ($i === 3 && $this->postalBefore($text, $match['area'][1]) === null && preg_match('/(?:住所|所在地|address)["\']?\s*(?:は|[:：=＝,，])?\s*["\'「]?\z/iu', $this->before($text, $match['area'][1], 20)) !== 1)) {
                    continue;
                }
                $new[] = [$start, $match['num'][1]];
                $end = $start + strlen($rest);
                $postal = $this->postalBefore($text, $match['area'][1]);
                if (!$this->keepRegion) {
                    $spans[] = ['start' => $postal['start'] ?? $match['area'][1], 'end' => $end, 'type' => 'ADDRESS', 'name' => 'address'];
                    continue;
                }
                if ($postal !== null) {
                    $spans[] = $postal + ['type' => 'POSTAL_CODE', 'name' => 'address'];
                }
                $spans[] = ['start' => $start, 'end' => $end, 'type' => 'ADDRESS', 'name' => 'address'];
            }
            foreach ($new as [$start, $number]) {
                $taken[$start] = $taken[$number] = true;
            }
        }

        return $spans;
    }

    /**
     * Whether the number found after a region is a street number: not a date, a time, a part of a decimal or of a code
     * ("A100-2"), a range that is counted ("10-20件"), an order ("第1号", "1号機", "2番目") or the name of a station
     * ("四谷三丁目駅"); and, where the parts are divided by spaces ($town), not after a word such as 売上 or 店舗.
     */
    protected function isStreetNumber(string $text, string $number, int $offset, ?string $town): bool
    {
        $h = self::SEP;
        $digits = trim(mb_convert_kana($number, 'n'));
        $before = $this->before($text, $offset, 2);
        // a few characters after it; the last one can be cut in its middle: left out
        $after = substr($text, $offset + strlen($number), 32);
        if (strlen($after) === 32) {
            $after = (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*\z/', '', $after);
        }
        // 2026-12-22, 2026-12; 2026 where only the place tells it
        if (preg_match("/\\A(?:19|20)[0-9]{2}(?:\\s?$h\\s?(?:0?[1-9]|1[0-2])(?:\\s?$h\\s?(?:0?[1-9]|[12][0-9]|3[01]))?)?\\z/u", $digits)) {
            return false;
        }
        if (preg_match('/[0-9]/', $digits)) {
            // 10:00-12:00, 1.5-2.0; A100-0000, SKU-100-20
            if (preg_match("/(?:[:：.．]|[A-Za-z]$h?)\\z/u", $before) || preg_match('/\A[:：.．][0-9０-９]/u', $after)) {
                return false;
            }
        }
        if (preg_match('/第\z/u', $before)
            || (preg_match('/号\z/u', $digits) && preg_match('/\A(?:機|車|線|店|艇|炉|議案|議|案|試合|棚|ロット)/u', $after))
            || (preg_match('/番\z/u', $digits) && preg_match('/\A(?:目|手|線|ホーム|出口|人気|窓口|乗り場|のり場|煎じ|組)/u', $after))
            || (preg_match('/丁目\z/u', $digits) && preg_match('/\A(?:駅|交差点|バス停|停留所|商店街|公園|ルート)/u', $after))) {
            return false;
        }
        if (preg_match("/\\A[0-9]+\\s?$h\\s?[0-9]+\\z/u", $digits) && preg_match('/\A\s*(?:' . self::COUNTERS . ')/u', $after)) {
            return false;
        }

        return $town === null || preg_match('/(?:数|額|計|率|費|量|売上高?|顧客|在庫|人口|件|店舗?|支店|営業所|社員?|価格|金|予算|実績|順位|電話|内線|会議室?|室|第|約|全|度|版|番号?|コード|平均|面積|距離|担当|予定|開催|データ|リスト|グループ|チーム|エリア|ランク|レベル|コース|プラン|フロア|ページ|セット|ケース|サイズ)\z/u', trim($town)) !== 1;
    }

    /**
     * The postal code right before a region (its bytes), or null: "〒100-0005 東京都", "100-0005,東京都".
     *
     * @return array{start: int, end: int}|null
     */
    protected function postalBefore(string $text, int $offset): ?array
    {
        [$d, $h] = [self::D, self::SEP];
        $before = $this->before($text, $offset, 20);
        if (preg_match("/(?:〒\\s*$d{3}$h?$d{4}|(?<![0-9０-９A-Za-zＡ-Ｚａ-ｚ.．]|$h)$d{3}$h$d{4})(?=[\\s、,，\"]{0,4}\\z)/u", $before, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $start = $offset - strlen($before) + $match[0][1];

        return $this->isPostalCode($text, $match[0][0], $start) ? ['start' => $start, 'end' => $start + strlen($match[0][0])] : null;
    }

    /**
     * Whether a number of 7 digits is a postal code: written with "〒", or not after the name of another number
     * ("注文番号 123-4567").
     */
    protected function isPostalCode(string $text, string $value, int $offset): bool
    {
        return str_starts_with($value, '〒') || !$this->isOtherNumber($text, $offset);
    }

    /**
     * Whether the number at the offset has the name of another number before it: 注文番号, 品番, コード, No. ... (not
     * 郵便番号 or 電話番号).
     */
    protected function isOtherNumber(string $text, int $offset): bool
    {
        return preg_match('/(?:(?<!郵便|電話|携帯|FAX|ファックス)番号|型番|品番|型式|部品|部番|コード|ナンバー|(?<![A-Za-z])(?:No\.?|ID|code|SKU|part)|[#№])["\']?[\s:：=は]*["\']?\z/iu', $this->before($text, $offset, 16)) === 1;
    }

    /**
     * The postal codes without a street number after them: after "〒" or the name of the field (郵便番号, zip, postal
     * code; also as the key of JSON), or right before a prefecture and its municipality.
     *
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     */
    protected function postalCodes(string $text): array
    {
        if (!$this->typeEnabled('ADDRESS')) {
            return [];
        }
        $d = self::D;
        $h = self::SEP;
        $end = "(?!$d|$h$d)";
        $region = '[' . self::KANJI . 'ヶケ]{1,6}?[市区町村郡]|[ぁ-ん]{2,4}市';

        return array_merge(
            !str_contains($text, '〒') ? [] : $this->find("/(?<v>〒\\s*$d{3}$h?$d{4})$end/u", $text, 'POSTAL_CODE', 'address'),
            preg_match('/郵便番号|zip|post/iu', $text) !== 1 ? [] : $this->find('/(?<![A-Za-z])(?:' . self::POSTAL_LABELS . ")(?![A-Za-z])[\"']?\\s*(?:は|[:：=＝,，])?\\s*[\"'「]?(?<v>$d{3}$h?$d{4})$end/iu", $text, 'POSTAL_CODE', 'address'),
            $this->find("/(?<![0-9０-９A-Za-zＡ-Ｚａ-ｚ.．]|$h)(?<v>$d{3}$h$d{4})(?=[\\s、,，\"]{0,4}" . self::PREFECTURE . "\\s{0,2}(?:$region))/u", $text, 'POSTAL_CODE', 'address',
                fn (string $v, int $offset) => $this->isPostalCode($text, $v, $offset))
        );
    }

    /**
     * A long token that reads as random rather than as words: an API key or password in a format nobody listed.
     */
    protected function looksRandom(string $token): bool
    {
        // UUIDs are record and request identifiers throughout Exment.
        if (preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', $token)) {
            return false;
        }
        $core = str_replace(['-', '_'], '', $token);
        $length = strlen($core);
        if ($length < 24) {
            return false;
        }
        $upper = preg_match_all('/[A-Z]/', $core);
        $lower = preg_match_all('/[a-z]/', $core);
        $digit = preg_match_all('/[0-9]/', $core);

        // Words and dates keep letters with letters and digits with digits; random text keeps switching.
        $switches = 0;
        $previous = null;
        for ($i = 0; $i < $length; $i++) {
            $class = ctype_digit($core[$i]) ? 0 : (ctype_upper($core[$i]) ? 1 : 2);
            if ($previous !== null && $class !== $previous) {
                $switches++;
            }
            $previous = $class;
        }
        $ratio = $switches / ($length - 1);

        if ($upper >= 2 && $lower >= 2 && $digit >= 2) {
            return $ratio >= 0.4;
        }

        // Single-case tokens such as hex digests switch less often, so they must be longer.
        return $length >= 32 && $digit >= 6 && ($upper + $lower) >= 6 && $ratio >= 0.25;
    }

    protected function digits(string $value): string
    {
        return preg_replace('/\D/', '', mb_convert_kana($value, 'n')) ?? '';
    }

    /**
     * 13 to 19 digits that pass the Luhn check, in groups of 3 to 6 when separated (not a date, a time or numbers
     * side by side).
     */
    protected function isCardNumber(string $value): bool
    {
        $groups = preg_split('/[ \-－]/u', mb_convert_kana($value, 'n')) ?: [];
        if (count($groups) > 1) {
            foreach ($groups as $group) {
                if (strlen($group) < 3 || strlen($group) > 6) {
                    return false;
                }
            }
        }
        $digits = $this->digits($value);
        // beginning with 2: only the cards of the range 2221-2720 (16 digits), not a date and time ("2024120909301920")
        if ($digits[0] === '2' && (strlen($digits) !== 16 || intval(substr($digits, 0, 4)) < 2221 || intval(substr($digits, 0, 4)) > 2720)) {
            return false;
        }

        return strlen($digits) >= 13 && strlen($digits) <= 19 && static::luhn($digits);
    }

    /**
     * Whether a number written in groups of digits separated by spaces is the whole number: not with a group of the
     * same kind right before or after it ("4111 1111 1111 1112" is not the My Number "4111 1111 1111"). A group
     * that is a part of another kind of number ("192.168.1.10", "1234-5678", "03(1234)5678", "2024年"), or longer than
     * 6 digits, is not a part of it.
     */
    protected function standsAlone(string $text, string $value, int $offset): bool
    {
        if (!preg_match('/[0-9０-９]\s[0-9０-９]/u', $value)) {
            return true;
        }
        // a group of more than 6 digits, or the end of a number with hyphens or dots, is a number of its own
        if (preg_match('/(?<![0-9０-９.\-‐‑–－−])[0-9０-９]{1,6} \z/u', substr($text, 0, $offset))) {
            return false;
        }
        // the group after it is a part of the same number when the text or the sentence ends after it
        if (preg_match('/\G ([0-9０-９]+)(.?)(.?)/su', $text, $next, 0, $offset + strlen($value))) {
            $ends = $next[2] === '' || preg_match('/\A[\s、。,，\/／:：;；)）」』\]】]\z/u', $next[2]) === 1
                || ($next[2] === '.' && preg_match('/\A[0-9０-９]\z/u', $next[3]) !== 1);

            return mb_strlen($next[1]) > 6 || !$ends;
        }

        return true;
    }

    /**
     * A phone number of Japan: 10 digits beginning with 0 (not 00), or 11 for the numbers of the mobile phones and
     * of IP (050, 070, 080, 090) and 0800; or +81 and 9 or 10.
     */
    protected function isJapanesePhone(string $value): bool
    {
        $digits = $this->digits($value);
        if (preg_match('/\A[+＋]/u', $value) === 1) {
            // +81(0)3-1234-5678: without the 0
            $national = substr($digits, 2);
            $national = $national !== '' && $national[0] === '0' ? substr($national, 1) : $national;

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

    public static function luhn(string $digits): bool
    {
        if (preg_match('/^[0-9]+$/', $digits) !== 1) {
            return false;
        }
        $sum = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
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

    /** Individual Number (マイナンバー): 12 digits whose last one is the check digit. */
    public static function myNumberCheck(string $digits): bool
    {
        if (preg_match('/^[0-9]{12}$/', $digits) !== 1) {
            return false;
        }
        $sum = 0;
        // P(n): the n-th digit from the right of the first 11; Q(n) = n + 1 (1 to 6), n - 5 (7 to 11)
        for ($n = 1; $n <= 11; $n++) {
            $p = (int) $digits[11 - $n];
            $q = $n <= 6 ? $n + 1 : $n - 5;
            $sum += $p * $q;
        }
        $remainder = $sum % 11;
        $check = $remainder <= 1 ? 0 : 11 - $remainder;

        return $check === (int) $digits[11];
    }
}
