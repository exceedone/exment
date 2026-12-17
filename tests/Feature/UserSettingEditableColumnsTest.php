<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\EditableUserInfoType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The user setting page (auth/setting) saves the columns of the user table set "editable" there
 * (#3213): they were shown, but a change was not saved. Only those: a column only shown there, or
 * not on the page, is not changed by a value added to the request, and the login stays the user's.
 *
 * Every request is sent as ajax: a refusal then answers with a status instead of ending in exit.
 */
class UserSettingEditableColumnsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();

        // user_name may be changed, user_code and email are only shown; two columns of a site:
        // one editable, one not on the page
        $this->setEditable('user_name', EditableUserInfoType::EDIT);
        $this->setEditable('user_code', EditableUserInfoType::VIEW);
        $this->setEditable('email', EditableUserInfoType::VIEW);
        $this->makeColumn('lineworks_uid', EditableUserInfoType::EDIT);
        $this->makeColumn('staff_rank', EditableUserInfoType::NONE);
        System::clearCache();
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        // the columns are cached for the request; the rollback does not clear that
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    private function userTable(): CustomTable
    {
        return CustomTable::getEloquent(SystemTableName::USER);
    }

    private function setEditable(string $column_name, string $type): void
    {
        $column = CustomColumn::where('custom_table_id', $this->userTable()->id)->where('column_name', $column_name)->firstOrFail();
        $column->setOption('editable_userinfo', $type);
        $column->save();
    }

    private function makeColumn(string $column_name, string $type): void
    {
        $column = new CustomColumn();
        $column->custom_table_id = $this->userTable()->id;
        $column->column_name = $column_name;
        $column->column_view_name = $column_name;
        $column->column_type = 'text';
        $column->options = ['index_enabled' => '0', 'editable_userinfo' => $type];
        $column->save();
    }

    private function userOf(string $login_id): CustomValue
    {
        System::clearRequestSession();
        $login_user = LoginUser::findOrFail($login_id);
        $user = $this->userTable()->getValueModel()->query()->withoutGlobalScopes()->find($login_user->base_user_id);
        $this->assertInstanceOf(CustomValue::class, $user);

        return $user;
    }

    private function loginAs(string $login_id): LoginUser
    {
        $login_user = LoginUser::findOrFail($login_id);
        $this->be($login_user);
        System::clearRequestSession();

        return $login_user;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function putSetting(array $data): void
    {
        $response = $this->put(admin_url('auth/setting'), $data, self::AJAX);
        // saved: back to the page (an error is shown as a page, also with status 200)
        $this->assertSame(302, $response->getStatusCode(), substr((string) $response->getContent(), 0, 3000));
    }

    public function testTheEditableColumnIsSaved(): void
    {
        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $before = $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER2);

        $html = (string) $this->get(admin_url('auth/setting'))->assertOk()->getContent();
        $this->assertStringContainsString('name="base_user[value][lineworks_uid]"', $html);
        $this->assertStringNotContainsString('name="base_user[value][staff_rank]"', $html);

        $this->putSetting([
            'base_user' => ['value' => [
                'user_name' => 'user2 renamed',
                'lineworks_uid' => 'testuser',
            ]],
        ]);

        $after = $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertSame('testuser', $after->getValue('lineworks_uid'));
        $this->assertSame('user2 renamed', $after->getValue('user_name'));
        // the other values of the user are kept
        $this->assertSame($before->getValue('user_code'), $after->getValue('user_code'));
        $this->assertSame($before->getValue('email'), $after->getValue('email'));

        // changed again
        $this->putSetting([
            'base_user' => ['value' => [
                'user_name' => 'user2 renamed',
                'lineworks_uid' => 'testuser2',
            ]],
        ]);
        $this->assertSame('testuser2', $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER2)->getValue('lineworks_uid'));
    }

    public function testAColumnNotEditableIsNotChangedEvenIfSent(): void
    {
        $login_user = $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $before = $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $before->setValue('staff_rank', 'A');
        $before->save();
        $other_before = $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER1);

        $this->putSetting([
            'base_user' => ['value' => [
                'user_name' => $before->getValue('user_name'),
                'lineworks_uid' => 'testuser',
                // only shown on the page
                'user_code' => 'changed-code',
                'email' => 'changed@example.com',
                // not on the page
                'staff_rank' => 'Z',
            ]],
        ]);

        $after = $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertSame('testuser', $after->getValue('lineworks_uid'), 'the editable column is saved');
        $this->assertSame($before->getValue('user_code'), $after->getValue('user_code'));
        $this->assertSame($before->getValue('email'), $after->getValue('email'));
        $this->assertSame('A', $after->getValue('staff_rank'));
    }

    public function testTheLoginAndAnotherUserAreNotChanged(): void
    {
        $login_user = $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $before = $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $other_before = $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER1);

        $this->putSetting([
            'base_user' => ['value' => [
                'user_name' => $before->getValue('user_name'),
                'lineworks_uid' => 'testuser',
            ], 'id' => $other_before->id],
            // the login itself
            'base_user_id' => $other_before->id,
            'login_user_id' => 'changed',
            'login_type' => 'ldap',
        ]);

        $this->assertSame('testuser', $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER2)->getValue('lineworks_uid'));

        /** @var LoginUser $login_after */
        $login_after = LoginUser::findOrFail($login_user->id);
        $this->assertSame($login_user->base_user_id, $login_after->base_user_id);
        $this->assertSame($login_user->login_user_id, $login_after->login_user_id);
        $this->assertSame($login_user->login_type, $login_after->login_type);

        // another user is not changed
        $other_after = $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $this->assertSame($other_before->getValue('user_name'), $other_after->getValue('user_name'));
        $this->assertNull($other_after->getValue('lineworks_uid'));
    }

    public function testTheEditPageOfTheUserStillSaves(): void
    {
        $this->loginAs(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user = $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER2);

        $response = $this->put(admin_url("data/user/{$user->id}"), [
            'value' => [
                'user_code' => $user->getValue('user_code'),
                'user_name' => $user->getValue('user_name'),
                'email' => $user->getValue('email'),
                'lineworks_uid' => 'from-the-edit-page',
                'staff_rank' => 'B',
            ],
        ], self::AJAX);
        $this->assertLessThan(400, $response->getStatusCode(), (string) $response->getContent());

        $after = $this->userOf(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertSame('from-the-edit-page', $after->getValue('lineworks_uid'));
        $this->assertSame('B', $after->getValue('staff_rank'));
    }
}
