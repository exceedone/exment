<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\CarbonImmutable;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\GuestProfile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AccountGate;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Report\DataSource;
use Exceedone\Exment\Services\Report\Formula;
use Exceedone\Exment\Services\Report\Layout;
use Exceedone\Exment\Services\Report\Printer;
use Exceedone\Exment\Services\Report\ReportData;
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
        $this->get($this->url)->assertOk()->assertSee('rd-stage')->assertSee(trans('exment::report.document_hint'));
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

    public function testDeletedFieldCanOnlyBeRepairedByItsAuthor(): void
    {
        $payload = ['table' => $this->table, 'name' => 'Repair', 'definition' => $this->layout(),
            'bindings' => [['table' => $this->table, 'key' => 'id', 'title' => 'Record number']]];
        $id = $this->postJson($this->url, ['action' => 'save'] + $payload)->assertOk()->json('id');
        $key = ['id' => $id, 'table' => $this->table, 'revision' => 1];
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        $broken = $payload['definition'];
        $broken['items'][0]['field'] = 'c99999999';
        $version = DB::table('report_revisions')->where('report_id', $id);
        $version->update(['definition' => json_encode($broken, JSON_THROW_ON_ERROR)]);
        $this->postJson($this->url, ['action' => 'open'] + $key)->assertOk()->assertJsonPath('repair.bindings.0.title', 'Record number');
        foreach (['print', 'publish'] as $action) {
            $this->postJson($this->url, ['action' => $action] + $key)->assertStatus(422);
        }
        $version->update(['user_id' => 99999999]);
        $this->postJson($this->url, ['action' => 'open'] + $key)->assertStatus(422);
        $this->postJson($this->url, ['action' => 'save'] + $key + $payload)->assertOk();
        $this->postJson($this->url, ['action' => 'open', 'revision' => 2] + $key)->assertOk()->assertJsonPath('definition.items.0.field', 'id');
    }

    public function testSubreportSiblingsShareSpaceAndMoveFollowingFields(): void
    {
        $source = new DataSource();
        $d = $this->layout();
        $child = new Layout($d, $source);
        $sub = ['band' => 'detail', 'type' => 'subreport', 'w' => 95, 'h' => 20, 'report' => 1, 'keys' => [['id', 'id']]];
        $d['items'][] = ['id' => 'f3', 'x' => 0, 'y' => 15] + $sub;
        $d['items'][] = ['id' => 'f4', 'x' => 95, 'y' => 15] + $sub;
        $d['items'][] = ['id' => 'f5', 'x' => 0, 'y' => 40] + $sub;
        $d['items'][] = ['id' => 'f6', 'y' => 70] + $d['items'][0];
        $lines = [['id' => 1], ['id' => 2]];
        $row = ['id' => 1, '_sub' => ['f3' => [$child, $lines], 'f4' => [$child, $lines], 'f5' => [$child, $lines]]];
        $pdf = (new Printer(new Layout($d, $source)))->render([$row]);
        $this->assertSame(2, $pdf->pages);
        unset($row['_sub']['f5']);
        $this->assertSame(1, (new Printer(new Layout($d, $source)))->render([$row])->pages);
        $row['_sub']['f3'][1] = array_fill(0, 12, ['id' => 1]);
        $this->assertGreaterThanOrEqual(3, (new Printer(new Layout($d, $source)))->render([$row])->pages);
    }

    public function testFeatureCanBeTurnedOff(): void
    {
        Features::save([Reports::FEATURE => ['enabled' => false]]);
        $this->assertFalse(Reports::available(CustomTable::getEloquent('parent_table')));
        $this->assertContains($this->get($this->url)->getStatusCode(), [403, 404]);
        $response = $this->postJson($this->url, ['action' => 'preview', 'definition' => $this->layout(), 'table' => $this->table]);
        $this->assertContains($response->getStatusCode(), [403, 404]);
    }

    public function testOperationGatesAlsoApplyToDirectRequests(): void
    {
        $payload = ['table' => $this->table, 'name' => 'Restricted', 'definition' => $this->layout()];
        $id = $this->postJson($this->url, ['action' => 'save'] + $payload)->assertOk()->json('id');
        $key = ['id' => $id, 'revision' => 1, 'table' => $this->table];
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        foreach (Reports::OPERATIONS as $op) {
            $feature = Reports::FEATURE.'_'.$op;
            Features::save([$feature => ['enabled' => false]]);
            $action = match ($op) {
                'source','view' => 'open',
                'edit','create' => 'save',
                'batch' => 'zip',
                default => $op,
            };
            $request = ['action' => $action, 'frequency' => 'once', 'ids' => [1]] + $payload;
            $this->postJson($this->url, $op === 'create' ? $request : $request + $key)->assertForbidden();
            Features::save([$feature => ['enabled' => true]]);
        }
        $this->postJson($this->url, ['action' => 'schedule', 'frequency' => 'once', 'ids' => [1]] + $key)->assertOk();
        Features::save(['report_designer_print' => ['enabled' => false]]);
        $this->assertFalse(ReportTasks::run());
        $this->assertDatabaseHas('report_tasks', ['report_id' => $id, 'state' => 'failed']);
    }

    public function testFeatureFormControlsTheDesignerAndItsOperations(): void
    {
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $groups = Features::roleGroupIds($user);
        $this->assertNotEmpty($groups);
        $url = admin_url('feature');
        $form = $this->get($url)->assertOk();
        $keys = [Reports::FEATURE];
        foreach (Reports::OPERATIONS as $operation) {
            $keys[] = Reports::FEATURE.'_'.$operation;
        }
        foreach ($keys as $key) {
            $form->assertSee("features[{$key}][enabled]")->assertSee("features[{$key}][role_groups][]");
        }
        $setting = ['present' => '1', 'enabled' => '1', 'all' => '0', 'role_groups' => [$groups[0]]];
        $this->post($url, ['features' => array_fill_keys($keys, $setting), 'complete' => '1'])->assertRedirect();
        foreach ($keys as $key) {
            $this->assertSame([$groups[0]], Features::setting($key)['role_groups']);
            $this->assertTrue(Features::allowed($key, $user));
        }
        $setting['role_groups'] = [];
        $this->post($url, ['features' => [Reports::FEATURE => $setting], 'complete' => '1'])->assertRedirect();
        foreach ($keys as $key) {
            $this->assertFalse(Features::allowed($key, $user));
        }
        unset($setting['enabled']);
        $this->post($url, ['features' => [Reports::FEATURE => $setting], 'complete' => '1'])->assertRedirect();
        $this->assertFalse(Features::enabled(Reports::FEATURE));
        System::clearRequestSession();
        $this->be($user);
        $this->get($this->url)->assertForbidden();
    }

    public function testMatchingAndCountsOnlyIncludeReadableRecords(): void
    {
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $groups = Features::roleGroupIds($user);
        $base = CustomTable::getEloquent('custom_value_view_all');
        $target = CustomTable::getEloquent('custom_value_view');
        foreach ([$base, $target] as $table) {
            RoleGroupPermission::updateOrCreate([
                'role_group_id' => $groups[0], 'role_group_permission_type' => RoleType::TABLE, 'role_group_target_id' => $table->id,
            ], ['permissions' => [$table === $base ? 'custom_value_view_all' : 'custom_value_view', 'custom_value_export']]);
        }
        System::clearCache();
        System::clearRequestSession();
        $this->be($user);
        $this->assertSame(100, $target->getValueQuery()->withoutGlobalScopes()->whereNull('deleted_at')->count());
        $visible = range(21, 30);
        $this->assertEqualsCanonicalizing($visible, $target->getValueQuery()->pluck('id')->all());
        $source = new DataSource();
        foreach (['all', 'first', 'latest', 'oldest'] as $mode) {
            $matched = $source->withMatches(['m1' => [
                'name' => 'Related', 'from' => (int)$base->id, 'to' => (int)$target->id,
                'mode' => $mode, 'keys' => [['id', 'id']],
            ]]);
            $rows = $matched->rows((int)$base->id, [], ['id', 'm1.id'], 'm1');
            $this->assertCount(100, $rows);
            $this->assertEqualsCanonicalizing($visible, array_values(array_filter(array_column($rows, 'm1.id'), static fn ($id) => $id !== null && $id !== '')), $mode);
            $this->assertSame(10, (new Formula('GROUPCOUNT([m1.id])'))->calculate([], ['GROUPCOUNT' => $rows]));
            $this->assertSame(100, (new Formula('GROUPCOUNT([id])'))->calculate([], ['GROUPCOUNT' => $rows]));
            $this->assertSame('255', (new Formula('PAGESUM([m1.id])'))->calculate([], ['PAGESUM' => $rows]));
        }
    }

    public function testRoleGroupsRestrictOperationsIndependently(): void
    {
        $this->switchToLimitedUser();
        $groups = Features::roleGroupIds(\Exment::user());
        $this->assertNotEmpty($groups);
        Features::save(['report_designer_batch' => ['enabled' => true, 'role_groups' => []]]);
        $this->assertFalse(Reports::allows('batch'));
        $this->assertTrue(Reports::allows('print'));
        Features::save(['report_designer_batch' => ['enabled' => true, 'role_groups' => $groups]]);
        $this->assertTrue(Reports::allows('batch'));
    }

    public function testSplitOutputAndIndependentMargins(): void
    {
        $definition = $this->layout();
        $definition['margins'] = ['left' => 5, 'right' => 12, 'top' => 8, 'bottom' => 15];
        $payload = ['table' => $this->table, 'name' => 'Parts', 'definition' => $definition];
        $id = $this->postJson($this->url, ['action' => 'save'] + $payload)->assertOk()->json('id');
        $key = ['id' => $id, 'revision' => 1, 'table' => $this->table];
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        $queue = ['action' => 'schedule', 'frequency' => 'once', 'part_size' => 2] + $key;
        $this->postJson($this->url, ['ids' => [1, 99999999]] + $queue)->assertStatus(422);
        $this->assertDatabaseMissing('report_tasks', ['report_id' => $id]);
        $this->postJson($this->url, ['part_size' => 0] + $queue)->assertStatus(422);
        $this->postJson($this->url, ['mail' => true] + $queue)->assertStatus(422);
        $tasks = $this->postJson($this->url, ['ids' => [4, 3, 2, 1]] + $queue)->assertOk()->json('tasks');
        $this->assertCount(2, $tasks);
        $this->assertSame([2, 1], array_column($tasks, 'part'));
        $this->postJson($this->url, $queue)->assertStatus(409);
        try {
            $this->assertTrue(ReportTasks::run());
            foreach ($tasks as $task) {
                $this->assertStringStartsWith('%PDF-', ReportTasks::download($task['id']));
            }
            $next = $this->postJson($this->url, $queue)->assertOk()->json('tasks.0');
            $this->assertGreaterThan(1, $next['parts']);
            $this->postJson($this->url, ['action' => 'stopBatch', 'task' => $next['id']] + $key)->assertOk();
            $this->assertDatabaseMissing('report_tasks', ['batch_id' => $next['batch_id'], 'state' => 'waiting']);
        } finally {
            $this->travel(25)->hours();
            ReportTasks::run();
            $this->travelBack();
        }
    }

    public function testScheduledMailOnlyAttachesTheOwnersPdf(): void
    {
        config(['mail.from.address' => 'sender@example.invalid', 'mail.default' => 'array', 'mail.mailers.array' => ['transport' => 'array']]);
        $mailer = \Illuminate\Support\Facades\Mail::mailer('array');
        $transport = $mailer->getSymfonyTransport();
        $this->assertInstanceOf(\Illuminate\Mail\Transport\ArrayTransport::class, $transport);
        $transport->flush();
        $owner = \Exment::user()->email;
        $payload = ['table' => $this->table, 'name' => 'Delivery', 'definition' => $this->layout()];
        $id = $this->postJson($this->url, ['action' => 'save'] + $payload)->assertOk()->json('id');
        $key = ['id' => $id, 'revision' => 1, 'table' => $this->table];
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        $task = $this->postJson($this->url, ['action' => 'schedule', 'frequency' => 'once', 'ids' => [1], 'mail' => true, 'to' => 'ignored@example.invalid'] + $key)->assertOk()->json('tasks.0.id');
        try {
            $this->assertTrue(ReportTasks::run());
            $this->assertCount(1, $transport->messages());
            $message = $transport->messages()->first()->getOriginalMessage();
            $this->assertInstanceOf(\Symfony\Component\Mime\Email::class, $message);
            $this->assertCount(1, $message->getTo());
            $this->assertSame($owner, $message->getTo()[0]->getAddress());
            $this->assertCount(1, $message->getAttachments());
            $this->assertSame(ReportTasks::download($task), $message->getAttachments()[0]->getBody());
        } finally {
            $transport->flush();
            $this->travel(25)->hours();
            ReportTasks::run();
            $this->travelBack();
        }
    }

    public function testRestrictedUserCanPrintOnlyVisibleRowsOfAPublishedRevision(): void
    {
        $payload = ['table' => $this->table, 'name' => 'Visible', 'definition' => $this->layout()];
        $id = $this->postJson($this->url, ['action' => 'save'] + $payload)->assertOk()->json('id');
        $key = ['id' => $id, 'revision' => 1, 'table' => $this->table];
        $this->postJson($this->url, ['action' => 'publish'] + $key)->assertOk();
        $this->postJson($this->url, ['action' => 'save', 'name' => 'Draft'] + $key + $payload)->assertOk();
        $this->switchToLimitedUser();
        $reports = collect(Reports::listing(new DataSource()))->pluck('name', 'id');
        $this->assertSame('Visible', $reports->get($id));
        $this->postJson($this->url, ['action' => 'open'] + $key)->assertForbidden();
        $this->postJson($this->url, ['action' => 'print', 'ids' => [3]] + $key)->assertOk();
        foreach (['print', 'zip', 'schedule'] as $action) {
            $this->postJson($this->url, ['action' => $action, 'ids' => [1, 3], 'frequency' => 'once'] + $key)->assertStatus(422);
        }
        $this->assertDatabaseMissing('report_tasks', ['report_id' => $id]);
    }

    private function publishedReport(string $event = ''): int
    {
        $definition = $this->layout();
        if ($event !== '') {
            $definition['event'] = $event;
        }
        $payload = ['table' => $this->table, 'name' => 'Review', 'definition' => $definition];
        $id = $this->postJson($this->url, ['action' => 'save'] + $payload)->assertOk()->json('id');
        $this->postJson($this->url, ['action' => 'publish', 'id' => $id, 'revision' => 1, 'table' => $this->table])->assertOk();
        return (int)$id;
    }

    public function testLargeSelectionsAndChildReportsKeepBindingsSmall(): void
    {
        $report = $this->publishedReport();
        $table = getDBTableName(CustomTable::getEloquent('parent_table'));
        $start = (int)DB::table($table)->max('id');
        for ($i = 0; $i < 20; $i++) {
            $batch = [];
            for ($j = 0; $j < 100; $j++) {
                $batch[] = ['suuid' => bin2hex(random_bytes(10)), 'value' => '{}'];
            }
            DB::table($table)->insert($batch);
        }
        $ids = array_values(DB::table($table)->where('id', '>', $start)->orderByDesc('id')->pluck('id')->map(static fn ($id) => (int)$id)->all());
        $this->assertCount(2000, $ids);
        $source = new DataSource();
        $layout = $this->layout();
        $layout['items'][0] = ['id' => 'f1', 'band' => 'detail', 'type' => 'subreport', 'x' => 0, 'y' => 0,
            'w' => 180, 'h' => 100, 'report' => $report, 'keys' => [['id', 'id']]];
        DB::enableQueryLog();
        try {
            $rows = (new ReportData($source))->load(new Layout($layout, $source), $ids);
            $this->assertSame($ids, array_map(static fn ($row) => (int)$row['_sub']['f1'][1][0]['id'], $rows));
            $matched = $source->withMatches(['m1' => ['name' => 'Related', 'from' => $this->table, 'to' => $this->table,
                'mode' => 'all', 'keys' => [['id', 'id']]]]);
            $rows = $matched->rows($this->table, $ids, ['id', 'm1.id'], 'm1');
            $this->assertSame($ids, array_map('intval', array_column($rows, 'm1.id')));
            $this->postJson($this->url, ['action' => 'schedule', 'frequency' => 'once', 'ids' => $ids,
                'id' => $report, 'revision' => 1, 'table' => $this->table])->assertOk();
            $bindings = array_map(static fn ($query) => count($query['bindings']), DB::getQueryLog());
            $this->assertNotEmpty($bindings);
            $this->assertSame([], array_filter($bindings, static fn ($count) => $count >= 1000));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function testMonthlyJobsRestoreTheRequestedDayAfterFebruary(): void
    {
        $report = $this->publishedReport();
        foreach ([2027 => 28, 2028 => 29] as $year => $last) {
            $start = CarbonImmutable::create($year, 1, 31, 9, 15);
            $this->travelTo($start);
            $job = ReportTasks::create($report, 1, [1], 'monthly', $start, false);
            try {
                foreach (["02-{$last}", '03-31', '04-30', '05-31'] as $date) {
                    $this->assertTrue(ReportTasks::run());
                    $next = "{$year}-{$date} 09:15:00";
                    $this->assertDatabaseHas('report_tasks', ['id' => $job, 'state' => 'waiting', 'due_at' => $next]);
                    $this->travelTo(CarbonImmutable::parse($next));
                }
            } finally {
                ReportTasks::update($job, 'cancel');
                ReportTasks::run();
                $this->travelBack();
            }
        }
    }

    public function testSuspensionAndExpiredGuestCancelReservationsBeforeOutput(): void
    {
        $report = $this->publishedReport();
        Features::save(['guest' => ['enabled' => true]]);
        $owner = \Exment::user();
        foreach (['suspended', 'expired'] as $reason) {
            $job = ReportTasks::create($report, 1, [1], 'daily', CarbonImmutable::now(), true);
            $later = ReportTasks::create($report, 1, [1], 'once', CarbonImmutable::now()->addDay(), false);
            if ($reason === 'suspended') {
                DB::table('login_users')->where('id', $owner->id)->update(['suspended_at' => now()]);
            } else {
                DB::table('login_users')->where('id', $owner->id)->update(['suspended_at' => null, 'user_type' => 'guest']);
                $profile = GuestProfile::query()->create(['login_user_id' => $owner->id, 'base_user_id' => $owner->base_user_id,
                    'expires_at' => now()->addDay(), 'company' => 'Example Co.']);
                System::clearRequestSession();
                $this->assertTrue(AccountGate::mayEnter($owner->fresh()));
                $profile->update(['expires_at' => now()->subMinute()]);
            }
            $this->assertTrue(ReportTasks::run());
            foreach ([$job, $later] as $id) {
                $this->assertDatabaseHas('report_tasks', ['id' => $id, 'state' => 'cancelled', 'artifact' => null]);
            }
            $this->assertDatabaseMissing('report_outputs', ['report_id' => $report]);
        }
    }

    public function testQueueLimitIsVisibleAndRetryRequiresCapacity(): void
    {
        $report = $this->publishedReport('saved');
        $key = ['id' => $report, 'table' => $this->table, 'revision' => 1];
        for ($i = 0; $i < 25; $i++) {
            $job = ReportTasks::create($report, 1, [1], 'once', CarbonImmutable::now()->addDay(), false);
        }
        $this->postJson($this->url, ['action' => 'schedule', 'frequency' => 'once', 'ids' => [1]] + $key)->assertStatus(429);
        $record = CustomTable::getEloquent('parent_table')->getValueQuery()->findOrFail(1);
        $record->updated_at = now()->addMinute();
        $record->save();
        $notice = $this->postJson($this->url, ['action' => 'tasks'] + $key)->assertOk()
            ->assertJsonPath('tasks.0.state', 'queue_full')->json('tasks.0.id');
        $retry = ['action' => 'retry', 'task' => $notice] + $key;
        $this->postJson($this->url, $retry)->assertStatus(429);
        ReportTasks::update($job, 'cancel');
        $this->postJson($this->url, $retry)->assertOk()->assertJsonPath('tasks.0.state', 'waiting');
        $this->switchToLimitedUser();
        $this->assertSame([], ReportTasks::listing($report));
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
