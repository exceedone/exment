<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\ChangeSet;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\ChangeApproval\ChangeApproval;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The approval of the changes (ISS03149), stage 1, on the side of the pages: approve (the change
 * made then, as the one who approved), reject (nothing made, the reason told to the AI), withdraw,
 * expiry, the conflict when the settings changed in between, undo (only what holds no data), the
 * permissions (a system administrator signed in on the pages; never a token), the bell, the mark
 * "made by AI", and the text of AI shown as text.
 */
class ChangeApprovalDecisionTest extends ChangeApprovalTestBase
{
    protected function admin(): LoginUser
    {
        return LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    /** Signed in on the pages (after the calls of MCP, which forget the guards). */
    protected function asAdmin(): void
    {
        $this->signIn($this->admin());
    }

    /** Signed in on the guard of the pages (a call of MCP leaves the default guard on the API). */
    protected function signIn(LoginUser $user): void
    {
        \Auth::forgetGuards();
        \Auth::shouldUse(Define::AUTHENTICATE_KEY_WEB);
        $this->be($user, Define::AUTHENTICATE_KEY_WEB);
    }

    /** The one who asked may approve too (one administrator in the test data). */
    protected function selfApprove(bool $allowed = true): void
    {
        ChangeApproval::aiRule()->update(['self_approve' => $allowed]);
    }

    /**
     * A draft of a tool (its plan, then the tool).
     *
     * @param array<string, mixed> $request
     */
    protected function draft(string $key, string $plan, string $tool, array $request): ChangeSet
    {
        $done = $this->planned($key, $plan, $tool, $request);
        $this->assertArrayHasKey('pending', $done, $tool);
        /** @var ChangeSet $set */
        $set = ChangeSet::query()->findOrFail($done['pending']['change_set']);
        return $set;
    }

    protected function stateOf(ChangeSet $set): string
    {
        return strval(ChangeSet::query()->whereKey($set->id)->value('status'));
    }

    public function testApproveMakesTheChange(): void
    {
        $this->selfApprove();
        $key = $this->adminKey();
        $set = $this->draft($key, 'plan_table', 'create_table', $this->tableRequest('chg_appr_new'));
        $this->assertFalse($this->made('create_table'));

        $this->asAdmin();
        $this->get(admin_urls('change_sets'))->assertOk()->assertSee('data-change-set="' . $set->id . '"', false)->assertSee('data-change-set-ai="' . $set->id . '"', false);
        $this->get(admin_urls('change_sets', $set->id))->assertOk()->assertSee('id="change-set-columns"', false)->assertSee('id="change-set-approve"', false);
        $this->post(admin_urls('change_sets', $set->id, 'approve'), ['note' => 'looks fine'])->assertRedirect();

        $this->assertSame(ChangeSet::APPLIED, $this->stateOf($set));
        $this->assertTrue($this->made('create_table'), 'made on approval');
        $set->refresh();
        $this->assertSame(intval($this->admin()->base_user_id), $set->decided_by);
        $this->assertSame('chg_appr_new', $set->applied_result['made']['table']);
        $this->assertIsArray($set->applied_result['undo']);
        $this->assertNull(\Exceedone\Exment\Services\SchemaUpdates::last('change_set:' . $set->id), 'the settings of Feature management keep nothing of it');
        foreach (['approve', 'apply'] as $action) {
            $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'change_set/' . $action)->where('input', json_encode(['change_set' => $set->id]))->exists(), $action);
        }
        // the bell of the one who asked; the AI reads it applied, with what was made
        $this->assertTrue(NotifyNavbar::query()->where('target_user_id', $this->admin()->base_user_id)->where('notify_subject', 'like', '%#' . $set->id . '%')->exists());
        $read = $this->data($this->tool($key, 'get_change_set', ['change_set' => $set->id]));
        $this->assertSame(ChangeSet::APPLIED, $read['status']);
        $this->assertStringContainsString('chg_appr_new', $read['made']['url']);

        // the mark "made by AI" on the pages of the table
        $this->asAdmin();
        $this->get(admin_urls('column', 'chg_appr_new'))->assertOk()->assertSee('data-change-set-mark="' . $set->id . '"', false);

        // decided: not again
        $this->post(admin_urls('change_sets', $set->id, 'approve'))->assertRedirect();
        $this->assertSame(ChangeSet::APPLIED, $this->stateOf($set));
    }

    public function testRejectMakesNothing(): void
    {
        $key = $this->adminKey();
        $set = $this->draft($key, 'plan_table', 'create_table', $this->tableRequest('chg_appr_new'));
        $this->asAdmin();
        // a reason is needed
        $this->post(admin_urls('change_sets', $set->id, 'reject'), ['note' => ''])->assertRedirect();
        $this->assertSame(ChangeSet::DRAFT, $this->stateOf($set));
        $this->post(admin_urls('change_sets', $set->id, 'reject'), ['note' => 'Use the table of the projects'])->assertRedirect();
        $this->assertSame(ChangeSet::REJECTED, $this->stateOf($set));
        $this->assertFalse($this->made('create_table'));
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'change_set/reject')->exists());
        $read = $this->data($this->tool($key, 'get_change_set', ['change_set' => $set->id]));
        $this->assertSame(ChangeSet::REJECTED, $read['status']);
        $this->assertSame('Use the table of the projects', $read['reason']);
    }

    public function testTheOneWhoAskedDoesNotApproveByDefault(): void
    {
        $key = $this->adminKey();
        $set = $this->draft($key, 'plan_table', 'create_table', $this->tableRequest('chg_appr_new'));
        $this->asAdmin();
        $this->get(admin_urls('change_sets', $set->id))->assertOk()->assertSee('id="change-set-why-not"', false)->assertDontSee('id="change-set-approve"', false);
        $this->post(admin_urls('change_sets', $set->id, 'approve'))->assertRedirect();
        $this->assertSame(ChangeSet::DRAFT, $this->stateOf($set));
        $this->assertFalse($this->made('create_table'));
        // but may withdraw it
        $this->post(admin_urls('change_sets', $set->id, 'withdraw'))->assertRedirect();
        $this->assertSame(ChangeSet::WITHDRAWN, $this->stateOf($set));
    }

    public function testOthersAndTokensCannotApprove(): void
    {
        $this->selfApprove();
        $key = $this->adminKey();
        $set = $this->draft($key, 'plan_table', 'create_table', $this->tableRequest('chg_appr_new'));

        // a user who is not a system administrator: not the pages, not the decisions
        $this->signIn(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->get(admin_urls('change_sets', $set->id), ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();
        // (ajax: the page of a refused permission ends the process)
        $this->assertStringNotContainsString('change-set-head', strval($this->get(admin_urls('change_sets'), ['X-Requested-With' => 'XMLHttpRequest'])->getContent()));
        $this->post(admin_urls('change_sets', $set->id, 'approve'), [], ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();
        $this->assertSame(ChangeSet::DRAFT, $this->stateOf($set));

        // a token or a key: there is no route of the API, and the routes of the pages refuse it
        \Auth::forgetGuards();
        $headers = ['Authorization' => "Bearer $key", 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];
        $this->assertContains($this->post(exment_api_urls('api', 'change_sets', $set->id, 'approve'), [], $headers)->getStatusCode(), [302, 400, 401, 403, 404, 405]);
        \Auth::forgetGuards();
        $this->post(admin_urls('change_sets', $set->id, 'approve'), [], $headers);
        $this->assertSame(ChangeSet::DRAFT, $this->stateOf($set));
        // nor with a session and a token at once
        $this->asAdmin();
        $this->post(admin_urls('change_sets', $set->id, 'approve'), [], ['Authorization' => "Bearer $key", 'X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(ChangeSet::DRAFT, $this->stateOf($set));
        $this->assertFalse($this->made('create_table'));

        // the feature off: the pages are not there
        $this->setFeatures(false);
        $this->asAdmin();
        $this->get(admin_urls('change_sets'), ['X-Requested-With' => 'XMLHttpRequest'])->assertNotFound();
        $this->get(admin_urls('change_sets', $set->id), ['X-Requested-With' => 'XMLHttpRequest'])->assertNotFound();
    }

    public function testAConflictMakesNothing(): void
    {
        $this->selfApprove();
        $key = $this->adminKey();
        $set = $this->draft($key, 'plan_table', 'create_table', $this->tableRequest('chg_appr_new'));
        // the same table made by someone else in between
        $this->makeTable('chg_appr_new');
        $this->asAdmin();
        $this->post(admin_urls('change_sets', $set->id, 'approve'))->assertRedirect();
        $this->assertSame(ChangeSet::CONFLICT, $this->stateOf($set));
        $this->get(admin_urls('change_sets', $set->id))->assertOk()->assertSee('id="change-set-conflict"', false);
        // still to reject
        $this->post(admin_urls('change_sets', $set->id, 'reject'), ['note' => 'made by hand'])->assertRedirect();
        $this->assertSame(ChangeSet::REJECTED, $this->stateOf($set));

        // new columns of a table whose columns changed in between
        $this->makeTable();
        $set = $this->draft($key, 'plan_columns', 'add_columns', ['table' => static::TABLE, 'columns' => [['name' => 'memo', 'type' => 'textarea']]]);
        $this->setFeatures(false);
        $this->planned($key, 'plan_columns', 'add_columns', ['table' => static::TABLE, 'columns' => [['name' => 'other', 'type' => 'text']]]);
        $this->setFeatures(true);
        $this->asAdmin();
        $this->post(admin_urls('change_sets', $set->id, 'approve'))->assertRedirect();
        $this->assertSame(ChangeSet::CONFLICT, $this->stateOf($set));
        $this->assertFalse($this->made('add_columns'));
    }

    public function testUndoRemovesOnlyWhatHoldsNoData(): void
    {
        $this->selfApprove();
        $key = $this->adminKey();
        $table = $this->makeTable();
        $set = $this->draft($key, 'plan_columns', 'add_columns', ['table' => static::TABLE, 'columns' => [
            ['name' => 'memo', 'type' => 'textarea'],
            ['name' => 'note', 'type' => 'text'],
        ]]);
        $this->asAdmin();
        $this->post(admin_urls('change_sets', $set->id, 'approve'))->assertRedirect();
        $this->assertSame(ChangeSet::APPLIED, $this->stateOf($set));
        System::clearCache();
        // a value in one of them
        $row = CustomTable::getEloquent(static::TABLE)->getValueModel();
        $row->setValue(['title' => 'kept', 'note' => 'a value']);
        $row->save();

        $this->get(admin_urls('change_sets', $set->id))->assertOk()->assertSee('id="change-set-undo"', false);
        $this->post(admin_urls('change_sets', $set->id, 'undo'))->assertRedirect();
        System::clearCache();
        $this->assertSame(ChangeSet::UNDONE, $this->stateOf($set));
        $columns = CustomTable::getEloquent(static::TABLE)->custom_columns()->pluck('column_name')->all();
        $this->assertNotContains('memo', $columns, 'no data: removed');
        $this->assertContains('note', $columns, 'a value: kept');
        $set->refresh();
        $this->assertSame([static::TABLE . '.memo'], $set->applied_result['removed']);
        $this->assertSame([static::TABLE . '.note'], $set->applied_result['kept']);
        /** @var ChangeSet $undo */
        $undo = ChangeSet::query()->where('undo_of', $set->id)->firstOrFail();
        $this->assertSame(ChangeSet::SOURCE_UNDO, $undo->source);
        $this->assertTrue(\DB::table('admin_operation_log')->where('path', 'change_set/undo')->exists());
        // once only
        $this->post(admin_urls('change_sets', $set->id, 'undo'))->assertRedirect();
        $this->assertSame(ChangeSet::UNDONE, $this->stateOf($set));
        unset($table);
    }

    public function testBulkApproveExpiryAndTheBell(): void
    {
        $this->selfApprove();
        $key = $this->adminKey();
        $this->makeTable();
        $bells = NotifyNavbar::query()->count();
        $view = $this->draft($key, 'plan_view', 'create_view', ['table' => static::TABLE, 'name' => 'Chg open', 'columns' => ['title', 'state']]);
        $menu = $this->draft($key, 'plan_menu', 'add_menu', ['table' => static::TABLE]);
        $this->assertGreaterThan($bells, NotifyNavbar::query()->count(), 'the approvers are told');

        $this->asAdmin();
        $this->get(admin_urls('change_sets'))->assertOk()->assertSee('data-change-set-same-table="' . $view->id . '"', false);
        $this->post(admin_urls('change_sets', 'bulk'), ['ids' => [$menu->id, $view->id]])->assertRedirect();
        $this->assertSame(ChangeSet::APPLIED, $this->stateOf($view));
        $this->assertSame(ChangeSet::APPLIED, $this->stateOf($menu));
        $this->assertTrue($this->made('create_view'));
        $this->assertTrue($this->made('add_menu'));

        // a draft that waited too long
        $old = $this->draft($key, 'plan_workflow', 'add_workflow', $this->requests()['add_workflow'][1]);
        ChangeSet::query()->whereKey($old->id)->update(['expires_at' => now()->subDay()]);
        $this->asAdmin();
        $this->get(admin_urls('change_sets'))->assertOk();
        $this->assertSame(ChangeSet::EXPIRED, $this->stateOf($old));
        $this->assertFalse($this->made('add_workflow'));
        $this->post(admin_urls('change_sets', $old->id, 'approve'))->assertRedirect();
        $this->assertSame(ChangeSet::EXPIRED, $this->stateOf($old));
    }

    public function testTheTextOfAiIsShownAsText(): void
    {
        $key = $this->adminKey();
        $request = $this->tableRequest('chg_appr_new');
        $request['label'] = '<script>alert(1)</script>';
        $request['description'] = '<img src=x onerror=alert(2)>';
        $request['columns'][0]['label'] = '<b>bold</b>';
        $set = $this->draft($key, 'plan_table', 'create_table', $request);
        $this->asAdmin();
        $html = strval($this->get(admin_urls('change_sets', $set->id))->assertOk()->getContent());
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testRulesOnThePage(): void
    {
        $this->makeTable();
        $table = CustomTable::getEloquent(static::TABLE);
        $this->asAdmin();
        $this->post(admin_urls('change_sets', 'settings'), ['require_ai' => '1', 'self_approve' => '1', 'exempt' => [$table->id]])->assertRedirect();
        $this->assertTrue(ChangeApproval::aiRule()->self_approve);
        $this->assertFalse(ChangeApproval::tableRequired($table));
        $done = $this->planned($this->adminKey(), 'plan_columns', 'add_columns', ['table' => static::TABLE, 'columns' => [['name' => 'memo', 'type' => 'textarea']]]);
        $this->assertArrayNotHasKey('pending', $done, 'the table let through');

        $this->asAdmin();
        $this->post(admin_urls('change_sets', 'settings'), ['require_ai' => '1'])->assertRedirect();
        $this->assertFalse(ChangeApproval::aiRule()->self_approve);
        $this->assertTrue(ChangeApproval::tableRequired($table));
    }
}
