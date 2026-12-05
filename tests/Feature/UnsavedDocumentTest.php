<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;

/**
 * The preview of a document while it is written (forms without templates, phase F4): the values
 * of the screen drawn and nothing saved, only the columns of the table and of its child tables,
 * a record saved changed only in the preview, a user who may not make one, the feature off.
 * The database is rolled back.
 */
class UnsavedDocumentTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var mixed the features of the site before the test */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Notification::fake();
        config(['exment.features_locked' => '']);
        $this->features = System::features();
        $this->turnOn();
        $this->asUser(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        // as ajax: a page of a refusal ends the process otherwise (the test would pass unseen)
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        DocumentLayouts::saveIssuer(['name' => '株式会社サンプル', 'address' => '東京都']);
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

    protected function asUser(LoginUser $user): void
    {
        System::clearRequestSession();
        $this->be($user);
    }

    protected function layout(bool $active = true): DocumentLayout
    {
        $child = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;
        $layout = DocumentLayouts::saveDraft(['name' => '見積書', 'definition' => [
            'schema' => 1,
            'table' => TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE,
            'font' => 'cid0jp',
            'blocks' => [
                ['type' => 'title', 'text' => '御見積書'],
                ['type' => 'addressee', 'name' => '@value.text', 'suffix' => '御中'],
                ['type' => 'total', 'label' => '合計', 'value' => '@tax.total_with_tax'],
                ['type' => 'items', 'source' => "@loop.{$child}", 'columns' => [
                    ['label' => '品名', 'value' => '@row.text'],
                    ['label' => '金額', 'value' => '@row.integer', 'format' => 'yen', 'align' => 'right'],
                ]],
                ['type' => 'tax_summary', 'source' => "@loop.{$child}", 'amount' => '@row.integer', 'rate' => '@row.decimal'],
            ],
        ]]);
        return $active ? DocumentLayouts::activate($layout, \Exment::user()) : $layout;
    }

    protected function url(DocumentLayout $layout): string
    {
        return admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, 'document_preview', $layout->uuid);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    protected function body(array $extra = []): array
    {
        return $extra + [
            'values' => ['text' => 'まだ保存していない <b>お客様</b>', 'integer' => 1, 'no_such_column' => 'X'],
            'children' => [
                TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE => [
                    ['text' => '作業 & 保守', 'integer' => 1000, 'decimal' => 10],
                    ['text' => 'お弁当', 'integer' => 3000, 'decimal' => 8, 'no_such_column' => 'Y'],
                ],
                // not a child table of the table: not used
                TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL => [['text' => 'ほかのテーブル']],
            ],
        ];
    }

    protected function rowsOf(string $table): int
    {
        // all the rows, those in the trash too
        return CustomTable::getEloquent($table)?->getValueModel()->newQuery()->withoutGlobalScopes()->count() ?? -1;
    }

    public function testTheValuesOfTheScreenAreDrawnAndNothingIsSaved(): void
    {
        $layout = $this->layout();
        $parents = $this->rowsOf(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $children = $this->rowsOf(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);

        $json = $this->postJson($this->url($layout), $this->body())->assertStatus(200)->assertJson(['result' => true])->json();
        $html = strval($json['html'] ?? '');
        $this->assertStringContainsString('御見積書', $html);
        $this->assertStringContainsString('まだ保存していない', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('作業 &amp; 保守', $html);
        // 1,000 at 10% → 100, 3,000 at 8% → 240: 4,340
        $this->assertStringContainsString('¥4,340', $html);
        $this->assertStringNotContainsString('ほかのテーブル', $html);
        $this->assertStringNotContainsString('no_such_column', $html);

        $response = $this->post($this->url($layout), $this->body(['format' => 'pdf']))->assertStatus(200);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', strval($response->getContent()));

        $this->assertSame($parents, $this->rowsOf(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE));
        $this->assertSame($children, $this->rowsOf(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE));
    }

    public function testARecordSavedIsChangedInThePreviewOnly(): void
    {
        $layout = $this->layout();
        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)?->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $record);
        $record->setValue(['text' => '保存したお客様', 'integer' => 1]);
        $record->save();
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE)?->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $child);
        $child->parent_id = $record->id;
        $child->parent_type = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
        $child->setValue(['text' => '保存した行', 'integer' => 500, 'decimal' => 10]);
        $child->save();

        // the lines not given: the ones saved
        $html = strval($this->postJson($this->url($layout), ['id' => $record->id, 'values' => ['text' => '直しているお客様']])->assertStatus(200)->json('html'));
        $this->assertStringContainsString('直しているお客様', $html);
        $this->assertStringContainsString('保存した行', $html);
        // the lines given: those
        $html = strval($this->postJson($this->url($layout), $this->body(['id' => $record->id]))->assertStatus(200)->json('html'));
        $this->assertStringNotContainsString('保存した行', $html);
        $this->assertStringContainsString('お弁当', $html);

        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)?->getValueModel($record->id);
        $this->assertSame('保存したお客様', $record?->getValue('text'));
    }

    public function testADraftIsForThePeopleWhoMayChangeTheTable(): void
    {
        $layout = $this->layout(false);
        $this->postJson($this->url($layout), $this->body())->assertStatus(200);

        // a user without a role: not to make a record of the table
        $user = LoginUser::where('base_user_id', 10)->first();
        $this->assertInstanceOf(LoginUser::class, $user);
        $this->asUser($user);
        $this->assertContains($this->postJson($this->url($layout), $this->body())->getStatusCode(), [403, 404]);
        $active = DocumentLayout::query()->find($layout->id);
        $this->assertNotNull($active);
    }

    public function testWrongLayoutsAndTheFeatureOff(): void
    {
        $layout = $this->layout();
        $this->postJson(admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE, 'document_preview', $layout->uuid), $this->body())->assertStatus(404);
        $this->postJson(admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, 'document_preview', make_uuid()), $this->body())->assertStatus(404);
        // a record the user may not change
        $this->postJson($this->url($layout), $this->body(['id' => 999999]))->assertStatus(403);

        $this->turnOn(false);
        $this->postJson($this->url($layout), $this->body())->assertStatus(404);
    }
}
