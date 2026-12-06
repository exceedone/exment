<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\AutomationFlow;
use Exceedone\Exment\Model\AutomationRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Automation\Automations;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;

/**
 * The screens of the automations (ISS00165, PR 3): only the system administrators, only when the
 * feature is used (off at first); a flow kept only when valid (the errors as sentences), kept "not
 * used", shown as sentences; "Use" / "Do not use"; a test run changes nothing and says what it
 * would do; the record of the runs; a flow deleted with its runs.
 */
class AutomationScreensTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->useFeature(true);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    protected function tearDown(): void
    {
        Features::reset();
        parent::tearDown();
    }

    protected function useFeature(bool $enabled): void
    {
        $settings = Features::settings();
        $settings[Automations::FEATURE] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
    }

    protected function login(string $loginId): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        return $user;
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    protected function flow(array $override = []): array
    {
        return array_replace([
            'trigger' => ['type' => 'record_saved', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'events' => ['updated']],
            'actions' => [['type' => 'update_value', 'target' => 'trigger', 'values' => ['index_text' => 'Marked by ${id}']]],
        ], $override);
    }

    /**
     * @param array<string, mixed> $flow
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function save(string $name, array $flow, ?int $id = null): \Illuminate\Testing\TestResponse
    {
        $params = ['name' => $name, 'definition' => json_encode($flow)];
        if (isset($id)) {
            $params['id'] = $id;
        }
        return $this->post(admin_url('automations'), $params);
    }

    protected function saved(string $name): ?AutomationFlow
    {
        return AutomationFlow::query()->where('name', $name)->first();
    }

    public function testTheFeatureIsOffByDefault(): void
    {
        $settings = Features::settings();
        unset($settings[Automations::FEATURE]);
        System::features($settings);
        System::clearRequestSession();
        Features::reset();
        $this->assertFalse(Features::enabled(Automations::FEATURE));

        $this->get(admin_url('automations'))->assertNotFound();
        $this->get(admin_urls('automations', 'create'))->assertNotFound();
        $this->save('auto off ' . uniqid(), $this->flow())->assertNotFound();
        $this->assertSame(0, AutomationFlow::query()->where('name', 'like', 'auto off %')->count());
        // the menu is hidden while it is off, shown once it is used
        $this->assertTrue(Features::hidesSystemMenu('automations'));
        $this->useFeature(true);
        $this->assertFalse(Features::hidesSystemMenu('automations'));
    }

    public function testOnlyTheAdministrators(): void
    {
        $this->save($name = 'auto admin ' . uniqid(), $this->flow());
        $flow = $this->saved($name);
        $this->assertNotNull($flow);

        // (ajax: admin-core answers 403; without it, it sends the page and stops)
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_url('automations'), $ajax)->assertForbidden();
        $this->get(admin_urls('automations', $flow->id, 'edit'), $ajax)->assertForbidden();
        $this->post(admin_url('automations'), ['name' => 'x', 'definition' => json_encode($this->flow())], $ajax)->assertForbidden();
        $this->post(admin_urls('automations', $flow->id, 'toggle'), ['enabled' => 1], $ajax)->assertForbidden();
        $this->post(admin_urls('automations', $flow->id, 'test'), [], $ajax)->assertForbidden();
        $this->post(admin_urls('automations', $flow->id, 'delete'), [], $ajax)->assertForbidden();
        $this->get(admin_urls('automations', $flow->id, 'runs'), $ajax)->assertForbidden();

        // the roles not used: Auth\Permission lets everyone in, the pages still do not
        System::permission_available(false);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->get(admin_url('automations'), $ajax)->assertForbidden();
        $this->post(admin_urls('automations', $flow->id, 'toggle'), ['enabled' => 1], $ajax)->assertForbidden();

        $flow->refresh();
        $this->assertFalse($flow->enabled);
    }

    public function testANewFlowIsKeptNotUsedAndShownAsSentences(): void
    {
        $this->get(admin_urls('automations', 'create'))->assertOk()
            ->assertSee('TABLE_NAME', false)
            ->assertSee(exmtrans('automation.screen.new_is_off'))
            // the builder, with what it chooses from (the tables of the site)
            ->assertSee('id="automation-builder-data"', false)
            ->assertSee(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);

        $name = 'auto new ' . uniqid();
        $this->save($name, $this->flow())->assertRedirect();
        $flow = $this->saved($name);
        $this->assertNotNull($flow);
        $this->assertFalse($flow->enabled);
        $this->assertSame(intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN), $flow->created_user_id);
        $this->assertSame($name, $flow->flow()['name']);

        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->get(admin_urls('automations', $flow->id, 'edit'))->assertOk()
            ->assertSee(exmtrans('automation.trigger.record_saved'))
            ->assertSee($table->table_view_name)
            ->assertSee(exmtrans('automation.screen.test_run'));
        $this->get(admin_url('automations'))->assertOk()
            ->assertSee($name)
            ->assertSee(exmtrans('automation.screen.off'));

        // changed: the same flow, the creator kept
        $this->save($name . ' 2', $this->flow(), $flow->id)->assertRedirect(admin_urls('automations', $flow->id, 'edit'));
        $flow->refresh();
        $this->assertSame($name . ' 2', $flow->name);
        $this->assertSame(intval(TestDefine::TESTDATA_USER_LOGINID_ADMIN), $flow->created_user_id);
    }

    public function testOnlyAValidFlowIsKept(): void
    {
        $name = 'auto invalid ' . uniqid();

        // not JSON
        $this->post(admin_url('automations'), ['name' => $name, 'definition' => '{"trigger": '])
            ->assertRedirect()
            ->assertSessionHas('automation_errors', [exmtrans('automation.screen.json_error')]);

        // no action, no name
        $this->save('', $this->flow(['actions' => []]))
            ->assertRedirect()
            ->assertSessionHas('automation_errors', [exmtrans('automation.error.name'), exmtrans('automation.error.actions')]);

        // an action of a schedule updating "the record of the trigger"
        $this->save($name, $this->flow(['trigger' => ['type' => 'schedule', 'cron' => '0 9 * * 1']]))
            ->assertSessionHas('automation_errors', [exmtrans('automation.error.action_prefix', ['n' => 1, 'message' => exmtrans('automation.error.target_schedule')])]);

        $this->assertNull($this->saved($name));
        $this->assertNull($this->saved(''));

        // a table, a column, a status that are not on the site: not saved, and said why
        $this->save($name, $this->flow(['trigger' => ['type' => 'record_saved', 'table' => 'no_such_table', 'events' => ['created']]]))
            ->assertSessionHas('automation_errors', [exmtrans('automation.error.no_table', ['table' => 'no_such_table'])]);
        $this->save($name, $this->flow(['actions' => [['type' => 'update_value', 'target' => 'trigger', 'values' => ['no_such_column' => 'x']]]]))
            ->assertSessionHas('automation_errors', [exmtrans('automation.error.action_prefix', ['n' => 1, 'message' => exmtrans('automation.error.no_column', [
                'column' => 'no_such_column', 'table' => CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->table_view_name,
            ])])]);
        $this->save($name, $this->flow(['actions' => [['type' => 'create_record', 'table' => 'no_such_table', 'values' => ['text' => 'x']]]]))
            ->assertSessionHas('automation_errors', [exmtrans('automation.error.action_prefix', ['n' => 1, 'message' => exmtrans('automation.error.no_table', ['table' => 'no_such_table'])])]);
        $this->save($name, $this->flow(['trigger' => ['type' => 'workflow', 'table' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'statuses' => ['999999']]]))
            ->assertSessionHas('automation_errors', [exmtrans('automation.error.no_status', ['status' => '999999'])]);
        $this->assertNull($this->saved($name));
    }

    public function testUseAndDoNotUse(): void
    {
        $this->save($name = 'auto toggle ' . uniqid(), $this->flow());
        $flow = $this->saved($name);

        $this->post(admin_urls('automations', $flow->id, 'toggle'), ['enabled' => 1])->assertRedirect(admin_url('automations'));
        $this->assertTrue($flow->refresh()->enabled);
        $this->get(admin_url('automations'))->assertSee(exmtrans('automation.screen.on'));

        $this->post(admin_urls('automations', $flow->id, 'toggle'), ['enabled' => 0])->assertRedirect(admin_url('automations'));
        $this->assertFalse($flow->refresh()->enabled);

        $this->post(admin_urls('automations', 999999999, 'toggle'), ['enabled' => 1])->assertNotFound();
    }

    public function testATestRunChangesNothingAndSaysWhatItWouldDo(): void
    {
        $this->save($name = 'auto test ' . uniqid(), $this->flow());
        $flow = $this->saved($name);
        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->getValueModel()->query()->orderBy('id')->first();
        $before = $record->getValue('index_text');

        $this->post(admin_urls('automations', $flow->id, 'test'), ['record_id' => $record->id])->assertOk()
            ->assertSee(exmtrans('automation.screen.test_nothing_changed'))
            ->assertSee(exmtrans('automation.screen.status.success'))
            ->assertSee(exmtrans('automation.screen.action_status.planned'))
            ->assertSee('Marked by ' . $record->id);

        // nothing changed, even though the flow is not used: a test run runs it anyway
        $this->assertSame($before, $record->fresh()->getValue('index_text'));
        $run = AutomationRun::query()->where('flow_id', $flow->id)->orderByDesc('id')->first();
        $this->assertNotNull($run);
        $this->assertTrue($run->dry_run);
        $this->assertSame([$record->custom_table->table_name, $record->id], [$run->trigger_table, $run->trigger_id]);

        // the record of the runs
        $this->get(admin_urls('automations', $flow->id, 'runs'))->assertOk()
            ->assertSee(exmtrans('automation.screen.dry_run'))
            ->assertSee($record->custom_table->table_name . ' #' . $record->id)
            ->assertDontSee('Marked by');

        // without the record: the action says so
        $this->post(admin_urls('automations', $flow->id, 'test'), [])->assertOk()
            ->assertSee(exmtrans('automation.action_error.no_record'));

        // a record that is not there
        $this->post(admin_urls('automations', $flow->id, 'test'), ['record_id' => 999999999])
            ->assertRedirect(admin_urls('automations', $flow->id, 'edit'))
            ->assertSessionHas('automation_errors', [exmtrans('automation.screen.record_not_found')]);
    }

    public function testAFlowIsDeletedWithItsRuns(): void
    {
        $this->save($name = 'auto delete ' . uniqid(), $this->flow());
        $flow = $this->saved($name);
        $this->post(admin_urls('automations', $flow->id, 'test'), []);
        $this->assertSame(1, AutomationRun::query()->where('flow_id', $flow->id)->count());

        $this->post(admin_urls('automations', $flow->id, 'delete'))->assertRedirect(admin_url('automations'));
        $this->assertNull(AutomationFlow::query()->find($flow->id));
        $this->assertSame(0, AutomationRun::query()->where('flow_id', $flow->id)->count());
        $this->get(admin_urls('automations', $flow->id, 'edit'))->assertNotFound();
    }
}
