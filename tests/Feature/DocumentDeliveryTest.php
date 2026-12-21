<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentDelivery;
use Exceedone\Exment\Model\DocumentIssue;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentDeliveries;
use Exceedone\Exment\Services\Document\DocumentIssues;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Document\DocumentRenderException;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * Sending an issued document by mail (ISS02990, S5): the mail has a link, not the PDF, and the
 * summary of the document (to, from, its fields and its total); the link opens a page with the
 * document and its download, without signing in; its key is kept as a hash only, it ends and can
 * be stopped; each opening and download is written; the PDF given is the one issued. Refusals:
 * the feature off, a user who may not change the record, a bad address.
 * The database is rolled back; the files written are removed.
 */
class DocumentDeliveryTest extends FeatureTestBase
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
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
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

    protected function turnOn(bool $delivery = true, bool $layouts = true): void
    {
        Features::save([
            DocumentLayouts::FEATURE => ['enabled' => $layouts, 'role_groups' => null],
            DocumentDeliveries::FEATURE => ['enabled' => $delivery, 'role_groups' => null],
        ]);
        System::clearCache();
        Features::reset();
    }

    protected function record(): CustomValue
    {
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)?->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $parent);
        $parent->setValue(['text' => 'お客様株式会社', 'integer' => 1, 'date' => '2026-12-01']);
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

    protected function layout(): DocumentLayout
    {
        $child = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;
        $layout = DocumentLayouts::saveDraft(['name' => '請求書', 'button_label' => '請求書', 'definition' => [
            'schema' => 1,
            'table' => TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE,
            'font' => 'cid0jp',
            'file_name' => '請求書_{@value.id}',
            'blocks' => [
                ['type' => 'title', 'text' => '請求書'],
                ['type' => 'two_columns',
                    'left' => [['type' => 'addressee', 'name' => '@value.text', 'suffix' => '御中']],
                    'right' => [['type' => 'issuer', 'show' => ['name']], ['type' => 'fields', 'items' => [['label' => '請求日', 'value' => '@value.date', 'format' => 'date']]]]],
                ['type' => 'items', 'source' => "@loop.{$child}", 'columns' => [
                    ['label' => '品名', 'value' => '@row.text'],
                    ['label' => '金額', 'value' => '@row.integer', 'format' => 'yen', 'align' => 'right'],
                ]],
                ['type' => 'tax_summary', 'source' => "@loop.{$child}", 'amount' => '@row.integer', 'rate' => '@row.decimal'],
                ['type' => 'total', 'label' => 'ご請求金額', 'value' => '@tax.total_with_tax'],
            ],
        ]]);
        return DocumentLayouts::activate($layout, \Exment::user());
    }

    /**
     * @return array{0: CustomValue, 1: DocumentIssue}
     */
    protected function issued(): array
    {
        $record = $this->record();
        $issue = DocumentIssues::issue($this->layout(), $record);
        return [$record, $issue];
    }

    protected function base(CustomValue $record): string
    {
        return admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, $record->id, 'document_delivery');
    }

    public function testSendOpenAndDownload(): void
    {
        [$record, $issue] = $this->issued();

        // the page of the record's sendings, and the form
        $page = (string) $this->get($this->base($record))->assertOk()->getContent();
        $this->assertStringContainsString('id="document-delivery"', $page);
        $this->assertStringContainsString('data-document-issue="' . $issue->id . '"', $page);

        // sent: the key kept as a hash only, the summary as the document shows it
        $this->post($this->base($record) . '/' . $issue->id, ['to_email' => 'billing@customer.invalid', 'cc' => 'boss@customer.invalid, ', 'days' => 14])
            ->assertRedirect($this->base($record));
        /** @var DocumentDelivery $delivery */
        $delivery = DocumentDelivery::query()->where('document_issue_id', $issue->id)->firstOrFail();
        $this->assertSame('billing@customer.invalid', $delivery->to_email);
        $this->assertSame(['boss@customer.invalid'], $delivery->cc);
        $this->assertSame(64, strlen($delivery->token_hash));
        $this->assertSame('株式会社サンプル より請求書が届いています。', $delivery->subject);
        $this->assertSame('sent', $delivery->state());
        $rows = DocumentDeliveries::summaryRows($delivery);
        $this->assertSame(['送付先', 'お客様株式会社 御中'], [$rows[0]['label'], $rows[0]['value']]);
        $this->assertSame(['送付元', '株式会社サンプル'], [$rows[1]['label'], $rows[1]['value']]);
        $this->assertContains(['label' => '請求日', 'value' => '2026/12/01'], $rows);
        $this->assertContains(['label' => 'ご請求金額', 'value' => '¥4,340'], $rows);
        // one mail, to the address and its CC
        Notification::assertSentTimes(\Exceedone\Exment\Jobs\MailSendJob::class, 1);
        $this->assertTrue(getModelName(SystemTableName::MAIL_TEMPLATE)::withoutGlobalScopes()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::DOCUMENT_DELIVERY)->exists());
        // the mail and its summary (text): no PDF, the link and the rows
        $text = DocumentDeliveries::summaryText($delivery, false);
        $this->assertStringContainsString('ご請求金額：¥4,340', $text);
        $this->assertStringContainsString('<td', DocumentDeliveries::summaryText($delivery, true));

        // the link (made here the same way: the mailed one is not readable back)
        [$again, $token] = DocumentDeliveries::send($issue, 'billing@customer.invalid', null, [], null, 30, false);
        $this->assertSame(DocumentDeliveries::hash($token), $again->token_hash);
        $this->assertStringNotContainsString($token, (string) json_encode($again->toArray()));

        // opened by someone who does not sign in: the page, the PDF issued, the download
        auth()->guard('admin')->logout();
        $url = DocumentDeliveries::url($token);
        $receive = $this->get($url);
        $receive->assertOk();
        $this->assertSame('no-referrer', $receive->headers->get('Referrer-Policy'));
        $html = (string) $receive->getContent();
        $this->assertStringContainsString('id="document-receive"', $html);
        $this->assertStringContainsString('¥4,340', $html);
        // a fetch of the link (a scanner of mails) is not an opening; the page tells it
        $this->assertSame(0, intval($again->refresh()->open_count));
        $this->post($url . '/opened')->assertStatus(204);
        $pdf = $this->get($url . '/pdf')->assertOk();
        $this->assertStringStartsWith('inline;', strval($pdf->headers->get('Content-Disposition')));
        $this->assertSame($issue->sha256, hash('sha256', strval($pdf->getContent())));
        $download = $this->get($url . '/download')->assertOk();
        $this->assertStringStartsWith('attachment;', strval($download->headers->get('Content-Disposition')));
        $again->refresh();
        $this->assertSame('downloaded', $again->state());
        $this->assertSame(1, $again->open_count);
        $this->assertSame(1, $again->download_count);
        $this->assertSame(2, \DB::table(DocumentDeliveries::EVENTS_TABLE)->where('document_delivery_id', $again->id)->count());

        // a key not known, ended, stopped: nothing of the document
        $this->get(DocumentDeliveries::url(str_repeat('0', 40)))->assertNotFound();
        $again->expires_at = now()->subMinute();
        $again->save();
        $this->assertStringNotContainsString('¥4,340', (string) $this->get($url)->assertNotFound()->getContent());
        $again->expires_at = now()->addDay();
        $again->save();
        DocumentDeliveries::revoke($again);
        $this->get($url . '/download')->assertNotFound();
        $this->assertSame('revoked', $again->refresh()->state());
    }

    public function testTheMailAndThePageShowWhatWasIssued(): void
    {
        $record = $this->record();
        // a value with the marks of HTML ("<" and tags are taken out by Exment when it is saved)
        $record->setValue('text', 'A&B "Co" お客様');
        $record->save();
        $issue = DocumentIssues::issue($this->layout(), $record);
        $this->assertSame('A&B "Co" お客様 御中', $issue->summary['addressee'] ?? null);

        // the record changed after it was issued: the mail and the page show what the PDF shows
        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)->getValueModel($record->id);
        $record->setValue('text', '別の会社');
        $record->save();
        [$delivery, $token] = DocumentDeliveries::send($issue, 'billing@customer.invalid', null, [], null, 30, false);
        $this->assertSame('A&B "Co" お客様 御中', $delivery->to_name);
        $this->assertContains(['label' => '送付先', 'value' => 'A&B "Co" お客様 御中'], DocumentDeliveries::summaryRows($delivery));

        // an HTML mail: every value as text (escaped)
        $prms = DocumentDeliveries::mailParameters($delivery, $token, true);
        $this->assertSame('A&amp;B &quot;Co&quot; お客様 御中', $prms['document_to']);
        $this->assertStringContainsString('A&amp;B &quot;Co&quot;', $prms['document_summary']);
        $this->assertStringNotContainsString('A&B', $prms['document_summary']);
        $this->assertSame('株式会社サンプル', $prms['document_from_name']);
        // a text mail: as it is
        $this->assertSame('A&B "Co" お客様 御中', DocumentDeliveries::mailParameters($delivery, $token, false)['document_to']);
        // one honorific: the one of the document, else the one of the language of the mail
        $this->assertSame('株式会社サンプル商事 御中', DocumentDeliveries::addressee('株式会社サンプル商事 御中', 'ja'));
        $this->assertSame('山田 太郎 様', DocumentDeliveries::addressee('山田 太郎', 'ja'));
        $this->assertSame('山田 太郎 様', DocumentDeliveries::addressee('山田 太郎 様', 'ja'));
        $this->assertSame('김민수 님', DocumentDeliveries::addressee('김민수', 'ko'));
        $this->assertSame('Jane Doe', DocumentDeliveries::addressee('Jane Doe', 'en'));
        $this->assertSame('', DocumentDeliveries::addressee(' ', 'ja'));
        $this->assertStringNotContainsString('御中 様', strval(exmtrans('document_delivery.mail_body')) . DocumentDeliveries::addressee('X 御中', 'ja'));
        // the page: as text, and what was issued (not the record now)
        auth()->guard('admin')->logout();
        $page = (string) $this->get(DocumentDeliveries::url($token))->assertOk()->getContent();
        $this->assertStringContainsString('A&amp;B &quot;Co&quot;', $page);
        $this->assertStringNotContainsString('別の会社', $page);
    }

    public function testADocumentIssuedBeforeIsIssuedAgainAndTheCcHasALimit(): void
    {
        [, $issue] = $this->issued();
        try {
            DocumentDeliveries::send($issue, 'billing@customer.invalid', null, array_map(fn ($i) => "cc{$i}@customer.invalid", range(1, 11)), null, 30, false);
            $this->fail('11 addresses in CC');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('10', $e->getMessage());
        }
        // a document issued before its summary was kept: issued again first
        $issue->summary = null;
        $issue->save();
        try {
            DocumentDeliveries::send($issue->refresh(), 'billing@customer.invalid', null, [], null, 30, false);
            $this->fail('sent without the summary of its issue');
        } catch (DocumentRenderException $e) {
            $this->assertSame('issue_again', $e->reason());
        }
    }

    public function testAChangedFileIsNotGiven(): void
    {
        [, $issue] = $this->issued();
        [, $token] = DocumentDeliveries::send($issue, 'billing@customer.invalid', null, [], null, 30, false);
        $file = $issue->file();
        $this->assertNotNull($file);
        Storage::disk(config('admin.upload.disk'))->put($file->path, '%PDF-1.4 changed');
        auth()->guard('admin')->logout();
        $this->get(DocumentDeliveries::url($token) . '/download')->assertNotFound();
    }

    public function testRefusals(): void
    {
        [$record, $issue] = $this->issued();
        // a bad address
        try {
            DocumentDeliveries::send($issue, 'not-an-address', null, [], null, 30, false);
            $this->fail('sent to a bad address');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('not-an-address', $e->getMessage());
        }
        // a user who may not change the record
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        try {
            DocumentDeliveries::send($issue, 'billing@customer.invalid', null, [], null, 30, false);
            $this->fail('sent by a user who may not change the record');
        } catch (DocumentRenderException $e) {
            $this->assertNotSame('', $e->reason());
        }
        // the list of the sendings (addresses, openings): not for who may not send
        $listed = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get($this->base($record));
        $this->assertContains($listed->getStatusCode(), [403, 404]);
        $this->flushHeaders();
        // the feature off: no sending, no page, no link
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        [, $token] = DocumentDeliveries::send($issue, 'billing@customer.invalid', null, [], null, 30, false);
        $this->turnOn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get($this->base($record))->assertNotFound();
        $this->flushHeaders();
        $this->get(DocumentDeliveries::url($token))->assertNotFound();
        $this->assertSame(0, DocumentDelivery::query()->where('first_opened_at', '!=', null)->count());
        Notification::assertSentTimes(\Exceedone\Exment\Jobs\MailSendJob::class, 0);
    }
}
