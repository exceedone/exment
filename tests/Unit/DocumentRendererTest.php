<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\DocumentIssuer;
use Exceedone\Exment\Services\Document\DocumentContext;
use Exceedone\Exment\Services\Document\DocumentLayoutSchema;
use Exceedone\Exment\Services\Document\DocumentRecord;
use Exceedone\Exment\Services\Document\DocumentRenderer;
use Exceedone\Exment\Services\Document\DocumentRenderException;

/**
 * The renderer of the document layouts (forms without templates, phase F3): a quote of the sales
 * pack drawn from a fake record. The HTML is safe (every value escaped, no tag of the data, images
 * only as data), the lines and the tax by rate are right, a long quote goes on several pages with
 * the header of the lines on each, and the limits refuse a document rather than cut it.
 */
class DocumentRendererTest extends UnitTestBase
{
    /** a PNG of 1 × 1 pixel */
    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected const SEAL = '6f1a1c2e-0000-4000-8000-000000000001';
    protected const LOGO = '6f1a1c2e-0000-4000-8000-000000000002';

    /**
     * A row: its fields, and its child rows.
     *
     * @param array<string, mixed> $fields name => raw value (or [text, raw])
     * @param array<string, array<int, DocumentRecord>> $children
     */
    protected function record(array $fields, array $children = []): DocumentRecord
    {
        return new class ($fields, $children) implements DocumentRecord {
            /**
             * @param array<string, mixed> $fields
             * @param array<string, array<int, DocumentRecord>> $children
             */
            public function __construct(protected array $fields, protected array $children)
            {
            }

            public function field(array $path): ?array
            {
                $value = $this->fields[implode('.', $path)] ?? null;
                if ($value === null) {
                    return null;
                }
                return is_array($value) ? ['text' => strval($value[0]), 'raw' => $value[1]] : ['text' => strval($value), 'raw' => $value];
            }

            public function children(string $childTable, int $limit): array
            {
                return array_slice($this->children[$childTable] ?? [], 0, $limit);
            }
        };
    }

    /**
     * @param array<string, string> $images uuid => content
     */
    protected function context(DocumentRecord $record, bool $maySeal = true, array $images = [], bool $issuer = true): DocumentContext
    {
        // not saved: forceFill (fill would ask the database for the columns)
        $issuerModel = $issuer ? (new DocumentIssuer())->forceFill([
            'code' => 'default',
            'name' => '株式会社サンプル<テスト>',
            'postal_code' => '100-0001',
            'address' => "東京都千代田区千代田1-1\nテストビル 3F",
            'tel' => '03-0000-0000',
            'registration_number' => 'T1234567890123',
            'bank_account' => 'テスト銀行 本店 普通 1234567',
            'logo_file_uuid' => self::LOGO,
            'seal_file_uuid' => self::SEAL,
        ]) : null;
        $images += [self::SEAL => (string)base64_decode(self::PNG), self::LOGO => (string)base64_decode(self::PNG)];

        return new class ($record, $issuerModel, $maySeal, $images) implements DocumentContext {
            /**
             * @param array<string, string> $images
             */
            public function __construct(protected DocumentRecord $record, protected ?DocumentIssuer $issuer, protected bool $maySeal, protected array $images)
            {
            }

            public function record(): DocumentRecord
            {
                return $this->record;
            }

            public function issuer(?string $code): ?DocumentIssuer
            {
                return $code === null || $code === 'default' ? $this->issuer : null;
            }

            public function image(?string $uuid): ?string
            {
                return $this->images[$uuid ?? ''] ?? null;
            }

            public function maySeal(DocumentIssuer $issuer): bool
            {
                return $this->maySeal;
            }

            public function now(): \DateTimeInterface
            {
                return new \DateTimeImmutable('2026-11-29 10:00:00');
            }
        };
    }

    /**
     * The lines of the quote: 2 at 10%, 1 at 8% (reduced), 1 at 0%.
     *
     * @return array<int, DocumentRecord>
     */
    protected function lines(): array
    {
        return [
            $this->record(['order' => 3, 'item_name' => 'サポート費用 & 保守', 'quantity' => 1, 'unit_price' => 4000, 'amount' => 4000, 'tax_rate' => 10]),
            $this->record(['order' => 1, 'item_name' => '<script>alert(1)</script>', 'quantity' => 2, 'unit_price' => 3000, 'amount' => 6000, 'tax_rate' => 10]),
            $this->record(['order' => 2, 'item_name' => 'お弁当', 'quantity' => 10, 'unit_price' => 300, 'amount' => 3000, 'tax_rate' => 8]),
            $this->record(['order' => 4, 'item_name' => '印紙代', 'quantity' => 1, 'unit_price' => 500, 'amount' => 500, 'tax_rate' => 0]),
        ];
    }

    /**
     * @param array<int, DocumentRecord>|null $lines
     * @param array<string, mixed> $fields
     */
    protected function quoteRecord(?array $lines = null, array $fields = []): DocumentRecord
    {
        return $this->record($fields + [
            'quote_title' => 'ご提案 <tcpdf method="AddPage" />',
            'quote_date' => '2026-11-29',
            'valid_until' => ['2026-12-31', '2026-12-31 00:00:00'],
            'note' => "お支払いは月末締め\n翌月末払い <img src=\"http://evil.invalid/x.png\">",
            'customer.customer_name' => '株式会社 "見本" & Co.',
            'customer.address' => '大阪府大阪市北区1-1',
        ], ['sales_quote_detail' => $lines ?? $this->lines()]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function quote(): array
    {
        return [
            'schema' => 1,
            'table' => 'sales_quote',
            'font' => 'cid0jp',
            'file_name' => '見積書_{@value.quote_title}_{@system.date}',
            'blocks' => [
                ['type' => 'title', 'text' => '御見積書'],
                ['type' => 'two_columns',
                    'left' => [
                        ['type' => 'addressee', 'name' => '@value.customer.customer_name', 'suffix' => '御中', 'lines' => ['@value.customer.address']],
                        ['type' => 'text', 'text' => '下記のとおりお見積り申し上げます。<b>'],
                    ],
                    'right' => [
                        ['type' => 'issuer', 'show' => ['logo', 'name', 'postal_code', 'address', 'tel', 'registration_number']],
                        ['type' => 'fields', 'items' => [
                            ['label' => '見積日', 'value' => '@value.quote_date', 'format' => 'date_ja'],
                            ['label' => '有効期限', 'value' => '@value.valid_until', 'format' => 'date'],
                            ['label' => '件名', 'value' => '@value.quote_title'],
                        ]],
                        ['type' => 'seal', 'width_mm' => 18],
                    ],
                ],
                ['type' => 'total', 'label' => '御見積金額（税込）', 'value' => '@tax.total_with_tax'],
                ['type' => 'items', 'source' => '@loop.sales_quote_detail', 'sort' => '@row.order', 'columns' => [
                    ['label' => 'No.', 'value' => '@row.no', 'align' => 'right', 'width' => 6],
                    ['label' => '品名', 'value' => '@row.item_name', 'width' => 40],
                    ['label' => '数量', 'value' => '@row.quantity', 'format' => 'number', 'align' => 'right'],
                    ['label' => '単価', 'value' => '@row.unit_price', 'format' => 'yen', 'align' => 'right'],
                    ['label' => '金額', 'value' => '@row.amount', 'format' => 'yen', 'align' => 'right'],
                    ['label' => '税率', 'value' => '@row.tax_rate', 'format' => 'tax_mark', 'align' => 'center'],
                ]],
                ['type' => 'tax_summary', 'source' => '@loop.sales_quote_detail', 'amount' => '@row.amount', 'rate' => '@row.tax_rate'],
                ['type' => 'note', 'label' => '備考', 'value' => '@value.note'],
                ['type' => 'text', 'text' => 'この行は出ない', 'visible' => false],
                ['type' => 'fields', 'items' => [['label' => '振込先', 'value' => '@issuer.bank_account']]],
            ],
        ];
    }

    public function testTheQuoteIsAValidLayout(): void
    {
        $this->assertSame([], DocumentLayoutSchema::validate($this->quote())->messages());
    }

    public function testEveryValueIsEscaped(): void
    {
        $html = DocumentRenderer::html($this->quote(), $this->context($this->quoteRecord()));

        // no tag of the data or of the layout
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<tcpdf', $html);
        $this->assertStringNotContainsString('申し上げます。<b>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('ご提案 &lt;tcpdf method=&quot;AddPage&quot; /&gt;', $html);
        $this->assertStringContainsString('株式会社 &quot;見本&quot; &amp; Co. 御中', $html);
        $this->assertStringContainsString('株式会社サンプル&lt;テスト&gt;', $html);
        $this->assertStringContainsString('お見積り申し上げます。&lt;b&gt;', $html);
        // a new line of a value is a <br />, the rest of it stays text
        $this->assertStringContainsString('お支払いは月末締め<br />翌月末払い &lt;img src=&quot;http://evil.invalid/x.png&quot;&gt;', $html);

        // the only images: the logo and the seal, as data
        preg_match_all('/<img\b[^>]*>/', $html, $images);
        $this->assertCount(2, $images[0]);
        foreach ($images[0] as $image) {
            $this->assertMatchesRegularExpression('/^<img src="@[A-Za-z0-9+\/=]+" width="\d+mm" \/>$/', $image);
        }
        $this->assertDoesNotMatchRegularExpression('/src="(?!@)/', $html);

        // a hidden block is not drawn
        $this->assertStringNotContainsString('この行は出ない', $html);
    }

    public function testTheLinesAndTheirFormats(): void
    {
        $html = DocumentRenderer::html($this->quote(), $this->context($this->quoteRecord()));

        // the header of the lines is a <thead> (TCPDF repeats it on each page), a line is not cut (nobr)
        $this->assertSame(1, substr_count($html, '<thead><tr style="background-color:#eeeeee;font-weight:bold;"><th width="6%"'));
        $this->assertSame(1, preg_match('/<th width="6%".*?<\/tbody>/s', $html, $found));
        $table = $found[0] ?? '';
        $this->assertSame(4, substr_count($table, '<tr nobr="true">'));

        // sorted by @row.order, numbered after the sort
        $rows = [];
        preg_match_all('/<tr nobr="true">(.*?)<\/tr>/s', $table, $matches);
        foreach ($matches[1] as $row) {
            preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row, $cells);
            $rows[] = $cells[1];
        }
        $this->assertSame([
            ['1', '&lt;script&gt;alert(1)&lt;/script&gt;', '2', '¥3,000', '¥6,000', '10%'],
            ['2', 'お弁当', '10', '¥300', '¥3,000', '8%※'],
            ['3', 'サポート費用 &amp; 保守', '1', '¥4,000', '¥4,000', '10%'],
            ['4', '印紙代', '1', '¥500', '¥500', '0%'],
        ], $rows);

        // the fields
        $this->assertStringContainsString('2026年11月29日', $html);
        $this->assertStringContainsString('2026/12/31', $html);
    }

    /**
     * The fixed words (the table of the tax, its note) are in the language of the document, never
     * in the one of who makes it (ISS02999): the layout's "locale", or the language of the site.
     */
    public function testTheFixedWordsAreInTheLanguageOfTheDocument(): void
    {
        $locale = app()->getLocale();
        $site = config('exment.locale');
        $word = fn (string $key, string $lang) => strval(trans('exment::exment.document_layout.pdf.' . $key, [], $lang));
        try {
            config(['exment.locale' => 'ja']);
            foreach (['en', 'ja', 'vi'] as $maker) {
                app()->setLocale($maker);
                // no language in the layout: the one of the site, whoever makes it
                $html = DocumentRenderer::html($this->quote(), $this->context($this->quoteRecord()));
                $this->assertStringContainsString($word('rate', 'ja'), $html, $maker);
                $this->assertStringContainsString($word('reduced_note', 'ja'), $html, $maker);
                $this->assertStringNotContainsString($word('rate', 'en'), $html, $maker);
                // the language of the layout
                $html = DocumentRenderer::html(['locale' => 'en'] + $this->quote(), $this->context($this->quoteRecord()));
                $this->assertStringContainsString($word('rate', 'en'), $html, $maker);
                $this->assertStringContainsString($word('reduced_note', 'en'), $html, $maker);
                $html = DocumentRenderer::html(['locale' => 'vi'] + $this->quote(), $this->context($this->quoteRecord()));
                $this->assertStringContainsString($word('tax', 'vi'), $html, $maker);
            }
        } finally {
            app()->setLocale($locale);
            config(['exment.locale' => $site]);
        }
        $this->assertSame([], DocumentLayoutSchema::validate(['locale' => 'vi'] + $this->quote())->messages());
        $this->assertNotSame([], DocumentLayoutSchema::validate(['locale' => 'xx'] + $this->quote())->messages());
    }

    public function testTheTaxByRate(): void
    {
        $html = DocumentRenderer::html($this->quote(), $this->context($this->quoteRecord()));

        // 10%: 10,000 → 1,000; 8% (reduced): 3,000 → 240; 0%: 500 → 0. Total 14,740
        $this->assertStringContainsString('<td width="30%" align="center">10%</td><td width="40%" align="right">¥10,000</td><td width="30%" align="right">¥1,000</td>', $html);
        $this->assertStringContainsString('<td width="30%" align="center">8%※</td><td width="40%" align="right">¥3,000</td><td width="30%" align="right">¥240</td>', $html);
        $this->assertStringContainsString('<td width="30%" align="center">0%</td><td width="40%" align="right">¥500</td><td width="30%" align="right">¥0</td>', $html);
        $this->assertStringContainsString(exmtrans('document_layout.pdf.reduced_note'), $html);
        $this->assertStringContainsString('font-size:14pt;font-weight:bold;">¥14,740</td>', $html);

        // the tax is rounded once per rate: 3 lines of 105 at 8% → 25 (not 8 × 3 = 24)
        $definition = $this->quote();
        $lines = array_fill(0, 3, $this->record(['amount' => 105, 'tax_rate' => 8, 'order' => 1, 'item_name' => 'x', 'quantity' => 1, 'unit_price' => 105]));
        $html = DocumentRenderer::html($definition, $this->context($this->quoteRecord($lines)));
        $this->assertStringContainsString('<td width="30%" align="center">8%※</td><td width="40%" align="right">¥315</td><td width="30%" align="right">¥25</td>', $html);
        $this->assertStringContainsString('>¥340</td>', $html);

        // tax included
        $definition['blocks'][4]['price_mode'] = 'inclusive';
        $lines = [$this->record(['amount' => 1100, 'tax_rate' => 10, 'order' => 1, 'item_name' => 'x', 'quantity' => 1, 'unit_price' => 1100])];
        $html = DocumentRenderer::html($definition, $this->context($this->quoteRecord($lines)));
        $this->assertStringContainsString(exmtrans('document_layout.pdf.amount_included'), $html);
        $this->assertStringContainsString('<td width="30%" align="center">10%</td><td width="40%" align="right">¥1,100</td><td width="30%" align="right">¥100</td>', $html);
        $this->assertStringContainsString('>¥1,100</td>', $html);

        // the layout does not say it: as the record (price_mode, by which its totals are saved); the word of the layout first
        foreach ([
            [[], 'inclusive', 'amount_included', '¥100', '¥1,100'],
            [[], 'exclusive', 'amount_excluded', '¥110', '¥1,210'],
            [[], '', 'amount_excluded', '¥110', '¥1,210'],
            [['price_mode' => 'exclusive'], 'inclusive', 'amount_excluded', '¥110', '¥1,210'],
            [['price_mode' => 'inclusive'], 'exclusive', 'amount_included', '¥100', '¥1,100'],
        ] as [$layout, $record, $word, $tax, $total]) {
            $definition = $this->quote();
            $definition['blocks'][4] = $layout + $definition['blocks'][4];
            $html = DocumentRenderer::html($definition, $this->context($this->quoteRecord($lines, ['price_mode' => $record])));
            $this->assertStringContainsString(exmtrans('document_layout.pdf.' . $word), $html);
            $this->assertStringContainsString('<td width="30%" align="center">10%</td><td width="40%" align="right">¥1,100</td><td width="30%" align="right">' . $tax . '</td>', $html);
            $this->assertStringContainsString('font-size:14pt;font-weight:bold;">' . $total . '</td>', $html);
        }

        // a line the tax cannot read
        $lines = [$this->record(['amount' => '12.5', 'tax_rate' => 10, 'order' => 1, 'item_name' => 'x', 'quantity' => 1, 'unit_price' => 1])];
        $this->assertRenderRefused('tax_invalid', $this->quote(), $this->context($this->quoteRecord($lines)));
    }

    public function testTheLimitsRefuseRatherThanCut(): void
    {
        $definition = $this->quote();
        $definition['blocks'][3]['max_rows'] = 3;
        $this->assertRenderRefused('too_many_rows', $definition, $this->context($this->quoteRecord()));

        $many = array_fill(0, DocumentRenderer::DEFAULT_MAX_ROWS + 1, $this->record(['amount' => 1, 'tax_rate' => 10, 'order' => 1, 'item_name' => 'x', 'quantity' => 1, 'unit_price' => 1]));
        $this->assertRenderRefused('too_many_rows', $this->quote(), $this->context($this->quoteRecord($many)));
    }

    public function testTheSealAndTheIssuer(): void
    {
        // the seal only for the people who may use it
        $this->assertRenderRefused('seal_denied', $this->quote(), $this->context($this->quoteRecord(), false));

        // without the seal block, the others may make it
        $definition = $this->quote();
        array_pop($definition['blocks'][1]['right']);
        $html = DocumentRenderer::html($definition, $this->context($this->quoteRecord(), false));
        $this->assertSame(1, substr_count($html, '<img '));

        // a file that is not a PNG or a JPEG is not drawn
        $html = DocumentRenderer::html($this->quote(), $this->context($this->quoteRecord(), true, [self::SEAL => '<svg onload="alert(1)"></svg>']));
        $this->assertSame(1, substr_count($html, '<img '));
        $this->assertStringNotContainsString('svg', $html);

        // the issuer: the registration number with its label
        $html = DocumentRenderer::html($this->quote(), $this->context($this->quoteRecord()));
        $this->assertStringContainsString(exmtrans('document_layout.pdf.registration_number') . ': T1234567890123', $html);
        $this->assertStringContainsString('〒100-0001', $html);
        $this->assertStringContainsString('テスト銀行 本店 普通 1234567', $html);

        // no issuer
        $this->assertRenderRefused('no_issuer', $this->quote(), $this->context($this->quoteRecord(), true, [], false));
    }

    /**
     * The issuer in the right column is on the right unless its layout says otherwise (a layout made
     * by the presets before, without "align", too); elsewhere on the left as before.
     */
    public function testTheIssuerInTheRightColumnIsOnTheRight(): void
    {
        $name = '<div style="font-size:12pt;font-weight:bold;">株式会社サンプル&lt;テスト&gt;</div>';
        $definition = $this->quote();
        // without the logo, so that the name comes first in the block
        $definition['blocks'][1]['right'][0]['show'] = ['name', 'address'];
        $html = DocumentRenderer::html($definition, $this->context($this->quoteRecord()));
        $this->assertStringContainsString('<div style="text-align:right;font-size:9pt;">' . $name, $html);

        $definition['blocks'][1]['right'][0]['align'] = 'left';
        $html = DocumentRenderer::html($definition, $this->context($this->quoteRecord()));
        $this->assertStringContainsString('<div style="text-align:left;font-size:9pt;">' . $name, $html);

        // the full width and the left column: on the left
        foreach ([[2, null], [1, 'left']] as [$index, $side]) {
            $definition = $this->quote();
            $block = ['type' => 'issuer', 'show' => ['name']];
            unset($definition['blocks'][1]['right'][0]);
            if ($side === null) {
                array_splice($definition['blocks'], $index, 0, [$block]);
            } else {
                $definition['blocks'][1][$side][] = $block;
            }
            $html = DocumentRenderer::html($definition, $this->context($this->quoteRecord()));
            $this->assertStringContainsString('<div style="text-align:left;font-size:9pt;">' . $name, $html, $side ?? 'full');
        }
    }

    /**
     * The issuers a layout draws (what the data page checks before it offers the preview).
     */
    public function testTheIssuerCodesOfALayout(): void
    {
        $this->assertSame([null], DocumentRenderer::issuerCodes($this->quote()));
        $definition = $this->quote();
        $definition['issuer'] = 'main';
        $definition['blocks'][1]['right'][2]['issuer'] = 'other';
        $definition['blocks'][] = ['type' => 'issuer', 'issuer' => 'hidden', 'visible' => false];
        $this->assertSame(['main', 'other'], DocumentRenderer::issuerCodes($definition));
        // no issuer and no seal: none (a reference "@issuer.x" is empty without one, not refused)
        $this->assertSame([], DocumentRenderer::issuerCodes(['blocks' => [['type' => 'title', 'text' => 'x'], ['type' => 'fields', 'items' => [['label' => 'a', 'value' => '@issuer.name']]]]]));
    }

    public function testThePdf(): void
    {
        $pdf = DocumentRenderer::pdf($this->quote(), $this->context($this->quoteRecord()));
        $this->assertStringStartsWith('%PDF-', $pdf->content);
        $this->assertGreaterThan(1000, $pdf->size());
        $this->assertSame(1, $pdf->pages);
        $this->assertSame(64, strlen($pdf->sha256()));
        $this->assertSame(DocumentRenderer::CID_FONT, $pdf->font);
        $this->assertFalse($pdf->fontFallback);
        // the file name: its references, no character a file name cannot have
        $this->assertSame('見積書_ご提案 _tcpdf method=_AddPage_ __2026-11-29.pdf', $pdf->fileName);
    }

    public function testTheSealOverTheNameOfTheIssuer(): void
    {
        $name = mb_convert_encoding('株式会社サンプル<テスト>', 'UTF-16BE', 'UTF-8');
        $plain = DocumentRenderer::pdf($this->quote(), $this->context($this->quoteRecord()), ['compress' => false]);

        $definition = $this->quote();
        $definition['blocks'][1]['right'][2] += ['overlap' => true, 'offset_x_mm' => 3, 'offset_y_mm' => 2, 'opacity' => 70];
        $pdf = DocumentRenderer::pdf($definition, $this->context($this->quoteRecord()), ['compress' => false]);

        // the name is still text in the PDF, on the one page, and the seal drawn once, after it
        $this->assertSame(1, $pdf->pages);
        $this->assertSame(substr_count($plain->content, $name), substr_count($pdf->content, $name));
        $this->assertGreaterThan(0, substr_count($pdf->content, $name));
        // the images: the logo (in the HTML) and the seal (drawn over); the seal the last one, after the text
        $this->assertSame(2, preg_match_all('#/I\d+ Do#', $pdf->content, $images, PREG_OFFSET_CAPTURE));
        $this->assertGreaterThan(strrpos($pdf->content, $name), $images[0][1][1]);
        // a little transparent: the graphic state of the opacity
        $this->assertMatchesRegularExpression('#/ca 0\.70*[^0-9]#', $pdf->content);
        $this->assertDoesNotMatchRegularExpression('#/ca 0\.70*[^0-9]#', $plain->content);

        // in the HTML (the preview), the seal is in its place
        $this->assertSame(2, substr_count(DocumentRenderer::html($definition, $this->context($this->quoteRecord())), '<img '));
        // the people who may not use the seal: refused, as without overlap
        $this->assertRenderRefused('seal_denied', $definition, $this->context($this->quoteRecord(), false));
    }

    public function testTheFieldsWithLines(): void
    {
        $definition = ['schema' => 1, 'table' => 'sales_quote', 'blocks' => [['type' => 'fields', 'items' => [['label' => '件名<b>', 'value' => '@value.quote_title']]]]];
        $plain = DocumentRenderer::html($definition, $this->context($this->quoteRecord()));
        $this->assertStringContainsString('<table cellpadding="2">', $plain);
        $definition['blocks'][0]['border'] = true;
        $html = DocumentRenderer::html($definition, $this->context($this->quoteRecord()));
        $this->assertStringContainsString('<table border="0.5" cellpadding="3">', $html);
        $this->assertStringContainsString('align="right"', $html);
        $this->assertStringContainsString('件名&lt;b&gt;', $html);
    }

    public function testANoteOfAnEmptyValueIsNotDrawn(): void
    {
        $definition = ['schema' => 1, 'table' => 'sales_quote', 'blocks' => [['type' => 'note', 'label' => 'NOTE-LABEL', 'value' => '@value.no_such_field']]];
        $this->assertStringNotContainsString('NOTE-LABEL', DocumentRenderer::html($definition, $this->context($this->quoteRecord())));
        // a text of its own: drawn with its label
        $definition['blocks'][0] = ['type' => 'note', 'label' => 'NOTE-LABEL', 'text' => '以上'];
        $html = DocumentRenderer::html($definition, $this->context($this->quoteRecord()));
        $this->assertStringContainsString('NOTE-LABEL', $html);
        $this->assertStringContainsString('以上', $html);
    }

    public function testALongQuoteRepeatsTheHeaderOfTheLines(): void
    {
        $definition = $this->quote();
        $definition['blocks'][3]['columns'][1]['label'] = 'QZQZ';
        $lines = [];
        for ($i = 1; $i <= 120; $i++) {
            $lines[] = $this->record(['order' => $i, 'item_name' => "line {$i}", 'quantity' => 1, 'unit_price' => 100, 'amount' => 100, 'tax_rate' => 10]);
        }
        $pdf = DocumentRenderer::pdf($definition, $this->context($this->quoteRecord($lines)), ['compress' => false]);
        $this->assertGreaterThanOrEqual(3, $pdf->pages);
        // the label of the header, written once on each page
        $label = mb_convert_encoding('QZQZ', 'UTF-16BE', 'UTF-8');
        $this->assertSame($pdf->pages, substr_count($pdf->content, $label));
    }

    public function testAFontOfEachLanguage(): void
    {
        $before = config('exment.document_layout');
        try {
            config(['exment.document_layout.font_file' => '/fonts/all.ttf', 'exment.document_layout.font_files' => ['vi' => '/fonts/vi.ttf', 'zh' => '/fonts/zh.ttf', 'en' => '']]);
            $this->assertSame('/fonts/vi.ttf', \Exceedone\Exment\Services\Document\DocumentPrinter::fontFile('vi'));
            // the language without its region
            $this->assertSame('/fonts/zh.ttf', \Exceedone\Exment\Services\Document\DocumentPrinter::fontFile('zh_CN'));
            // none of its own (or empty): the font of all
            $this->assertSame('/fonts/all.ttf', \Exceedone\Exment\Services\Document\DocumentPrinter::fontFile('en'));
            $this->assertSame('/fonts/all.ttf', \Exceedone\Exment\Services\Document\DocumentPrinter::fontFile('ja'));
            config(['exment.document_layout.font_file' => null, 'exment.document_layout.font_files' => []]);
            $this->assertNull(\Exceedone\Exment\Services\Document\DocumentPrinter::fontFile('ja'));
        } finally {
            config(['exment.document_layout' => $before]);
        }
    }

    public function testTheLanguageOfTheDocumentNotOfTheViewer(): void
    {
        $before = [config('exment.locale'), app()->getLocale()];
        try {
            config(['exment.locale' => 'ja']);
            // a Vietnamese user previews a Japanese document: the language of the site
            app()->setLocale('vi');
            $this->assertSame('ja', \Exceedone\Exment\Services\Document\DocumentPrinter::documentLocale([]));
            // a layout with its own language
            $this->assertSame('vi', \Exceedone\Exment\Services\Document\DocumentPrinter::documentLocale(['locale' => 'vi']));
            $this->assertSame('ja', \Exceedone\Exment\Services\Document\DocumentPrinter::documentLocale(['locale' => '']));
            // a value the site does not know: the site's language (never an error)
            $this->assertSame('ja', \Exceedone\Exment\Services\Document\DocumentPrinter::documentLocale(['locale' => 'xx_<script>']));
        } finally {
            config(['exment.locale' => $before[0]]);
            app()->setLocale($before[1]);
        }
    }

    public function testTheDatesAndThePostalMarkOfTheLanguage(): void
    {
        $before = app()->getLocale();
        try {
            app()->setLocale('vi');
            $html = DocumentRenderer::html($this->quote(), $this->context($this->quoteRecord()));
            // no Japanese date nor postal mark in a Vietnamese document
            $this->assertStringNotContainsString('年', $html);
            $this->assertStringNotContainsString('〒', $html);
            app()->setLocale('ja');
            $html = DocumentRenderer::html($this->quote(), $this->context($this->quoteRecord()));
            $this->assertMatchesRegularExpression('/\d{4}年\d{1,2}月\d{1,2}日/u', $html);
            $this->assertStringContainsString('〒', $html);
        } finally {
            app()->setLocale($before);
        }
    }

    public function testTwoFontsOfTheSameFileNameAreTwoFonts(): void
    {
        $base = sys_get_temp_dir() . '/exment_document_fonts_same_' . getmypid();
        $dir = $base . '/made';
        @mkdir($base . '/a', 0755, true);
        @mkdir($base . '/b', 0755, true);
        $source = dirname(__DIR__, 2) . '/public/font/MS_Gothic.ttf';
        copy($source, $base . '/a/font.ttf');
        copy($source, $base . '/b/font.ttf');
        try {
            $fonts = [];
            foreach (['a', 'b'] as $folder) {
                $pdf = DocumentRenderer::pdf(['font' => 'embedded'] + $this->quote(), $this->context($this->quoteRecord()), [
                    'font_file' => $base . '/' . $folder . '/font.ttf',
                    'font_dir' => $dir,
                ]);
                $this->assertFalse($pdf->fontFallback);
                $fonts[] = $pdf->font;
            }
            // one font for each file, not the first one twice
            $this->assertNotSame($fonts[0], $fonts[1]);
        } finally {
            foreach (array_merge(glob($dir . '/*') ?: [], glob($base . '/*/*') ?: []) as $file) {
                @unlink($file);
            }
            foreach ([$dir, $base . '/a', $base . '/b', $base] as $folder) {
                @rmdir($folder);
            }
        }
    }

    public function testTheLettersAFontHasNotAreLogged(): void
    {
        // a Japanese font and a Vietnamese text: the accented letters are not in it
        $dir = sys_get_temp_dir() . '/exment_document_fonts_letters_' . getmypid() . '/';
        @mkdir($dir, 0755, true);
        try {
            $name = \TCPDF_FONTS::addTTFfont(dirname(__DIR__, 2) . '/public/font/MS_Gothic.ttf', 'TrueTypeUnicode', '', 32, $dir);
            $this->assertIsString($name);
            $log = \Illuminate\Support\Facades\Log::spy();
            $missing = DocumentRenderer::warnMissingLetters('<p>Thuế suất 税率 10%</p>', $dir . $name . '.php', 'quote.pdf');
            $this->assertContains('ế', $missing);
            $this->assertContains('ấ', $missing);
            $this->assertNotContains('税', $missing);
            $this->assertNotContains('T', $missing);
            $log->shouldHaveReceived('warning')->once();
            // all there: nothing logged
            $this->assertSame([], DocumentRenderer::warnMissingLetters('<p>税率 10%</p>', $dir . $name . '.php'));
        } finally {
            foreach (glob($dir . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function testTheEmbeddedFont(): void
    {
        // no font file: the CID font, and it is said
        $pdf = DocumentRenderer::pdf(['font' => 'embedded'] + $this->quote(), $this->context($this->quoteRecord()), ['font_file' => '/no/such/font.ttf', 'font_dir' => sys_get_temp_dir()]);
        $this->assertSame(DocumentRenderer::CID_FONT, $pdf->font);
        $this->assertTrue($pdf->fontFallback);
        $this->assertStringNotContainsString('/FontFile2', $pdf->content);

        // a TrueType font file: embedded, only the letters used (the font of the QR stickers
        // stands in for the OFL font of a site)
        $dir = sys_get_temp_dir() . '/exment_document_fonts_' . getmypid();
        try {
            $pdf = DocumentRenderer::pdf(['font' => 'embedded'] + $this->quote(), $this->context($this->quoteRecord()), [
                'font_file' => dirname(__DIR__, 2) . '/public/font/MS_Gothic.ttf',
                'font_dir' => $dir,
            ]);
            $this->assertNotSame(DocumentRenderer::CID_FONT, $pdf->font);
            $this->assertFalse($pdf->fontFallback);
            $this->assertStringContainsString('/FontFile2', $pdf->content);
            // a subset: much smaller than the font file
            $this->assertLessThan(filesize(dirname(__DIR__, 2) . '/public/font/MS_Gothic.ttf') / 4, $pdf->size());
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /**
     * @param array<mixed> $definition
     */
    protected function assertRenderRefused(string $reason, array $definition, DocumentContext $context): void
    {
        try {
            DocumentRenderer::html($definition, $context);
            $this->fail("not refused: {$reason}");
        } catch (DocumentRenderException $ex) {
            $this->assertSame($reason, $ex->reason());
        }
    }
}
