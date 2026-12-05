<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DocumentIssuer;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentLayoutException;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Document\ExmentLayoutColumns;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * The layouts of the documents and their issuers, saved (forms without templates, phase F2):
 * the feature is off until it is turned on, a layout is always saved as a draft, only a person
 * makes it active, the columns are the ones of the site, and the issuer's seal is a file of
 * Exment. The database is rolled back.
 */
class DocumentLayoutsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var mixed the features of the site before the test */
    protected $features;

    /** @var array<string> */
    protected array $storedPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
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
     * A layout of the test tables: parent_table, its child table child_table, and the user a
     * column "user" selects.
     *
     * @return array<string, mixed>
     */
    protected function definition(): array
    {
        return [
            'schema' => 1,
            'table' => TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE,
            'blocks' => [
                ['type' => 'title', 'text' => '御請求書'],
                ['type' => 'addressee', 'name' => '@value.user.user_name', 'suffix' => '様'],
                ['type' => 'fields', 'items' => [['label' => '日付', 'value' => '@value.date', 'format' => 'date_ja']]],
                ['type' => 'items', 'source' => '@loop.' . TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE, 'columns' => [
                    ['label' => '品名', 'value' => '@row.text'],
                    ['label' => '金額', 'value' => '@row.integer', 'format' => 'yen'],
                ]],
                ['type' => 'tax_summary', 'source' => '@loop.' . TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE, 'amount' => '@row.integer', 'rate' => '@row.integer'],
                ['type' => 'total', 'label' => '合計', 'value' => '@tax.total_with_tax'],
            ],
        ];
    }

    public function testTheFeatureIsOffAtFirst(): void
    {
        // "at first": no row of the feature saved (the database of the machine may have one;
        // the transaction of the test puts it back)
        $settings = \Exceedone\Exment\Services\Features::settings();
        unset($settings[DocumentLayouts::FEATURE]);
        \Exceedone\Exment\Model\System::features($settings);
        \Exceedone\Exment\Model\System::clearCache();
        \Exceedone\Exment\Model\System::clearRequestSession();
        \Exceedone\Exment\Services\Features::reset();
        $this->assertArrayHasKey(DocumentLayouts::FEATURE, Features::core());
        $this->assertFalse(Features::enabled(DocumentLayouts::FEATURE));
        $this->assertFalse(DocumentLayouts::enabled());

        foreach ([
            fn () => DocumentLayouts::saveDraft(['name' => 'x', 'definition' => $this->definition()]),
            fn () => DocumentLayouts::saveIssuer(['name' => 'x']),
        ] as $save) {
            try {
                $save();
                $this->fail('saved while the feature is off');
            } catch (DocumentLayoutException $ex) {
                $this->assertSame(exmtrans('document_layout.feature_off'), $ex->getMessage());
            }
        }
        $this->assertSame(0, DocumentLayout::query()->count());
        $this->assertSame(0, DocumentIssuer::query()->count());

        // a layout saved while it was on is kept, and is not changed while it is off
        $this->turnOn();
        $layout = DocumentLayouts::saveDraft(['name' => '請求書', 'definition' => $this->definition()]);
        $this->turnOn(false);
        $this->expectException(DocumentLayoutException::class);
        try {
            DocumentLayouts::activate($layout, \Exment::user());
        } finally {
            $this->assertSame(DocumentLayout::STATUS_DRAFT, $layout->fresh()?->status);
        }
    }

    public function testALayoutIsSavedAsADraftAndMadeActiveByAPerson(): void
    {
        $this->turnOn();
        $json = json_encode($this->definition(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '';

        // Claude (MCP) saves a draft
        $layout = DocumentLayouts::saveDraft(['name' => ' 請求書 ', 'definition' => $json, 'button_label' => '請求書（PDF）'], DocumentLayout::SOURCE_MCP);
        $this->assertTrue($layout->exists);
        $this->assertSame('請求書', $layout->name);
        $this->assertSame(DocumentLayout::STATUS_DRAFT, $layout->status);
        $this->assertSame(DocumentLayout::SOURCE_MCP, $layout->source);
        $this->assertSame(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)?->id, $layout->custom_table_id);
        // the text as it was written
        $this->assertSame($json, $layout->definition);
        $this->assertSame($this->definition(), $layout->definitionArray());
        $this->assertTrue(is_uuid($layout->uuid));

        // a person makes it active
        $user = \Exment::user();
        $layout = DocumentLayouts::activate($layout, $user);
        $this->assertTrue($layout->isActive());
        $this->assertSame((int)$user->getUserId(), $layout->activated_user_id);
        $this->assertNotNull($layout->activated_at);

        // saved again (by anyone): a draft again, until a person makes it active again
        $definition = $this->definition();
        $definition['blocks'][0]['text'] = '請求書';
        $layout = DocumentLayouts::saveDraft(['name' => '請求書', 'definition' => $definition], DocumentLayout::SOURCE_SCREEN, $layout);
        $this->assertSame(DocumentLayout::STATUS_DRAFT, $layout->fresh()?->status);
        $this->assertNull($layout->activated_user_id);
        $this->assertSame('請求書', $layout->definitionArray()['blocks'][0]['text']);

        DocumentLayouts::activate($layout, $user);
        DocumentLayouts::deactivate($layout);
        $this->assertSame(DocumentLayout::STATUS_DRAFT, $layout->fresh()->status);

        // only a login user makes a layout active
        $this->expectException(\InvalidArgumentException::class);
        DocumentLayouts::activate($layout, null);
    }

    public function testAWrongLayoutIsNotSaved(): void
    {
        $this->turnOn();

        // the columns of the site: the child table has no column "price", parent_table is not a child of child_table
        $definition = $this->definition();
        $definition['blocks'][3]['columns'][1]['value'] = '@row.price';
        $json = json_encode($definition, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '';
        try {
            DocumentLayouts::saveDraft(['name' => '', 'definition' => $json]);
            $this->fail('saved');
        } catch (DocumentLayoutException $ex) {
            $this->assertSame([
                'name' => ['required'],
                'blocks[3].columns[1].value' => ['unknown_column'],
            ], $ex->codes());
            $line = $ex->errors()[1]['line'];
            $this->assertIsInt($line);
            $this->assertStringContainsString('"value": "@row.price"', explode("\n", $json)[$line - 1]);
            $this->assertStringContainsString('price', $ex->getMessage());
        }

        $definition = $this->definition();
        $definition['table'] = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;
        $definition['blocks'] = [['type' => 'items', 'source' => '@loop.' . TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, 'columns' => [['label' => 'x', 'value' => '@row.text']]]];
        try {
            DocumentLayouts::saveDraft(['name' => 'x', 'definition' => $definition]);
            $this->fail('saved');
        } catch (DocumentLayoutException $ex) {
            $this->assertSame(['blocks[0].source' => ['not_child_table']], $ex->codes());
        }

        // a layout stays on its table
        $layout = DocumentLayouts::saveDraft(['name' => 'x', 'definition' => $this->definition()]);
        $definition = ['schema' => 1, 'table' => TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE, 'blocks' => [['type' => 'title', 'text' => 'x']]];
        try {
            DocumentLayouts::saveDraft(['name' => 'x', 'definition' => $definition], DocumentLayout::SOURCE_SCREEN, $layout);
            $this->fail('saved');
        } catch (DocumentLayoutException $ex) {
            $this->assertSame(['table' => ['table_changed']], $ex->codes());
        }

        $this->assertSame(1, DocumentLayout::query()->count());

        // an unknown source
        $this->expectException(\InvalidArgumentException::class);
        DocumentLayouts::saveDraft(['name' => 'x', 'definition' => $this->definition()], 'cron');
    }

    public function testTheColumnsOfTheSite(): void
    {
        $columns = new ExmentLayoutColumns();
        $parent = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
        $child = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;

        $this->assertTrue($columns->tableExists($parent));
        $this->assertFalse($columns->tableExists('no_such_table'));
        $this->assertTrue($columns->columnExists($parent, 'text'));
        $this->assertTrue($columns->columnExists($parent, 'id'));
        $this->assertTrue($columns->columnExists($parent, 'created_at'));
        $this->assertFalse($columns->columnExists($parent, 'deleted_user'));
        $this->assertFalse($columns->columnExists($parent, 'no_such_column'));
        $this->assertFalse($columns->columnExists('no_such_table', 'text'));
        $this->assertSame('user', $columns->selectTargetTable($parent, 'user'));
        $this->assertSame('user', $columns->selectTargetTable($parent, 'created_user'));
        $this->assertNull($columns->selectTargetTable($parent, 'text'));
        $this->assertTrue($columns->isChildTable($parent, $child));
        $this->assertFalse($columns->isChildTable($child, $parent));
        // many to many is not a child table of the lines
        $this->assertFalse($columns->isChildTable(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE_MANY_TO_MANY, TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE_MANY_TO_MANY));
    }

    public function testTheIssuer(): void
    {
        $this->turnOn();

        $issuer = DocumentLayouts::saveIssuer([
            'name' => '株式会社テスト',
            'postal_code' => '100-0001',
            'address' => '東京都千代田区千代田1-1',
            'registration_number' => 'T1234567890123',
            'bank_account' => "テスト銀行 本店\n普通 1234567",
        ]);
        $this->assertSame(DocumentIssuer::DEFAULT_CODE, $issuer->code);
        $this->assertTrue($issuer->is_default);
        $this->assertSame($issuer->id, DocumentIssuer::findByCode(null)?->id);
        $this->assertSame($issuer->id, DocumentIssuer::findByCode('default')?->id);
        $this->assertNull(DocumentIssuer::findByCode('branch'));

        // a second one (later: several issuers); the default stays one
        $branch = DocumentLayouts::saveIssuer(['code' => 'branch', 'name' => '大阪支店', 'is_default' => true]);
        $this->assertTrue($branch->is_default);
        $this->assertFalse($issuer->fresh()?->is_default);
        $this->assertSame($branch->id, DocumentIssuer::findByCode(null)->id);

        // the seal: a file of Exment only
        $file = ExmentFile::storeAs(FileType::SYSTEM, 'seal image', 'document_issuer', 'seal.png');
        $this->storedPaths[] = $file->path;
        $issuer = DocumentLayouts::saveIssuer(['name' => '株式会社テスト', 'seal_file_uuid' => $file->uuid, 'logo_file_uuid' => ''], $issuer);
        $this->assertSame($file->uuid, $issuer->sealFile()?->uuid);
        $this->assertNull($issuer->logoFile());
        // the values not given are kept
        $this->assertSame('東京都千代田区千代田1-1', $issuer->address);
        $this->assertSame('T1234567890123', $issuer->registration_number);

        foreach ([
            [['name' => 'x', 'seal_file_uuid' => 'https://example.invalid/seal.png'], ['seal_file_uuid' => ['not_exment_file']]],
            [['name' => 'x', 'seal_file_uuid' => '/etc/passwd'], ['seal_file_uuid' => ['not_exment_file']]],
            [['name' => 'x', 'logo_file_uuid' => make_uuid()], ['logo_file_uuid' => ['not_exment_file']]],
            [['name' => 'x', 'registration_number' => '1234567890123'], ['registration_number' => ['registration_number']]],
            [['name' => 'x', 'registration_number' => 'T123'], ['registration_number' => ['registration_number']]],
            [['name' => ''], ['name' => ['required']]],
            [['name' => 'x', 'code' => 'Branch Office'], ['code' => ['code']]],
            [['name' => 'x', 'code' => 'branch'], ['code' => ['code_used']]],
            [['name' => 'x', 'seal_path' => '/tmp/seal.png'], ['seal_path' => ['unknown_key']]],
        ] as [$attributes, $codes]) {
            try {
                DocumentLayouts::saveIssuer($attributes, $issuer);
                $this->fail('saved: ' . json_encode($attributes));
            } catch (DocumentLayoutException $ex) {
                $this->assertSame($codes, $ex->codes(), (string)json_encode($attributes));
            }
        }
        $this->assertSame($file->uuid, $issuer->fresh()?->seal_file_uuid);
    }

    public function testTheMigrationMayRunAgain(): void
    {
        $this->assertTrue(Schema::hasTable('document_layouts'));
        $this->assertTrue(Schema::hasTable('document_issuers'));

        $migration = require exment_package_path('database/migrations/2026_12_15_000000_create_document_layouts.php');
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumns('document_layouts', ['uuid', 'name', 'custom_table_id', 'definition', 'status', 'source', 'activated_user_id', 'activated_at']));
        $this->assertTrue(Schema::hasColumns('document_issuers', ['code', 'name', 'registration_number', 'logo_file_uuid', 'seal_file_uuid', 'is_default']));
    }
}
