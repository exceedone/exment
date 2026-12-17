<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentLayoutException;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Document\DocumentLayoutSchema;
use Exceedone\Exment\Services\Document\DocumentPresets;
use Exceedone\Exment\Services\Document\DocumentPrinter;
use Exceedone\Exment\Services\Document\ExmentLayoutColumns;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * The layouts Exment has for each kind of document (forms without templates, phase F4): each one
 * passes the check of the schema on the tables of the site and makes a PDF; what the issuer shows
 * follows the kind; a map names columns only. The database is rolled back.
 */
class DocumentPresetsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var mixed the features of the site before the test */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['exment.features_locked' => '']);
        $this->features = System::features();
        $this->turnOn();
    }

    protected function tearDown(): void
    {
        System::features($this->features);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function turnOn(bool $on = true): void
    {
        Features::save([DocumentLayouts::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
    }

    /**
     * The test tables as a quote: parent_table and its lines child_table.
     *
     * @return array<string, mixed>
     */
    protected function map(): array
    {
        return [
            'number' => 'integer',
            'date' => 'date',
            'due_date' => 'date',
            'valid_until' => 'date',
            'delivery_date' => 'date',
            'subject' => 'text',
            'customer' => 'text',
            'customer_lines' => ['text'],
            'note' => 'text',
            'receipt_for' => 'text',
            'lines' => TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE,
            'line_name' => 'text',
            'line_quantity' => 'integer',
            'line_amount' => 'integer',
            'line_rate' => 'decimal',
        ];
    }

    protected function record(): CustomValue
    {
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)?->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $parent);
        $parent->setValue(['text' => 'お客様', 'integer' => 12, 'date' => '2026-12-01']);
        $parent->save();
        foreach ([[1000, 10], [3000, 8]] as [$amount, $rate]) {
            $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE)?->getValueModel();
            $this->assertInstanceOf(CustomValue::class, $child);
            $child->parent_id = $parent->id;
            $child->parent_type = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
            $child->setValue(['text' => '品目', 'integer' => $amount, 'decimal' => $rate]);
            $child->save();
        }
        return $parent;
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<int, string>
     */
    protected function issuerFields(array $definition): array
    {
        $fields = [];
        $walk = function (array $blocks) use (&$walk, &$fields): void {
            foreach ($blocks as $block) {
                if (($block['type'] ?? null) === 'issuer') {
                    $fields = array_merge($fields, $block['show'] ?? []);
                }
                if (($block['type'] ?? null) === 'two_columns') {
                    $walk($block['left']);
                    $walk($block['right']);
                }
            }
        };
        $walk($definition['blocks']);
        return $fields;
    }

    public function testEachKindIsARightLayoutAndMakesAPdf(): void
    {
        DocumentLayouts::saveIssuer(['name' => '株式会社サンプル', 'address' => '東京都', 'registration_number' => 'T1234567890123', 'bank_account' => 'テスト銀行']);
        $record = $this->record();
        foreach (DocumentPresets::KINDS as $kind) {
            $definition = DocumentPresets::definition($kind, TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, $this->map(), ['font' => 'cid0jp']);
            $result = DocumentLayoutSchema::validate($definition, new ExmentLayoutColumns());
            $this->assertTrue($result->ok(), $kind . ': ' . implode(' / ', $result->messages()));

            $layout = DocumentPresets::createDraft($kind, TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, $this->map(), null, ['font' => 'cid0jp']);
            $this->assertSame(DocumentLayout::STATUS_DRAFT, $layout->status);
            $this->assertSame(exmtrans("document_layout.presets.titles.{$kind}"), $layout->name);
            $layout = DocumentLayouts::activate($layout, \Exment::user());

            $html = DocumentPrinter::html($layout, $record);
            $this->assertStringContainsString(exmtrans("document_layout.presets.titles.{$kind}"), $html, $kind);
            $this->assertStringContainsString('株式会社サンプル', $html, $kind);
            $pdf = DocumentPrinter::pdf($layout, $record);
            $this->assertStringStartsWith('%PDF-', $pdf->content, $kind);
            $this->assertSame(exmtrans("document_layout.presets.titles.{$kind}") . '_12.pdf', $pdf->fileName, $kind);
        }
    }

    public function testTheLinesTheTotalsAndTheSeal(): void
    {
        $table = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
        $map = $this->map() + ['line_unit' => 'text', 'line_unit_price' => 'integer'];
        $invoice = DocumentPresets::definition('invoice', $table, $map);
        $json = strval(json_encode($invoice, JSON_UNESCAPED_UNICODE));
        // the lines: No, item, quantity, unit, unit price, amount, tax
        $items = array_values(array_filter($invoice['blocks'], fn ($block) => $block['type'] === 'items'))[0];
        $this->assertSame(['@row.no', '@row.text', '@row.integer', '@row.text', '@row.integer', '@row.integer', '@row.decimal'], array_column($items['columns'], 'value'));
        // the subtotal, the tax and the total under the lines, then the tax of each rate
        $this->assertStringContainsString('"value":"@tax.subtotal"', $json);
        $this->assertStringContainsString('"value":"@tax.tax"', $json);
        $types = array_column($invoice['blocks'], 'type');
        $this->assertSame(['two_columns', 'tax_summary'], array_slice($types, array_search('items', $types, true) + 1, 2));
        // the seal over the name on an invoice and a receipt; beside it on a quote
        $this->assertStringContainsString('"overlap":true', $json);
        $this->assertStringContainsString('"overlap":true', strval(json_encode(DocumentPresets::definition('receipt', $table, $map))));
        $this->assertStringNotContainsString('"overlap"', strval(json_encode(DocumentPresets::definition('quote', $table, $map))));
        $this->assertStringNotContainsString('"overlap"', strval(json_encode(DocumentPresets::definition('invoice', $table, $map, ['seal_over_name' => false]))));
        // the note at the bottom
        $this->assertSame('note', end($types));
    }

    public function testTheIssuerShowsWhatTheKindNeeds(): void
    {
        $table = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
        $invoice = $this->issuerFields(DocumentPresets::definition('invoice', $table, $this->map()));
        $this->assertContains('registration_number', $invoice);
        $this->assertContains('bank_account', $invoice);
        // the registration number on every kind (a quote and an order: printed when the issuer has one)
        foreach (['quote', 'order', 'delivery', 'receipt'] as $kind) {
            $fields = $this->issuerFields(DocumentPresets::definition($kind, $table, $this->map()));
            $this->assertContains('registration_number', $fields, $kind);
            $this->assertNotContains('bank_account', $fields, $kind);
        }
        // without the seal
        $json = strval(json_encode(DocumentPresets::definition('quote', $table, $this->map(), ['seal' => false])));
        $this->assertStringNotContainsString('"seal"', $json);
    }

    /**
     * The issuer beside the addressee is on the right on all the kinds (the quote, the order and
     * the delivery note had it on the left, the invoice and the receipt on the right), in the
     * HTML the PDF is made of.
     */
    public function testTheIssuerIsOnTheRightOnEveryKind(): void
    {
        DocumentLayouts::saveIssuer(['name' => '株式会社サンプル', 'address' => '東京都', 'registration_number' => 'T1234567890123', 'bank_account' => 'テスト銀行']);
        $record = $this->record();
        $issuerName = '<div style="font-size:12pt;font-weight:bold;">株式会社サンプル</div>';
        foreach (DocumentPresets::KINDS as $kind) {
            $layout = DocumentLayouts::activate(DocumentPresets::createDraft($kind, TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, $this->map(), null, ['font' => 'cid0jp']), \Exment::user());
            $html = DocumentPrinter::html($layout, $record);
            $this->assertSame(1, substr_count($html, $issuerName), $kind);
            $this->assertStringContainsString('<div style="text-align:right;font-size:9pt;">' . $issuerName, $html, $kind);
            // (the bank account of an invoice, in the full width under the lines, stays on the left)
            $this->assertStringNotContainsString('<div style="text-align:left;font-size:9pt;">' . $issuerName, $html, $kind);
            $this->assertSame('right', $this->issuerBlock($layout->definitionArray())['align'] ?? null, $kind);
            $layout->delete();
        }
    }

    /**
     * The registration number is printed on all the kinds when the issuer has one, and nothing
     * (not even its label) when it has none: a quote and an order do not need it.
     */
    public function testTheRegistrationNumberWhenTheIssuerHasOne(): void
    {
        $issuer = DocumentLayouts::saveIssuer(['name' => '株式会社サンプル', 'address' => '東京都', 'registration_number' => 'T1234567890123', 'bank_account' => 'テスト銀行']);
        $record = $this->record();
        $label = e(exmtrans('document_layout.pdf.registration_number'));
        $layouts = [];
        foreach (DocumentPresets::KINDS as $kind) {
            $layouts[$kind] = DocumentLayouts::activate(DocumentPresets::createDraft($kind, TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, $this->map(), null, ['font' => 'cid0jp']), \Exment::user());
            $this->assertStringContainsString($label . ': T1234567890123', DocumentPrinter::html($layouts[$kind], $record), $kind);
        }
        DocumentLayouts::saveIssuer(['registration_number' => ''], $issuer);
        foreach (['quote', 'order'] as $kind) {
            $html = DocumentPrinter::html($layouts[$kind], $record);
            $this->assertStringContainsString('株式会社サンプル', $html, $kind);
            $this->assertStringNotContainsString($label, $html, $kind);
        }
    }

    /**
     * The issuer block beside the addressee (the one with the name).
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    protected function issuerBlock(array $definition): array
    {
        $found = [];
        foreach ($definition['blocks'] as $block) {
            if (($block['type'] ?? null) === 'two_columns') {
                foreach ($block['right'] as $item) {
                    if (($item['type'] ?? null) === 'issuer' && in_array('name', $item['show'] ?? [], true)) {
                        $found = $item;
                    }
                }
            }
        }
        $this->assertNotSame([], $found, 'no issuer beside the addressee');
        return $found;
    }

    public function testAMapWithoutTheLinesOrWithNothing(): void
    {
        $table = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
        foreach (DocumentPresets::KINDS as $kind) {
            foreach ([[], ['customer' => 'text', 'date' => 'date']] as $map) {
                $definition = DocumentPresets::definition($kind, $table, $map);
                $result = DocumentLayoutSchema::validate($definition, new ExmentLayoutColumns());
                $this->assertTrue($result->ok(), $kind . ': ' . implode(' / ', $result->messages()));
                $json = strval(json_encode($definition));
                $this->assertStringNotContainsString('"type":"items"', $json);
                $this->assertStringNotContainsString('@tax', $json);
            }
        }
    }

    public function testAMapNamesColumnsOnly(): void
    {
        $table = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
        foreach ([['customer' => '@tax.total'], ['customer' => 'text<script>'], ['line_name' => 'a.b'], ['lines' => '../x'], ['unknown' => 'text'], ['customer_lines' => ['@issuer.name']], ['customer' => ['text']]] as $map) {
            try {
                DocumentPresets::definition('quote', $table, $map);
                $this->fail('a map not of columns: ' . json_encode($map));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        DocumentPresets::definition('purchase_order', $table, []);
    }

    public function testAColumnTheTableDoesNotHaveIsLeftOutAndNothingIsSavedWhileOff(): void
    {
        // the quantity, the unit, the unit price the lines lack: not printed (not an error)
        $layout = DocumentPresets::createDraft('invoice', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, $this->map() + [
            'line_unit' => 'no_such_unit', 'line_unit_price' => 'no_such_price', 'subject' => 'no_such_column', 'customer_lines' => ['text', 'no_such_line'],
        ]);
        $json = strval(json_encode($layout->definitionArray(), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('no_such', $json);
        $this->assertStringContainsString('"@row.integer"', $json);
        $this->assertStringContainsString('"@value.text"', $json);
        $layout->delete();
        $this->turnOn(false);
        try {
            DocumentPresets::createDraft('invoice', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, $this->map());
            $this->fail('saved a layout while the feature is off');
        } catch (DocumentLayoutException $e) {
            $this->assertSame(exmtrans('document_layout.feature_off'), $e->getMessage());
        }
        $this->assertSame(0, DocumentLayout::query()->count());
    }
}
