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

    /** The type of a whole URL with a value masked in it (maskText()): the URL is masked as one placeholder. */
    public const URL = 'URL';

    protected const D = '[0-9０-９]';
    protected const H = '[\-－‐−]';
    /** A hyphen as people type it (the phone, card and account numbers). */
    protected const HYPHEN = '[\-‐‑–－−]';
    // Explicit ranges: \p{Han} also matches CJK punctuation such as 、 and 。 (script extensions).
    protected const KANJI = '\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{F900}-\x{FAFF}々';

    protected const PREFECTURE = '(?:北海道|東京都|京都府|大阪府|(?:青森|岩手|宮城|秋田|山形|福島|茨城|栃木|群馬|埼玉|千葉|神奈川|新潟|富山|石川|福井|山梨|長野|岐阜|静岡|愛知|三重|滋賀|兵庫|奈良|和歌山|鳥取|島根|岡山|広島|山口|徳島|香川|愛媛|高知|福岡|佐賀|長崎|熊本|大分|宮崎|鹿児島|沖縄)県)';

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
        return $this->walk($data, fn (string $text) => $this->maskText($text, $vault));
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
        return $this->walk($data, fn (string $text) => $this->redactText($text, $mark, $counted));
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

    protected function walk(mixed $data, callable $apply): mixed
    {
        if (is_array($data) || $data instanceof \stdClass) {
            foreach (is_array($data) ? $data : get_object_vars($data) as $key => $value) {
                is_array($data) ? $data[$key] = $this->walk($value, $apply) : $data->{$key} = $this->walk($value, $apply);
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

        return $apply($data);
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
     * - a whole URL masked as one placeholder ([URL_1], see maskText()) is put back also where it is the whole target
     *   of a link: "[text]([URL_1])", "[text](<[URL_1]>)", "[ref]: [URL_1]" (unless an image refers to it), and
     *   href="[URL_1]"; never as the target of an image or src, nor as a part of a longer address.
     *
     * What is put back on a line never depends on another line, but for a reference definition whose target is a whole
     * URL (see restoringStream() for an answer read in parts).
     *
     * @param (callable(string): string)|null $encode applied to each value put back (e.g. for HTML or JSON)
     */
    public function restoreText(string $text, PlaceholderVault $vault, ?callable $encode = null): string
    {
        if ($vault->isEmpty() || $text === '') {
            return $text;
        }
        $links = $this->linkSpans($text);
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
                // the groups of the last branch are set only when it matched (PHP leaves out unmatched groups at the end)
                if (isset($m[3]) && $m[3][1] >= 0) {
                    [$type, $number] = [$m[3][0], $m[4][0]];
                } else {
                    $type = rtrim(strtoupper((string) preg_replace('/[ \-]+/', '_', str_replace('\\', '', $m[1][0]))), '_');
                    $number = mb_convert_kana($m[2][0], 'n');
                }
                foreach ($links as [$start, $end, $address, $addressEnd]) {
                    // in a link: only a whole URL that is the whole address of the link comes back
                    if ($offset < $end && $start < $offset + strlen($whole)
                        && !($type === self::URL && $address === $offset && $addressEnd === $offset + strlen($whole))) {
                        return $whole;
                    }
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
        return new RestoringStream(
            fn (string $text): string => $this->restoreText($text, $vault, $encode),
            fn (string $line): bool => $this->definesAWholeUrl($line)
        );
    }

    /**
     * Whether $line is a reference definition whose target is a whole URL placeholder ("[ref]: [URL_1]"): whether it
     * is put back depends on the images of the whole text (restoreText()).
     */
    public function definesAWholeUrl(string $line): bool
    {
        // broad on purpose (any form the AI writes the placeholder in): a line held for nothing costs only time
        return preg_match('/^\h{0,3}\[[^\[\]\r\n]+\]:\h*\S*url/iu', $line) === 1;
    }

    /**
     * The byte ranges of $text where a placeholder is not put back (see restoreText()), or null when the text cannot
     * be read. No range goes over a line break. Each range has the byte range of the address a whole URL placeholder
     * may be (start -1 where none may be).
     *
     * @return array<int, array{0: int, 1: int, 2: int, 3: int}>|null
     */
    protected function linkSpans(string $text): ?array
    {
        // A URL runs over the printable ASCII characters but < > " ` and over the brackets and digits a placeholder is
        // written in; it ends at a space and at any other character (Japanese text right after it).
        $url = '(?:[A-Za-z][A-Za-z0-9+.\-]*:(?:\\\\?\/){2}|www\.|(?<![:\/\w])\/\/(?=[^\s\/]))[!#-;=?-_a-~［］【】０-９]*';
        $pattern = '/'
            // a reference definition, at the start of a line: [ref]: url "title" / [ref]: <url> "title"
            . '(?<def>(?:^|(?<=\n))\h{0,3}\[(?<label>[^\[\]\r\n]+)\]:\h*(?<defAddress><[^<>\r\n]*>|\S+)(?:\h+(?:"[^"\r\n]*"|\'[^\'\r\n]*\'|\([^()\r\n]*\)))?)'
            // a Markdown link or image (its text may hold brackets one level deep, such as a placeholder): only the
            // target is a link: (<url> "title"), (url (with) parentheses "title"), and as written before (up to ")")
            . '|(?<image>!?)\[(?:[^\[\]\r\n]|\[[^\[\]\r\n]*\])*\](?<target>\((?<address>(?:<[^<>\r\n]*>[^()\r\n]*|(?:[^()\r\n]|\([^()\r\n]*\))*|[^)\r\n]*))\))'
            // the value of an attribute of HTML that is an address
            . '|(?<![\w\-])(?<attribute>(?i:href|src|srcset|action|formaction|poster|cite|background))=(?<value>"[^"\r\n]*"|\'[^\'\r\n]*\'|[^\s"\'<>`]+)'
            // an autolink and a URL written as it is
            . '|<' . $url . '>|' . $url
            . '/u';
        $found = @preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        if ($found === false) {
            return null;
        }
        $images = null;
        $spans = [];
        foreach ($matches[0] as $i => [$match, $offset]) {
            $address = null;
            if ($matches['def'][$i][0] !== null) {
                // an image that refers to the definition would load what it points to
                $images ??= $this->imageLabels($text);
                if (!in_array($this->label($matches['label'][$i][0]), $images, true)) {
                    $address = $matches['defAddress'][$i];
                }
            } elseif ($matches['target'][$i][0] !== null) {
                [$match, $offset] = $matches['target'][$i];
                $address = $matches['image'][$i][0] === '' ? $matches['address'][$i] : null;
            } elseif ($matches['attribute'][$i][0] !== null) {
                $address = strtolower($matches['attribute'][$i][0]) === 'href' ? $matches['value'][$i] : null;
            }
            [$from, $to] = [-1, -1];
            if ($address !== null) {
                [$value, $from] = $address;
                $to = $from + strlen($value);
                // <url>, "url", 'url'
                if (strlen($value) >= 2 && in_array($value[0] . substr($value, -1), ['<>', '""', "''"], true)) {
                    [$from, $to] = [$from + 1, $to - 1];
                }
            }
            $spans[] = [$offset, $offset + strlen($match), $from, $to];
        }

        return $spans;
    }

    /**
     * The labels images of $text refer to: ![alt][label], ![label][], ![label].
     *
     * @return string[]
     */
    protected function imageLabels(string $text): array
    {
        $labels = [];
        if (@preg_match_all('/!\[([^\[\]\r\n]*)\](?:\[([^\[\]\r\n]*)\]|(?![(:]))/u', $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
            foreach ($matches as $m) {
                $labels[] = $this->label(($m[2] ?? '') !== '' ? $m[2] : $m[1]);
            }
        }

        return $labels;
    }

    protected function label(string $label): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $label)));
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

        // Spans already taken, by byte offset: earlier detectors win over later ones. A span without a type is kept.
        $taken = [];
        // Text that already looks like a placeholder (e.g. history the AI wrote) is never masked again.
        if (preg_match_all('/[\[［][A-Z][A-Z_]*_\d+[\]］]/u', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$match, $offset]) {
                $taken[] = ['start' => $offset, 'end' => $offset + strlen($match), 'type' => null, 'name' => ''];
            }
        }

        // A value masked earlier in the conversation is masked wherever it comes back (history, a draft, the AI's
        // own wording), also without the label that first gave it away.
        foreach ($vault?->known() ?? [] as [$type, $value]) {
            for ($offset = 0; ($start = strpos($text, $value, $offset)) !== false; $offset = $start + strlen($value)) {
                if (!$this->overlaps($taken, $start, $start + strlen($value))) {
                    $taken[] = ['start' => $start, 'end' => $start + strlen($value), 'type' => $type, 'name' => strtolower($type)];
                }
            }
        }

        // the found spans never overlap each other (detect()); only the ones above are checked, by byte
        $occupied = '';
        $sorted = $taken;
        usort($sorted, static fn (array $a, array $b) => $a['start'] <=> $b['start']);
        foreach ($sorted as $span) {
            $occupied .= str_repeat("\0", $span['start'] - strlen($occupied)) . str_repeat("\1", $span['end'] - $span['start']);
        }
        $occupied .= str_repeat("\0", strlen($text) - strlen($occupied));
        foreach ($found as $span) {
            if ($span['end'] <= $span['start'] || str_contains(substr($occupied, $span['start'], $span['end'] - $span['start']), "\1")) {
                continue;
            }
            $taken[] = $span;
        }

        $spans = array_values(array_filter($taken, static fn (array $span) => $span['type'] !== null));
        usort($spans, static fn (array $a, array $b) => $a['start'] <=> $b['start']);

        /** @var array<int, array{start: int, end: int, type: string, name: string}> $spans */
        // with placeholders (an answer is put back), a URL with a value in it is masked whole: the answer can then give
        // the address back as it was. The fixed mark keeps the rest of the URL readable (nothing is put back there).
        return $vault !== null ? $this->wholeUrls($text, $spans) : $spans;
    }

    /**
     * $spans, where each URL with a span in it is one span of the type URL (the whole URL and what it has in it).
     *
     * @param array<int, array{start: int, end: int, type: string, name: string}> $spans in order, without overlaps
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     */
    protected function wholeUrls(string $text, array $spans): array
    {
        if ($spans === [] || @preg_match_all('/(?:[A-Za-z][A-Za-z0-9+.\-]*:(?:\\\\?\/){2}|(?<![\w.\-])www\.)[!#-;=?-_a-~]+/', $text, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return $spans;
        }
        $urls = [];
        foreach ($matches[0] as [$url, $start]) {
            // not the punctuation after it, nor a closing bracket it has no opening one for ("(https://...)", "[t](https://...)")
            while ($url !== '') {
                $last = substr($url, -1);
                if (str_contains('.,:;!?\'*', $last)
                    || ($last === ')' && substr_count($url, '(') < substr_count($url, ')'))
                    || ($last === ']' && substr_count($url, '[') < substr_count($url, ']'))) {
                    $url = substr($url, 0, -1);
                    continue;
                }
                break;
            }
            $urls[] = [$start, $start + strlen($url)];
        }

        $result = [];
        foreach ($spans as $span) {
            foreach ($urls as [$start, $end]) {
                if ($span['start'] < $end && $start < $span['end']) {
                    // a value read on over the end of the URL (a password up to the next space takes the ")" or the
                    // '">' after it) keeps that end out, unless it has a letter or a digit there
                    $from = $span['start'] < $start && preg_match('/[A-Za-z0-9]/', substr($text, $span['start'], $start - $span['start'])) ? $span['start'] : $start;
                    $to = $span['end'] > $end && preg_match('/[A-Za-z0-9]/', substr($text, $end, $span['end'] - $end)) ? $span['end'] : $end;
                    $span = ['start' => $from, 'end' => $to, 'type' => self::URL, 'name' => 'url'];
                    break;
                }
            }
            // a span that the one before (a whole URL) has in it, or the other way round: one span
            $previous = end($result);
            if ($previous !== false && $span['start'] < $previous['end']) {
                $result[key($result)] = ['start' => $previous['start'], 'end' => max($previous['end'], $span['end']), 'type' => self::URL, 'name' => 'url'];
                continue;
            }
            $result[] = $span;
        }

        return $result;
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
        $h = self::HYPHEN;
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
            foreach ($found as $span) {
                $length = $span['end'] - $span['start'];
                // the matches of one regular expression never overlap each other
                if ($length <= 0 || str_contains(substr($taken, $span['start'], $length), "\1")
                    || (!$oneRegex && $this->overlaps($accepted, $span['start'], $span['end']))) {
                    continue;
                }
                $accepted[] = $span;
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

        $later = [
            // the form of BYO AI (ISS03067), with the full-width at sign
            // or typed in full width ("ｔａｒｏ＠ｅｘａｍｐｌｅ．ｃｏｍ"); the two are not mixed, so a value right after it is its own
            ['EMAIL', '/[A-Za-z0-9._%+\-]+[@＠][A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+'
                . '|[Ａ-Ｚａ-ｚ０-９．＿－＋]+＠[Ａ-Ｚａ-ｚ０-９－]+(?:．[Ａ-Ｚａ-ｚ０-９－]+)+/u', null],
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
            ['PHONE', "/$notBefore(?<v>(?:\\+81[ \\-－]?|[(（]?[0０])$d{1,4}(?:[ \\-－‐−)）(（])?$d{1,4}(?:[ \\-－‐−)）])?$d{3,4})$after/u",
                fn (string $v) => $this->isJapanesePhone($v)],
            // other countries: +1 415 555 0100
            ['PHONE', '/(?<![0-9A-Za-z+])\+(?!81)\d{1,3}[\s\-]?(?:\(?\d{1,4}\)?[\s\-]?){2,4}\d{2,4}(?!\d)/',
                fn (string $v) => strlen($this->digits($v)) >= 9 && strlen($this->digits($v)) <= 15],
            // 7 digits near 口座 / 普通 / 当座 / 貯蓄
            ['BANK_ACCOUNT', "/(?:口座|普通|当座|貯蓄)[^0-9０-９\\r\\n]{0,8}?(?<v>$d{7})$after/u", null],
            ['IP_ADDRESS', '/(?<![\d.])(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?!\d|\.\d)/',
                // "バージョン 2.10.3.1" is not an address. The window is taken by characters (the match starts on a
                // character, the text is valid UTF-8: detect() checked it), so that /u can read it.
                fn (string $v, int $offset) => preg_match('/(?:v|ver\.?|version|バージョン|版)\s*$/iu', mb_substr(substr($text, 0, $offset), -16)) !== 1],
        ];
        foreach ($later as [$type, $regex, $accept]) {
            $add($this->builtIn($type, $regex, $work, $accept), true);
        }
        $add($this->addresses($work));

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
        $ascii = '(?<value>[!-~]{4,}?)(?=["\'」]?(?:\s|$|[、。，,]|[^\x{00}-\x{7F}]))';
        $secretLike = static function (string $value, int $plainLength): bool {
            $value = rtrim($value, '.,;:');
            // "トークン：1,100" is a count, not a token (a PIN of digits only is still a secret)
            if (preg_match('/\A[0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]+)?\z|\A[0-9]+\.[0-9]+\z/', $value)) {
                return false;
            }

            return strlen($value) >= 4 && (preg_match('/[^A-Za-z]/', $value) || strlen($value) >= $plainLength);
        };
        $optional = '\s*(?:は|[:：=＝])?\s*';

        $spans = array_merge(
            // "password: required" in a table design is not a secret; a plain word must be long to count.
            $this->builtIn('SECRET', '/' . $label(self::SECRET_LABELS) . '["\']?\s*[:=：＝]\s*["\'「]?' . $ascii . '/iu', $text,
                fn (string $v) => $secretLike($v, 16)),
            $this->builtIn('SECRET', '/' . $label(self::SECRET_LABELS) . '\s*(?:は|が|is)\s*["\'「]?' . $ascii . '/iu', $text,
                fn (string $v) => $secretLike($v, PHP_INT_MAX)),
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
     * Japanese addresses down to a street number. The street number is what makes it someone's address, so the
     * region before it can stay readable for the AI ("which of these are in Osaka?"). A postal code is masked with
     * the address it belongs to; alone, it is not someone's address.
     *
     * @return array<int, array{start: int, end: int, type: string, name: string}>
     */
    protected function addresses(string $text): array
    {
        if (!$this->typeEnabled('ADDRESS')) {
            return [];
        }
        $d = self::D;
        $h = self::H;
        $c = '[^\s、。,，「」()（）]';
        $n = '[^\s\d０-９、。,，「」()（）]';
        $municipality = "(?:{$n}{1,6}?市(?:{$n}{1,5}?区)?|{$n}{1,6}?郡{$n}{1,6}?[町村]|{$n}{1,6}?[区町村])";
        $city = '(?:[' . self::KANJI . 'ヶケ]{1,6}?市(?:[' . self::KANJI . 'ヶケ]{1,5}?区)?|[' . self::KANJI . 'ヶケ]{1,6}?[区郡])';
        $pattern = '/(?<postal>〒\s*' . $d . '{3}' . $h . '?' . $d . '{4})?\s*'
            . '(?<area>' . self::PREFECTURE . $municipality . '?|' . $city . ')'
            . '(?<rest>' . $c . '{0,30}?' . $d . '+(?:\s*(?:丁目|番地|番|号|' . $h . ')\s*' . $d . '*)+'
            . '(?:\s?' . $c . '{0,30}?\s?' . $d . '+(?:号室|階|F))?)/u';
        $found = @preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        if ($found === false) {
            throw new MaskingCheckFailed('address');
        }
        if ($found === 0) {
            return [];
        }

        $spans = [];
        foreach ($matches as $match) {
            $end = $match['rest'][1] + strlen($match['rest'][0]);
            $hasPostal = $match['postal'][1] >= 0 && $match['postal'][0] !== '';
            if (!$this->keepRegion) {
                $spans[] = ['start' => $hasPostal ? $match['postal'][1] : $match['area'][1], 'end' => $end, 'type' => 'ADDRESS', 'name' => 'address'];
                continue;
            }
            if ($hasPostal) {
                $spans[] = ['start' => $match['postal'][1], 'end' => $match['postal'][1] + strlen($match['postal'][0]), 'type' => 'POSTAL_CODE', 'name' => 'address'];
            }
            $spans[] = ['start' => $match['rest'][1], 'end' => $end, 'type' => 'ADDRESS', 'name' => 'address'];
        }

        return $spans;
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

    /**
     * @param array<int, array{start: int, end: int, type: ?string, name: string}> $taken
     */
    protected function overlaps(array $taken, int $start, int $end): bool
    {
        foreach ($taken as $span) {
            if ($start < $span['end'] && $span['start'] < $end) {
                return true;
            }
        }

        return false;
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
        if (str_starts_with($value, '+81')) {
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
