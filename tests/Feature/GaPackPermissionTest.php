<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The general affairs pack (ISS02968): a staff member sees only the contracts and inspections
 * they are in charge of, never the contracts of others; general affairs sees and edits all; a new
 * person in charge replaces the old one.
 *
 * The import makes tables (DDL ends a transaction of MySQL), so this test does not run in a
 * transaction: it removes what it imported.
 */
class GaPackPermissionTest extends FeatureTestBase
{
    protected const TABLES = ['ga_contract', 'ga_inspection'];
    protected const GROUPS = ['ga_admin_group', 'ga_member_group'];

    /** @var mixed the site's "share new data with the creator's organizations" before the test */
    protected $autoshare;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->removePack();
        // the default of a site: a new row is shared with its creator only (the test data shares
        // it with the creator's organizations too, which would show it to their colleagues)
        $this->autoshare = System::custom_value_save_autoshare();
        System::custom_value_save_autoshare(\Exceedone\Exment\Enums\CustomValueAutoShare::USER_ONLY);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        (new TemplateImporter())->importTemplate([strval(json_encode(['template_type' => 'local', 'template_name' => 'ga_pack']))]);
        System::clearCache();
    }

    protected function tearDown(): void
    {
        $this->removePack();
        System::custom_value_save_autoshare($this->autoshare);
        System::clearCache();
        parent::tearDown();
    }

    protected function removePack(): void
    {
        System::clearCache();
        foreach (array_reverse(static::TABLES) as $name) {
            CustomTable::query()->where('table_name', $name)->get()->each(function ($table) {
                $table->delete();
            });
        }
        RoleGroup::query()->whereIn('role_group_name', static::GROUPS)->get()->each(function ($group) {
            RoleGroupPermission::query()->where('role_group_id', $group->id)->delete();
            RoleGroupUserOrganization::query()->where('role_group_id', $group->id)->delete();
            $group->delete();
        });
        Menu::query()->whereIn('menu_name', array_merge(['ga'], static::TABLES))->delete();
        $config = json_decode((string) file_get_contents(exment_package_path('templates/ga_pack/config.json')), true);
        Notify::query()->whereIn('suuid', array_column(array_get($config, 'notifies', []), 'suuid'))->delete();
        System::clearCache();
    }

    protected function join(string $group, string $loginId): int
    {
        $user = LoginUser::findOrFail($loginId);
        $member = new RoleGroupUserOrganization();
        $member->role_group_id = RoleGroup::query()->where('role_group_name', $group)->value('id');
        $member->role_group_user_org_type = 'user';
        $member->role_group_target_id = $user->base_user_id;
        $member->save();

        return intval($user->base_user_id);
    }

    protected function as(string $loginId): void
    {
        System::clearRequestSession();
        System::clearCache();
        $this->be(LoginUser::findOrFail($loginId));
    }

    /**
     * @return int[] the ids of the contracts the person sees
     */
    protected function visible(): array
    {
        return CustomTable::getEloquent('ga_contract')->getValueModel()->query()->orderBy('id')->pluck('id')->map(function ($id) {
            return intval($id);
        })->all();
    }

    public function testAStaffMemberSeesOnlyTheContractsTheyAreInChargeOf(): void
    {
        // user2 and dev1-userC are staff of the pack; dev1-userD is general affairs
        $user2 = $this->join('ga_member_group', TestDefine::TESTDATA_USER_LOGINID_USER2);
        $userC = $this->join('ga_member_group', TestDefine::TESTDATA_USER_LOGINID_DEV1_USERC);
        $this->join('ga_admin_group', TestDefine::TESTDATA_USER_LOGINID_DEV1_USERD);
        System::clearCache();

        // made by general affairs, each with a person in charge
        $this->as(TestDefine::TESTDATA_USER_LOGINID_DEV1_USERD);
        $table = CustomTable::getEloquent('ga_contract');
        $make = function (string $title, int $owner) use ($table) {
            $contract = $table->getValueModel();
            $contract->setValue(['title' => $title, 'counterparty' => 'ACME', 'owner' => $owner, 'end_date' => '2027-03-31']);
            $contract->save();

            return intval($contract->id);
        };
        $a = $make('Office lease', $user2);
        $b = $make('Copier maintenance', $userC);

        $this->as(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertSame([$a], $this->visible(), 'user2 sees only the contract they are in charge of');
        $this->assertNull($table->getValueModel()->query()->find($b), 'not the contract of another person');
        $mine = $table->getValueModel()->query()->find($a);
        $this->assertNotNull($mine);
        $this->assertNotTrue($mine->enableEdit(true), 'the staff see, they do not edit');

        $this->as(TestDefine::TESTDATA_USER_LOGINID_DEV1_USERC);
        $this->assertSame([$b], $this->visible());

        $this->as(TestDefine::TESTDATA_USER_LOGINID_DEV1_USERD);
        $this->assertSame([$a, $b], $this->visible(), 'general affairs sees every contract');
        $this->assertTrue($table->getValueModel()->query()->find($a)->enableEdit(true));

        // a new person in charge replaces the old one
        $contract = $table->getValueModel()->query()->find($a);
        $contract->setValue('owner', $userC);
        $contract->save();
        $this->as(TestDefine::TESTDATA_USER_LOGINID_DEV1_USERC);
        $this->assertSame([$a, $b], $this->visible(), 'the new person in charge sees it');
        $this->as(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertSame([], $this->visible(), 'the old one does not any more');
    }

    public function testAUserWithoutARoleOfThePackSeesNothing(): void
    {
        $user2 = $this->join('ga_member_group', TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->join('ga_admin_group', TestDefine::TESTDATA_USER_LOGINID_DEV1_USERD);
        System::clearCache();
        $this->as(TestDefine::TESTDATA_USER_LOGINID_DEV1_USERD);
        $inspection = CustomTable::getEloquent('ga_inspection')->getValueModel();
        $inspection->setValue(['title' => 'Fire extinguishers', 'target' => 'Office 3F', 'owner' => $user2, 'next_date' => '2027-01-15']);
        $inspection->save();

        // dev0-userB: no role of the pack
        $this->as(TestDefine::TESTDATA_USER_LOGINID_DEV_USERB);
        foreach (static::TABLES as $name) {
            $this->assertFalse(boolval(CustomTable::getEloquent($name)->hasPermission()), $name);
            $this->assertSame(0, CustomTable::getEloquent($name)->getValueModel()->query()->count(), $name);
        }
        $this->as(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertSame(1, CustomTable::getEloquent('ga_inspection')->getValueModel()->query()->count(), 'the person in charge sees the inspection');
    }
}
