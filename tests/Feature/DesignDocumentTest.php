<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DesignDocument;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The design document of the site (ISS02953): what it holds, that no secret is written (the
 * passwords, keys, tokens and webhook addresses of the settings, the default value of an
 * encrypted column, Exment's API keys), and who may make it.
 */
class DesignDocumentTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        // a design document made is kept (PR 3): in a disk of the test, not the machine's
        \Illuminate\Support\Facades\Storage::fake(\Exceedone\Exment\Model\Define::DISKNAME_ADMIN);
        config(['exment.features_locked' => '']);
    }

    protected function turn(bool $on): void
    {
        Features::save([DesignDocument::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function admin(): LoginUser
    {
        return LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    public function testTheDocumentHoldsTheTablesColumnsAndTheParts(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $this->assertNotNull($table);
        $markdown = DesignDocument::markdown([$table->table_name], null, 'tester');
        $this->assertStringContainsString('`' . $table->table_name . '`', $markdown);
        $column = $table->custom_columns()->first();
        $this->assertStringContainsString('`' . $column->column_name . '`', $markdown);
        foreach (DesignDocument::SECTIONS as $section) {
            $this->assertStringContainsString('## ' . exmtrans('design_document.sections.' . $section), $markdown, $section);
        }
        $this->assertStringContainsString('tester', $markdown);
        // only the parts asked for (the tables always)
        $only = DesignDocument::markdown([$table->table_name], ['tables', 'menu']);
        $this->assertStringContainsString('## ' . exmtrans('design_document.sections.menu'), $only);
        $this->assertStringNotContainsString('## ' . exmtrans('design_document.sections.plugins'), $only);
        // one table only: another table is not in it
        $other = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $this->assertStringNotContainsString('`' . $other->table_name . '`)', $only);
    }

    public function testTheSecretsOfTheSettingsAreMasked(): void
    {
        $masked = DesignDocument::mask([
            'smtp_password' => 'p@ss-1',
            'client_secret' => 'cs-2',
            'access_token' => 'tok-3',
            'api_key' => 'key-4',
            'webhook_url' => 'https://example.invalid/anything',
            'nested' => ['private_key' => 'pk-5', 'name' => 'kept'],
            'target' => 'https://hooks.slack.com/services/T000/B000/XXXX',
            'teams' => 'https://prod-01.japaneast.logic.azure.com/workflows/abc/triggers/manual',
            'plain' => 'exk_abcdefghijklmnop',
            'subject' => 'kept too',
        ]);
        foreach (['smtp_password', 'client_secret', 'access_token', 'api_key', 'webhook_url', 'target', 'teams', 'plain'] as $key) {
            $this->assertSame(DesignDocument::MASKED, $masked[$key], $key);
        }
        $this->assertSame(DesignDocument::MASKED, $masked['nested']['private_key']);
        $this->assertSame('kept', $masked['nested']['name']);
        $this->assertSame('kept too', $masked['subject']);

        // a notice with a webhook address and a token in its settings
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $notify = new Notify();
        $notify->notify_view_name = 'design doc notice';
        $notify->target_id = $table->id;
        $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $notify->mail_template_id = 6;
        $notify->active_flg = 1;
        $notify->trigger_settings = [];
        $notify->action_settings = [[
            'notify_action' => 'webhook',
            'webhook_url' => 'https://example.invalid/hooks/SECRET-HOOK-1',
            'token' => 'SECRET-TOKEN-2',
            'mention_here' => '0',
        ]];
        $notify->save();
        // an encrypted column with a default value
        $column = $table->custom_columns()->where('column_type', 'text')->first();
        $this->assertNotNull($column);
        $column->setOption('encrypted', true);
        $column->setOption('default', 'SECRET-DEFAULT-3');
        $column->save();
        System::clearCache();
        $column = CustomColumn::getEloquent($column->id);

        $markdown = DesignDocument::markdown([$table->table_name]);
        $this->assertStringContainsString('design doc notice', $markdown);
        foreach (['SECRET-HOOK-1', 'SECRET-TOKEN-2', 'SECRET-DEFAULT-3'] as $secret) {
            $this->assertStringNotContainsString($secret, $markdown, $secret);
        }
        $this->assertStringContainsString(DesignDocument::MASKED, $markdown);
        $this->assertStringContainsString(exmtrans('design_document.encrypted'), $markdown);
    }

    public function testOnlyTheSystemAdministratorsWhileTheFeatureIsOn(): void
    {
        // as ajax: the page of a denied request ends the process otherwise (exit), and the test with it
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        // off: the page is not there
        $this->turn(false);
        $this->be($this->admin());
        System::clearRequestSession();
        $this->assertNotSame(200, $this->get(admin_url('design_document'))->getStatusCode());

        $this->turn(true);
        // a user who is not a system administrator
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        System::clearRequestSession();
        $this->assertSame(403, $this->get(admin_url('design_document'))->getStatusCode());
        $this->assertSame(403, $this->post(admin_url('design_document/download'), ['scope' => 'all'])->getStatusCode());

        // a system administrator: the page, the download, the operation log
        $this->withHeaders(['X-Requested-With' => '', 'Accept' => 'text/html']);
        $this->be($this->admin());
        System::clearRequestSession();
        $this->get(admin_url('design_document'))->assertOk()->assertSee(exmtrans('design_document.download_button'));
        $response = $this->post(admin_url('design_document/download'), ['scope' => 'tables', 'tables' => [TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL], 'sections' => ['views']]);
        $response->assertOk();
        $this->assertStringContainsString('attachment; filename="design-document-', strval($response->headers->get('Content-Disposition')));
        $body = strval($response->getContent());
        $this->assertStringContainsString('`' . TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL . '`', $body);
        $this->assertStringContainsString('## ' . exmtrans('design_document.sections.views'), $body);
        $this->assertTrue(\ExmentAdminCore\Admin\Auth\Database\OperationLog::query()->where('path', 'design_document')->exists(), 'the operation log keeps it');
        // "chosen tables" with none chosen: back with a message
        $this->post(admin_url('design_document/download'), ['scope' => 'tables'])->assertRedirect();
    }

    public function testTheCommandWritesAFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'dd') ?: sys_get_temp_dir() . '/dd-test.md';
        try {
            $command = $this->artisan('exment:design-doc', ['--tables' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, '--sections' => 'tables', '--output' => $file]);
            $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
            $command->assertExitCode(0)->run();
            $text = strval(file_get_contents($file));
            $this->assertStringContainsString('`' . TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL . '`', $text);
            $command = $this->artisan('exment:design-doc', ['--sections' => 'nothing']);
            $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
            $command->assertExitCode(1)->run();
        } finally {
            @unlink($file);
        }
    }

    /**
     * The Excel book (ISS02953, PR 2): a sheet per part and per table, the secrets masked in every
     * cell, a value that begins with "=" kept as text (not a formula).
     */
    public function testTheExcelBookHasTheSheetsAndNoSecretNorFormula(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $notify = new Notify();
        $notify->notify_view_name = 'design doc notice xlsx';
        $notify->target_id = $table->id;
        $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $notify->mail_template_id = 6;
        $notify->active_flg = 1;
        $notify->trigger_settings = [];
        $notify->action_settings = [['notify_action' => 'webhook', 'webhook_url' => 'https://example.invalid/hooks/XLSX-HOOK-1', 'password' => 'XLSX-PASS-2']];
        $notify->save();
        $column = $table->custom_columns()->where('column_type', 'text')->first();
        $column->column_view_name = '=HYPERLINK("https://example.invalid","x")';
        $column->setOption('encrypted', true);
        $column->setOption('default', 'XLSX-DEFAULT-3');
        $column->save();
        System::clearCache();

        $path = \Exceedone\Exment\Services\DesignDocumentSheets::xlsx([$table->table_name], null, 'tester');
        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $names = $book->getSheetNames();
            foreach ([exmtrans('design_document.sheet_cover'), exmtrans('design_document.sections.tables'), exmtrans('design_document.relations'), exmtrans('design_document.sections.views'), exmtrans('design_document.sections.role_groups')] as $name) {
                $this->assertContains($name, $names, $name);
            }
            $this->assertContains(mb_substr(strval($table->table_view_name), 0, 31), $names, 'a sheet for the table');
            $all = '';
            $formula = false;
            $kept = false;
            foreach ($book->getAllSheets() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    foreach ($row->getCellIterator() as $cell) {
                        $value = strval($cell->getValue());
                        $all .= $value . "\n";
                        if ($cell->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA) {
                            $formula = true;
                        }
                        if ($value === '=HYPERLINK("https://example.invalid","x")') {
                            $kept = true;
                        }
                    }
                }
            }
            $this->assertFalse($formula, 'no cell is a formula');
            $this->assertTrue($kept, 'the value beginning with = is kept as text');
            $this->assertStringContainsString('design doc notice xlsx', $all);
            foreach (['XLSX-HOOK-1', 'XLSX-PASS-2', 'XLSX-DEFAULT-3'] as $secret) {
                $this->assertStringNotContainsString($secret, $all, $secret);
            }
        } finally {
            @unlink($path);
        }

        // the page gives the book; the command needs --output for it
        $this->turn(true);
        $this->be($this->admin());
        System::clearRequestSession();
        $response = $this->post(admin_url('design_document/download'), ['scope' => 'tables', 'tables' => [$table->table_name], 'format' => 'xlsx']);
        $response->assertOk();
        $this->assertStringContainsString('.xlsx', strval($response->headers->get('Content-Disposition')));
        $command = $this->artisan('exment:design-doc', ['--format' => 'xlsx']);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
        $command->assertExitCode(1)->run();
    }
}
