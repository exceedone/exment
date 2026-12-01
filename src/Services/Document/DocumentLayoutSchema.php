<?php

namespace Exceedone\Exment\Services\Document;

/**
 * The schema of a document layout (forms without templates, phase F2), and its check.
 *
 * A layout is data, never code: a JSON object with a fixed set of blocks (a title, the issuer,
 * the addressee, fields, the table of the lines, the table of the tax by rate, a total, a note,
 * the seal...). Nothing in it is run: no PHP, no Blade, no formula, no HTML. Its values name
 * the data only by a reference:
 *
 * - "@value.<column>" a column of the row (the quote); "@value.<column>.<column>" a column of
 *   the row a select_table column points to (the name of the customer)
 * - "@loop.<child table>" the rows of a child table (the lines of the quote), in "items" and
 *   "tax_summary"; there "@row.<column>" is a column of a line and "@row.no" its number
 * - "@tax.subtotal", "@tax.tax", "@tax.total_with_tax" the totals of the tax_summary block (TaxSummary)
 * - "@issuer.<field>" the issuer (DocumentIssuer), "@system.date" the date the PDF is made
 *
 * The check refuses an unknown block, an unknown key, a wrong type or value, a reference to a
 * table or a column the site does not have (with a LayoutColumns), a definition too large, and
 * blocks nested too deep. Each error has the path of the value ("blocks[2].columns[0].value")
 * and, when the definition was a JSON text, its line.
 *
 * The rules below (BLOCKS and the top keys) are data too, so the same can be given to Claude
 * as the schema of a layout.
 */
class DocumentLayoutSchema
{
    public const VERSION = 1;

    /** the largest definition, in bytes of JSON */
    public const MAX_BYTES = 65536;

    /** the deepest JSON (objects and lists in each other) */
    public const MAX_JSON_DEPTH = 12;

    /** all the blocks of a layout, the ones in two_columns too */
    public const MAX_BLOCKS = 200;

    /** the levels of blocks: the top, and the blocks of one two_columns (not a two_columns in a two_columns) */
    public const MAX_NESTING = 2;

    public const FORMATS = ['text', 'number', 'yen', 'date', 'date_ja', 'percent', 'tax_mark'];
    public const ALIGNS = ['left', 'center', 'right'];
    public const SIZES = ['small', 'normal', 'large'];
    public const PAPER_SIZES = ['A4', 'A5', 'B5', 'LETTER'];
    public const ORIENTATIONS = ['P', 'L'];
    /** embedded: a subset of an OFL Japanese font in the PDF; cid0jp: no font in the PDF (smaller) */
    public const FONTS = ['embedded', 'cid0jp'];
    public const PRICE_MODES = ['exclusive', 'inclusive'];
    public const TAX_VALUES = ['subtotal', 'tax', 'total_with_tax'];
    public const ISSUER_FIELDS = ['name', 'postal_code', 'address', 'tel', 'fax', 'email', 'registration_number', 'bank_account', 'logo'];
    public const SYSTEM_VALUES = ['date', 'datetime'];

    /** an issuer code (DocumentIssuer::code) */
    public const CODE_PATTERN = '/^[a-z0-9_]{1,32}$/';

    /** a table or a column name */
    public const NAME_PATTERN = '[A-Za-z0-9_]{1,64}';

    /**
     * The keys every block may have, besides its own.
     *
     * @var array<string, array<string, mixed>>
     */
    public const COMMON_KEYS = [
        'type' => ['type' => 'string', 'required' => true],
        // hidden in the PDF, kept in the layout (the editor shows and hides the blocks)
        'visible' => ['type' => 'bool'],
    ];

    /**
     * The blocks and their keys. A rule: type (string, text, int, bool, enum, ref, list, object,
     * blocks, file_name), required, max (length / count / value), min, values (enum), context
     * (ref: value, row, loop), of (list), keys (object).
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    public const BLOCKS = [
        'title' => [
            'text' => ['type' => 'text', 'required' => true, 'max' => 200],
            'align' => ['type' => 'enum', 'values' => self::ALIGNS],
            'size' => ['type' => 'enum', 'values' => self::SIZES],
        ],
        'text' => [
            'text' => ['type' => 'text', 'required' => true, 'max' => 2000],
            'align' => ['type' => 'enum', 'values' => self::ALIGNS],
            'size' => ['type' => 'enum', 'values' => self::SIZES],
        ],
        'issuer' => [
            // the code of the issuer (DocumentIssuer); none: the issuer of the layout, or the default one
            'issuer' => ['type' => 'code'],
            'show' => ['type' => 'list', 'max' => 10, 'of' => ['type' => 'enum', 'values' => self::ISSUER_FIELDS]],
            'align' => ['type' => 'enum', 'values' => self::ALIGNS],
        ],
        'seal' => [
            // the seal image of the issuer (a file of Exment, set on the issuer)
            'issuer' => ['type' => 'code'],
            'width_mm' => ['type' => 'int', 'min' => 5, 'max' => 50],
            'align' => ['type' => 'enum', 'values' => self::ALIGNS],
            // over the text of its row (the name of the issuer), as a real seal is: drawn after the
            // text, a little transparent, at offset_x_mm from the right edge of its column and
            // offset_y_mm from the top of its row (in the PDF; the HTML shows it in its place)
            'overlap' => ['type' => 'bool'],
            'offset_x_mm' => ['type' => 'int', 'min' => 0, 'max' => 100],
            'offset_y_mm' => ['type' => 'int', 'min' => 0, 'max' => 100],
            'opacity' => ['type' => 'int', 'min' => 20, 'max' => 100],
        ],
        'addressee' => [
            'name' => ['type' => 'ref', 'context' => 'value', 'required' => true],
            'suffix' => ['type' => 'text', 'max' => 10],
            'lines' => ['type' => 'list', 'max' => 6, 'of' => ['type' => 'ref', 'context' => 'value']],
        ],
        'fields' => [
            'items' => ['type' => 'list', 'required' => true, 'min' => 1, 'max' => 30, 'of' => ['type' => 'object', 'keys' => [
                'label' => ['type' => 'text', 'required' => true, 'max' => 100],
                'value' => ['type' => 'ref', 'context' => 'value', 'required' => true],
                'format' => ['type' => 'enum', 'values' => self::FORMATS],
            ]]],
            // a table with thin lines, the labels shaded and the values on the right (the totals under the lines)
            'border' => ['type' => 'bool'],
        ],
        'items' => [
            'source' => ['type' => 'ref', 'context' => 'loop', 'required' => true],
            'columns' => ['type' => 'list', 'required' => true, 'min' => 1, 'max' => 12, 'of' => ['type' => 'object', 'keys' => [
                'label' => ['type' => 'text', 'required' => true, 'max' => 100],
                'value' => ['type' => 'ref', 'context' => 'row', 'required' => true],
                'format' => ['type' => 'enum', 'values' => self::FORMATS],
                'align' => ['type' => 'enum', 'values' => self::ALIGNS],
                'width' => ['type' => 'int', 'min' => 1, 'max' => 100],
            ]]],
            'sort' => ['type' => 'ref', 'context' => 'row'],
            'max_rows' => ['type' => 'int', 'min' => 1, 'max' => 2000],
        ],
        'tax_summary' => [
            'source' => ['type' => 'ref', 'context' => 'loop', 'required' => true],
            'amount' => ['type' => 'ref', 'context' => 'row', 'required' => true],
            'rate' => ['type' => 'ref', 'context' => 'row', 'required' => true],
            'price_mode' => ['type' => 'enum', 'values' => self::PRICE_MODES],
            'rounding' => ['type' => 'enum', 'values' => TaxSummary::ROUNDINGS],
        ],
        'total' => [
            'label' => ['type' => 'text', 'required' => true, 'max' => 100],
            'value' => ['type' => 'ref', 'context' => 'value', 'required' => true],
            'format' => ['type' => 'enum', 'values' => self::FORMATS],
        ],
        'note' => [
            'label' => ['type' => 'text', 'max' => 100],
            'value' => ['type' => 'ref', 'context' => 'value'],
            'text' => ['type' => 'text', 'max' => 2000],
        ],
        'spacer' => [
            'height_mm' => ['type' => 'int', 'required' => true, 'min' => 1, 'max' => 100],
        ],
        'two_columns' => [
            'left' => ['type' => 'blocks', 'required' => true, 'max' => 20],
            'right' => ['type' => 'blocks', 'required' => true, 'max' => 20],
        ],
    ];

    /** the languages of a document (the languages of Exment) */
    public const LOCALES = ['ja', 'en', 'vi', 'zh_CN', 'ko', 'de', 'es'];

    /**
     * The languages a layout may be written in: those of LOCALES the users of the site may choose
     * (UserLocale::allowed; all of LOCALES when it names none of them).
     *
     * @return array<int, string>
     */
    public static function allowedLocales(): array
    {
        $allowed = array_values(array_intersect(self::LOCALES, \Exceedone\Exment\Services\UserLocale::allowed()));
        return $allowed === [] ? self::LOCALES : $allowed;
    }

    /**
     * The keys of the layout itself.
     *
     * @var array<string, array<string, mixed>>
     */
    public const TOP_KEYS = [
        'schema' => ['type' => 'int', 'required' => true, 'min' => self::VERSION, 'max' => self::VERSION],
        'table' => ['type' => 'table', 'required' => true],
        'paper' => ['type' => 'object', 'keys' => [
            'size' => ['type' => 'enum', 'values' => self::PAPER_SIZES],
            'orientation' => ['type' => 'enum', 'values' => self::ORIENTATIONS],
            'margin_mm' => ['type' => 'int', 'min' => 0, 'max' => 50],
        ]],
        'font' => ['type' => 'enum', 'values' => self::FONTS],
        // the language of the document (its fixed words, dates and font): the same PDF whoever makes it.
        // One of allowedLocales()
        'locale' => ['type' => 'locale'],
        'issuer' => ['type' => 'code'],
        'file_name' => ['type' => 'file_name', 'max' => 200],
        'blocks' => ['type' => 'blocks', 'required' => true, 'min' => 1, 'max' => 100],
    ];

    protected ?LayoutColumns $columns;

    /** @var array<string, int> */
    protected array $lines;

    /** @var array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}> */
    protected array $errors = [];

    /** the table of the layout, when it exists (or is not checked) */
    protected ?string $table = null;

    protected int $blockCount = 0;

    /** @var array<int, string> the paths of the tax_summary blocks */
    protected array $taxSummaries = [];

    /** @var array<int, string> the paths of the @tax references */
    protected array $taxReferences = [];

    /**
     * @param array<string, int> $lines
     */
    protected function __construct(?LayoutColumns $columns, array $lines)
    {
        $this->columns = $columns;
        $this->lines = $lines;
    }

    /**
     * Check a layout written as JSON (from the screen, an import, or Claude).
     *
     * @param LayoutColumns|null $columns the tables and columns to check the references against (null: the form only)
     */
    public static function validateJson(string $json, ?LayoutColumns $columns = null): LayoutValidation
    {
        if (strlen($json) > self::MAX_BYTES) {
            return LayoutValidation::failed([static::makeError('', null, 'too_large', ['max' => (string)self::MAX_BYTES])]);
        }

        $scan = JsonLines::scan($json, self::MAX_JSON_DEPTH);
        if (isset($scan['error'])) {
            $params = array_map('strval', $scan['error']['params']);
            return LayoutValidation::failed([static::makeError('', $scan['error']['line'], $scan['error']['code'], $params)]);
        }

        $definition = json_decode($json, true, self::MAX_JSON_DEPTH + 1);
        if (!is_array($definition) || array_is_list($definition) && $definition !== []) {
            return LayoutValidation::failed([static::makeError('', 1, 'type', ['expected' => 'object'])]);
        }
        return static::validate($definition, $columns, $scan['lines']);
    }

    /**
     * Check a layout given as an array.
     *
     * @param array<mixed> $definition
     * @param LayoutColumns|null $columns the tables and columns to check the references against (null: the form only)
     * @param array<string, int> $lines the lines of the paths, when it was a JSON text (JsonLines)
     */
    public static function validate(array $definition, ?LayoutColumns $columns = null, array $lines = []): LayoutValidation
    {
        $json = json_encode($definition, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > self::MAX_BYTES) {
            return LayoutValidation::failed([static::makeError('', null, 'too_large', ['max' => (string)self::MAX_BYTES])]);
        }
        if (static::depth($definition) > self::MAX_JSON_DEPTH) {
            return LayoutValidation::failed([static::makeError('', null, 'too_deep', ['max' => (string)self::MAX_JSON_DEPTH])]);
        }

        $schema = new self($columns, $lines);
        $schema->checkObject('', $definition, self::TOP_KEYS, ['nesting' => 1, 'child' => null]);
        $schema->checkTax();
        if ($lines !== []) {
            // in the order of the text (a stable sort: the same line keeps the order of the check)
            usort($schema->errors, fn ($a, $b) => ($a['line'] ?? PHP_INT_MAX) <=> ($b['line'] ?? PHP_INT_MAX));
        }

        return $schema->errors === [] ? LayoutValidation::passed($definition) : LayoutValidation::failed($schema->errors);
    }

    /**
     * The block types.
     *
     * @return array<int, string>
     */
    public static function blockTypes(): array
    {
        return array_keys(self::BLOCKS);
    }

    // ---------------------------------------------------------------- the walk

    /**
     * @param mixed $value
     * @param array<string, array<string, mixed>> $keys
     * @param array{nesting: int, child: string|null} $context
     */
    protected function checkObject(string $path, $value, array $keys, array $context): void
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->error($path, 'type', ['expected' => 'object']);
            return;
        }
        foreach ($value as $key => $_) {
            if (!array_key_exists($key, $keys)) {
                $this->error(JsonLines::child($path, (string)$key), 'unknown_key', ['key' => (string)$key, 'allowed' => implode(', ', array_keys($keys))]);
            }
        }
        // in the order of the rules: the source of a block (its child table) before its columns
        foreach ($keys as $key => $rule) {
            $childPath = JsonLines::child($path, $key);
            if (!array_key_exists($key, $value) || $value[$key] === null) {
                if ($rule['required'] ?? false) {
                    $this->error($childPath, 'required', ['key' => $key]);
                }
                continue;
            }
            $child = $this->checkValue($childPath, $value[$key], $rule, $context);
            if ($child !== null) {
                $context['child'] = $child;
            }
        }
    }

    /**
     * @param mixed $value
     * @param array<string, mixed> $rule
     * @param array{nesting: int, child: string|null} $context
     * @return string|null the child table, when the value is a "@loop" reference
     */
    protected function checkValue(string $path, $value, array $rule, array $context): ?string
    {
        switch ($rule['type']) {
            case 'string':
            case 'text':
            case 'file_name':
                if (!is_string($value)) {
                    $this->error($path, 'type', ['expected' => 'string']);
                    return null;
                }
                if (isset($rule['max']) && mb_strlen($value) > $rule['max']) {
                    $this->error($path, 'too_long', ['max' => (string)$rule['max']]);
                }
                if ($rule['type'] === 'file_name') {
                    $this->checkFileName($path, $value);
                }
                return null;

            case 'code':
                if (!is_string($value) || preg_match(self::CODE_PATTERN, $value) !== 1) {
                    $this->error($path, 'code', []);
                }
                return null;

            case 'int':
                if (!is_int($value)) {
                    $this->error($path, 'type', ['expected' => 'integer']);
                    return null;
                }
                if ((isset($rule['min']) && $value < $rule['min']) || (isset($rule['max']) && $value > $rule['max'])) {
                    $this->error($path, 'range', ['min' => (string)($rule['min'] ?? ''), 'max' => (string)($rule['max'] ?? '')]);
                }
                return null;

            case 'bool':
                if (!is_bool($value)) {
                    $this->error($path, 'type', ['expected' => 'true / false']);
                }
                return null;

            case 'enum':
                if (!is_string($value) || !in_array($value, $rule['values'], true)) {
                    $this->error($path, 'enum', ['allowed' => implode(', ', $rule['values'])]);
                }
                return null;

            case 'locale':
                $allowed = static::allowedLocales();
                if (!is_string($value) || !in_array($value, $allowed, true)) {
                    $this->error($path, 'enum', ['allowed' => implode(', ', $allowed)]);
                }
                return null;

            case 'table':
                if (!is_string($value) || preg_match('/^' . self::NAME_PATTERN . '$/', $value) !== 1) {
                    $this->error($path, 'type', ['expected' => 'table name']);
                    return null;
                }
                if (isset($this->columns) && !$this->columns->tableExists($value)) {
                    $this->error($path, 'unknown_table', ['table' => $value]);
                    return null;
                }
                $this->table = $value;
                return null;

            case 'ref':
                if (!is_string($value)) {
                    $this->error($path, 'type', ['expected' => 'reference (@...)']);
                    return null;
                }
                return $this->checkReference($path, $value, $rule['context'], $context);

            case 'object':
                $this->checkObject($path, $value, $rule['keys'], $context);
                return null;

            case 'list':
                if (!$this->checkList($path, $value, $rule)) {
                    return null;
                }
                foreach ($value as $index => $item) {
                    $this->checkValue(JsonLines::item($path, $index), $item, $rule['of'], $context);
                }
                return null;

            case 'blocks':
                if ($context['nesting'] > self::MAX_NESTING) {
                    $this->error($path, 'nesting', ['max' => (string)self::MAX_NESTING]);
                    return null;
                }
                if (!$this->checkList($path, $value, $rule)) {
                    return null;
                }
                foreach ($value as $index => $block) {
                    $this->checkBlock(JsonLines::item($path, $index), $block, $context['nesting']);
                }
                return null;
        }
        // a rule of this class that has no check: a mistake in BLOCKS
        throw new \LogicException("Unknown rule type: {$rule['type']}");
    }

    /**
     * @param mixed $value
     * @param array<string, mixed> $rule
     * @phpstan-assert-if-true array<int, mixed> $value
     */
    protected function checkList(string $path, $value, array $rule): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->error($path, 'type', ['expected' => 'list']);
            return false;
        }
        if (isset($rule['min']) && count($value) < $rule['min']) {
            $this->error($path, 'too_few', ['min' => (string)$rule['min']]);
        }
        if (isset($rule['max']) && count($value) > $rule['max']) {
            $this->error($path, 'too_many', ['max' => (string)$rule['max']]);
            return false;
        }
        return true;
    }

    /**
     * @param mixed $block
     */
    protected function checkBlock(string $path, $block, int $nesting): void
    {
        if (++$this->blockCount > self::MAX_BLOCKS) {
            // said once
            if ($this->blockCount === self::MAX_BLOCKS + 1) {
                $this->error($path, 'too_many_blocks', ['max' => (string)self::MAX_BLOCKS]);
            }
            return;
        }
        if (!is_array($block) || ($block !== [] && array_is_list($block))) {
            $this->error($path, 'type', ['expected' => 'object']);
            return;
        }
        $type = $block['type'] ?? null;
        if (!isset($type)) {
            $this->error(JsonLines::child($path, 'type'), 'required', ['key' => 'type']);
            return;
        }
        if (!is_string($type) || !array_key_exists($type, self::BLOCKS)) {
            $this->error(JsonLines::child($path, 'type'), 'unknown_block', ['type' => is_scalar($type) ? (string)$type : '', 'allowed' => implode(', ', array_keys(self::BLOCKS))]);
            return;
        }
        if ($type === 'tax_summary') {
            $this->taxSummaries[] = $path;
        }
        if ($type === 'note' && !isset($block['value']) && !isset($block['text'])) {
            $this->error($path, 'note_empty', []);
        }
        $this->checkObject($path, $block, self::COMMON_KEYS + self::BLOCKS[$type], ['nesting' => $nesting + 1, 'child' => null]);
    }

    /**
     * @param string $context value, row or loop
     * @param array{nesting: int, child: string|null} $where
     * @return string|null the child table of a "@loop" reference
     */
    protected function checkReference(string $path, string $value, string $context, array $where): ?string
    {
        $allowed = [
            'value' => ['value', 'tax', 'issuer', 'system'],
            'row' => ['row'],
            'loop' => ['loop'],
        ][$context];

        $name = self::NAME_PATTERN;
        if (preg_match("/^@([a-z]+)\\.({$name})(?:\\.({$name}))?$/", $value, $matches) !== 1) {
            $this->error($path, 'reference', ['value' => $value, 'allowed' => '@' . implode('.…, @', $allowed) . '.…']);
            return null;
        }
        $kind = $matches[1];
        $first = $matches[2];
        $second = $matches[3] ?? null;
        if (!in_array($kind, $allowed, true)) {
            $this->error($path, 'reference', ['value' => $value, 'allowed' => '@' . implode('.…, @', $allowed) . '.…']);
            return null;
        }

        switch ($kind) {
            case 'value':
                if (isset($this->table)) {
                    $this->checkColumn($path, $this->table, $first, $second);
                }
                return null;

            case 'row':
                if ($first === 'no' && !isset($second)) {
                    return null;
                }
                if (isset($where['child'])) {
                    $this->checkColumn($path, $where['child'], $first, $second);
                }
                return null;

            case 'loop':
                if (isset($second)) {
                    $this->error($path, 'reference', ['value' => $value, 'allowed' => '@loop.<child table>']);
                    return null;
                }
                if (isset($this->table, $this->columns) && !$this->columns->isChildTable($this->table, $first)) {
                    $this->error($path, 'not_child_table', ['table' => $this->table, 'child' => $first]);
                    return null;
                }
                return $first;

            case 'tax':
                if (isset($second) || !in_array($first, self::TAX_VALUES, true)) {
                    $this->error($path, 'reference', ['value' => $value, 'allowed' => '@tax.' . implode(', @tax.', self::TAX_VALUES)]);
                    return null;
                }
                $this->taxReferences[] = $path;
                return null;

            case 'issuer':
                if (isset($second) || !in_array($first, self::ISSUER_FIELDS, true)) {
                    $this->error($path, 'reference', ['value' => $value, 'allowed' => '@issuer.' . implode(', @issuer.', self::ISSUER_FIELDS)]);
                }
                return null;

            case 'system':
                if (isset($second) || !in_array($first, self::SYSTEM_VALUES, true)) {
                    $this->error($path, 'reference', ['value' => $value, 'allowed' => '@system.' . implode(', @system.', self::SYSTEM_VALUES)]);
                }
                return null;
        }
    }

    /**
     * A column of a table, or (with $second) a column of the table a select_table column points to.
     */
    protected function checkColumn(string $path, string $table, string $first, ?string $second): void
    {
        if (!isset($this->columns)) {
            return;
        }
        if (!$this->columns->columnExists($table, $first)) {
            $this->error($path, 'unknown_column', ['table' => $table, 'column' => $first]);
            return;
        }
        if (!isset($second)) {
            return;
        }
        $target = $this->columns->selectTargetTable($table, $first);
        if ($target === null) {
            $this->error($path, 'not_select_table', ['table' => $table, 'column' => $first]);
            return;
        }
        if (!$this->columns->columnExists($target, $second)) {
            $this->error($path, 'unknown_column', ['table' => $target, 'column' => $second]);
        }
    }

    /**
     * The name of the PDF file: text, and references in braces ("見積書_{@value.quote_title}_{@system.date}").
     */
    protected function checkFileName(string $path, string $value): void
    {
        $parts = preg_split('/(\{[^{}]*\})/u', $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        foreach ($parts === false ? [] : $parts as $part) {
            if (str_starts_with($part, '{') && str_ends_with($part, '}')) {
                $this->checkReference($path, substr($part, 1, -1), 'value', ['nesting' => 1, 'child' => null]);
                continue;
            }
            if (preg_match('/[\\\\\/:*?"<>|{}\x00-\x1f]/', $part) === 1) {
                $this->error($path, 'file_name', []);
                return;
            }
        }
    }

    /**
     * The totals of the tax come from the one tax_summary block.
     */
    protected function checkTax(): void
    {
        if (count($this->taxSummaries) > 1) {
            $this->error($this->taxSummaries[1], 'tax_summary_twice', []);
        }
        if ($this->taxSummaries === [] && $this->taxReferences !== []) {
            $this->error($this->taxReferences[0], 'tax_without_summary', []);
        }
    }

    // ---------------------------------------------------------------- the errors

    /**
     * @param array<string, string> $params
     */
    protected function error(string $path, string $code, array $params): void
    {
        $this->errors[] = static::makeError($path, $this->lineOf($path), $code, $params);
    }

    /**
     * The line of the value, or of the nearest object or list it is in (a key not written).
     */
    protected function lineOf(string $path): ?int
    {
        while (true) {
            if (isset($this->lines[$path])) {
                return $this->lines[$path];
            }
            if ($path === '') {
                return null;
            }
            $cut = max((int)strrpos($path, '.'), (int)strrpos($path, '['));
            $path = $cut > 0 ? substr($path, 0, $cut) : '';
        }
    }

    /**
     * @param array<string, string> $params
     * @return array{path: string, line: int|null, code: string, params: array<string, string>, message: string}
     */
    public static function makeError(string $path, ?int $line, string $code, array $params): array
    {
        $message = exmtrans("document_layout.errors.{$code}", $params);
        $where = $path === '' ? exmtrans('document_layout.errors.whole') : $path;
        $full = isset($line)
            ? exmtrans('document_layout.errors.at_line', ['path' => $where, 'line' => (string)$line, 'message' => $message])
            : exmtrans('document_layout.errors.at', ['path' => $where, 'message' => $message]);
        return ['path' => $path, 'line' => $line, 'code' => $code, 'params' => $params, 'message' => $full];
    }

    /**
     * @param mixed $value
     */
    protected static function depth($value): int
    {
        if (!is_array($value)) {
            return 0;
        }
        $max = 0;
        foreach ($value as $item) {
            $max = max($max, static::depth($item));
            if ($max > self::MAX_JSON_DEPTH) {
                break;
            }
        }
        return $max + 1;
    }
}
