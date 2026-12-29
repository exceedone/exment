<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Report\DataSource;
use Exceedone\Exment\Services\Report\Layout;
use Exceedone\Exment\Services\Report\Printer;
use Exceedone\Exment\Services\Report\Reports;
use Exceedone\Exment\Services\Report\ReportTasks;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

class ReportDesignerTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private string $url;
    private int $table;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Features::reset();
        config(['exment.features_locked' => '']);
        Features::save([Reports::FEATURE => ['enabled' => true]]);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->url = admin_url(Reports::FEATURE);
        $this->table = (int)CustomTable::getEloquent('parent_table')->id;
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
    }

    protected function tearDown(): void
    {
        Features::reset();
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function layout(): array
    {
        return ['version' => 1, 'table' => $this->table, 'width' => 210, 'height' => 297, 'margin' => 10,
            'heights' => ['detail' => 100, 'footer' => 10], 'items' => [
                ['id' => 'f1', 'band' => 'detail', 'type' => 'field', 'field' => 'id', 'x' => 0, 'y' => 0, 'w' => 30, 'h' => 10],
                ['id' => 'f2', 'band' => 'footer', 'type' => 'page', 'x' => 0, 'y' => 0, 'w' => 30, 'h' => 10],
            ]];
    }

    public function testDraftAndPublicationAreSeparate(): void
    {
        $this->get($this->url)->assertOk()->assertSee('rd-stage');
        $payload = ['table' => $this->table, 'name' => 'First', 'definition' => $this->layout()];
        $id = $this->postJson($this->url, ['action' => 'save'] + $payload)->assertOk()->json('id');
        $key = ['id' => $id, 'table' => $this->table, 'revision' => 1];
        $this->postJson($this->url, ['action' => 'print'] + $key)->assertNotFound();
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        $this->postJson($this->url, ['action' => 'save', 'name' => 'Second'] + $key + $payload)->assertOk();
        $this->postJson($this->url, ['action' => 'save'] + $key + $payload)->assertConflict();
        $this->postJson($this->url, ['action' => 'open'] + $key)->assertOk()->assertJsonCount(2, 'versions');
        $response = $this->postJson($this->url, ['action' => 'print', 'ids' => [1, 2, 3]] + $key)->assertOk();
        $bytes = $response->getContent();
        $this->assertIsString($bytes);
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertDatabaseHas('report_outputs', ['report_id' => $id, 'revision' => 1, 'pages' => 2, 'sha256' => hash('sha256', $bytes)]);
        $this->postJson($this->url, ['action' => 'zip', 'ids' => [1, 2]] + $key)->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->postJson($this->url, ['action' => 'delete', 'revision' => 2] + $key)->assertOk();
        $this->assertDatabaseMissing('report_revisions', ['report_id' => $id]);
    }

    public function testSubreportChecksItsOwnPublicationAndRejectsCycles(): void
    {
        $payload = ['table' => $this->table, 'name' => 'Child', 'definition' => $this->layout()];
        $child = $this->postJson($this->url, ['action' => 'save'] + $payload)->assertOk()->json('id');
        $childKey = ['id' => $child, 'table' => $this->table, 'revision' => 1];
        $parent = $payload;
        $parent['name'] = 'Parent';
        $parent['definition']['items'][0] = ['id' => 'f1', 'band' => 'detail', 'type' => 'subreport', 'x' => 0, 'y' => 0, 'w' => 180, 'h' => 100, 'report' => $child, 'keys' => [['id', 'id']]];
        $this->postJson($this->url, ['action' => 'save'] + $parent)->assertStatus(422);
        $this->postJson($this->url, ['action' => 'publish'] + $childKey)->assertOk();
        $id = $this->postJson($this->url, ['action' => 'save'] + $parent)->assertOk()->json('id');
        $key = ['id' => $id, 'table' => $this->table, 'revision' => 1];
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        $this->postJson($this->url, ['action' => 'print', 'ids' => [1]] + $key)->assertOk();
        $parent['definition']['items'][0]['report'] = $id;
        $this->postJson($this->url, ['action' => 'save'] + $childKey + $parent)->assertStatus(422);
        $this->postJson($this->url, ['action' => 'unpublish'] + $childKey)->assertOk();
        $this->postJson($this->url, ['action' => 'print', 'ids' => [1]] + $key)->assertStatus(422);
    }

    public function testFeatureCanBeTurnedOff(): void
    {
        Features::save([Reports::FEATURE => ['enabled' => false]]);
        $this->assertFalse(Reports::available(CustomTable::getEloquent('parent_table')));
        $this->assertContains($this->get($this->url)->getStatusCode(), [403, 404]);
        $response = $this->postJson($this->url, ['action' => 'preview', 'definition' => $this->layout(), 'table' => $this->table]);
        $this->assertContains($response->getStatusCode(), [403, 404]);
    }

    public function testScheduledFilesArePrivateAndExpire(): void
    {
        $payload = ['table' => $this->table, 'name' => 'Scheduled', 'definition' => $this->layout()];
        $id = $this->postJson($this->url, ['action' => 'save'] + $payload)->assertOk()->json('id');
        $key = ['id' => $id, 'table' => $this->table, 'revision' => 1];
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        $task = $this->postJson($this->url, ['action' => 'schedule', 'frequency' => 'once', 'ids' => [1]] + $key)->assertOk()->json('tasks.0.id');
        $this->postJson($this->url, ['action' => 'unpublish'] + $key)->assertOk();
        $this->assertFalse(ReportTasks::run());
        $this->assertDatabaseHas('report_tasks', ['id' => $task, 'state' => 'failed']);
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        $this->postJson($this->url, ['action' => 'retry', 'task' => $task] + $key)->assertOk();
        $this->assertTrue(ReportTasks::run());
        $this->assertDatabaseHas('report_tasks', ['id' => $task, 'state' => 'done']);
        $file = storage_path('app/private/report_tasks/'.DB::table('report_tasks')->where('id', $task)->value('artifact'));
        try {
            $this->assertFileExists($file);
            $this->assertStringNotContainsString('%PDF-', (string)file_get_contents($file));
            $this->assertStringStartsWith('%PDF-', ReportTasks::download($task));
            $this->postJson($this->url, ['action' => 'unpublish'] + $key)->assertOk();
            $this->postJson($this->url, ['action' => 'fetch', 'task' => $task] + $key)->assertNotFound();
            $this->travel(25)->hours();
            $this->assertTrue(ReportTasks::run());
            $this->assertFileDoesNotExist($file);
        } finally {
            $this->travelBack();
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testCompoundMatchAndIndependentTotals(): void
    {
        $source = (new DataSource())->withMatches(['m1' => ['name' => 'two keys', 'from' => $this->table, 'to' => $this->table,
            'mode' => 'all', 'keys' => [['id', 'id'], ['created_at', 'created_at']]]]);
        $rows = $source->rows($this->table, [2, 1], ['id', 'm1.id'], 'm1');
        $this->assertSame(['2', '1'], array_column($rows, 'm1.id'));
        $lines = [
            ['_path' => ['' => 1, 'd1' => 1], 'd2.amount' => [2, 3, 4], 'd1.qty' => 10],
            ['_path' => ['' => 1, 'd1' => 2], 'd2.amount' => [2, 3, 4], 'd1.qty' => 10],
        ];
        $total = new \Exceedone\Exment\Services\Report\Formula('GROUPSUM([d1.qty])-GROUPSUM([d2.amount])');
        $this->assertSame('11', $total->calculate([], ['GROUPSUM' => $lines]));
    }

    public function testWorkflowActionsScheduleTheMatchingReports(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $table = CustomTable::getEloquent('workflow1');
        $this->table = (int)$table->id;
        $reports = [];
        foreach (['action9', 'action10', 'action11', 'completed'] as $event) {
            $draft = ['action' => 'save', 'name' => $event, 'table' => $this->table, 'definition' => ['event' => $event] + $this->layout()];
            $id = $this->postJson($this->url, $draft)->assertOk()->json('id');
            $reports[] = $id;
            $this->postJson($this->url, ['action' => 'publish', 'id' => $id, 'revision' => 1, 'table' => $this->table])->assertOk();
        }
        foreach ([9, 10, 11] as $index => $action) {
            $record = $table->getValueModel(61);
            $this->assertInstanceOf(\Exceedone\Exment\Model\CustomValue::class, $record);
            \Exceedone\Exment\Model\WorkflowAction::findOrFail($action)->executeAction($record);
            $this->assertDatabaseHas('report_tasks', ['report_id' => $reports[$index], 'state' => 'waiting']);
            $this->assertSame($index === 2 ? 4 : $index + 1, DB::table('report_tasks')->whereIn('report_id', $reports)->count());
        }
    }

    public function testSavingARecordSchedulesOnlyThePublishedVersion(): void
    {
        $draft = ['action' => 'save', 'name' => 'Saved', 'table' => $this->table, 'definition' => ['event' => 'saved'] + $this->layout()];
        $id = $this->postJson($this->url, $draft)->assertOk()->json('id');
        $key = ['id' => $id, 'table' => $this->table, 'revision' => 1];
        $record = CustomTable::getEloquent('parent_table')->getValueQuery()->findOrFail(1);
        $record->save();
        $this->assertDatabaseMissing('report_tasks', ['report_id' => $id]);
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        $record->refresh();
        $record->updated_at = now()->addMinute();
        $record->save();
        $this->assertDatabaseHas('report_tasks', ['report_id' => $id, 'revision' => 1, 'mail' => false, 'state' => 'waiting']);
        $this->assertTrue(ReportTasks::run());
        $this->assertDatabaseHas('report_tasks', ['report_id' => $id, 'state' => 'done']);
        $this->travel(2)->days();
        ReportTasks::run();
        $this->travelBack();
    }

    public function testOutputPromptsOnlyOverrideTheNamedFilters(): void
    {
        $design = $this->layout();
        $design['filters'] = [
            ['field' => 'id', 'op' => '>=', 'value' => '2'],
            ['field' => 'id', 'op' => '<=', 'prompt' => 'Last order'],
        ];
        $design['groups'] = ['id'];
        $draft = ['action' => 'save', 'name' => 'Orders', 'table' => $this->table, 'definition' => $design];
        $id = $this->postJson($this->url, $draft)->assertOk()->json('id');
        $key = ['id' => $id, 'table' => $this->table, 'revision' => 1];
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        $this->postJson($this->url, ['action' => 'print'] + $key)->assertStatus(422);
        $this->postJson($this->url, ['action' => 'print', 'parameters' => ['1', '3']] + $key)->assertStatus(422);
        $request = ['action' => 'zip', 'parameters' => [1 => '3'], 'split' => true, 'ids' => [1, 2, 3, 4]] + $key;
        $zip = $this->postJson($this->url, $request)->assertOk()->getContent();
        $this->assertIsString($zip);
        $path = tempnam(sys_get_temp_dir(), 'report-test');
        $this->assertIsString($path);
        try {
            file_put_contents($path, $zip);
            $archive = new \ZipArchive();
            $this->assertTrue($archive->open($path));
            $this->assertSame(2, $archive->numFiles);
            $archive->close();
        } finally {
            unlink($path);
        }
    }

    public function testGrowingDetailAndGroupBreaks(): void
    {
        $source = new DataSource();
        $design = $this->layout();
        $design['heights']['detail'] = 10;
        $design['items'][0]['grow'] = true;
        $design['items'][0]['w'] = 90;
        $pdf = (new Printer(new Layout($design, $source)))->render(array_fill(0, 4, ['id' => str_repeat("Line\n", 20)]));
        $this->assertGreaterThan(1, $pdf->pages);
        $design['groups'] = ['id'];
        $design['newpage'] = true;
        $pdf = (new Printer(new Layout($design, $source)))->render([['id' => 'A'], ['id' => 'A'], ['id' => 'B']]);
        $this->assertSame(2, $pdf->pages);
    }

    public function testSummaryDoesNotMultiplyParentAmounts(): void
    {
        $lines = [
            ['_path' => ['' => 1, 'd1' => 1], 'client' => 'A', 'month' => '01', 'amount' => '12.35'],
            ['_path' => ['' => 1, 'd1' => 2], 'client' => 'A', 'month' => '01', 'amount' => '12.35'],
            ['_path' => ['' => 2, 'd1' => 3], 'client' => 'A', 'month' => '01', 'amount' => '0.01'],
            ['_path' => ['' => 3, 'd1' => 4], 'client' => 'B', 'month' => '02', 'amount' => '-5'],
        ];
        $grid = \Exceedone\Exment\Services\Report\SummaryGrid::make($lines, 'client', 'amount', 'month');
        $this->assertSame([['', '01', '02'], ['A', '12.36', '0'], ['B', '0', '-5']], $grid);
    }

    public function testInvalidDefinitionsAreRejected(): void
    {
        $d = $this->layout();
        foreach ([['field' => 'bad'], ['x' => -1], ['type' => 'html'], ['type' => 'formula', 'text' => '[f1]'], ['condition' => 'UNKNOWN()'], ['image' => ['a']], ['url' => 'invalid']] as $change) {
            $bad = $d;
            $bad['items'][0] = $change + $d['items'][0];
            $this->postJson($this->url, ['action' => 'check', 'table' => $this->table, 'definition' => $bad])->assertStatus(422);
        }
    }

    public function testIndependentPathsAndPageTotals(): void
    {
        $source = new DataSource();
        $links = $source->schema[$this->table]['links'];
        $child = array_search((int)CustomTable::getEloquent('child_table')->id, array_map(static fn ($link) => $link[0], $links), true);
        $this->assertIsString($child);
        $other = array_search((int)CustomTable::getEloquent('child_table_2')->id, array_map(static fn ($link) => $link[0], $links), true);
        $this->assertIsString($other);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $rows = $source->rows($this->table, [], ['id', $child.'.id', $other.'.id'], $child);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThan(15, $queries);
        $this->assertCount(100, $rows);
        $this->assertCount(100, array_unique(array_column($rows, $child.'.id')));
        $this->assertCount(10, $rows[0][$other.'.id']);
        $layout = new Layout($this->layout(), $source);
        $pdf = (new Printer($layout))->render($rows);
        $this->assertSame(50, $pdf->pages);
    }

    public function testManagedFieldsAndAttachmentsStayWithTheirRecord(): void
    {
        $table = CustomTable::getEloquent('parent_table');
        $column = \Exceedone\Exment\Model\CustomColumn::getEloquent('file', $table);
        $file = \Exceedone\Exment\Model\File::storeAs(\Exceedone\Exment\Enums\FileType::CUSTOM_VALUE_COLUMN, 'Example', $table->table_name, 'example.txt');
        try {
            $file->saveCustomValueAndColumn(1, $column, $table, false);
            $key = 'c'.$column->id;
            $source = new DataSource();
            foreach ([1, 2] as $id) {
                $row = $table->getValueModel($id);
                $value = $row->value;
                $value['file'] = $file->path;
                $row->value = $value;
                $row->saveQuietly();
            }
            $rows = $source->rows($this->table, [1, 2], [$key, 'created_user']);
            $this->assertSame('admin', $rows[0]['created_user']);
            $this->assertSame('example.txt', $rows[0][$key]);
            $this->assertNull($rows[1][$key]);
        } finally {
            \Illuminate\Support\Facades\Storage::disk(config('admin.upload.disk'))->delete($file->path);
        }
    }

    public function testIssuerSealIsResolvedAgainForEachViewer(): void
    {
        Features::save(['document_layout' => ['enabled' => true]]);
        System::clearCache();
        Features::reset();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $file = \Exceedone\Exment\Model\File::storeAs(\Exceedone\Exment\Enums\FileType::SYSTEM, $png, 'document_issuer', 'seal.png');
        try {
            $issuer = \Exceedone\Exment\Services\Document\DocumentLayouts::saveIssuer(['name' => 'Test', 'seal_file_uuid' => $file->uuid]);
            $design = $this->layout();
            $design['items'][0] = ['id' => 'f1', 'type' => 'seal', 'band' => 'detail', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'text' => $issuer->code ?? ''];
            $id = $this->postJson($this->url, ['action' => 'save', 'name' => 'Seal', 'table' => $this->table, 'definition' => $design])->assertOk()->json('id');
            $key = ['table' => $this->table, 'id' => $id, 'revision' => 1];
            $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
            $this->postJson($this->url, ['action' => 'print', 'ids' => [3]] + $key)->assertOk();
            $this->assertStringNotContainsString(base64_encode($png), DB::table('report_revisions')->where('report_id', $id)->value('definition'));
            $this->switchToLimitedUser();
            $this->assertArrayHasKey($this->table, (new DataSource())->schema);
            $this->postJson($this->url, ['action' => 'print', 'ids' => [3]] + $key)->assertForbidden();
        } finally {
            \Illuminate\Support\Facades\Storage::disk(config('admin.upload.disk'))->delete($file->path);
        }
    }

    private function switchToLimitedUser(): void
    {
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $groups = Features::roleGroupIds($user);
        foreach ([$this->table, CustomTable::getEloquent('child_table')->id] as $table) {
            RoleGroupPermission::updateOrCreate([
                'role_group_id' => $groups[0], 'role_group_permission_type' => RoleType::TABLE, 'role_group_target_id' => $table,
            ], ['permissions' => ['custom_value_view', 'custom_value_export']]);
        }
        System::clearCache();
        System::clearRequestSession();
        $this->be($user);
    }

    public function testUserCannotPrintHiddenParentsOrChildren(): void
    {
        $this->switchToLimitedUser();
        $source = new DataSource();
        $links = $source->schema[$this->table]['links'];
        $child = array_search((int)CustomTable::getEloquent('child_table')->id, array_map(static fn ($link) => $link[0], $links), true);
        $this->assertIsString($child);
        $rows = $source->rows($this->table, [], ['id', $child.'.id'], $child);
        $this->assertSame(['23'], array_column($rows, $child.'.id'));
        $this->assertSame(['3'], array_column($rows, 'id'));
        $this->postJson($this->url, ['table' => $this->table, 'action' => 'preview', 'definition' => $this->layout()])->assertForbidden();
        $this->expectException(\InvalidArgumentException::class);
        $source->rows($this->table, [1], ['id']);
    }
}
