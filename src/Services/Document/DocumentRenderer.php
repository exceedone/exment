<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Model\DocumentIssuer;

/**
 * Draws a document layout (checked by DocumentLayoutSchema) for one record: the layout and the
 * data → safe HTML → TCPDF → PDF (forms without templates, phase F3).
 *
 * Safe HTML:
 * - every text, of the data and of the layout (labels, fixed texts), is escaped; a new line
 *   becomes <br />. The layout has no HTML, no script, no style of its own: the tags and the
 *   styles here come from this class only, filled with the values of its fixed lists (align,
 *   size) and numbers.
 * - the only images are the logo and the seal of the issuer: files of Exment, read here and put
 *   in the HTML as data (<img src="@base64...">), PNG or JPEG only, 2 MB at most. TCPDF never
 *   reads a URL or a path of the server for this HTML. <tcpdf> calls stay off (K_TCPDF_CALLS_IN_HTML).
 *
 * The lines are the rows of the child table of "@loop.<child>" (as the person may see them), the
 * tax is TaxSummary (rounded once per rate), the issuer is DocumentIssuer. The table of the lines
 * repeats its header on each page (<thead>), and a line is not cut between two pages (nobr).
 *
 * The limits: the lines of a table (max_rows, 500 by default, 2000 at most), 100 pages. Over a
 * limit, nothing is made (a document with lines missing would be wrong).
 *
 * Pure: the data comes from a DocumentContext (ExmentDocumentContext for the login user).
 */
class DocumentRenderer
{
    public const DEFAULT_MAX_ROWS = 500;
    public const MAX_ROWS = 2000;
    public const MAX_PAGES = 100;
    public const MAX_IMAGE_BYTES = 2097152;

    /** the font when no font is embedded (or the font file is not there) */
    public const CID_FONT = 'cid0jp';

    public const DEFAULT_ISSUER_FIELDS = ['name', 'postal_code', 'address', 'tel', 'registration_number'];

    protected const FONT_SIZES = ['small' => 8, 'normal' => 10, 'large' => 14];
    protected const TITLE_SIZES = ['small' => 13, 'normal' => 17, 'large' => 21];

    /** @var array<mixed> */
    protected array $definition;

    protected DocumentContext $context;

    /** @var array<string, array<int, DocumentRecord>> the rows of each child table */
    protected array $rows = [];

    /** true while the PDF is made: a seal with "overlap" is drawn over the text, not in the HTML */
    protected bool $forPdf = false;

    /** the column the blocks are in now: full (the width of the page), left or right (two_columns) */
    protected string $column = 'full';

    /**
     * The seals to draw over the text of the row just written (overlap).
     *
     * @var array<int, array{content: string, width: int, x: int, y: int, opacity: int, column: string}>
     */
    protected array $overlays = [];

    protected ?TaxSummary $tax = null;

    /**
     * @param array<mixed> $definition
     */
    protected function __construct(array $definition, DocumentContext $context)
    {
        $this->definition = $definition;
        $this->context = $context;
        $this->locale = static::localeOf($definition);
    }

    /** the language of the fixed words of the document */
    protected string $locale = 'ja';

    /**
     * The language of the fixed words of a document (ISS02999): the one of the layout, or the
     * language of the site; never the one of who makes it (the same PDF whoever makes it).
     *
     * @param array<mixed> $definition
     */
    public static function localeOf(array $definition): string
    {
        $locale = $definition['locale'] ?? null;
        if (is_string($locale) && in_array($locale, DocumentLayoutSchema::LOCALES, true)) {
            return $locale;
        }
        $site = \Exceedone\Exment\Services\UserLocale::siteDefault();
        return in_array($site, DocumentLayoutSchema::LOCALES, true) ? $site : 'ja';
    }

    /** A fixed word of the document in its language. */
    protected function word(string $key): string
    {
        return strval(trans('exment::exment.document_layout.pdf.' . $key, [], $this->locale));
    }

    /**
     * The HTML of the document, for TCPDF.
     *
     * @param array<mixed> $definition a layout checked by DocumentLayoutSchema
     * @throws DocumentRenderException
     */
    public static function html(array $definition, DocumentContext $context): string
    {
        $renderer = new self($definition, $context);
        $renderer->prepareTax();
        return $renderer->blocks((array)($definition['blocks'] ?? []), true);
    }

    /**
     * The summary of the document, for the mail that sends it and the page where it is received
     * (ISS02990, S5): its title (the first title), the issuer, the addressee, and the rows of the
     * fields blocks and of the total, as the document shows them.
     *
     * @param array<mixed> $definition a layout checked by DocumentLayoutSchema
     * @return array{title: string, issuer: string, addressee: string, rows: array<int, array{label: string, value: string}>}
     * @throws DocumentRenderException
     */
    public static function summary(array $definition, DocumentContext $context): array
    {
        $renderer = new self($definition, $context);
        $renderer->prepareTax();
        $issuer = $context->issuer(static::code($definition['issuer'] ?? null));
        $summary = ['title' => '', 'issuer' => $issuer !== null ? strval($issuer->name) : '', 'addressee' => '', 'rows' => []];
        $renderer->summarize((array)($definition['blocks'] ?? []), $summary);
        return $summary;
    }

    /**
     * @param array<mixed> $blocks
     * @param array{title: string, issuer: string, addressee: string, rows: array<int, array{label: string, value: string}>} $summary
     */
    protected function summarize(array $blocks, array &$summary): void
    {
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            switch (strval($block['type'] ?? '')) {
                case 'title':
                    if ($summary['title'] === '') {
                        $summary['title'] = strval($block['text'] ?? '');
                    }
                    break;
                case 'addressee':
                    if ($summary['addressee'] === '') {
                        $name = $this->format($this->resolve(strval($block['name'] ?? '')), null);
                        $suffix = strval($block['suffix'] ?? '');
                        $summary['addressee'] = trim($name . ($name !== '' && $suffix !== '' ? ' ' . $suffix : ''));
                    }
                    break;
                case 'fields':
                    foreach ((array)($block['items'] ?? []) as $item) {
                        $value = $this->format($this->resolve(strval($item['value'] ?? '')), $item['format'] ?? null);
                        if ($value !== '') {
                            $summary['rows'][] = ['label' => strval($item['label'] ?? ''), 'value' => $value];
                        }
                    }
                    break;
                case 'total':
                    $summary['rows'][] = ['label' => strval($block['label'] ?? ''), 'value' => $this->format($this->resolve(strval($block['value'] ?? '')), $block['format'] ?? 'yen')];
                    break;
                case 'two_columns':
                    $this->summarize((array)($block['left'] ?? []), $summary);
                    $this->summarize((array)($block['right'] ?? []), $summary);
                    break;
            }
        }
    }

    /**
     * The PDF of the document.
     *
     * @param array<mixed> $definition a layout checked by DocumentLayoutSchema
     * @param array<string, mixed> $options
     *   - font_file: the TrueType font (an OFL Japanese font) embedded (a subset) when the layout's font is "embedded"
     *   - font_dir: where TCPDF keeps the font made from it (writable)
     *   - compress: compress the PDF (default true)
     * @throws DocumentRenderException
     */
    public static function pdf(array $definition, DocumentContext $context, array $options = []): DocumentPdf
    {
        $renderer = new self($definition, $context);
        $renderer->forPdf = true;
        $renderer->prepareTax();
        // the HTML of each top block, and the seals to draw over it
        $segments = [];
        foreach ((array)($definition['blocks'] ?? []) as $block) {
            if (!is_array($block) || ($block['visible'] ?? true) === false) {
                continue;
            }
            $html = $renderer->block($block) . '<div style="font-size:5pt;">&nbsp;</div>';
            $segments[] = [$html, $renderer->takeOverlays()];
        }
        $hasOverlays = array_filter($segments, fn ($segment) => $segment[1] !== []) !== [];
        $fileName = $renderer->fileName();

        [$font, $fontFile, $fallback] = static::font(strval($definition['font'] ?? 'embedded'), $options);
        if (isset($fontFile)) {
            static::warnMissingLetters(implode('', array_column($segments, 0)), $fontFile, $fileName);
        }

        $paper = (array)($definition['paper'] ?? []);
        $margin = intval($paper['margin_mm'] ?? 15);
        $pdf = new \TCPDF(strval($paper['orientation'] ?? 'P'), 'mm', strval($paper['size'] ?? 'A4'), true, 'UTF-8', false);
        $pdf->setCompression(boolval($options['compress'] ?? true));
        $pdf->SetCreator('Exment');
        $pdf->SetTitle($fileName);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins($margin, $margin, $margin);
        $pdf->SetAutoPageBreak(true, $margin);
        $pdf->setFontSubsetting(true);
        if (isset($fontFile)) {
            // one file for the bold and the italic too (the HTML has <b>)
            foreach (['B', 'I', 'BI'] as $style) {
                $pdf->AddFont($font, $style, $fontFile);
            }
        }
        $pdf->SetFont($font, '', static::FONT_SIZES['normal'], $fontFile ?? '');
        $pdf->AddPage();
        if (!$hasOverlays) {
            // as before: the whole document in one piece
            $pdf->writeHTML(implode('', array_column($segments, 0)), true, false, true, false, '');
        } else {
            foreach ($segments as [$html, $overlays]) {
                $page = $pdf->getPage();
                $top = $pdf->GetY();
                $pdf->writeHTML($html, false, false, true, false, '');
                static::drawOverlays($pdf, $overlays, $page, $top, $margin);
            }
        }
        $pdf->lastPage();

        $pages = $pdf->getNumPages();
        if ($pages > self::MAX_PAGES) {
            throw new DocumentRenderException('too_many_pages', ['max' => (string)self::MAX_PAGES]);
        }
        return new DocumentPdf(strval($pdf->Output('', 'S')), $pages, $fileName, $font, $fallback);
    }

    /**
     * The letters of the document the embedded font has not (they would print as boxes): logged, a
     * few of them, with the font (as Vietnamese in a Japanese font: a font of the language is set
     * with EXMENT_DOCUMENT_FONT_FILE_<LANGUAGE>).
     *
     * @return array<int, string> the letters missing (for the tests)
     */
    public static function warnMissingLetters(string $html, string $fontFile, string $fileName = ''): array
    {
        $widths = static::fontWidths($fontFile);
        if ($widths === []) {
            return [];
        }
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $missing = [];
        foreach (array_unique(preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []) as $letter) {
            $code = mb_ord($letter, 'UTF-8');
            // the controls and the spaces are not drawn from the font
            if ($code < 0x21 || ($code >= 0x7F && $code <= 0xA0)) {
                continue;
            }
            if (!array_key_exists($code, $widths)) {
                $missing[] = $letter;
            }
        }
        if ($missing !== []) {
            \Log::warning('[DocumentLayout] the font ' . basename($fontFile) . ' has not ' . count($missing) . ' letter(s) of the document'
                . ($fileName !== '' ? ' ' . $fileName : '') . ': ' . implode('', array_slice($missing, 0, 20))
                . ' (a font of the language: EXMENT_DOCUMENT_FONT_FILE_<LANGUAGE>)');
        }
        return $missing;
    }

    /**
     * The widths of the letters of a font made by TCPDF (its .php file sets $cw: code => width).
     *
     * @return array<int, int>
     */
    protected static function fontWidths(string $fontFile): array
    {
        static $cache = [];
        if (!isset($cache[$fontFile])) {
            $cache[$fontFile] = (static function (string $file): array {
                /** @var mixed $cw set by the file */
                $cw = null;
                if (is_file($file)) {
                    include $file;
                }
                return is_array($cw) ? $cw : [];
            })($fontFile);
        }
        return $cache[$fontFile];
    }

    /**
     * The seals of the blocks drawn since the last call (to draw over their row), and none after.
     *
     * @return array<int, array{content: string, width: int, x: int, y: int, opacity: int, column: string}>
     */
    protected function takeOverlays(): array
    {
        $overlays = $this->overlays;
        $this->overlays = [];
        return $overlays;
    }

    /**
     * Draw the seals of a row over its text: after the text, a little transparent, on the page
     * where the row began, from the right edge of their column and the top of the row.
     *
     * @param array<int, array{content: string, width: int, x: int, y: int, opacity: int, column: string}> $overlays
     */
    protected static function drawOverlays(\TCPDF $pdf, array $overlays, int $page, float $top, int $margin): void
    {
        if ($overlays === []) {
            return;
        }
        $lastPage = $pdf->getPage();
        $x0 = $pdf->GetX();
        $y0 = $pdf->GetY();
        $pageWidth = $pdf->getPageWidth();
        $inner = $pageWidth - 2 * $margin;
        $pdf->setPage($page);
        foreach ($overlays as $overlay) {
            $right = $overlay['column'] === 'left' ? $margin + $inner / 2 : $pageWidth - $margin;
            $x = $right - $overlay['x'] - $overlay['width'];
            $y = $top + $overlay['y'];
            $pdf->setAlpha($overlay['opacity'] / 100);
            $pdf->Image('@' . $overlay['content'], $x, $y, $overlay['width'], 0, '', '', '', false, 300);
            $pdf->setAlpha(1);
        }
        $pdf->setPage($lastPage);
        $pdf->SetXY($x0, $y0);
    }

    /**
     * The font of TCPDF: an embedded font made from the TrueType file, or the CID font.
     *
     * @param array<string, mixed> $options
     * @return array{0: string, 1: string|null, 2: bool} the font, its file for TCPDF, whether it fell back to the CID font
     */
    protected static function font(string $font, array $options): array
    {
        if ($font !== 'embedded') {
            return [self::CID_FONT, null, false];
        }
        $ttf = $options['font_file'] ?? null;
        $dir = $options['font_dir'] ?? null;
        if (!is_string($ttf) || !is_file($ttf) || !is_readable($ttf) || !is_string($dir) || $dir === '') {
            return [self::CID_FONT, null, true];
        }
        $dir = rtrim($dir, '/\\') . '/';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        // TCPDF names a font after its file: two fonts of the same file name (of two languages, or a
        // font replaced under the same name) would be one. The file is copied first under a name
        // with a hash of its path, size and time, so each is a font of its own
        $real = strval(realpath($ttf) ?: $ttf);
        $stem = strtolower(preg_replace('/[^A-Za-z0-9]/', '', pathinfo($ttf, PATHINFO_FILENAME)) ?: 'font');
        $copy = $dir . substr($stem, 0, 20) . substr(sha1($real . '|' . intval(@filesize($ttf)) . '|' . intval(@filemtime($ttf))), 0, 10) . '.ttf';
        if (!is_file($copy) && !@copy($ttf, $copy)) {
            return [self::CID_FONT, null, true];
        }
        // made once from the file; TCPDF keeps it in font_dir and embeds only the letters used
        $name = \TCPDF_FONTS::addTTFfont($copy, 'TrueTypeUnicode', '', 32, $dir);
        if (!is_string($name) || !is_file($dir . $name . '.php')) {
            return [self::CID_FONT, null, true];
        }
        return [$name, $dir . $name . '.php', false];
    }

    // ---------------------------------------------------------------- the blocks

    /**
     * @param array<mixed> $blocks
     */
    protected function blocks(array $blocks, bool $top = false): string
    {
        $html = '';
        foreach ($blocks as $block) {
            if (!is_array($block) || ($block['visible'] ?? true) === false) {
                continue;
            }
            $html .= $this->block($block);
            if ($top) {
                $html .= '<div style="font-size:5pt;">&nbsp;</div>';
            }
        }
        return $html;
    }

    /**
     * @param array<mixed> $block
     */
    protected function block(array $block): string
    {
        $type = strval($block['type'] ?? '');
        switch ($type) {
            case 'title':
                $size = self::TITLE_SIZES[$block['size'] ?? 'normal'] ?? self::TITLE_SIZES['normal'];
                return '<div style="text-align:' . $this->align($block, 'center') . ';font-size:' . $size . 'pt;font-weight:bold;">'
                    . static::text(strval($block['text'] ?? '')) . '</div>';

            case 'text':
                return '<div style="text-align:' . $this->align($block, 'left') . ';font-size:' . $this->size($block) . 'pt;">'
                    . static::text(strval($block['text'] ?? '')) . '</div>';

            case 'issuer':
                return $this->issuerBlock($block);

            case 'seal':
                return $this->sealBlock($block);

            case 'addressee':
                $name = $this->format($this->resolve(strval($block['name'] ?? '')), null);
                $suffix = strval($block['suffix'] ?? '');
                $html = '<div style="font-size:14pt;"><u>' . static::text($name . ($suffix !== '' ? ' ' . $suffix : '')) . '</u></div>';
                foreach ((array)($block['lines'] ?? []) as $line) {
                    $text = $this->format($this->resolve(strval($line)), null);
                    if ($text !== '') {
                        $html .= '<div style="font-size:9pt;">' . static::text($text) . '</div>';
                    }
                }
                return $html;

            case 'fields':
                $border = ($block['border'] ?? false) === true;
                $html = $border ? '<table border="0.5" cellpadding="3">' : '<table cellpadding="2">';
                foreach ((array)($block['items'] ?? []) as $item) {
                    $value = $this->format($this->resolve(strval($item['value'] ?? '')), $item['format'] ?? null);
                    $html .= $border
                        ? '<tr><td width="45%" style="background-color:#eeeeee;">' . static::text(strval($item['label'] ?? ''))
                            . '</td><td width="55%" align="right">' . static::text($value) . '</td></tr>'
                        : '<tr><td width="35%" style="color:#555555;">' . static::text(strval($item['label'] ?? ''))
                            . '</td><td width="65%">' . static::text($value) . '</td></tr>';
                }
                return $html . '</table>';

            case 'items':
                return $this->itemsBlock($block);

            case 'tax_summary':
                return $this->taxBlock($block);

            case 'total':
                $value = $this->format($this->resolve(strval($block['value'] ?? '')), $block['format'] ?? 'yen');
                return '<table border="0.5" cellpadding="4"><tr>'
                    . '<td width="40%" style="background-color:#eeeeee;font-weight:bold;">' . static::text(strval($block['label'] ?? '')) . '</td>'
                    . '<td width="60%" align="right" style="font-size:14pt;font-weight:bold;">' . static::text($value) . '</td>'
                    . '</tr></table>';

            case 'note':
                $text = isset($block['value'])
                    ? $this->format($this->resolve(strval($block['value'])), null)
                    : strval($block['text'] ?? '');
                // a note of a value that is empty: nothing, not even its label
                if (isset($block['value']) && trim($text) === '') {
                    return '';
                }
                $label = strval($block['label'] ?? '');
                return '<div>' . ($label !== '' ? '<b>' . static::text($label) . '</b><br />' : '') . static::text($text) . '</div>';

            case 'spacer':
                $points = round(max(1, min(100, intval($block['height_mm'] ?? 5))) * 2.835, 1);
                return '<div style="font-size:' . $points . 'pt;line-height:1;">&nbsp;</div>';

            case 'two_columns':
                $this->column = 'left';
                $left = $this->blocks((array)($block['left'] ?? []));
                $this->column = 'right';
                $right = $this->blocks((array)($block['right'] ?? []));
                $this->column = 'full';
                return '<table cellpadding="0"><tr>'
                    . '<td width="50%">' . $left . '</td>'
                    . '<td width="50%">' . $right . '</td>'
                    . '</tr></table>';
        }
        // the schema knows no other block
        return '';
    }

    /**
     * @param array<mixed> $block
     */
    protected function issuerBlock(array $block): string
    {
        $issuer = $this->issuerOf($block);
        $show = isset($block['show']) ? (array)$block['show'] : self::DEFAULT_ISSUER_FIELDS;
        $html = '';
        foreach ($show as $field) {
            $field = strval($field);
            if ($field === 'logo') {
                $html .= $this->image($issuer->logo_file_uuid, 30);
                continue;
            }
            $value = trim(strval($issuer->{$field} ?? ''));
            if ($value === '') {
                continue;
            }
            switch ($field) {
                case 'name':
                    $html .= '<div style="font-size:12pt;font-weight:bold;">' . static::text($value) . '</div>';
                    break;
                case 'postal_code':
                    // the postal mark is Japanese
                    $html .= '<div>' . (str_starts_with(strval(app()->getLocale()), 'ja') ? '〒' : '') . static::text($value) . '</div>';
                    break;
                case 'address':
                    $html .= '<div>' . static::text($value) . '</div>';
                    break;
                default:
                    $html .= '<div>' . static::text($this->word($field)) . ': ' . static::text($value) . '</div>';
            }
        }
        // the issuer in the right column of two_columns: on the right unless the layout says otherwise
        // (the presets of all kinds put it there; a layout made before without "align" too)
        return '<div style="text-align:' . $this->align($block, $this->column === 'right' ? 'right' : 'left') . ';font-size:9pt;">' . $html . '</div>';
    }

    /**
     * @param array<mixed> $block
     */
    protected function sealBlock(array $block): string
    {
        $issuer = $this->issuerOf($block);
        // the seal of an issuer: only for the people who may use it
        if (!$this->context->maySeal($issuer)) {
            throw new DocumentRenderException('seal_denied', ['issuer' => $issuer->name]);
        }
        $width = max(5, min(50, intval($block['width_mm'] ?? 20)));
        if ($this->forPdf && ($block['overlap'] ?? false) === true) {
            // over the text of the row: drawn after it (pdf()), not in the HTML
            $content = $this->imageContent($issuer->seal_file_uuid);
            if ($content !== null) {
                $this->overlays[] = [
                    'content' => $content,
                    'width' => $width,
                    'x' => max(0, min(100, intval($block['offset_x_mm'] ?? 0))),
                    'y' => max(0, min(100, intval($block['offset_y_mm'] ?? 0))),
                    'opacity' => max(20, min(100, intval($block['opacity'] ?? 85))),
                    'column' => $this->column,
                ];
            }
            return '';
        }
        $image = $this->image($issuer->seal_file_uuid, $width);
        if ($image === '') {
            return '';
        }
        return '<table cellpadding="0"><tr><td align="' . $this->align($block, 'right') . '">' . $image . '</td></tr></table>';
    }

    /**
     * @param array<mixed> $block
     */
    protected function itemsBlock(array $block): string
    {
        $child = $this->loopTable(strval($block['source'] ?? ''));
        $rows = $this->rowsOf($child, intval($block['max_rows'] ?? self::DEFAULT_MAX_ROWS));
        if (isset($block['sort'])) {
            $rows = $this->sorted($rows, strval($block['sort']));
        }

        $columns = array_values((array)($block['columns'] ?? []));
        $widths = static::widths($columns);

        $html = '<table border="0.3" cellpadding="3"><thead><tr style="background-color:#eeeeee;font-weight:bold;">';
        foreach ($columns as $index => $column) {
            $html .= '<th width="' . $widths[$index] . '%" align="center">' . static::text(strval($column['label'] ?? '')) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $no => $row) {
            $html .= '<tr nobr="true">';
            foreach ($columns as $index => $column) {
                $value = $this->format($this->resolve(strval($column['value'] ?? ''), $row, $no + 1), $column['format'] ?? null);
                $html .= '<td width="' . $widths[$index] . '%" align="' . $this->align($column, 'left') . '">' . static::text($value) . '</td>';
            }
            $html .= '</tr>';
        }
        if ($rows === []) {
            $html .= '<tr>';
            foreach ($columns as $index => $column) {
                $html .= '<td width="' . $widths[$index] . '%"></td>';
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table>';
    }

    /**
     * Whether the amounts of the lines include the tax: as the layout says, else as the record says (its column
     * price_mode, by which its totals are saved: DocumentAutoValues), else no.
     *
     * @param array<mixed> $block the tax_summary block
     */
    protected function taxIncluded(array $block): bool
    {
        return ($block['price_mode'] ?? $this->context->record()->field(['price_mode'])['raw'] ?? 'exclusive') === 'inclusive';
    }

    /**
     * The table of the tax by rate: the rate, the amount of the rate, its tax.
     *
     * @param array<mixed> $block
     */
    protected function taxBlock(array $block): string
    {
        $inclusive = $this->taxIncluded($block);
        $html = '<table border="0.3" cellpadding="3"><thead><tr style="background-color:#eeeeee;font-weight:bold;">'
            . '<th width="30%" align="center">' . static::text($this->word('rate')) . '</th>'
            . '<th width="40%" align="center">' . static::text($this->word($inclusive ? 'amount_included' : 'amount_excluded')) . '</th>'
            . '<th width="30%" align="center">' . static::text($this->word('tax')) . '</th>'
            . '</tr></thead><tbody>';
        $reduced = false;
        foreach ($this->tax?->byRate() ?? [] as $rate) {
            $reduced = $reduced || $rate['reduced'];
            $html .= '<tr nobr="true">'
                . '<td width="30%" align="center">' . static::text($rate['rate'] . '%' . ($rate['reduced'] ? '※' : '')) . '</td>'
                . '<td width="40%" align="right">' . static::text(static::yen($inclusive ? $rate['total'] : $rate['subtotal'])) . '</td>'
                . '<td width="30%" align="right">' . static::text(static::yen($rate['tax'])) . '</td>'
                . '</tr>';
        }
        if ($this->tax === null || $this->tax->isEmpty()) {
            $html .= '<tr><td width="30%"></td><td width="40%"></td><td width="30%"></td></tr>';
        }
        $html .= '</tbody></table>';
        if ($reduced) {
            $html .= '<div style="font-size:8pt;">' . static::text($this->word('reduced_note')) . '</div>';
        }
        return $html;
    }

    // ---------------------------------------------------------------- the data

    /**
     * The totals of the tax, from the lines of the tax_summary block (before any block uses @tax).
     */
    protected function prepareTax(): void
    {
        $block = static::findBlock((array)($this->definition['blocks'] ?? []), 'tax_summary');
        if ($block === null) {
            return;
        }
        $child = $this->loopTable(strval($block['source'] ?? ''));
        $amount = strval($block['amount'] ?? '');
        $rate = strval($block['rate'] ?? '');
        $lines = [];
        foreach ($this->rowsOf($child, self::MAX_ROWS) as $no => $row) {
            $lines[] = [
                'amount' => $this->resolve($amount, $row, $no + 1)['raw'] ?? null,
                'rate' => $this->resolve($rate, $row, $no + 1)['raw'] ?? null,
            ];
        }
        try {
            $this->tax = TaxSummary::calculate(
                $lines,
                strval($block['rounding'] ?? TaxSummary::ROUNDING_FLOOR),
                $this->taxIncluded($block)
            );
        } catch (\InvalidArgumentException $ex) {
            throw new DocumentRenderException('tax_invalid', ['message' => $ex->getMessage()]);
        }
    }

    /**
     * The value of a reference (DocumentLayoutSchema checked its form).
     *
     * @return array{text: string, raw: mixed}|null
     */
    protected function resolve(string $reference, ?DocumentRecord $row = null, int $no = 0): ?array
    {
        if (preg_match('/^@([a-z]+)\.([A-Za-z0-9_]+)(?:\.([A-Za-z0-9_]+))?$/', $reference, $matches) !== 1) {
            return null;
        }
        $path = isset($matches[3]) ? [$matches[2], $matches[3]] : [$matches[2]];
        switch ($matches[1]) {
            case 'value':
                return $this->context->record()->field($path);
            case 'row':
                if ($path === ['no']) {
                    return ['text' => (string)$no, 'raw' => $no];
                }
                return $row?->field($path);
            case 'tax':
                $value = $this->tax?->toArray()[$path[0]] ?? null;
                return is_int($value) ? ['text' => number_format($value), 'raw' => $value] : null;
            case 'issuer':
                $issuer = $this->context->issuer(static::code($this->definition['issuer'] ?? null));
                $value = $issuer !== null && $path[0] !== 'logo' ? strval($issuer->{$path[0]} ?? '') : '';
                return ['text' => $value, 'raw' => $value];
            case 'system':
                $now = $this->context->now();
                return ['text' => $now->format($path[0] === 'datetime' ? 'Y-m-d H:i' : 'Y-m-d'), 'raw' => $now];
        }
        return null;
    }

    /**
     * The rows of a child table, read once; over the limit, nothing is made.
     *
     * @return array<int, DocumentRecord>
     */
    protected function rowsOf(string $child, int $max): array
    {
        if ($child === '') {
            return [];
        }
        $this->rows[$child] ??= $this->context->record()->children($child, self::MAX_ROWS + 1);
        $max = max(1, min(self::MAX_ROWS, $max));
        if (count($this->rows[$child]) > $max) {
            throw new DocumentRenderException('too_many_rows', ['max' => (string)$max]);
        }
        return $this->rows[$child];
    }

    /**
     * @param array<int, DocumentRecord> $rows
     * @return array<int, DocumentRecord>
     */
    protected function sorted(array $rows, string $sort): array
    {
        $keyed = [];
        foreach ($rows as $index => $row) {
            $keyed[] = [$this->resolve($sort, $row, $index + 1)['raw'] ?? null, $index, $row];
        }
        usort($keyed, function ($a, $b) {
            $compare = is_numeric($a[0]) && is_numeric($b[0])
                ? (float)$a[0] <=> (float)$b[0]
                : strcmp(static::scalar($a[0]), static::scalar($b[0]));
            return $compare !== 0 ? $compare : $a[1] <=> $b[1];
        });
        return array_column($keyed, 2);
    }

    /**
     * @param array<mixed> $block
     */
    protected function issuerOf(array $block): DocumentIssuer
    {
        $issuer = $this->context->issuer(static::code($block['issuer'] ?? $this->definition['issuer'] ?? null));
        if ($issuer === null || !static::hasIssuer($issuer)) {
            throw new DocumentRenderException('no_issuer');
        }
        return $issuer;
    }

    /**
     * Whether there is an issuer to print: a row with a name. A row whose name is empty (the page
     * of the issuer asks for the name; a row written another way may have none) is as no issuer.
     */
    public static function hasIssuer(?DocumentIssuer $issuer): bool
    {
        return $issuer !== null && trim(strval($issuer->name)) !== '';
    }

    /**
     * An image of a file of Exment, as data in the HTML (PNG or JPEG only).
     */
    protected function image(?string $uuid, int $widthMm): string
    {
        $content = $this->imageContent($uuid);
        return $content === null ? '' : '<img src="@' . base64_encode($content) . '" width="' . $widthMm . 'mm" />';
    }

    /**
     * The content of an image of a file of Exment: PNG or JPEG only, MAX_IMAGE_BYTES at most.
     */
    protected function imageContent(?string $uuid): ?string
    {
        $content = $this->context->image($uuid);
        if ($content === null || $content === '' || strlen($content) > self::MAX_IMAGE_BYTES) {
            return null;
        }
        $info = @getimagesizefromstring($content);
        if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            return null;
        }
        return $content;
    }

    protected function loopTable(string $reference): string
    {
        return preg_match('/^@loop\.([A-Za-z0-9_]+)$/', $reference, $matches) === 1 ? $matches[1] : '';
    }

    /**
     * The name of the PDF file: the file_name of the layout with its references, no character a
     * file name cannot have.
     */
    protected function fileName(): string
    {
        $template = strval($this->definition['file_name'] ?? '');
        $name = preg_replace_callback('/\{(@[^{}]*)\}/u', fn ($match) => $this->format($this->resolve($match[1]), null), $template) ?? '';
        $name = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f\x7f]+/u', '_', $name) ?? '');
        if ($name === '') {
            $name = 'document';
        }
        return mb_substr($name, 0, 150) . '.pdf';
    }

    // ---------------------------------------------------------------- the formats

    /**
     * @param array{text: string, raw: mixed}|null $value
     * @param mixed $format
     */
    protected function format(?array $value, $format): string
    {
        if ($value === null) {
            return '';
        }
        $raw = $value['raw'];
        switch ($format) {
            case 'number':
                if (is_numeric($raw)) {
                    $decimals = str_contains((string)$raw, '.') ? min(4, strlen(rtrim(substr(strrchr((string)$raw, '.') ?: '', 1), '0'))) : 0;
                    return number_format((float)$raw, $decimals);
                }
                break;
            case 'yen':
                if (is_numeric($raw)) {
                    return static::yen((int)round((float)$raw));
                }
                break;
            case 'percent':
                if (is_numeric($raw)) {
                    return rtrim(rtrim(number_format((float)$raw, 2, '.', ''), '0'), '.') . '%';
                }
                break;
            case 'tax_mark':
                if (is_numeric($raw)) {
                    $rate = (int)round((float)$raw);
                    return $rate . '%' . (in_array($rate, TaxSummary::DEFAULT_REDUCED_RATES, true) ? '※' : '');
                }
                break;
            case 'date':
            case 'date_ja':
                $date = static::date($raw);
                if ($date !== null) {
                    if ($format !== 'date_ja') {
                        return $date->format('Y/m/d');
                    }
                    // the long date of the language of the document (rendered in it: DocumentPrinter)
                    $locale = strval(app()->getLocale());
                    if (str_starts_with($locale, 'ja')) {
                        return $date->format('Y年n月j日');
                    }
                    $local = \Carbon\Carbon::instance($date);
                    $local->setLocale($locale);
                    return $local->isoFormat('LL');
                }
                break;
        }
        return $value['text'];
    }

    protected static function yen(int $yen): string
    {
        return ($yen < 0 ? '-' : '') . '¥' . number_format(abs($yen));
    }

    /**
     * @param mixed $raw
     */
    protected static function date($raw): ?\DateTimeInterface
    {
        if ($raw instanceof \DateTimeInterface) {
            return $raw;
        }
        if (!is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}/', $raw) !== 1) {
            return null;
        }
        try {
            return new \DateTimeImmutable($raw);
        } catch (\Exception $ex) {
            return null;
        }
    }

    /**
     * Escaped text; a new line becomes <br />.
     */
    protected static function text(string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return str_replace(["\r\n", "\r", "\n"], '<br />', $escaped);
    }

    /**
     * @param array<mixed> $item
     */
    protected function align(array $item, string $default): string
    {
        $align = $item['align'] ?? $default;
        return in_array($align, DocumentLayoutSchema::ALIGNS, true) ? $align : $default;
    }

    /**
     * @param array<mixed> $block
     */
    protected function size(array $block): int
    {
        return self::FONT_SIZES[$block['size'] ?? 'normal'] ?? self::FONT_SIZES['normal'];
    }

    /**
     * The widths of the columns in percent (the ones not given share what is left).
     *
     * @param array<int, mixed> $columns
     * @return array<int, float>
     */
    protected static function widths(array $columns): array
    {
        $given = [];
        foreach ($columns as $index => $column) {
            $given[$index] = is_array($column) && is_int($column['width'] ?? null) ? max(1, $column['width']) : null;
        }
        $free = count(array_filter($given, fn ($width) => $width === null));
        $used = array_sum(array_filter($given, fn ($width) => $width !== null));
        $each = $free > 0 ? max(5, (100 - $used) / $free) : 0;
        $widths = array_map(fn ($width) => (float)($width ?? $each), $given);
        $sum = array_sum($widths);
        return array_map(fn ($width) => round($width * 100 / max(1, $sum), 2), $widths);
    }

    /**
     * The codes of the issuers the blocks of the definition draw (null: the default issuer): a
     * document whose issuer is not there cannot be made (no_issuer), so a page can say so before
     * the preview is opened.
     *
     * @param array<mixed> $definition
     * @return array<int, string|null>
     */
    public static function issuerCodes(array $definition): array
    {
        $codes = [];
        $walk = function (array $blocks) use (&$walk, &$codes, $definition): void {
            foreach ($blocks as $block) {
                if (!is_array($block) || ($block['visible'] ?? true) === false) {
                    continue;
                }
                if (in_array($block['type'] ?? null, ['issuer', 'seal'], true)) {
                    $code = static::code($block['issuer'] ?? $definition['issuer'] ?? null);
                    if (!in_array($code, $codes, true)) {
                        $codes[] = $code;
                    }
                }
                foreach (['left', 'right'] as $side) {
                    $walk((array)($block[$side] ?? []));
                }
            }
        };
        $walk((array)($definition['blocks'] ?? []));
        return $codes;
    }

    /**
     * @param array<mixed> $blocks
     * @return array<mixed>|null
     */
    protected static function findBlock(array $blocks, string $type): ?array
    {
        foreach ($blocks as $block) {
            if (!is_array($block) || (($block['visible'] ?? true) === false && $type !== 'tax_summary')) {
                continue;
            }
            if (($block['type'] ?? null) === $type) {
                return $block;
            }
            foreach (['left', 'right'] as $side) {
                $found = static::findBlock((array)($block[$side] ?? []), $type);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * @param mixed $code
     */
    protected static function code($code): ?string
    {
        return is_string($code) && $code !== '' ? $code : null;
    }

    /**
     * @param mixed $value
     */
    protected static function scalar($value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('c');
        }
        return is_scalar($value) ? (string)$value : '';
    }
}
