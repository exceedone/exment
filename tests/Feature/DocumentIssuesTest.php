<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentIssue;
use Exceedone\Exment\Model\DocumentIssuer;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentIssues;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Document\DocumentPrinter;
use Exceedone\Exment\Services\Document\DocumentRenderException;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * The documents of the data page (forms without templates, phase F4): the preview (not kept), the
 * PDF issued and kept as an attachment with its SHA-256, issued again as a new one, the check of
 * a copy, a draft, a user who may not see the record, the feature off.
 * The database is rolled back; the files written are removed.
 */
class DocumentIssuesTest extends FeatureTestBase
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
        DocumentLayouts::saveIssuer(['name' => '株式会社サンプル', 'address' => '東京都', 'registration_number' => 'T1234567890123']);
    }

    protected function tearDown(): void
    {
        foreach (DocumentIssue::query()->get() as $issue) {
            $file = $issue->file();
            if (isset($file)) {
                Storage::disk(config('admin.upload.disk'))->delete($file->path);
            }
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

    protected function asUser(LoginUser $user): void
    {
        System::clearRequestSession();
        $this->be($user);
    }

    protected function record(): CustomValue
    {
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)?->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $parent);
        $parent->setValue(['text' => '請求テスト', 'integer' => 1, 'date' => '2026-12-01']);
        $parent->save();
        foreach ([[1000, 10, '保守'], [3000, 8, 'お弁当']] as [$amount, $rate, $text]) {
            $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE)?->getValueModel();
            $this->assertInstanceOf(CustomValue::class, $child);
            $child->parent_id = $parent->id;
            $child->parent_type = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
            $child->setValue(['text' => $text, 'integer' => $amount, 'decimal' => $rate]);
            $child->save();
        }
        return $parent;
    }

    protected function layout(bool $active = true): DocumentLayout
    {
        $child = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;
        $layout = DocumentLayouts::saveDraft(['name' => '請求書', 'button_label' => '請求書', 'definition' => [
            'schema' => 1,
            'table' => TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE,
            'font' => 'cid0jp',
            'file_name' => '請求書_{@value.id}',
            'blocks' => [
                ['type' => 'title', 'text' => '御請求書'],
                ['type' => 'issuer', 'show' => ['name', 'registration_number']],
                ['type' => 'items', 'source' => "@loop.{$child}", 'columns' => [
                    ['label' => '品名', 'value' => '@row.text'],
                    ['label' => '金額', 'value' => '@row.integer', 'format' => 'yen', 'align' => 'right'],
                ]],
                ['type' => 'tax_summary', 'source' => "@loop.{$child}", 'amount' => '@row.integer', 'rate' => '@row.decimal'],
            ],
        ]]);
        return $active ? DocumentLayouts::activate($layout, \Exment::user()) : $layout;
    }

    protected function url(CustomValue $record, DocumentLayout $layout, string $suffix = ''): string
    {
        return admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, $record->id, 'document', $layout->uuid) . $suffix;
    }

    /**
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    protected function attachments(CustomValue $record)
    {
        $documents = CustomTable::getEloquent(SystemTableName::DOCUMENT);
        $this->assertInstanceOf(CustomTable::class, $documents);
        return $documents->getValueQuery()
            ->where('parent_id', $record->id)->where('parent_type', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)->get();
    }

    /**
     * The fixed words of the PDF (the headers of the table of the tax by rate, the note of the
     * reduced rate) are in the language of the document, not of the person who prints it: a user
     * of an English page gets the Japanese words in a Japanese invoice, and the same PDF as a user
     * of a Japanese page.
     */
    public function testTheFixedWordsAreInTheLanguageOfTheDocument(): void
    {
        $record = $this->record();
        $layout = $this->layout();
        $before = app()->getLocale();
        try {
            $html = [];
            foreach (['en', 'ja', 'vi'] as $viewer) {
                app()->setLocale($viewer);
                $html[$viewer] = \Exceedone\Exment\Services\Document\DocumentPrinter::html($layout, $record, true);
                // the page of the person is in their language again after
                $this->assertSame($viewer, app()->getLocale());
            }
            foreach (['rate', 'amount_excluded', 'tax', 'reduced_note'] as $word) {
                $this->assertStringContainsString(e(trans('exment::exment.document_layout.pdf.' . $word, [], 'ja')), $html['en'], $word);
            }
            $this->assertStringNotContainsString(e(trans('exment::exment.document_layout.pdf.reduced_note', [], 'en')), $html['en']);
            $this->assertSame($html['ja'], $html['en']);
            $this->assertSame($html['ja'], $html['vi']);

            // a layout in English: its words in English, whoever prints it
            $definition = $layout->definitionArray();
            $definition['locale'] = 'en';
            $english = DocumentLayouts::activate(DocumentLayouts::saveDraft(['name' => 'Invoice', 'button_label' => 'Invoice', 'definition' => $definition]), \Exment::user());
            app()->setLocale('ja');
            $html = \Exceedone\Exment\Services\Document\DocumentPrinter::html($english, $record, true);
            $this->assertStringContainsString(e(trans('exment::exment.document_layout.pdf.reduced_note', [], 'en')), $html);
            $this->assertStringNotContainsString(e(trans('exment::exment.document_layout.pdf.reduced_note', [], 'ja')), $html);
        } finally {
            app()->setLocale($before);
        }
    }

    public function testThePreviewIsNotKept(): void
    {
        $layout = $this->layout();
        $record = $this->record();
        $response = $this->get($this->url($record, $layout))->assertStatus(200);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', strval($response->headers->get('Content-Disposition')));
        $this->assertStringContainsString("filename*=UTF-8''" . rawurlencode("請求書_{$record->id}.pdf"), strval($response->headers->get('Content-Disposition')));
        $this->assertStringStartsWith('%PDF-', strval($response->getContent()));
        $this->assertSame(0, DocumentIssue::query()->count());
        $this->assertCount(0, $this->attachments($record));
    }

    public function testTheDataPageHasTheButtons(): void
    {
        $layout = $this->layout();
        $draft = $this->layout(false);
        $record = $this->record();
        $html = strval($this->get($record->getUrl())->assertStatus(200)->getContent());
        $this->assertStringContainsString('id="document-layout-button"', $html);
        $this->assertStringContainsString('data-document-preview="' . $layout->uuid . '"', $html);
        $this->assertStringContainsString('data-document-issue="' . $layout->uuid . '"', $html);
        $this->assertStringContainsString('data-exment-confirm=', $html);
        // a draft has no button
        $this->assertStringNotContainsString($draft->uuid, $html);

        $this->turnOn(false);
        $html = strval($this->get($record->getUrl())->assertStatus(200)->getContent());
        $this->assertStringNotContainsString('id="document-layout-button"', $html);
    }

    /**
     * No issuer registered yet: the data page says so in place of the preview (with the way to the
     * settings of the issuer for an administrator), and a preview opened anyway is a page that says
     * why in the browser, JSON for a script that asks for it, and the text otherwise (422 each).
     */
    public function testWithoutAnIssuerThePageSaysSo(): void
    {
        $layout = $this->layout();
        $record = $this->record();
        DocumentIssuer::query()->delete();
        $this->assertTrue(DocumentPrinter::lacksIssuer($layout));
        $message = strval(exmtrans('document_layout.render.no_issuer'));

        $html = strval($this->get($record->getUrl())->assertStatus(200)->getContent());
        $this->assertStringContainsString('data-document-no-issuer="' . $layout->uuid . '"', $html);
        $this->assertStringContainsString('data-document-issuer-link="' . $layout->uuid . '"', $html);
        $this->assertStringContainsString('href="' . e(admin_url('document_issuer')) . '"', $html);
        $this->assertStringNotContainsString('data-document-preview="' . $layout->uuid . '"', $html);
        $this->assertStringNotContainsString('data-document-issue="' . $layout->uuid . '"', $html);

        // a script: JSON with the reason
        $this->get($this->url($record, $layout))->assertStatus(422)
            ->assertJson(['result' => false, 'reason' => 'no_issuer', 'message' => $message]);

        // the browser (the tab of the preview): a page with the reason and the way to the settings
        $this->flushHeaders();
        $response = $this->withHeaders(['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'])
            ->get($this->url($record, $layout))->assertStatus(422);
        $this->assertStringStartsWith('text/html', strval($response->headers->get('Content-Type')));
        $page = strval($response->getContent());
        $this->assertStringContainsString('id="document-preview-error" data-reason="no_issuer"', $page);
        $this->assertStringContainsString(e($message), $page);
        $this->assertStringContainsString('id="document-preview-error-issuer" href="' . e(admin_url('document_issuer')) . '"', $page);

        // no HTML asked for: the text, as before
        $this->flushHeaders();
        $response = $this->withHeaders(['Accept' => 'application/pdf'])->get($this->url($record, $layout))->assertStatus(422);
        $this->assertStringStartsWith('text/plain', strval($response->headers->get('Content-Type')));
        $this->assertSame($message, $response->getContent());

        // registered: the preview again
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        DocumentLayouts::saveIssuer(['name' => '株式会社サンプル', 'address' => '東京都']);
        $this->assertFalse(DocumentPrinter::lacksIssuer($layout));
        $this->get($this->url($record, $layout))->assertStatus(200);
        $html = strval($this->get($record->getUrl())->assertStatus(200)->getContent());
        $this->assertStringContainsString('data-document-preview="' . $layout->uuid . '"', $html);
        $this->assertStringNotContainsString('data-document-no-issuer=', $html);
    }

    /**
     * The refusal is for the person who asked, so it is in their language, not in the language of
     * the document (the PDF is drawn in the language of the document): a user of an English page
     * reads "no issuer" of a Japanese invoice in English, in the JSON, the page and the text.
     */
    public function testTheRefusalIsInTheLanguageOfThePerson(): void
    {
        $definition = $this->layout(false)->definitionArray();
        $definition['locale'] = 'ja';
        $layout = DocumentLayouts::activate(DocumentLayouts::saveDraft(['name' => '請求書 ja', 'button_label' => '請求書 ja', 'definition' => $definition]), \Exment::user());
        $record = $this->record();
        DocumentIssuer::query()->delete();
        $english = strval(trans('exment::exment.document_layout.render.no_issuer', [], 'en'));
        $japanese = strval(trans('exment::exment.document_layout.render.no_issuer', [], 'ja'));
        $this->assertNotSame($english, $japanese);

        $before = app()->getLocale();
        try {
            // the service: the message in the language of the caller, and the language is theirs after
            app()->setLocale('en');
            try {
                DocumentPrinter::pdf($layout, $record, true);
                $this->fail('not refused');
            } catch (DocumentRenderException $e) {
                $this->assertSame('no_issuer', $e->reason());
                $this->assertSame($english, $e->getMessage());
            }
            $this->assertSame('en', app()->getLocale());
            app()->setLocale('ja');
            try {
                DocumentPrinter::html($layout, $record, true);
                $this->fail('not refused');
            } catch (DocumentRenderException $e) {
                $this->assertSame($japanese, $e->getMessage());
            }

            // the pages of a user who chose English
            $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
            $user->setSettingValue(UserLocale::SETTING_KEY, 'en');
            UserLocale::clearCache();
            $this->asUser($user);

            $this->get($this->url($record, $layout))->assertStatus(422)
                ->assertJson(['result' => false, 'reason' => 'no_issuer', 'message' => $english]);

            $this->flushHeaders();
            $page = strval($this->withHeaders(['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'])
                ->get($this->url($record, $layout))->assertStatus(422)->getContent());
            $this->assertStringContainsString('<html lang="en">', $page);
            $this->assertStringContainsString(e($english), $page);
            $this->assertStringNotContainsString(e($japanese), $page);
            $this->assertStringContainsString(e(strval(trans('exment::exment.document_layout.render.error_title', [], 'en'))), $page);

            $this->flushHeaders();
            $response = $this->withHeaders(['Accept' => 'application/pdf'])->get($this->url($record, $layout))->assertStatus(422);
            $this->assertSame($english, $response->getContent());

            // issuing: the same
            $this->flushHeaders();
            $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
            $this->post($this->url($record, $layout, '/issue'))->assertStatus(422)
                ->assertJson(['result' => false, 'message' => $english]);
        } finally {
            if (isset($user)) {
                $user->forgetSettingValue(UserLocale::SETTING_KEY);
            }
            UserLocale::clearCache();
            app()->setLocale($before);
        }
    }

    /**
     * An issuer whose name is empty is as no issuer: the data page has the note in place of the
     * preview, and a preview opened anyway is refused with the same reason.
     */
    public function testAnIssuerWithoutANameIsAsNoIssuer(): void
    {
        $layout = $this->layout();
        $record = $this->record();
        $this->assertFalse(DocumentPrinter::lacksIssuer($layout));

        foreach (['', '  '] as $name) {
            DocumentIssuer::query()->update(['name' => $name]);
            $this->assertTrue(DocumentPrinter::lacksIssuer($layout));
            $html = strval($this->get($record->getUrl())->assertStatus(200)->getContent());
            $this->assertStringContainsString('data-document-no-issuer="' . $layout->uuid . '"', $html);
            $this->assertStringNotContainsString('data-document-preview="' . $layout->uuid . '"', $html);
            $this->assertStringNotContainsString('data-document-issue="' . $layout->uuid . '"', $html);
            $this->get($this->url($record, $layout))->assertStatus(422)->assertJson(['result' => false, 'reason' => 'no_issuer']);
            $this->post($this->url($record, $layout, '/issue'))->assertStatus(422)->assertJson(['result' => false]);
            $this->assertSame(0, DocumentIssue::query()->count());
        }

        // named again: the preview again
        DocumentIssuer::query()->update(['name' => '株式会社サンプル']);
        $this->assertFalse(DocumentPrinter::lacksIssuer($layout));
        $this->get($this->url($record, $layout))->assertStatus(200);
    }

    public function testAnIssuedDocumentIsKeptWithItsHash(): void
    {
        $layout = $this->layout();
        $record = $this->record();

        $this->post($this->url($record, $layout, '/issue'))->assertStatus(201)->assertJson(['result' => true]);
        $issue = DocumentIssue::query()->firstOrFail();
        $this->assertSame((int)$layout->id, $issue->document_layout_id);
        $this->assertSame((int)$record->id, $issue->custom_value_id);
        $this->assertSame("請求書_{$record->id}.pdf", $issue->file_name);
        $this->assertSame(1, $issue->pages);
        $this->assertSame((int)\Exment::getUserId(), $issue->issued_user_id);

        $file = $issue->file();
        $this->assertInstanceOf(ExmentFile::class, $file);
        $this->assertSame(FileType::CUSTOM_VALUE_DOCUMENT, (string)$file->file_type);
        $this->assertSame((string)$record->id, (string)$file->parent_id);
        $content = strval(Storage::disk(config('admin.upload.disk'))->get($file->path));
        $this->assertStringStartsWith('%PDF-', $content);
        $this->assertSame(hash('sha256', $content), $issue->sha256);
        $this->assertSame(strlen($content), $issue->size);
        $this->assertTrue(DocumentIssues::verify($issue));
        $this->assertCount(1, $this->attachments($record));

        // issued again: a new attachment and a new row, the first one kept
        $this->post($this->url($record, $layout, '/issue'))->assertStatus(201);
        $this->assertSame(2, DocumentIssue::query()->count());
        $this->assertCount(2, $this->attachments($record));
        $this->assertTrue(DocumentIssues::verify($issue));
        $this->assertCount(2, DocumentIssues::ofValue($record));

        // a copy changed is found; a file gone is "no file"
        Storage::disk(config('admin.upload.disk'))->put($file->path, $content . ' ');
        $this->assertFalse(DocumentIssues::verify($issue));
        Storage::disk(config('admin.upload.disk'))->delete($file->path);
        $this->assertNull(DocumentIssues::verify($issue));
    }

    public function testADraftIsAPreviewOnly(): void
    {
        $layout = $this->layout(false);
        $record = $this->record();
        // the administrator may change the table: the preview of a draft
        $this->get($this->url($record, $layout))->assertStatus(200);
        $this->post($this->url($record, $layout, '/issue'))->assertStatus(403)->assertJson(['result' => false]);
        $this->assertSame(0, DocumentIssue::query()->count());
        $this->assertCount(0, $this->attachments($record));
    }

    public function testARecordTheUserMayNotSeeIsRefused(): void
    {
        $layout = $this->layout();
        $record = $this->record();
        // a user without a role sees no record of the table
        $user = LoginUser::where('base_user_id', 10)->first();
        $this->assertInstanceOf(LoginUser::class, $user);
        $this->asUser($user);
        // refused by the permission of the data pages (403), or the record not found (404)
        $this->assertContains($this->get($this->url($record, $layout))->getStatusCode(), [403, 404]);
        $this->assertContains($this->post($this->url($record, $layout, '/issue'))->getStatusCode(), [403, 404]);
        $this->assertSame(0, DocumentIssue::query()->count());
    }

    public function testWrongLayoutsAndTheFeatureOff(): void
    {
        $layout = $this->layout();
        $record = $this->record();
        // a layout of another table, a layout not there
        $other = admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE, $record->id, 'document', $layout->uuid);
        $this->get($other)->assertStatus(404);
        $this->get(admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, $record->id, 'document', make_uuid()))->assertStatus(404);

        // a record in the trash is not issued
        $record->delete();
        try {
            DocumentIssues::issue($layout, $record);
            $this->fail('issued a record in the trash');
        } catch (DocumentRenderException $e) {
            $this->assertSame('denied_issue', $e->reason());
        }

        $record = $this->record();
        $this->turnOn(false);
        $this->get($this->url($record, $layout))->assertStatus(404);
        $this->post($this->url($record, $layout, '/issue'))->assertStatus(404);
        $this->assertSame(0, DocumentIssue::query()->count());
    }
}
