<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentIssuer;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Document\DocumentPrinter;
use Exceedone\Exment\Services\Document\DocumentRenderException;
use Exceedone\Exment\Services\Document\ExmentDocumentContext;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * A document of a record of the site (forms without templates, phase F3): the checks before it
 * is drawn (the feature, the layout active, the table, the record seen by the user, the seal of
 * the issuer), and the HTML and the PDF from the rows of the test tables. The database is rolled back.
 */
class DocumentPrinterTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** a PNG of 1 × 1 pixel */
    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var mixed the features of the site before the test */
    protected $features;

    /** @var array<string> */
    protected array $storedPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['exment.features_locked' => '']);
        $this->features = System::features();
        System::clearCache();
        Features::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->storedPaths as $path) {
            Storage::disk(config('admin.upload.disk'))->delete($path);
        }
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
     * A record of parent_table with two lines of child_table: the amount in "integer", the rate in "decimal".
     */
    protected function invoiceRecord(): CustomValue
    {
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)?->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $parent);
        $parent->setValue(['text' => '請求 "テスト" & Co.', 'integer' => 1, 'date' => '2026-11-29']);
        $parent->save();

        foreach ([[1000, 10, 'サポート & 保守'], [3000, 8, 'お弁当']] as [$amount, $rate, $text]) {
            $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE)?->getValueModel();
            $this->assertInstanceOf(CustomValue::class, $child);
            $child->parent_id = $parent->id;
            $child->parent_type = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
            $child->setValue(['text' => $text, 'integer' => $amount, 'decimal' => $rate]);
            $child->save();
        }
        return $parent;
    }

    /**
     * @return array<string, mixed>
     */
    protected function definition(bool $seal = false): array
    {
        $child = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;
        $right = [['type' => 'issuer', 'show' => ['name', 'registration_number']]];
        if ($seal) {
            $right[] = ['type' => 'seal', 'width_mm' => 15];
        }
        return [
            'schema' => 1,
            'table' => TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE,
            'font' => 'cid0jp',
            'file_name' => '請求書_{@value.id}',
            'blocks' => [
                ['type' => 'title', 'text' => '御請求書'],
                ['type' => 'two_columns',
                    'left' => [
                        ['type' => 'addressee', 'name' => '@value.text', 'suffix' => '御中'],
                        ['type' => 'fields', 'items' => [
                            ['label' => '請求日', 'value' => '@value.date', 'format' => 'date_ja'],
                            ['label' => '作成', 'value' => '@value.created_user.user_name'],
                        ]],
                    ],
                    'right' => $right,
                ],
                ['type' => 'total', 'label' => 'ご請求金額（税込）', 'value' => '@tax.total_with_tax'],
                ['type' => 'items', 'source' => "@loop.{$child}", 'columns' => [
                    ['label' => '品名', 'value' => '@row.text'],
                    ['label' => '金額', 'value' => '@row.integer', 'format' => 'yen', 'align' => 'right'],
                    ['label' => '税率', 'value' => '@row.decimal', 'format' => 'tax_mark'],
                ]],
                ['type' => 'tax_summary', 'source' => "@loop.{$child}", 'amount' => '@row.integer', 'rate' => '@row.decimal'],
            ],
        ];
    }

    protected function layout(bool $active = true, bool $seal = false): DocumentLayout
    {
        $layout = DocumentLayouts::saveDraft(['name' => '請求書', 'definition' => $this->definition($seal)]);
        return $active ? DocumentLayouts::activate($layout, \Exment::user()) : $layout;
    }

    protected function issuer(): DocumentIssuer
    {
        $file = ExmentFile::storeAs(FileType::SYSTEM, (string)base64_decode(self::PNG), 'document_issuer', 'seal.png');
        $this->storedPaths[] = $file->path;
        return DocumentLayouts::saveIssuer([
            'name' => '株式会社サンプル',
            'registration_number' => 'T1234567890123',
            'seal_file_uuid' => $file->uuid,
        ]);
    }

    public function testTheHtmlAndThePdfOfARecord(): void
    {
        $this->turnOn();
        $this->issuer();
        $layout = $this->layout(true, true);
        $record = $this->invoiceRecord();

        $html = DocumentPrinter::html($layout, $record);
        // escaped
        // (Exment takes the tags out of a value when it is saved: the quotes and the ampersand stay)
        $this->assertStringContainsString('請求 &quot;テスト&quot; &amp; Co. 御中', $html);
        $this->assertStringContainsString('サポート &amp; 保守', $html);
        $this->assertStringNotContainsString('<script', $html);
        // the lines and the tax: 1,000 at 10% → 100, 3,000 at 8% → 240; total 4,340
        $this->assertSame(2, substr_count($html, '<tr nobr="true"><td width="33.33%"'));
        $this->assertStringContainsString('>¥1,000</td>', $html);
        $this->assertStringContainsString('<td width="30%" align="center">8%※</td><td width="40%" align="right">¥3,000</td><td width="30%" align="right">¥240</td>', $html);
        $this->assertStringContainsString('>¥4,340</td>', $html);
        // the issuer, its seal (the administrator may), the date, the user through created_user
        $this->assertStringContainsString('株式会社サンプル', $html);
        $this->assertStringContainsString('T1234567890123', $html);
        $this->assertSame(1, substr_count($html, '<img src="@'));
        $this->assertStringContainsString('2026年11月29日', $html);

        $pdf = DocumentPrinter::pdf($layout, $record);
        $this->assertStringStartsWith('%PDF-', $pdf->content);
        $this->assertGreaterThan(1000, $pdf->size());
        $this->assertSame(1, $pdf->pages);
        $this->assertSame("請求書_{$record->id}.pdf", $pdf->fileName);
    }

    public function testNothingIsMadeWhileTheFeatureIsOff(): void
    {
        $this->turnOn();
        $this->issuer();
        $layout = $this->layout();
        $record = $this->invoiceRecord();
        $this->turnOn(false);

        $this->assertRefused('feature_off', fn () => DocumentPrinter::pdf($layout, $record));
        $this->assertRefused('feature_off', fn () => DocumentPrinter::html($layout, $record, true));
    }

    public function testADraftIsOnlyAPreview(): void
    {
        $this->turnOn();
        $this->issuer();
        $layout = $this->layout(false);
        $record = $this->invoiceRecord();

        $this->assertRefused('not_active', fn () => DocumentPrinter::pdf($layout, $record));
        // a person who may change the table sees the preview
        $this->assertStringContainsString('御請求書', DocumentPrinter::html($layout, $record, true));
    }

    public function testTheRecordMustBeSeenByTheUser(): void
    {
        $this->turnOn();
        $this->issuer();
        $layout = $this->layout();
        $record = $this->invoiceRecord();

        // a user without a role sees no record of the table
        $user = LoginUser::where('base_user_id', 10)->first();
        $this->assertInstanceOf(LoginUser::class, $user);
        $this->be($user);
        System::clearRequestSession();
        $this->assertRefused('denied', fn () => DocumentPrinter::pdf($layout, $record));
        $this->assertRefused('denied', fn () => DocumentPrinter::html($layout, $record));
    }

    public function testTheRecordMustBeOfTheTableOfTheLayout(): void
    {
        $this->turnOn();
        $this->issuer();
        $layout = $this->layout();
        $other = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE)?->getValueModel()?->query()->first();
        $this->assertInstanceOf(CustomValue::class, $other);

        $this->assertRefused('wrong_table', fn () => DocumentPrinter::pdf($layout, $other), false);
    }

    public function testTheSealIsForThePeopleOfItsRoleGroups(): void
    {
        $this->turnOn();
        $issuer = $this->issuer();
        $record = $this->invoiceRecord();

        $admin = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $groups = Features::roleGroupIds($user);
        $this->assertNotEmpty($groups, 'user2 of the test data is in a role group');

        // none chosen: the system administrators only
        $this->assertTrue((new ExmentDocumentContext($record, $admin))->maySeal($issuer));
        $this->assertFalse((new ExmentDocumentContext($record, $user))->maySeal($issuer));
        $this->assertFalse((new ExmentDocumentContext($record, null))->maySeal($issuer));

        // the role group of the user
        $issuer = DocumentLayouts::saveIssuer(['seal_role_groups' => [$groups[0]]], $issuer);
        $this->assertSame([$groups[0]], $issuer->options['seal_role_groups'] ?? null);
        $this->assertTrue((new ExmentDocumentContext($record, $user))->maySeal($issuer));

        // another role group
        $issuer = DocumentLayouts::saveIssuer(['seal_role_groups' => [999999]], $issuer);
        $this->assertFalse((new ExmentDocumentContext($record, $user))->maySeal($issuer));

        // only ids
        $this->expectException(\Exceedone\Exment\Services\Document\DocumentLayoutException::class);
        DocumentLayouts::saveIssuer(['seal_role_groups' => ['admins']], $issuer);
    }

    protected function assertRefused(string $reason, \Closure $make, bool $denied = true): void
    {
        try {
            $make();
            $this->fail("not refused: {$reason}");
        } catch (DocumentRenderException $ex) {
            $this->assertSame($reason, $ex->reason());
            $this->assertSame($denied, $ex->isDenied());
        }
    }
}
