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

    public function testTheIssuerShowsWhatTheKindNeeds(): void
    {
        $table = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
        $quote = $this->issuerFields(DocumentPresets::definition('quote', $table, $this->map()));
        $this->assertNotContains('registration_number', $quote);
        $this->assertNotContains('bank_account', $quote);
        $invoice = $this->issuerFields(DocumentPresets::definition('invoice', $table, $this->map()));
        $this->assertContains('registration_number', $invoice);
        $this->assertContains('bank_account', $invoice);
        foreach (['delivery', 'receipt'] as $kind) {
            $fields = $this->issuerFields(DocumentPresets::definition($kind, $table, $this->map()));
            $this->assertContains('registration_number', $fields, $kind);
            $this->assertNotContains('bank_account', $fields, $kind);
        }
        // without the seal
        $json = strval(json_encode(DocumentPresets::definition('quote', $table, $this->map(), ['seal' => false])));
        $this->assertStringNotContainsString('"seal"', $json);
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

    public function testAColumnTheTableDoesNotHaveIsRefusedAndNothingIsSavedWhileOff(): void
    {
        try {
            DocumentPresets::createDraft('invoice', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, ['customer' => 'no_such_column']);
            $this->fail('saved a layout with a column the table does not have');
        } catch (DocumentLayoutException $e) {
            $this->assertNotSame([], $e->errors());
        }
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
