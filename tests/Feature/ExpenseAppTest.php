<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowAction;
use Exceedone\Exment\Model\WorkflowStatus;
use Exceedone\Exment\Model\WorkflowValue;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\ExpenseApp;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\Feature\Support\LegacyBoards\LegacyExpenseApp;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The page of the expenses (ExpenseApp): the claims of the month and their amount, the claims
 * waiting for approval (applied, not sent back, not approved), the amounts of the month by
 * department and account; an applicant sees their own claims only; off at first; a button on the
 * list of the claims.
 */
class ExpenseAppTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const GROUP = 'expense_app_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        $this->turn(true);
        $this->login(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
    }

    protected function tearDown(): void
    {
        // made after the tables of the template (MySQL ends the transaction there): taken away here
        RoleGroup::query()->where('role_group_name', static::GROUP)->get()->each(function ($group) {
            RoleGroupPermission::query()->where('role_group_id', $group->id)->delete();
            RoleGroupUserOrganization::query()->where('role_group_id', $group->id)->delete();
            $group->delete();
        });
        WorkflowValue::query()->where('morph_type', ExpenseApp::EXPENSE)->delete();
        $this->turn(false);
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function login(string $loginId): LoginUser
    {
        System::clearCache();
        System::clearRequestSession();
        $user = LoginUser::findOrFail($loginId);
        $this->be($user);
        return $user;
    }

    protected function turn(bool $on): void
    {
        Features::save([ExpenseApp::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function installPack(): void
    {
        if (!CustomTable::getEloquent(ExpenseApp::EXPENSE)) {
            (new TemplateImporter())->importTemplate([json_encode(['template_type' => 'local', 'template_name' => 'request_pack'])]);
            System::clearCache();
        }
        foreach ([ExpenseApp::DETAIL, ExpenseApp::EXPENSE] as $name) {
            $table = CustomTable::getEloquent($name);
            $this->assertInstanceOf(CustomTable::class, $table);
            // only the rows of the test (the pack may have been installed with rows before)
            \DB::table(getDBTableName($table))->delete();
        }
        WorkflowValue::query()->where('morph_type', ExpenseApp::EXPENSE)->delete();
    }

    /**
     * A claim with its lines (account => amount), and its status in the workflow (its name, or null: not applied).
     *
     * @param array<string, int> $lines
     */
    protected function claim(string $title, string $date, ?int $department, array $lines, ?string $status): int
    {
        $claim = CustomTable::getEloquent(ExpenseApp::EXPENSE)->getValueModel();
        $claim->setValue(['title' => $title, 'apply_date' => $date, 'department' => $department]);
        $claim->save();
        foreach ($lines as $account => $amount) {
            $line = CustomTable::getEloquent(ExpenseApp::DETAIL)->getValueModel();
            $line->parent_id = $claim->id;
            $line->parent_type = ExpenseApp::EXPENSE;
            $line->setValue(['use_date' => $date, 'account' => $account, 'amount' => $amount]);
            $line->save();
        }
        // the total of the claim (a sum of its lines in the pack)
        $claim = CustomTable::getEloquent(ExpenseApp::EXPENSE)->getValueModel($claim->id);
        $claim->setValue('total', array_sum($lines));
        $claim->save();
        if (isset($status)) {
            $workflow = Workflow::getWorkflowByTable(CustomTable::getEloquent(ExpenseApp::EXPENSE));
            $this->assertInstanceOf(Workflow::class, $workflow);
            $value = new WorkflowValue();
            $value->workflow_id = $workflow->id;
            $value->morph_type = ExpenseApp::EXPENSE;
            $value->morph_id = $claim->id;
            $value->workflow_action_id = WorkflowAction::where('workflow_id', $workflow->id)->value('id');
            $value->workflow_status_from_id = null;
            $value->workflow_status_to_id = WorkflowStatus::where('workflow_id', $workflow->id)->where('status_name', $status)->value('id');
            $value->action_executed_flg = 0;
            $value->latest_flg = 1;
            $value->save();
        }
        return intval($claim->id);
    }

    public function testTheFiguresAndTheLists(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-06-15 10:00'));
        $this->installPack();
        $applied = $this->claim('X-APPLIED', '2027-06-10', 1, ['travel' => 3000, 'meeting' => 1000], '申請中');
        $this->claim('X-BACK', '2027-06-12', 1, ['travel' => 500], '差し戻し');
        $this->claim('X-APPROVED', '2027-06-01', 2, ['supplies' => 2000], '承認済み');
        $old = $this->claim('X-OLD', '2027-05-20', 2, ['books' => 700], '申請中');
        $this->claim('X-DRAFT', '2027-06-14', null, ['travel' => 100], null);

        $summary = ExpenseApp::summary();
        $this->assertEquals(LegacyExpenseApp::summary(), $summary, 'the same as when all the rows were read');
        $this->assertSame(4, $summary['month_count'], 'the claims applied this month');
        $this->assertSame(6600.0, (float) $summary['month_amount']);
        $this->assertSame([$old, $applied], array_column($summary['waiting'], 'id'), 'applied, the oldest first; not sent back or approved');
        $this->assertSame(4700.0, (float) $summary['waiting_amount']);
        $this->assertSame(26, $summary['waiting'][0]['days']);
        $this->assertTrue($summary['has_department']);
        $this->assertSame(6600.0, (float) array_sum($summary['by_department']));
        $this->assertSame(3600.0, (float) array_values($summary['by_account'])[0], 'travel first');
        $this->assertSame(6600.0, (float) array_sum($summary['by_account']), 'not the lines of May');

        $this->get(admin_url('expense_board'))->assertOk()
            ->assertSee('data-expense-tile="month"', false)
            ->assertSee('data-expense-waiting="' . $applied . '"', false)
            ->assertSee('X-OLD');
        $this->get(admin_url('data/' . ExpenseApp::EXPENSE))->assertOk()->assertSee('id="expense-app-open"', false);
    }

    /** a title that is kept encrypted is shown masked in the list of the claims that wait */
    public function testAnEncryptedTitleIsMasked(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-06-15 10:00'));
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
        $column = $before = null;
        try {
            $this->installPack();
            $column = CustomColumn::getEloquent('title', ExpenseApp::EXPENSE);
            $this->assertInstanceOf(CustomColumn::class, $column);
            $before = $column->options;
            foreach (['index_enabled' => '0', 'encrypted' => '1'] as $option => $value) {
                $column->setOption($option, $value);
            }
            $column->save();
            System::clearCache();
            System::clearRequestSession();
            $this->claim('PPE-HIDDEN-7777', '2027-06-10', 1, ['travel' => 3000], '申請中');
            $this->get(admin_url('expense_board'))->assertOk()->assertSee('****7777')->assertDontSee('PPE-HIDDEN');
        } finally {
            // the table stays (made with DDL): the column as it was, and no value of the key of this test
            if ($column instanceof CustomColumn && isset($before)) {
                \DB::table(getDBTableName(ExpenseApp::EXPENSE))->delete();
                \DB::table('revisions')->where('revisionable_type', ExpenseApp::EXPENSE)->delete();
                // (an option left out of the array would stay)
                foreach (['index_enabled', 'encrypted'] as $option) {
                    $column->setOption($option, $before[$option] ?? '0');
                }
                $column->save();
            }
            config(['exment.data_encryption_keys' => '']);
            DataKeys::reset();
        }
    }

    /** An applicant (edit, not all): their own claims only. */
    public function testAnApplicantSeesTheirOwnClaims(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-06-15 10:00'));
        $this->installPack();
        $this->claim('X-OTHERS', '2027-06-10', 1, ['travel' => 9000], '申請中');
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $group = RoleGroup::create(['role_group_name' => static::GROUP, 'role_group_view_name' => 'expense app test']);
        foreach ([ExpenseApp::EXPENSE, ExpenseApp::DETAIL] as $name) {
            RoleGroupPermission::create([
                'role_group_id' => $group->id, 'role_group_permission_type' => RoleType::TABLE,
                'role_group_target_id' => CustomTable::getEloquent($name)->id, 'permissions' => [Permission::CUSTOM_VALUE_EDIT],
            ]);
        }
        $member = new RoleGroupUserOrganization();
        $member->role_group_id = $group->id;
        $member->role_group_user_org_type = 'user';
        $member->role_group_target_id = $user->base_user_id;
        $member->save();
        $this->login(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $mine = $this->claim('X-MINE', '2027-06-11', 1, ['meeting' => 1200], '申請中');

        $summary = ExpenseApp::summary();
        $this->assertEquals(LegacyExpenseApp::summary(), $summary, 'the same as when all the rows were read');
        $this->assertSame(1, $summary['month_count'], 'their own claim only');
        $this->assertSame(1200.0, (float) $summary['month_amount']);
        $this->assertSame([$mine], array_column($summary['waiting'], 'id'));
        $this->assertSame(1200.0, (float) array_sum($summary['by_account']));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('expense_board'))->assertOk()->assertSee('X-MINE')->assertDontSee('X-OTHERS');
    }

    public function testOffAtFirst(): void
    {
        $this->installPack();
        $this->turn(false);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('expense_board'))->assertNotFound();
        $this->get(admin_url('data/' . ExpenseApp::EXPENSE))->assertOk()->assertDontSee('id="expense-app-open"', false);
    }
}
