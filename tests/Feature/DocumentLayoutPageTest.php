<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The page of the layouts of the documents (forms without templates, phase F4): only the system
 * administrators while the feature is used, a layout from a preset (a draft), the JSON edited with
 * its errors, made active by a person and a draft again, the preview, the removal.
 * The database is rolled back.
 */
class DocumentLayoutPageTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var mixed the features of the site before the test */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->features = System::features();
        $this->turnOn();
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        // as ajax: a page of a refusal ends the process otherwise (the test would pass unseen)
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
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

    protected function asUser(string $id): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail($id));
    }

    /**
     * @return array<string, mixed>
     */
    protected function presetValues(): array
    {
        $child = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;
        return [
            'table' => TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE,
            'kind' => 'invoice',
            'map' => [
                'customer' => 'text',
                'date' => 'date',
                'line_name' => "{$child}:text",
                'line_amount' => "{$child}:integer",
                'line_rate' => "{$child}:decimal",
                // a column of another table of lines: not used
                'line_unit' => 'other_table:text',
            ],
            'lines' => $child,
            'seal' => '1',
        ];
    }

    protected function createFromPreset(): DocumentLayout
    {
        $response = $this->post(admin_urls('document_layout', 'create'), $this->presetValues());
        $layout = DocumentLayout::query()->orderByDesc('id')->first();
        $this->assertInstanceOf(DocumentLayout::class, $layout);
        $response->assertRedirect(admin_urls('document_layout', $layout->id, 'edit'));
        return $layout;
    }

    public function testALayoutFromAPreset(): void
    {
        $html = strval($this->get(admin_url('document_layout'))->assertStatus(200)->getContent());
        $this->assertStringNotContainsString('id="document-layouts"', $html);

        $html = strval($this->get(admin_urls('document_layout', 'create'))->assertStatus(200)->getContent());
        $this->assertStringContainsString('name="table"', $html);
        $html = strval($this->get(admin_urls('document_layout', 'create') . '?table=' . TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)->assertStatus(200)->getContent());
        $this->assertStringContainsString('id="document-layout-preset"', $html);
        $this->assertStringContainsString('value="' . TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE . ':integer"', $html);

        $layout = $this->createFromPreset();
        $this->assertSame(DocumentLayout::STATUS_DRAFT, $layout->status);
        $definition = $layout->definitionArray();
        $json = strval(json_encode($definition));
        $this->assertStringContainsString('"@loop.' . TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE . '"', $json);
        $this->assertStringContainsString('"@row.integer"', $json);
        $this->assertStringContainsString('"type":"seal"', $json);
        $this->assertStringNotContainsString('other_table', $json);

        $html = strval($this->get(admin_url('document_layout'))->assertStatus(200)->getContent());
        $this->assertStringContainsString('data-layout="' . $layout->uuid . '"', $html);
        $this->assertStringContainsString('data-layout-state="activate"', $html);
    }

    public function testTheJsonIsCheckedWhenSaved(): void
    {
        $layout = $this->createFromPreset();
        $html = strval($this->get(admin_urls('document_layout', $layout->id, 'edit'))->assertStatus(200)->getContent());
        $this->assertStringContainsString('id="layout-definition"', $html);
        $this->assertStringContainsString(esc_html($layout->definition), $html);

        // a wrong one: the errors with the line, nothing saved
        $wrong = "{\n  \"schema\": 1,\n  \"table\": \"" . TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE . "\",\n  \"blocks\": [{\"type\": \"script\"}]\n}";
        $html = strval($this->post(admin_urls('document_layout', $layout->id), ['name' => 'X', 'button_label' => '', 'definition' => $wrong])->assertStatus(200)->getContent());
        $this->assertStringContainsString('id="document-layout-errors"', $html);
        $this->assertStringContainsString(esc_html(exmtrans('document_layout.manage.line', ['line' => '4'])), $html);
        $layout->refresh();
        $this->assertNotSame('X', $layout->name);

        // a right one, as the page sends it
        $definition = $layout->definitionArray();
        $title = array_search('title', array_column($definition['blocks'], 'type'), true);
        $definition['blocks'][$title]['text'] = '請求書（控）';
        $this->post(admin_urls('document_layout', $layout->id), [
            'name' => '請求書（控）', 'button_label' => '控え', 'definition' => strval(json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)),
        ])->assertRedirect(admin_urls('document_layout', $layout->id, 'edit'));
        $layout->refresh();
        $this->assertSame('請求書（控）', $layout->name);
        $this->assertSame('控え', $layout->button_label);
        $this->assertSame(DocumentLayout::STATUS_DRAFT, $layout->status);
    }

    public function testActiveByAPersonAndADraftAgain(): void
    {
        $layout = $this->createFromPreset();
        $this->post(admin_urls('document_layout', $layout->id, 'activate'))->assertRedirect(admin_url('document_layout'));
        $layout->refresh();
        $this->assertTrue($layout->isActive());
        $this->assertSame((int)\Exment::getUserId(), (int)$layout->activated_user_id);

        // saved again: a draft again
        $this->post(admin_urls('document_layout', $layout->id), ['name' => $layout->name, 'button_label' => '', 'definition' => $layout->definition]);
        $layout->refresh();
        $this->assertFalse($layout->isActive());

        $this->post(admin_urls('document_layout', $layout->id, 'activate'));
        $this->post(admin_urls('document_layout', $layout->id, 'deactivate'))->assertRedirect(admin_url('document_layout'));
        $layout->refresh();
        $this->assertFalse($layout->isActive());

        // the preview with a record: to the preview of the data page
        $this->get(admin_urls('document_layout', $layout->id, 'preview') . '?record_id=5')
            ->assertRedirect(admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, 5, 'document', $layout->uuid));
        $this->get(admin_urls('document_layout', $layout->id, 'preview'))->assertRedirect(admin_urls('document_layout', $layout->id, 'edit'));

        $this->post(admin_urls('document_layout', $layout->id, 'delete'))->assertRedirect(admin_url('document_layout'));
        $this->assertNull(DocumentLayout::query()->find($layout->id));
        $this->get(admin_urls('document_layout', $layout->id, 'edit'))->assertStatus(404);
    }

    public function testOnlyTheSystemAdministratorsWhileTheFeatureIsUsed(): void
    {
        $layout = $this->createFromPreset();
        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_url('document_layout'))->assertStatus(403);
        $this->post(admin_urls('document_layout', $layout->id, 'activate'))->assertStatus(403);
        $this->post(admin_urls('document_layout', 'create'), $this->presetValues())->assertStatus(403);
        $layout->refresh();
        $this->assertFalse($layout->isActive());
        $this->assertSame(1, DocumentLayout::query()->count());

        $this->asUser(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->turnOn(false);
        $this->get(admin_url('document_layout'))->assertStatus(404);
        $this->post(admin_urls('document_layout', $layout->id, 'activate'))->assertStatus(404);
        $layout->refresh();
        $this->assertFalse($layout->isActive());
    }
}
