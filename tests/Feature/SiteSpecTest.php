<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\SiteSpec\MarkdownWriter;
use Exceedone\Exment\Services\SiteSpec\SiteSpec;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The design document of the site (SiteSpec): what the site is made of, by parts; no secret in it
 * (a password set is "set", a webhook keeps its host only); Markdown and Excel downloads for the
 * system administrators; off at first.
 */
class SiteSpecTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->turn(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->withoutMiddleware(\Exceedone\Exment\Middleware\VerifyCsrfToken::class);
    }

    protected function tearDown(): void
    {
        $this->turn(false);
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([Features::SITE_SPEC => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    public function testThePartsOfTheSite(): void
    {
        $spec = SiteSpec::build();
        $this->assertSame(SiteSpec::SECTIONS, array_keys($spec['sections']));
        foreach ($spec['sections'] as $section => $data) {
            $this->assertFalse(is_array($data) && !empty($data['error']), "$section could be read");
        }
        $tables = array_column($spec['sections']['tables'], null, 'name');
        $this->assertArrayHasKey(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, $tables);
        $this->assertNotEmpty($tables[TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL]['columns']);
        $this->assertArrayNotHasKey('user', $tables, 'not the system tables');
        $this->assertNotEmpty($spec['sections']['permissions']);

        // only the tables asked for
        $one = SiteSpec::build([TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL], ['tables', 'views']);
        $this->assertSame(['tables', 'views'], array_keys($one['sections']));
        $this->assertSame([TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL], array_column($one['sections']['tables'], 'name'));
    }

    public function testNoSecretIsInIt(): void
    {
        System::system_mail_password('SPEC-SECRET-PASSWORD');
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $notify = new Notify();
        $notify->notify_view_name = 'SPEC-NOTIFY';
        $notify->notify_trigger = '3';
        $notify->target_id = $table->id;
        $notify->active_flg = 1;
        $notify->action_settings = [['notify_action' => '7', 'webhook_url' => 'https://hooks.example.com/services/SPEC-SECRET-PATH']];
        $notify->save();
        System::clearCache();

        $markdown = MarkdownWriter::write(SiteSpec::build());
        $this->assertStringNotContainsString('SPEC-SECRET-PASSWORD', $markdown);
        $this->assertStringNotContainsString('SPEC-SECRET-PATH', $markdown);
        $this->assertStringContainsString('hooks.example.com', $markdown, 'the host of the webhook');
        $this->assertStringContainsString('SPEC-NOTIFY', $markdown);
        $this->assertMatchesRegularExpression('/system_mail_password`[^\n]*' . preg_quote(exmtrans('site_spec.set'), '/') . '/u', $markdown, 'a password set is "set"');
        $this->assertTrue(SiteSpec::isSecretSetting('system_lineworks_private_key', []));
        $this->assertFalse(SiteSpec::isSecretSetting('site_name', []));
    }

    public function testTheWebhooksOfTheAutomationsKeepTheirHostOnly(): void
    {
        $before = System::automation_webhooks();
        try {
            System::automation_webhooks([
                'spec_hook' => ['url' => 'https://hooks.example.net/services/SPEC-HOOK-PATH?sig=SPEC-HOOK-QUERY', 'secret' => 'SPEC-HOOK-STORED-VALUE'],
            ]);
            System::clearCache();

            $settings = array_column(SiteSpec::build(null, ['settings'])['sections']['settings'], null, 'name');
            $this->assertArrayHasKey('automation_webhooks', $settings);
            $this->assertSame('spec_hook (hooks.example.net)', $settings['automation_webhooks']['value']);

            $markdown = MarkdownWriter::write(SiteSpec::build());
            $this->assertStringContainsString('hooks.example.net', $markdown);
            $this->assertStringNotContainsString('SPEC-HOOK-PATH', $markdown);
            $this->assertStringNotContainsString('SPEC-HOOK-QUERY', $markdown);
            $this->assertStringNotContainsString('SPEC-HOOK-STORED-VALUE', $markdown);
        } finally {
            System::automation_webhooks($before);
            System::clearCache();
        }
    }

    public function testTheDownloads(): void
    {
        $this->get(admin_url('site_spec'))->assertOk()->assertSee('id="site-spec-form"', false);

        $markdown = $this->post(admin_url('site_spec/download'), ['format' => 'md', 'scope' => 'all'])->assertOk();
        $this->assertStringContainsString('text/markdown', strval($markdown->headers->get('Content-Type')));
        $this->assertStringContainsString('no-store', strval($markdown->headers->get('Cache-Control')), 'not kept by a browser or a proxy');
        $this->assertStringContainsString('`' . TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL . '`', $markdown->getContent() ?: '');
        $this->assertStringContainsString('```mermaid', $markdown->getContent() ?: '');

        $excel = $this->post(admin_url('site_spec/download'), ['format' => 'xlsx', 'scope' => 'tables', 'tables' => [TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL]])->assertOk();
        $this->assertStringContainsString('.xlsx', strval($excel->headers->get('Content-Disposition')));
        $this->assertStringContainsString('no-store', strval($excel->headers->get('Cache-Control')));
        $base = $excel->baseResponse;
        $this->assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $base);
        $file = $base->getFile();
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($file->getPathname());
        $this->assertContains(exmtrans('site_spec.sections.tables'), $book->getSheetNames());

        // PDF: the same rows as Excel, to print
        $pdf = $this->post(admin_url('site_spec/download'), ['format' => 'pdf', 'scope' => 'tables', 'tables' => [TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL]])->assertOk();
        $this->assertSame('application/pdf', strval($pdf->headers->get('Content-Type')));
        $this->assertStringContainsString('no-store', strval($pdf->headers->get('Cache-Control')));
        $this->assertStringStartsWith('%PDF', $pdf->getContent() ?: '');
    }

    public function testOffAtFirstAndOnlyForTheSystemAdministrators(): void
    {
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        System::clearRequestSession();
        $this->get(admin_url('site_spec'))->assertForbidden();
        $this->post(admin_url('site_spec/download'), ['format' => 'md'])->assertForbidden();

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->turn(false);
        $this->get(admin_url('site_spec'))->assertNotFound();
    }
}
