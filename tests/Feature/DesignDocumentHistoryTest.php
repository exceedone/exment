<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DesignDocument;
use Exceedone\Exment\Services\DesignDocumentHistory;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;

/**
 * The design documents kept and what changed between two (ISS02953, PR 3): a file kept holds no
 * secret, the newest 20 and none older than 365 days are kept, the changes are found by the keys
 * (table_name, column_name, suuid), the page compares as Markdown and Excel, and the night keeps
 * one only while its feature is on.
 */
class DesignDocumentHistoryTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(Define::DISKNAME_ADMIN);
        config(['exment.features_locked' => '']);
    }

    protected function turn(bool $on, bool $nightly = false): void
    {
        Features::save([
            DesignDocument::FEATURE => ['enabled' => $on, 'role_groups' => null],
            DesignDocumentHistory::FEATURE_NIGHTLY => ['enabled' => $nightly, 'role_groups' => null],
        ]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function notice(CustomTable $table, string $name): Notify
    {
        $notify = new Notify();
        $notify->notify_view_name = $name;
        $notify->target_id = $table->id;
        $notify->notify_trigger = NotifyTrigger::CREATE_UPDATE_DATA;
        $notify->mail_template_id = 6;
        $notify->active_flg = 1;
        $notify->trigger_settings = [];
        $notify->action_settings = [['notify_action' => 'webhook', 'webhook_url' => 'https://example.invalid/hooks/KEPT-HOOK-1', 'password' => 'KEPT-PASS-2']];
        $notify->save();
        System::clearCache();
        return $notify;
    }

    public function testAFileKeptHoldsNoSecret(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->notice($table, 'kept notice');
        $column = $table->custom_columns()->where('column_type', 'text')->first();
        $column->setOption('encrypted', true);
        $column->setOption('default', 'KEPT-DEFAULT-3');
        $column->save();
        System::clearCache();

        $name = DesignDocumentHistory::keep('tester');
        $this->assertTrue(DesignDocumentHistory::validName($name));
        $raw = strval(Storage::disk(Define::DISKNAME_ADMIN)->get(DesignDocumentHistory::DIR . '/' . $name));
        $this->assertStringContainsString('kept notice', $raw);
        $this->assertStringContainsString($table->table_name . '.' . $column->column_name, $raw, 'a column by table_name and column_name');
        foreach (['KEPT-HOOK-1', 'KEPT-PASS-2', 'KEPT-DEFAULT-3'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw, $secret);
        }
        $this->assertSame('tester', DesignDocumentHistory::list()[0]['by']);
    }

    public function testTheChangesAreFoundByTheirKeys(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $before = DesignDocumentHistory::snapshot('a');

        $notify = $this->notice($table, 'new notice');
        $column = $table->custom_columns()->where('column_name', 'integer')->first();
        $this->assertNotNull($column);
        $column->column_view_name = 'integer renamed';
        $column->setOption('required', true);
        $column->save();
        System::clearCache();
        $after = DesignDocumentHistory::snapshot('b');

        $diff = DesignDocumentHistory::diff($before, $after);
        $added = collect($diff['notifies'])->where('change', 'added')->pluck('after')->implode(' ');
        $this->assertStringContainsString('new notice', $added);
        $this->assertStringNotContainsString('KEPT-HOOK-1', $added, 'no secret in the changes either');
        $changed = collect($diff['columns'])->where('change', 'changed')->where('key', $table->table_name . '.integer');
        $this->assertSame(['integer renamed'], $changed->where('field', 'view_name')->pluck('after')->values()->all());
        $this->assertSame(['✓'], $changed->where('field', 'required')->pluck('after')->values()->all());
        $this->assertSame([], $diff['plugins'], 'nothing changed there');

        // removed
        $notify->delete();
        System::clearCache();
        $diff = DesignDocumentHistory::diff($after, DesignDocumentHistory::snapshot('c'));
        $this->assertCount(1, collect($diff['notifies'])->where('change', 'removed'));

        // the Markdown and the Excel of it
        $markdown = DesignDocumentHistory::diffMarkdown($before, $after);
        $this->assertStringContainsString('integer renamed', $markdown);
        $this->assertStringContainsString(exmtrans('design_document.diff_changes.added'), $markdown);
        $path = DesignDocumentHistory::diffXlsx($before, $after);
        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $this->assertContains(exmtrans('design_document.diff_parts.columns'), $book->getSheetNames());
        } finally {
            @unlink($path);
        }
        $this->assertStringContainsString(exmtrans('design_document.diff_none'), DesignDocumentHistory::diffMarkdown($after, $after));
    }

    public function testTheNewest20AndNoneOlderThan365Days(): void
    {
        $disk = Storage::disk(Define::DISKNAME_ADMIN);
        $old = now()->subDays(400)->format('Ymd-His') . '-00000000.json';
        $disk->put(DesignDocumentHistory::DIR . '/' . $old, '{}');
        for ($i = 0; $i < 22; $i++) {
            $disk->put(DesignDocumentHistory::DIR . '/' . now()->subMinutes($i + 1)->format('Ymd-His') . '-' . sprintf('%08x', $i) . '.json', '{}');
        }
        $disk->put(DesignDocumentHistory::DIR . '/not-ours.json', '{}');
        DesignDocumentHistory::prune();
        $names = DesignDocumentHistory::names();
        $this->assertCount(20, $names);
        $this->assertNotContains($old, $names);
        $this->assertTrue($disk->exists(DesignDocumentHistory::DIR . '/not-ours.json'), 'a file not of ours is left alone');
        // a name that is not one of ours is never read
        $this->assertNull(DesignDocumentHistory::load('../not-ours.json'));
        $this->assertNull(DesignDocumentHistory::load('not-ours.json'));
    }

    public function testThePageKeepsAndComparesAndTheNightKeepsOnlyWhenOn(): void
    {
        $this->turn(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $this->post(admin_url('design_document/download'), ['scope' => 'all'])->assertOk();
        $names = DesignDocumentHistory::names();
        $this->assertCount(1, $names, 'kept when it is made');
        $this->get(admin_url('design_document'))->assertOk()->assertSee(exmtrans('design_document.compare_button'));

        $md = $this->post(admin_url('design_document/compare'), ['before' => $names[0], 'after' => 'now']);
        $md->assertOk();
        $this->assertStringContainsString('design-document-changes-', strval($md->headers->get('Content-Disposition')));
        $xlsx = $this->post(admin_url('design_document/compare'), ['before' => $names[0], 'format' => 'xlsx']);
        $xlsx->assertOk();
        $this->assertStringContainsString('.xlsx', strval($xlsx->headers->get('Content-Disposition')));
        $this->post(admin_url('design_document/compare'), ['before' => '../etc.json'])->assertRedirect();

        // the night: nothing while its feature is off, one file when it is on
        $command = $this->artisan('exment:design-doc', ['--keep' => true]);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
        $command->assertExitCode(0)->run();
        $this->assertCount(1, DesignDocumentHistory::names());
        $this->turn(true, true);
        $command = $this->artisan('exment:design-doc', ['--keep' => true]);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
        $command->assertExitCode(0)->run();
        $this->assertCount(2, DesignDocumentHistory::names());
    }
}
